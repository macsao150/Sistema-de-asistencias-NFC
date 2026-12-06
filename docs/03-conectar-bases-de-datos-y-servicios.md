# 3. Conectar las bases de datos y los servicios

Toda la configuración vive en el archivo `.env` de la raíz (cópialo de
`.env.example`). Docker Compose lo pasa a `backend`, `worker` y `realtime`.
**Nunca subas `.env` a un repositorio.** Después de cambiarlo:

```bash
docker compose up -d          # recrea los contenedores con las nuevas variables
docker compose exec backend php spark app:inicializar   # opcional: crea tablas/índices que falten
```

Para comprobar cada conexión: `curl https://<tu-dominio>/api/health`
(o la pantalla **Configuración › Estado de los servicios**).

---

## 3.1 TiDB Cloud (base relacional)

1. En <https://tidbcloud.com> crea un clúster **Serverless** (o Dedicated) en la
   región más cercana a tu servidor.
2. En el clúster: **Connect** › tipo *General* › copia `HOST`, `PORT` (4000),
   `USER` (con prefijo, p. ej. `4Fx2abc.root`) y genera la contraseña.
3. En **Networking** permite la IP pública de tu servidor (o usa *Private Endpoint*).
4. En `.env`:

   ```ini
   TIDB_HOST=gateway01.us-east-1.prod.aws.tidbcloud.com
   TIDB_PORT=4000
   TIDB_USER=4Fx2abc.root
   TIDB_PASSWORD=********
   TIDB_DATABASE=asistencias
   TIDB_SSL_CA=/etc/ssl/certs/ca-certificates.crt
   TIDB_TIMEOUT=3
   ```

   TiDB Cloud exige TLS. La imagen del backend ya incluye el bundle de CA del
   sistema; si tu plan te da un CA propio, guárdalo en `certs/` y usa
   `TIDB_SSL_CA=/certs/tidb-ca.pem` (la carpeta se monta en `/certs`).
5. Arranca. `app:inicializar` crea la base `asistencias` si no existe y ejecuta
   la migración. Sin datos demo en producción: no definas `SEED_DEMO`.

**Dónde está el código**: `app/Config/Database.php` (método `configurarTidb()`)
arma la conexión desde las variables; `app/Libraries/Data/Tidb.php` añade:

- *Sonda TCP de 3 s* antes de conectar (el driver `mysqli` de CodeIgniter fija
  10 s de espera; la sonda falla antes y el usuario no espera de más).
- `mysqlnd.net_read_timeout` para consultas colgadas.
- Cortacircuitos `tidb` (3 fallos → abierto 30 s).

**Failover**: si tienes un segundo endpoint (otra región o una réplica),
define `TIDB_FAILOVER_HOST` y `TIDB_FAILOVER_PORT`. Si el principal no
responde, CodeIgniter intenta el secundario antes de declarar la caída.

**Otra base MySQL**: el esquema es MySQL 8 estándar. Para usar MySQL o
MariaDB en lugar de TiDB basta con cambiar las variables `TIDB_*`.

---

## 3.2 MongoDB Atlas (base documental)

1. En <https://cloud.mongodb.com> crea un clúster (M0 sirve para pruebas; para
   producción M10+ por los respaldos continuos).
2. **Database Access**: crea un usuario con rol `readWrite` sobre `asistencias`.
3. **Network Access**: agrega la IP del servidor.
4. **Connect › Drivers**: copia la URI `mongodb+srv://…`.
5. En `.env`:

   ```ini
   MONGO_URI=mongodb+srv://asistencias_app:********@cluster0.abcde.mongodb.net/?retryWrites=true&w=majority
   MONGO_DATABASE=asistencias
   MONGO_TIMEOUT_MS=3000
   ```

   Si la contraseña tiene caracteres especiales (`@ : / ?`), codifícalos
   (`@` → `%40`). La URI `+srv` ya usa TLS; no hace falta certificado.
