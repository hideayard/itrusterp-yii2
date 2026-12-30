# Deploy API iTrustERP (Yii2) ke Hosting

Panduan langkah demi langkah menaruh API ini di hosting/VPS agar bisa dipakai frontend Astro
(mis. Cloudflare Pages `itrust-erp`).

> Alternatif tanpa hosting: menjalankan API **di laptop** dan mengeksposnya lewat
> **Cloudflare Tunnel** — lihat [`TUNNEL.md`](./TUNNEL.md).

Daftar isi:

1. [Prasyarat](#1-prasyarat)
2. [Siapkan paket deploy dari lokal](#2-siapkan-paket-deploy-dari-lokal)
3. [Opsi A — VPS (Nginx + PHP-FPM)](#3-opsi-a--vps-nginx--php-fpm)
4. [Opsi B — Shared hosting (cPanel)](#4-opsi-b--shared-hosting-cpanel)
5. [Import database](#5-import-database)
6. [Konfigurasi `.env`](#6-konfigurasi-env)
7. [Verifikasi](#7-verifikasi)
8. [Menyambungkan ke frontend (Cloudflare Pages)](#8-menyambungkan-ke-frontend-cloudflare-pages)
9. [Hardening & operasional](#9-hardening--operasional)
10. [Deploy ulang (update versi)](#10-deploy-ulang-update-versi)
11. [Update di server Docker (Yii + database)](#11-update-di-server-docker-yii--database)
12. [Troubleshooting](#12-troubleshooting)
13. [Checklist akhir](#13-checklist-akhir)

---

## 1. Prasyarat

| Kebutuhan | Keterangan |
|---|---|
| PHP | **≥ 8.2** (`composer.json`), dengan ekstensi: `pdo_mysql`, `mbstring`, `openssl`, `json`, `curl`, `fileinfo`, `xml`, `intl` |
| Database | MySQL 8 atau MariaDB 10.4+ |
| Composer | Composer 2 (di VPS) atau upload `vendor/` hasil build lokal (di shared hosting) |
| Web server | Apache (mod_rewrite) atau Nginx + PHP-FPM |
| Domain & HTTPS | **Wajib HTTPS** — token Bearer & cookie dikirim di header |
| Akses CLI/SSH | Opsional untuk shared hosting, sangat disarankan di VPS |

> **Document root HARUS diarahkan ke folder `web/`, bukan root proyek.** Kalau tidak, `.env`,
> `config/`, dan `vendor/` bisa diunduh siapa saja.

---

## 2. Siapkan paket deploy dari lokal

```powershell
cd E:\laragon6\www\ERP\aureuserp-yii2

# 1) vendor untuk produksi (tanpa paket dev)
composer install --no-dev --optimize-autoloader

# 2) dump database (struktur + data)
& "E:\laragon6\bin\mysql\mysql-8.4.3-winx64\bin\mysql.exe" -u root `
  -e "mysqldump --single-transaction --routines --triggers --add-drop-table aureuserp > aureuserp.sql"

# 3) paket zip (kecualikan .git & berkas lokal)
Compress-Archive -Path .\* -DestinationPath ..\itrust-api.zip -Force
```

Yang **tidak boleh** ikut naik: `.env` lokal, folder `.git`, `runtime/logs` (boleh, tapi tidak perlu).

---

## 3. Opsi A — VPS (Nginx + PHP-FPM)

Contoh Ubuntu 22.04/24.04, domain `api.domainmu.com`, aplikasi di `/var/www/itrust-api`.

```bash
# 1) Paket dasar
sudo apt update
sudo apt install -y nginx mysql-server php8.2-fpm php8.2-mysql php8.2-mbstring \
  php8.2-xml php8.2-curl php8.2-intl php8.2-zip unzip git

# 2) Ambil kode
sudo mkdir -p /var/www && cd /var/www
sudo git clone https://github.com/<USERNAME>/itrusterp-yii2.git itrust-api
cd /var/www/itrust-api

# 3) Dependensi produksi
composer install --no-dev --optimize-autoloader

# 4) Konfigurasi lingkungan
cp .env.example .env
nano .env         # isi DB, YII_ENV=prod, kunci cookie acak

# 5) Hak akses (hanya folder yang perlu ditulis)
sudo chown -R www-data:www-data /var/www/itrust-api
sudo chmod -R 775 runtime web/assets
```

Nginx (`/etc/nginx/sites-available/itrust-api`):

```nginx
server {
    listen 80;
    server_name api.domainmu.com;
    root /var/www/itrust-api/web;      # <-- WAJIB ke /web
    index index.php;

    client_max_body_size 32m;

    location / {
        try_files $uri $uri/ /index.php$is_args$args;
    }

    location ~ \.php$ {
        include snippets/fastcgi-php.conf;
        fastcgi_pass unix:/run/php/php8.2-fpm.sock;

        # WAJIB: teruskan header Authorization ke PHP, kalau tidak semua request
        # ber-token (Bearer) akan dijawab 401 Unauthorized.
        fastcgi_param HTTP_AUTHORIZATION $http_authorization;
    }

    location ~ /\.(?!well-known) { deny all; }   # blokir .env dll
    location ~* \.(sql|log|md|json|lock)$ { deny all; }
}
```

```bash
sudo ln -s /etc/nginx/sites-available/itrust-api /etc/nginx/sites-enabled/
sudo nginx -t && sudo systemctl reload nginx

# HTTPS gratis
sudo apt install -y certbot python3-certbot-nginx
sudo certbot --nginx -d api.domainmu.com
```

---

## 4. Opsi B — Shared hosting (cPanel)

1. **Upload kode**: `File Manager` → upload `itrust-api.zip` ke luar `public_html`
   (mis. `/home/user/itrust-api`), lalu Extract. Atau pakai **Git™ Version Control** di cPanel.
2. **Dependensi**: kalau ada akses SSH → `composer install --no-dev --optimize-autoloader`.
   Kalau tidak: jalankan di lokal, lalu upload folder `vendor/` hasilnya.
3. **Document root**: cPanel → *Domains* → pilih subdomain → **Document Root** diarahkan ke
   **`/home/user/itrust-api/web`** (WAJIB). Kalau kolom Document Root tidak bisa diubah ke luar
   `public_html`, opsi alternatif:
   - taruh proyek di luar `public_html`, lalu isi `public_html` dengan isi folder `web/`
     (`index.php`, `.htaccess`, `css/`, `js/`, `images/`, `assets/`) dan ubah baris `require`
     di `index.php` menjadi `__DIR__ . '/../itrust-api/vendor/autoload.php'`; atau
   - buat `public_html` sebagai symlink ke `itrust-api/web` (`ln -s`).
   > **Cek cepat**: buka `https://subdomain.domainmu.com/.env` — harus **403/404**. Kalau
   > terbaca (200), document root salah dan kredensial DB ikut terekspos.
4. **PHP version**: cPanel → *MultiPHP Manager* → pilih **8.2+** untuk subdomain tersebut.
5. **`.env`**: buat via File Manager (Copy dari `.env.example`) dan isi nilainya.
6. **Permission**: `runtime/` dan `web/assets/` → **775** (atau 755 bila suid/permission ketat).
7. **Apache rewrite**: `web/.htaccess` sudah disertakan. Pastikan `AllowOverride All` aktif
   (biasanya standar di cPanel).

### 4.1 Bahaya document root = root proyek (dan cara menutupnya)

Kalau subdomain diarahkan ke **root proyek** (bukan `web/`), berkas berikut bisa diunduh publik:

| URL | Risiko |
|---|---|
| `/.env` | 🔴 kredensial database, kunci cookie |
| `/.git/…` | 🔴 seluruh riwayat kode |
| `/vendor/composer/installed.json`, `/composer.json`, `/composer.lock` | versi paket (memudahkan eksploitasi CVE) |
| `/runtime/logs/app.log` | jejak error, kadang berisi query/data |
| `/yii`, `/requirements.php` | utilitas CLI/instalasi |

**Solusi terbaik: ubah Document Root subdomain ke folder `web/`.**
cPanel → **Domains** → baris `erp.itrust-tech.id` → **Manage** → **Document Root** →
`/home/USER/erp.itrust-tech.id/web` → **Save**. Sesudah itu `.env` otomatis tidak terjangkau
karena berada di luar document root.

**Bila hosting tidak mengizinkan Document Root diubah**, tambahkan `.htaccess` di **document root
saat ini** (root proyek) untuk menutup berkas sensitif. Berkas ini **tidak** bisa meneruskan
request ke `web/` tanpa merusak PATH_INFO, jadi base URL API menjadi
`https://domainmu.com/subfolder/web/admin/api/v1` — tidak masalah karena frontend (Astro/Worker)
memanggil API dari sisi server, URL-nya tidak terlihat pengguna.

```apache
RewriteEngine On

# Tolak berkas sensitif berawalan titik (.env, .git, .htaccess, …),
# /.well-known/ dikecualikan untuk verifikasi SSL.
RewriteCond %{REQUEST_URI} !/\.well-known/
RewriteRule (^|/)\. - [F,L]

# Tolak ekstensi sensitif
RewriteRule \.(env|sql|log|md|lock|yml|yaml|neon|sh|ps1|bat|dist|json)$ - [F,L]

# Tolak folder internal & utilitas CLI
RewriteRule ^(vendor|config|runtime|tests|scripts)(/|$) - [F,L]
RewriteRule ^(yii|yii\.bat|requirements\.php|codeception\.yml|Vagrantfile|docker-compose\.yml)$ - [F,L]

# Root proyek: tidak ada halaman di sini
RewriteRule ^$ - [F,L]
```

> Jangan memakai `<FilesMatch>` + `Require all denied`: pada hosting dengan `AllowOverride`
> terbatas direktif itu memicu **500 Internal Server Error**. Versi rewrite-only di atas aman.

**Pilihan paling rapi (tetap disarankan):** kalau document root tidak bisa dipindah, pindahkan
**isi folder `web/`** ke document root dan simpan proyek di luar document root, lalu ubah bagian
`require` di `index.php` menunjuk ke lokasi proyek (mis. `/home/USER/itrust-api/vendor/autoload.php`,
`/home/USER/itrust-api/config/web.php`) dan `$envFile` ke `/home/USER/itrust-api/.env`.

**Setelah menyegel**, wajib lakukan rotasi kredensial karena `.env` sudah pernah terbaca publik:

1. cPanel → *MySQL® Databases* → ubah password user DB; perbarui `.env`.
2. Ganti `AUREUS_COOKIE_VALIDATION_KEY` dengan nilai acak baru.
3. Hapus/putar ulang token: kosongkan tabel `personal_access_tokens` **saat tidak ada sesi aktif**
   (`TRUNCATE personal_access_tokens;`) sehingga token lama tidak berlaku.
4. Hapus isi `runtime/logs/*.log` bila pernah terekspos.

---

## 5. Import database

**Di VPS:**

```bash
mysql -u root -p -e "CREATE DATABASE aureuserp CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
mysql -u root -p -e "CREATE USER 'aureuserp'@'localhost' IDENTIFIED BY 'rahasia';
                     GRANT ALL PRIVILEGES ON aureuserp.* TO 'aureuserp'@'localhost'; FLUSH PRIVILEGES;"
mysql -u aureuserp -p aureuserp < aureuserp.sql
```

**Di cPanel:** *MySQL® Databases* → buat database + user → *phpMyAdmin* → pilih database → **Import**
→ pilih `aureuserp.sql` → Go.

Catatan:

- Repo ini **tidak memakai migrasi**; skema berasal dari dump di atas. Jadi dump wajib disiapkan.
- Seed role/permission (idempoten, aman diulang) bila perlu:
  ```bash
  php scripts/seed-roles.php
  ```
- Sesuaikan nama DB/user di `.env` dengan yang dibuat hosting (cPanel biasanya memberi prefix,
  mis. `user_aureuserp`).

### 5.1 Mengubah skema pada database yang SUDAH berjalan

Dump `docker/mysql/init/erp.sql` **hanya** diimpor saat volume database masih kosong. Pada
instalasi yang sudah berisi data, **mengedit `erp.sql` tidak mengubah database** — perubahan
skema harus diterapkan lewat migrasi.

Contoh: kolom status pembayaran (`payment_status`) pada sales order & purchase order.
Bila kolom ini belum ada, API menjawab **`500 {"message":"Server Error."}`** saat menyimpan
order, karena model mencoba menyimpan atribut yang tidak dikenal.

**Docker (disarankan, sinkron semua migrasi penting sekaligus):**

```bash
# dari root repo aureuserp-yii2
# Menjalankan migrate-soft-delete.sql + seed izin restore/force_delete (idempoten).
bash scripts/sync-soft-delete.sh
```

**Docker (jalankan satu migrasi SQL manual):**

```bash
# `root_password` = nilai MYSQL_ROOT_PASSWORD di docker/env/db.env — ganti bila beda.
docker exec -i itrust-db sh -c 'MYSQL_PWD=root_password mysql -uroot erp' \
  < docker/mysql/migrate-soft-delete.sql

# setelah migrasi soft delete, seed izin restore/force_delete:
docker exec itrust-api php scripts/seed-restore-permissions.php --yes
```

> Jangan menulis `MYSQL_PWD=<root_password>`: shell membaca `<` sebagai redirect
> dan gagal dengan `sh: root_password: No such file or directory`. Isi nilai aslinya.

**MySQL biasa** (VPS/cPanel):

```bash
mysql -u NAMA_USER -p NAMA_DATABASE < docker/mysql/migrate-payment-status.sql
```

Migrasi yang tersedia di `docker/mysql/`:

| Berkas | Isi |
|---|---|
| `migrate-payment-status.sql` | kolom `payment_status` di sales & purchase order |
| `migrate-currency-idr.sql` | kolom `*_idr` untuk nominal Rupiah |
| `migrate-soft-delete.sql` | kolom `deleted_at` + index untuk soft delete semua tabel bisnis |
| `migrate-expenses.sql` | tabel modul Expenses (`expenses_categories`, `expenses_expenses`) |
| `migrate-payroll.sql` | tabel modul Payroll (komponen, gaji karyawan, slip gaji + rincian) |
| `migrate-assets.sql` | tabel modul Aset (`assets_categories`, `assets_assets`) + seed kategori bergerak/tidak bergerak |
| `migrate-opening-assets.sql` | kolom `assets_assets.opening_move_id` (aset tetap dari wizard Setup Saldo Awal) |
| `migrate-funds.sql` | tabel modul Dana (`funds_accounts`, `funds_transactions`, `funds_requests`) + seed dana accounting/kas |
| `migrate-expense-planning.sql` | kolom perencanaan/realisasi di `expenses_expenses` (`actual_amount`, `fund_committed_amount`, `returned_amount`, `fund_request_id`, `settled_at`) |
| `migrate-expense-type.sql` | kolom `type` di `expenses_expenses` (`employee` = harian/karyawan, `asset_repair` = perbaikan aset) — dipakai filter & dashboard |
| `migrate-user-settings.sql` | tabel `user_settings` (tema & modul tersembunyi per pengguna) untuk `/settings` |
| `migrate-user-sidebar-order.sql` | kolom `user_settings.sidebar_order` (JSON urutan menu + sub menu yang disembunyikan) untuk `/settings/sidebar` |
| `migrate-module-plugins.sql` | baris `plugins` untuk modul yang belum ada (expenses, payroll, funds, assets, chatter, system, master) agar aktif/nonaktif modul di `/settings` tersambung ke `plugins.is_active` |
| `migrate-journal-soft-delete.sql` | kolom `deleted_at` pada tabel jurnal (`accounts_account_move_lines`, `accounts_account_moves`, `accounts_journals`) |
| `migrate-tax-entries.sql` | kolom pajak PPN/PPh di `sales_entries` & `purchases_entries` (`ppn_persen`, `ppn_bulat`, `ppn_amount`, `pph22_*`, `pph23_*`) |
| `migrate-tax-expenses.sql` | kolom pajak & tautan penjualan di `expenses_expenses` (`ppn_*`, `pph23_*`, `sale_entry_id`) |
| `migrate-account-transfers.sql` | tabel `account_transfers` (riwayat transfer rekening + `move_id`) |

> **Kalau `/expenses` di frontend menjawab `500 Server Error`** di server: kolom
> perencanaan/realisasi (`actual_amount`, `fund_committed_amount`, `returned_amount`,
> `fund_request_id`, `settled_at`) atau kolom `type` belum ada. Jalankan
> `bash scripts/sync-update.sh --no-build` — migrasi `migrate-expense-planning.sql`
> dan `migrate-expense-type.sql` akan menambahkannya (aman diulang). Pastikan juga
> `migrate-expenses.sql` dan `migrate-funds.sql` sudah diterapkan, lalu rebuild API dengan
> `docker compose up -d --build` agar kode PHP baru dipakai.

> **Kalau `/accounting/cashflow` (atau dashboard Accounting) menjawab
> `500 Server Error`** di server: kolom `deleted_at` pada tabel jurnal belum ada.
> Jalankan `bash scripts/sync-update.sh --no-build` — migrasi
> `migrate-journal-soft-delete.sql` akan menambahkannya. Kode Cashflow sendiri
> sekarang sudah aman (filter `deleted_at` hanya dipakai bila kolomnya ada), jadi
> 500 tidak akan terjadi lagi setelah API di-rebuild.

> Modul **Cashflow** dan dashboard Accounting tidak punya tabel sendiri — keduanya
> membaca jurnal yang sudah ada (`accounts_account_moves` / `accounts_account_move_lines`
> dengan akun `asset_cash`). Yang dibutuhkan hanya kolom `deleted_at` pada tabel jurnal,
> dan itu dipastikan oleh `migrate-journal-soft-delete.sql`.

Skrip migrasi bersifat **idempoten** — aman dijalankan berulang. Untuk server Docker, semua
migrasi di atas dijalankan sekaligus oleh `bash scripts/sync-update.sh` (lihat bagian 11).
Yii membaca skema tabel per request (schema cache tidak diaktifkan), jadi migrasi tidak
memerlukan restart khusus.

---

## 6. Konfigurasi `.env`

`.env` dimuat otomatis oleh `web/index.php`, jadi **tidak perlu** menyetel env di Nginx/PHP-FPM.
Kalau env sudah ada di web server, nilainya tidak akan ditimpa.

```dotenv
YII_ENV=prod                 # mematikan YII_DEBUG
YII_DEBUG=false

AUREUS_DB_HOST=localhost
AUREUS_DB=aureuserp
AUREUS_DB_USER=aureuserp
AUREUS_DB_PASSWORD=rahasia

# php -r "echo bin2hex(random_bytes(32));"
AUREUS_COOKIE_VALIDATION_KEY=<kunci-acak-64-karakter>

AUREUS_CORS_ORIGINS=https://itrust-erp.pages.dev
AUREUS_TOKEN_TTL_DAYS=90

# Notifikasi error ke Telegram (opsional; kosongkan untuk mematikan)
AUREUS_TELEGRAM_BOT_TOKEN=
AUREUS_TELEGRAM_CHAT_ID=
AUREUS_TELEGRAM_THREAD_ID=
AUREUS_TELEGRAM_LOG_LEVELS=error
AUREUS_TELEGRAM_MIN_INTERVAL=60
```

### 6.1 Notifikasi error ke Telegram

Error backend bisa dikirim otomatis ke Telegram — berguna untuk memantau server
tanpa membuka log. Cukup isi dua variabel; bila salah satu kosong, fitur mati.

**Cara mendapatkan nilainya:**

1. Chat **@BotFather** di Telegram → `/newbot` → salin **token**
   (bentuk `123456789:AAH...`) → isi `AUREUS_TELEGRAM_BOT_TOKEN`.
2. Buat grup (mis. "ERP Error") → tambahkan bot ke grup.
3. Ambil chat ID: kirim pesan apa pun ke grup, lalu buka
   `https://api.telegram.org/bot<TOKEN>/getUpdates` dan lihat `"chat":{"id":...}`.
   Untuk grup, ID biasanya negatif (mis. `-1001234567890`).

### 6.2 Grup dengan Topics (forum)

Bila grup memakai **Topics**, pesan tanpa topik akan masuk ke "General".
Untuk mengarahkan ke topik tertentu, isi `AUREUS_TELEGRAM_THREAD_ID`:

1. Buka grup → klik kanan topik tujuan → **Copy Link**. URL berbentuk
   `https://t.me/c/1234567890/42` — angka terakhir (`42`) adalah thread ID.
2. Isi `AUREUS_TELEGRAM_THREAD_ID=42`.

Alternatif: kirim pesan di topik itu, lalu lihat `getUpdates` dan ambil
`"message_thread_id"` dari objek `message`.

**Yang dikirim:** error server — exception tak terduga (5xx) **dan** semua error
level `error` (default; bisa `error,warning`). Pesan memuat app id, waktu UTC,
`METHOD URL`, `ref`, kategori, pesan exception, lokasi file:baris, dan 6 baris
stack trace pertama. `ref` sama dengan yang tampil ke klien, sehingga keluhan
pengguna mudah dicocokkan:

```bash
docker exec itrust-api grep <ref> runtime/logs/app.log
```

Error 4xx (validasi 422, izin 403, 404) **tidak** dikirim ke Telegram — itu bukan
kegagalan server. `AUREUS_TELEGRAM_MIN_INTERVAL` membatasi frekuensi (default 60
detik) agar error beruntun tidak membanjiri grup; batas ini berlaku lintas-request
lewat cache aplikasi.

> **Penting untuk Docker:** `.env` di root **tidak** ikut ke dalam image
> (lihat `.dockerignore`). Container membaca variabel dari `docker/env/api.env`
> (dipasang `docker-compose.yml` → `env_file`). Jadi di server Docker isikan
> `AUREUS_TELEGRAM_*` di **`docker/env/api.env`**, lalu
> `docker compose up -d` (atau `bash scripts/sync-update.sh`). Tanpa itu, fitur
> tetap mati walau `.env` berisi token.

Cek cepat apakah container sudah membaca token:

```bash
docker exec itrust-api sh -c 'test -n "$AUREUS_TELEGRAM_BOT_TOKEN" && echo "token: ada" || echo "token: KOSONG"'
```

Uji kirim tanpa menunggu error sungguhan (mengirim satu pesan uji ke grup):

```bash
docker exec itrust-api php -r '
require "/var/www/html/vendor/autoload.php";
require "/var/www/html/vendor/yiisoft/yii2/Yii.php";
new yii\console\Application(require "/var/www/html/config/console.php");
Yii::error("Uji notifikasi Telegram dari iTrustERP", "application");
Yii::getLogger()->flush(true);
'
```

> Catatan: error fatal PHP **sebelum** framework siap (parse error, kehabisan
> memori) tidak tertangkap, tetap hanya masuk ke log file / error log web server.

---

## 7. Verifikasi

```powershell
# 0) Health check tanpa token — membuktikan rewrite + koneksi DB sudah benar
curl.exe -i https://api.domainmu.com/admin/api/v1
# harapan: 200 JSON {"data":{"name":"iTrustERP API","status":"ok","database":"connected",...}}

# 1) Login harus menjawab JSON + token
curl.exe -i -X POST https://api.domainmu.com/admin/api/v1/login `
  -H "Content-Type: application/json" `
  -d '{\"login\":\"admin\",\"password\":\"password-ku\"}'
```

Yang benar: `HTTP/1.1 200`, `content-type: application/json`, ada `"token"`.

```powershell
# 2) Endpoint terlindungi tanpa token -> 401 JSON (bukan halaman HTML/error 500)
curl.exe -i https://api.domainmu.com/admin/api/v1/products/products

# 3) Dengan token -> data
curl.exe -H "Authorization: Bearer <id>|<token>" -H "Accept: application/json" `
  https://api.domainmu.com/admin/api/v1/system/resources
```

Cek juga:

- `https://api.domainmu.com/` → 404 JSON (bukan tampilan error PHP/stack trace);
- `https://api.domainmu.com/.env` → **403/404** (tidak boleh terbaca);
- `runtime/logs/app.log` tidak berisi error baru.

---

## 8. Menyambungkan ke frontend (Cloudflare Pages)

1. Cloudflare Pages → project `itrust-erp` → *Settings → Variables*:
   `AUREUS_API_URL = https://api.domainmu.com/admin/api/v1`.
2. **CORS tidak diperlukan** untuk pola ini, karena Worker memanggil API dari sisi server.
   `AUREUS_CORS_ORIGINS` hanya perlu bila ada klien yang memanggil API langsung dari browser.
3. Kalau API ditaruh di belakang Cloudflare (proxy, awan oranye): aman untuk `GET`, tapi
   **jangan cache** `POST`/`PATCH`/`DELETE` dan endpoint login. Pastikan SSL mode **Full (strict)**.

---

## 9. Hardening & operasional

- `YII_ENV=prod` + `YII_DEBUG=false` (stack trace tidak bocor).
- Kunci `AUREUS_COOKIE_VALIDATION_KEY` unik per lingkungan; jangan commit `.env`.
- Batasi `AUREUS_CORS_ORIGINS` hanya ke domain frontend.
- Backup harian (cron):
  ```bash
  0 2 * * * mysqldump --single-transaction aureuserp | gzip > /backup/aureuserp-$(date +\%F).sql.gz
  ```
- Pantau `runtime/logs/app.log`; rotasi berkala.
- Opsional: `limit_req` di Nginx untuk endpoint login, dan `ufw` (buka hanya 80/443/SSH).
- Token bisa dicabut dengan menghapus barisnya di `personal_access_tokens` (jangan menghapus
  seluruh tabel saat pengguna sedang aktif — itu melogout semua orang).

---

## 9.1 Beban resource tinggi (CPU/proses 100%) sampai situs menggantung

Penyebab tersering di shared hosting:

1. **PHP dijalankan sebagai CGI/suPHP** → **setiap request memakai 1 proses baru** (tanpa
   opcache bersama). Beberapa request yang menggantung + lalu lintas bot sudah cukup membuat
   kuota 30 proses habis → semua request menggantung.
2. **Request menggantung menunggu database** (host/kredensial salah) — selama menunggu, satu
   proses tetap terpakai sampai PHP menyerah.
3. **Bot/pemindai** (`wp-login.php`, `phpinfo.php`, `php.ini`, `?C=M;O=A`) — kalau semua path
   diteruskan ke `index.php`, setiap probe membangkitkan proses PHP penuh (boot Yii2).

### Penanganan darurat (urutan)

1. **cPanel → Resource Usage → Processes**: hentikan proses PHP yang menggantung
   (*Kill*) atau restart layanan PHP dari panel.
2. **Setel ulang `web/.htaccess`** ke versi di repo: pola pemindai bot (`wp-login.php`,
   `phpinfo.php`, `php.ini`, …) kini dijawab **404 oleh Apache tanpa membangkitkan PHP**.
   Bila document root sudah menunjuk tepat ke folder `web/`, versi paling ketat tersedia di
   blok komentar berkas itu — hanya `/admin/api/v1` yang diteruskan ke PHP.
3. Bila masih penuh, aktifkan **mode pemeliharaan** sementara (blok komentar di `web/.htaccess`):
   hanya IP Anda yang boleh masuk, sisanya `503`.
4. **Perbaiki Database**: `AUREUS_DB_HOST=localhost`, nama DB/user ber-prefix akun, dan
   `PDO::ATTR_TIMEOUT => 5` di `config/db.php` supaya kegagalan DB cepat, bukan menggantung.
5. **Ganti handler PHP ke PHP-FPM** (cPanel → *MultiPHP Manager* / *Select PHP Handler*) dan
   aktifkan **OPcache** — proses jadi persisten, beban CPU turun drastis.
6. **Taruh Cloudflare di depan domain** (proxy) untuk menyaring bot, membatasi laju, dan
   menyembunyikan IP origin. Batasi juga `/admin/api/v1/login` dengan rate limit bila perlu.
7. Hapus folder `.git` dan berkas diagnostik (`dbtest.php`, `phpinfo.php`) dari document root.

### Verifikasi beban sudah normal

- cPanel → Resource Usage: CPU/RAM/proses kembali di bawah ~30%.
- `curl.exe -s https://api.domainmu.com/admin/api/v1` menjawab **< 1 detik**.
- `curl.exe -i https://api.domainmu.com/wp-login.php` menjawab **404 cepat** (ditangani Apache).

## 10. Deploy ulang (update versi)

```bash
cd /var/www/itrust-api
sudo -u www-data git pull
sudo -u www-data composer install --no-dev --optimize-autoloader
sudo rm -rf runtime/cache/* runtime/logs/*.log
sudo systemctl reload php8.2-fpm      # bila memakai OPcache
```

Di shared hosting tanpa SSH: upload berkas yang berubah, jalankan `composer install` bila
`composer.lock` berubah, lalu hapus isi `runtime/cache/` lewat File Manager.

> Untuk server yang memakai **Docker** (setup sama seperti lokal), ikuti bagian
> [11. Update di server Docker](#11-update-di-server-docker-yii--database) di bawah — satu
> perintah `bash scripts/sync-update.sh` sudah menangani kode Yii sekaligus migrasi database.

---

## 11. Update di server Docker (Yii + database)

Bagian ini untuk server yang menjalankan **setup Docker yang sama dengan lokal**:
container `itrust-db` (MySQL) + `itrust-api` (PHP/Apache), dikelola `docker compose`.

### 11.1 Satu perintah untuk semua

Setelah kode baru masuk ke server (`git pull` / upload), jalankan dari root repo
`aureuserp-yii2`:

```bash
bash scripts/sync-update.sh
```

Skrip itu berurutan:

| Langkah | Yang dilakukan |
|---|---|
| 1 | Memastikan container `itrust-db` dan `itrust-api` hidup |
| 2 | `docker compose up -d --build` → kode PHP Yii baru dipakai |
| 3 | Menerapkan **semua** `docker/mysql/migrate-*.sql` (idempoten) |
| 4 | Seed izin resource + izin `restore`/`force_delete` (idempoten) |
| 5 | Membersihkan `runtime/cache` Yii |
| 6 | Cek kesehatan API (`curl` ke `http://localhost:8888/`) |

Pilihan lain:

```bash
bash scripts/sync-update.sh --no-build     # hanya migrasi + permission (kode tidak berubah)
bash scripts/sync-update.sh --no-migrate   # hanya rebuild kode (tidak menyentuh DB)
bash scripts/sync-update.sh --help
```

Kalau container atau API belum jalan sama sekali, siapkan dulu:

```bash
bash scripts/docker-up.sh --build
```

### 11.2 Kalau ingin manual (tanpa skrip)

**a) Kode Yii berubah** (controller/model/config/halaman PHP):

```bash
git pull
docker compose up -d --build          # wajib, agar image berisi kode baru
docker exec itrust-api sh -c 'rm -rf runtime/cache/*'
```

**b) Skema database berubah** (migrasi baru di `docker/mysql/`):

```bash
git pull
for f in docker/mysql/migrate-*.sql; do
  echo "→ $f"
  docker exec -i itrust-db sh -c 'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" mysql -uroot "$MYSQL_DATABASE"' < "$f"
done
```

Satu migrasi saja:

```bash
docker exec -i itrust-db sh -c 'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" mysql -uroot "$MYSQL_DATABASE"' \
  < docker/mysql/migrate-payroll.sql
```

> `MYSQL_ROOT_PASSWORD` dan `MYSQL_DATABASE` dibaca dari env container (isi
> `docker/env/db.env`), jadi tidak perlu mengetik password. Jangan menulis
> `MYSQL_PWD=<password>` — shell membacanya sebagai redirect.

**c) Modul baru / izin baru** (mis. Expenses, Payroll):

```bash
docker exec itrust-api php scripts/seed-resource-permissions.php --yes
docker exec itrust-api php scripts/seed-restore-permissions.php --yes
```

**d) Frontend Astro** (bila halaman berubah — server menyajikan `dist/`):

```bash
cd ../aureuserp-astro
npm run build
# hentikan proses lama, lalu:
npm run start:dev          # atau start:prod di produksi
```

### 11.3 Verifikasi setelah update

```bash
# 1) API hidup
curl -s http://localhost:8888/ | head -c 200

# 2) jumlah tabel yang punya deleted_at (soft delete)
docker exec -i itrust-db sh -c 'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" mysql -uroot "$MYSQL_DATABASE" -e \
  "SELECT COUNT(*) tabel_deleted_at FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND COLUMN_NAME=\"deleted_at\";"'

# 3) tabel modul baru ada
docker exec -i itrust-db sh -c 'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" mysql -uroot "$MYSQL_DATABASE" -e \
  "SHOW TABLES LIKE \"payroll%\"; SHOW TABLES LIKE \"expenses%\";"'

# 4) izin modul baru terdaftar
docker exec -i itrust-db sh -c 'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" mysql -uroot "$MYSQL_DATABASE" -e \
  "SELECT COUNT(*) izin FROM permissions WHERE name LIKE \"%payroll%\" OR name LIKE \"%expense%\";"'

# 5) kolom perencanaan/realisasi expenses sudah ada (harus muncul 5 baris)
docker exec -i itrust-db sh -c 'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" mysql -uroot "$MYSQL_DATABASE" -e \
  "SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=\"expenses_expenses\" AND COLUMN_NAME IN (\"actual_amount\",\"fund_committed_amount\",\"returned_amount\",\"fund_request_id\",\"settled_at\");"'

# 6) kolom jenis pengeluaran sudah ada (harus muncul 1 baris: type)
docker exec -i itrust-db sh -c 'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" mysql -uroot "$MYSQL_DATABASE" -e \
  "SELECT COLUMN_NAME, COLUMN_DEFAULT FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=\"expenses_expenses\" AND COLUMN_NAME=\"type\";"'

# 7) tabel pengaturan per-user sudah ada
docker exec -i itrust-db sh -c 'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" mysql -uroot "$MYSQL_DATABASE" -e \
  "SHOW TABLES LIKE \"user_settings\";"'
```

Cek lewat API (token dari login):

```bash
TOKEN=$(curl -s http://localhost:8888/admin/api/v1/login \
  -H 'Content-Type: application/json' \
  -d '{"login":"admin","password":"admin123"}' | sed -E 's/.*"token":"([^"]+)".*/\1/')

curl -s -H "Authorization: Bearer $TOKEN" \
  "http://localhost:8888/admin/api/v1/payroll/payslips?per_page=1" | head -c 200
curl -s -H "Authorization: Bearer $TOKEN" \
  "http://localhost:8888/admin/api/v1/expenses/expenses?per_page=1" | head -c 200

# Dashboard akuntansi: pastikan ada kunci "monthly", "highlights", "cost_expenses"
curl -s -H "Authorization: Bearer $TOKEN" \
  "http://localhost:8888/admin/api/v1/accounting/dashboard?granularity=monthly" \
  | grep -o '"monthly"\|"highlights"\|"cost_expenses"' | sort -u

# Daftar perusahaan untuk dropdown Company (harus ada "id" dan "name")
curl -s -H "Authorization: Bearer $TOKEN" \
  "http://localhost:8888/admin/api/v1/support/companies" | head -c 200

# Pengaturan per-user (harus {"data":{"theme":"ocean","hidden_modules":[],"sidebar_order":{"groups":[],"items":[],"hidden_items":[]}}})
curl -s -H "Authorization: Bearer $TOKEN" \
  "http://localhost:8888/admin/api/v1/me/settings" | head -c 200

# Status plugin untuk sidebar/settings (harus {"data":[{"id":..,"name":"accounting","is_active":true...}]})
curl -s -H "Authorization: Bearer $TOKEN" \
  "http://localhost:8888/admin/api/v1/me/plugins" | head -c 200
```

### 11.4 Kalau ada yang gagal

| Gejala | Solusi |
|---|---|
| `! Container 'itrust-db' tidak berjalan` | `bash scripts/docker-up.sh` |
| `Unknown column ...` setelah update | Migrasi belum jalan → ulangi `bash scripts/sync-update.sh --no-build` |
| Endpoint modul baru `404 Resource not found` | Controller tidak ikut ter-build, atau file di container 0 byte. Cek `docker exec itrust-api wc -l /var/www/html/controllers/v1/PayrollController.php`, lalu `docker compose up -d --build` |
| `403 This action is unauthorized` | Izin belum di-seed → `docker exec itrust-api php scripts/seed-resource-permissions.php --yes` |
| Halaman Astro masih tampilan lama | `npm run build` lalu restart `npm run start:dev` (server menyajikan `dist/`, bukan `src/`) |
| `/accounting/cashflow` → `500 Server Error` | Kolom `deleted_at` tabel jurnal belum ada → `bash scripts/sync-update.sh --no-build`, lalu rebuild API |
| `/expenses` → `500 Server Error` (lokal normal) | Kolom perencanaan/realisasi atau `type` belum ada di server → `bash scripts/sync-update.sh` (jalankan migrasi + rebuild) |
| Dashboard Accounting tidak menampilkan kartu penghasilan bulanan/saldo berjalan | API belum di-rebuild dengan kode baru → `docker compose up -d --build`, lalu muat ulang halaman |
| Filter jenis pengeluaran kosong / error `Unknown column 'type'` | Migrasi `migrate-expense-type.sql` belum jalan → `bash scripts/sync-update.sh --no-build` |
| Dropdown Company kosong / hanya muncul "Perusahaan #1" | Endpoint `/support/companies` belum ada di server → `docker compose up -d --build` (tanpa migrasi) |
| Pengaturan tema/modul tidak tersimpan (kembali ke default) | Tabel `user_settings` atau endpoint `/me/settings` belum ada → `bash scripts/sync-update.sh` (migrasi + rebuild) |
| Simpan urutan sidebar di `/settings/sidebar` gagal / kembali default | Kolom `user_settings.sidebar_order` belum ada → jalankan migrasi `migrate-user-sidebar-order.sql` (`bash scripts/sync-update.sh --no-build`), lalu rebuild API |
| Toggle plugin di `/settings` gagal / sidebar tidak berubah saat plugin dinonaktifkan | Rebuild API (endpoint `/me/plugins` + migrasi `migrate-module-plugins.sql`) → `bash scripts/sync-update.sh`, lalu restart Astro |
| API `500` tanpa pesan | `docker exec itrust-api tail -50 runtime/logs/app.log` (atau grep `ref` dari pesan klien) |
| Error tidak masuk ke Telegram | (Docker) variabel harus di `docker/env/api.env`, bukan `.env`; cek `docker exec itrust-api sh -c 'echo $AUREUS_TELEGRAM_BOT_TOKEN'` lalu `docker compose up -d` |

### 11.5 Rollback

```bash
# kode: kembali ke commit sebelumnya lalu rebuild
git log --oneline -5
git checkout <commit-lama>
docker compose up -d --build

# database (hati-hati: menimpa data): pulihkan dari dump
docker exec -i itrust-db sh -c 'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" mysql -uroot "$MYSQL_DATABASE"' < backup.sql
```

Migrasi di repo ini hanya **menambah** kolom/tabel (tidak menghapus), jadi menjalankan
versi kode lama di atas skema baru umumnya tetap aman.

---

## 12. Troubleshooting

| Gejala | Penyebab & solusi |
|---|---|
| `500` tanpa pesan | Lihat `runtime/logs/app.log`. Umumnya `runtime/` tidak writable → `chmod -R 775 runtime web/assets` dan pastikan owner = user web server |
| Semua endpoint `404` | Document root belum diarahkan ke `web/`, atau rewrite mati. Apache: `AllowOverride All` + `.htaccess` ada. Nginx: `try_files $uri $uri/ /index.php$is_args$args` |
| `404` hanya di `/admin/api/v1/...` | Rewrite tidak jalan (`.htaccess` tidak terbaca) — cek `AllowOverride` |
| `502 Bad Gateway` | Socket PHP-FPM salah versi (`/run/php/php8.2-fpm.sock`) atau service mati |
| `SQLSTATE[HY000] [1045] Access denied` | Kredensial di `.env` salah; di cPanel nama DB/user ber-prefix |
| `Unknown column ...` | Dump DB tidak sesuai versi skema — impor ulang dump terbaru |
| `Could not open input file: vendor/autoload.php` | Belum `composer install` |
| Error PHP “requires 8.2” | Naikkan versi PHP di hosting (MultiPHP Manager) |
| **Semua request ber-token dijawab `401`** walau token benar | Header `Authorization` dibuang oleh web server: Apache/CGI → pastikan blok pass-through di `web/.htaccess` ada; Nginx → tambahkan `fastcgi_param HTTP_AUTHORIZATION $http_authorization;`. Uji: `curl -i -H "Authorization: Bearer x" ...` lalu cek apakah `$_SERVER['HTTP_AUTHORIZATION']` terisi |
| Redirect berulang ke HTTPS | API di belakang Cloudflare: pakai varian `RewriteCond %{HTTP:X-Forwarded-Proto} !https` di `web/.htaccess`, atau set SSL mode Cloudflare ke **Full (strict)** |
| Berkas statis (`/web/index.php`, `robots.txt`) balas `500` | Ada direktif `.htaccess` yang tidak diizinkan `AllowOverride` (`Options`, `DirectoryIndex`, `<FilesMatch>`/`Require`). Pakai `web/.htaccess` versi minimal — hanya blok `mod_rewrite` |
| Log Apache: `web/.htaccess: AllowOverride not allowed here` (request menggantung/500) | Blok **vhost** (`<VirtualHost>`, `<Directory>`, `AllowOverride`, `Require`) ikut tertempel ke berkas `.htaccess`. Direktif itu hanya sah di konfigurasi server, **bukan** di `.htaccess`. Ganti isi `web/.htaccess` dengan versi minimal (rewrite saja) |
| Log Apache: `AH00529: …/.git/.htaccess pcfg_openfile: Permission denied` | Folder `.git` ikut ter-upload ke hosting (tidak terbaca Apache → log banjir). Hapus `.git` dari document root: `rm -rf .git` atau via File Manager |
| `.env`, `composer.json`, `vendor/`, `yii` bisa diunduh | Document root masih menunjuk **root proyek**, bukan `web/`. Perbaiki document root, lalu **rotasi kredensial DB + `AUREUS_COOKIE_VALIDATION_KEY`** karena sudah terekspos |
| Login 200 tapi daftar data kosong | Scope perusahaan/ownership: cek `company_id` user & data, atau gunakan akun dengan role `Admin` |
| CORS error di browser | Isi `AUREUS_CORS_ORIGINS` dengan origin frontend (hanya bila klien memanggil API langsung) |
| Cepat logout | `AUREUS_TOKEN_TTL_DAYS` kecil; token juga hilang bila tabel `personal_access_tokens` dibersihkan |
| Aset/gambar 404 | `web/assets/` tidak writable atau belum dibuat |
| `.env` bisa dibuka dari browser | Document root salah (harus `web/`) — segera perbaiki |
| CPU / Physical Memory / Number of Processes di cPanel **100%** dan situs menggantung | Lihat §9.1 di bawah |

---

## 13. Checklist akhir

- [ ] PHP ≥ 8.2 + ekstensi wajib aktif (`php requirements.php` untuk memastikan)
- [ ] Document root = `web/` dan `https://api.domainmu.com/.env` tidak dapat diakses
- [ ] `composer install --no-dev --optimize-autoloader` selesai
- [ ] `.env` terisi: DB, `YII_ENV=prod`, kunci cookie acak
- [ ] Database + user dibuat, dump diimpor, `scripts/seed-roles.php` dijalankan (bila perlu)
- [ ] `runtime/` dan `web/assets/` writable oleh user web server
- [ ] `GET /admin/api/v1` → 200 JSON `status: ok` (health check)
- [ ] `POST /admin/api/v1/login` → 200 + token JSON
- [ ] `GET /admin/api/v1/products/products` tanpa token → 401 JSON
- [ ] HTTPS aktif (certbot/Cloudflare) dan redirect 80 → 443
- [ ] `AUREUS_API_URL` di Cloudflare Pages sudah menunjuk ke domain API
- [ ] Backup DB terjadwal
- [ ] (Docker) `bash scripts/sync-update.sh` dijalankan setelah setiap update dan berakhir tanpa error
