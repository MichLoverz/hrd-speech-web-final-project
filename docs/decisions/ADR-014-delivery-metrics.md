# ADR-014: Metrik cara bicara (delivery metrics)

Tanggal: 2026-11-25 · Status: diterima

## Konteks

Dosen sempat mengusulkan deteksi kebohongan dari suara. Usulan itu ditolak (2026-09-23): tidak ada penanda akustik kebohongan yang tervalidasi, pendekatannya diskriminatif terhadap penutur bahasa kedua serta kandidat yang gugup atau neurodivergen, dan pemakaiannya dalam rekrutmen dibatasi hukum di beberapa yurisdiksi. Sebagai gantinya disepakati versi yang bisa dipertanggungjawabkan: **gambaran cara bicara**, disajikan sebagai deskripsi dan tidak pernah sebagai vonis. Gambaran ini divalidasi dengan mengorelasikannya dengan skor Komunikasi dari penilai manusia. Kalau tidak berkorelasi, itu juga temuan yang sah.

## Keputusan

1. **Metrik:** kata per menit, jumlah jeda > 2 detik, porsi jeda, kata pengisi (jumlah dan per 100 kata), dan pengulangan kata langsung. Semuanya dihitung per jawaban dan untuk seluruh wawancara. Total dihitung sebagai rasio dari jumlah, bukan rata-rata dari rata-rata.
2. **Dihitung saat dibutuhkan dari segmen final yang tersimpan** (`App\Services\Delivery\DeliveryMetrics`), tanpa tabel baru. Koreksi label pembicara langsung mengubah angka, dan tidak ada angka basi.
3. **Hanya ucapan kandidat.** Di mode wawancara, diam yang berisi giliran bicara pewawancara adalah pergantian giliran, bukan jeda. Di mode per pertanyaan tidak ada label pembicara, jadi seluruh rekaman dianggap jawaban.
4. **Kata per menit tidak ditampilkan di bawah 10 detik ucapan.** Pada durasi sesingkat itu angkanya tidak bermakna.
5. **Kata pengisi:** token tunggal (eee, eh, ehm, em, hmm, mm, uh, um, anu, termasuk versi yang dipanjangkan). Frasa seperti "apa ya" atau "gimana ya" tidak dihitung karena terlalu sering menjadi bagian kalimat biasa. Pengisi yang diulang ("eee eee") tidak dihitung sebagai pengulangan.
6. **Tidak pernah memengaruhi penilaian.** Metrik ini tidak masuk prompt LLM, tidak masuk skor, dan tidak muncul di perbandingan kandidat.
7. **Mengikuti aturan buta** yang sama dengan draf AI: baru tampil setelah penilai mengirim nilainya. Kalau tidak, skor Komunikasi manusia akan terpengaruh angka ini, dan korelasi yang mau diuji jadi tercemar.
8. **Export untuk penelitian:** `php artisan hirenote:delivery-metrics` menulis CSV (per jawaban dan per sesi) berdampingan dengan rata-rata skor manusia untuk kriteria yang sama. Sesi data uji tidak ikut kecuali diberi `--include-test`. Sesi hanya diidentifikasi dengan id, tanpa nama.

## Batas yang diketahui (juga ditampilkan di halaman)

- Whisper cenderung tidak menuliskan kata pengisi, jadi jumlahnya adalah batas bawah. Fine-tune Whisper dengan label yang memuat pengisi (proyek Deep Learning) bisa memperbaikinya, dan perbaikan itu sendiri bisa diukur.
- Segmen berakhir setelah 500 ms diam (VAD). Jeda yang lebih pendek tidak terlihat, dan sisa diam di dalam segmen ikut terhitung sebagai waktu bicara, sehingga kecepatan bicara sedikit lebih rendah dari aslinya.
- Kata diambil dari teks ASR, bukan dari transkrip yang sudah dikoreksi HRD, karena hanya teks ASR yang punya waktu.

## Ditunda

- **Variasi tinggi nada dan volume.** Keduanya butuh analisis audio, bukan teks, dan audio peserta dihapus setelah masa simpan (ADR-013). Kalau nanti dibangun, harus dihitung di service Python saat wawancara selesai lalu hanya angkanya yang disimpan.
- **Validasi.** Korelasi dengan skor Komunikasi baru bisa dihitung setelah 8–10 sesi peserta yang dinilai dua orang terkumpul.