6. Los índices se crean al arrancar (`php spark mongo:indices`).

**Dónde está el código**: `app/Libraries/Data/Mongo.php`. Fija
`serverSelectionTimeoutMS`, `connectTimeoutMS` y `socketTimeoutMS` a
`MONGO_TIMEOUT_MS` y usa el cortacircuitos `mongo`. Los nombres de las
colecciones son constantes de esa clase; cámbialos solo ahí.

---

## 3.3 CompreFace (reconocimiento facial)

CompreFace es un servicio de código abierto que se instala en tu propio
servidor (idealmente con GPU o al menos 4 núcleos y 8 GB de RAM).

1. Instálalo siguiendo <https://github.com/exadel-inc/CompreFace> (Docker
   Compose oficial). Para probar, este proyecto trae un perfil:
   `docker compose -f docker-compose.yml -f docker-compose.local.yml --profile compreface up -d`
   (consola de CompreFace en <http://localhost:8000>; desde los contenedores usa `COMPREFACE_URL=http://compreface:80`).
2. Entra a la consola de CompreFace, crea una **Application** y dentro un
   servicio de tipo **Recognition**. Copia su **API key**.
3. En `.env`:

   ```ini
   COMPREFACE_URL=http://10.0.0.20:8000
   COMPREFACE_API_KEY=00000000-0000-0000-0000-000000000000
   COMPREFACE_TIMEOUT=8
   FACIAL_UMBRAL_SIMILITUD=0.80
   ```

4. Registra los rostros: en **Alumnos › Expediente › Registrar rostro**. Es un
   escaneo guiado con un óvalo de referencia que toma **7 fotos** (de frente,
   girando a cada lado, barbilla arriba y abajo, cerca y lejos). CompreFace compara
   contra todas las fotos del sujeto, así que varias posturas reconocen mucho mejor
   que una sola foto frontal. El backend (`POST /api/alumnos/{id}/rostro`) registra
   las nuevas en `POST /api/v1/recognition/faces?subject=<matrícula>` y, si al menos
   3 tienen rostro, borra las anteriores del alumno. También se pueden subir de 3 a 10 fotos.
5. Pulsa **Probar reconocimiento** (`POST /api/alumnos/{id}/rostro/probar`): toma una
   foto nueva y muestra la similitud contra el umbral, sin registrar asistencia.
   El simulador también muestra la similitud en cada lectura.

   **Calibrar el umbral.** Si alumnos bien registrados salen como "no se pudo confirmar"
   con similitudes de 0.75–0.79, baja `FACIAL_UMBRAL_SIMILITUD` (p. ej. 0.75). Si dos
   alumnos distintos se confunden por encima del umbral, súbelo. Al reconocer se piden
   3 candidatos: basta con que el dueño de la tarjeta supere el umbral y nadie más lo
   aventaje por 0.03 o más.

**Dónde está el código**: `app/Libraries/Facial/CompreFaceClient.php`
(`reconocer`, `registrarRostro`, `salud`). La interpretación de resultados está
en `AttendanceService::compararRostro`.

**Ajustar el umbral**: 0.85 es conservador. Si hay muchos `no_concluyente`
con buena luz, baja a 0.80; si hay falsos positivos, súbelo. Cada verificación
guarda la similitud en `verificacion_facial` para que puedas calibrar.

**Otro proveedor** (AWS Rekognition, Azure Face…): crea una clase con los
mismos tres métodos y devuelve el mismo arreglo
(`resultado`, `sujeto`, `similitud`). `AttendanceService` la recibe en su
constructor, así que solo hay que cambiar dónde se instancia.

**Simulador**: en desarrollo, `tools/compreface-mock/` imita la API. Reconoce
una foto si sus bytes son idénticos a la registrada; una imagen que empieza con
`NOFACE` simula “no se detectó rostro”.

---

## 3.4 Tiempo real

No requiere servicios externos. Solo define secretos iguales en backend y
realtime (los lee del mismo `.env`):

```ini
REALTIME_URL=http://realtime:8081
REALTIME_SECRET=<secreto-largo>
APP_SECRET=<el mismo con el que se firman los tokens>
```

Si pones Nginx/Apache propio delante, reenvía `/ws` con los encabezados
`Upgrade` y `Connection` (ver `deploy/nginx/default.conf`).

---

## 3.5 Correo (recuperar contraseña e invitaciones)

El sistema no envía correos todavía: la pantalla de recuperación responde un
mensaje neutro y el alta de usuarios/profesores muestra una contraseña
temporal en pantalla. Para conectar SMTP:

1. Agrega a `.env`: `email.SMTPHost`, `email.SMTPUser`, `email.SMTPPass`,
   `email.SMTPPort=587`, `email.SMTPCrypto=tls`, `email.protocol=smtp`,
   `email.fromEmail` (CodeIgniter las lee directamente).
2. En `AuthController::recuperar` genera un token de un solo uso (p. ej. con
   `Token::emitir(['uid' => …, 'tipo' => 'reset'], 3600)`) y envíalo:

   ```php
   $email = service('email');
   $email->setTo($correo)->setSubject('Restablece tu contraseña')
         ->setMessage("Abre: " . base_url('#/restablecer?token=' . $token))->send();
   ```
3. En `ProfesoresController::crear` y `UsuariosController::crear` hay un
   comentario en el punto exacto donde enviar la invitación.

Mientras no haya correo, los usuarios cambian su contraseña temporal desde su
menú › **Cambiar contraseña**.

---

## 3.6 Estaciones

Cada estación necesita `API_URL`, `STATION_ID` (igual que en **Sensores**) y
`STATION_KEY`. La llave se muestra al registrar el sensor en el panel o con:

```bash
docker compose exec backend php spark estacion:llave NFC-OFI-01
```

Si cambias `STATION_SECRET`, **todas** las llaves cambian y hay que
reconfigurar las estaciones. Detalles en [07-estacion.md](07-estacion.md).

---

## 3.7 Resumen de variables

| Variable | Por defecto | Uso |
|---|---|---|
| `APP_SECRET` | — | Firma de tokens (≥ 32 caracteres) |
| `STATION_SECRET` | — | Derivación de llaves de estación |
| `APP_BASE_URL`, `APP_TIMEZONE` | — , `America/Mazatlan` | URL pública y zona horaria de las reglas |
| `TIDB_*` | — | Ver 3.1 |
| `MONGO_*` | — | Ver 3.2 |
| `COMPREFACE_*`, `FACIAL_UMBRAL_SIMILITUD` | — , 0.80 | Ver 3.3 |
| `REALTIME_URL`, `REALTIME_SECRET` | — | Ver 3.4 |
| `CB_FAILURE_THRESHOLD`, `CB_OPEN_SECONDS` | 3, 30 | Cortacircuitos |
| `HEALTH_CACHE_SECONDS` | 5 | Caché del health check |
| `WORKER_INTERVAL` | 10 | Segundos entre vueltas del worker |
| `MINUTOS_ANTICIPACION` | 15 | Desde cuántos minutos antes de la clase se aceptan lecturas |
| `MINUTOS_GRACIA_CIERRE` | 5 | Minutos tras el fin del bloque antes de cerrar y marcar faltas |
| `UMBRAL_ALERTA_ASISTENCIA` | 80 | % bajo el cual un alumno aparece con alerta en reportes |
| `SENSOR_OFFLINE_SECONDS` | 180 | Sin latido por este tiempo = sensor sin conexión |
| `RUN_INIT`, `SEED_DEMO` | 1 en backend, vacío | Inicializar al arrancar; cargar datos demo |
| `DEMO_PASSWORD` | `Asistencia2026!` | Contraseña de los usuarios demo |
