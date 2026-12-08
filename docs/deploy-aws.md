# Deployment HireNote di AWS (satu server EC2)

Target: HireNote online dengan HTTPS di domain sendiri sampai pertengahan Januari 2027, **dimatikan saat tidak dipakai** supaya biaya tetap di bawah kredit $100. Semua komponen di satu server Ubuntu 24.04:

```
browser --HTTPS--> Caddy :443 --> service ASR 127.0.0.1:8765 (/asr/stream WebSocket, /health)
                              \-> Laravel (PHP-FPM) --> MariaDB, antrean (kartu skor), scheduler (hapus audio)
                                                    \-> ASR 127.0.0.1:8765 (/asr/transcribe, /nlp/embed; tidak terbuka ke internet)
```

Domain: **hirenote.my.id** (dibeli 2026-12-09). File konfigurasi ada di `deploy/aws/`; ganti `IP_SERVER` dengan Elastic IP.

Ukuran server: simulasi di laptop (2026-12-08, `cli/file_demo.py`, `small` + `base` real-time) menunjukkan 2 vCPU tertinggal, sedangkan **4 vCPU** cukup untuk satu wawancara sekaligus (teks final ±5 detik setelah berhenti bicara). Ukur ulang di server dengan alat yang sama (langkah E3) dan naikkan tipe instance kalau terlalu lambat.

---

## 0. Sebelum mulai (di laptop)

1. **Push semua commit** ke GitHub. Server mengambil kode dengan `git clone`, jadi commit yang belum di-push tidak ikut.
2. Domain `.my.id` sudah dibeli dan email kontaknya diverifikasi.
3. AWS Budgets sudah dipasang (`hirenote-pemakaian` $100 tanpa kredit, `hirenote-tagihan-nyata` $1).
4. Siapkan dari `web/.env` laptop: nilai `LLM_API_KEY` (jangan ditempel di chat).

---

## A. Konsol AWS

### A1. Region
Kanan atas konsol: pilih **Asia Pacific (Jakarta) ap-southeast-3**, atau **Singapore ap-southeast-1** bila tipe instance yang dipilih tidak tersedia/terlalu mahal di Jakarta. Semua langkah berikut di region yang sama.

### A2. Key pair (kunci SSH)
EC2 → **Key pairs** → **Create key pair**: nama `hirenote-key`, tipe RSA, format `.pem`. File terunduh otomatis.
- Pindahkan ke `C:\Users\Michael\.ssh\hirenote-key.pem`. **Jangan** taruh di folder repo.
- Windows menolak kunci yang bisa dibaca user lain. Di PowerShell:
  ```powershell
  icacls "$env:USERPROFILE\.ssh\hirenote-key.pem" /inheritance:r
  icacls "$env:USERPROFILE\.ssh\hirenote-key.pem" /grant:r "$($env:USERNAME):R"
  ```

