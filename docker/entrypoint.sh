#!/bin/sh
set -e
cd /var/www/html

# Cache konfigurasi & view dari environment variable Cloud Run
php artisan config:cache
php artisan route:cache
php artisan view:cache
chown -R www-data:www-data storage bootstrap/cache

case "$1" in
  web)    exec /usr/bin/supervisord -c /etc/supervisor/supervisord.conf ;;
  worker) exec php artisan queue:work redis --sleep=3 --tries=3 --timeout=600 --max-time=3600 ;;
  *)      exec "$@" ;;
esac
