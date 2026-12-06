# 8. Referencia de la API

Base: `/api`. JSON en ambos sentidos (salvo la subida de fotos, `multipart/form-data`,
y el CSV). Definición completa en `backend/app/Config/Routes.php`.

**Autenticación**

- Usuarios: `Authorization: Bearer <token>` (de `POST /auth/login`).
- Estaciones: `X-Station-Id` y `X-Station-Key`.

**Errores**: siempre `{ codigo, mensaje, reintentable, servicio, detalles? }`
(ver [04-tolerancia-a-fallos.md](04-tolerancia-a-fallos.md)).

Roles: A = administrador, P = prefecto, D = directivo, T = profesor.

## Públicas

| Método | Ruta              | Descripción                                                             |
| ------ | ----------------- | ----------------------------------------------------------------------- |
| GET    | `/health`         | Salud de servicios: `tidb`, `mongo`, `facial`, `tiempo_real`, `general` |
| POST   | `/auth/login`     | `{correo, contrasena}` → `{token, usuario}`. 429 tras varios intentos   |
| POST   | `/auth/recuperar` | `{correo}` → mensaje neutro (ver 3.5 para conectar correo)              |

## Estación (`X-Station-Id` / `X-Station-Key`)

| Método | Ruta                          | Descripción                                                                                                                                                                                                                                      |
| ------ | ----------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| GET    | `/estacion/config`            | Sensor, salón, clases de hoy, `hora_servidor`                                                                                                                                                                                                    |
| POST   | `/estacion/eventos`           | `{identificador_unico, uid` **o** `matricula, marca_tiempo, imagen_base64?, imagenes_base64? (hasta 3), sensor_id?}` → `{resultado, estado, evidencia, mensaje, alumno, facial, similitud, umbral, evento_id}`. 200 o **202** si TiDB está caído |
| POST   | `/estacion/heartbeat`         | `{lector_nfc, camara, cola_pendiente, …}`                                                                                                                                                                                                        |
| POST   | `/estacion/lectura-registro`  | `{uid}` desde el lector de prefectura (para vincular)                                                                                                                                                                                            |
| GET    | `/estacion/ultimo-resultado`  | Último resultado recibido por esa estación (5 min). Lo usa el simulador de pantalla                                                                                                                                                              |
| POST   | `/estacion/lectura-pendiente` | `{identificador_unico, uid, marca_tiempo, sensor_id?}`: con `ROSTRO_EN_SIMULADOR=1`, la tarjeta espera la foto del simulador (60 s)                                                                                                              |
| GET    | `/estacion/lectura-pendiente` | La toma el simulador (y se borra). `?identificador=…`: la estación revisa si sigue sin tomar                                                                                                                                                     |

`resultado`: `valida`, `retardo`, `duplicado`, `rechazada` (con `motivo_rechazo`), `reintentar`.

## Cualquier usuario autenticado

| Método | Ruta                                                         | Descripción                                                                                         |
| ------ | ------------------------------------------------------------ | --------------------------------------------------------------------------------------------------- |
| GET    | `/auth/yo`                                                   | Datos del token (no consulta la base)                                                               |
| POST   | `/auth/cambiar-contrasena`                                   | `{actual, nueva}` (mín. 12 caracteres)                                                              |
| GET    | `/sesiones/actual`                                           | Clase en curso (docente: la suya; otros roles: `?grupo_id=`)                                        |
| GET    | `/sesiones/hoy`                                              | Clases del día con conteos                                                                          |
| GET    | `/sesiones/historial?desde&hasta`                            | Clases anteriores (docente: sus grupos)                                                             |
| GET    | `/sesiones/{id}`                                             | Lista de la sesión con estado y evidencia por alumno                                                |
| GET    | `/asistencias/{id}`                                          | Detalle de un registro (evidencia de MongoDB si está disponible)                                    |
| GET    | `/alumnos/{id}/asistencias`                                  | Historial de un alumno                                                                              |
| GET    | `/reportes/resumen`                                          | Totales, por semana y por grupo/materia. Filtros: `desde, hasta, grupo_id, materia_id, profesor_id` |
| GET    | `/reportes/alumnos`                                          | Desglose por alumno con alerta bajo el umbral                                                       |
| GET    | `/reportes/exportar.csv`                                     | Mismos filtros, CSV                                                                                 |
| GET    | `/catalogos/{carreras\|periodos\|salones\|grupos\|materias}` | Catálogos                                                                                           |
| GET    | `/horarios?salon_id&dia`                                     | Bloques                                                                                             |
| GET    | `/profesores`, `/alumnos?q&estado&grupo_id`, `/alumnos/{id}` | Consultas                                                                                           |

