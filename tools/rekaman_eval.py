"""
WER on the team's own interview-sentence recordings (test blocks U1-U2 by default).

    python tools/rekaman_eval.py --model small
    python tools/rekaman_eval.py --model medium
    python tools/rekaman_eval.py --model services/models/whisper-small-hirenote --label small-ft

Same engine path (faster-whisper, int8, CPU, final lane, no initial_prompt) and
the same normaliser as tools/fleurs_eval.py, so the numbers sit beside the
FLEURS rows in asr-runs.csv. The difference is the audio: IT interview
sentences with English terms, read by speakers the fine-tuned model never
heard in training (rekaman.py keeps test speakers out of the training set).

Input is the dataset written by `tools/dataset/rekaman.py ingest`
(services/data/rekaman/dataset/metadata.csv). Output rows carry speaker codes
(S01...), never names.
"""

from __future__ import annotations

import argparse
import csv
import json
import os
import sys
import time
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
sys.path.insert(0, str(ROOT / "tools"))
sys.path.insert(0, str(ROOT / "services"))

from fleurs_eval import load_audio, peak_memory_mb          # noqa: E402
from wer_eval import normalise, score, score_corpus        # noqa: E402

DATASET = ROOT / "services" / "data" / "rekaman" / "dataset"
OUT_DIR = ROOT / "docs" / "experiments" / "raw" / "rekaman"


def main() -> None:
    p = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    p.add_argument("--model", default="small", help="small | medium | path to a CTranslate2 model folder")
    p.add_argument("--compute", default="int8")
    p.add_argument("--threads", type=int, default=0, help="0 = all logical cores")
    p.add_argument("--set", default="uji", choices=["uji", "latih"], help="which part of the dataset to score")
    p.add_argument("--label", default=None, help="name for the output files")
    a = p.parse_args()

    meta_path = DATASET / "metadata.csv"
    if not meta_path.exists():
        sys.exit(f"missing {meta_path}\nrun: python tools/dataset/rekaman.py ingest")
    with meta_path.open(encoding="utf-8") as f:
        rows = [r for r in csv.DictReader(f) if r["set"] == a.set]
    if not rows:
        sys.exit(f"no '{a.set}' rows in {meta_path}")
    model_name = Path(a.model).name if os.sep in a.model or "/" in a.model else a.model
    label = a.label or f"{model_name}-{a.set}{len(rows)}"

    from app.asr.engine import WhisperEngine
    from app.config import AsrConfig

    config = AsrConfig(model_size=a.model, partial_model_size=None, compute_type=a.compute,
                       cpu_threads=a.threads or (os.cpu_count() or 4), language="id")
    print(f"loading {a.model}/{a.compute} on {config.cpu_threads} threads ...", end=" ", flush=True)
    engine = WhisperEngine(config)
    print(f"{engine.load_seconds}s")
    blocks = sorted({r["blok"] for r in rows})
    print(f"scoring {len(rows)} recordings, set={a.set}, blocks {', '.join(blocks)}\n")

    refs, hyps, details = [], [], []
    audio_s = infer_s = 0.0
    t_start = time.time()
    for i, r in enumerate(rows, 1):
        audio = load_audio(DATASET / r["file"])
        t = engine.transcribe(audio, final=True)
        refs.append(r["teks"])
        hyps.append(t.text)
        dur = len(audio) / 16_000
        audio_s += dur
        infer_s += t.inference_ms / 1000
        one = score(r["teks"], t.text, numbers=True)
        details.append({"id": r["id"], "kode": r["kode"], "blok": r["blok"], "peran": r["peran"], "gaya": r["gaya"],
                        "duration_s": round(dur, 2), "inference_ms": t.inference_ms, "rtf": t.real_time_factor,
                        "wer_num": round(one.wer, 4),
                        "avg_logprob": None if t.avg_logprob is None else round(t.avg_logprob, 4),
                        "ref_words": len(normalise(r["teks"], numbers=True).split()),
                        "ref": r["teks"], "hyp": t.text})
        if i % 10 == 0 or i == len(rows):
            print(f"  {i}/{len(rows)}  audio {audio_s/60:.1f} min  elapsed {(time.time()-t_start)/60:.1f} min",
                  end="\r", flush=True)
    print()

    def corpus(sub: list[dict]) -> dict:
        s = score_corpus([d["ref"] for d in sub], [d["hyp"] for d in sub], numbers=True)
        return {"n": len(sub), "ref_words": s.ref_words, "wer_num": round(s.wer, 4), "cer_num": round(s.cer, 4)}

    groups = {}
    for key in ("blok", "peran", "gaya"):
        for v in sorted({d[key] for d in details}):
            groups[f"{key}={v}"] = corpus([d for d in details if d[key] == v])

    raw = score_corpus(refs, hyps, numbers=False)
    num = score_corpus(refs, hyps, numbers=True)
    rtfs = sorted(d["rtf"] for d in details)
    summary = {
        "label": label, "model": a.model, "compute": a.compute, "threads": config.cpu_threads, "set": a.set,
        "utterances": len(rows), "speakers": sorted({r["kode"] for r in rows}), "ref_words": num.ref_words,
        "audio_seconds": round(audio_s, 1), "inference_seconds": round(infer_s, 1),
        "rtf_median": rtfs[len(rtfs) // 2], "rtf_overall": round(infer_s / audio_s, 3),
        "wer_raw": round(raw.wer, 4), "wer_num": round(num.wer, 4),
        "cer_raw": round(raw.cer, 4), "cer_num": round(num.cer, 4),
        "S": num.substitutions, "D": num.deletions, "I": num.insertions,
        "groups": groups, "load_seconds": engine.load_seconds, "peak_memory_mb": peak_memory_mb(),
    }

    print(f"\n{'utterances':<22}{summary['utterances']}")
    print(f"{'audio':<22}{audio_s/60:.1f} min")
    print(f"{'WER raw':<22}{summary['wer_raw']:.4f}")
    print(f"{'WER + numbers':<22}{summary['wer_num']:.4f}")
    print(f"{'CER + numbers':<22}{summary['cer_num']:.4f}")
    print(f"{'S / D / I':<22}{num.substitutions} / {num.deletions} / {num.insertions}")
    print(f"{'RTF overall':<22}{summary['rtf_overall']}")
    for k, g in groups.items():
        print(f"  {k:<20}{g['wer_num']:.4f}  (n={g['n']})")

    OUT_DIR.mkdir(parents=True, exist_ok=True)
    stamp = time.strftime("%Y%m%d-%H%M%S")
    (OUT_DIR / f"{stamp}_{label}.json").write_text(json.dumps(summary, indent=2, ensure_ascii=False), encoding="utf-8")
    csv_path = OUT_DIR / f"{stamp}_{label}.csv"
    with csv_path.open("w", newline="", encoding="utf-8") as f:
        w = csv.DictWriter(f, fieldnames=list(details[0].keys()))
        w.writeheader()
        w.writerows(details)
    print(f"\nwritten: {csv_path}\n         {OUT_DIR / f'{stamp}_{label}.json'}")


if __name__ == "__main__":
    main()