### A3. Launch instance
EC2 → **Instances** → **Launch instances**:
| Bagian | Isi |
|---|---|
| Name | `hirenote` |
| AMI | **Ubuntu Server 24.04 LTS**, arsitektur **64-bit (x86)** |
| Instance type | **[diputuskan bersama]** 4 vCPU, bukan seri `t` (burstable). Kandidat: `c7i.xlarge` (4 vCPU, 8 GB) |
| Key pair | `hirenote-key` |
| Network settings → Edit | Create security group `hirenote-sg`: **SSH (22) dari My IP**, **HTTPS (443) dari Anywhere**, **HTTP (80) dari Anywhere** (dibutuhkan Let's Encrypt) |
| Storage | **30 GiB gp3** |

Klik **Launch instance**.

### A4. Elastic IP
EC2 → **Elastic IPs** → **Allocate Elastic IP address** → Allocate. Pilih IP itu → **Actions → Associate Elastic IP address** → instance `hirenote` → Associate. IP ini = `IP_SERVER` dan tidak berubah walau server dimatikan-nyalakan.

---

## B. DNS domain

Di panel registrar (mis. Hostinger → Domain → DNS / Zona DNS):
- Tambah record **A**: nama `@`, isi `IP_SERVER`, TTL 300. Hapus record A `@` lain bila ada (mis. bawaan "parking").

Cek dari laptop (bisa butuh beberapa menit sampai beberapa jam):
```powershell
nslookup hirenote.my.id
```
Harus menjawab `IP_SERVER` sebelum langkah C7 (Caddy butuh DNS yang benar untuk sertifikat HTTPS).

---

## C. Instalasi server

### C1. Masuk ke server
```powershell
ssh -i "$env:USERPROFILE\.ssh\hirenote-key.pem" ubuntu@IP_SERVER
```
Semua perintah berikut dijalankan di server.

### C2. Paket sistem
```bash
sudo apt update && sudo apt -y upgrade
sudo apt -y install git unzip curl gpg mariadb-server composer \
  php8.3-fpm php8.3-cli php8.3-mysql php8.3-mbstring php8.3-xml php8.3-curl php8.3-zip php8.3-bcmath php8.3-intl \
  python3.12-venv libportaudio2
# Node.js 22 (Vite 7 butuh >= 20.19; Ubuntu 24.04 hanya punya 18)
curl -fsSL https://deb.nodesource.com/setup_22.x | sudo -E bash -
sudo apt -y install nodejs
# Caddy (repo resmi)
sudo apt -y install debian-keyring debian-archive-keyring apt-transport-https
curl -1sLf 'https://dl.cloudsmith.io/public/caddy/stable/gpg.key' | sudo gpg --dearmor -o /usr/share/keyrings/caddy-stable-archive-keyring.gpg
curl -1sLf 'https://dl.cloudsmith.io/public/caddy/stable/debian.deb.txt' | sudo tee /etc/apt/sources.list.d/caddy-stable.list
sudo apt update && sudo apt -y install caddy
# Swap 2 GB sebagai cadangan RAM
sudo fallocate -l 2G /swapfile && sudo chmod 600 /swapfile && sudo mkswap /swapfile && sudo swapon /swapfile
echo '/swapfile none swap sw 0 0' | sudo tee -a /etc/fstab
sudo timedatectl set-timezone Asia/Jakarta
```

### C3. Database
```bash
DBPASS=$(openssl rand -base64 24 | tr -d '/+=' | head -c 28); echo "Kata sandi DB: $DBPASS"
sudo mysql -e "CREATE DATABASE hirenote CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'hirenote'@'localhost' IDENTIFIED BY '$DBPASS';
GRANT ALL PRIVILEGES ON hirenote.* TO 'hirenote'@'localhost'; FLUSH PRIVILEGES;"
```
Catat kata sandi itu (dipakai di C5). MariaDB hanya mendengar di localhost, tidak terbuka ke internet.

### C4. Ambil kode
```bash
sudo mkdir -p /var/www/hirenote && sudo chown ubuntu:ubuntu /var/www/hirenote
git clone https://github.com/MichLoverz/hrd-speech-web-final-project.git /var/www/hirenote
cd /var/www/hirenote
```

### C5. Laravel
```bash
cd /var/www/hirenote/web
cp ../deploy/aws/web.env.production .env
nano .env        # isi DB_PASSWORD dan LLM_API_KEY
cp ../deploy/aws/services.env.production ../services/.env
composer install --no-dev --optimize-autoloader
npm ci && npm run build
php artisan key:generate --force

# izin: kode milik ubuntu, PHP-FPM/antrean (www-data) boleh menulis storage dan kedua .env
sudo chown -R ubuntu:www-data storage bootstrap/cache .env ../services/.env
sudo chmod -R ug+rwX storage bootstrap/cache && sudo chmod 660 .env ../services/.env
sudo find storage bootstrap/cache -type d -exec chmod g+s {} +

A="sudo -u www-data php artisan"
$A migrate --seed --force
$A storage:link
$A hirenote:asr-secret          # rahasia bersama web/.env <-> services/.env
$A config:cache && $A route:cache && $A view:cache
```

**Wajib: ganti kata sandi akun bawaan** (seeder memakai `password`):
```bash
sudo -u www-data php artisan tinker --execute='foreach (App\Models\User::all() as $u) { $p = Illuminate\Support\Str::password(16, symbols: false); $u->update(["password" => $p]); echo $u->email." ".$p.PHP_EOL; }'
```
Simpan email + kata sandi yang tercetak di password manager. **Jangan** ditulis ke repo (repo publik).

### C6. Service ASR (Python)
```bash
cd /var/www/hirenote/services
python3.12 -m venv .venv
.venv/bin/pip install -U pip && .venv/bin/pip install -r requirements.txt
.venv/bin/python scripts/download_models.py     # model diarisasi
```
`small` dan `base` diunduh otomatis saat service pertama kali jalan. Model hasil fine-tune diunggah di langkah D1.

### C7. Konfigurasi PHP, Caddy, systemd
```bash
cd /var/www/hirenote
sudo cp deploy/aws/php-hirenote.ini /etc/php/8.3/fpm/conf.d/99-hirenote.ini
sudo systemctl restart php8.3-fpm
sudo cp deploy/aws/Caddyfile /etc/caddy/Caddyfile
sudo mkdir -p /var/log/caddy && sudo chown caddy:caddy /var/log/caddy
sudo usermod -aG www-data caddy        # Caddy harus boleh membuka socket PHP-FPM (kalau tidak: error 502)
sudo cp deploy/aws/hirenote-*.service deploy/aws/hirenote-schedule.timer /etc/systemd/system/
sudo systemctl daemon-reload
```
Jangan start service ASR dulu sebelum D1 (tanpa folder model ia menolak start, sesuai ADR-016).

---

## D. Unggah model dan nyalakan

### D1. Model hasil fine-tune (dari laptop, PowerShell, di folder repo)
```powershell
scp -i "$env:USERPROFILE\.ssh\hirenote-key.pem" -r "services\models\whisper-small-hirenote-ft8" ubuntu@IP_SERVER:/var/www/hirenote/services/models/
```
±465 MB.

### D2. Nyalakan semuanya (di server)
```bash
sudo systemctl enable --now hirenote-asr hirenote-queue hirenote-schedule.timer
sudo systemctl reload caddy
systemctl --no-pager status hirenote-asr hirenote-queue caddy | grep -E "●|Active"
```

---

## E. Pengecekan

1. `curl -s https://hirenote.my.id/health` → `"ok": true`, `"auth": true`, `"final_model": "faster-whisper/whisper-small-hirenote-ft8/int8"`.
2. Buka `https://hirenote.my.id` di laptop dan di HP (data seluler): login admin, gembok HTTPS tampil.
3. Kecepatan real-time di server, dengan alat yang sama seperti simulasi (audio uji diunggah dulu ke `/tmp/sim.wav`):
   ```bash
   cd /var/www/hirenote/services && .venv/bin/python cli/file_demo.py /tmp/sim.wav --model models/whisper-small-hirenote-ft8 --no-save
   ```
   Lihat `final latency` median. Di laptop 2,3 s; target server ≤ ±5 s.
4. Wawancara uji: buat lowongan + kandidat + sesi **data uji**, rekam dengan mikrofon (browser minta izin mikrofon → harus muncul karena HTTPS), akhiri, buat kartu skor. Log antrean: `journalctl -u hirenote-queue -n 50 --no-pager`.
5. Paket akun HRD untuk uji/SUS: login admin → Pengguna → aktifkan paket (uji coba = 5 sesi × 30 menit).

Log bila ada masalah: `journalctl -u hirenote-asr -n 100 --no-pager`, `tail -n 50 web/storage/logs/laravel-*.log`, `sudo tail -n 50 /var/log/caddy/hirenote.log`.

---

## F. Operasional harian

- **Menyalakan:** EC2 → Instances → `hirenote` → Instance state → **Start**. Semua service hidup sendiri (systemd). Tunggu ±1 menit, cek `/health`.
- **Mematikan:** Instance state → **Stop** (bukan Terminate). Saat mati yang ditagih hanya disk dan Elastic IP.
- **Jaring pengaman (disarankan):** EventBridge → **Scheduler** → Create schedule: cron `0 23 * * ? *`, zona waktu **Asia/Jakarta**, target **EC2 StopInstances** dengan ID instance. Server mati otomatis tiap 23.00 WIB kalau lupa dimatikan.
- **Kalau IP rumah/kampus berubah** dan SSH menolak: Security Group `hirenote-sg` → edit aturan SSH → My IP.
- **Update kode:**
  ```bash
  cd /var/www/hirenote && git pull
  cd web && composer install --no-dev --optimize-autoloader && npm ci && npm run build
  sudo -u www-data php artisan migrate --force && sudo -u www-data php artisan optimize
  sudo systemctl restart hirenote-asr hirenote-queue php8.3-fpm
  ```

---

## G. Penutupan (pertengahan Januari 2027)

1. Ekspor data untuk laporan (hasil SUS ada di Google Forms, bukan di server):
   ```bash
   sudo mysqldump hirenote | gzip > ~/hirenote_$(date +%F).sql.gz
   ```
   Unduh ke laptop: `scp -i ... ubuntu@IP_SERVER:~/hirenote_*.sql.gz .` Simpan di luar repo.
2. Janji di form SUS: akun uji dan rekaman responden dihapus paling lambat 31 Januari 2027. Menghapus server (langkah 3) memenuhinya untuk data di server; hapus juga dump bila tidak lagi diperlukan.
3. EC2 → instance → **Terminate**. EC2 → Elastic IPs → **Release** (Elastic IP yang tidak terpakai tetap ditagih). Hapus jadwal EventBridge dan key pair.
4. Cek Billing esok harinya: tidak ada biaya berjalan.
