# ADR-011: Tinjauan dan persetujuan kartu skor oleh HRD

Tanggal: 2026-11-25 · Status: diterima

## Konteks

Kartu skor AI (ADR-010) selama ini hanya draf. Status `approved` sudah ada di skema sejak Phase 0, tetapi tidak ada bagian aplikasi yang pernah mengisinya. Akibatnya kunci "sesi yang sudah disetujui tidak bisa direkam ulang" tidak pernah aktif (audit celah 2026-10-20). ADR-004 juga menjanjikan metrik *HRD edit rate*, dan metrik itu butuh catatan tentang apa yang diubah HRD dari draf AI.

## Keputusan (disetujui mahasiswa 2026-11-25)

1. **Yang boleh menyunting dan menyetujui: HRD pemilik lowongan dan admin.** Anggota panel lain (pewawancara) hanya bisa membaca. Policy: `InterviewSessionPolicy::review`.
2. **Penilaian buta tetap berlaku.** HRD baru bisa menyunting atau menyetujui setelah mengirim penilaian manualnya sendiri, karena sebelum itu draf AI memang disembunyikan darinya. Sesi data uji dan admin dikecualikan, sama seperti aturan tampilan (`InterviewSession::aiDraftVisibleTo`).
3. **Draf AI disimpan per kriteria** di `scores.ai_original` (skor, alasan, kekuatan, kelemahan). `edited_by_human` dihitung ulang setiap kali disimpan dengan membandingkan isi sekarang terhadap draf AI, bukan terhadap simpanan sebelumnya. Jadi kalau isinya dikembalikan ke versi AI, tanda "diubah" hilang. Perbandingannya ketat setelah dinormalisasi: di PHP `null == 0.0`, padahal "AI tidak menilai" lalu "HRD memberi 0" adalah perubahan. Ringkasan dibandingkan dengan `raw_json.response.overall_summary`.
4. **Kutipan bukti tidak bisa disunting.** Kutipan harus tetap sama persis dengan transkrip (ADR-008). Kalau kutipannya mengubah kata, verifikasinya kehilangan arti.
5. **Menyetujui berarti mengunci.** Semua route yang mengubah rekaman, transkrip, label pembicara, atau kartu skor dikumpulkan dalam satu grup route dengan middleware `not-approved` (`EnsureSessionNotApproved`). Halaman diarahkan kembali dengan alasannya, permintaan JSON mendapat 409. Route baru sejenis cukup dimasukkan ke grup itu, tanpa perlu ingat menambah pengecekan di controller.
6. **Hanya admin yang bisa membatalkan persetujuan.** Kalau HRD bisa, urutan "setujui → batalkan → rekam ulang" akan menembus kunci dan kuota nanti. Saat dibatalkan, suntingan HRD tetap ada.
7. Persetujuan hanya untuk sesi berstatus `ready_for_review`, bukan sesi yang masih direkam.
8. **Halaman perbandingan kandidat** menampilkan rata-rata berbobot kartu skor AI yang sudah disetujui sebagai kolom terpisah. Kolom ini tidak ikut dalam urutan: urutan tetap memakai penilaian manusia. Kolom itu juga mengikuti aturan buta: penilai yang belum menilai sesi tersebut melihat "disembunyikan sampai Anda menilai".

## Alternatif yang ditolak

- **Semua anggota panel boleh menyetujui.** Ditolak oleh mahasiswa: HRD adalah pengambil keputusan.
- **Persetujuan final tanpa pembatalan.** Satu salah klik tidak bisa diperbaiki.
- **Pengecekan `approved` di setiap controller.** Mudah terlupa di route baru. Middleware per grup lebih sulit terlewat.
- **Menyimpan riwayat setiap suntingan.** Untuk edit rate cukup draf awal dan versi akhir. Riwayat lengkap tidak dibutuhkan oleh pertanyaan penelitian mana pun.

## Konsekuensi

- Edit rate bisa dihitung langsung dari `scores` (`edited_by_human`, `ai_original`) dan `analysis_results` (`edited_by`, `edited_at`).
- Kunci persetujuan sekarang benar-benar aktif. Ini juga dasar untuk penghitungan kuota yang akan dibuat berikutnya (celah b dan c dalam daftar).
- Buat ulang kartu skor yang sudah disunting menghapus suntingan HRD. Tombolnya meminta konfirmasi yang menyebut hal itu.
