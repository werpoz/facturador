FROM dunglas/frankenphp:1-php8.4 AS base

RUN install-php-extensions intl bcmath gmp zip pdo_pgsql pcntl opcache
WORKDIR /app

FROM base AS vendor
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
RUN apt-get update && apt-get install -y --no-install-recommends unzip && rm -rf /var/lib/apt/lists/*
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --no-scripts --no-autoloader --prefer-dist
COPY . .
RUN mkdir -p bootstrap/cache storage/app/private storage/app/public storage/logs \
        storage/framework/cache/data storage/framework/sessions storage/framework/views \
    && composer dump-autoload --no-dev --optimize

FROM node:22-slim AS assets
WORKDIR /app
COPY package.json package-lock.json ./
RUN npm ci
COPY --from=vendor /app/ ./
RUN npm run build

FROM base
COPY docker/prod/php.ini /usr/local/etc/php/conf.d/zz-app.ini
RUN cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"
COPY --from=vendor /app/ ./
COPY --from=assets /app/public/build ./public/build
COPY --chmod=755 docker/prod/entrypoint.sh /usr/local/bin/app-entrypoint
RUN ln -sfn /app/storage/app/public public/storage \
    && setcap CAP_NET_BIND_SERVICE=+eip /usr/local/bin/frankenphp \
    && chown -R www-data:www-data storage bootstrap/cache /data /config
USER www-data
ENTRYPOINT ["app-entrypoint"]
CMD ["frankenphp", "run", "--config", "/etc/frankenphp/Caddyfile"]
