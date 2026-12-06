# 9. Desplegar en Render

Render corre la app a partir de tu repositorio de GitHub. Cada `git push` a
`main` vuelve a desplegarla sola.

## 9.1 Cómo queda armado

En Render, la app es **un solo servicio web**, creado con la imagen
`deploy/render/Dockerfile`. Ese contenedor junta lo que `docker-compose.yml`
reparte en cuatro:

| Pieza           | Dentro del contenedor                                                |
| --------------- | -------------------------------------------------------------------- |
| Panel web y API | Apache + PHP en el puerto que indica Render (`$PORT`)                |
| Worker          | `php spark worker:run` en segundo plano. Si se cae, se reinicia solo |
| Tiempo real     | Node en `127.0.0.1:8081`, publicado por Apache en `/ws`              |

TiDB Cloud, MongoDB Atlas y CompreFace siguen fuera de Render, igual que antes.

El archivo `render.yaml` de la raíz es el _Blueprint_: le dice a Render cómo
construir el servicio y qué variables pedir.

## 9.2 Gratis o de pago

|                   | Free (0 USD)                                                    | Starter (7 USD/mes)           |
| ----------------- | --------------------------------------------------------------- | ----------------------------- |
| Memoria           | 512 MB (la app usa unos 150 MB)                                 | 512 MB                        |
| Se duerme         | **Sí**, tras 15 min sin visitas. Tarda ~1 min en despertar      | No                            |
| Worker            | Solo corre mientras el servicio está despierto                  | Siempre                       |
| Horas             | 750 h al mes por cuenta, compartidas entre tus servicios gratis | Sin límite                    |
| Disco persistente | No                                                              | Opcional (0.25 USD/GB al mes) |
| Consola (Shell)   | No                                                              | Sí                            |

**El plan gratis sirve para demostraciones y pruebas.** En él:

- La primera visita después de un rato tarda alrededor de un minuto.
- Mientras el servicio duerme, el worker no cierra clases (las faltas se
  generan cuando despierta), no vacía el outbox y no hace respaldos
  automáticos.
- Las estaciones no pierden lecturas: las guardan en su cola local y las
  reenvían cuando el servicio despierta.

Para usarla en la escuela todos los días, cambia `plan: free` por
`plan: starter` en `render.yaml`, o hazlo en Settings › Instance Type.

Truco del plan gratis: un monitor externo (UptimeRobot, Better Stack) que
consulte `https://<tu-app>.onrender.com/api/health` cada 10 minutos lo
mantiene despierto. Así usa ~744 de las 750 horas del mes, y solo te alcanza
para un servicio. Render puede reiniciar un servicio gratis en cualquier
momento.

## 9.3 Antes de empezar

1. **El código en GitHub.** Comprueba que **no** subiste ningún `.env`:
   `git ls-files | grep -i "\.env$"` no debe mostrar nada.
2. **TiDB Cloud y MongoDB Atlas creados** (docs/03). Ten a mano el host, el
   usuario y la contraseña de TiDB, y el `MONGO_URI` de Atlas.
3. **Elige una región de Render cercana a tus bases.** Si TiDB y Atlas están en
   `us-east-1` (Virginia), usa `virginia` en `render.yaml` (campo `region`).
   Por defecto dice `oregon`. Cuanto más cerca estén, más rápida es cada
   lectura.

## 9.4 Crear el servicio

