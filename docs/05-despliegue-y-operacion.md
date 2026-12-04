# 5. Despliegue y operación

## 5.1 Requisitos del servidor

- Linux con Docker 24+ y Docker Compose v2.
- 2 vCPU y 2 GB de RAM para backend, worker, realtime y Nginx (sin CompreFace).
- CompreFace aparte: 4+ núcleos con AVX y 8 GB de RAM (o GPU).
- Salida a Internet hacia TiDB Cloud (puerto 4000) y MongoDB Atlas (27017).
- Un dominio con HTTPS (ver 5.4).
- Reloj sincronizado por NTP en el servidor **y en las estaciones**: los retardos
  se calculan con la hora de la lectura.

## 5.2 Primer despliegue

```bash
git clone <tu-repositorio> asistencias && cd asistencias   # o descomprime el zip
cp .env.example .env
nano .env                     # TiDB, MongoDB, CompreFace, APP_SECRET, STATION_SECRET…
openssl rand -hex 32          # úsalo para APP_SECRET; repite para STATION_SECRET y REALTIME_SECRET
docker compose up -d --build
docker compose logs -f backend   # espera "Inicialización completa"
```

Al arrancar, el contenedor `backend` (con `RUN_INIT=1`) ejecuta
`php spark app:inicializar`:

1. Espera a que TiDB responda (hasta 90 s) y crea la base si no existe.
2. Ejecuta las migraciones: tablas y datos base (roles, configuración).
3. Crea los índices de MongoDB (si MongoDB no está, lo avisa y sigue).
4. Con `--demo` (`SEED_DEMO=1`) y la base vacía, carga los datos de demostración.
5. Reinicia los cortacircuitos.

Es seguro ejecutarlo varias veces.

### Primer administrador (sin datos demo)

```bash
docker compose exec backend php spark usuario:admin admin@mi-escuela.edu.mx "Administración"
```

Muestra una contraseña temporal una sola vez; cámbiala al entrar (menú de
usuario › Cambiar contraseña). Después crea el resto de usuarios desde
**Usuarios y permisos**. También existe la plantilla SQL
`database/tidb/03_primer_administrador.sql`.

### Preparar las bases a mano (opcional)

Si prefieres crear tablas e índices antes de desplegar (o la política de tu
institución no permite que la aplicación los cree), usa los scripts de
`database/` (ver `database/LEEME.md`).

### Orden recomendado de captura

Periodo activo → carreras → salones → grupos → materias → profesores →
horarios → alumnos (inscritos en su grupo) → tarjetas → fotos → sensores →
estaciones.

## 5.3 Servicios en ejecución

| Servicio   | Comando                | Escala                                               |
| ---------- | ---------------------- | ---------------------------------------------------- |
| `frontend` | Nginx                  | 1 (o varios detrás de un balanceador)                |
| `backend`  | Apache + PHP           | Varios, si la caché pasa a Redis (ver 4.1)           |
| `worker`   | `php spark worker:run` | **Exactamente 1**                                    |
| `realtime` | `node server.js`       | 1 (para varias réplicas, usar un pub/sub compartido) |

Comandos útiles:

```bash
docker compose ps
docker compose logs -f worker              # una línea JSON por vuelta: salud, outbox, reconciliación, sesiones, respaldos
docker compose exec backend php spark worker:run --una-vez
docker compose exec backend php spark mongo:indices
docker compose exec backend php spark estacion:llave NFC-A202-07
docker compose exec backend php spark respaldo:listar
docker compose restart backend worker
```

## 5.4 HTTPS

El contenedor `frontend` escucha en HTTP (`APP_PORT`, 8080 por defecto). Pon
delante un proxy con certificado, por ejemplo Caddy:

```
asistencias.mi-escuela.edu.mx {
    reverse_proxy 127.0.0.1:8080
}
```

o un balanceador de la nube. El proxy debe permitir WebSocket en `/ws`.
Actualiza `APP_BASE_URL` con la URL pública.

## 5.5 Actualizar

```bash
git pull                       # o reemplaza los archivos
docker compose up -d --build   # las migraciones nuevas se aplican solas al arrancar
```

Las estaciones guardan sus lecturas mientras el backend se reinicia.

## 5.6 Respaldos

La aplicación hace dos tipos de respaldo. Los dos los ejecuta el `worker`, así
que el panel no se queda esperando y un fallo no tumba nada.

