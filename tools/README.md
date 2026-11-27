# Tools

Skrip evaluasi di luar aplikasi. Jalankan dengan venv `services/`:

```
services\.venv\Scripts\python.exe tools\wer_eval.py --self-test
```

## `wer_eval.py` — WER/CER dengan normalisasi yang eksplisit

Menghitung WER dan CER dengan `jiwer`, dan **selalu menampilkan dua angka**: mentah dan setelah normalisasi angka. Selisihnya sendiri adalah informasi yang layak dilaporkan.

```
python tools/wer_eval.py --ref naskah.txt --hyp hyp-a.txt hyp-b.txt --labels a b
python tools/wer_eval.py --ref naskah.txt --hyp hyp.txt --show-errors 20 --json hasil.json
python tools/wer_eval.py --self-test
```

**Kenapa perlu.** "lima menit" dan "5 menit" itu sama artinya, tapi pembanding teks biasa menghitungnya sebagai satu kesalahan. Tanpa normalisasi, WER terlihat lebih buruk daripada kenyataannya.

**Kenapa dua angka.** Normalisasi yang terlalu murah hati membuat angka laporan jadi bagus tanpa sistemnya membaik. Menampilkan mentah dan hasil normalisasi sekaligus membuat pengaruhnya kelihatan, bukan tersembunyi.

**Yang dinormalisasi:** bilangan pokok bahasa Indonesia, termasuk bentuk campuran yang sering keluar dari ASR — `lima` → 5, `dua puluh lima` → 25, `80 juta` → 80000000, `Rp 1.000.000` → 1000000.

**Yang sengaja tidak:** bilangan tingkat (`pertama`), pecahan, dan satuan. Memetakannya butuh keputusan yang diam-diam mengubah apa yang sedang diukur.

Angka yang salah tetap salah: *delapan juta* → *80 juta* menjadi 8000000 vs 80000000, tetap dihitung sebagai kesalahan. Normalisasi memaafkan cara penulisan, bukan nilai.

**`--punct`** menentukan perlakuan tanda baca: `remove` (bawaan) menghapusnya, jadi `query-nya` → `querynya`; `space` menggantinya dengan spasi. Bawaannya `remove` karena semua angka yang tercatat sebelum 2026-09-23 dihitung begitu — menggantinya diam-diam akan membuat baris lama dan baru di `asr-runs.csv` tidak sebanding.

**Catatan sejarah.** Sebelum berkas ini ada, WER dihitung tanpa tanda baca tetapi CER dihitung dengan tanda baca. Semua CER sebelum 2026-09-23 karenanya terlalu besar. Kolom `cer_num` di `asr-runs.csv` memakai normalisasi yang sama dengan WER.

## `recorder/` — website perekam dataset fine-tune Whisper

Situs statis (HTML/JS biasa, tanpa build, tanpa backend). Pembicara membaca satu blok kalimat dari `kalimat.tsv`; tiap rekaman disimpan di browser mereka (IndexedDB) sebagai **WAV 16 kHz mono 16-bit** beserta teks yang tampil di layar. Tombol **Unduh semua (ZIP)** menghasilkan:

- `nama_ID.wav`, satu per kalimat (mis. `budi-santoso_L2-014.wav`; nama dijadikan huruf kecil ASCII dengan tanda hubung)
- `transkrip.tsv`: label (`teks`), durasi, level, jumlah percobaan, dan `teks_sama_dengan_terkini` (`tidak` berarti kalimatnya diubah setelah direkam, jadi rekaman perlu diulang atau labelnya dicek)
- `pembicara.json`: nama, blok, jenis kelamin, daerah/logat, mic, ruangan, waktu persetujuan, dan pemrosesan mic yang benar-benar diterapkan browser

