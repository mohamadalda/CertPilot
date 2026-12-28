# Memasang CertPilot di Ubuntu

Bisa berdampingan dengan sistem lain: semua berjalan di container, dan hanya **satu port** yang dibuka di server. Siapkan memori kosong sekitar 2 GB dan disk 5 GB.

**1. Pasang Docker** (lewati bila `docker compose version` sudah menampilkan 2.24 ke atas):

```bash
sudo apt update && sudo apt install -y docker.io docker-compose-v2 openssl
```

**2. Ambil kode:**

```bash
sudo git clone https://github.com/mohamadalda/certpilot.git /opt/certpilot && cd /opt/certpilot
```

Tanpa akses ke GitHub, buat paket dengan `scripts/export-source.sh`, salin `dist/certpilot.tar.gz` ke server, lalu ekstrak ke `/opt`.

**3. Atur alamat dan port:**

```bash
sudo cp .env.example .env && sudo nano .env
```

| Isian | Arti |
| --- | --- |
| `PANEL_HOST` | Nama domain atau IP server, tanpa `https://` |
| `PANEL_PORT` | Port panel, bebas selama belum dipakai. Lihat yang terpakai dengan `sudo ss -ltn` |
| `PANEL_BIND` | `0.0.0.0` = semua alamat. Isi IP internal untuk membatasi. **Port Docker tidak disaring `ufw`** |

**4. Jalankan** (berhenti dengan pesan jelas bila port sudah dipakai):

```bash
sudo scripts/install.sh admin@example.com
```

Password awal admin tampil sekali di akhir. Buka `https://PANEL_HOST:PANEL_PORT`, masuk, lalu daftarkan 2FA. Server ini juga harus bisa menjangkau server target di port SSH (22) atau WinRM (5986), dan port HTTPS-nya.

**Cadangkan folder `secrets/` terpisah dari database.** Tanpa `master_key`, credential dan private key tidak bisa dibuka lagi.

## Mengganti port

Ubah `PANEL_PORT` di `.env`, lalu:

```bash
sudo docker compose up -d
```

## Sertifikat panel

Awalnya self-signed sehingga browser memberi peringatan. Ganti `secrets/panel.crt` (sertifikat disusul CA bundle) dan `secrets/panel.key`, lalu:

```bash
sudo docker compose up -d --force-recreate web
```

## Di belakang nginx yang sudah ada

Bila ingin memakai domain tanpa port, isi di `.env`: `PANEL_BIND=127.0.0.1`, `APP_URL=https://ssl.example.com`, dan `TRUSTED_PROXIES=*`. Jangan pakai `TRUSTED_PROXIES=*` bila `PANEL_BIND` bukan `127.0.0.1`. Lalu di nginx server:

```nginx
location / {
    proxy_pass https://127.0.0.1:8443;   # sesuai PANEL_PORT
    proxy_set_header Host $http_host;
    proxy_set_header X-Forwarded-For $remote_addr;
    proxy_set_header X-Forwarded-Proto https;
    proxy_read_timeout 320s;
    client_max_body_size 8m;
}
```

## Jaringan bentrok

Docker memilih subnet sendiri, biasanya `172.x`. Bila server target memakai rentang yang sama, panel tidak bisa menjangkaunya. Aktifkan baris `COMPOSE_FILE` dan ketiga baris `SUBNET_*` di `.env`, isi rentang yang tidak dipakai, lalu jalankan `sudo docker compose down` dan `sudo docker compose up -d`. Datanya tetap ada.

## Mencadangkan, memperbarui, mematikan

```bash
sudo sh -c 'umask 077; docker compose exec -T mysql sh -c "mysqldump --no-tablespaces -ussl_updater -p\$(cat /run/secrets/db_password) ssl_updater" > cadangan-$(date +%F).sql'
```

- **Memperbarui:** `sudo git pull` (atau ekstrak paket baru ke tempat yang sama), lalu jalankan `sudo scripts/install.sh`. `.env`, `secrets/`, dan data tetap dipakai.
- **Sesudah memperbarui**, buka menu Server. Bila server ditandai belum siap, jalankan **Siapkan server** lagi untuk memperbarui helpernya.
- **Mematikan:** `sudo docker compose down`. Jangan tambahkan `-v`, karena itu menghapus database.

## Tanpa internet

Di mesin yang punya internet, dengan arsitektur CPU yang sama dengan server tujuan:

```bash
scripts/export-offline.sh
```

Tambahkan `--with-ai` untuk menyertakan Ollama dan modelnya. Salin `dist/certpilot-offline.tar`, ekstrak, atur `.env`, lalu jalankan `scripts/install.sh` yang sama. Bila memakai AI:

```bash
docker compose --profile ai up -d --pull never ollama
```

```bash
docker compose exec -T ollama tar xzf - -C /root/.ollama < ollama-models.tar.gz
```

## AI

AI bersifat pilihan. Tanpa AI, semua deployment tetap berjalan. Untuk Ollama lokal: `docker compose --profile ai up -d ollama`, lalu `docker compose exec ollama ollama pull qwen2.5:7b`. Penyedia dan model diatur di menu Pengaturan.

## Operasi

| Keperluan | Perintah |
| --- | --- |
| Reset 2FA admin | `docker compose exec app php artisan ssl:user EMAIL --reset-2fa` |
| Periksa semua domain sekarang | `docker compose exec app php artisan ssl:monitor` |
| Backup sertifikat di target | Linux `/var/backups/ssl-updater`, Windows `C:\ProgramData\SslUpdater\backup` |
