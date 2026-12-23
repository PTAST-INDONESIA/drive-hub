# =============================================================================
# AST DriveHub — Production Multi-Stage Dockerfile
# Upgrade versi PHP di masa depan cukup ubah 1 baris ARG PHP_VERSION di bawah.
# =============================================================================
ARG PHP_VERSION=8.5
ARG NODE_VERSION=22

# -----------------------------------------------------------------------------
# Stage 1: Build Frontend Assets (Vue 3 + Vite + Tailwind + Vuexy assets)
# -----------------------------------------------------------------------------
FROM node:${NODE_VERSION}-bookworm-slim AS frontend

WORKDIR /app

COPY package.json package-lock.json ./
RUN npm ci --no-audit --no-fund

COPY vite.config.ts tsconfig.json components.json ./
COPY resources ./resources
COPY public ./public

RUN npm run build

# -----------------------------------------------------------------------------
# Stage 2: Production Runtime (PHP-FPM + Nginx + Internal Supervisor)
# -----------------------------------------------------------------------------
FROM php:${PHP_VERSION}-fpm-bookworm AS runtime

ENV DEBIAN_FRONTEND=noninteractive \
    TZ=Asia/Jakarta \
    ACCEPT_EULA=Y \
    COMPOSER_ALLOW_SUPERUSER=1 \
    COMPOSER_NO_INTERACTION=1

# Install Nginx, Supervisor, and basic runtime utilities
RUN apt-get update && apt-get install -y --no-install-recommends \
        ca-certificates \
        curl \
        git \
        nginx \
        supervisor \
        unzip \
    && rm -rf /var/lib/apt/lists/*

# Install PHP extensions (including SQLite + Microsoft SQL Server ODBC 18 + Zip/Excel)
COPY --from=mlocati/php-extension-installer:latest /usr/bin/install-php-extensions /usr/local/bin/
RUN install-php-extensions \
        pdo_sqlite \
        pdo_sqlsrv \
        sqlsrv \
        zip \
        gd \
        intl \
        bcmath \
        pcntl

# Install Composer binary from official image
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html

# Install PHP production dependencies first for optimal Docker layer caching
COPY composer.json composer.lock ./
RUN composer install \
        --no-dev \
        --no-scripts \
        --no-progress \
        --prefer-dist \
        --optimize-autoloader

# Copy application source
COPY . .

# Remove template HTML showcase files (required only during Vite build in Stage 1)
RUN rm -rf /var/www/html/resources/views/template

# Copy compiled frontend assets from Stage 1
COPY --from=frontend /app/public/build /var/www/html/public/build

# Ensure clean writable directories & run package discovery
RUN mkdir -p \
        storage/app/private \
        storage/app/private/backups \
        storage/app/public \
        storage/framework/cache/data \
        storage/framework/sessions \
        storage/framework/views \
        storage/logs \
        bootstrap/cache \
    && composer dump-autoload --no-dev --optimize --classmap-authoritative \
    && php artisan package:discover --ansi \
    && chown -R www-data:www-data storage bootstrap/cache \
    && rm -f /usr/bin/composer

# Copy Nginx, PHP-FPM, Supervisor, and entrypoint configs
COPY docker/nginx/default.conf /etc/nginx/sites-available/default
COPY docker/php/php.ini /usr/local/etc/php/conf.d/99-drivehub.ini
COPY docker/php/zz-drivehub.conf /usr/local/etc/php-fpm.d/zz-drivehub.conf
COPY docker/supervisor/supervisord.conf /etc/supervisor/conf.d/supervisord.conf
COPY docker/entrypoint.sh /usr/local/bin/entrypoint.sh

# Normalize line endings (safe when built from Windows), verify configs & make entrypoint executable
RUN rm -f /etc/nginx/sites-enabled/default \
    && ln -s /etc/nginx/sites-available/default /etc/nginx/sites-enabled/default \
    && sed -i 's/\r$//' /usr/local/bin/entrypoint.sh \
    && chmod +x /usr/local/bin/entrypoint.sh \
    && php -r 'foreach (["pdo_sqlite","pdo_sqlsrv","sqlsrv","zip","gd","intl","bcmath","pcntl"] as $e) { if (!extension_loaded($e)) { fwrite(STDERR, "Missing PHP ext: $e\n"); exit(1); } } echo "ALL_PHP_EXT_OK\n";' \
    && nginx -t \
    && php-fpm -t

EXPOSE 80

HEALTHCHECK --interval=30s --timeout=5s --start-period=20s --retries=3 \
    CMD curl -fsS http://127.0.0.1/up || exit 1

ENTRYPOINT ["/usr/local/bin/entrypoint.sh"]