**Tautan per blok:** `https://<domain>/?blok=L2`. Blok dari tautan dikunci di formulir; pembicara mengisi namanya sendiri. Pembagian (2026-11-27, menggantikan 5 blok × 75): **10 blok × 50 kalimat, satu orang per blok**. L1–L8 data latih (400 kalimat), U1–U2 data uji (100 kalimat). Orang yang membaca U1/U2 tidak boleh membaca blok L mana pun, supaya pembicara uji benar-benar tidak pernah didengar model. Bagikan tautan dengan urutan **L1, L2, U1, L3, L4, U2, L5, L6, L7, L8**: kalau yang ikut hanya 7 orang, hasilnya tetap 5 blok latih + 2 blok uji.

Isi `kalimat.tsv`: setiap blok berisi 8 pertanyaan pewawancara, 27 jawaban rapi, dan 15 jawaban gaya lisan; satu pertanyaan selalu satu blok dengan jawabannya. 375 kalimat lama tetap dipakai (dibagi ulang, latih tetap latih dan uji tetap uji), ditambah 125 kalimat baru. Dicek: tidak ada kalimat ganda, 8–19 kata, tidak ada 5-gram yang sama antara latih dan uji maupun dengan naskah-01/02 dan skenario demo.

**Nama, bukan kode** (keputusan 2026-11-18): para pembicara adalah teman kelompok sendiri, dan daftar kode→nama dianggap merepotkan. Konsekuensinya, nama ada di nama file dan `pembicara.json`. Persetujuan menjanjikan nama diganti kode di laporan, jadi samarkan nama sebelum dataset atau contohnya dibagikan.

**Konvensi label** (disepakati 2026-10-27 dan 2026-11-17):
- Istilah Inggris memakai ejaan Inggris (`query`, bukan `kueri`), termasuk tanda hubungnya (`end-to-end`, `on-call`); angka yang menyatakan jumlah ditulis sebagai digit (`8 juta`, `2 kali`), tetapi dibaca biasa. `satu` yang berarti "sebuah" dan istilah tetap seperti `dua faktor` tetap ditulis dengan huruf.
- Kata pengisi **ditulis di label** dengan tiga bentuk saja: `eee`, `hmm`, `eh`. Pembicara mengucapkannya seperti tertulis dan tidak menambah sendiri. Alasannya: metrik delivery (frekuensi kata pengisi) butuh transkrip yang memuatnya, dan model hanya belajar ejaan yang ada di label.

**Pemrosesan mic** sama dengan perekam HireNote (`echoCancellation`, `noiseSuppression`, `autoGainControl` aktif), supaya data latih terdengar seperti audio yang nanti diterima model di aplikasi. Audio direkam pada laju asli browser, lalu di-resample ke 16 kHz dengan `OfflineAudioContext` (band-limited, tanpa aliasing). Ada 0,3 s pre-roll dan 0,35 s ekor supaya suku kata awal dan akhir tidak terpotong.

**Coba lokal:** `py -3.12 -m http.server 8099 --bind 127.0.0.1` dari folder `tools/recorder`, lalu buka `http://localhost:8099/?blok=L1`. Mikrofon hanya jalan di `localhost` atau HTTPS.

