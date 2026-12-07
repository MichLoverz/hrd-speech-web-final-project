"""
Stream tokens, the usage ledger, and how /asr/stream and the server-to-server
endpoints use them (ADR-012). No Whisper model is loaded: the transcriber is
replaced by a fake, so this runs in a second.

Run from services/:  .venv\\Scripts\\python -m unittest discover -s tests -v
"""

from __future__ import annotations

import json
import struct
import tempfile
import time
import unittest
from pathlib import Path
from types import SimpleNamespace

from fastapi.testclient import TestClient
from starlette.websockets import WebSocketDisconnect

import app.main as main
from app.security import TokenError, UsageLedger, key_ok, sign_token, verify_token

SECRET = "test-secret"


def frame(ms: int) -> bytes:
    """One client frame: 8-byte timestamp + `ms` of 16 kHz int16 silence."""
    return struct.pack("<d", 0.0) + b"\x00\x00" * (16 * ms)


class FakeTranscriber:
    def __init__(self):
        self.fed_ms = 0
        self.partial_engine = SimpleNamespace(name="fake-base")
        self.diarizer = None
        self.question_tracker = None
        self.config = SimpleNamespace(to_dict=lambda: {}, public_dict=lambda: {})
        self.stats = {}
        self.initial_prompt = None

    def feed(self, pcm, *_):
        self.fed_ms += len(pcm) * 1000 // 16000

    def flush(self): ...
    def wait(self): ...
    def finalize_speakers(self): return {}
    def close(self): ...


class TokenTest(unittest.TestCase):
    def claims(self, **o):
        return {"sid": 7, "take": 1, "max_ms": 60_000, "exp": int(time.time()) + 60, **o}

    def test_round_trip(self):
        c = verify_token(sign_token(self.claims(), SECRET), SECRET)
        self.assertEqual((c.sid, c.take, c.max_ms), (7, 1, 60_000))

    def test_rejects_missing_forged_tampered_and_expired(self):
        good = sign_token(self.claims(), SECRET)
        payload, mac = good.split(".")
        forged_payload = sign_token(self.claims(max_ms=10**9), SECRET).split(".")[0]
        for bad in [None, "", "abc", sign_token(self.claims(), "other-secret"), f"{forged_payload}.{mac}",
                    sign_token(self.claims(exp=int(time.time()) - 1), SECRET)]:
            with self.assertRaises(TokenError, msg=bad):
                verify_token(bad, SECRET)

    # Shared test vector: web/tests/Feature/AsrAccessTest.php asserts that Laravel's
    # StreamToken signs the same claims to exactly this string.
    VECTOR = ("eyJzaWQiOjUsInRha2UiOjAsIm1heF9tcyI6MzYwMDAwMCwiZXhwIjoyMDAwMDAwMDAwfQ"
              ".Ws7eTVU1V5WczQgkcSI2-dLEltOFoDXOF8qntKFK1bc")

    def test_matches_the_php_signer(self):
        self.assertEqual(sign_token({"sid": 5, "take": 0, "max_ms": 3600000, "exp": 2000000000}, SECRET), self.VECTOR)
        self.assertEqual(verify_token(self.VECTOR, SECRET, now=0).sid, 5)

    def test_key_check(self):
        self.assertTrue(key_ok(None, ""), "no secret configured = open")
        self.assertTrue(key_ok(SECRET, SECRET))
        self.assertFalse(key_ok(None, SECRET))
        self.assertFalse(key_ok("wrong", SECRET))


class LedgerTest(unittest.TestCase):
    def test_counts_per_take_and_survives_a_restart(self):
        with tempfile.TemporaryDirectory() as d:
            path = Path(d) / "usage.sqlite"
            ledger = UsageLedger(path, flush_every_s=3600)
            ledger.add(5, 0, 1000)
            ledger.add(5, 0, 500)
            ledger.add(5, 1, 200)
            ledger.add(6, 0, 999)
            ledger.close()

            again = UsageLedger(path)
            self.assertEqual(again.used(5, 0), 1500)
            self.assertEqual(again.session(5), {"sid": 5, "takes": {"0": 1500, "1": 200}, "total_ms": 1700})
            again.close()


