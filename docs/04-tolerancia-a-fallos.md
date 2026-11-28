# 4. Tolerancia a fallos

Requisito central del proyecto: **el sistema debe seguir funcionando cuando
falla cualquiera de sus bases de datos**, y el usuario debe entender qué pasa y
qué puede hacer. Este documento explica cada mecanismo, dónde está el código y
cómo comprobarlo.

## 4.1 Piezas comunes

### Tiempos límite
| Dónde | Valor | Archivo |
|---|---|---|
| Conexión y consultas a TiDB | 3 s (`TIDB_TIMEOUT`) | `Libraries/Data/Tidb.php` |
| MongoDB (selección de servidor, conexión, socket) | 3000 ms (`MONGO_TIMEOUT_MS`) | `Libraries/Data/Mongo.php` |
| CompreFace | 3 s (`COMPREFACE_TIMEOUT`) | `Libraries/Facial/CompreFaceClient.php` |
| Nginx → backend | 3 s conexión, 15 s lectura | `deploy/nginx/default.conf` |
| Navegador → API | 10 s | `frontend/js/api.js` |
| Estación → API | 3 s conexión, 10 s lectura | `station/.env` |

Un servicio caído nunca deja al usuario esperando indefinidamente.

### Cortacircuitos (`Libraries/Resilience/CircuitBreaker.php`)
Uno por servicio: `tidb`, `mongo`, `facial`, `tiempo_real`.

```
 cerrado ──3 fallos seguidos──▶ abierto ──30 s──▶ semiabierto ──éxito──▶ cerrado
                                   ▲                    │
                                   └──────fallo─────────┘
```

Mientras está **abierto**, las llamadas fallan al instante (sin esperar el
tiempo límite) con `ServiceUnavailableException`. El estado se guarda en la
caché de CodeIgniter (volumen `backend-cache`), compartida por backend y
worker. Solo cuentan como fallo los errores **de conexión** (código MySQL
2002/2006/2013…, `ConnectionTimeoutException` de MongoDB, 5xx o red de
CompreFace); un error de SQL o de validación no abre el circuito.

> **Varias réplicas del backend**: la caché de archivos no se comparte entre
> servidores. Cambia el manejador de caché a Redis en `app/Config/Cache.php`
> (`$handler = 'redis'`) y agrega un servicio Redis al compose.

### Errores estandarizados
Toda respuesta de error tiene la misma forma (`Libraries/Api/ApiExceptionHandler.php`):

```json
{ "codigo": "servicio_no_disponible", "mensaje": "…texto para el usuario…",
  "reintentable": true, "servicio": "tidb" }
```

- `503` + `Retry-After: 15` cuando falta un servicio; `servicio` dice cuál.
- `422 validacion` con `detalles` por campo; `409 conflicto`; `404`; `401`; `403`.
- Nunca se envían trazas ni mensajes técnicos al navegador (se escriben en
  `writable/logs`).

### Idempotencia
- La estación genera `identificador_unico = UID|ESTACION|marca_tiempo`.
- El backend deriva `evento_id` de forma determinista (`sha1`, 24 hex), que
  es el `_id` en MongoDB y la columna `asistencia.evento_id` en TiDB.
- `asistencia` tiene llave única `(alumno_id, sesion_id)`.
- MongoDB tiene índice único en `identificador_unico`; el outbox en
  `(tipo, identificador_unico)`.

Resultado: reenviar una lectura 1 o 100 veces (por la cola de la estación, el
outbox o la reconciliación) produce exactamente un registro.

### Salud
`GET /api/health` (público) devuelve el estado de cada servicio, con caché de 5 s:

```json
{ "tidb": "ok", "mongo": "caido", "facial": "ok", "tiempo_real": "ok",
  "general": "degradado", "marca_tiempo": "2026-11-27T08:50:03-06:00" }
```

El navegador lo consulta cada 15 s y además reacciona al instante a cualquier
`503` con `servicio`. Cuando la salud cambia, el backend lo publica por
WebSocket.

---

## 4.2 Escenarios

### A. MongoDB no disponible
**Backend**
- La asistencia se registra normalmente en TiDB (MongoDB no es necesario para decidir).
- `EvidenceStore::guardar` intenta MongoDB; si falla, inserta el documento en
  `outbox_eventos` **en la misma transacción** que la asistencia.
- Bitácora y alertas siguen el mismo camino.
- La auditoría responde `503` pero incluye los cambios recientes del outbox.
- Al volver MongoDB, el worker (`OutboxProcessor::vaciar`) envía el outbox en
  orden de `orden_procesamiento` con *upsert* y marca `enviado`. Un documento
  que falla 10 veces por un error de datos (no de conexión) queda en `error`
  con `ultimo_error` para revisión.

**Frontend**
- Banner **amarillo**: “Algunas funciones de seguimiento y telemetría no están
  disponibles. Tu asistencia se está registrando con normalidad.”
- Se ocultan la campana de avisos y los paneles que dependen de MongoDB
  (`data-requiere-ocultar="mongo"`); Sensores muestra el último latido guardado
  en caché.