|                    | Manual (botón)                                                                      | Automático (diario)                                              |
| ------------------ | ----------------------------------------------------------------------------------- | ---------------------------------------------------------------- |
| Dónde              | **Dentro de cada servicio**: una base nueva en TiDB y colecciones nuevas en MongoDB | Archivos comprimidos en el servidor, volumen `backend-respaldos` |
| Cuándo             | Al pulsar **Configuración › Respaldos › Crear respaldo ahora** (o `respaldo:crear`) | Cada día a `RESPALDO_HORA` (03:00 por defecto)                   |
| Cuántos se guardan | Los últimos `RESPALDO_COPIAS_MAX` (5)                                               | Los de los últimos `RESPALDO_RETENCION_DIAS` (14)                |

### Copia .sql para guardar en tu computadora

En **Configuración › Respaldos › Descargar copia .sql (TiDB)** la administración
descarga un archivo `respaldo_tidb_AAAAMMDD_HHMMSS.sql` con la estructura y los
datos de todas las tablas de TiDB. Se genera al momento y **no se guarda en el
servidor**, así que funciona igual en Render. Queda registrado en la bitácora.

- Si TiDB está caído, el botón se deshabilita y la API responde 503 con el aviso de siempre.
- Para restaurarlo en una base vacía: `mysql -h <host> -P 4000 -u <usuario> -p <base> < respaldo_tidb_….sql`,
  o pegarlo en el SQL Editor de TiDB Cloud.
- MongoDB no usa SQL: sus datos se respaldan con el botón **Crear respaldo ahora** o con el respaldo diario.
- El archivo contiene todos los datos (incluidas las contraseñas cifradas): guárdalo en un lugar seguro.

### Por qué el botón copia dentro del servicio

Los respaldos nativos de los proveedores no se pueden pedir desde la app en
los planes gratuitos: TiDB Cloud **Starter** no admite respaldos manuales (solo
el automático diario, que se guarda 1 día) y MongoDB Atlas **M0** no tiene
respaldos. Por eso el botón crea la copia con los datos dentro del mismo
servicio:

- **TiDB**: una base `asistencias_resp_AAAAMMDD_HHMMSS` con todas las tablas y
  sus datos. Se ve en la consola de TiDB Cloud (SQL Editor o Chat2Query) junto a
  `asistencias`.
- **MongoDB**: colecciones `respaldo_AAAAMMDD_HHMMSS__<colección>` en la misma
  base. Se ven en Atlas › Browse Collections.

El usuario de la app necesita permiso para crear bases en TiDB (el usuario
`xxxx.root` de TiDB Cloud lo tiene) y `readWrite` sobre la base en Atlas.
Las copias cuentan para el almacenamiento de cada plan (5 GiB en Starter,
512 MB en M0): baja `RESPALDO_COPIAS_MAX` si te acercas al límite.

Si una base está caída, la otra se respalda igual y el resultado queda como
**Parcial** en el historial (con el motivo). El panel avisa con un mensaje al
terminar.

Una copia dentro del servicio protege contra errores de datos (un borrado
equivocado, una importación mala), **no** contra perder el servicio completo.
Para eso están los archivos diarios y los respaldos del proveedor.

### Archivos diarios en el servidor

Cada carpeta `writable/respaldos/AAAA-MM-DD_HHMMSS/` contiene:

- `tidb.sql.gz`: estructura y datos de todas las tablas.
- `mongo/<colección>.jsonl.gz`: un documento por línea en JSON extendido.

Copia esa carpeta fuera del servidor con regularidad (por ejemplo, con `rclone`
a un almacenamiento externo): si se pierde el servidor, se pierden también sus
archivos.

### Variables

| Variable                  | Defecto | Uso                                                     |
| ------------------------- | ------- | ------------------------------------------------------- |
| `RESPALDO_AUTOMATICO`     | `1`     | `0` desactiva el respaldo diario                        |
| `RESPALDO_HORA`           | `03:00` | Hora local (`APP_TIMEZONE`) del respaldo diario         |
| `RESPALDO_RETENCION_DIAS` | `14`    | Días que se guardan los archivos                        |
| `RESPALDO_COPIAS_MAX`     | `5`     | Copias del botón que se guardan dentro de cada servicio |

### Comandos

