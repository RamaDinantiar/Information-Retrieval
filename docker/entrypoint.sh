#!/bin/sh
# Dijalankan tiap container start, sebelum supervisord.
set -e

cd /var/www/html

# Volume yang dipasang Coolify biasanya dimiliki root; pastikan www-data bisa menulis.
mkdir -p storage/app/private storage/framework/cache storage/framework/sessions storage/framework/views storage/logs bootstrap/cache
chown -R www-data:www-data storage bootstrap/cache

if [ -z "$APP_KEY" ]; then
    echo "APP_KEY kosong. Isi di Environment Variables Coolify (php artisan key:generate --show)." >&2
    exit 1
fi

run_as_www() {
    su www-data -s /bin/sh -c "$1"
}

# Migrasi hanya bila diminta (RUN_MIGRATIONS=true). Deploy pertama: jalankan manual, lihat docs/08-deployment.md.
if [ "$RUN_MIGRATIONS" = "true" ]; then
    run_as_www "php artisan migrate --force"
fi

# Cache konfigurasi dibuat saat start karena .env/variabel baru tersedia di runtime, bukan saat build.
run_as_www "php artisan config:cache && php artisan route:cache && php artisan view:cache && php artisan event:cache"

exec "$@"
