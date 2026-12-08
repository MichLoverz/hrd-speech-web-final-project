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

## 2026-12-07 — fine-tune pertama, 4 dari 8 blok latih (ledger baris 24)

Model: `openai/whisper-small` dilatih di Kaggle (GPU T4, 2000 step, batch 16, lr 1e-5, fp16, gradient checkpointing, ±80 menit) dengan FLEURS id train + 1.000 kalimat FLEURS en_us + blok L1, L2, L3, L6 diulang 4× (200 rekaman, 23,4 menit, 4 pembicara). Dikonversi ke CTranslate2 float16 dan dinilai di laptop dengan mesin yang sama seperti baris 22–23. Hasil Kaggle lengkap: `2026-12-07_kaggle-ft4-hasil.json`.

| U1 + U2 | WER | WER tanpa filler | istilah Inggris salah | kata Indonesia salah | filler tidak tertulis |
|---|---|---|---|---|---|
| `small` | 0,150 | 0,134 | 28,7% | 10,3% | 83% |
| `small` fine-tune (4 blok) | 0,128 | 0,127 | 32,2% | 9,6% | 17% |
| `medium` | **0,101** | **0,080** | **16,5%** | **6,1%** | 93% |

1. Penurunan WER hampir seluruhnya dari **filler**: model belajar menulis "eee" seperti label. Tanpa filler, perbaikannya kecil (0,134 → 0,127).
2. **Istilah Inggris tidak membaik.** 56 dari 115 kemunculan istilah di U1–U2 tidak pernah ada di 4 blok latih (antara lain Laravel, queue, login, SSL, backend), jadi model belum pernah mendengarnya. Model juga mulai menggabungkan kata ("RedLimit", "BruteForce").
3. Di Kaggle: FLEURS id test 0,159 → 0,122 (kemungkinan besar dari FLEURS id train), FLEURS en dev 0,066 → 0,077 (bahasa Inggris sedikit memburuk).
4. Kurva dev (FLEURS id): 0,151 di step 250, 0,138 di step 500, lalu mendatar 0,135–0,143 sampai step 2000; loss latih turun ke 0,002 (menghafal 200 kalimat).

Kesimpulan sementara: dengan 4 blok, fine-tune **belum** menyamai `medium` pada kata sungguhan. Ini uji coba; angka akhir menunggu 8 blok latih.

## 2026-12-08 — fine-tune dengan 7 blok latih (ledger baris 25)

Konfigurasi sama dengan baris 24 (2000 step, batch 16, lr 1e-5); yang berubah hanya data sendiri: blok L1–L6 dan L8 (349 rekaman, 40,6 menit, 7 pembicara). L7 tidak direkam; dataset ditutup di 9 ZIP. Hasil Kaggle: `2026-12-08_kaggle-ft7-hasil.json`.

| U1 + U2 | WER | WER tanpa filler | istilah Inggris salah | kata Indonesia salah | filler tidak tertulis | RTF |
|---|---|---|---|---|---|---|
| `small` | 0,150 | 0,134 | 28,7% | 10,3% | 83% | 0,28 |
| fine-tune 4 blok | 0,128 | 0,127 | 32,2% | 9,6% | 17% | 0,29 |
| **fine-tune 7 blok** | **0,118** | **0,117** | **23,5%** | **9,3%** | 17% | 0,29 |
| `medium` | 0,101 | 0,080 | 16,5% | 6,1% | 93% | 0,79 |

Istilah Inggris dipisah menurut ada tidaknya di teks latih 7 blok:

| | istilah ada di data latih (79) | istilah tidak ada (36) |
|---|---|---|
| `small` | 32% salah | 22% salah |
| fine-tune 7 blok | **22%** salah | 28% salah |
| `medium` | 19% salah | 11% salah |

1. Menambah blok latih dari 4 ke 7 membuat istilah Inggris mulai membaik (32,2% → 23,5%). Perbaikannya terjadi pada istilah yang **ada** di data latih, dan hampir menyamai `medium`. Istilah yang tidak pernah didengar justru sedikit memburuk: model mempelajari kosakata, bukan cara menebak istilah baru.
2. Tanpa filler, fine-tune 7 blok menutup sekitar sepertiga selisih `small`–`medium` (0,134 → 0,117; `medium` 0,080), dengan kecepatan tetap seperti `small` (RTF 0,29 vs 0,79).
3. Di Kaggle: FLEURS id test 0,159 → 0,126; FLEURS en dev 0,066 → 0,071 (penurunan bahasa Inggris lebih kecil daripada run 4 blok, 0,077).
4. Kurva dev mendatar setelah step 750 (0,142–0,147).

Analisis: `2026-12-08_error-analysis-small-vs-ft7.txt`, `…-ft7-vs-medium.txt`, `…-ft4-vs-ft7.txt`.

## 2026-12-09 — fine-tune dengan semua 8 blok latih (ledger baris 26)

Blok L7 akhirnya masuk (pembicara S10). Konfigurasi sama; data sendiri = L1–L8 (399 rekaman, 47,0 menit, 8 pembicara). Cakupan istilah uji oleh teks latih hanya naik 69% → 70%. Hasil Kaggle: `2026-12-09_kaggle-ft8-hasil.json`.

| U1 + U2 | WER | WER tanpa filler | istilah Inggris salah | kata Indonesia salah | RTF |
|---|---|---|---|---|---|
| `small` | 0,150 | 0,134 | 28,7% | 10,3% | 0,28 |
| fine-tune 7 blok | 0,118 | 0,117 | 23,5% | 9,3% | 0,29 |
| **fine-tune 8 blok** | **0,108** | **0,107** | 25,2% | **8,0%** | 0,31 |
| `medium` | 0,101 | 0,080 | 16,5% | 6,1% | 0,79 |

Istilah Inggris menurut ada tidaknya di teks latih 8 blok: ada (81 kemunculan) — `small` 31%, fine-tune 8 blok **20%**, `medium` 19%; tidak ada (34) — `small` 24%, fine-tune 7 blok 29%, fine-tune 8 blok **38%**, `medium` 12%.

1. Perbaikan dari 7 ke 8 blok terutama pada kata Indonesia (9,3% → 8,0%); WER keseluruhan 0,118 → 0,108 (11 kesalahan lebih sedikit dari 1.144 kata, jadi selisihnya kecil dan masih bisa dipengaruhi kebetulan).
2. Istilah yang ada di data latih kini setara `medium` (20% vs 19%). Istilah yang tidak pernah didengar makin buruk (38%; hanya 34 kemunculan, jadi angkanya kasar). Untuk wawancara sungguhan dengan istilah baru, `initial_prompt` dari pertanyaan lowongan tetap diperlukan.
3. Menjadi model live (ADR-016: lebih baik dari fine-tune 7 blok di U1–U2).
