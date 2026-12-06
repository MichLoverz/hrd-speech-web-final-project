# Rekaman tim — hasil evaluasi ASR

Data: rekaman kalimat wawancara IT dari situs perekam (`tools/recorder/`), diproses `tools/dataset/rekaman.py ingest`. Audio dan peta kode → nama **tidak** ada di repo (`services/data/rekaman/`, git-ignored). File di sini hanya memuat kode pembicara (S01, …), teks acuan dari `tools/recorder/kalimat.tsv`, dan hasil model.

Blok uji U1–U2 dibaca oleh pembicara yang tidak pernah ada di data latih, jadi angka di sini adil untuk model hasil fine-tune.

## Cara mengulang

```
services\.venv\Scripts\python.exe tools\rekaman_eval.py --model small
services\.venv\Scripts\python.exe tools\rekaman_eval.py --model medium
services\.venv\Scripts\python.exe tools\rekaman_eval.py --model services\models\whisper-small-hirenote --label small-ft-uji100
services\.venv\Scripts\python.exe tools\rekaman_errors.py <A.csv> <B.csv>
```

## 2026-12-07 — baseline sebelum fine-tune (ledger baris 22–23)

U1 + U2: 100 rekaman, 11,8 menit, 2 pembicara, perangkat dan ruangan milik pembicara sendiri.

| | WER | WER tanpa filler | CER | waktu CPU | memori puncak |
|---|---|---|---|---|---|
| `small` | 0,150 | 0,134 | 0,055 | 3,3 mnt | 750 MB |
| `medium` | **0,101** | **0,080** | **0,039** | 9,2 mnt | 1.848 MB |

Kata acuan yang salah (substitusi + hapus), dibagi per jenis (`2026-12-07_error-analysis-small-vs-medium.txt`):

| jenis | kata | `small` | `medium` |
|---|---|---|---|
| istilah Inggris/teknis | 115 | 28,7% | 16,5% |
| kata Indonesia | 968 | 10,3% | 6,1% |
| angka | 31 | 6,5% | 0% |
| filler (eee/eh/hmm) | 30 | 83% | 93% |

Batasan: kalimat dibaca, bukan wawancara spontan; hanya 2 pembicara uji; daftar istilah Inggris ditandai manual dari kosakata U1–U2. Sebagian "kesalahan" istilah adalah ejaan (test → tes, feature → fitur), bukan salah dengar.
