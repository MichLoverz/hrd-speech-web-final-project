"""
Error analysis of two tools/rekaman_eval.py runs on the same recordings (A vs B).

    python tools/rekaman_errors.py <A.csv> <B.csv>

Splits reference words into English/technical terms, numbers, fillers
(eee/eh/hmm) and Indonesian words, and reports how many of each were
substituted or deleted, which English terms failed and what they became, and
WER with fillers removed from both sides. The English-term list below was
tagged by hand from the U1-U2 vocabulary (2026-12-07); extend it when new
blocks are scored.
"""
from pathlib import Path
import os
os.chdir(Path(__file__).resolve().parent.parent)
import csv, sys, collections
sys.path.insert(0, 'tools')
import jiwer
from wer_eval import normalise

EN = set("""airflow api autoscaling backend backup brute cache call chat chrome cloud cloudnya cpu database databasenya
debuggingnya deploynya developer docker endpoint engineering error errornya feature firefox first flag flaky force form
gateway google hackathon image index ip laravel leak learning library limit live log login machine meeting merge
migrationnya mobile memory openapi pair password payment pipeline planning postgresql postmortem production programming
pull queue rate refresh registry request restart retrospective review rollback run safari sandbox script server servernya
slack sprint sql ssl standup tag test token transaction worker""".split())
FILL = {"eee", "eh", "hmm"}

def cat(w):
    if any(ch.isdigit() for ch in w): return "angka"
    if w in FILL: return "filler"
    if w in EN: return "inggris"
    return "indonesia"

def analyse(path):
    rows = list(csv.DictReader(open(path, encoding='utf-8')))
    tot, err = collections.Counter(), collections.Counter()
    ins = 0
    subs = collections.defaultdict(collections.Counter)  # ref word -> hyp
    per_utt = {}
    for r in rows:
        ref, hyp = normalise(r['ref'], numbers=True), normalise(r['hyp'], numbers=True)
        rw, hw = ref.split(), hyp.split()
        out = jiwer.process_words(ref, hyp if hyp else "<kosong>")
        bad = set()
        for ch in out.alignments[0]:
            if ch.type in ("substitute", "delete"):
                for k in range(ch.ref_start_idx, ch.ref_end_idx):
                    bad.add(k)
                    got = " ".join(hw[ch.hyp_start_idx:ch.hyp_end_idx]) if ch.type == "substitute" else "∅"
                    if ch.type == "substitute" and ch.ref_end_idx - ch.ref_start_idx == ch.hyp_end_idx - ch.hyp_start_idx:
                        got = hw[ch.hyp_start_idx + (k - ch.ref_start_idx)]
                    subs[rw[k]][got] += 1
            elif ch.type == "insert":
                ins += ch.hyp_end_idx - ch.hyp_start_idx
        for k, w in enumerate(rw):
            c = cat(w); tot[c] += 1
            if k in bad: err[c] += 1
        per_utt[r['id']] = (r, bad, rw)
    return rows, tot, err, ins, subs, per_utt

S = analyse(sys.argv[1])
M = analyse(sys.argv[2])
print(f"{'kelompok':<11}{'kata':>6}{'A salah':>14}{'B salah':>15}")
for c in ("inggris", "angka", "filler", "indonesia"):
    t = S[1][c]
    print(f"{c:<11}{t:>6}{S[2][c]:>7} ({S[2][c]/t:5.1%}){M[2][c]:>8} ({M[2][c]/t:5.1%})")
print(f"{'sisipan':<11}{'':>6}{S[3]:>14}{M[3]:>15}")
print(f"\nbagian dari semua kata salah (S+D): A", {c: f"{S[2][c]/sum(S[2].values()):.0%}" for c in S[2]},
      " B", {c: f"{M[2][c]/sum(M[2].values()):.0%}" for c in M[2]})

print("\n== istilah Inggris yang salah (ref -> A | B)")
words = sorted({w for w in S[4] if cat(w) == "inggris"} | {w for w in M[4] if cat(w) == "inggris"},
               key=lambda w: -(sum(S[4][w].values()) + sum(M[4][w].values())))
for w in words:
    print(f"  {w:<16} {dict(S[4][w]) or '-'}  |  {dict(M[4][w]) or '-'}")
print("\n== angka yang salah")
for w in sorted({w for w in list(S[4]) + list(M[4]) if cat(w) == "angka"}):
    print(f"  {w:<10} {dict(S[4][w]) or '-'}  |  {dict(M[4][w]) or '-'}")
print("\n== filler")
for w in FILL:
    print(f"  {w:<6} tot {S[1]['filler'] and sum(1 for r in S[5].values() for x in r[2] if x==w)}  small {dict(S[4][w])}  medium {dict(M[4][w])}")
print("\n== 15 kata Indonesia paling sering salah (A)")
ind = sorted([w for w in S[4] if cat(w) == "indonesia"], key=lambda w: -sum(S[4][w].values()))[:15]
for w in ind:
    print(f"  {w:<16} {dict(S[4][w])}  |  medium {dict(M[4][w]) or '-'}")

# worst utterances for small
print("\n== 8 kalimat terburuk A (wer) dengan B")
mrows = {r['id']: r for r in M[0]}
for r in sorted(S[0], key=lambda r: -float(r['wer_num']))[:8]:
    m = mrows[r['id']]
    print(f"[{r['id']} {r['kode']} {r['gaya']}] s={r['wer_num']} m={m['wer_num']}\n  REF {r['ref']}\n  SML {r['hyp']}\n  MED {m['hyp']}")

print("\n== WER tanpa filler (eee/eh/hmm dibuang dari acuan dan hasil)")
from wer_eval import score_corpus
def strip(t): return " ".join(w for w in normalise(t, numbers=True).split() if w not in FILL)
for name, X in (("A", S), ("B", M)):
    rows = X[0]
    a = score_corpus([r['ref'] for r in rows], [r['hyp'] for r in rows], numbers=True).wer
    b = score_corpus([strip(r['ref']) for r in rows], [strip(r['hyp']) for r in rows], numbers=True).wer
    lis = [r for r in rows if r['gaya'] == 'lisan']
    c = score_corpus([strip(r['ref']) for r in lis], [strip(r['hyp']) for r in lis], numbers=True).wer
    print(f"  {name:<7} dengan filler {a:.4f}  tanpa filler {b:.4f}  (lisan tanpa filler {c:.4f})")
