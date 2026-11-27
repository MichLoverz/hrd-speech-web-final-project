# 2026-11-27 — Perbandingan LLM kartu skor: Claude Sonnet 5.5 vs DeepSeek V4 Pro

**Data uji, `for_report = no` untuk penilaian kualitas.** Sesi #5 sama dengan eksperimen 2026-10-07 (keluaran ASR `small` dari mahasiswa membaca naskah-01/02, satu pertanyaan sengaja kosong). Ini bacaan, bukan wawancara. Angka biaya, latensi, stabilitas, dan keaslian kutipan sah sebagai pengukuran pipeline. Angka skor **tidak** bisa dipakai untuk menyatakan model mana yang menilai lebih benar, karena tidak ada penilaian manusia yang sahih (lihat bagian terakhir).

- Perintah: `php artisan hirenote:scorecard-compare 5 --model=anthropic/claude-sonnet-5.5 --model=deepseek/deepseek-v4-pro --runs=3`
- Tidak ada yang ditulis ke database: kartu skor sesi #5 (Gemini, 2026-10-07), statusnya, dan `scorecard_runs` dicek tidak berubah.
- OpenRouter, `data_collection: deny`, temperature 0,2, reasoning `low`, prompt `v1`, kondisi penuh (bukan retrieval).
- Harga saat itu (OpenRouter `/api/v1/models`): Sonnet 5.5 $2 / $10 per juta token masuk/keluar; DeepSeek V4 Pro $0,855 / $1,523 (naik dari $0,443 / $0,885 pada 2026-10-20).
- Data mentah lengkap (skor, kutipan, verifikasi, token, biaya per run): `2026-11-27_135732_llm-compare_sesi5.json`.

## Hasil

| Model | Teknis | Pemecahan masalah | Komunikasi | Kerja tim |
|---|---|---|---|---|
| Sonnet 5.5, run 1–3 | 8 · 7,5 · 8 | 5,5 · 5 · 5,5 | – · – · – | 3 · 2,5 · 3 |
| DeepSeek V4 Pro, run 1–3 | 7,5 · 7,5 · 8 | 6,5 · 7,5 · 7,5 | – · – · – | **5 · – · 2,5** |

| Model | Kutipan | Exact | Lainnya | Token masuk / keluar (rata-rata) | Reasoning | Latensi | Biaya per run |
|---|---|---|---|---|---|---|---|
| Sonnet 5.5 | 23 | 23 (100%) | 0 | 3106 / 1464 | 0 | 10–12 s | $0,021 |
| DeepSeek V4 Pro | 14 | 9 (64%) | 2 normalized, 3 fuzzy | 1622 / 3993 | 1.000–4.600 | 35–99 s | $0,008 |

Total biaya 6 run: **$0,086**.

## Bacaan

1. **Sonnet stabil, DeepSeek tidak, tepat di kriteria yang paling sulit.** Jawaban code review (Kerja tim) adalah bagian transkrip yang rusak parah. Sonnet konsisten memberi 2,5–3 dan di ketiga run menyebut bahwa transkripsinya rusak sehingga maknanya tidak pasti, sesuai aturan prompt ("kalau terlalu rusak, katakan, jangan menebak"). DeepSeek memberi **5, lalu "tidak ada bukti", lalu 2,5** untuk input yang sama. Rentang 2,5 poin pada skala 0–10 terlalu besar untuk dipakai HRD.
2. **Sonnet menyalin kutipan persis; DeepSeek mengubahnya sedikit.** Semua 23 kutipan Sonnet `exact`. Tiga kutipan DeepSeek `fuzzy` karena model menambah salah ketik sendiri saat menyalin (`serig`, `lalau`, `2-3nya` untuk `23nya`), dan dua `normalized` (beda huruf besar/tanda baca). Semuanya masih ditemukan di transkrip, jadi tidak ada yang dikarang, tetapi aturan "salin persis" lebih dipatuhi Sonnet. Penjelasan DeepSeek juga memuat salah ketik (`conttoh`, `kesedian`).
3. **Komunikasi diberi "tidak ada bukti" oleh kedua model di semua run**, benar karena pertanyaan tentang API sengaja tidak dijawab.
4. **DeepSeek tiga kali lebih murah tetapi enam kali lebih lambat.** Biayanya 37% dari Sonnet. Latensinya 35–99 detik karena token reasoning-nya banyak (sampai 4.600) walaupun effort `low`. Kartu skor dibuat di antrean, jadi lambat tidak memblokir, tetapi HRD menunggu lebih dari semenit.
5. **Jumlah token masuk berbeda untuk prompt yang sama** (3106 vs 1622), sama seperti temuan 2026-10-20: tokenizer dan overhead structured output berbeda per penyedia. Biaya harus diukur, bukan dihitung dari jumlah kata.
6. Dibanding Gemini 3.5 Flash (2026-10-07, skala lama 1–5), Sonnet lebih ketat pada Kerja tim. Gemini dulu menafsirkan kalimat yang rusak dari konteks pertanyaan dan memberi nilai tengah; Sonnet menyebut kerusakannya dan memberi nilai rendah.

## Perkiraan biaya per wawancara (belum diukur)

Transkrip 60 menit diperkirakan ±14 ribu token (2026-10-20). Dengan ±16 ribu token masuk dan ±2.500 token keluar: Sonnet ±$0,06 per wawancara, DeepSeek ±$0,03 (ditambah token reasoning). Angka ini perkiraan dari harga, bukan pengukuran; ukur pada wawancara sungguhan pertama.

## Batasan

- Satu sesi pendek (bacaan, bukan wawancara), 3 run per model. Cukup untuk melihat stabilitas dan biaya, tidak cukup untuk generalisasi.
- **Tidak ada acuan benar.** Penilaian manual di sesi #5 (8,5 / 9 / 7,5 / 6,5) diisi pada 2026-11-24 saat menguji alur persetujuan di browser. Nilai Komunikasi 7,5 diberikan padahal pertanyaannya tidak dijawab, jadi penilaian itu bukan penilaian sungguhan dan tidak dipakai di sini. Model mana yang menilai lebih *benar* hanya bisa dijawab dengan penilaian manusia buta pada wawancara sungguhan.

## Keputusan

Disetujui mahasiswa 2026-11-27: tetap **Claude Sonnet 5.5** sebagai default (`LLM_MODEL` di `.env` tidak perlu diubah): kutipan persis, skor stabil, dan mengakui transkrip rusak alih-alih menebak. Selisih biayanya ±$0,03 per wawancara. DeepSeek V4 Pro layak dicoba lagi bila biaya menjadi masalah, setelah ketidakstabilannya diuji pada wawancara sungguhan.
