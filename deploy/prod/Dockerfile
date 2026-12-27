# Built from the root of the repository. Two images: `app` (PHP) and `web` (nginx with the public files).
FROM php:8.4-fpm-bookworm AS app

RUN apt-get update \
    && apt-get install -y --no-install-recommends unzip libpq-dev libicu-dev libzip-dev \
    && rm -rf /var/lib/apt/lists/* \
    && docker-php-ext-install -j"$(nproc)" pdo_pgsql pgsql intl zip bcmath pcntl opcache \
    && pecl install redis \
    && docker-php-ext-enable redis

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
ENV COMPOSER_ALLOW_SUPERUSER=1

WORKDIR /var/www/backend

# The packages come first: they change less often than the code, so a release builds faster.
COPY backend/composer.json backend/composer.lock ./
RUN composer install --no-dev --no-interaction --no-progress --no-scripts --no-autoloader

COPY backend ./
RUN mkdir -p bootstrap/cache storage/app/private storage/app/public storage/logs \
        storage/framework/cache/data storage/framework/sessions storage/framework/views \
    && composer install --no-dev --no-interaction --no-progress --optimize-autoloader \
    && rm -f /usr/bin/composer \
    && chown -R www-data:www-data storage bootstrap/cache

COPY deploy/prod/php.ini /usr/local/etc/php/conf.d/zz-udhiyah.ini
COPY deploy/prod/fpm.conf /usr/local/etc/php-fpm.d/zz-udhiyah.conf
COPY --chmod=755 deploy/prod/entrypoint.sh /usr/local/bin/entrypoint

ARG RELEASE=unknown
ENV APP_RELEASE=${RELEASE}

USER www-data
ENTRYPOINT ["entrypoint"]
CMD ["php-fpm"]

FROM nginx:1.28-alpine AS web
COPY deploy/prod/nginx.conf /etc/nginx/conf.d/default.conf
COPY deploy/prod/php.conf /etc/nginx/php.conf
COPY --from=app /var/www/backend/public /var/www/backend/public
