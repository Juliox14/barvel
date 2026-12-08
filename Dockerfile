# syntax=docker/dockerfile:1.7

FROM node:24-bookworm-slim AS assets
WORKDIR /src
COPY package.json package-lock.json ./
RUN npm ci --ignore-scripts
COPY . .
RUN npm run build

FROM php:8.5-fpm-bookworm AS app

ENV APP_ROOT=/var/www/html \
    COMPOSER_ALLOW_SUPERUSER=1 \
    COMPOSER_HOME=/tmp/composer

RUN apt-get update && apt-get install -y --no-install-recommends \
        libicu-dev \
        libpq-dev \
        libcurl4-openssl-dev \
        libzip-dev \
        libpng-dev \
        libjpeg62-turbo-dev \
        libfreetype6-dev \
        libicu72 \
        libpq5 \
        libzip4 \
        libpng16-16 \
        libjpeg62-turbo \
        libfreetype6 \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j"$(nproc)" \
        bcmath \
        curl \
        exif \
        gd \
        intl \
        pcntl \
        pdo_pgsql \
        zip \
    && rm -rf /var/lib/apt/lists/* \
    && groupadd --gid 10001 barvel \
    && useradd --uid 10001 --gid barvel --home-dir /var/www --no-create-home --shell /usr/sbin/nologin barvel

COPY --from=composer:2.8 /usr/bin/composer /usr/local/bin/composer
WORKDIR /var/www/html
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --no-progress --prefer-dist --no-scripts
COPY --chown=10001:10001 . .
COPY --from=assets --chown=10001:10001 /src/public/build ./public/build
RUN mkdir -p storage/app/private storage/framework/cache/data storage/framework/sessions \
        storage/framework/views storage/framework/testing bootstrap/cache \
    && composer dump-autoload --no-dev --classmap-authoritative --no-interaction --no-scripts \
    && php artisan package:discover --ansi \
    && chown -R 10001:10001 storage bootstrap/cache \
    && chmod -R u=rwX,g=rwX,o= storage bootstrap/cache \
    && install -o 10001 -g 10001 -m 0640 deploy/runtime/php-fpm-healthcheck.conf /usr/local/etc/php-fpm.d/www.conf \
    && install -o 10001 -g 10001 -m 0755 deploy/runtime/entrypoint.sh /usr/local/bin/runtime-entrypoint \
    && install -o 10001 -g 10001 -m 0755 deploy/runtime/healthcheck.sh /usr/local/bin/runtime-healthcheck

USER 10001:10001
EXPOSE 9000
ENTRYPOINT ["/usr/local/bin/runtime-entrypoint"]
CMD ["fpm"]

FROM nginx:1.27-alpine AS web
ENV NGINX_ENVSUBST_FILTER=^(APP_HOST|CADDY_TRUSTED_IP)$
COPY deploy/runtime/nginx/default.conf.template /etc/nginx/templates/default.conf.template
COPY --from=assets /src/public /var/www/html/public
EXPOSE 80
USER 101:101
