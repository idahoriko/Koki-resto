# KOKI Resto (Laravel) for staging. Built on the VPS by deploy.sh; build context = repository root.
# Runtime: serversideup/php fpm-nginx, which serves on port 8080 as www-data and runs Laravel
# automations (migrate, caches) only where AUTORUN_ENABLED=true (the web container).

FROM serversideup/php:8.5-fpm-nginx AS base
WORKDIR /var/www/html

# PHP dependencies, without dev packages. Scripts and autoloader come later, once the code is in.
# Root only in this throwaway stage; the final stage copies vendor/ back as www-data.
FROM base AS vendor
USER root
COPY composer.json composer.lock ./
RUN composer install --no-dev --prefer-dist --no-interaction --no-progress --no-scripts --no-autoloader

# Front-end assets. app.ts imports Ziggy from vendor/tightenco/ziggy, so it comes from the vendor stage.
FROM node:22-alpine AS assets
WORKDIR /app
COPY package.json package-lock.json ./
RUN npm ci --no-audit --no-fund
COPY . .
COPY --from=vendor /var/www/html/vendor/tightenco/ziggy ./vendor/tightenco/ziggy
RUN npm run build

FROM base AS app
COPY --chown=www-data:www-data --from=vendor /var/www/html/vendor ./vendor
COPY --chown=www-data:www-data . .
COPY --chown=www-data:www-data --from=assets /app/public/build ./public/build
RUN composer dump-autoload --no-dev --optimize --no-interaction
