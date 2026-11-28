#!/bin/sh
# Arranque de la imagen todo en uno: tiempo real + worker + Apache.
set -e
cd /var/www/html

: "${PORT:=10000}"
: "${APACHE_MAX_WORKERS:=8}"
export PORT APACHE_MAX_WORKERS
sed -ri "s/^Listen .*/Listen ${PORT}/" /etc/apache2/ports.conf
sed -ri '/Listen 443/d' /etc/apache2/ports.conf

mkdir -p writable/cache writable/logs writable/session writable/uploads writable/respaldos
chown -R www-data:www-data writable 2>/dev/null || true

# Reinicia un proceso si se cae (el contenedor sigue vivo con Apache).
vigilar() {
  nombre="$1"; shift
  while true; do
    "$@" || echo "[$nombre] terminó con código $?; se reinicia en 5 s" >&2
    sleep 5
  done
}

# 1. Tiempo real, solo en la red interna del contenedor
( cd /opt/realtime && vigilar realtime su -s /bin/sh www-data -c "PORT=8081 /usr/local/bin/node server.js" ) &

# 2. Inicialización (migraciones, índices, datos demo) y después el worker.
#    Corre en segundo plano: Apache responde de inmediato aunque TiDB tarde
#    o esté caído, y el panel muestra el aviso correspondiente.
(
  if [ "${RUN_INIT:-1}" = "1" ]; then
    if [ "${SEED_DEMO:-0}" = "1" ]; then
      su -s /bin/sh www-data -c "php spark app:inicializar --demo" || true
    else
      su -s /bin/sh www-data -c "php spark app:inicializar" || true
    fi
  fi
  if [ "${WORKER_EMBEBIDO:-1}" = "1" ]; then
    vigilar worker su -s /bin/sh www-data -c "php spark worker:run"
  fi
) &

# 3. Apache en primer plano
exec apache2-foreground
