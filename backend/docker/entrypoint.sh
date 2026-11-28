#!/bin/sh
# Punto de entrada del contenedor backend/worker.
set -e
cd /var/www/html

# Permisos del directorio writable (caché de cortacircuitos, logs).
mkdir -p writable/cache writable/logs writable/session writable/uploads
chown -R www-data:www-data writable 2>/dev/null || true

# Solo el contenedor que tenga RUN_INIT=1 ejecuta migraciones/índices/seed.
if [ "${RUN_INIT:-0}" = "1" ]; then
  if [ "${SEED_DEMO:-0}" = "1" ]; then
    su -s /bin/sh www-data -c "php spark app:inicializar --demo" || true
  else
    su -s /bin/sh www-data -c "php spark app:inicializar" || true
  fi
fi

# El worker corre como www-data para compartir la caché con Apache.
if [ "$1" = "php" ]; then
  exec su -s /bin/sh www-data -c "$*"
fi
exec "$@"
