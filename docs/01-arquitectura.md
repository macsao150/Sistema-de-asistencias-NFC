# 1. Arquitectura

## 1.1 Vista general

```
 Salón                                   Servidor (Docker Compose)                         Nube
┌────────────────────┐   HTTPS   ┌──────────────────────────────────────────────┐
│ Estación (Python)  │──────────▶│ frontend (Nginx)                              │
│ lector NFC + cámara│  /api     │  ├─ sirve el panel web (frontend/)            │
│ cola SQLite cifrada│           │  ├─ /api/  ──▶ backend (PHP · CodeIgniter 4)  │──▶ TiDB Cloud    (relacional)
└────────────────────┘           │  └─ /ws    ──▶ realtime (Node · WebSocket)    │──▶ MongoDB Atlas (documentos)
                                 │                                               │──▶ CompreFace    (rostros)
 Navegador ───────── HTTPS ─────▶│ worker (mismo código que backend):            │
  panel web + WebSocket          │  outbox, reconciliación, sesiones, salud      │
                                 └──────────────────────────────────────────────┘
```

| Servicio | Responsabilidad | ¿Qué pasa si cae? |
|---|---|---|
| **frontend** | Archivos estáticos y proxy inverso. Si el backend no responde, devuelve un JSON `503 backend_no_disponible` en vez de una página de error. | El navegador conserva lo que ya cargó y muestra “Servicio no disponible”. |
| **backend** | API REST: autenticación, reglas de asistencia, catálogos, reportes. | Las estaciones encolan lecturas localmente (escenario D). |
| **worker** | Cada 10 s: salud, vaciar outbox, consolidar pendientes, abrir/cerrar sesiones. | Nada se pierde; se pone al día al volver. |
| **realtime** | Empuja eventos al panel (`asistencia`, `alerta`, `salud`, `lectura_registro`). | El panel cambia solo a consultas periódicas cada 10 s. |
| **TiDB Cloud** | Fuente de verdad: usuarios, catálogos, horarios, sesiones, asistencias, outbox. | Escenario B. |
| **MongoDB Atlas** | Evidencias de lectura, verificación facial, bitácora, telemetría, alertas. | Escenario A. |
| **CompreFace** | Reconocimiento facial (sujeto = matrícula). | Escenario C. |

## 1.2 ¿Por qué dos bases de datos?

- **TiDB** guarda lo que necesita integridad relacional y consultas de reporte:
  una asistencia por alumno y sesión (llave única `alumno_id + sesion_id`),
  horarios sin cruces, catálogos.
- **MongoDB** guarda lo que crece mucho y tiene forma variable: cada lectura
  NFC con su foto, el resultado facial, la bitácora con valores antes/después,
  latidos de sensores y alertas.

Cada una sirve de **respaldo temporal de la otra**: si cae MongoDB, lo que iba a
MongoDB se guarda en la tabla `outbox_eventos` de TiDB; si cae TiDB, las
lecturas se guardan en MongoDB como `pendiente_consolidar`. El `worker` mueve
todo a su lugar cuando el servicio vuelve.

## 1.3 Recorrido de una lectura de tarjeta

1. **Estación**: lee el UID, toma una foto, crea `identificador_unico =
   UID|ESTACION|marca_tiempo`, lo guarda en su cola SQLite y lo envía a
   `POST /api/estacion/eventos` con `X-Station-Id` y `X-Station-Key`.
2. **StationFilter** valida la llave (HMAC del identificador con `STATION_SECRET`;
   no consulta la base, así que funciona aunque TiDB esté caído).
3. **AttendanceService::procesarEventoEstacion**
   1. Calcula `evento_id = sha1(identificador_unico)[0..24]` (determinista: el
      mismo evento siempre produce el mismo id → reenvíos idempotentes).
   2. Si MongoDB ya tiene ese evento consolidado, responde lo mismo que la primera vez.
   3. Verifica el rostro con CompreFace (pasa por su cortacircuitos).
   4. En una transacción de TiDB (`evaluarYConsolidar`):
      sensor activo → tarjeta asignada y activa → alumno activo → comparación
      facial → horario vigente del salón (desde 15 min antes) → alumno inscrito
      en ese grupo → obtener/crear la sesión del día → calcular **presente** o
      **retardo** con la tolerancia (sensor > horario) → insertar asistencia.
   5. Si TiDB no está disponible → guarda en MongoDB como
      `pendiente_consolidar` y responde **202**.
   6. Guarda la evidencia (evento + verificación facial) en MongoDB, o en el
      outbox si MongoDB no está.
   7. Publica por WebSocket en `sesion:<id>` y `global`.