```bash
docker compose exec backend php spark respaldo:crear              # copia dentro de TiDB y MongoDB
docker compose exec backend php spark respaldo:crear --archivos   # archivos en el servidor, ahora
docker compose exec backend php spark respaldo:listar             # copias y carpetas disponibles
docker compose exec -it backend php spark respaldo:restaurar 20261128_131859            # ambas bases
docker compose exec -it backend php spark respaldo:restaurar 20261128_131859 --base tidb
```

`respaldo:restaurar` pide escribir `RESTAURAR`. Antes de reemplazar los datos,
crea otra copia del estado actual (aparece como "Previo a restauración"), así
que una restauración equivocada también se puede deshacer.

### Restaurar desde los archivos

```bash
docker compose cp backend:/var/www/html/writable/respaldos/2026-11-28_030000 ./respaldo
gunzip -k respaldo/tidb.sql.gz
mysql --comments -u '<usuario>' -h <host-tidb> -P 4000 --ssl-mode=VERIFY_IDENTITY -p asistencias < respaldo/tidb.sql
for f in respaldo/mongo/*.jsonl.gz; do
  c=$(basename "$f" .jsonl.gz)
  gunzip -c "$f" | mongoimport --uri "$MONGO_URI" --collection "$c" --mode upsert
done
```

### Respaldos del proveedor y otras piezas

| Qué               | Cómo                                                                                                                  |
| ----------------- | --------------------------------------------------------------------------------------------------------------------- |
| TiDB Cloud        | Respaldo automático diario. En planes Essential o Dedicated, además, respaldo manual y PITR desde la consola (Backup) |
| MongoDB Atlas     | _Cloud Backup_ continuo desde M10                                                                                     |
| Volúmenes locales | `backend-respaldos` sí; `backend-cache` y `backend-logs` no necesitan respaldo                                        |
| Estaciones        | La cola SQLite se vacía sola; no requiere respaldo                                                                    |

Prueba una restauración cada trimestre (lo pide el plan de pruebas del
documento de diseño; las tablas `respaldo`, `exportacion_datos` y
`prueba_fallo` registran el plan).

## 5.7 Monitoreo

- `GET /api/health`: devuelve `general: ok | degradado | caido`. Configura un
  monitor externo (UptimeRobot, Better Stack…) que alerte si no es `ok`.
- **Configuración › Estado de los servicios** (administración): cortacircuitos,
  outbox pendiente, lecturas por consolidar y última vuelta del worker. Si la
  última vuelta tiene más de 1 minuto, el worker está detenido.
- Logs: `docker compose logs backend worker` y el volumen `backend-logs`.
- Outbox atascado: `SELECT estado, COUNT(*) FROM outbox_eventos GROUP BY estado;`
  Las filas en `error` tienen `ultimo_error`; corrige la causa y vuelve a ponerlas en
  `pendiente`.

## 5.8 Desarrollo local

```bash
cp .env.local.example .env
docker compose -f docker-compose.yml -f docker-compose.local.yml up -d --build
```

Levanta además TiDB (nodo único), MongoDB 7 y el simulador de CompreFace,
con datos demo. Cambios en `frontend/` se ven al recargar si montas la carpeta
como volumen; los del backend requieren `docker compose restart backend`.

Sin Docker, el backend también corre con PHP 8.2+ (extensiones `intl`,
`mysqli`, `mongodb`): `cd backend && composer install && php spark serve`.

## 5.9 Pruebas

- **Tolerancia a fallos**: `tools/simular-fallos.sh` (ver 4.3).
- **Estación sin hardware**: `python -m estacion --simular`.
- **Recorrido manual sugerido** después de cada despliegue: iniciar sesión con
  cada rol, pasar una tarjeta, registrar una asistencia manual, exportar un
  reporte, revisar la auditoría.

## 5.10 Seguridad

- Cambia `APP_SECRET`, `STATION_SECRET`, `REALTIME_SECRET` y `DEMO_PASSWORD`; no uses
  los valores de ejemplo.
- No publiques los puertos de TiDB/MongoDB/CompreFace a Internet.
- `.env` contiene credenciales: permisos `600`, fuera del control de versiones.
- El login limita los intentos fallidos por IP (responde 429 y pide esperar).
- Las fotos son datos biométricos: obtén el consentimiento informado y define
  un periodo de retención para `verificacion_facial`

