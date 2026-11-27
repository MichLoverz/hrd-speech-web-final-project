# ADR-015: Paket dan kuota per akun HRD

Tanggal: 2026-11-25 · Status: diterima

## Konteks

Halaman `/paket` (2026-10-20) hanya menampilkan harga draf. Keputusan mahasiswa 2026-11-25:

- **kuota saja, tanpa pembayaran sungguhan**: paket diaktifkan manual oleh admin;
- **dihitung per akun HRD**, tanpa tabel organisasi;
- uji coba gratis = 5 sesi, maksimal 30 menit per sesi.

ADR-012 sudah menyiapkan penghitung audio di service dan batas per sesi. ADR-013 menyiapkan masa simpan audio. ADR ini mengikat keduanya ke paket.

## Keputusan

1. **Yang membayar adalah HRD pemilik lowongan**, siapa pun yang merekam. Pewawancara di panel tidak memakai kuotanya sendiri, dan satu lowongan berarti satu tagihan. Lowongan milik admin tidak dibatasi (staf, demo) dan memakai nilai default di `config/hirenote.php`.
2. **Sesi dihitung satu kali, saat data rekaman pertamanya masuk** (`EnsureSessionQuota` di route rekaman). Membuka halaman rekaman hanya memeriksa kuota, tanpa menghitung. Draf yang tidak jadi direkam tidak memakan kuota. Pemeriksaan diulang saat data pertama masuk, sehingga membuka beberapa halaman sekaligus tidak bisa melewati kuota. Sesi yang sudah terhitung boleh terus dilanjutkan walaupun kuota habis di tengah jalan.
3. **Ledger terpisah (`quota_charges`).** Kuota dihitung dari tabel ini, bukan dari `interview_sessions`. Ditemukan saat membangun: menghapus sesi (rekam → ulangi rekaman → hapus draf) atau menghapus lowongan akan mengembalikan kuota kalau hitungannya diambil dari baris sesi.
4. **"Ulangi rekaman" tidak menghitung ulang dan tidak mengembalikan kuota.** Jumlahnya sudah dibatasi ADR-012, dan setiap take punya jatah durasi sendiri.
5. **Sesi data uji tetap dihitung.** Kalau tidak, mencentang "data uji" menjadi jalan pintas melewati kuota. Untuk demo, admin cukup memberi akun HRD demo sebuah paket.
6. **Periode:**

   | Paket | Sesi | Berlaku (`valid_months`) | Penghitung diulang (`reset_months`) |
   |---|---|---|---|
   | Uji coba | 5 | tanpa batas | tidak pernah; mengaktifkan ulang uji coba tidak mengisi ulang kuota |
   | Paket kuota | 10 | 6 bulan | tidak (satu jatah selama paket berlaku) |
   | Bulanan | 40 | 1 bulan | tiap bulan sejak aktivasi |
   | Tahunan | 40 | 12 bulan | tiap bulan sejak aktivasi |

   Paket yang sudah berakhir tidak bisa memulai sesi baru. Sesi yang sedang berjalan tetap bisa diselesaikan.
7. **Durasi dan masa simpan diambil dari paket pemilik.** `max_minutes` menjadi batas di token ASR. `retention_days` dipakai untuk teks persetujuan dan penghapusan audio. Masa simpan **dibekukan saat kandidat setuju** (`interview_sessions.audio_retention_days`) dan tidak pernah diturunkan, karena janji ke kandidat tidak boleh ikut berubah ketika paket berganti.
8. **Sesi lama tidak dihitung mundur.** Kuota mulai dihitung sejak migrasi ini, supaya data dev yang sudah ada tidak langsung menghabiskan jatah.
9. **Admin mengaktifkan paket** dari halaman Pengguna. Penghitung dan masa berlaku mulai dari saat aktivasi. HRD melihat paket, pemakaian, dan tanggal pengisian ulang di `/paket`. Kolom paket di tabel `users` tidak bisa diisi lewat form, hanya lewat `Quota::activate`.

## Tidak dibangun (sengaja)

- **Pembayaran**: keputusan mahasiswa.
- **Kursi (seats)**: tanpa model organisasi, tidak ada yang bisa dihitung sebagai "kursi". Untuk sekarang angkanya hanya tampilan.
- **Add-on** (tambahan sesi, kosakata khusus, dan lainnya): masih tampilan.

## Sisa risiko

- Satu HRD bisa membuat beberapa akun untuk mendapat beberapa uji coba gratis. Tanpa verifikasi perusahaan, ini tidak bisa dicegah di sisi aplikasi.
- Tanda "data uji" juga membebaskan sesi dari penghapusan audio dan aturan buta. Tanda ini tetap berbasis kepercayaan. Di produk sungguhan, sebaiknya hanya admin yang boleh mengaturnya.
