# syntax=docker/dockerfile:1

# PHP version is set here only (ADR 0004). Upgrade: change, rebuild, run the tests.
ARG PHP_VERSION=8.4
# FrankenPHP version is set here only (ADR 0029). Its image ships the ZTS build of PHP.
ARG FRANKENPHP_VERSION=1.14

# NTS base: php-fpm (and later Swoole, RoadRunner).
FROM php:${PHP_VERSION}-fpm-trixie AS base-nts

RUN apt-get update \
    && apt-get install -y --no-install-recommends libicu-dev libpq-dev libzip-dev unzip \
    && docker-php-ext-install -j"$(nproc)" bcmath intl opcache pcntl pdo_pgsql sockets zip \
    && rm -rf /var/lib/apt/lists/*

COPY docker/php/php.ini $PHP_INI_DIR/conf.d/50-app.ini
COPY docker/php/fpm.conf /usr/local/etc/php-fpm.d/zz-app.conf

WORKDIR /var/www/html

# php-fpm, development: code is mounted from the host.
FROM base-nts AS fpm-dev

RUN mv "$PHP_INI_DIR/php.ini-development" "$PHP_INI_DIR/php.ini" \
    && pecl install xdebug-3.5.3 \
    && docker-php-ext-enable xdebug

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY docker/php/php-dev.ini $PHP_INI_DIR/conf.d/60-dev.ini

# Dev containers run as the host user's uid, which has no home directory in the image (ADR 0035).
ENV COMPOSER_HOME=/tmp/composer

# php-fpm, production: code and dependencies in the image, no Composer.
FROM base-nts AS fpm-prod

RUN mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"

COPY docker/php/opcache.ini $PHP_INI_DIR/conf.d/60-opcache.ini

COPY composer.json composer.lock ./
RUN --mount=type=bind,from=composer:2,source=/usr/bin/composer,target=/usr/bin/composer \
    composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction

COPY . .
RUN --mount=type=bind,from=composer:2,source=/usr/bin/composer,target=/usr/bin/composer \
    composer dump-autoload --no-dev --classmap-authoritative --no-interaction \
    && chown -R www-data:www-data storage bootstrap/cache

# ZTS base: FrankenPHP, started by Laravel Octane. Official FrankenPHP image, same Debian release as the NTS base.
FROM dunglas/frankenphp:${FRANKENPHP_VERSION}-php${PHP_VERSION}-trixie AS base-zts

RUN install-php-extensions bcmath intl pcntl pdo_pgsql sockets zip

COPY docker/php/php.ini $PHP_INI_DIR/conf.d/50-app.ini

WORKDIR /var/www/html

# Octane on FrankenPHP, development: code is mounted from the host.
# --max-requests=1 restarts the worker after every request, so code changes apply without a reload (ADR 0030).
FROM base-zts AS frankenphp-dev

RUN mv "$PHP_INI_DIR/php.ini-development" "$PHP_INI_DIR/php.ini" \
    && install-php-extensions xdebug-3.5.3

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY docker/php/php-dev.ini $PHP_INI_DIR/conf.d/60-dev.ini

# Dev containers run as the host user's uid (ADR 0035): no home directory, and Caddy must write its state anywhere it can.
ENV COMPOSER_HOME=/tmp/composer
RUN chmod -R a+rwX /data /config

ENTRYPOINT []
CMD ["php", "artisan", "octane:start", "--server=frankenphp", "--host=0.0.0.0", "--port=8000", "--max-requests=1"]

# Octane on FrankenPHP, production: code and dependencies in the image, no Composer.
FROM base-zts AS frankenphp-prod

RUN mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"

COPY docker/php/opcache.ini $PHP_INI_DIR/conf.d/60-opcache.ini

COPY composer.json composer.lock ./
RUN --mount=type=bind,from=composer:2,source=/usr/bin/composer,target=/usr/bin/composer \
    composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction

COPY . .
RUN --mount=type=bind,from=composer:2,source=/usr/bin/composer,target=/usr/bin/composer \
    composer dump-autoload --no-dev --classmap-authoritative --no-interaction \
    && chown -R www-data:www-data public storage bootstrap/cache /data/caddy /config/caddy

USER www-data

ENTRYPOINT []
CMD ["php", "artisan", "octane:start", "--server=frankenphp", "--host=0.0.0.0", "--port=8000"]
