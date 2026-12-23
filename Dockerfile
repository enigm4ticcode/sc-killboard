# syntax=docker/dockerfile:1

# Production image of SC Killboard: Laravel Octane on FrankenPHP, the Inertia SSR server (Node), the queue worker and the
# scheduler in one container, kept running by supervisord. It listens on 8080.
#
#   docker build -t sc-killboard .

# The base images are pinned to their digest, so that a build gets exactly the image that was tested. Dependabot
# (.github/dependabot.yml) proposes a new digest each week, and a new major version never by itself.
FROM node:24-trixie-slim@sha256:fc3d17e5f2086c620cceb5410af6a7b1e44e6e3079865fbd991101784c896fe6 AS node

# ---- PHP with the extensions the application needs ----------------------------------------------------------------
FROM dunglas/frankenphp:1.14-php8.6-trixie@sha256:34a37bfc4191e800c03000e038e0ecd13e24f54a89596ad0289e504fb2fd5d6c AS base
# mbstring by name: the base image for PHP 8.6 comes without it, and the stand-in among the packages lacks functions
# that Laravel calls (Str::limit needs mb_strimwidth).
RUN install-php-extensions pdo_pgsql pgsql gd intl mbstring pcntl zip
WORKDIR /var/www/html

# ---- The application with its PHP packages ------------------------------------------------------------------------
FROM base AS vendor
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
ENV COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_NO_INTERACTION=1

# Packages first: this layer is reused until composer.lock changes.
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-progress

COPY . .
RUN mkdir -p bootstrap/cache storage/app/private storage/framework/cache/data storage/framework/sessions \
        storage/framework/views storage/logs \
 && composer dump-autoload --no-dev --optimize \
 && composer check-platform-reqs --no-dev

# ---- The pages: the browser's bundle (public/build) and the one for the SSR server (bootstrap/ssr) ----------------
FROM node AS frontend
WORKDIR /app
COPY package.json package-lock.json .npmrc ./
RUN npm ci --ignore-scripts --no-audit --no-fund
COPY . .
RUN npm run build \
 && test -s public/build/manifest.json \
 && test -s bootstrap/ssr/app.js

# ---- What runs ----------------------------------------------------------------------------------------------------
FROM base AS app
RUN apt-get update \
 && apt-get install -y --no-install-recommends supervisor postgresql-client-17 \
 && rm -rf /var/lib/apt/lists/* \
 && cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
    # Not needed above port 1024, and it would keep www-data from starting the file where capabilities are dropped.
 && setcap -r /usr/local/bin/frankenphp

COPY --from=node /usr/local/bin/node /usr/local/bin/node
COPY docker/php.ini /usr/local/etc/php/conf.d/zz-app.ini
COPY docker/octane/Caddyfile /etc/frankenphp/Caddyfile
COPY docker/supervisord.conf /etc/supervisord.conf
COPY docker/entrypoint.sh /usr/local/bin/entrypoint
COPY docker/artisan /usr/local/bin/artisan
COPY docker/exit-on-fatal.py /usr/local/bin/exit-on-fatal

# Root owns the code: the application can read it, not change it.
COPY --from=vendor /var/www/html ./
COPY --from=vendor /var/www/html/vendor/laravel/octane/src/Commands/stubs/frankenphp-worker.php ./public/
COPY --from=frontend /app/public/build ./public/build
COPY --from=frontend /app/bootstrap/ssr ./bootstrap/ssr

# The three places it may write: ship pictures are kept in the database and copied to public/ship-images on first use.
RUN rm -rf docker \
 && mkdir -p public/ship-images \
 && chown -R www-data:www-data storage bootstrap/cache public/ship-images \
 && chown root:root . && chmod 755 . \
    # A file with secrets must never be in the image (.dockerignore keeps it out).
 && if find . -path ./vendor -prune -o -name '.env*' -print | grep .; then echo 'ERROR: remove these files.' >&2; exit 1; fi \
 && frankenphp validate --config /etc/frankenphp/Caddyfile --adapter caddyfile \
 && node --version

ENV APP_ENV=production \
    APP_DEBUG=false \
    LOG_CHANNEL=stderr \
    XDG_CONFIG_HOME=/tmp/caddy \
    XDG_DATA_HOME=/tmp/caddy

EXPOSE 8080
HEALTHCHECK --interval=30s --timeout=5s --start-period=30s CMD curl -fsS -o /dev/null http://127.0.0.1:8080/up
ENTRYPOINT ["entrypoint"]
