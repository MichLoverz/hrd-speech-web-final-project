"""
Turn the recorder's ZIPs into one checked, pseudonymised dataset for fine-tuning Whisper.

    services\\.venv\\Scripts\\python tools\\dataset\\rekaman.py ingest      # check + build dataset
    services\\.venv\\Scripts\\python tools\\dataset\\rekaman.py pack        # one ZIP to upload to Kaggle (private)

Put every ZIP people send you in services/data/rekaman/masuk/ (git-ignored), in any
order and as many per person as they like (cicil). `ingest` rebuilds the dataset from
scratch every run, so to honour a deletion request you delete that person's ZIPs and
run it again.

What the consent text promised, and how this keeps it:
- "di laporan, nama diganti kode": names never leave this laptop. Speakers become S01,
  S02, ... in file names and metadata; the code -> name list stays in
  services/data/rekaman/kode-pembicara.json, which is git-ignored and is NOT packed.
- "tidak diunggah ke repositori publik": the Kaggle dataset made from `pack` must be
  private. Nothing here is ever written inside the git repo.

Checks (hard = take left out, soft = kept but noted in `catatan`):
- hard: not 16 kHz mono 16-bit PCM WAV; shorter than 0.5 s or longer than 30 s; near
  silence (RMS below -55 dBFS); WAV missing from the ZIP; ZIP without consent.
- hard: a speaker who read a test block (U*) must never appear in training. If someone
  read both, their L* takes are dropped and the report says so.
- soft: the recorder's own warnings, clipping, quiet audio, and a label that differs
  from the current kalimat.tsv (the take keeps the text that was on screen, which is
  what was actually read).
- the same sentence recorded twice by one person (two ZIPs): the newest take wins.
"""

from __future__ import annotations

import argparse
import csv
import io
import json
import random
import shutil
import sys
import wave
import zipfile
from collections import Counter, defaultdict
from dataclasses import dataclass, field
from pathlib import Path

import numpy as np

ROOT = Path(__file__).resolve().parents[2]
BASE = ROOT / "services" / "data" / "rekaman"
KALIMAT = ROOT / "tools" / "recorder" / "kalimat.tsv"

MIN_S, MAX_S = 0.5, 30.0
SILENT_DBFS, QUIET_DBFS = -55.0, -40.0


@dataclass
class Take:
    slug: str
    id: str
    set: str
    blok: str
    peran: str
    gaya: str
    teks: str
    wav: bytes
    direkam_pada: str
    durasi: float = 0.0
    rms_dbfs: float = 0.0
    puncak: float = 0.0
    klip: int = 0
    peringatan_app: int = 0
    catatan: list[str] = field(default_factory=list)


def wav_stats(data: bytes) -> tuple[float, float, float, int] | str:
    """(duration s, rms dBFS, peak 0-1, clipped samples) or the reason it is not usable."""
    try:
        with wave.open(io.BytesIO(data)) as w:
            if (w.getframerate(), w.getnchannels(), w.getsampwidth(), w.getcomptype()) != (16000, 1, 2, "NONE"):
                return f"format {w.getframerate()} Hz/{w.getnchannels()} ch/{8 * w.getsampwidth()} bit"
            x = np.frombuffer(w.readframes(w.getnframes()), dtype="<i2").astype(np.float32) / 32768.0
    except (wave.Error, EOFError) as e:
        return f"WAV rusak ({e})"
    if x.size == 0:
        return "WAV kosong"
    rms = float(np.sqrt(np.mean(x ** 2)))
    return x.size / 16000, 20 * np.log10(max(rms, 1e-9)), float(np.abs(x).max()), int((np.abs(x) >= 0.999).sum())


