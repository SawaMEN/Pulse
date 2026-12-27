FROM php:8.5-fpm-alpine

RUN apk add --no-cache \
        libpng libjpeg-turbo libwebp freetype libzip ffmpeg oniguruma mysql-client \
    && apk add --no-cache --virtual .build-deps \
        $PHPIZE_DEPS libpng-dev libjpeg-turbo-dev libwebp-dev freetype-dev libzip-dev oniguruma-dev \
    && docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp \
    && docker-php-ext-install -j$(nproc) pdo pdo_mysql gd exif zip mbstring \
    && pecl install redis \
    && docker-php-ext-enable redis \
    && apk del .build-deps \
    && rm -rf /tmp/pear

COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
COPY docker/php.ini /usr/local/etc/php/conf.d/pulse.ini
WORKDIR /var/www/html
COPY --chown=www-data:www-data . /var/www/html/

RUN mkdir -p /var/www/html/uploads/avatars /var/www/html/uploads/posts /var/www/html/uploads/stories \
             /var/www/html/uploads/chat /var/www/html/uploads/videos /var/www/html/uploads/voice \
             /var/www/html/uploads/groups /var/www/html/storage/cache /var/www/html/storage/backups \
    && chown -R www-data:www-data /var/www/html/uploads /var/www/html/config /var/www/html/storage \
    && chmod -R 775 /var/www/html/uploads /var/www/html/storage

RUN COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --no-plugins --no-scripts --no-interaction --prefer-dist
USER www-data
EXPOSE 9000
