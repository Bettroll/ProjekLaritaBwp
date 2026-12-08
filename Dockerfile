# Satu image untuk semua komponen Cloud Run:
#   web     -> Nginx + PHP-FPM (larita-web)
#   worker  -> php artisan queue:work (larita-worker)
#   lainnya -> dijalankan langsung, mis. "php artisan migrate --force" (Cloud Run Job)
FROM php:8.5-fpm

# Paket sistem: Nginx + Supervisor (menjalankan Nginx dan PHP-FPM bersamaan)
RUN apt-get update \
 && apt-get install -y --no-install-recommends nginx supervisor unzip \
 && rm -rf /var/lib/apt/lists/*

# Ekstensi PHP (redis = phpredis untuk Memorystore, pcntl = timeout queue worker)
COPY --from=mlocati/php-extension-installer:2 /usr/bin/install-php-extensions /usr/local/bin/
RUN install-php-extensions pdo_mysql redis opcache bcmath zip pcntl intl

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html

# Install dependency dulu agar layer ini di-cache saat hanya kode yang berubah
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction --no-progress

COPY . .
RUN mkdir -p storage/framework/cache/data storage/framework/sessions storage/framework/views \
        storage/logs storage/app/reports bootstrap/cache \
 && composer dump-autoload --optimize --no-dev \
 && chown -R www-data:www-data storage bootstrap/cache

COPY docker/nginx.conf /etc/nginx/sites-available/default
COPY docker/supervisord.conf /etc/supervisor/supervisord.conf
COPY docker/php.ini /usr/local/etc/php/conf.d/zz-larita.ini
COPY docker/php-fpm.conf /usr/local/etc/php-fpm.d/zz-larita.conf
COPY docker/entrypoint.sh /usr/local/bin/entrypoint
RUN sed -i 's/\r$//' /usr/local/bin/entrypoint && chmod +x /usr/local/bin/entrypoint

ENV PORT=8080
EXPOSE 8080
ENTRYPOINT ["entrypoint"]
CMD ["web"]