def read_zip(path: Path) -> tuple[dict, list[Take], list[str]]:
    problems: list[str] = []
    with zipfile.ZipFile(path) as z:
        by_base = {Path(n).name: n for n in z.namelist() if not n.endswith("/")}
        if "pembicara.json" not in by_base or "transkrip.tsv" not in by_base:
            return {}, [], [f"{path.name}: bukan ZIP dari situs perekam (pembicara.json/transkrip.tsv tidak ada)"]
        meta = json.loads(z.read(by_base["pembicara.json"]).decode("utf-8"))
        rows = list(csv.DictReader(io.StringIO(z.read(by_base["transkrip.tsv"]).decode("utf-8")), delimiter="\t"))
        takes = []
        for r in rows:
            if r["file"] not in by_base:
                problems.append(f"{path.name}: {r['file']} ada di transkrip.tsv tapi tidak ada di ZIP")
                continue
            takes.append(Take(
                slug=meta["pembicara"], id=r["id"], set=r["set"], blok=r["blok"], peran=r["peran"], gaya=r["gaya"],
                teks=r["teks"], wav=z.read(by_base[r["file"]]), direkam_pada=r["direkam_pada"],
                peringatan_app=int(r.get("peringatan") or 0),
            ))
    return meta, takes, problems


def ingest(inbox: Path, out: Path) -> int:
    with KALIMAT.open(encoding="utf-8") as f:
        current = {r["id"]: r for r in csv.DictReader(f, delimiter="\t")}
    zips = sorted(inbox.glob("*.zip"))
    if not zips:
        print(f"Tidak ada ZIP di {inbox}. Taruh ZIP dari para pembicara di sana lalu jalankan lagi.")
        return 1

    errors: list[str] = []
    speakers: dict[str, dict] = {}
    takes: dict[tuple[str, str], Take] = {}
    for zp in zips:
        meta, zt, problems = read_zip(zp)
        errors += problems
        if not meta:
            continue
        if not (meta.get("persetujuan") or {}).get("waktu"):
            errors.append(f"{zp.name}: tidak ada persetujuan, seluruh ZIP dilewati")
            continue
        speakers.setdefault(meta["pembicara"], meta)
        for t in zt:
            key = (t.slug, t.id)
            if key in takes:
                if t.direkam_pada <= takes[key].direkam_pada:
                    continue
            takes[key] = t

    # Stable pseudonyms: a speaker keeps their code across runs; new speakers get the next number,
    # in the order they first recorded. The list lives next to the inbox, never in the dataset.
    codes_file = inbox.parent / "kode-pembicara.json"
    codes = json.loads(codes_file.read_text(encoding="utf-8")) if codes_file.exists() else {}
    first = {s: min((t.direkam_pada for t in takes.values() if t.slug == s), default="") for s in speakers}
    for slug in sorted(speakers, key=lambda s: (first[s], s)):
        if slug not in codes:
            codes[slug] = {"kode": f"S{len(codes) + 1:02d}", "nama": speakers[slug].get("nama")}
    codes_file.write_text(json.dumps(codes, indent=2, ensure_ascii=False) + "\n", encoding="utf-8")

    kept: list[Take] = []
    dropped: list[tuple[Take, str]] = []
    for t in takes.values():
        s = wav_stats(t.wav)
        if isinstance(s, str):
            dropped.append((t, s))
            continue
        t.durasi, t.rms_dbfs, t.puncak, t.klip = s
        if not MIN_S <= t.durasi <= MAX_S:
            dropped.append((t, f"durasi {t.durasi:.1f} s"))
            continue
        if t.rms_dbfs < SILENT_DBFS:
            dropped.append((t, f"hampir hening ({t.rms_dbfs:.0f} dBFS)"))
            continue
        if t.peringatan_app:
            t.catatan.append(f"peringatan perekam ({t.peringatan_app})")
        if t.klip:
            t.catatan.append(f"klip {t.klip} sampel")
        if t.rms_dbfs < QUIET_DBFS:
            t.catatan.append(f"pelan ({t.rms_dbfs:.0f} dBFS)")
        cur = current.get(t.id)
        if cur is None:
            t.catatan.append("id tidak ada di kalimat.tsv terkini")
        elif cur["teks"] != t.teks:
            t.catatan.append("teks berbeda dari kalimat.tsv terkini (label = teks yang dibaca)")
        if (t.set == "uji") != t.blok.upper().startswith("U"):
            t.catatan.append(f"set {t.set} tidak cocok dengan blok {t.blok}")
        kept.append(t)

    # Held-out speakers: anyone with a test take never contributes training audio.
    test_speakers = {t.slug for t in kept if t.set == "uji"}
    leak = [t for t in kept if t.set == "latih" and t.slug in test_speakers]
    for t in leak:
        dropped.append((t, "pembicara uji juga membaca blok latih"))
    kept = [t for t in kept if t not in leak]
    for slug in sorted({t.slug for t in leak}):
        errors.append(f"{codes[slug]['kode']} membaca blok uji DAN blok latih: {sum(t.slug == slug for t in leak)} "
                      "rekaman latihnya dibuang supaya data uji tetap dari pembicara yang tidak pernah didengar model")

    # ---- write (from scratch) ----
    if out.exists():
        shutil.rmtree(out)
    (out / "audio").mkdir(parents=True)
    kept.sort(key=lambda t: (codes[t.slug]["kode"], t.id))
    with (out / "metadata.csv").open("w", encoding="utf-8", newline="") as f:
        w = csv.writer(f)
        w.writerow(["file", "id", "kode", "set", "blok", "peran", "gaya", "teks", "durasi_detik", "rms_dbfs",
                    "puncak", "sampel_klip", "catatan"])
        for t in kept:
            kode = codes[t.slug]["kode"]
            name = f"audio/{kode}_{t.id}.wav"
            (out / name).write_bytes(t.wav)
            w.writerow([name, t.id, kode, t.set, t.blok, t.peran, t.gaya, t.teks, f"{t.durasi:.3f}",
                        f"{t.rms_dbfs:.1f}", f"{t.puncak:.4f}", t.klip, "; ".join(t.catatan)])
    with (out / "pembicara.csv").open("w", encoding="utf-8", newline="") as f:
        w = csv.writer(f)
        w.writerow(["kode", "set", "blok", "jenis_kelamin", "daerah", "perangkat", "ruangan", "rekaman", "menit"])
        for slug in sorted(speakers, key=lambda s: codes[s]["kode"]):
            m, mine = speakers[slug], [t for t in kept if t.slug == slug]
            sets = "+".join(sorted({t.set for t in mine})) or "-"
            w.writerow([codes[slug]["kode"], sets, m.get("blok"), m.get("jenis_kelamin"), m.get("daerah") or "",
                        m.get("perangkat"), m.get("ruangan"), len(mine), f"{sum(t.durasi for t in mine) / 60:.1f}"])

    report = build_report(kept, dropped, errors, speakers, codes, current, len(zips))
    (out / "LAPORAN.md").write_text(report, encoding="utf-8")
    print(report)
    return 0


