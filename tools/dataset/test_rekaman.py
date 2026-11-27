"""Tests for rekaman.py with ZIPs shaped exactly like the recorder's export (app.js buildZip).

    services\\.venv\\Scripts\\python -m unittest tools/dataset/test_rekaman.py -v
"""

import csv
import io
import json
import sys
import tempfile
import unittest
import wave
import zipfile
from pathlib import Path

import numpy as np

sys.path.insert(0, str(Path(__file__).resolve().parent))
import rekaman  # noqa: E402

with rekaman.KALIMAT.open(encoding="utf-8") as _f:
    KAL = {r["id"]: r for r in csv.DictReader(_f, delimiter="\t")}
COLS = ["file", "id", "pembicara", "set", "blok", "peran", "gaya", "teks", "teks_sama_dengan_terkini",
        "durasi_detik", "puncak", "rms_dbfs", "sampel_klip", "peringatan", "percobaan", "direkam_pada", "laju_asal_hz"]


def wav(seconds=2.0, rate=16000, amp=0.2, channels=1):
    t = np.arange(int(seconds * rate)) / rate
    x = (amp * np.sin(2 * np.pi * 220 * t) * 32767).astype("<i2")
    if channels == 2:
        x = np.repeat(x, 2)
    b = io.BytesIO()
    with wave.open(b, "wb") as w:
        w.setnchannels(channels); w.setsampwidth(2); w.setframerate(rate)
        w.writeframes(x.tobytes())
    return b.getvalue()


def make_zip(folder: Path, name: str, slug: str, blok: str, takes: list[dict], consent=True) -> Path:
    rows, files = [COLS], {}
    for t in takes:
        s = KAL[t["id"]]
        fn = f"{slug}_{t['id']}.wav"
        files[fn] = t.get("wav", wav())
        rows.append([fn, t["id"], slug, s["set"], s["blok"], s["peran"], s["gaya"], t.get("teks", s["teks"]),
                     "ya", "2.000", "0.2", "-17.0", 0, t.get("warn", 0), 1, t.get("at", "2026-11-28T10:00:00.000Z"), 48000])
    meta = {"nama": slug.replace("-", " ").title(), "pembicara": slug, "blok": blok, "jenis_kelamin": "Perempuan",
            "daerah": "Bandung", "perangkat": "Laptop (mic bawaan)", "ruangan": "Tenang",
            "persetujuan": {"versi": 1, "waktu": "2026-11-28T09:59:00.000Z"} if consent else None,
            "jumlah_rekaman": len(takes)}
    p = folder / name
    with zipfile.ZipFile(p, "w") as z:
        for fn, data in files.items():
            z.writestr(fn, data)
        z.writestr("transkrip.tsv", "\n".join("\t".join(map(str, r)) for r in rows) + "\n")
        z.writestr("pembicara.json", json.dumps(meta))
    return p


