# 08 · Deployment Produksi

[← Kembali ke README](../README.md)

Urutan langkah memasang IR Lab di server produksi. Centang tiap butir saat dikerjakan.
Untuk instalasi di komputer sendiri, lihat [07 · Instalasi](07-installation.md).

## 0. Server lab: Docker + Coolify (jalur yang dipakai)

Server lab (Ubuntu, Docker, Coolify, Traefik, Cloudflare Tunnel) **tidak** memakai Nginx/PHP/Supervisor/cron di OS.
Semuanya ada di dalam satu image ([`Dockerfile`](../Dockerfile), konfigurasi di [`docker/`](../docker/)): PHP-FPM,
Nginx, queue worker, dan scheduler berjalan bersama di satu container. Bagian 1 sampai 4 di bawah tetap berlaku
sebagai penjelasan untuk server biasa (tanpa Docker); untuk server lab, ikuti bagian ini.

### Yang disediakan Coolify di luar aplikasi

- [ ] **MySQL 8** sebagai resource database di Coolify (database `ir_lab`, user khusus). Catat nama host internalnya untuk `DB_HOST`.
- [ ] **Redis** (boleh yang sudah ada dan dipakai bersama). Aplikasi ini memakai `REDIS_PREFIX=irlab-`, database `0` (sesi) dan `1` (cache). Website lain di Redis yang sama wajib memakai nomor database dan prefix berbeda.
- [ ] **Aplikasi** dari repo GitHub, Build Pack = **Dockerfile**, port **80**, domain `https://portal.informationretrieval-itpln.site`.

### Pengaturan aplikasi di Coolify

- [ ] **Environment Variables**: isi dari [`.env.production.example`](../.env.production.example). `APP_KEY` buat dengan `php artisan key:generate --show` (di laptop atau Terminal Coolify), jangan pakai ulang key lokal. Secret (`DB_PASSWORD`, `REDIS_PASSWORD`, `GRAPH_CLIENT_SECRET`) hanya diketik di dasbor Coolify.
- [ ] **Persistent Storage** (WAJIB, tanpa ini semua berkas unggahan hilang tiap deploy): volume ke `/var/www/html/storage/app`.
- [ ] **Health check**: path `/up`, port 80 (image sudah punya `HEALTHCHECK` sendiri).
- [ ] **Jangan** aktifkan redirect HTTPS di container atau Nginx: HTTPS diurus Cloudflare, dan redirect akan membuat loop.
- [ ] **Backup terjadwal**: database (fitur backup Coolify ke disk terpisah) dan volume `storage/app`. Cadangan di disk yang sama dengan data tidak menolong.

### Deploy pertama (database kosong)

1. Deploy aplikasi dengan `RUN_MIGRATIONS=false`. Container naik, tetapi halaman belum bisa dipakai karena tabel belum ada.
2. Terminal Coolify pada container aplikasi: `php artisan migrate --force`, lalu `php artisan db:seed --class=AdminSeeder --force` (kata sandi Admin acak ditampilkan **sekali**, catat).
3. Untuk deploy berikutnya, `RUN_MIGRATIONS=true` boleh dinyalakan agar migrasi berjalan otomatis; matikan lagi bila ingin mengendalikannya manual.

Jangan impor dump database atau salin folder `storage/` dari komputer pengembangan.

### Traefik dan IP klien (WAJIB diuji)

Rantai: Cloudflare, `cloudflared`, Traefik, aplikasi. `TRUSTED_PROXIES` diisi rentang privat
(`10.0.0.0/8,172.16.0.0/12,192.168.0.0/16,127.0.0.1`) di `.env`. Kode aplikasi tidak diubah.

- [ ] Setelah deploy, login dari satu perangkat lalu buka **Audit Log**: kolom IP harus berisi IP perangkat itu, **bukan** IP internal (`10.x`, `172.x`, `192.168.x`) dan bukan sama untuk semua orang.
- [ ] Jika IP salah: tambahkan `forwardedHeaders.trustedIPs` pada entrypoint Traefik (konfigurasi proxy Coolify) agar header dari `cloudflared` tidak dibuang, lalu ulangi uji. Cadangan terakhir: aplikasi membaca header `CF-Connecting-IP`.
- [ ] Gejala yang harus dikenali: semua pengguna terkunci login bersamaan berarti semua terbaca satu IP.