# 5. Despliegue y operación

## 5.1 Requisitos del servidor

- Linux con Docker 24+ y Docker Compose v2.
- 2 vCPU y 2 GB de RAM para backend, worker, realtime y Nginx (sin CompreFace).
- CompreFace aparte: 4+ núcleos con AVX y 8 GB de RAM (o GPU).
- Salida a Internet hacia TiDB Cloud (puerto 4000) y MongoDB Atlas (27017).
- Un dominio con HTTPS (ver 5.4).
- Reloj sincronizado por NTP en el servidor **y en las estaciones**: los retardos
  se calculan con la hora de la lectura.

## 5.2 Primer despliegue

```bash
git clone <tu-repositorio> asistencias && cd asistencias   # o descomprime el zip
cp .env.example .env
nano .env                     # TiDB, MongoDB, CompreFace, APP_SECRET, STATION_SECRET…
openssl rand -hex 32          # úsalo para APP_SECRET; repite para STATION_SECRET y REALTIME_SECRET
docker compose up -d --build
docker compose logs -f backend   # espera "Inicialización completa"
```

Al arrancar, el contenedor `backend` (con `RUN_INIT=1`) ejecuta
`php spark app:inicializar`:

1. Espera a que TiDB responda (hasta 90 s) y crea la base si no existe.
2. Ejecuta las migraciones: tablas y datos base (roles, configuración).
3. Crea los índices de MongoDB (si MongoDB no está, lo avisa y sigue).
4. Con `--demo` (`SEED_DEMO=1`) y la base vacía, carga los datos de demostración.
5. Reinicia los cortacircuitos.

Es seguro ejecutarlo varias veces.

### Primer administrador (sin datos demo)

```bash
docker compose exec backend php spark usuario:admin admin@mi-escuela.edu.mx "Administración"
```

Muestra una contraseña temporal una sola vez; cámbiala al entrar (menú de
usuario › Cambiar contraseña). Después crea el resto de usuarios desde
**Usuarios y permisos**. También existe la plantilla SQL
`database/tidb/03_primer_administrador.sql`.

### Preparar las bases a mano (opcional)

Si prefieres crear tablas e índices antes de desplegar (o la política de tu
institución no permite que la aplicación los cree), usa los scripts de
`database/` (ver `database/LEEME.md`).

### Orden recomendado de captura

Periodo activo → carreras → salones → grupos → materias → profesores →
horarios → alumnos (inscritos en su grupo) → tarjetas → fotos → sensores →
estaciones.

## 5.3 Servicios en ejecución

| Servicio   | Comando                | Escala                                               |
| ---------- | ---------------------- | ---------------------------------------------------- |
| `frontend` | Nginx                  | 1 (o varios detrás de un balanceador)                |
| `backend`  | Apache + PHP           | Varios, si la caché pasa a Redis (ver 4.1)           |
| `worker`   | `php spark worker:run` | **Exactamente 1**                                    |
| `realtime` | `node server.js`       | 1 (para varias réplicas, usar un pub/sub compartido) |

Comandos útiles:

```bash
docker compose ps
docker compose logs -f worker              # una línea JSON por vuelta: salud, outbox, reconciliación, sesiones, respaldos
docker compose exec backend php spark worker:run --una-vez
docker compose exec backend php spark mongo:indices
docker compose exec backend php spark estacion:llave NFC-A202-07
docker compose exec backend php spark respaldo:listar
docker compose restart backend worker
```

## 5.4 HTTPS

El contenedor `frontend` escucha en HTTP (`APP_PORT`, 8080 por defecto). Pon
delante un proxy con certificado, por ejemplo Caddy:

```
asistencias.mi-escuela.edu.mx {
    reverse_proxy 127.0.0.1:8080
}
```

o un balanceador de la nube. El proxy debe permitir WebSocket en `/ws`.
Actualiza `APP_BASE_URL` con la URL pública.

## 5.5 Actualizar

```bash
git pull                       # o reemplaza los archivos
docker compose up -d --build   # las migraciones nuevas se aplican solas al arrancar
```

Las estaciones guardan sus lecturas mientras el backend se reinicia.

## 5.6 Respaldos

La aplicación hace dos tipos de respaldo. Los dos los ejecuta el `worker`, así
que el panel no se queda esperando y un fallo no tumba nada.

