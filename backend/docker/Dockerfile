# Imagen del backend (API CodeIgniter 4) y del worker.
# El mismo contenedor sirve para ambos; el worker cambia el comando:
#   php spark worker:run
FROM php:8.3-apache

ARG HTTP_PROXY
ARG HTTPS_PROXY

RUN apt-get update && apt-get install -y --no-install-recommends \
        libicu-dev libzip-dev libssl-dev unzip git ca-certificates \
    && docker-php-ext-install intl mysqli zip \
    && pecl install mongodb-1.21.0 \
    && docker-php-ext-enable mongodb \
    && a2enmod rewrite headers \
    && rm -rf /var/lib/apt/lists/* /tmp/pear

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

# DocumentRoot = public/
ENV APACHE_DOCUMENT_ROOT=/var/www/html/public
RUN sed -ri 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/sites-available/*.conf \
    && sed -ri 's!AllowOverride None!AllowOverride All!g' /etc/apache2/apache2.conf

COPY docker/php.ini /usr/local/etc/php/conf.d/zz-asistencias.ini

WORKDIR /var/www/html
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --no-progress --prefer-dist --no-scripts --no-autoloader

COPY . .
RUN composer dump-autoload --optimize --no-dev \
    && mkdir -p writable/cache writable/logs writable/session writable/uploads \
    && chown -R www-data:www-data writable

COPY docker/entrypoint.sh /usr/local/bin/entrypoint.sh
RUN chmod +x /usr/local/bin/entrypoint.sh

EXPOSE 80
HEALTHCHECK --interval=20s --timeout=5s --retries=3 CMD curl -fsS http://localhost/api/health || exit 1
ENTRYPOINT ["/usr/local/bin/entrypoint.sh"]
CMD ["apache2-foreground"]
