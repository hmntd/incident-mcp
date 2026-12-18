FROM node:22-alpine AS frontend

WORKDIR /app

COPY package.json package-lock.json ./
RUN npm ci

COPY vite.config.js tsconfig.json ./
COPY resources ./resources

RUN npm run build

FROM dunglas/frankenphp:1-php8.4-bookworm AS runtime

WORKDIR /app

RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        curl \
        git \
        patch \
        unzip \
    && install-php-extensions \
        pdo_pgsql \
        pgsql \
        pcntl \
        intl \
        zip \
        opcache \
        redis \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --prefer-dist --no-progress --no-scripts

COPY . .
COPY --from=frontend /app/public/build ./public/build

RUN composer dump-autoload --optimize --no-dev \
    && php artisan package:discover --ansi \
    && chmod +x /app/docker/entrypoint.sh \
    && cp /app/docker/entrypoint.sh /usr/local/bin/docker-entrypoint.sh \
    && cp /app/docker/Caddyfile /etc/caddy/Caddyfile

EXPOSE 8000

ENTRYPOINT ["/usr/local/bin/docker-entrypoint.sh"]
CMD ["frankenphp", "run", "--config", "/etc/caddy/Caddyfile"]
