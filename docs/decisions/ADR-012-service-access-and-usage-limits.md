# ADR-012: Akses ke service ASR dan batas pemakaian

Tanggal: 2026-11-25 · Status: diterima

## Konteks

Audit 2026-10-20 menemukan delapan celah yang bisa dipakai untuk memakai sistem di luar batas wajar. Celah ini penting begitu ada kuota langganan dan begitu sistem di-deploy ke server yang bisa diakses dari luar:

1. WebSocket ASR tidak punya autentikasi. Siapa pun yang tahu alamatnya bisa mengalirkan audio tanpa batas tanpa sesi.
2. Jumlah sesi per kandidat tidak dibatasi, dan kandidat bisa diduplikasi.
3. "Ulangi rekaman" bisa dipakai tanpa batas, dan kunci "sudah disetujui" tidak pernah aktif.
4. Durasi tidak dibatasi di mana pun, dan `duration_ms` diambil dari angka kiriman browser.
5. `live/segments` dan `live/audio` masih menerima data setelah wawancara diakhiri.
6. Rekam ulang per pertanyaan tidak dibatasi.
7. Tidak ada model organisasi.
8. "Buat ulang" kartu skor tidak dibatasi, padahal setiap kali memakai LLM berbayar.

Celah 3 (bagian kunci) sudah ditutup oleh ADR-011. ADR ini menutup celah 1, 3, 4, 5, 6, dan 8. Celah 2 dan 7 diselesaikan oleh kuota per akun HRD (langkah c). Keputusan mahasiswa 2026-11-25: kuota dihitung per akun HRD, tanpa tabel organisasi.

## Keputusan

### 1. Token per sesi untuk WebSocket

Browser langsung tersambung ke service Python, yang tidak bisa melihat login Laravel. Laravel karena itu menandatangani token untuk satu sesi:

```
token  = b64url(json klaim) "." b64url(HMAC-SHA256(rahasia, b64url(json klaim)))
klaim  = {sid, take, max_ms, exp}
```

- Rahasia dipakai bersama: `ASR_SECRET` di `web/.env` dan `HIRENOTE_SERVICE_SECRET` di `services/.env`. Rahasia ini tidak pernah sampai ke browser. `php artisan hirenote:asr-secret` menulis keduanya sekaligus.
- `take` adalah `interview_sessions.reset_count`. Setiap kali "Ulangi rekaman" dipakai, take baru mendapat jatahnya sendiri, dan pemakaian take lama tetap tercatat.
- `exp` default 4 jam. Memuat ulang halaman rekaman menerbitkan token baru. Kedaluwarsa hanya diperiksa saat tersambung, jadi wawancara yang sedang berjalan tidak terputus.
- Kalau token tidak sah, service tetap menerima sambungan dulu, mengirim `{"type":"error","code":"unauthorized"}` beserta alasannya, lalu menutup dengan kode 4401. Kalau penolakan dilakukan saat handshake, browser hanya melihat "gagal tersambung" tanpa alasan.
- Kedua penanda tangan (PHP dan Python) diuji terhadap satu vektor uji yang sama, sehingga tokennya terbukti identik byte per byte.

Alternatif yang ditolak:
- **Cookie sesi Laravel diteruskan ke service.** Service harus bisa membaca sesi Laravel, sehingga keduanya saling terikat.
- **JWT dengan library.** Hanya empat klaim dan satu algoritma. HMAC langsung lebih sedikit dependensi di dua bahasa, dan formatnya bisa diperiksa dengan mata.
- **Service bertanya ke Laravel di setiap sambungan.** Menambah satu panggilan jaringan, dan service tidak bisa jalan kalau Laravel lambat.

### 2. Ledger pemakaian di service

Durasi dihitung dari byte audio yang benar-benar diterima service (16 kHz int16 = 32 byte per ms), per sesi dan per take. Ledger disimpan di SQLite (`services/data/usage.sqlite`) supaya tidak hilang kalau service di-restart. Begitu `max_ms` tercapai, service mengirim `{"type":"limit"}`, membuang semua audio sesudahnya di sambungan itu, dan browser otomatis mengakhiri wawancara. `GET /usage/{sid}` menyediakan angka ini untuk penghitungan kuota (langkah c).

Selama belum ada paket per akun, `max_ms` diambil dari `HIRENOTE_MAX_SESSION_MINUTES`, default 60 menit. Angka ini sengaja di atas durasi wawancara uji (±30 menit), supaya tes dua orang yang masih tertunda tidak terpotong. Setelah langkah c, angkanya diambil dari `max_minutes` paket akun.

### 3. Server-ke-server memakai kunci

`/asr/transcribe`, `/nlp/embed`, dan `/usage/{sid}` hanya dipanggil Laravel, sehingga cukup memeriksa header `X-HireNote-Key` berisi rahasia yang sama. `/health` tetap terbuka karena browser memakainya untuk mengecek status service.

### 4. Tidak menerima data setelah wawancara selesai

Middleware `recording-open` (`EnsureSessionIsRecording`) membatasi halaman rekaman, `live/segments`, `live/audio`, `answers.store`, dan `answers.audio` hanya untuk sesi berstatus `draft` atau `recording`. Untuk merekam lagi, pengguna harus lewat "Ulangi rekaman", yang dibatasi. `live/finish` sengaja tidak memakai middleware ini dan dibuat idempoten: kalau browser mengulang finish setelah respons sebelumnya hilang, hasilnya tetap sukses tanpa mengubah apa pun.

### 5. Durasi diukur oleh server

- Mode wawancara: durasi diambil dari PCM yang tersimpan. Kalau audio tidak ada, durasi diambil dari akhir segmen terakhir. Angka `duration_ms` dari browser diabaikan.
- Mode per pertanyaan: durasi dibaca dari header dan ukuran WAV yang diunggah, menggantikan angka dari browser.
- Laravel menolak potongan PCM (413) kalau berkas melebihi jatah ditambah 60 detik kelonggaran. Kelonggaran ini menutupi pre-roll dan jeda sampai browser berhenti setelah pesan batas.

### 6. Batas jumlah per sesi

| Batas | Default | Disimpan di | Catatan |
|---|---|---|---|
| Ulangi rekaman | 2 kali | `interview_sessions.reset_count` | Setiap take punya jatah audio sendiri, jadi totalnya tetap terbatas (≤ 3 × jatah) |
| Buat kartu skor | 3 kali berhasil | `interview_sessions.scorecard_runs` | Dihitung hanya kalau berhasil. Percobaan yang gagal tidak menghasilkan apa pun untuk disalahgunakan |

Penghitung disimpan di sesi, bukan di rekaman atau kartu skor, karena "Ulangi rekaman" menghapus keduanya. Kalau disimpan di sana, penghitung akan ikut kembali ke nol. Penghitung juga sengaja tidak `fillable`, supaya tidak bisa diisi lewat form. Admin bebas dari batas jumlah, supaya kesalahan selalu bisa diperbaiki.

## Konsekuensi

- Tanpa rahasia, perilaku sama seperti sebelumnya. Dengan rahasia, service tidak bisa dipakai tanpa melewati Laravel. Ini syarat sebelum deploy permanen.
- Jalur pemrosesan audio (VAD, Whisper, diarization) tidak berubah sama sekali. Tes dua orang yang masih tertunda tetap sah.
- Tunnel demo (Caddy + ngrok) meneruskan query string apa adanya, jadi tidak ada yang perlu diubah di sana.
- Batas 60 menit dan jumlah ulang/buat ulang adalah angka sementara. Langkah c menggantinya dengan angka dari paket akun.
