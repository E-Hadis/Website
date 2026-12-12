# syntax=docker/dockerfile:1.7

FROM dunglas/frankenphp:1-php8.4-bookworm AS runtime-base

ENV DEBIAN_FRONTEND=noninteractive \
    XDG_CONFIG_HOME=/tmp/caddy-config \
    XDG_DATA_HOME=/tmp/caddy-data

RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        ca-certificates \
        curl \
        gzip \
        libcap2-bin \
        tar \
        tzdata \
        unzip \
        git \
    && rm -rf /var/lib/apt/lists/* \
    && install-php-extensions \
        pdo_pgsql \
        pgsql \
        redis \
        pcntl \
        opcache \
        bcmath \
        intl \
        zip \
    && setcap -r /usr/local/bin/frankenphp || true

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /app

FROM node:22-bookworm-slim AS assets

WORKDIR /app
COPY package.json package-lock.json* vite.config.js ./
RUN npm install --no-audit --no-fund
COPY resources ./resources
RUN npm run build

FROM runtime-base AS vendor-prod

COPY composer.json composer.lock ./
RUN composer install \
    --no-dev \
    --no-interaction \
    --no-progress \
    --prefer-dist \
    --optimize-autoloader \
    --no-scripts

FROM runtime-base AS development

COPY docker/php/php.ini /usr/local/etc/php/conf.d/99-ehadis.ini
COPY composer.json composer.lock* ./
RUN composer install \
    --no-interaction \
    --no-progress \
    --prefer-dist \
    --no-scripts

COPY . .

RUN mkdir -p storage/framework/cache/data \
        storage/framework/sessions \
        storage/framework/views \
        storage/app/shared \
        storage/logs \
        bootstrap/cache \
        /tmp/caddy-config \
        /tmp/caddy-data \
    && ([ -f .env ] || cp .env.example .env) \
    && php artisan package:discover --ansi \
    && chown -R www-data:www-data /app /tmp/caddy-config /tmp/caddy-data

USER www-data

EXPOSE 8000

CMD ["php", "artisan", "octane:start", "--server=frankenphp", "--host=0.0.0.0", "--port=8000", "--workers=4"]

FROM runtime-base AS final

COPY docker/php/php.ini /usr/local/etc/php/conf.d/99-ehadis.ini
RUN { \
        echo "opcache.enable=1"; \
        echo "opcache.enable_cli=1"; \
        echo "opcache.memory_consumption=128"; \
        echo "opcache.interned_strings_buffer=16"; \
        echo "opcache.max_accelerated_files=20000"; \
        echo "opcache.validate_timestamps=0"; \
    } > /usr/local/etc/php/conf.d/99-opcache-prod.ini

COPY --from=vendor-prod /app/vendor ./vendor
COPY . .
COPY --from=assets /app/public/build ./public/build

# resources/docs korunur (public dokümantasyon kaynağı); ekip docs/, tests/, infra/ silinir.
RUN rm -rf tests docs .github kubernetes docker infra skaffold.yaml docker-compose.yml \
    && mkdir -p storage/framework/cache/data \
        storage/framework/sessions \
        storage/framework/views \
        storage/app/shared \
        storage/logs \
        bootstrap/cache \
        /tmp/caddy-config \
        /tmp/caddy-data \
    && php artisan package:discover --ansi \
    && chown -R www-data:www-data /app /tmp/caddy-config /tmp/caddy-data

USER www-data

EXPOSE 8000

HEALTHCHECK --interval=15s --timeout=3s --start-period=10s --retries=3 \
    CMD curl -fsS http://127.0.0.1:8000/_health/live || exit 1

CMD ["php", "artisan", "octane:start", "--server=frankenphp", "--host=0.0.0.0", "--port=8000", "--workers=4"]