class IngestTest(unittest.TestCase):
    def setUp(self):
        self.tmp = Path(tempfile.mkdtemp())
        self.inbox, self.out = self.tmp / "masuk", self.tmp / "dataset"
        self.inbox.mkdir()

    def run_ingest(self):
        import contextlib
        with contextlib.redirect_stdout(io.StringIO()):
            rekaman.ingest(self.inbox, self.out)
        with (self.out / "metadata.csv").open(encoding="utf-8") as f:
            meta = list(csv.DictReader(f))
        return meta, (self.out / "LAPORAN.md").read_text(encoding="utf-8")

    def test_pseudonymised_dataset(self):
        make_zip(self.inbox, "a.zip", "budi-santoso", "L1", [{"id": "L1-001", "at": "2026-11-28T08:00:00Z"}, {"id": "L1-002"}])
        make_zip(self.inbox, "b.zip", "siti-aminah", "U1", [{"id": "U1-001"}])
        meta, report = self.run_ingest()
        self.assertEqual(len(meta), 3)
        self.assertEqual({m["kode"] for m in meta}, {"S01", "S02"})
        self.assertEqual({m["set"] for m in meta if m["kode"] == "S02"}, {"uji"})
        # Names appear nowhere in the dataset: files, metadata, speaker table, report.
        everything = " ".join(p.name for p in self.out.rglob("*")) + "".join(
            p.read_text(encoding="utf-8") for p in self.out.glob("*.*"))
        for name in ("budi", "Budi", "siti", "Siti"):
            self.assertNotIn(name, everything)
        codes = json.loads((self.tmp / "kode-pembicara.json").read_text(encoding="utf-8"))
        self.assertEqual(codes["budi-santoso"], {"kode": "S01", "nama": "Budi Santoso"})
        self.assertTrue((self.out / "audio" / "S01_L1-001.wav").exists())
        self.assertIn("latih**: 2 rekaman", report)

    def test_test_speaker_never_in_training(self):
        make_zip(self.inbox, "a1.zip", "andi", "L2", [{"id": "L2-001"}, {"id": "L2-002"}])
        make_zip(self.inbox, "a2.zip", "andi", "U2", [{"id": "U2-001"}])
        meta, report = self.run_ingest()
        self.assertEqual([m["id"] for m in meta], ["U2-001"])
        self.assertIn("membaca blok uji DAN blok latih", report)

    def test_unusable_takes_are_dropped_with_a_reason(self):
        make_zip(self.inbox, "a.zip", "rina", "L3", [
            {"id": "L3-001"},
            {"id": "L3-002", "wav": wav(amp=0.0005)},          # near silence
            {"id": "L3-003", "wav": wav(rate=44100)},          # wrong rate
            {"id": "L3-004", "wav": wav(seconds=0.2)},         # too short
            {"id": "L3-005", "wav": wav(channels=2)},          # stereo
        ])
        meta, report = self.run_ingest()
        self.assertEqual([m["id"] for m in meta], ["L3-001"])
        for why in ("hampir hening", "format 44100 Hz", "durasi 0.2 s", "2 ch"):
            self.assertIn(why, report)

    def test_newest_take_wins_and_soft_notes_are_kept(self):
        make_zip(self.inbox, "old.zip", "dewi", "L4", [{"id": "L4-001", "at": "2026-11-28T08:00:00Z", "wav": wav(1.0)}])
        make_zip(self.inbox, "new.zip", "dewi", "L4", [
            {"id": "L4-001", "at": "2026-11-28T09:00:00Z", "wav": wav(3.0), "warn": 1},
            {"id": "L4-002", "teks": "Teks lama yang sudah diganti."},
        ])
        meta, _ = self.run_ingest()
        first = next(m for m in meta if m["id"] == "L4-001")
        self.assertAlmostEqual(float(first["durasi_detik"]), 3.0, places=2)
        self.assertIn("peringatan perekam", first["catatan"])
        second = next(m for m in meta if m["id"] == "L4-002")
        self.assertEqual(second["teks"], "Teks lama yang sudah diganti.", "label = what was on screen")
        self.assertIn("teks berbeda", second["catatan"])

    def test_zip_without_consent_is_skipped(self):
        make_zip(self.inbox, "a.zip", "eko", "L5", [{"id": "L5-001"}], consent=False)
        make_zip(self.inbox, "b.zip", "fajar", "L6", [{"id": "L6-001"}])
        meta, report = self.run_ingest()
        self.assertEqual([m["id"] for m in meta], ["L6-001"])
        self.assertIn("tidak ada persetujuan", report)

    def test_codes_are_stable_and_deleting_a_zip_removes_the_speaker(self):
        make_zip(self.inbox, "a.zip", "gita", "L7", [{"id": "L7-001", "at": "2026-11-28T08:00:00Z"}])
        b = make_zip(self.inbox, "b.zip", "hadi", "L8", [{"id": "L8-001", "at": "2026-11-28T09:00:00Z"}])
        self.run_ingest()
        b.unlink()                                             # deletion request
        make_zip(self.inbox, "c.zip", "intan", "L1", [{"id": "L1-003", "at": "2026-11-28T10:00:00Z"}])
        meta, _ = self.run_ingest()
        self.assertEqual({(m["kode"], m["id"]) for m in meta}, {("S01", "L7-001"), ("S03", "L1-003")})
        self.assertFalse(any(p.name.startswith("S02") for p in (self.out / "audio").iterdir()))

    @unittest.skipUnless((rekaman.ROOT / "services/data/fleurs/data/id_id/test.tsv").exists(), "FLEURS not downloaded")
    def test_pack_never_contains_the_name_list(self):
        make_zip(self.inbox, "a.zip", "joko", "L2", [{"id": "L2-003"}])
        self.run_ingest()
        dest = self.tmp / "kaggle" / "pack.zip"
        import contextlib
        with contextlib.redirect_stdout(io.StringIO()):
            rekaman.pack(self.out, dest)
        names = zipfile.ZipFile(dest).namelist()
        self.assertIn("wer_eval.py", names)
        self.assertIn("dataset/metadata.csv", names)
        self.assertFalse(any("kode-pembicara" in n for n in names))
        sel = zipfile.ZipFile(dest).read("fleurs_id_test200.tsv").decode("utf-8").splitlines()
        self.assertEqual(len(sel), 201)


if __name__ == "__main__":
    unittest.main()
