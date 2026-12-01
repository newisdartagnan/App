FROM php:8.3-fpm-alpine

RUN apk add --no-cache \
    postgresql-dev libzip-dev icu-dev oniguruma-dev \
    freetype-dev libjpeg-turbo-dev libpng-dev su-exec \
    autoconf dpkg-dev dpkg file g++ gcc libc-dev make pkgconf re2c \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j$(nproc) \
        pdo_pgsql pgsql zip intl mbstring bcmath opcache pcntl gd \
    && pecl install redis \
    && docker-php-ext-enable redis \
    && apk del autoconf dpkg-dev dpkg file g++ gcc libc-dev make pkgconf re2c \
    && sed -i 's|error_log = /proc/self/fd/2|error_log = /dev/stderr|g' /usr/local/etc/php-fpm.d/docker.conf \
    && sed -i 's|access.log = /proc/self/fd/2|access.log = /dev/stdout|g' /usr/local/etc/php-fpm.d/docker.conf

RUN apk add --no-cache nodejs npm

# qpdf relie les pièces jointes au compte rendu : un PDF joint doit se lire
# dans le document du prescripteur, pas s'y annoncer. Les bibliothèques PHP
# libres butent sur les tables de références compressées des PDF récents.
RUN apk add --no-cache qpdf

# pg_dump : le bouton « Sauvegarder » de la page Maintenance et la
# sauvegarde quotidienne du planificateur.
RUN apk add --no-cache postgresql16-client

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www

RUN mkdir -p storage/logs bootstrap/cache \
    && chmod 777 storage bootstrap/cache

COPY composer.json composer.lock* ./
RUN composer install --no-dev --no-autoloader --prefer-dist --no-scripts

COPY package.json package-lock.json* ./
RUN npm install --ignore-scripts

COPY . .

RUN find . -name "*.php" -type f -exec sed -i '1s/^\xEF\xBB\xBF//' {} + \
    && npm ci && npm run build \
    && composer dump-autoload --no-dev --optimize --no-scripts \
    && rm -f bootstrap/cache/packages.php bootstrap/cache/services.php \
    && mkdir -p storage/logs bootstrap/cache \
    && chmod -R 777 storage bootstrap/cache \
    && chown -R www-data:www-data /var/www

# Tenue en charge : pool PHP-FPM élargi et OPcache (voir docker/php/).
ENV PHP_FPM_MAX_CHILDREN=24
COPY docker/php/zz-dpi-pool.conf /usr/local/etc/php-fpm.d/zz-dpi-pool.conf
COPY docker/php/dpi-performance.ini /usr/local/etc/php/conf.d/zz-dpi-performance.ini

COPY docker-entrypoint.sh /usr/local/bin/
RUN chmod +x /usr/local/bin/docker-entrypoint.sh

ENTRYPOINT ["docker-entrypoint.sh"]
EXPOSE 9000
CMD ["php-fpm"]