**Deploy ke Vercel:** folder ini dipublikasikan sebagai repo terpisah [MichLoverz/speech-recognition-data-gathering](https://github.com/MichLoverz/speech-recognition-data-gathering), dengan isi folder sebagai root. Di Vercel, impor repo itu dengan Framework Preset *Other* dan tanpa build command. Ubah kodenya di sini, lalu perbarui repo itu:

```
git subtree split --prefix=tools/recorder -b recorder-publish
git push data-gathering recorder-publish:main
```

**Menyimpan ZIP yang masuk:** taruh apa adanya (tidak perlu diekstrak) di `services/data/rekaman/masuk/`, lalu olah dengan `tools/dataset/rekaman.py` (lihat bagian `dataset/` di bawah). Folder `services/data/` sudah di-gitignore. Audio peserta tidak boleh masuk git.

## `dataset/` — dari ZIP rekaman ke model Whisper hasil fine-tune

Dua bagian: `rekaman.py` di laptop (memeriksa dan menyatukan ZIP), lalu `finetune_whisper_small.ipynb` di Kaggle/Colab (laptop ini tidak punya GPU).

**1. Kumpulkan.** Taruh semua ZIP dari pembicara di `services/data/rekaman/masuk/` (git-ignored), berapa pun jumlahnya per orang. Lalu:

```
services\.venv\Scripts\python tools\dataset\rekaman.py ingest
```

Dataset dibangun ulang dari nol di `services/data/rekaman/dataset/` setiap kali dijalankan, beserta `LAPORAN.md` (per pembicara, per blok, rekaman yang dibuang dan alasannya). Jadi kalau ada yang minta rekamannya dihapus, cukup hapus ZIP-nya lalu jalankan lagi.

- **Nama diganti kode** (S01, S02, … sesuai urutan merekam pertama). Daftar kode→nama hanya ada di `services/data/rekaman/kode-pembicara.json`, tidak pernah ikut ke dataset maupun ke Kaggle. Ini janji di teks persetujuan ("di laporan, nama diganti kode").
- **Dibuang:** WAV bukan 16 kHz mono 16-bit, kurang dari 0,5 s atau lebih dari 30 s, hampir hening (< −55 dBFS), ZIP tanpa persetujuan. **Pembicara uji tidak boleh ada di data latih:** kalau seseorang membaca blok U dan L, rekaman L-nya dibuang.
- **Tetap dipakai tetapi dicatat** (`catatan` di `metadata.csv`): peringatan dari situs perekam, klip, suara pelan (< −40 dBFS), dan teks yang berbeda dari `kalimat.tsv` terkini (labelnya tetap teks yang tampil saat merekam, karena itu yang dibaca).
- Kalimat yang sama direkam dua kali oleh orang yang sama: yang terbaru dipakai.

Tes: `services\.venv\Scripts\python -m unittest tools/dataset/test_rekaman.py -v`

**2. Kemas.** `... rekaman.py pack` membuat `services/data/rekaman/kaggle/hirenote-whisper-data.zip`: dataset, `wer_eval.py`, dan daftar 200 kalimat FLEURS id test yang sama persis dengan baseline `fleurs_eval.py`. Unggah ke Kaggle sebagai dataset **Private** (teks persetujuan: "Rekaman tidak diunggah ke repositori publik").

**3. Latih.** Impor `tools/dataset/finetune_whisper_small.ipynb` ke Kaggle (GPU, Internet on, notebook private), pasang dataset tadi, lalu *Save & Run All*. Petunjuk lengkap ada di sel pertama notebook. Rancangannya:

| | Isi |
|---|---|
| Latih | FLEURS id_id train (±2.600) + 1.000 FLEURS en_us train + rekaman blok L ×4 |
| Uji | 200 FLEURS id test (sama dengan baseline 0,162), rekaman blok U (pembicara yang tidak pernah didengar model), 100 FLEURS en_us dev (cek lupa bahasa Inggris) |
| Training | `whisper-small`, 2.000 langkah tetap, lr 1e-5, batch 16, fp16; tidak memilih checkpoint "terbaik" supaya data uji tidak ikut memengaruhi |
| Decoding uji | beam 2, sama dengan `final_beam_size` di aplikasi |

Baseline (model asli) dan hasil fine-tune dinilai di notebook yang sama dengan cara yang sama, lalu disimpan di `results/hasil.json` (WER, CER, kurva WER dev, dan semua pasangan ref/hyp).

**4. Pakai di HireNote.** Notebook juga menghasilkan `whisper-small-hirenote-ct2.zip` (format faster-whisper). Ekstrak ke `services/models/whisper-small-hirenote/`, lalu bandingkan dengan mesin aplikasi yang sebenarnya (CPU, int8):

```
services\.venv\Scripts\python tools\fleurs_eval.py --model services/models/whisper-small-hirenote --limit 200
```

## `latency_report.py`

Belum ada. Agregasi `transcript_segments` untuk laporan latency (Fase 6).