def build_report(kept, dropped, errors, speakers, codes, current, nzip) -> str:
    L = [f"# Laporan dataset rekaman\n", f"{nzip} ZIP, {len(speakers)} pembicara, "
         f"{len(kept)} rekaman dipakai, {len(dropped)} dibuang.\n"]
    for s in ("latih", "uji"):
        ts = [t for t in kept if t.set == s]
        L.append(f"- **{s}**: {len(ts)} rekaman, {sum(t.durasi for t in ts) / 60:.1f} menit, "
                 f"{len({t.slug for t in ts})} pembicara")
    L.append("\n## Per pembicara\n\n| Kode | Blok | Rekaman | Menit | Dengan catatan |\n|---|---|---|---|---|")
    for slug in sorted(speakers, key=lambda x: codes[x]["kode"]):
        mine = [t for t in kept if t.slug == slug]
        L.append(f"| {codes[slug]['kode']} | {speakers[slug].get('blok')} | {len(mine)} | "
                 f"{sum(t.durasi for t in mine) / 60:.1f} | {sum(bool(t.catatan) for t in mine)} |")
    blocks = sorted({r["blok"] for r in current.values()}, key=lambda b: (b[0] != "L", b))
    per_block = Counter(t.blok for t in kept)
    readers = defaultdict(set)
    for t in kept:
        readers[t.blok].add(codes[t.slug]["kode"])
    size = Counter(r["blok"] for r in current.values())
    L.append("\n## Per blok\n\n| Blok | Rekaman | Pembaca |\n|---|---|---|")
    for b in blocks:
        L.append(f"| {b} | {per_block[b]} / {size[b] * max(1, len(readers[b]))} | {', '.join(sorted(readers[b])) or '—'} |")
    if errors:
        L.append("\n## Masalah\n")
        L += [f"- {e}" for e in errors]
    if dropped:
        L.append("\n## Dibuang\n\n| Kode | ID | Alasan |\n|---|---|---|")
        L += [f"| {codes[t.slug]['kode']} | {t.id} | {why} |" for t, why in sorted(dropped, key=lambda x: (x[0].slug, x[0].id))]
    noted = Counter(c.split(" (")[0] for t in kept for c in t.catatan)
    if noted:
        L.append("\n## Catatan (rekaman tetap dipakai)\n")
        L += [f"- {k}: {v}" for k, v in noted.most_common()]
    return "\n".join(L) + "\n"


