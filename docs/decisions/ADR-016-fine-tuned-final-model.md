# ADR-016: Model transkrip final = `small` hasil fine-tune; re-transkripsi `medium` tidak dibangun

Tanggal: 2026-12-08 (diperbarui 2026-12-09) · Status: diterima

## Konteks

Transkrip final saat wawancara live memakai Whisper `small`; `base` hanya untuk teks pratinjau. Pada 2026-11-29 diusulkan agar `medium` mentranskrip ulang wawancara yang sudah selesai karena lebih akurat (FLEURS: WER 0,091 vs 0,159). Mahasiswa menilai usulan itu mahal: waktu tunggu ±1× durasi wawancara di CPU, +1,1 GB RAM, dan berebut CPU dengan wawancara live. Keputusan ditunda sampai hasil fine-tune `small` dengan rekaman tim sendiri (mata kuliah Deep Learning) keluar.

Hasil di blok uji U1–U2 (pembicara yang tidak pernah ada di data latih, mesin sama dengan aplikasi; ledger baris 22–26):

| | WER | tanpa filler | istilah Inggris salah | RTF |
|---|---|---|---|---|
| `small` | 0,150 | 0,134 | 28,7% | 0,28 |
| `small` fine-tune 7 blok | 0,118 | 0,117 | 23,5% | 0,29 |
| `medium` | 0,101 | 0,080 | 16,5% | 0,79 |
| `small` fine-tune 8 blok (2026-12-09) | 0,108 | 0,107 | 25,2% | 0,31 |

## Keputusan

1. **Transkrip final live memakai `small` hasil fine-tune** — sejak 2026-12-09 versi 8 blok (`services/models/whisper-small-hirenote-ft8`; sebelumnya 7 blok, `…-ft7`), dipilih lewat `HIRENOTE_FINAL_MODEL` di `services/.env` (dibuat 2026-12-07). Lebih akurat di semua jenis kata dengan kecepatan yang sama, jadi tidak ada biaya tambahan saat live maupun di server.
2. **Re-transkripsi `medium` sesudah wawancara tidak dibangun.** `medium` masih lebih akurat (tanpa filler 0,080 vs 0,117), tetapi kelebihannya tidak sebanding dengan waktu tunggu HRD dan kebutuhan CPU/RAM di server deployment yang kecil. Penolakan ide yang sama pada 2026-09-23 tetap berlaku. `medium` tetap dipakai sebagai pembanding di eksperimen.
3. **Partial tetap `base`** tanpa fine-tune. Teks pratinjau tidak disimpan.

## Akibat

- Model fine-tune menulis filler ("eee") seperti label datanya (filler yang tidak tertulis turun dari 83% ke 17%). Hitungan kata pengisi di metrik cara bicara (ADR-014) menjadi lebih mendekati kenyataan, tetapi **tidak sebanding dengan sesi sebelum pergantian**. Sesi lama dan baru bisa dibedakan dari kolom `asr_model` tiap segmen (`faster-whisper/whisper-small-hirenote-ft7/int8`).
- Perbaikan istilah terjadi pada istilah yang ada di data latih (32% → 22% salah); istilah yang tidak pernah didengar tidak membaik. Istilah per lowongan tetap bisa dibantu lewat `initial_prompt` dari pertanyaan wawancara.
- Angka diukur pada kalimat yang dibacakan. Perlu dicek pada wawancara spontan (tes dua orang) sebelum dianggap final.
- Folder model tidak masuk git (±465 MB); di server harus diunggah terpisah.

## Mengganti atau mengembalikan

- Kembali ke `small`: kosongkan `HIRENOTE_FINAL_MODEL` di `services/.env`, jalankan ulang service.
- Model baru (misalnya bila blok L7 masuk): ingest + pack, versi baru dataset Kaggle, jalankan notebook, konversi, ukur dengan `tools/rekaman_eval.py` dan `tools/rekaman_errors.py`; ganti baris `.env` hanya bila lebih baik di U1–U2.

## Pembaruan 2026-12-09

Blok L7 masuk; model 8 blok lebih baik dari 7 blok di U1–U2 (WER 0,108 vs 0,118, terutama kata Indonesia), jadi menjadi model live sesuai aturan di atas. Istilah yang tidak pernah didengar justru lebih sering salah (38% vs 29%, sampel kecil), jadi uji di wawancara sungguhan tetap diperlukan.
