FROM node:22-alpine AS assets
WORKDIR /a
COPY package.json package-lock.json copy-vendor.mjs ./
RUN npm ci --silent && node copy-vendor.mjs

FROM composer:2 AS deps
WORKDIR /a
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction --ignore-platform-reqs
COPY . .
RUN composer dump-autoload --optimize --no-dev --no-scripts

FROM php:8.4-fpm-alpine AS app
RUN docker-php-ext-install -j"$(nproc)" pdo_mysql pcntl opcache && mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
    && printf 'expose_php=Off\nupload_max_filesize=2M\npost_max_size=8M\nmax_execution_time=300\n' > "$PHP_INI_DIR/conf.d/app.ini" \
    && printf '[www]\npm.max_children=20\nrequest_terminate_timeout=320\n' > /usr/local/etc/php-fpm.d/zz-app.conf
WORKDIR /srv
COPY --from=deps /a /srv
COPY --from=assets /a/public/vendor /srv/public/vendor
COPY docker-entrypoint.sh /entrypoint.sh
RUN chmod +x /entrypoint.sh && chown -R www-data:www-data storage bootstrap/cache
USER www-data
ENTRYPOINT ["/entrypoint.sh"]
CMD ["php-fpm"]

FROM nginx:1.27-alpine AS web
COPY nginx.conf /etc/nginx/conf.d/default.conf
COPY --from=app /srv/public /srv/public
