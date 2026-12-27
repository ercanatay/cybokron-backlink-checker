FROM php:8.4-fpm

# The image already has curl, dom, pdo and pdo_sqlite.
RUN apt-get update \
    && apt-get install -y --no-install-recommends libicu-dev libzip-dev \
    && docker-php-ext-install intl zip \
    && rm -rf /var/lib/apt/lists/* \
    && mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
    && echo 'expose_php = Off' > "$PHP_INI_DIR/conf.d/app.ini"

WORKDIR /var/www/html
COPY . /var/www/html

# The code belongs to root; the application can only write its data.
RUN mkdir -p storage/logs storage/exports data \
    && chown -R www-data:www-data storage data

USER www-data

EXPOSE 9000
CMD ["php-fpm"]
