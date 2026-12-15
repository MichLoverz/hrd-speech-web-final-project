# ASR Lab

Halaman pembanding model Whisper untuk presentasi Deep Learning: https://asr.hirenote.my.id

Terpisah dari HireNote. Folder ini memakai `services/` (venv, model, dan pembungkus Whisper yang sama dengan skrip evaluasi), tetapi tidak mengubah apa pun di sana.

Isi halaman:
- **Coba Model:** contoh dari set uji U1–U2 dengan hasil eval tersimpan, ulang live di server, upload audio sendiri, dan log-Mel spectrogram input Whisper.
- **Hasil Evaluasi:** WER/CER/RTF enam model di set uji dan FLEURS, plus kesalahan per jenis kata.
- **Fine-tune:** konfigurasi, data latih, kurva WER dev dan loss dari Kaggle, sebelum vs sesudah.
- **Arsitektur:** encoder–decoder Whisper dan apa yang diubah saat fine-tune.

Semua angka diambil dari `docs/experiments/` (ledger `asr-runs.csv` baris 18–27). Tidak ada yang diperkirakan.

## Menjalankan di laptop

```
services\.venv\Scripts\python.exe asr-lab\build_data.py
services\.venv\Scripts\python.exe -m uvicorn server:app --app-dir asr-lab --port 8770
```

`build_data.py` membuat `asr-lab/data/` (lab.json + salinan 100 rekaman uji). Folder ini tidak masuk git karena berisi suara anggota tim.

## Server

- Unit systemd: `deploy/aws/hirenote-asrlab.service`.
- Blok Caddy: `asr.hirenote.my.id` di `deploy/aws/Caddyfile`.
- Data dikirim dengan `scp -r asr-lab/data ubuntu@IP_SERVER:/var/www/hirenote/asr-lab/`.
- Model `whisper-small-hirenote` (ft4) dan `-ft7` perlu diunggah ke `services/models/` seperti ft8. `medium` diunduh otomatis saat pertama dipakai.
