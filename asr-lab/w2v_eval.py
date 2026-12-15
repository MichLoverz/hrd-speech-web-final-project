r"""
WER of a wav2vec2 CTC model on the same held-out recordings as tools/rekaman_eval.py.

    asr-lab\.venv-w2v\Scripts\python.exe asr-lab\w2v_eval.py
    asr-lab\.venv-w2v\Scripts\python.exe asr-lab\w2v_eval.py --model indonesian-nlp/wav2vec2-large-xlsr-indonesian

A different architecture for the Deep Learning comparison: encoder-only
Transformer with a CTC head (one character per 20 ms frame, greedy decoding,
no language model) instead of Whisper's encoder-decoder. Runs in its own venv
because it needs PyTorch, which services/ deliberately avoids.

Same test set, same normaliser (tools/wer_eval.py), same output format and
folder as rekaman_eval.py, so asr-lab/build_data.py reads it like any other run.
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

from fleurs_eval import load_audio                      # noqa: E402
from wer_eval import normalise, score, score_corpus     # noqa: E402

DATASET = ROOT / "services" / "data" / "rekaman" / "dataset"
OUT_DIR = ROOT / "docs" / "experiments" / "raw" / "rekaman"


def peak_mb() -> float | None:
    try:
        import psutil
        mi = psutil.Process().memory_info()
        return round(getattr(mi, "peak_wset", mi.rss) / 2**20, 1)
    except Exception:
        return None


def main() -> None:
    p = argparse.ArgumentParser()
    p.add_argument("--model", default="indonesian-nlp/wav2vec2-large-xlsr-indonesian")
    p.add_argument("--threads", type=int, default=0, help="0 = all logical cores (same as the Whisper runs)")
    p.add_argument("--label", default="w2v-xlsr-id-uji100")
    a = p.parse_args()

    import torch
    from transformers import Wav2Vec2ForCTC, Wav2Vec2Processor

    threads = a.threads or (os.cpu_count() or 4)
    torch.set_num_threads(threads)
    rows = [r for r in csv.DictReader((DATASET / "metadata.csv").open(encoding="utf-8")) if r["set"] == "uji"]

    t0 = time.time()
    processor = Wav2Vec2Processor.from_pretrained(a.model)
    model = Wav2Vec2ForCTC.from_pretrained(a.model).eval()
    load_s = round(time.time() - t0, 2)
    n_params = sum(x.numel() for x in model.parameters())
    print(f"loaded {a.model} ({n_params/1e6:.0f}M params, float32, {threads} threads) in {load_s}s")

    refs, hyps, details = [], [], []
    audio_s = infer_s = 0.0
    with torch.inference_mode():
        for i, r in enumerate(rows, 1):
            audio = load_audio(DATASET / r["file"])
            started = time.time()
            inputs = processor(audio, sampling_rate=16_000, return_tensors="pt")
            logits = model(inputs.input_values).logits
            text = processor.batch_decode(torch.argmax(logits, dim=-1))[0].strip()
            ms = int((time.time() - started) * 1000)
            dur = len(audio) / 16_000
            audio_s += dur
            infer_s += ms / 1000
            refs.append(r["teks"])
            hyps.append(text)
            details.append({"id": r["id"], "kode": r["kode"], "blok": r["blok"], "peran": r["peran"], "gaya": r["gaya"],
                            "duration_s": round(dur, 2), "inference_ms": ms, "rtf": round(ms / 1000 / dur, 3),
                            "wer_num": round(score(r["teks"], text, numbers=True).wer, 4), "avg_logprob": None,
                            "ref_words": len(normalise(r["teks"], numbers=True).split()), "ref": r["teks"], "hyp": text})
            if i % 10 == 0 or i == len(rows):
                print(f"  {i}/{len(rows)}", end="\r", flush=True)
    print()

    def corpus(sub):
        s = score_corpus([d["ref"] for d in sub], [d["hyp"] for d in sub], numbers=True)
        return {"n": len(sub), "ref_words": s.ref_words, "wer_num": round(s.wer, 4), "cer_num": round(s.cer, 4)}

    groups = {f"{k}={v}": corpus([d for d in details if d[k] == v])
              for k in ("blok", "peran", "gaya") for v in sorted({d[k] for d in details})}
    raw, num = score_corpus(refs, hyps, numbers=False), score_corpus(refs, hyps, numbers=True)
    rtfs = sorted(d["rtf"] for d in details)
    summary = {"label": a.label, "model": a.model, "compute": "float32 (PyTorch CPU)", "threads": threads, "set": "uji",
               "params_m": round(n_params / 1e6), "decoding": "CTC greedy, no language model",
               "utterances": len(rows), "speakers": sorted({r["kode"] for r in rows}), "ref_words": num.ref_words,
               "audio_seconds": round(audio_s, 1), "inference_seconds": round(infer_s, 1),
               "rtf_median": rtfs[len(rtfs) // 2], "rtf_overall": round(infer_s / audio_s, 3),
               "wer_raw": round(raw.wer, 4), "wer_num": round(num.wer, 4), "cer_raw": round(raw.cer, 4),
               "cer_num": round(num.cer, 4), "S": num.substitutions, "D": num.deletions, "I": num.insertions,
               "groups": groups, "load_seconds": load_s, "peak_memory_mb": peak_mb(),
               "versions": {"torch": torch.__version__, "transformers": __import__("transformers").__version__}}
    print(json.dumps({k: summary[k] for k in ("wer_raw", "wer_num", "cer_num", "S", "D", "I", "rtf_median", "peak_memory_mb")}))

    stamp = time.strftime("%Y%m%d-%H%M%S")
    (OUT_DIR / f"{stamp}_{a.label}.json").write_text(json.dumps(summary, indent=2, ensure_ascii=False), encoding="utf-8")
    with (OUT_DIR / f"{stamp}_{a.label}.csv").open("w", newline="", encoding="utf-8") as f:
        w = csv.DictWriter(f, fieldnames=list(details[0].keys()))
        w.writeheader()
        w.writerows(details)
    print(f"written {OUT_DIR / f'{stamp}_{a.label}.csv'}")


if __name__ == "__main__":
    main()