class StreamTest(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        main._LEDGER = UsageLedger(Path(self.tmp.name) / "usage.sqlite")
        self._saved = (main.SECRET, main._make_transcriber, dict(main.ENGINES))
        main.SECRET = SECRET
        main.ENGINES.update(final=SimpleNamespace(name="fake-small"))
        self.fake = FakeTranscriber()
        main._make_transcriber = lambda *a, **k: self.fake
        self.client = TestClient(main.app)   # not used as a context manager: no model loading

    def tearDown(self):
        main.SECRET, main._make_transcriber = self._saved[0], self._saved[1]
        main.ENGINES.clear(); main.ENGINES.update(self._saved[2])
        main._LEDGER.close(); main._LEDGER = None
        self.tmp.cleanup()

    def token(self, **o):
        return sign_token({"sid": 9, "take": 0, "max_ms": 1000, "exp": int(time.time()) + 60, **o}, SECRET)

    def test_stream_without_a_valid_token_is_refused_with_a_reason(self):
        for url in ["/asr/stream", "/asr/stream?token=nope"]:
            with self.client.websocket_connect(url) as ws:
                msg = json.loads(ws.receive_text())
                self.assertEqual((msg["type"], msg["code"]), ("error", "unauthorized"))
                with self.assertRaises(WebSocketDisconnect) as cm:
                    ws.receive_text()
                self.assertEqual(cm.exception.code, 4401)

    def test_budget_is_counted_from_received_audio_and_enforced(self):
        with self.client.websocket_connect(f"/asr/stream?token={self.token()}") as ws:
            ws.send_text(json.dumps({"type": "start"}))
            self.assertEqual(json.loads(ws.receive_text())["type"], "ready")
            for _ in range(4):
                ws.send_bytes(frame(200))                  # 800 ms: inside the 1000 ms budget
            ws.send_bytes(frame(400))                      # would make 1200 ms
            limit = json.loads(ws.receive_text())
            self.assertEqual((limit["type"], limit["used_ms"], limit["max_ms"]), ("limit", 800, 1000))
            ws.send_bytes(frame(100))                      # would fit, but nothing passes once the limit is hit
            ws.send_text(json.dumps({"type": "stop"}))
            self.assertEqual(json.loads(ws.receive_text())["type"], "done")
        self.assertEqual(self.fake.fed_ms, 800, "audio past the limit never reached the transcriber")
        self.assertEqual(main.ledger().used(9, 0), 800)

        # A reconnect with the same take shares the budget; the next take (after a reset) has its own.
        with self.client.websocket_connect(f"/asr/stream?token={self.token()}") as ws:
            ws.send_text(json.dumps({"type": "start"}))
            ws.receive_text()
            ws.send_bytes(frame(400))
            self.assertEqual(json.loads(ws.receive_text())["type"], "limit")
        with self.client.websocket_connect(f"/asr/stream?token={self.token(take=1)}") as ws:
            ws.send_text(json.dumps({"type": "start"}))
            ws.receive_text()
            ws.send_bytes(frame(200))
            ws.send_text(json.dumps({"type": "stop"}))
            self.assertEqual(json.loads(ws.receive_text())["type"], "done")
        self.assertEqual(main.ledger().session(9)["takes"], {"0": 800, "1": 200})

    def test_server_to_server_endpoints_need_the_key(self):
        self.assertEqual(self.client.post("/nlp/embed", json={"texts": ["x"]}).status_code, 401)
        self.assertEqual(self.client.get("/usage/9").status_code, 401)
        r = self.client.get("/usage/9", headers={"X-HireNote-Key": SECRET})
        self.assertEqual(r.json(), {"sid": 9, "takes": {}, "total_ms": 0})
        self.assertTrue(self.client.get("/health").json()["auth"])


if __name__ == "__main__":
    unittest.main()