|                    | Manual (botón)                                                                      | Automático (diario)                                              |
| ------------------ | ----------------------------------------------------------------------------------- | ---------------------------------------------------------------- |
| Dónde              | **Dentro de cada servicio**: una base nueva en TiDB y colecciones nuevas en MongoDB | Archivos comprimidos en el servidor, volumen `backend-respaldos` |
| Cuándo             | Al pulsar **Configuración › Respaldos › Crear respaldo ahora** (o `respaldo:crear`) | Cada día a `RESPALDO_HORA` (03:00 por defecto)                   |
| Cuántos se guardan | Los últimos `RESPALDO_COPIAS_MAX` (5)                                               | Los de los últimos `RESPALDO_RETENCION_DIAS` (14)                |

### Copia .sql para guardar en tu computadora

En **Configuración › Respaldos › Descargar copia .sql (TiDB)** la administración
descarga un archivo `respaldo_tidb_AAAAMMDD_HHMMSS.sql` con la estructura y los
datos de todas las tablas de TiDB. Se genera al momento y **no se guarda en el
servidor**, así que funciona igual en Render. Queda registrado en la bitácora.

- Si TiDB está caído, el botón se deshabilita y la API responde 503 con el aviso de siempre.
- Para restaurarlo en una base vacía: `mysql -h <host> -P 4000 -u <usuario> -p <base> < respaldo_tidb_….sql`,
  o pegarlo en el SQL Editor de TiDB Cloud.
- MongoDB no usa SQL: sus datos se respaldan con el botón **Crear respaldo ahora** o con el respaldo diario.
- El archivo contiene todos los datos (incluidas las contraseñas cifradas): guárdalo en un lugar seguro.

### Por qué el botón copia dentro del servicio

Los respaldos nativos de los proveedores no se pueden pedir desde la app en
los planes gratuitos: TiDB Cloud **Starter** no admite respaldos manuales (solo
el automático diario, que se guarda 1 día) y MongoDB Atlas **M0** no tiene
respaldos. Por eso el botón crea la copia con los datos dentro del mismo
servicio:

- **TiDB**: una base `asistencias_resp_AAAAMMDD_HHMMSS` con todas las tablas y
  sus datos. Se ve en la consola de TiDB Cloud (SQL Editor o Chat2Query) junto a
  `asistencias`.
- **MongoDB**: colecciones `respaldo_AAAAMMDD_HHMMSS__<colección>` en la misma
  base. Se ven en Atlas › Browse Collections.

El usuario de la app necesita permiso para crear bases en TiDB (el usuario
`xxxx.root` de TiDB Cloud lo tiene) y `readWrite` sobre la base en Atlas.
Las copias cuentan para el almacenamiento de cada plan (5 GiB en Starter,
512 MB en M0): baja `RESPALDO_COPIAS_MAX` si te acercas al límite.

Si una base está caída, la otra se respalda igual y el resultado queda como
**Parcial** en el historial (con el motivo). El panel avisa con un mensaje al
terminar.

Una copia dentro del servicio protege contra errores de datos (un borrado
equivocado, una importación mala), **no** contra perder el servicio completo.
Para eso están los archivos diarios y los respaldos del proveedor.

### Archivos diarios en el servidor

Cada carpeta `writable/respaldos/AAAA-MM-DD_HHMMSS/` contiene:

- `tidb.sql.gz`: estructura y datos de todas las tablas.
- `mongo/<colección>.jsonl.gz`: un documento por línea en JSON extendido.

Copia esa carpeta fuera del servidor con regularidad (por ejemplo, con `rclone`
a un almacenamiento externo): si se pierde el servidor, se pierden también sus
archivos.

### Variables

| Variable                  | Defecto | Uso                                                     |
| ------------------------- | ------- | ------------------------------------------------------- |
| `RESPALDO_AUTOMATICO`     | `1`     | `0` desactiva el respaldo diario                        |
| `RESPALDO_HORA`           | `03:00` | Hora local (`APP_TIMEZONE`) del respaldo diario         |
| `RESPALDO_RETENCION_DIAS` | `14`    | Días que se guardan los archivos                        |
| `RESPALDO_COPIAS_MAX`     | `5`     | Copias del botón que se guardan dentro de cada servicio |

### Comandos

