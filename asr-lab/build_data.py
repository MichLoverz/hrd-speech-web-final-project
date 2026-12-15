r"""
Builds asr-lab/data/ from the evaluation runs already recorded in the repo.

    services\.venv\Scripts\python.exe asr-lab\build_data.py

Nothing here is re-measured or estimated. Every number comes from a file in
docs/experiments/ (the runs listed in docs/experiments/results/asr-runs.csv),
re-scored with the project's own normaliser (tools/wer_eval.py) where a
breakdown is needed. Output:

    data/lab.json     models, samples with every model's stored transcript,
                      metrics, training curves (speaker codes only, no names)
    data/audio/*.wav  copies of the 100 test recordings (U1-U2), git-ignored
"""

from __future__ import annotations

import csv
import json
import shutil
import sys
from collections import Counter
from pathlib import Path

HERE = Path(__file__).resolve().parent
ROOT = HERE.parent
sys.path.insert(0, str(ROOT / "tools"))

import jiwer                                     # noqa: E402
from wer_eval import normalise, score_corpus    # noqa: E402

REK = ROOT / "docs" / "experiments" / "raw" / "rekaman"
FLE = ROOT / "docs" / "experiments" / "raw" / "fleurs"
DATASET = ROOT / "services" / "data" / "rekaman" / "dataset"
OUT = HERE / "data"

# Model order = display order everywhere. `run` = the tools/rekaman_eval.py output on U1-U2.
MODELS = [
    {"key": "base", "label": "Whisper base", "kind": "pretrained", "params_m": 74, "layers": 6, "width": 512, "heads": 8,
     "path": "base", "run": None},  # filled in by latest_run("base-uji100")
    {"key": "small", "label": "Whisper small", "kind": "pretrained", "params_m": 244, "layers": 12, "width": 768, "heads": 12,
     "path": "small", "run": "20261207-030307_small-uji100"},
    {"key": "ft4", "label": "small + fine-tune (4 blok)", "kind": "fine-tune", "params_m": 244, "layers": 12, "width": 768, "heads": 12,
     "path": "services/models/whisper-small-hirenote", "run": "20261207-115749_small-ft4-uji100",
     "kaggle": "2026-12-07_kaggle-ft4-hasil.json", "own": {"blok": 4, "rekaman": 200, "menit": 23.4, "pembicara": 4}},
    {"key": "ft7", "label": "small + fine-tune (7 blok)", "kind": "fine-tune", "params_m": 244, "layers": 12, "width": 768, "heads": 12,
     "path": "services/models/whisper-small-hirenote-ft7", "run": "20261208-030107_small-ft7-uji100",
     "kaggle": "2026-12-08_kaggle-ft7-hasil.json", "own": {"blok": 7, "rekaman": 349, "menit": 40.6, "pembicara": 7}},
    {"key": "ft8", "label": "small + fine-tune (8 blok)", "kind": "fine-tune", "params_m": 244, "layers": 12, "width": 768, "heads": 12,
     "path": "services/models/whisper-small-hirenote-ft8", "run": "20261209-050704_small-ft8-uji100",
     "kaggle": "2026-12-09_kaggle-ft8-hasil.json", "own": {"blok": 8, "rekaman": 399, "menit": 47.0, "pembicara": 8}},
    {"key": "medium", "label": "Whisper medium", "kind": "pretrained", "params_m": 769, "layers": 24, "width": 1024, "heads": 16,
     "path": "medium", "run": "20261207-031231_medium-uji100"},
]

# Word classes, copied from tools/rekaman_errors.py (hand-tagged from the U1-U2 vocabulary, 2026-12-07).
EN = set("""airflow api autoscaling backend backup brute cache call chat chrome cloud cloudnya cpu database databasenya
debuggingnya deploynya developer docker endpoint engineering error errornya feature firefox first flag flaky force form
gateway google hackathon image index ip laravel leak learning library limit live log login machine meeting merge
migrationnya mobile memory openapi pair password payment pipeline planning postgresql postmortem production programming
pull queue rate refresh registry request restart retrospective review rollback run safari sandbox script server servernya
slack sprint sql ssl standup tag test token transaction worker""".split())
FILL = {"eee", "eh", "hmm"}


def word_class(w: str) -> str:
    if any(ch.isdigit() for ch in w):
        return "angka"
    if w in FILL:
        return "filler"
    if w in EN:
        return "inggris"
    return "indonesia"


def align(ref: str, hyp: str) -> list[list[str]]:
    """Word alignment on normalised text: [[op, ref_words, hyp_words], ...], op in eq/sub/del/ins."""
    r, h = normalise(ref, numbers=True), normalise(hyp, numbers=True)
    if not r:
        return [["ins", "", h]] if h else []
    out = jiwer.process_words(r, h if h else "<kosong>")
    rw, hw = out.references[0], out.hypotheses[0]
    ops = {"equal": "eq", "substitute": "sub", "delete": "del", "insert": "ins"}
    return [[ops[c.type], " ".join(rw[c.ref_start_idx:c.ref_end_idx]), " ".join(hw[c.hyp_start_idx:c.hyp_end_idx])]
            for c in out.alignments[0]]