def fleurs_selection(limit: int = 200, seed: int = 20260923) -> list[dict]:
    """Exactly the FLEURS id_id test utterances tools/fleurs_eval.py scores, so baselines compare."""
    sys.path.insert(0, str(ROOT / "tools"))
    import fleurs_eval
    rows = fleurs_eval.load_rows()
    random.Random(seed).shuffle(rows)
    return rows[:limit]


def pack(dataset: Path, dest: Path) -> int:
    if not (dataset / "metadata.csv").exists():
        print("Jalankan `ingest` dulu.")
        return 1
    dest.parent.mkdir(parents=True, exist_ok=True)
    sel = fleurs_selection()
    with zipfile.ZipFile(dest, "w", zipfile.ZIP_DEFLATED) as z:
        for p in sorted(dataset.rglob("*")):
            if p.is_file():
                z.write(p, f"dataset/{p.relative_to(dataset).as_posix()}")
        z.write(ROOT / "tools" / "wer_eval.py", "wer_eval.py")
        buf = io.StringIO()
        w = csv.writer(buf, delimiter="\t")
        w.writerow(["filename", "raw_transcription"])
        for r in sel:
            w.writerow([r["filename"], r["raw_transcription"]])
        z.writestr("fleurs_id_test200.tsv", buf.getvalue())
        z.writestr("BACA.txt", "Dataset PRIVAT. Jangan dijadikan publik (janji di teks persetujuan).\n"
                   "Nama pembicara sudah diganti kode; daftar kode->nama tidak ikut di sini.\n")
    names = zipfile.ZipFile(dest).namelist()
    assert not any("kode-pembicara" in n for n in names), "code->name list must never be packed"
    print(f"{dest}  ({dest.stat().st_size / 1e6:.1f} MB, {len(names)} file)")
    print("Unggah ke Kaggle sebagai dataset PRIVATE, lalu pasang di notebook finetune_whisper_small.ipynb.")
    return 0


def main() -> int:
    p = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    sub = p.add_subparsers(dest="cmd", required=True)
    i = sub.add_parser("ingest", help="periksa ZIP dan bangun ulang dataset")
    i.add_argument("--inbox", type=Path, default=BASE / "masuk")
    i.add_argument("--out", type=Path, default=BASE / "dataset")
    k = sub.add_parser("pack", help="satu ZIP untuk diunggah ke Kaggle (private)")
    k.add_argument("--dataset", type=Path, default=BASE / "dataset")
    k.add_argument("--dest", type=Path, default=BASE / "kaggle" / "hirenote-whisper-data.zip")
    a = p.parse_args()
    if a.cmd == "ingest":
        a.inbox.mkdir(parents=True, exist_ok=True)
        return ingest(a.inbox, a.out)
    return pack(a.dataset, a.dest)


if __name__ == "__main__":
    sys.exit(main())
