# ADR-013: Penghapusan audio otomatis (masa simpan)

Tanggal: 2026-11-25 · Status: diterima

## Konteks

Teks persetujuan yang dibaca kandidat sebelum direkam berjanji: *"Rekaman suara disimpan paling lama N hari lalu dihapus otomatis."* Angka N diambil dari `RECORDING_RETENTION_DAYS` (default 30). Sampai hari ini tidak ada kode yang menghapus audio, jadi aplikasi tidak menepati janji itu. Suara adalah data pribadi kandidat.

Proyek ini juga butuh audio untuk penelitian: WER, tes diarization, dan eksperimen dengan naskah bacaan.

## Keputusan

1. **`php artisan hirenote:purge-audio`** menghapus seluruh folder `recordings/{id}` milik sesi peserta yang masa simpannya sudah lewat. Folder itu berisi WAV/PCM sesi dan WAV per pertanyaan. Transkrip, segmen, kartu skor, dan penilaian **tetap ada**, sesuai teks persetujuan. Sesi diberi `audio_purged_at`, dan halaman sesi menampilkan tanggal penghapusannya.
2. **Sesi data uji dikecualikan** (keputusan mahasiswa, opsi B). Isinya naskah bacaan dan demo, bukan data pribadi peserta, dan dipakai untuk eksperimen.
3. **Untuk sesi peserta yang audionya masih dibutuhkan penelitian** (opsi A), naikkan `RECORDING_RETENTION_DAYS` **sebelum** merekam. Teks persetujuan membaca angka yang sama, jadi janji ke kandidat ikut berubah dan tetap jujur. Menaikkan angka setelah kandidat setuju dengan angka lama tidak boleh dilakukan.
4. **Patokan waktu.** Untuk sesi yang sudah selesai, dihitung dari saat wawancara diakhiri (`ended_at`). Untuk sesi yang masih direkam, dihitung dari berkas audio terbaru. Dengan begitu draf lama yang baru direkam hari ini tidak terhapus di tengah wawancara, sementara rekaman yang ditinggalkan tetap kedaluwarsa pada akhirnya.
5. **Urutan aman.** Berkas dihapus dulu, baru database diperbarui. Kalau penghapusan berkas gagal, sesi belum ditandai, sehingga run berikutnya mencoba lagi. Sesi tanpa berkas dilewati dan tidak ditandai, supaya audio yang direkam ke sesi itu belakangan tetap bisa kedaluwarsa. "Ulangi rekaman" mengosongkan `audio_purged_at`, karena take baru adalah audio baru.
6. **Jadwal: tiap jam** lewat scheduler Laravel (`routes/console.php`), bukan tengah malam, karena laptop biasanya mati di malam hari. Run yang tidak menemukan apa pun hanya menjalankan satu query. Untuk sekali lihat tanpa menghapus, ada `--dry-run`.
7. Angka masa simpan dipindah dari `env()` di view ke `config('hirenote.recording_retention_days')`. `env()` di luar file config bernilai kosong setelah `php artisan config:cache`, sehingga di server janji itu akan diam-diam selalu menjadi 30.

## Konsekuensi

- Janji di teks persetujuan sekarang benar-benar ditepati, selama scheduler atau perintah ini dijalankan. Di laptop pengembangan, scheduler hanya berjalan kalau dipicu (lihat panduan instalasi). Di server, cukup satu baris cron.
- Setelah audio dihapus, "Transkripsi ulang" tidak tersedia lagi, dan kutipan bukti tidak bisa diputar ulang. Teksnya tetap bisa dibaca.
- Masa simpan per paket (`config/plans.php`, `retention_days`) baru dipakai setelah langkah c. Sampai saat itu berlaku satu angka untuk semua.
