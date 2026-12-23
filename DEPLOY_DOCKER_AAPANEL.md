# Panduan Deploy AST DriveHub via aaPanel GUI (Docker Compose) & Nginx Proxy Manager

Alur akses produksi:

```text
Browser / APK Android (HTTPS)
  -> Nginx Proxy Manager (SSL & Force HTTPS untuk drivehub.ast.co.id)
    -> aaPanel Website / PHP Project (192.255.1.27 port 80, Reverse Proxy ke 127.0.0.1:8086)
      -> Docker Container ast-drivehub (Nginx + PHP 8.5-FPM + Supervisor schedule:work)
```

---

## Langkah 1 — Pastikan Image GHCR Sudah Tersedia & Public (1 Kali Saja)

1. Push kode ke branch `main` di `https://github.com/PTAST-INDONESIA/drive-hub`.
2. Buka tab **Actions** dan pastikan ketiga job selesai hijau:
   - `Test Laravel & Frontend`
   - `Build & Verify Docker Image`
   - `Push Image to GHCR`
3. Buka `https://github.com/PTAST-INDONESIA` → tab **Packages** → klik **`drive-hub`** → **Package settings** → **Change visibility** → pilih **Public**.

*(Jika package dibuat Private, tambahkan dulu credential `ghcr.io` di aaPanel → **Docker → Repository → Add Repository** memakai Personal Access Token dengan izin `read:packages`.)*

---

## Langkah 2 — Generate `APP_KEY`

Jalankan salah satu perintah berikut di terminal server (atau terminal lokal), lalu simpan hasilnya untuk ditempel ke `.env` pada Langkah 3:

```bash
echo "base64:$(openssl rand -base64 32)"
```

---

## Langkah 3 — Deploy Container lewat GUI aaPanel (**Docker → Docker Compose**)

1. Masuk aaPanel → menu **Docker** → tab **Docker Compose** → klik **Add Compose**.
2. Isi **Compose Name** (atau Project Name):
   ```text
   ast-drivehub
   ```
3. Pada kotak **`compose.yaml`**, copy-paste seluruh blok berikut:

```yaml
services:
  ast-drivehub:
    image: ghcr.io/ptast-indonesia/drive-hub:${IMAGE_TAG:-latest}
    container_name: ast-drivehub
    restart: unless-stopped
    ports:
      - "127.0.0.1:${APP_PORT:-8086}:80"
    env_file:
      - .env
    volumes:
      - drivehub_storage:/var/www/html/storage
    healthcheck:
      test: ["CMD-SHELL", "curl -fsS http://127.0.0.1/up || exit 1"]
      interval: 30s
      timeout: 5s
      retries: 3
      start_period: 20s
    logging:
      driver: json-file
      options:
        max-size: "10m"
        max-file: "3"

volumes:
  drivehub_storage:
```

4. Pada kotak **`.env`**, copy-paste seluruh blok berikut *(sama dengan file `.env.docker.example`)*, lalu ganti baris `APP_KEY=` dengan hasil dari Langkah 2:

```dotenv
IMAGE_TAG=latest
APP_PORT=8086

APP_NAME="AST DriveHub"
APP_ENV=production
APP_DEBUG=false
APP_KEY=base64:GANTI_DENGAN_APP_KEY_BARU_ANDA
APP_URL=https://drivehub.ast.co.id
TRUSTED_PROXIES=*

APP_LOCALE=id
APP_FALLBACK_LOCALE=en
APP_MAINTENANCE_DRIVER=file
BCRYPT_ROUNDS=12

LOG_CHANNEL=stack
LOG_STACK=single,stderr
LOG_LEVEL=warning

SESSION_DRIVER=file
SESSION_LIFETIME=720
SESSION_ENCRYPT=true
SESSION_PATH=/
SESSION_DOMAIN=null
SESSION_SECURE_COOKIE=true
SESSION_HTTP_ONLY=true
SESSION_SAME_SITE=lax

BROADCAST_CONNECTION=log
FILESYSTEM_DISK=local
QUEUE_CONNECTION=sync
CACHE_STORE=file

VITE_APP_NAME="${APP_NAME}"
```

5. Klik **Save / Confirm** dan tunggu hingga aaPanel selesai menarik image dan status container `ast-drivehub` menjadi **Running** (`127.0.0.1:8086->80/tcp`).

---

## Langkah 4 — Buat Website Proxy di aaPanel (**Website → PHP Project**)

1. Masuk aaPanel → menu **Website** → tab **PHP Project** → klik **Add site**:
   - **Domain:** `drivehub.ast.co.id`
   - **PHP Version:** `Static` *(PHP berjalan di dalam Docker, tidak butuh PHP host)*
   - **Database:** `No database`
   - **Create FTP:** tidak perlu
   - Klik **Confirm / Submit**.
2. **Jangan aktifkan SSL / Force HTTPS di aaPanel** karena SSL & Force HTTPS ditangani oleh Nginx Proxy Manager.
3. Klik nama domain `drivehub.ast.co.id` → tab **Reverse Proxy** → klik **Add Reverse Proxy**:
   - **Proxy Name:** `ast-drivehub`
   - **Target URL:** `http://127.0.0.1:8086`
   - **Sent Domain:** `$host`
   - Klik **Confirm / Submit**.
