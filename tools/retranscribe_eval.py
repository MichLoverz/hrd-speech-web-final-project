"""
Is re-transcribing with `medium` worth it, and can we re-transcribe only part of it?

    python tools/retranscribe_eval.py <small.csv> <medium.csv>

Both CSVs come from tools/fleurs_eval.py on the SAME utterances (same --seed and
--limit), run one after the other on an otherwise idle machine. Each utterance
stands in for one live segment: the question is what happens when `medium`
re-transcribes a segment that `small` already transcribed live.

Reports
  1. corpus WER/CER of small vs medium, and the CPU time each needed;
  2. a cost model per call (inference_ms = fixed + per_second * duration), because
     Whisper pads every input to 30 s and interview segments are shorter than
     FLEURS sentences -- the FLEURS RTF alone would understate the interview cost;
  3. selective re-transcription: send only the X% of segments where `small` was
     least confident (lowest avg_logprob) to `medium`, keep `small` for the rest.
     Compared with picking X% at random (the baseline confidence has to beat)
     and with an oracle that knows the true errors (the ceiling).

What it cannot tell: how this behaves on spontaneous interview speech. FLEURS is
clean read speech. The numbers here size the trade-off; they do not replace a
measurement on real interviews.
"""

from __future__ import annotations

import csv
import random
import statistics
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
sys.path.insert(0, str(ROOT / "tools"))
from wer_eval import score, score_corpus  # noqa: E402

FRACTIONS = [0, 10, 20, 30, 40, 50, 60, 70, 80, 90, 100]
RANDOM_DRAWS = 500


def load(path: str) -> dict[str, dict]:
    with open(path, encoding="utf-8") as f:
        return {r["filename"]: r for r in csv.DictReader(f)}


def fit(rows: list[dict]) -> tuple[float, float]:
    """Least squares inference_ms = a + b * duration_s."""
    xs = [float(r["duration_s"]) for r in rows]
    ys = [float(r["inference_ms"]) for r in rows]
    mx, my = statistics.fmean(xs), statistics.fmean(ys)
    b = sum((x - mx) * (y - my) for x, y in zip(xs, ys)) / sum((x - mx) ** 2 for x in xs)
    return my - b * mx, b


def spearman(a: list[float], b: list[float]) -> float:
    def ranks(v):
        order = sorted(range(len(v)), key=lambda i: v[i])
        r = [0.0] * len(v)
        i = 0
        while i < len(order):
            j = i
            while j + 1 < len(order) and v[order[j + 1]] == v[order[i]]:
                j += 1
            for k in range(i, j + 1):
                r[order[k]] = (i + j) / 2
            i = j + 1
        return r
    ra, rb = ranks(a), ranks(b)
    ma, mb = statistics.fmean(ra), statistics.fmean(rb)
    cov = sum((x - ma) * (y - mb) for x, y in zip(ra, rb))
    return cov / (sum((x - ma) ** 2 for x in ra) * sum((y - mb) ** 2 for y in rb)) ** 0.5


def main() -> None:
    if len(sys.argv) != 3:
        sys.exit(__doc__)
    small, medium = load(sys.argv[1]), load(sys.argv[2])
    keys = sorted(set(small) & set(medium))
    if len(keys) != len(small) or len(keys) != len(medium):
        print(f"warning: only {len(keys)} utterances in common ({len(small)} small, {len(medium)} medium)")
    S = [small[k] for k in keys]
    M = [medium[k] for k in keys]
    refs = [r["ref"] for r in S]
    n = len(keys)

    # ---- 1. accuracy and time
    print(f"utterances {n}, audio {sum(float(r['duration_s']) for r in S) / 60:.1f} min\n")
    print(f"{'':10}{'WER':>8}{'CER':>8}{'CPU min':>9}{'RTF':>7}")
    for name, rows in (("small", S), ("medium", M)):
        sc = score_corpus(refs, [r["hyp"] for r in rows], numbers=True)
        cpu = sum(float(r["inference_ms"]) for r in rows) / 1000
        audio = sum(float(r["duration_s"]) for r in rows)
        print(f"{name:10}{sc.wer:8.4f}{sc.cer:8.4f}{cpu / 60:9.1f}{cpu / audio:7.3f}")

    # ---- 2. per-call cost model and interview projection
    print("\ncost per call: inference_ms = fixed + per_s * duration_s")
    models = {}
    for name, rows in (("small", S), ("medium", M)):
        a, b = fit(rows)
        models[name] = (a, b)
        print(f"  {name:7} fixed {a:7.0f} ms   per audio second {b:6.0f} ms")
    print("\nprojected re-transcription time for 30 min of speech, by typical segment length:")
    for seg_s in (3, 5, 8, 12):
        calls = 30 * 60 / seg_s
        a, b = models["medium"]
        total = calls * (a + b * seg_s) / 1000 / 60
        print(f"  segments of {seg_s:>2} s -> {calls:4.0f} calls -> medium {total:5.1f} min")

    # ---- 3. selective re-transcription
    if any(r.get("avg_logprob") in (None, "") for r in S):
        sys.exit("\nsmall CSV has no avg_logprob column (made before 2026-11-29); rerun fleurs_eval.py for part 3.")
    lp = [float(r["avg_logprob"]) for r in S]
    # Corpus WER is summed errors over summed reference words, so per-utterance error
    # counts are enough to score any mix of small and medium exactly, without re-aligning.
    s_sc = [score(r["ref"], r["hyp"], numbers=True) for r in S]
    m_sc = [score(r["ref"], r["hyp"], numbers=True) for r in M]
    s_err = [x.substitutions + x.deletions + x.insertions for x in s_sc]
    m_err = [x.substitutions + x.deletions + x.insertions for x in m_sc]
    ref_words = sum(x.ref_words for x in s_sc)
    gain = [s_err[i] - m_err[i] for i in range(n)]
    dur = [float(r["duration_s"]) for r in S]
    total_dur = sum(dur)
    print(f"\nspearman(small avg_logprob, small per-utterance WER) = {spearman(lp, [x.wer for x in s_sc]):+.3f}"
          "   (negative = lower confidence goes with more errors)")
    print(f"spearman(small avg_logprob, errors medium removes)     = {spearman(lp, gain):+.3f}"
          "   (negative = medium helps most where small was unsure)")
    print(f"utterances where medium is better / same / worse: "
          f"{sum(g > 0 for g in gain)} / {sum(g == 0 for g in gain)} / {sum(g < 0 for g in gain)}")

    def corpus_wer(chosen: set[int]) -> float:
        return sum(m_err[i] if i in chosen else s_err[i] for i in range(n)) / ref_words

    by_conf = sorted(range(n), key=lambda i: lp[i])                  # least confident first
    by_oracle = sorted(range(n), key=lambda i: -gain[i])             # biggest true gain first
    rng = random.Random(20261129)
    print(f"\n{'re-transcribed':>15}{'audio %':>9}{'confidence':>12}{'random':>9}{'oracle':>9}")
    for f in FRACTIONS:
        k = round(n * f / 100)
        conf = set(by_conf[:k])
        rand = statistics.fmean(corpus_wer(set(rng.sample(range(n), k))) for _ in range(RANDOM_DRAWS if 0 < k < n else 1))
        audio_pct = 100 * sum(dur[i] for i in conf) / total_dur
        print(f"{f:>14}%{audio_pct:9.0f}{corpus_wer(conf):12.4f}{rand:9.4f}{corpus_wer(set(by_oracle[:k])):9.4f}")


if __name__ == "__main__":
    main()