4. **Respuesta** a la estación: `resultado` (`valida`, `retardo`, `duplicado`,
   `rechazada`, `reintentar`), `mensaje` para el alumno, `evidencia`.

Resultados de la comparación facial:

| Resultado | Cuándo | Efecto |
|---|---|---|
| `coincide` | El mejor sujeto es la matrícula del dueño y supera el umbral (0.85) | `nfc_facial` |
| `no_coincide` | Otro sujeto supera el umbral | Rechazo + alerta de **posible suplantación** |
| `no_concluyente` | Nadie supera el umbral | Responde `reintentar` (el alumno vuelve a pasar) |
| `sin_registro_facial` / `servicio_no_disponible` / `sin_captura` | El alumno no tiene rostro registrado, CompreFace falla o no hubo foto | Se acepta con `nfc_pendiente_facial` y la foto se conserva |

## 1.4 Organización del backend

```
backend/app/
├── Config/Routes.php            rutas /api agrupadas por filtro y rol
├── Filters/                     AuthFilter (token Bearer + rol), StationFilter (llave de estación)
├── Controllers/Api/             un controlador por recurso; heredan BaseApiController
├── Services/                    lógica de negocio
│   ├── AttendanceService.php    reglas de asistencia (el corazón del sistema)
│   ├── EvidenceStore.php        escribe en MongoDB o, si no se puede, en el outbox
│   ├── OutboxProcessor.php      outbox → MongoDB (escenario A)
│   ├── ReconciliationService.php pendiente_consolidar → TiDB (escenario B)
│   ├── SessionService.php       abre sesiones del día y cierra las terminadas (faltas)
│   ├── HealthService.php        salud de TiDB, MongoDB, CompreFace y tiempo real
│   └── Bitacora.php             auditoría y alertas
├── Libraries/
│   ├── Data/Tidb.php            conexión con tiempo límite, failover y cortacircuitos
│   ├── Data/Mongo.php           cliente MongoDB con tiempos límite y cortacircuitos
│   ├── Facial/CompreFaceClient.php
│   ├── Resilience/CircuitBreaker.php, ServiceUnavailableException.php
│   ├── Api/ApiException.php, ApiExceptionHandler.php   errores estandarizados
│   ├── Auth/Token.php, Contexto.php                    tokens firmados sin estado
│   └── Realtime/Publisher.php                          avisos al servidor WebSocket
├── Commands/                    worker:run, app:inicializar, mongo:indices, estacion:llave
└── Database/                    esquema SQL, migración y datos demo
```

**Regla de oro**: los controladores nunca abren conexiones directamente.
Todo acceso pasa por `Tidb::run()`/`Tidb::transaccion()` y `Mongo::run()`, que
aplican tiempo límite y cortacircuitos y convierten los fallos de conexión en
`ServiceUnavailableException`. El manejador global la traduce en un `503` con
el formato estándar. Así ningún controlador tiene que acordarse de manejar la
caída de una base.

## 1.5 Autenticación y roles

- `POST /api/auth/login` verifica la contraseña en TiDB y emite un **token
  HMAC-SHA256** (8 h) con `uid`, `rol`, `nombre`, `profesor_id`.
- El token se valida sin consultar la base: si TiDB cae, quien ya inició sesión
  sigue viendo lo que no depende de TiDB y no es expulsado.
- Roles: `administrador`, `prefecto`, `directivo`, `profesor`. Los permisos se
  aplican en `Routes.php` (`auth:administrador,prefecto`) y, para profesores, en
  las consultas (solo sus grupos).

## 1.6 Tiempo real

El backend publica con `POST http://realtime:8081/publicar` (encabezado
`X-Internal-Secret`). El navegador se conecta a `/ws?token=…` y se suscribe a
canales (`global`, `sesion:<id>`). Si el WebSocket cae, `js/realtime.js`
consulta la API cada 10 s y reintenta la conexión con espera creciente.