### B. TiDB no disponible
**Backend**
- Login, edición, catálogos y reportes responden `503 servicio=tidb`.
- Una lectura de estación se guarda en MongoDB como `pendiente_consolidar`
  (con la foto) y se responde **202**: la estación la da por entregada.
- Los tokens ya emitidos siguen siendo válidos (no se consulta la base).
- Al volver TiDB, `ReconciliationService::procesar` consolida los pendientes en
  orden cronológico **con su hora original** (un alumno que llegó a tiempo
  queda a tiempo aunque se consolide una hora después).

**Frontend**
- Banner **rojo**: “No pudimos completar la operación en este momento. Intenta
  de nuevo en unos minutos…”.
- Se deshabilitan los botones que escriben (`data-requiere="tidb"`): iniciar
  sesión, guardar, registro manual, exportar.
- Los formularios con `data-borrador` guardan lo escrito en el navegador; al
  volver, el usuario ve “Recuperamos lo que habías escrito antes”.

### C. CompreFace no disponible
- El cortacircuitos `facial` se abre tras 3 fallos: las lecturas siguientes no
  esperan los 3 s.
- La asistencia se acepta con `evidencia = nfc_pendiente_facial` y la foto se
  guarda en `verificacion_facial` para revisión posterior.
- El panel marca esos registros con “Solo NFC · facial pendiente”; el
  resumen cuenta cuántos hay.

### D. Estación sin conexión
- Toda lectura se escribe **primero** en la cola SQLite cifrada de la estación.
- Si la API no responde (red, 5xx, 503, 429) la estación muestra “Lectura
  guardada. Se enviará en cuanto vuelva la conexión” y reintenta con espera
  5 → 10 → 20 → 30 → 60 s, **sin adelantar** lecturas más nuevas.
- Al recuperar la red (el latido vuelve a responder) envía todo en orden
  cronológico. Las faltas del cierre automático se corrigen si la lectura fue
  capturada durante la clase.
- El panel muestra el sensor “Sin conexión” (sin latido en 180 s) y sugiere el
  registro manual.

### E. Caída total (TiDB y MongoDB)
- La API responde `503`. Las estaciones encolan.
- El navegador muestra la pantalla **“Servicio no disponible. Último dato
  actualizado a las HH:MM”**, con botón “Reintentar ahora” y reintento
  automático a los 5, 10, 20 y 30 s (después cada 30 s).
- Al recuperarse: banner **verde** 5 s “De nuevo en línea. Todo se sincronizó
  correctamente.” y las secciones que no pudieron cargarse se vuelven a dibujar solas.
- Si el **backend completo** no responde (contenedor caído), Nginx devuelve un
  `503 backend_no_disponible` en JSON y el navegador muestra lo mismo.

### Fallos de tiempo real
Si el WebSocket cae, el panel consulta cada 10 s; el backend ignora los
errores al publicar (cortacircuitos `tiempo_real`), nunca bloquea una lectura.

### Errores inesperados en la interfaz
- Cada vista se dibuja dentro de `montar()` (*error boundary*): si algo falla,
  muestra “No pudimos mostrar esta sección” con **Reintentar**, en lugar de una
  pantalla en blanco.
- Errores no capturados se muestran como aviso y se registran en la consola.

---

## 4.3 Comprobar los escenarios

Con el entorno local levantado:

```bash
./tools/simular-fallos.sh mongo       # A
./tools/simular-fallos.sh restaurar
./tools/simular-fallos.sh tidb        # B
./tools/simular-fallos.sh lectura 04:A1:B2:C3   # → 202 pendiente_consolidar
./tools/simular-fallos.sh restaurar   # en ≤ 30 s el worker consolida
./tools/simular-fallos.sh facial      # C
./tools/simular-fallos.sh total       # E
```

Para D: ejecuta la estación con `--simular` y una `API_URL` inválida, pasa
tarjetas, corrige la URL y reinicia; con `python -m estacion --estado` ves la cola.

Qué observar en cada caso: el banner del panel, `GET /api/health`,
**Configuración › Estado de los servicios** (cortacircuitos, outbox pendiente,
lecturas por consolidar, última vuelta del worker) y
`docker compose logs -f worker`.

### Verificado durante el desarrollo
| Prueba | Resultado |
|---|---|
| Lectura válida, duplicada, tarjeta desconocida, suplantación | Correcto; la suplantación genera alerta |
| A: MongoDB detenido | Asistencia en TiDB, evidencia en outbox, banner amarillo, campana oculta; al volver el worker envió el outbox |
| B: TiDB detenido | Lectura → 202; login y reportes → 503; banner rojo y botones deshabilitados; al volver se consolidó con la hora original |
| C: CompreFace detenido | `nfc_pendiente_facial`, salud `facial: caido` |
| D: estación sin red | 2 lecturas en cola, enviadas en orden al reconectar |
| E: ambas detenidas | Pantalla “Servicio no disponible”, reintento automático y banner verde a los ~25 s de restaurar |
