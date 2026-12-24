# syntax=docker/dockerfile:1.7

ARG COMPOSER_DEV=0

# ---------------------------------------------------------------------------
# Base PHP image with runtime extensions and Composer
# ---------------------------------------------------------------------------
FROM php:8.4-fpm-bookworm AS base

ENV COMPOSER_ALLOW_SUPERUSER=1 \
    COMPOSER_HOME=/tmp/composer

RUN apt-get update && apt-get install -y --no-install-recommends \
        ca-certificates \
        curl \
        git \
        libfreetype6-dev \
        libicu-dev \
        libjpeg62-turbo-dev \
        libpng-dev \
        libpq-dev \
        libzip-dev \
        unzip \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j"$(nproc)" \
        bcmath \
        exif \
        gd \
        intl \
        pcntl \
        pdo_pgsql \
        zip \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html

COPY docker/php/php.ini /usr/local/etc/php/conf.d/99-app.ini
COPY docker/php/entrypoint.sh /usr/local/bin/entrypoint.sh
RUN chmod +x /usr/local/bin/entrypoint.sh

ENTRYPOINT ["entrypoint.sh"]
CMD ["php-fpm"]

# ---------------------------------------------------------------------------
# PHP dependencies + application source
# COMPOSER_DEV=1 -> development (PHPUnit, Pint, Pail)
# COMPOSER_DEV=0 -> production (--no-dev)
# ---------------------------------------------------------------------------
FROM base AS php-deps

ARG COMPOSER_DEV

COPY . .

RUN --mount=type=cache,target=/tmp/composer/cache \
    mkdir -p \
        bootstrap/cache \
        storage/app/public \
        storage/framework/cache/data \
        storage/framework/sessions \
        storage/framework/views \
        storage/logs \
    && if [ "$COMPOSER_DEV" = "1" ]; then \
        composer install --optimize-autoloader --no-interaction --prefer-dist; \
    else \
        composer install --no-dev --optimize-autoloader --no-interaction --prefer-dist; \
    fi

# ---------------------------------------------------------------------------
# Frontend assets (Vite build)
# Needs vendor/filament for the Filament Tailwind theme import.
# ---------------------------------------------------------------------------
FROM node:22-alpine AS assets

WORKDIR /app

COPY package.json package-lock.json ./
RUN --mount=type=cache,target=/root/.npm npm ci

COPY . .
COPY --from=php-deps /var/www/html/vendor ./vendor

RUN npm run build

# ---------------------------------------------------------------------------
# Development image (used by compose.dev.yaml)
# ---------------------------------------------------------------------------
FROM php-deps AS development

COPY --from=assets /app/public/build /var/www/html/public/build

RUN mkdir -p \
        bootstrap/cache \
        storage/app/public \
        storage/framework/cache/data \
        storage/framework/sessions \
        storage/framework/views \
        storage/logs \
    && chown -R www-data:www-data storage bootstrap/cache

EXPOSE 9000 8000

# ---------------------------------------------------------------------------
# Production image (used by compose.yaml)
# ---------------------------------------------------------------------------
FROM php-deps AS production

# Must sort after 99-app.ini: PHP loads conf.d files alphabetically, and a
# later 99-app.ini would otherwise re-enable opcache.validate_timestamps.
COPY docker/php/php-prod.ini /usr/local/etc/php/conf.d/99-zz-app-prod.ini
COPY --from=assets /app/public/build /var/www/html/public/build

RUN mkdir -p \
        bootstrap/cache \
        storage/app/public \
        storage/framework/cache/data \
        storage/framework/sessions \
        storage/framework/views \
        storage/logs \
    && chown -R www-data:www-data storage bootstrap/cache

EXPOSE 9000

# ---------------------------------------------------------------------------
# Nginx image: static public files baked from the same build
# HTTPS config template is mounted at runtime by compose.yaml.
# ---------------------------------------------------------------------------
FROM nginx:1.27-alpine AS nginx

COPY docker/nginx/snippets/ /etc/nginx/snippets/
COPY docker/nginx/entrypoint.d/ /docker-entrypoint.d/
RUN apk add --no-cache curl \
    && chmod +x /docker-entrypoint.d/*.sh
COPY --from=php-deps /var/www/html/public /var/www/html/public
COPY --from=assets /app/public/build /var/www/html/public/build

WORKDIR /var/www/html

# ---------------------------------------------------------------------------
# Vite dev server image (used by compose.dev.yaml)
# ---------------------------------------------------------------------------
FROM node:22-alpine AS vite

WORKDIR /app

COPY package.json package-lock.json ./
RUN --mount=type=cache,target=/root/.npm npm ci \
    && mkdir -p node_modules/.vite-temp \
    && chmod 1777 node_modules/.vite-temp

COPY --from=php-deps /var/www/html/vendor ./vendor

EXPOSE 5173

CMD ["npm", "run", "dev"]