## Registro manual (A, P, T)

| POST | `/asistencias` | `{sesion_id, alumno_id, estado, motivo}`. El motivo es obligatorio; un docente solo puede en sus clases. Queda en la bitácora con valor anterior y nuevo |
| ---- | -------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------- |

## Panel (A, P, D)

| Método | Ruta                                       | Descripción                                                            |
| ------ | ------------------------------------------ | ---------------------------------------------------------------------- |
| GET    | `/dashboard`                               | Indicadores del resumen                                                |
| GET    | `/sensores`, `/sensores/{id}/lecturas`     | Estado y telemetría (`telemetria_disponible: false` si MongoDB cae)    |
| GET    | `/tarjetas`                                | Tarjetas y su estado                                                   |
| GET    | `/auditoria?desde&hasta&accion&usuario_id` | Bitácora. Con MongoDB caído: 503 con `registros` pendientes del outbox |
| GET    | `/alertas?atendida=1`                      | Alertas (pendientes por defecto)                                       |

## Alumnos y tarjetas (A, P)

| Método     | Ruta                          | Descripción                                                                                                                         |
| ---------- | ----------------------------- | ----------------------------------------------------------------------------------------------------------------------------------- |
| POST / PUT | `/alumnos`, `/alumnos/{id}`   | Alta/edición (con grupo y tarjeta opcional)                                                                                         |
| POST       | `/alumnos/{id}/foto`          | `multipart` campo `foto`: registra el rostro en CompreFace                                                                          |
| POST       | `/alumnos/{id}/rostro`        | `{autorizacion:1, imagenes:[{base64, paso}]}` (3 a 12): registro guiado; reemplaza las fotos anteriores si al menos 3 tienen rostro |
| POST       | `/alumnos/{id}/rostro/probar` | `{imagen_base64}` → `{resultado, similitud, umbral, parecido_a}` sin registrar asistencia                                           |
| GET        | `/horarios?…&todos=1`         | Por omisión solo bloques vigentes; `todos=1` incluye los quitados que se conservan por historial                                    |
| GET        | `/tarjetas/ultima-lectura`    | Último UID leído en el lector de registro                                                                                           |
| POST       | `/tarjetas/vincular`          | `{uid, alumno_id}`                                                                                                                  |
| POST       | `/tarjetas/{id}/bloquear`     | `{motivo}`                                                                                                                          |
| POST       | `/tarjetas/{id}/reemplazar`   | `{uid_nuevo}`: bloquea la anterior y asigna la nueva al mismo alumno                                                                |
| POST       | `/alertas/{id}/atender`       | Marca la alerta como atendida                                                                                                       |

## Solo administración (A)

| Método              | Ruta                          | Descripción                                                                                                    |
| ------------------- | ----------------------------- | -------------------------------------------------------------------------------------------------------------- |
| GET                 | `/sistema/estado`             | Salud detallada, cortacircuitos, outbox, pendientes, última vuelta del worker                                  |
| POST / PUT / DELETE | `/catalogos/{entidad}[/{id}]` | CRUD de catálogos (409 si está en uso)                                                                         |
| POST / PUT          | `/profesores[/{id}]`          | Alta (devuelve `contrasena_temporal`) / edición / activar                                                      |
| POST / PUT          | `/sensores[/{id}]`            | Alta (devuelve `llave_estacion`) / configuración                                                               |
| GET                 | `/sensores/{id}/llave`        | Vuelve a mostrar la llave de la estación (queda en la bitácora)                                                |
| POST / PUT / DELETE | `/horarios[/{id}]`            | Bloques con validación de cruces (409)                                                                         |
| POST                | `/horarios/copiar`            | `{salon_id, dia_origen, dias_destino[]}`                                                                       |
| GET / POST / PUT    | `/usuarios[/{id}]`            | Usuarios, rol y acceso                                                                                         |
| GET / PUT           | `/configuracion`              | Reglas generales                                                                                               |
| GET                 | `/respaldos`                  | Copias en TiDB y MongoDB, respaldo automático (último, próximo, archivos) e historial                          |
| GET                 | `/respaldos/descargar.sql`    | Archivo `.sql` de TiDB (estructura y datos) para guardarlo localmente. **503** si TiDB está caído              |
| POST                | `/respaldos`                  | Pide un respaldo manual dentro de los servicios. **202**; lo ejecuta el worker. **409** si ya hay uno en curso |

