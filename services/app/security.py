"""
Who may use the service, and how much audio they have used (ADR-012).

Stream tokens
-------------
The browser streams audio straight to /asr/stream, so the service cannot rely on
Laravel's login. Laravel signs a short claim for one interview session instead:

    token = b64url(json claims) + "." + b64url(HMAC-SHA256(secret, b64url(json claims)))
    claims = {"sid": 12, "take": 0, "max_ms": 3600000, "exp": 1767225600}

`take` counts "Ulangi rekaman" resets, so every take has its own budget while all
of them stay on record. The secret is shared with Laravel (ASR_SECRET in web/.env,
HIRENOTE_SERVICE_SECRET here); it never reaches the browser.

Server-to-server calls (/asr/transcribe, /nlp/embed, /usage) carry the secret
itself in the X-HireNote-Key header: they come from Laravel, never from a browser.

With no secret configured, auth is off (local development); /health says so.

Usage ledger
------------
Milliseconds of audio actually received per (session, take), counted here and
not by the browser, kept in SQLite so a restart does not reset anyone's budget.
"""

from __future__ import annotations

import base64
import hashlib
import hmac
import json
import os
import sqlite3
import threading
import time
from dataclasses import dataclass
from pathlib import Path

from app.config import SERVICES_DIR

SECRET_ENV = "HIRENOTE_SERVICE_SECRET"
KEY_HEADER = "X-HireNote-Key"


def load_secret() -> str:
    """Environment first, then services/.env (git-ignored), so uvicorn needs no extra flags."""
    value = os.environ.get(SECRET_ENV, "").strip()
    if value:
        return value
    env_file = SERVICES_DIR / ".env"
    if env_file.exists():
        for line in env_file.read_text(encoding="utf-8").splitlines():
            key, sep, val = line.partition("=")
            if sep and key.strip() == SECRET_ENV:
                return val.strip().strip('"').strip("'")
    return ""


def _b64(data: bytes) -> str:
    return base64.urlsafe_b64encode(data).rstrip(b"=").decode("ascii")


def _unb64(text: str) -> bytes:
    return base64.urlsafe_b64decode(text + "=" * (-len(text) % 4))


class TokenError(Exception):
    """Message is shown to the user (Indonesian), so keep it plain."""


@dataclass(frozen=True)
class Claims:
    sid: int
    take: int
    max_ms: int
    exp: int


def sign_token(claims: dict, secret: str) -> str:
    """Same format as App\\Services\\Asr\\StreamToken in Laravel; used by tests and CLI tools."""
    payload = _b64(json.dumps(claims, separators=(",", ":")).encode("utf-8"))
    mac = hmac.new(secret.encode("utf-8"), payload.encode("ascii"), hashlib.sha256).digest()
    return f"{payload}.{_b64(mac)}"


def verify_token(token: str | None, secret: str, now: float | None = None) -> Claims:
    if not token or token.count(".") != 1:
        raise TokenError("Token sesi tidak ada. Buka halaman rekaman dari website HireNote.")
    payload, mac = token.split(".")
    expected = _b64(hmac.new(secret.encode("utf-8"), payload.encode("ascii"), hashlib.sha256).digest())
    if not hmac.compare_digest(expected, mac):
        raise TokenError("Token sesi tidak sah.")
    try:
        raw = json.loads(_unb64(payload))
        claims = Claims(sid=int(raw["sid"]), take=int(raw.get("take", 0)), max_ms=int(raw["max_ms"]), exp=int(raw["exp"]))
    except (ValueError, KeyError, TypeError):
        raise TokenError("Token sesi rusak.") from None
    if claims.exp < (time.time() if now is None else now):
        raise TokenError("Token sesi kedaluwarsa. Muat ulang halaman rekaman.")
    return claims


def key_ok(provided: str | None, secret: str) -> bool:
    return not secret or (provided is not None and hmac.compare_digest(provided, secret))


class UsageLedger:
    """
    In memory for the hot path (one add per ~200 ms chunk), written to SQLite at most
    once per `flush_every_s` and on close, so a crash loses at most that much.
    Only ever grows: resets and retries are usage too.
    """

    def __init__(self, path: Path, flush_every_s: float = 2.0):
        path.parent.mkdir(parents=True, exist_ok=True)
        self._db = sqlite3.connect(str(path), check_same_thread=False)
        self._db.execute("CREATE TABLE IF NOT EXISTS usage (sid INTEGER, take INTEGER, ms INTEGER NOT NULL, "
                         "updated_at REAL NOT NULL, PRIMARY KEY (sid, take))")
        self._db.commit()
        self._ms: dict[tuple[int, int], int] = {
            (sid, take): ms for sid, take, ms in self._db.execute("SELECT sid, take, ms FROM usage")
        }
        self._dirty: set[tuple[int, int]] = set()
        self._lock = threading.Lock()
        self._flush_every_s = flush_every_s
        self._last_flush = time.monotonic()

    def used(self, sid: int, take: int) -> int:
        return self._ms.get((sid, take), 0)

    def add(self, sid: int, take: int, ms: int) -> int:
        with self._lock:
            key = (sid, take)
            self._ms[key] = self._ms.get(key, 0) + ms
            self._dirty.add(key)
            total = self._ms[key]
        if time.monotonic() - self._last_flush >= self._flush_every_s:
            self.flush()
        return total

    def flush(self) -> None:
        with self._lock:
            rows = [(sid, take, self._ms[(sid, take)], time.time()) for sid, take in self._dirty]
            self._dirty.clear()
            self._last_flush = time.monotonic()
            if rows:
                self._db.executemany("INSERT INTO usage (sid, take, ms, updated_at) VALUES (?, ?, ?, ?) "
                                     "ON CONFLICT(sid, take) DO UPDATE SET ms = excluded.ms, updated_at = excluded.updated_at", rows)
                self._db.commit()

    def session(self, sid: int) -> dict:
        takes = {take: ms for (s, take), ms in self._ms.items() if s == sid}
        return {"sid": sid, "takes": {str(t): ms for t, ms in sorted(takes.items())}, "total_ms": sum(takes.values())}

    def close(self) -> None:
        self.flush()
        self._db.close()


def default_ledger_path() -> Path:
    return Path(os.environ.get("HIRENOTE_USAGE_DB") or SERVICES_DIR / "data" / "usage.sqlite")
