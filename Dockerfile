# DynDNS Server — multi-stage: Vue UI build + PHP/ReactPHP runtime.

# --- Frontend (Vue + Tailwind) ----------------------------------------------
FROM node:22-bookworm AS frontend
WORKDIR /ui
COPY frontend/package.json frontend/package-lock.json* ./
RUN npm install
COPY frontend/ ./
RUN npm run build
# License metadata from node_modules (not present in the PHP stage)
RUN mkdir -p /licenses && cp npm-licenses.json /licenses/npm.json

# --- PHP runtime ------------------------------------------------------------
FROM php:8.3-cli-bookworm

RUN apt-get update && apt-get install -y --no-install-recommends \
        git \
        unzip \
        libsqlite3-dev \
        libzip-dev \
        libcap2-bin \
    && docker-php-ext-install pdo pdo_sqlite \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /app

COPY composer.json composer.lock* ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist || \
    composer install --no-dev --no-scripts --no-autoloader --prefer-dist

COPY . .
COPY --from=frontend /public/ui /app/public/ui
COPY --from=frontend /licenses/npm.json /app/resources/licenses/npm.json

RUN composer dump-autoload --optimize \
    && mkdir -p /app/data /app/var/cache \
    && chown -R www-data:www-data /app /app/data /app/var \
    && PHP_BIN="$(readlink -f "$(command -v php)")" \
    && setcap 'cap_net_bind_service=+ep' "$PHP_BIN" || true

COPY docker/entrypoint.sh /entrypoint.sh
RUN chmod +x /entrypoint.sh

ENV APP_ENV=production \
    HTTP_HOST=0.0.0.0 \
    HTTP_PORT=8080 \
    DNS_HOST=0.0.0.0 \
    DNS_PORT=53 \
    ALLOW_DEFAULT_ADMIN=0

EXPOSE 8080/tcp 53/udp 53/tcp

ENTRYPOINT ["/entrypoint.sh"]
CMD ["php", "bin/server.php"]