def class_errors(rows: list[dict]) -> dict:
    """Share of reference words per class that were substituted or deleted (same method as rekaman_errors.py)."""
    tot, err = Counter(), Counter()
    for r in rows:
        ref, hyp = normalise(r["ref"], numbers=True), normalise(r["hyp"], numbers=True)
        rw = ref.split()
        out = jiwer.process_words(ref, hyp if hyp else "<kosong>")
        bad = set()
        for c in out.alignments[0]:
            if c.type in ("substitute", "delete"):
                bad.update(range(c.ref_start_idx, c.ref_end_idx))
        for k, w in enumerate(rw):
            tot[word_class(w)] += 1
            err[word_class(w)] += k in bad
    return {c: {"kata": tot[c], "salah": err[c], "persen": round(err[c] / tot[c], 4)} for c in tot}


def wer_without_fillers(rows: list[dict]) -> float:
    strip = lambda t: " ".join(w for w in normalise(t, numbers=True).split() if w not in FILL)
    refs = [strip(r["ref"]) for r in rows]
    hyps = [strip(r["hyp"]) for r in rows]
    return round(score_corpus(refs, hyps, numbers=False).wer, 4)


def latest_run(label: str) -> str | None:
    hits = sorted(REK.glob(f"*_{label}.json"))
    return hits[-1].stem if hits else None


