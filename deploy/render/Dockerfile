# =====================================================================
#  Imagen "todo en uno" para Render (u otro servicio que corre UN contenedor).
#  Junta en un solo servicio web lo que docker-compose separa en cuatro:
#    - Apache + PHP: la API (/api) y el panel web (archivos estáticos)
#    - el worker (php spark worker:run), en segundo plano
#    - el servidor de tiempo real (Node), detrás de Apache en /ws
#  Se construye desde la RAÍZ del proyecto:
#    docker build -f deploy/render/Dockerfile .
#  Guía: docs/09-desplegar-en-render.md
# =====================================================================

# --- Dependencias del servidor de tiempo real
FROM node:22-bookworm-slim AS realtime
WORKDIR /app
COPY realtime/package.json realtime/package-lock.json* ./
RUN npm install --omit=dev --no-audit --no-fund
COPY realtime/server.js ./

# --- Imagen final
FROM php:8.3-apache-bookworm

RUN apt-get update && apt-get install -y --no-install-recommends \
        libicu-dev libzip-dev libssl-dev unzip git ca-certificates curl \
    && docker-php-ext-install intl mysqli zip \
    && pecl install mongodb-1.21.0 \
    && docker-php-ext-enable mongodb \
    && a2enmod rewrite headers proxy proxy_http proxy_wstunnel \
    && rm -rf /var/lib/apt/lists/* /tmp/pear

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
# Node (mismo Debian que la imagen de PHP, así que el binario es compatible)
COPY --from=realtime /usr/local/bin/node /usr/local/bin/node
COPY --from=realtime /app /opt/realtime

COPY backend/docker/php.ini /usr/local/etc/php/conf.d/zz-asistencias.ini
COPY deploy/render/apache.conf /etc/apache2/sites-available/000-default.conf
COPY deploy/render/mpm.conf /etc/apache2/conf-enabled/zz-mpm.conf

WORKDIR /var/www/html
COPY backend/composer.json backend/composer.lock ./
RUN composer install --no-dev --no-interaction --no-progress --prefer-dist --no-scripts --no-autoloader

COPY backend/ ./
# El panel web se sirve desde la misma carpeta pública que la API:
# "/" entrega index.html y todo lo que no es un archivo va a index.php (CodeIgniter).
COPY frontend/ ./public/
RUN rm -f public/Dockerfile \
    && composer dump-autoload --optimize --no-dev \
    && mkdir -p writable/cache writable/logs writable/session writable/uploads writable/respaldos \
    && chown -R www-data:www-data writable

COPY deploy/render/entrypoint.sh /usr/local/bin/entrypoint.sh
# Quita los finales de línea de Windows (CRLF) por si el archivo se editó en Windows
RUN sed -i "s/\r$//" /usr/local/bin/entrypoint.sh && chmod +x /usr/local/bin/entrypoint.sh

# Render indica el puerto en $PORT (10000 por defecto)
ENV PORT=10000 \
    REALTIME_URL=http://127.0.0.1:8081 \
    TIDB_SSL_CA=/etc/ssl/certs/ca-certificates.crt
EXPOSE 10000
ENTRYPOINT ["/usr/local/bin/entrypoint.sh"]