## Tiempo real

`wss://<host>/ws?token=<token>`. Mensajes del cliente:
`{"accion":"suscribir","canal":"sesion:12"}` / `desuscribir`.
Mensajes del servidor: `{canal, tipo, datos}` con `tipo` = `asistencia`,
`alerta`, `salud`, `lectura_registro`

# 8. Referencia de la API

Base: `/api`. JSON en ambos sentidos (salvo la subida de fotos, `multipart/form-data`,
y el CSV). Definición completa en `backend/app/Config/Routes.php`.

**Autenticación**

- Usuarios: `Authorization: Bearer <token>` (de `POST /auth/login`).
- Estaciones: `X-Station-Id` y `X-Station-Key`.

**Errores**: siempre `{ codigo, mensaje, reintentable, servicio, detalles? }`
(ver [04-tolerancia-a-fallos.md](04-tolerancia-a-fallos.md)).

Roles: A = administrador, P = prefecto, D = directivo, T = profesor.

## Públicas

| Método | Ruta              | Descripción                                                             |
| ------ | ----------------- | ----------------------------------------------------------------------- |
| GET    | `/health`         | Salud de servicios: `tidb`, `mongo`, `facial`, `tiempo_real`, `general` |
| POST   | `/auth/login`     | `{correo, contrasena}` → `{token, usuario}`. 429 tras varios intentos   |
| POST   | `/auth/recuperar` | `{correo}` → mensaje neutro (ver 3.5 para conectar correo)              |

## Estación (`X-Station-Id` / `X-Station-Key`)

| Método | Ruta                          | Descripción                                                                                                                                                                                       |
| ------ | ----------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| GET    | `/estacion/config`            | Sensor, salón, clases de hoy, `hora_servidor`                                                                                                                                                     |
| POST   | `/estacion/eventos`           | `{identificador_unico, uid` **o** `matricula, marca_tiempo, imagen_base64?, sensor_id?}` → `{resultado, estado, evidencia, mensaje, alumno, facial, evento_id}`. 200 o **202** si TiDB está caído |
| POST   | `/estacion/heartbeat`         | `{lector_nfc, camara, cola_pendiente, …}`                                                                                                                                                         |
| POST   | `/estacion/lectura-registro`  | `{uid}` desde el lector de prefectura (para vincular)                                                                                                                                             |
| GET    | `/estacion/ultimo-resultado`  | Último resultado recibido por esa estación (5 min). Lo usa el simulador de pantalla                                                                                                               |
| POST   | `/estacion/lectura-pendiente` | `{identificador_unico, uid, marca_tiempo, sensor_id?}`: con `ROSTRO_EN_SIMULADOR=1`, la tarjeta espera la foto del simulador (60 s)                                                               |
| GET    | `/estacion/lectura-pendiente` | La toma el simulador (y se borra). `?identificador=…`: la estación revisa si sigue sin tomar                                                                                                      |

`resultado`: `valida`, `retardo`, `duplicado`, `rechazada` (con `motivo_rechazo`), `reintentar`.

## Cualquier usuario autenticado

| Método | Ruta                                                         | Descripción                                                                                         |
| ------ | ------------------------------------------------------------ | --------------------------------------------------------------------------------------------------- |
| GET    | `/auth/yo`                                                   | Datos del token (no consulta la base)                                                               |
| POST   | `/auth/cambiar-contrasena`                                   | `{actual, nueva}` (mín. 12 caracteres)                                                              |
| GET    | `/sesiones/actual`                                           | Clase en curso (docente: la suya; otros roles: `?grupo_id=`)                                        |
| GET    | `/sesiones/hoy`                                              | Clases del día con conteos                                                                          |
| GET    | `/sesiones/historial?desde&hasta`                            | Clases anteriores (docente: sus grupos)                                                             |
| GET    | `/sesiones/{id}`                                             | Lista de la sesión con estado y evidencia por alumno                                                |
| GET    | `/asistencias/{id}`                                          | Detalle de un registro (evidencia de MongoDB si está disponible)                                    |
| GET    | `/alumnos/{id}/asistencias`                                  | Historial de un alumno                                                                              |
| GET    | `/reportes/resumen`                                          | Totales, por semana y por grupo/materia. Filtros: `desde, hasta, grupo_id, materia_id, profesor_id` |
| GET    | `/reportes/alumnos`                                          | Desglose por alumno con alerta bajo el umbral                                                       |
| GET    | `/reportes/exportar.csv`                                     | Mismos filtros, CSV                                                                                 |
| GET    | `/catalogos/{carreras\|periodos\|salones\|grupos\|materias}` | Catálogos                                                                                           |
| GET    | `/horarios?salon_id&dia`                                     | Bloques                                                                                             |
| GET    | `/profesores`, `/alumnos?q&estado&grupo_id`, `/alumnos/{id}` | Consultas                                                                                           |