4. Pada daftar Reverse Proxy `ast-drivehub`, klik tombol **Conf** (Config), lalu pastikan blok `location ^~ /` memakai konfigurasi berikut *(otomatis bekerja baik **dengan Nginx Proxy Manager** maupun **SSL langsung di aaPanel**)*:

```nginx
location ^~ /
{
    set $forwarded_proto $http_x_forwarded_proto;
    if ($forwarded_proto = "") {
        set $forwarded_proto $scheme;
    }

    proxy_pass http://127.0.0.1:8086;
    proxy_set_header Host $host;
    proxy_set_header X-Real-IP $remote_addr;
    proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
    proxy_set_header X-Forwarded-Proto $forwarded_proto;
    proxy_set_header X-Forwarded-Host $host;

    client_max_body_size 110M;
    proxy_read_timeout 180s;
    proxy_send_timeout 180s;
    proxy_connect_timeout 60s;
    proxy_request_buffering off;
    proxy_http_version 1.1;
}
```

5. Klik **Save**.

---

## Langkah 5 — Atur Domain & SSL di Nginx Proxy Manager (NPM)

1. Buka **Nginx Proxy Manager** → menu **Hosts → Proxy Hosts → Add Proxy Host**.
2. Tab **Details**:
   - **Domain Names:** `drivehub.ast.co.id`
   - **Scheme:** `http`
   - **Forward Hostname / IP:** `192.255.1.27`
   - **Forward Port:** `80`
   - **Cache Assets:** OFF
   - **Block Common Exploits:** ON
   - **Websockets Support:** ON
3. Tab **SSL**:
   - **SSL Certificate:** pilih sertifikat SSL untuk `drivehub.ast.co.id` / wildcard `*.ast.co.id` (atau *Request a new SSL Certificate* via Let's Encrypt)
   - **Force SSL:** ON
   - **HTTP/2 Support:** ON
4. Tab **Advanced** *(Custom Nginx Configuration)* — copy-paste blok berikut:

```nginx
client_max_body_size 110M;
proxy_read_timeout 180s;
proxy_send_timeout 180s;
proxy_connect_timeout 60s;
proxy_request_buffering off;
```

5. Klik **Save**.

---

## Langkah 6 — Setup Wizard Awal di Browser

1. Buka **`https://drivehub.ast.co.id`** di browser.
2. Aplikasi otomatis membuka halaman **`/setup`**:
   - **Langkah 1 (Kesiapan Server):** pastikan PHP 8.5, folder `storage`, driver SQLite & SQL Server semuanya siap.
   - **Langkah 2 (Database):** pilih **Microsoft SQL Server** atau **SQLite**, klik **Uji Koneksi**, lalu lanjut untuk menjalankan migrasi otomatis.
   - **Langkah 3 (Server SMTP):** isi SMTP perusahaan atau klik **Lewati / Atur Nanti**.
   - **Langkah 4 (Akun IT Pertama):** isi **NIK**, **Nama Lengkap**, dan **Kata Sandi**, lalu klik **Selesaikan Instalasi**.
3. Setelah selesai, `/setup` otomatis terkunci dan Anda langsung bisa login ke Dashboard IT.

---

## Cara Update, Rollback & Upgrade PHP

### Update Rutin (Saat Ada Build Baru dari GitHub Actions)

1. Pastikan workflow GitHub Actions di `PTAST-INDONESIA/drive-hub` sudah hijau.
2. Buka aaPanel → **Docker → Docker Compose** → pilih **`ast-drivehub`** → klik tombol **`Update Image`**.
3. Selesai. Konfigurasi database (`installation.json`), SQLite, backup, dan log tetap aman di volume `drivehub_storage`, serta migrasi baru dijalankan otomatis.

### Rollback ke Versi Sebelumnya

1. Lihat tag commit lama di GitHub → tab **Packages → `drive-hub`** (misal `sha-a1b2c3d`).
2. Di aaPanel → **Docker → Docker Compose → `ast-drivehub`** → kotak **`.env`**, ubah:
   ```dotenv
   IMAGE_TAG=sha-a1b2c3d
   ```
3. Klik **Save**, lalu klik **`Update Image`**.

### Upgrade Versi PHP di Masa Depan

1. Ubah baris `ARG PHP_VERSION=8.5` di file `Dockerfile` (misal ke `8.6`), lalu push ke GitHub.
2. GitHub Actions otomatis mengetes seluruh ekstensi (`pdo_sqlsrv`, `pdo_sqlite`, dsb.) dan smoke test container sebelum publish.
3. Jika hijau, klik **`Update Image`** di aaPanel.

---

## Troubleshooting Singkat

- **Error `419 Page Expired` atau CSS/JS tidak termuat (Mixed Content):**
  Pastikan pada Reverse Proxy aaPanel terpasang blok `$forwarded_proto` di atas (`X-Forwarded-Proto $forwarded_proto`), dan di `.env` container terpasang `TRUSTED_PROXIES=*`, `APP_URL=https://...`, `SESSION_SECURE_COOKIE=true`.
- **Error `413 Request Entity Too Large` saat impor backup `.zip`:**
  Pastikan `client_max_body_size 110M;` sudah terpasang di **keduanya**: Nginx Proxy Manager (tab Advanced) **dan** Reverse Proxy aaPanel (tombol Conf).
- **Cek kesehatan container:** buka `https://drivehub.ast.co.id/up` (harus tampil halaman hijau `Application up` / HTTP 200).
