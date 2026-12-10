# syntax=docker/dockerfile:1
# Build this fork's PHP and Vue sources, keeping the supported FrankenPHP runtime.
ARG SOLIDTIME_RUNTIME=solidtime/solidtime:0.24.0
FROM ${SOLIDTIME_RUNTIME} AS php-build
USER root
WORKDIR /var/www/html
ENV APP_ENV=production COMPOSER_ALLOW_SUPERUSER=1
# Remove upstream application files so removed files cannot survive the overlay.
RUN find . -mindepth 1 -maxdepth 1 -exec rm -rf {} +
COPY . .
RUN cp .env.production .env \
    && mkdir -p storage/framework/cache storage/framework/sessions storage/framework/views storage/logs bootstrap/cache \
    && composer install --no-dev --prefer-dist --no-interaction --no-progress --optimize-autoloader \
    && composer check-platform-reqs --no-dev

FROM node:22-bookworm-slim AS frontend
WORKDIR /app
ENV NODE_ENV=development
COPY --from=php-build /var/www/html /app
RUN npm ci --include=dev --no-audit --no-fund
RUN npm run build

FROM php-build AS production
COPY --from=frontend /app/public/build /var/www/html/public/build
COPY docker/railway/entrypoint /usr/local/bin/railway-entrypoint
COPY docker/railway/bootstrap.php /usr/local/lib/railway/bootstrap.php
COPY docker/railway/health.php /usr/local/lib/railway/health/index.php
RUN chmod +x /usr/local/bin/railway-entrypoint \
    && bash -n /usr/local/bin/railway-entrypoint \
    && php -l docker/railway/sync-branding.php \
    && php -l /usr/local/lib/railway/bootstrap.php \
    && php -l /usr/local/lib/railway/health/index.php \
    && command -v setpriv \
    && chown -R 1000:1000 /var/www/html \
    && test -s public/build/manifest.json
EXPOSE 8000
ENTRYPOINT ["/usr/local/bin/railway-entrypoint"]