```bash
docker compose exec backend php spark respaldo:crear              # copia dentro de TiDB y MongoDB
docker compose exec backend php spark respaldo:crear --archivos   # archivos en el servidor, ahora
docker compose exec backend php spark respaldo:listar             # copias y carpetas disponibles
docker compose exec -it backend php spark respaldo:restaurar 20261128_131859            # ambas bases
docker compose exec -it backend php spark respaldo:restaurar 20261128_131859 --base tidb
```

`respaldo:restaurar` pide escribir `RESTAURAR`. Antes de reemplazar los datos,
crea otra copia del estado actual (aparece como "Previo a restauración"), así
que una restauración equivocada también se puede deshacer.

### Restaurar desde los archivos

```bash
docker compose cp backend:/var/www/html/writable/respaldos/2026-11-28_030000 ./respaldo
gunzip -k respaldo/tidb.sql.gz
mysql --comments -u '<usuario>' -h <host-tidb> -P 4000 --ssl-mode=VERIFY_IDENTITY -p asistencias < respaldo/tidb.sql
for f in respaldo/mongo/*.jsonl.gz; do
  c=$(basename "$f" .jsonl.gz)
  gunzip -c "$f" | mongoimport --uri "$MONGO_URI" --collection "$c" --mode upsert
done
```

### Respaldos del proveedor y otras piezas

| Qué               | Cómo                                                                                                                  |
| ----------------- | --------------------------------------------------------------------------------------------------------------------- |
| TiDB Cloud        | Respaldo automático diario. En planes Essential o Dedicated, además, respaldo manual y PITR desde la consola (Backup) |
| MongoDB Atlas     | _Cloud Backup_ continuo desde M10                                                                                     |
| Volúmenes locales | `backend-respaldos` sí; `backend-cache` y `backend-logs` no necesitan respaldo                                        |
| Estaciones        | La cola SQLite se vacía sola; no requiere respaldo                                                                    |

Prueba una restauración cada trimestre (lo pide el plan de pruebas del
documento de diseño; las tablas `respaldo`, `exportacion_datos` y
`prueba_fallo` registran el plan).

## 5.7 Monitoreo

- `GET /api/health`: devuelve `general: ok | degradado | caido`. Configura un
  monitor externo (UptimeRobot, Better Stack…) que alerte si no es `ok`.
- **Configuración › Estado de los servicios** (administración): cortacircuitos,
  outbox pendiente, lecturas por consolidar y última vuelta del worker. Si la
  última vuelta tiene más de 1 minuto, el worker está detenido.
- Logs: `docker compose logs backend worker` y el volumen `backend-logs`.
- Outbox atascado: `SELECT estado, COUNT(*) FROM outbox_eventos GROUP BY estado;`
  Las filas en `error` tienen `ultimo_error`; corrige la causa y vuelve a ponerlas en
  `pendiente`.

## 5.8 Desarrollo local

```bash
cp .env.local.example .env
docker compose -f docker-compose.yml -f docker-compose.local.yml up -d --build
```

Levanta además TiDB (nodo único), MongoDB 7 y el simulador de CompreFace,
con datos demo. Cambios en `frontend/` se ven al recargar si montas la carpeta
como volumen; los del backend requieren `docker compose restart backend`.

Sin Docker, el backend también corre con PHP 8.2+ (extensiones `intl`,
`mysqli`, `mongodb`): `cd backend && composer install && php spark serve`.

## 5.9 Pruebas

- **Tolerancia a fallos**: `tools/simular-fallos.sh` (ver 4.3).
- **Estación sin hardware**: `python -m estacion --simular`.
- **Recorrido manual sugerido** después de cada despliegue: iniciar sesión con
  cada rol, pasar una tarjeta, registrar una asistencia manual, exportar un
  reporte, revisar la auditoría.

## 5.10 Seguridad

- Cambia `APP_SECRET`, `STATION_SECRET`, `REALTIME_SECRET` y `DEMO_PASSWORD`; no uses
  los valores de ejemplo.
- No publiques los puertos de TiDB/MongoDB/CompreFace a Internet.
- `.env` contiene credenciales: permisos `600`, fuera del control de versiones.
- El login limita los intentos fallidos por IP (responde 429 y pide esperar).
- Las fotos son datos biométricos: obtén el consentimiento informado y define
  un periodo de retención para `verificacion_facial`.