## Registro manual (A, P, T)

| POST | `/asistencias` | `{sesion_id, alumno_id, estado, motivo}`. El motivo es obligatorio; un docente solo puede en sus clases. Queda en la bitácora con valor anterior y nuevo |
| ---- | -------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------- |

## Panel (A, P, D)

| Método | Ruta                                       | Descripción                                                            |
| ------ | ------------------------------------------ | ---------------------------------------------------------------------- |
| GET    | `/dashboard`                               | Indicadores del resumen                                                |
| GET    | `/sensores`, `/sensores/{id}/lecturas`     | Estado y telemetría (`telemetria_disponible: false` si MongoDB cae)    |
| GET    | `/tarjetas`                                | Tarjetas y su estado                                                   |
| GET    | `/auditoria?desde&hasta&accion&usuario_id` | Bitácora. Con MongoDB caído: 503 con `registros` pendientes del outbox |
| GET    | `/alertas?atendida=1`                      | Alertas (pendientes por defecto)                                       |

## Alumnos y tarjetas (A, P)

| Método     | Ruta                        | Descripción                                                          |
| ---------- | --------------------------- | -------------------------------------------------------------------- |
| POST / PUT | `/alumnos`, `/alumnos/{id}` | Alta/edición (con grupo y tarjeta opcional)                          |
| POST       | `/alumnos/{id}/foto`        | `multipart` campo `foto`: registra el rostro en CompreFace           |
| GET        | `/tarjetas/ultima-lectura`  | Último UID leído en el lector de registro                            |
| POST       | `/tarjetas/vincular`        | `{uid, alumno_id}`                                                   |
| POST       | `/tarjetas/{id}/bloquear`   | `{motivo}`                                                           |
| POST       | `/tarjetas/{id}/reemplazar` | `{uid_nuevo}`: bloquea la anterior y asigna la nueva al mismo alumno |
| POST       | `/alertas/{id}/atender`     | Marca la alerta como atendida                                        |

## Solo administración (A)

| Método              | Ruta                          | Descripción                                                                                                    |
| ------------------- | ----------------------------- | -------------------------------------------------------------------------------------------------------------- |
| GET                 | `/sistema/estado`             | Salud detallada, cortacircuitos, outbox, pendientes, última vuelta del worker                                  |
| POST / PUT / DELETE | `/catalogos/{entidad}[/{id}]` | CRUD de catálogos (409 si está en uso)                                                                         |
| POST / PUT          | `/profesores[/{id}]`          | Alta (devuelve `contrasena_temporal`) / edición / activar                                                      |
| POST / PUT          | `/sensores[/{id}]`            | Alta (devuelve `llave_estacion`) / configuración                                                               |
| GET                 | `/sensores/{id}/llave`        | Vuelve a mostrar la llave de la estación (queda en la bitácora)                                                |
| POST / PUT / DELETE | `/horarios[/{id}]`            | Bloques con validación de cruces (409)                                                                         |
| POST                | `/horarios/copiar`            | `{salon_id, dia_origen, dias_destino[]}`                                                                       |
| GET / POST / PUT    | `/usuarios[/{id}]`            | Usuarios, rol y acceso                                                                                         |
| GET / PUT           | `/configuracion`              | Reglas generales                                                                                               |
| GET                 | `/respaldos`                  | Copias en TiDB y MongoDB, respaldo automático (último, próximo, archivos) e historial                          |
| GET                 | `/respaldos/descargar.sql`    | Archivo `.sql` de TiDB (estructura y datos) para guardarlo localmente. **503** si TiDB está caído              |
| POST                | `/respaldos`                  | Pide un respaldo manual dentro de los servicios. **202**; lo ejecuta el worker. **409** si ya hay uno en curso |

## Tiempo real

`wss://<host>/ws?token=<token>`. Mensajes del cliente:
`{"accion":"suscribir","canal":"sesion:12"}` / `desuscribir`.
Mensajes del servidor: `{canal, tipo, datos}` con `tipo` = `asistencia`,
`alerta`, `salud`, `lectura_registro`.