### Sumber daya (server bersama, HDD)

PHP-FPM dibatasi 8 proses (`docker/php-fpm.conf`), queue worker 1 proses, memori PHP 256 MB. Sesi dan cache di Redis
untuk mengurangi tulis kecil ke HDD; antrean tetap di database. Pantau sisa disk dan RAM selama 2 sampai 4 minggu pertama.

### Email (Microsoft Graph)

Server harus bisa keluar ke `login.microsoftonline.com` dan `graph.microsoft.com` port 443. Uji dari container:
`php artisan tinker`, kirim satu email ke akun sendiri (lihat [Serah terima](12-serah-terima.md)).

## 1. Kebutuhan server

- [ ] PHP 8.4+ dengan ekstensi: `pdo_mysql`, `mbstring`, `xml`, `dom`, `fileinfo`, `zip`, `gd`, `intl` (`zip` dan `gd` dipakai ekspor Rekap Jam Ngawas: xlsx dan gambar tanda tangan)
- [ ] MySQL 8 (buat database & user khusus, bukan `root`)
- [ ] Composer 2; Node.js 20+ hanya untuk build aset (boleh di mesin lain)
- [ ] HTTPS aktif (sertifikat, mis. Let's Encrypt)
- [ ] Batas unggah PHP & web server minimal 25 MB (ZIP submission & lampiran maks. 20 MB):
    - `php.ini`: `upload_max_filesize = 25M`, `post_max_size = 25M`
    - Nginx: `client_max_body_size 25M;`
- [ ] Document root web server menunjuk ke folder `public/` (bukan ke root proyek)

## 2. File `.env` produksi

Salin dari [`.env.production.example`](../.env.production.example) (sudah berisi nilai aman untuk produksi), lalu isi
nilai yang kosong. Bagian terpenting:

```dotenv
APP_ENV=production          # WAJIB: route /dev/login-as hanya aktif bila local
APP_DEBUG=false             # WAJIB: tanpa ini detail error & kode tampil ke pengunjung
APP_URL=https://<domain-lab>
LOG_LEVEL=warning

DB_DATABASE=ir_lab
DB_USERNAME=<user-khusus>
DB_PASSWORD=<kata-sandi-kuat>

SESSION_DRIVER=database
SESSION_LIFETIME=30
SESSION_SECURE_COOKIE=true  # cookie sesi hanya lewat HTTPS

QUEUE_CONNECTION=database

MAIL_MAILER=graph           # lokal memakai "log"; produksi harus email sungguhan
MAIL_FROM_ADDRESS=lab.ir@itpln.ac.id
MAIL_FROM_NAME="IR Lab"
GRAPH_TENANT_ID=...         # dari App registration di Entra ID
GRAPH_CLIENT_ID=...
GRAPH_CLIENT_SECRET=...     # kedaluwarsa; catat tanggalnya (docs/12-serah-terima.md)
GRAPH_MAIL_FROM=lab.ir@itpln.ac.id
```

- [ ] Server di belakang reverse proxy, CDN, atau WAF? Isi `TRUSTED_PROXIES` (IP proxy dipisah koma, atau `*`).
      Tanpa ini semua pengguna terbaca berasal dari satu IP (IP proxy), sehingga batas percobaan login/daftar/reset
      per IP menjadi satu batas untuk semua orang, HSTS tidak terkirim, dan IP di audit log salah. Kosongkan bila
      Nginx langsung menerima koneksi pengguna.
- [ ] `php artisan key:generate` (sekali saja, saat pemasangan pertama)
- [ ] `chmod 600 .env`; pastikan `.env` tidak bisa diakses dari browser dan tidak ikut ke git

Email dipakai untuk: kode OTP reset password, password sementara akun baru/impor, verifikasi email
registrasi, dan **semua notifikasi penting** (tugas, nilai, tenggat, laporan ngawas, pengumuman, pengingat harian, dll.)
untuk semua peran. Notifikasi email dikirim lewat antrean, jadi **worker antrean wajib berjalan** (bagian 4); saklar
global ada di Admin › Pengaturan Sistem › Notifikasi Email.

## 3. Pasang kode

```bash
composer install --no-dev --optimize-autoloader
npm ci && npm run build          # atau salin folder public/build hasil build
php artisan migrate --force      # JANGAN migrate:fresh — menghapus semua data
php artisan config:cache
php artisan route:cache
php artisan view:cache
php artisan event:cache
```

- [ ] Folder `storage/` dan `bootstrap/cache/` dapat ditulis oleh user web server
- [ ] Buat akun Admin tetap: isi `ADMIN_NAME` & `ADMIN_EMAIL` di `.env` (biarkan
      `ADMIN_PASSWORD` kosong agar dibuatkan acak), lalu:

```bash
php artisan config:clear
php artisan db:seed --class=AdminSeeder --force
php artisan config:cache
```

Kata sandi sementara tampil sekali di terminal dan wajib diganti saat login pertama.
Bila memakai `ADMIN_PASSWORD` (min. 12 karakter, huruf besar-kecil & angka), hapus dari
`.env` setelahnya. Menjalankan ulang aman: akun yang sudah ada tidak diubah.

- [ ] Data & akun demo (`admin@irlab.test`, kata sandi `password`) **tidak bisa** dibuat di
      produksi: seeder demo menolak jalan di luar `APP_ENV=local`/`testing`, dan
      `db:seed` biasa di produksi hanya membuat Admin tetap di atas.

- [ ] Database produksi **dibuat baru** dari migrasi dan `AdminSeeder` di atas. **Jangan mengimpor dump
      database atau menyalin `storage/` dari komputer pengembang**: isinya data demo dan data uji (akun
      `@example.*` dan `@irlab.test`, tugas `[DEMO]`, laporan uji). Data itu sengaja dibiarkan di lokal
      untuk pengembangan dan peragaan, dan tidak perlu dihapus karena tidak pernah masuk ke produksi.

Setelah itu akun lain dibuat/diimpor dari menu Admin › Pengguna.

## 4. Proses latar belakang (wajib)

### Antrean (queue worker)

Tanpa ini, **ekspor ZIP/Excel tertahan di status "Antre"** dan **semua email (password
sementara, notifikasi) tidak terkirim**. Jalankan terus-menerus lewat Supervisor:

```ini
; /etc/supervisor/conf.d/ir-lab-worker.conf
[program:ir-lab-worker]
command=php /var/www/ir-lab/artisan queue:work --sleep=3 --tries=1 --timeout=320
user=www-data
autostart=true
autorestart=true
stopwaitsecs=330
stdout_logfile=/var/www/ir-lab/storage/logs/worker.log
```

`--timeout` harus lebih besar dari batas job rekap (300 detik), dan `DB_QUEUE_RETRY_AFTER` (default 330, di `.env`)
harus lebih besar lagi dari `--timeout`; bila lebih kecil, job yang masih berjalan diambil ulang worker lain
dan ekspor bisa ditandai gagal padahal selesai.

- [ ] `supervisorctl reread && supervisorctl update && supervisorctl start ir-lab-worker`
- [ ] Setiap kali deploy kode baru: `php artisan queue:restart`

### Penjadwal (cron)

Menjalankan tugas otomatis. Tanpa cron, **sesi kelas tidak mulai/berhenti sendiri** dan Pre-Test tidak terbuka.

| Perintah                 | Jadwal       | Fungsi                                                                     |
| ------------------------ | ------------ | -------------------------------------------------------------------------- |
| `meetings:sync`          | tiap menit   | Mulai/akhiri sesi sesuai jam kelas, buka Pre-Test                          |
| `announcements:notify`   | tiap 5 menit | Notifikasi pengumuman terjadwal                                            |
| `tasks:remind-deadlines` | tiap jam     | Pengingat tenggat H-1 (lonceng + email)                                    |
| `reminders:send`         | harian 08:00 | Pengingat: laporan belum diisi, belum menilai, menunggu verifikasi         |
| `signatures:remind`      | Senin 08:00  | Pengingat tanda tangan belum diunggah                                      |
| `shifts:expire-swaps`    | tiap jam     | Kedaluwarsakan pengajuan tukar shift                                       |
| `exports:prune`          | harian       | Hapus file ekspor > 7 hari                                                 |
| `queue:prune-failed`     | harian       | Buang job gagal > 48 jam                                                   |
| `housekeeping:prune`     | harian       | Hapus notifikasi terbaca > 90 hari (apa pun > 1 tahun) dan OTP kedaluwarsa |

```cron
* * * * * cd /var/www/ir-lab && php artisan schedule:run >> /dev/null 2>&1
```

- [ ] Cron terpasang untuk user web server

## 5. Data awal setelah login Admin

- [ ] Admin › Pengguna: buat **minimal dua Admin pribadi** (mis. kepala lab & koordinator).
      Akun dari `AdminSeeder` cukup untuk pemasangan & darurat; kerja harian lewat akun
      pribadi agar audit log jelas. Saat pergantian pengurus, Admin baru menonaktifkan yang lama.
- [ ] Admin › Semester: buat & aktifkan semester berjalan
- [ ] Admin › Ruang & Denah: periksa ruang "Lab IR" dan denah kursinya
- [ ] Admin › Pengaturan Sistem: tentukan apakah pendaftaran mandiri dibuka, domain email kampus
- [ ] Admin › Kelas & Jadwal: isi **Nama dosen** tiap kelas (tampil di laporan kegiatan harian Word)
- [ ] Template laporan mengawas ada di `resources/templates/laporan-mengawas.docx`
      (ikut di repo; kop & logo diubah langsung di file Word, penanda `${...}` jangan dihapus)

## 6. Uji setelah deploy

- [ ] `https://<domain>/dev/login-as/admin` → **404** (kalau terbuka, `APP_ENV` belum `production`)
- [ ] Buka halaman yang tidak ada → halaman 404 ramah, bukan halaman debug Laravel
- [ ] `curl -I https://<domain>/login` memuat `Strict-Transport-Security`, `X-Frame-Options`
- [ ] Masuk sebagai Admin lalu buka Audit Log: kolom IP berisi IP perangkat Anda, bukan IP proxy/server
- [ ] Admin › Pengaturan Sistem › Notifikasi Email menyala; buat satu notifikasi (mis. terbitkan tugas) → email masuk ke akun penerima
- [ ] Login dengan NIM dan dengan email; 6 kali salah → diminta menunggu
- [ ] Lupa password → email benar-benar masuk
- [ ] Unggah tugas PDF/ZIP sebagai Praktikan, buka & nilai sebagai Asisten
- [ ] Generate › Single DOC langsung terunduh; ZIP/Excel berubah dari "Antre" ke "Selesai"
- [ ] Buat akun lewat Admin › Pengguna → email password sementara terkirim

## 7. Cadangan (backup)

Data penting ada di dua tempat — cadangkan keduanya setiap hari:

- [ ] Database: `mysqldump ir_lab > ir_lab-$(date +%F).sql`
- [ ] File unggahan: folder `storage/app/private/` (lampiran tugas, submission, foto laporan, poster)

Simpan cadangan di luar server dan uji pemulihannya sesekali.

## 8. Darurat: semua Admin terkunci

Aplikasi selalu menyisakan minimal satu Admin aktif (Admin aktif terakhir tidak bisa
dinonaktifkan atau diturunkan perannya). Bila tetap kehilangan akses — lupa kata sandi,
email tidak terkirim, atau pemegang akun sudah tidak ada — pulihkan dari server:

```bash
php artisan lab:recover-admin <email-akun>
```

Akun itu dijadikan Admin aktif, semua sesinya diakhiri, dan kata sandi sementara baru
ditampilkan sekali di terminal (wajib diganti saat login). Tindakan ini tercatat di audit
log (`user.admin_recovered`). Bila akunnya belum ada, buat dengan `AdminSeeder` (bagian 3).