def main() -> None:
    MODELS[0]["run"] = latest_run("base-uji100")
    meta = [r for r in csv.DictReader((DATASET / "metadata.csv").open(encoding="utf-8")) if r["set"] == "uji"]
    by_id = {r["id"]: r for r in meta}

    runs, summaries = {}, {}
    for m in MODELS:
        if not m["run"]:
            print(f"skip {m['key']}: no run on U1-U2 yet")
            continue
        runs[m["key"]] = {r["id"]: r for r in csv.DictReader((REK / f"{m['run']}.csv").open(encoding="utf-8"))}
        summaries[m["key"]] = json.loads((REK / f"{m['run']}.json").read_text(encoding="utf-8"))
    keys = [m["key"] for m in MODELS if m["key"] in runs]

    # --- samples -----------------------------------------------------------
    samples = []
    for sid, r in by_id.items():
        res = {}
        for k in keys:
            x = runs[k][sid]
            res[k] = {"hyp": x["hyp"], "wer": float(x["wer_num"]), "inference_ms": int(x["inference_ms"]),
                      "rtf": float(x["rtf"]), "align": align(r["teks"], x["hyp"])}
        ref_n = normalise(r["teks"], numbers=True).split()
        samples.append({"id": sid, "kode": r["kode"], "blok": r["blok"], "peran": r["peran"], "gaya": r["gaya"],
                        "durasi": round(float(r["durasi_detik"]), 2), "ref": r["teks"],
                        "n_inggris": sum(word_class(w) == "inggris" for w in ref_n),
                        "n_filler": sum(word_class(w) == "filler" for w in ref_n),
                        "audio": Path(r["file"]).name, "hasil": res})

    # Quick picks, chosen by rule (not by hand) so the demo cannot be cherry-picked silently.
    def pick(cands, keyfn, used):
        for s in sorted(cands, key=keyfn):
            if s["id"] not in used:
                used.add(s["id"])
                return s["id"]
    used: set[str] = set()
    gain = lambda s: s["hasil"]["small"]["wer"] - s["hasil"]["ft8"]["wer"]
    picks = [
        {"id": pick(samples, lambda s: (-gain(s), s["id"]), used), "judul": "Fine-tune paling membantu",
         "aturan": "selisih WER small - ft8 terbesar"},
        {"id": pick([s for s in samples if s["n_inggris"] >= 3], lambda s: (-s["n_inggris"], s["id"]), used),
         "judul": "Banyak istilah Inggris", "aturan": "kata Inggris/teknis terbanyak di kalimat acuan"},
        {"id": pick([s for s in samples if s["n_filler"] > 0], lambda s: (-s["n_filler"], s["id"]), used),
         "judul": "Ada filler (eee)", "aturan": "filler terbanyak di kalimat acuan"},
        {"id": pick(samples, lambda s: (-s["hasil"]["ft8"]["wer"], s["id"]), used), "judul": "Masih sulit untuk ft8",
         "aturan": "WER ft8 tertinggi"},
    ]

    # --- metrics -----------------------------------------------------------
    metrics = []
    for m in MODELS:
        k = m["key"]
        if k not in summaries:
            continue
        s = summaries[k]
        rows = [{"ref": by_id[i]["teks"], "hyp": runs[k][i]["hyp"]} for i in by_id]
        metrics.append({"key": k, "wer": s["wer_num"], "cer": s["cer_num"], "wer_tanpa_filler": wer_without_fillers(rows),
                        "S": s["S"], "D": s["D"], "I": s["I"], "rtf_median": s["rtf_median"],
                        "memori_mb": s.get("peak_memory_mb"), "per_kelas": class_errors(rows),
                        "kelompok": s["groups"], "run": m["run"]})

    fleurs = []
    for key, f in [("base", "20260923-041340_base-200"), ("small", "20260923-040951_small-200"),
                   ("medium", "20261129-004325_medium-200")]:
        s = json.loads((FLE / f"{f}.json").read_text(encoding="utf-8"))
        fleurs.append({"key": key, "wer": round(s.get("wer_num", s.get("wer")), 4), "run": f,
                       "rtf_median": s.get("rtf_median"), "memori_mb": s.get("peak_memory_mb")})

    # --- training (Kaggle) -------------------------------------------------
    training = []
    for m in MODELS:
        if "kaggle" not in m:
            continue
        j = json.loads((REK / m["kaggle"]).read_text(encoding="utf-8"))
        training.append({
            "key": m["key"], "own": m["own"], "menit": j["training"]["menit"], "config": j["config"], "versi": j["versi"],
            "dev_wer": j["training"]["dev_wer"],
            "loss": [{"step": h["step"], "loss": h["loss"], "lr": h["learning_rate"], "epoch": round(h.get("epoch", 0), 3)} for h in j["training"]["log"]],
            "sebelum": {k: v["wer"] for k, v in j["baseline"].items()},
            "sesudah": {k: v["wer"] for k, v in j["finetuned"].items()},
        })

    lab = {"models": [{k: v for k, v in m.items() if k not in ("run", "kaggle")} for m in MODELS if m["key"] in runs],
           "samples": samples, "picks": picks, "metrics": metrics, "fleurs": fleurs, "training": training,
           "uji": {"rekaman": len(samples), "pembicara": sorted({s["kode"] for s in samples}),
                   "menit": round(sum(s["durasi"] for s in samples) / 60, 1),
                   "kata": summaries[keys[0]]["ref_words"]}}

    # Different architecture (wav2vec2 CTC), shown in its own section, not in the Whisper grid.
    w2v = latest_run("w2v-xlsr-id-uji100")
    if w2v:
        s = json.loads((REK / f"{w2v}.json").read_text(encoding="utf-8"))
        rr = {r["id"]: r for r in csv.DictReader((REK / f"{w2v}.csv").open(encoding="utf-8"))}
        rows = [{"ref": by_id[i]["teks"], "hyp": rr[i]["hyp"]} for i in by_id]
        lab["pembanding"] = {
            "model": s["model"], "params_m": s["params_m"], "compute": s["compute"], "decoding": s["decoding"],
            "wer": s["wer_num"], "cer": s["cer_num"], "wer_tanpa_filler": wer_without_fillers(rows),
            "S": s["S"], "D": s["D"], "I": s["I"], "rtf_median": s["rtf_median"], "memori_mb": s["peak_memory_mb"],
            "per_kelas": class_errors(rows), "kelompok": s["groups"], "run": w2v,
            "contoh": [{"id": p["id"], "ref": by_id[p["id"]]["teks"], "hyp": rr[p["id"]]["hyp"],
                        "wer": float(rr[p["id"]]["wer_num"]), "align": align(by_id[p["id"]]["teks"], rr[p["id"]]["hyp"])}
                       for p in picks[:3]],
        }
        print(f"  w2v     WER {s['wer_num']:.3f}  CER {s['cer_num']:.3f}")

    (OUT / "audio").mkdir(parents=True, exist_ok=True)
    for s in samples:
        src = DATASET / "audio" / s["audio"]
        dst = OUT / "audio" / s["audio"]
        if not dst.exists() or dst.stat().st_size != src.stat().st_size:
            shutil.copy2(src, dst)
    (OUT / "lab.json").write_text(json.dumps(lab, ensure_ascii=False, separators=(",", ":")), encoding="utf-8")

    print(f"models: {keys}")
    print(f"samples: {len(samples)}  picks: {[p['id'] for p in picks]}")
    for x in metrics:
        print(f"  {x['key']:<7} WER {x['wer']:.3f}  tanpa filler {x['wer_tanpa_filler']:.3f}  "
              f"inggris {x['per_kelas']['inggris']['persen']:.1%}  indonesia {x['per_kelas']['indonesia']['persen']:.1%}  "
              f"filler {x['per_kelas'].get('filler', {}).get('persen', 0):.0%}")
    print(f"written {OUT / 'lab.json'}")


if __name__ == "__main__":
    main()