1. Entra a [https://dashboard.render.com](https://dashboard.render.com) e inicia sesión con GitHub.
2. Ve a **New › Blueprint** y elige tu repositorio `Sistema-de-asistencias-NFC`.
   Si no aparece, pulsa _Configure GitHub_ y dale acceso a Render.
3. Render lee `render.yaml` y te pide las variables marcadas con `sync: false`:

   | Variable                                | Qué poner                                                                                   |
   | --------------------------------------- | ------------------------------------------------------------------------------------------- |
   | `TIDB_HOST`                             | Host de TiDB Cloud (Connect › General), p. ej. `gateway01.us-east-1.prod.aws.tidbcloud.com` |
   | `TIDB_USER`                             | Usuario de TiDB, p. ej. `4AbCdEf.root`                                                      |
   | `TIDB_PASSWORD`                         | Contraseña de TiDB                                                                          |
   | `MONGO_URI`                             | Cadena `mongodb+srv://…` de Atlas, con usuario y contraseña                                 |
   | `COMPREFACE_URL` / `COMPREFACE_API_KEY` | Tu CompreFace. Si aún no tienes, déjalas vacías (ver 9.7)                                   |
   | `ADMIN_INICIAL_CORREO`                  | Tu correo de administración                                                                 |
   | `ADMIN_INICIAL_CONTRASENA`              | Una contraseña de 10 caracteres o más                                                       |

   `APP_SECRET`, `STATION_SECRET` y `REALTIME_SECRET` los genera Render solo.

4. Pulsa **Apply**. La primera construcción tarda de 5 a 10 minutos.
5. En **Logs** espera estas líneas:

   ```
   Migraciones aplicadas.
   Índices de MongoDB listos.
   Administrador inicial creado: tu-correo@…
   Inicialización completa.
   ```

6. Abre la URL que muestra Render (`https://asistencias-xxxx.onrender.com`) y
   entra con tu correo y la contraseña de `ADMIN_INICIAL_CONTRASENA`.
7. Ya con tu usuario creado, **borra** `ADMIN_INICIAL_CORREO` y
   `ADMIN_INICIAL_CONTRASENA` en Environment. Aunque las dejaras, no harían
   nada, porque solo actúan si no existe ningún administrador.

¿Quieres datos de demostración? Cambia `SEED_DEMO` a `1` antes del primer
despliegue (solo se cargan si la base está vacía).

## 9.5 Dejar entrar a Render a tus bases

Render sale a Internet por unas IP fijas. Las ves en tu servicio, en
**Connect › Outbound**.

- **MongoDB Atlas:** en Security › Network Access › Add IP Address, agrega
  cada una de esas IP. Agregar `0.0.0.0/0` también funciona, pero es menos
  seguro.
- **TiDB Cloud:** el endpoint público acepta conexiones con TLS. Si activaste
  reglas de firewall en Networking, agrega las mismas IP.

Si una base no deja entrar a Render, la app arranca de todos modos y el panel
avisa cuál base no responde (por ejemplo, el aviso de TiDB caído). Corrige el
acceso; no hace falta volver a desplegar, porque la app se reconecta sola.

## 9.6 Estaciones

En cada estación, en `station/.env`:

```
API_URL=https://asistencias-xxxx.onrender.com/api
```

En el plan gratis no hay consola para `php spark estacion:llave`. Da de alta
cada lector en **Sensores › Nuevo sensor**: la llave de la estación aparece
una sola vez al guardarlo. Cópiala en `STATION_KEY`.

## 9.7 CompreFace

CompreFace necesita varios GB de memoria y no cabe en Render. Tienes tres
opciones:

1. **Sin CompreFace por ahora.** La app funciona con la tarjeta NFC sola: cada
   asistencia queda como `nfc_pendiente_facial`, con la foto guardada para
   revisarla después (escenario C de docs/04). El indicador "Reconocimiento
   facial" del panel se verá como no disponible.
2. **En tu computadora o en un servidor de la escuela**, publicado con HTTPS.
   Por ejemplo, con un Cloudflare Tunnel. Pon esa URL en `COMPREFACE_URL`.
3. **En un VPS** con al menos 4 GB de RAM y CPU x86 con AVX.

## 9.8 Respaldos en Render

- **El botón Crear respaldo ahora** funciona igual, porque las copias quedan
  dentro de TiDB y MongoDB (docs/05, 5.6).
- **El respaldo diario en archivos** viene desactivado (`RESPALDO_AUTOMATICO=0`),
  porque el disco de Render se borra en cada despliegue. Para activarlo, en un
  plan de pago agrega un **Disk** montado en `/var/www/html/writable/respaldos`
  y cambia la variable a `1`.
- `respaldo:restaurar` necesita la consola (Shell), que solo existe en los
  planes de pago. En el plan gratis puedes restaurar desde la consola de TiDB
  Cloud copiando las tablas de la base `asistencias_resp_…`.

## 9.9 Problemas comunes

| Síntoma                                               | Causa y solución                                                                                                                     |
| ----------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------ |
| La página tarda ~1 min en cargar                      | El plan gratis estaba dormido. Es normal (ver 9.2)                                                                                   |
| El panel dice que TiDB o MongoDB no están disponibles | Revisa 9.5 y las variables `TIDB_*` y `MONGO_URI` en Environment                                                                     |
| `bad auth` en los logs                                | Usuario o contraseña de Atlas incorrectos dentro de `MONGO_URI`                                                                      |
| No puedo entrar con el administrador inicial          | Mira en Logs si dice "creado" o "Ya existe un administrador". Si ya había uno (por ejemplo, de los datos demo), entra con esa cuenta |
| "Build failed"                                        | Abre el log de la construcción. Debe usar `deploy/render/Dockerfile` con contexto `.`                                                |
| Los avisos en vivo no llegan                          | Recarga la página. El tiempo real va por `/ws` en la misma URL; Render admite WebSocket                                              |

## 9.10 Probar en local sin dejar Render

Render y tu computadora pueden funcionar **al mismo tiempo** con las mismas bases
(TiDB Cloud y MongoDB Atlas). En local además puedes usar la cámara y CompreFace,
que no caben en Render.

**App local**

1. En el `.env` de la raíz (el local, no el de Render) deja `TIDB_*` y `MONGO_URI`
   apuntando a la nube, y `APP_TIMEZONE=America/Mazatlan`.
2. Para reconocimiento facial real, agrega:

   ```
   COMPREFACE_URL=http://compreface:80
   COMPREFACE_API_KEY=<api key del servicio de Recognition>
   ```

3. Levanta todo:

   ```
   docker compose -f docker-compose.yml -f docker-compose.compreface.yml up -d --build
   ```

   La app queda en [http://localhost:8080](http://localhost:8080), el simulador en
   [http://localhost:8080/simulador/](http://localhost:8080/simulador/) y CompreFace en [http://localhost:8000](http://localhost:8000)
   (la primera vez crea ahí una cuenta, una aplicación y un servicio **Recognition**,
   y copia su API key al `.env`; luego `docker compose ... up -d` otra vez).

4. Registra los rostros en la app: **Alumnos › ficha › Tomar o subir foto**.

**Estación con dos configuraciones**

La estación lee `station/.env` (Render). Para local, crea otra:

```
copy .env .env.local
```

y en `station/.env.local` cambia:

```
API_URL=http://localhost:8080/api
STATION_KEY=<llave de "Ver llave" en el panel LOCAL>
CAMERA_INDEX=
ROSTRO_EN_SIMULADOR=1
QUEUE_PATH=C:\asistencia-estacion\cola-local.sqlite3
```

La llave es distinta porque el `STATION_SECRET` local no es el de Render.

Con `ROSTRO_EN_SIMULADOR=1` la foto del rostro la toma el **simulador** con la
cámara de la computadora (por eso `CAMERA_INDEX` va vacío: la cámara no puede
estar abierta en dos programas). Si prefieres que la estación tome la foto ella
misma, deja `ROSTRO_EN_SIMULADOR=0` y `CAMERA_INDEX=0`. Ver 7.7.

- Contra Render: `py -3.12 -m estacion -v`
- Contra local: `py -3.12 -m estacion -v --env .env.local`

`station/.env.local` está en `.gitignore`: no se sube a GitHu

# 9. Desplegar en Render

Render corre la app a partir de tu repositorio de GitHub. Cada `git push` a
`main` vuelve a desplegarla sola.

## 9.1 Cómo queda armado

En Render, la app es **un solo servicio web**, creado con la imagen
`deploy/render/Dockerfile`. Ese contenedor junta lo que `docker-compose.yml`
reparte en cuatro:

| Pieza           | Dentro del contenedor                                                |
| --------------- | -------------------------------------------------------------------- |
| Panel web y API | Apache + PHP en el puerto que indica Render (`$PORT`)                |
| Worker          | `php spark worker:run` en segundo plano. Si se cae, se reinicia solo |
| Tiempo real     | Node en `127.0.0.1:8081`, publicado por Apache en `/ws`              |

TiDB Cloud, MongoDB Atlas y CompreFace siguen fuera de Render, igual que antes.

El archivo `render.yaml` de la raíz es el _Blueprint_: le dice a Render cómo
construir el servicio y qué variables pedir.

## 9.2 Gratis o de pago

|                   | Free (0 USD)                                                    | Starter (7 USD/mes)           |
| ----------------- | --------------------------------------------------------------- | ----------------------------- |
| Memoria           | 512 MB (la app usa unos 150 MB)                                 | 512 MB                        |
| Se duerme         | **Sí**, tras 15 min sin visitas. Tarda ~1 min en despertar      | No                            |
| Worker            | Solo corre mientras el servicio está despierto                  | Siempre                       |
| Horas             | 750 h al mes por cuenta, compartidas entre tus servicios gratis | Sin límite                    |
| Disco persistente | No                                                              | Opcional (0.25 USD/GB al mes) |
| Consola (Shell)   | No                                                              | Sí                            |

**El plan gratis sirve para demostraciones y pruebas.** En él:

- La primera visita después de un rato tarda alrededor de un minuto.
- Mientras el servicio duerme, el worker no cierra clases (las faltas se
  generan cuando despierta), no vacía el outbox y no hace respaldos
  automáticos.
- Las estaciones no pierden lecturas: las guardan en su cola local y las
  reenvían cuando el servicio despierta.

Para usarla en la escuela todos los días, cambia `plan: free` por
`plan: starter` en `render.yaml`, o hazlo en Settings › Instance Type.

Truco del plan gratis: un monitor externo (UptimeRobot, Better Stack) que
consulte `https://<tu-app>.onrender.com/api/health` cada 10 minutos lo
mantiene despierto. Así usa ~744 de las 750 horas del mes, y solo te alcanza
para un servicio. Render puede reiniciar un servicio gratis en cualquier
momento.

## 9.3 Antes de empezar

1. **El código en GitHub.** Comprueba que **no** subiste ningún `.env`:
   `git ls-files | grep -i "\.env$"` no debe mostrar nada.
2. **TiDB Cloud y MongoDB Atlas creados** (docs/03). Ten a mano el host, el
   usuario y la contraseña de TiDB, y el `MONGO_URI` de Atlas.
3. **Elige una región de Render cercana a tus bases.** Si TiDB y Atlas están en
   `us-east-1` (Virginia), usa `virginia` en `render.yaml` (campo `region`).
   Por defecto dice `oregon`. Cuanto más cerca estén, más rápida es cada
   lectura.

## 9.4 Crear el servicio

1. Entra a [https://dashboard.render.com](https://dashboard.render.com) e inicia sesión con GitHub.
2. Ve a **New › Blueprint** y elige tu repositorio `Sistema-de-asistencias-NFC`.
   Si no aparece, pulsa _Configure GitHub_ y dale acceso a Render.
3. Render lee `render.yaml` y te pide las variables marcadas con `sync: false`:

   | Variable                                | Qué poner                                                                                   |
   | --------------------------------------- | ------------------------------------------------------------------------------------------- |
   | `TIDB_HOST`                             | Host de TiDB Cloud (Connect › General), p. ej. `gateway01.us-east-1.prod.aws.tidbcloud.com` |
   | `TIDB_USER`                             | Usuario de TiDB, p. ej. `4AbCdEf.root`                                                      |
   | `TIDB_PASSWORD`                         | Contraseña de TiDB                                                                          |
   | `MONGO_URI`                             | Cadena `mongodb+srv://…` de Atlas, con usuario y contraseña                                 |
   | `COMPREFACE_URL` / `COMPREFACE_API_KEY` | Tu CompreFace. Si aún no tienes, déjalas vacías (ver 9.7)                                   |
   | `ADMIN_INICIAL_CORREO`                  | Tu correo de administración                                                                 |
   | `ADMIN_INICIAL_CONTRASENA`              | Una contraseña de 10 caracteres o más                                                       |

   `APP_SECRET`, `STATION_SECRET` y `REALTIME_SECRET` los genera Render solo.

4. Pulsa **Apply**. La primera construcción tarda de 5 a 10 minutos.
5. En **Logs** espera estas líneas:

   ```
   Migraciones aplicadas.
   Índices de MongoDB listos.
   Administrador inicial creado: tu-correo@…
   Inicialización completa.
   ```

6. Abre la URL que muestra Render (`https://asistencias-xxxx.onrender.com`) y
   entra con tu correo y la contraseña de `ADMIN_INICIAL_CONTRASENA`.
7. Ya con tu usuario creado, **borra** `ADMIN_INICIAL_CORREO` y
   `ADMIN_INICIAL_CONTRASENA` en Environment. Aunque las dejaras, no harían
   nada, porque solo actúan si no existe ningún administrador.

¿Quieres datos de demostración? Cambia `SEED_DEMO` a `1` antes del primer
despliegue (solo se cargan si la base está vacía).

## 9.5 Dejar entrar a Render a tus bases

Render sale a Internet por unas IP fijas. Las ves en tu servicio, en
**Connect › Outbound**.

- **MongoDB Atlas:** en Security › Network Access › Add IP Address, agrega
  cada una de esas IP. Agregar `0.0.0.0/0` también funciona, pero es menos
  seguro.
- **TiDB Cloud:** el endpoint público acepta conexiones con TLS. Si activaste
  reglas de firewall en Networking, agrega las mismas IP.

Si una base no deja entrar a Render, la app arranca de todos modos y el panel
avisa cuál base no responde (por ejemplo, el aviso de TiDB caído). Corrige el
acceso; no hace falta volver a desplegar, porque la app se reconecta sola.

## 9.6 Estaciones

En cada estación, en `station/.env`:

```
API_URL=https://asistencias-xxxx.onrender.com/api
```

En el plan gratis no hay consola para `php spark estacion:llave`. Da de alta
cada lector en **Sensores › Nuevo sensor**: la llave de la estación aparece
una sola vez al guardarlo. Cópiala en `STATION_KEY`.

## 9.7 CompreFace

CompreFace necesita varios GB de memoria y no cabe en Render. Tienes tres
opciones:

1. **Sin CompreFace por ahora.** La app funciona con la tarjeta NFC sola: cada
   asistencia queda como `nfc_pendiente_facial`, con la foto guardada para
   revisarla después (escenario C de docs/04). El indicador "Reconocimiento
   facial" del panel se verá como no disponible.
2. **En tu computadora o en un servidor de la escuela**, publicado con HTTPS.
   Por ejemplo, con un Cloudflare Tunnel. Pon esa URL en `COMPREFACE_URL`.
3. **En un VPS** con al menos 4 GB de RAM y CPU x86 con AVX.

## 9.8 Respaldos en Render

- **El botón Crear respaldo ahora** funciona igual, porque las copias quedan
  dentro de TiDB y MongoDB (docs/05, 5.6).
- **El respaldo diario en archivos** viene desactivado (`RESPALDO_AUTOMATICO=0`),
  porque el disco de Render se borra en cada despliegue. Para activarlo, en un
  plan de pago agrega un **Disk** montado en `/var/www/html/writable/respaldos`
  y cambia la variable a `1`.
- `respaldo:restaurar` necesita la consola (Shell), que solo existe en los
  planes de pago. En el plan gratis puedes restaurar desde la consola de TiDB
  Cloud copiando las tablas de la base `asistencias_resp_…`.

## 9.9 Problemas comunes

| Síntoma                                               | Causa y solución                                                                                                                     |
| ----------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------ |
| La página tarda ~1 min en cargar                      | El plan gratis estaba dormido. Es normal (ver 9.2)                                                                                   |
| El panel dice que TiDB o MongoDB no están disponibles | Revisa 9.5 y las variables `TIDB_*` y `MONGO_URI` en Environment                                                                     |
| `bad auth` en los logs                                | Usuario o contraseña de Atlas incorrectos dentro de `MONGO_URI`                                                                      |
| No puedo entrar con el administrador inicial          | Mira en Logs si dice "creado" o "Ya existe un administrador". Si ya había uno (por ejemplo, de los datos demo), entra con esa cuenta |
| "Build failed"                                        | Abre el log de la construcción. Debe usar `deploy/render/Dockerfile` con contexto `.`                                                |
| Los avisos en vivo no llegan                          | Recarga la página. El tiempo real va por `/ws` en la misma URL; Render admite WebSocket                                              |

## 9.10 Probar en local sin dejar Render

Render y tu computadora pueden funcionar **al mismo tiempo** con las mismas bases
(TiDB Cloud y MongoDB Atlas). En local además puedes usar la cámara y CompreFace,
que no caben en Render.

**App local**

1. En el `.env` de la raíz (el local, no el de Render) deja `TIDB_*` y `MONGO_URI`
   apuntando a la nube, y `APP_TIMEZONE=America/Mazatlan`.
2. Para reconocimiento facial real, agrega:
   ```
   COMPREFACE_URL=http://compreface:80
   COMPREFACE_API_KEY=<api key del servicio de Recognition>
   ```
3. Levanta todo:

   ```
   docker compose -f docker-compose.yml -f docker-compose.compreface.yml up -d --build
   ```

   La app queda en [http://localhost:8080](http://localhost:8080), el simulador en
   [http://localhost:8080/simulador/](http://localhost:8080/simulador/) y CompreFace en [http://localhost:8000](http://localhost:8000)
   (la primera vez crea ahí una cuenta, una aplicación y un servicio **Recognition**,
   y copia su API key al `.env`; luego `docker compose ... up -d` otra vez).

4. Registra los rostros en la app: **Alumnos › ficha › Tomar o subir foto**.

**Estación con dos configuraciones**

La estación lee `station/.env` (Render). Para local, crea otra:

```
copy .env .env.local
```

y en `station/.env.local` cambia:

```
API_URL=http://localhost:8080/api
STATION_KEY=<llave de "Ver llave" en el panel LOCAL>
CAMERA_INDEX=
ROSTRO_EN_SIMULADOR=1
QUEUE_PATH=C:\asistencia-estacion\cola-local.sqlite3
```

La llave es distinta porque el `STATION_SECRET` local no es el de Render.

Con `ROSTRO_EN_SIMULADOR=1` la foto del rostro la toma el **simulador** con la
cámara de la computadora (por eso `CAMERA_INDEX` va vacío: la cámara no puede
estar abierta en dos programas). Si prefieres que la estación tome la foto ella
misma, deja `ROSTRO_EN_SIMULADOR=0` y `CAMERA_INDEX=0`. Ver 7.7.

- Contra Render: `py -3.12 -m estacion -v`
- Contra local: `py -3.12 -m estacion -v --env .env.local`

`station/.env.local` está en `.gitignore`: no se sube a GitHub.
