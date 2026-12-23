#!/usr/bin/env sh
set -eu

cd /var/www/html

# Ensure writable storage structure exists (important for fresh Docker volumes)
mkdir -p \
    storage/app/private \
    storage/app/private/backups \
    storage/app/public \
    storage/framework/cache/data \
    storage/framework/sessions \
    storage/framework/testing \
    storage/framework/views \
    storage/logs \
    bootstrap/cache

chown -R www-data:www-data storage bootstrap/cache
chmod -R ug+rwx storage bootstrap/cache

# Ensure public storage symlink exists (public/ is owned by root)
if [ ! -L public/storage ]; then
    ln -sfn /var/www/html/storage/app/public /var/www/html/public/storage
fi

# Clear stale framework caches before caching current environment
su -s /bin/sh www-data -c "php artisan optimize:clear --no-interaction" || true

# Check if installation is already completed (installation.json or existing .env DB with IT user)
IS_INSTALLED="$(su -s /bin/sh www-data -c 'php -r "
    \$path = getenv(\"DRIVEHUB_INSTALLATION_PATH\") ?: \"/var/www/html/storage/app/private/installation.json\";
    if (is_file(\$path)) {
        \$data = json_decode((string) file_get_contents(\$path), true);
        echo !empty(\$data[\"installed\"]) ? \"1\" : \"0\";
        exit(0);
    }
    echo \"0\";
"')"

if [ "$IS_INSTALLED" = "1" ]; then
    echo "[entrypoint] Instalasi terdeteksi. Menjalankan migrasi database otomatis..."
    su -s /bin/sh www-data -c "php artisan migrate --force --no-interaction" || \
        echo "[entrypoint] PERINGATAN: Migrasi gagal saat start (periksa koneksi database)."
    su -s /bin/sh www-data -c "php artisan optimize --no-interaction" || true
else
    echo "[entrypoint] Instalasi belum selesai. Setup Wizard siap diakses di /setup."
    su -s /bin/sh www-data -c "php artisan route:cache --no-interaction" || true
    su -s /bin/sh www-data -c "php artisan view:cache --no-interaction" || true
    su -s /bin/sh www-data -c "php artisan config:cache --no-interaction" || true
fi

exec /usr/bin/supervisord -n -c /etc/supervisor/conf.d/supervisord.conf
