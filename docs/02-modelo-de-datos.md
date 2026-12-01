# 2. Modelo de datos

El esquema de TiDB sigue el diagrama E-R **“Sistema de asistencias revisado”**.
Las columnas marcadas como **[ext]** no están en el diagrama; se agregaron
porque las pantallas de Figma o las reglas de negocio las necesitan. Todas son
opcionales (aceptan `NULL` o tienen valor por defecto), así que el esquema
sigue siendo compatible con el diagrama.

Archivo fuente: `backend/app/Database/schema/tidb_schema.sql`
(se aplica con `php spark migrate`; lo hace solo `app:inicializar` al arrancar).
Los datos base (roles y configuración) están en `tidb_datos_base.sql`.
Copias listas para ejecutar a mano: `database/` en la raíz del proyecto.

## 2.1 TiDB (relacional)

### Personas y acceso

| Tabla          | Para qué                                         | Notas                                                                                            |
| -------------- | ------------------------------------------------ | ------------------------------------------------------------------------------------------------ |
| `rol`          | administrador, prefecto, directivo, profesor     |                                                                                                  |
| `usuario`      | Cuentas de acceso. `nombre_usuario` es el correo | [ext] `nombre_mostrar`. `permisos`: lista opcional separada por comas para ajustes finos futuros |
| `profesor`     | Datos del docente, 1:1 con `usuario`             | [ext] `numero_empleado`                                                                          |
| `alumno`       | Alumnos; `matricula` única                       | [ext] `correo`. La matrícula es también el **sujeto** en CompreFace                              |
| `alumno_grupo` | Inscripción alumno ↔ grupo (N:M)                 |                                                                                                  |

### Estructura académica

| Tabla                          | Para qué                                                         | Notas                                                                                                                                                             |
| ------------------------------ | ---------------------------------------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `carrera`, `periodo_academico` | Catálogos                                                        | [ext] `periodo_academico.activo`: un solo periodo vigente                                                                                                         |
| `salon`                        | Espacios físicos                                                 | [ext] `capacidad`                                                                                                                                                 |
| `grupo`                        | Grupo de un periodo                                              | [ext] `salon_base_id`, `turno`                                                                                                                                    |
| `materia`                      | Materias                                                         | [ext] `clave`, `horas_semanales`, `profesor_id` (titular), `activo`                                                                                               |
| `horario`                      | Bloque semanal: materia + grupo + profesor + salón + día + horas | `dia` en minúsculas sin acento (`lunes`…`domingo`). `tolerancia_minutos` por bloque. Vigencia por fechas. El controlador impide cruces de salón, profesor y grupo |
| `sesion`                       | Una clase concreta (horario + fecha)                             | Única por `(horario_id, fecha)`. [ext] `cerrada`: ya se generaron las faltas                                                                                      |

### Dispositivos y credenciales

| Tabla             | Para qué                                                               | Notas                                                                                                                   |
| ----------------- | ---------------------------------------------------------------------- | ----------------------------------------------------------------------------------------------------------------------- |
| `sensor`          | Lector de un salón (`tipo = aula`) o de prefectura (`tipo = registro`) | `identificador_dispositivo` único (`NFC-OFI-01`). [ext] `nombre`, `tolerancia_minutos` (prioridad sobre la del horario) |
| `tarjeta_nfc`     | Tarjetas                                                               | `uid` único con formato `04:A1:B2:C3`. `alumno_id NULL` = tarjeta sin asignar. [ext] `activa`, `motivo_bloqueo`         |
| `registro_facial` | Rostro registrado de un alumno en CompreFace                           | `referencia_plantilla` = id de la imagen en CompreFace                                                                  |

### Asistencia

`asistencia` es la tabla central:

| Columna                                                         | Significado                                                                                                                                                       |
| --------------------------------------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `alumno_id`, `sesion_id`                                        | **Llave única**: un registro por alumno y clase. Es la garantía final de idempotencia                                                                             |
| `evento_id`                                                     | Id (24 hex) del evento en MongoDB. Se calcula de forma determinista a partir del `identificador_unico` de la lectura, así que se conoce aunque MongoDB esté caído |
| `estado`                                                        | `presente`, `retardo`, `falta`, `justificada`                                                                                                                     |
| `evidencia`                                                     | `nfc_facial`, `nfc_pendiente_facial`, `manual`, `cierre_automatico`                                                                                               |
| `registro_manual`, `registrado_por_usuario_id`, `motivo_manual` | Registro manual: quién, por qué (obligatorio)                                                                                                                     |
| `verificado_nfc`, `verificado_facial`                           | Qué se comprobó                                                                                                                                                   |
| `fecha_hora_registro`, `fecha_hora_modificacion`                | Hora **original** de la lectura (no la de llegada al servidor)                                                                                                    |

`cierre_automatico`: al terminar el bloque, el worker crea una falta para cada
alumno sin registro. Si después llega (por la cola de la estación) una lectura
válida capturada durante la clase, esa falta se **corrige** automáticamente.

### Resiliencia y operación

| Tabla                                           | Para qué                                                                                                                                                                                                                   |
| ----------------------------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `outbox_eventos`                                | Escenario A: documentos que debían ir a MongoDB. `orden_procesamiento` (microsegundos) conserva el orden; `(tipo, identificador_unico)` único evita duplicados; `estado` pendiente → enviado / error. [ext] `ultimo_error` |
| `base_datos`                                    | Inventario de bases; el worker actualiza `estado_salud`                                                                                                                                                                    |
| `respaldo`, `exportacion_datos`, `prueba_fallo` | Plan de respaldos, exportaciones y pruebas de fallo del documento de diseño (se llenan con el seeder como referencia)                                                                                                      |
| `configuracion`                                 | [ext] Clave/valor de la pantalla Configuración: `institucion_nombre`, `tolerancia_minutos`, `umbral_alerta_asistencia`, `zona_horaria`, `cierre_marca_falta`                                                               |

## 2.2 MongoDB (documentos)

Constantes en `App\Libraries\Data\Mongo`. Los índices se crean con
`php spark mongo:indices` (también en `app:inicializar`).

| Colección             | Contenido                                                                                                                                                                                               | Índices                                                                                            |
| --------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | -------------------------------------------------------------------------------------------------- |
| `evento_lectura_nfc`  | Cada lectura: `uid_tarjeta`, `dispositivo`, `sensor_id`, `marca_tiempo` original, `estado_consolidacion` (`consolidado`, `rechazado`, `pendiente_consolidar`), resultado y, si quedó pendiente, la foto | `identificador_unico` (único), `estado_consolidacion + marca_tiempo`, `uid_tarjeta + marca_tiempo` |
| `verificacion_facial` | Resultado de CompreFace por evento: sujeto, similitud, resultado. Guarda la foto cuando hay que revisarla después (servicio caído, sin registro facial, no coincide)                                    | `evento_id` (único)                                                                                |
| `bitacora_auditoria`  | Quién hizo qué: `usuario_id`, `usuario_nombre`, `accion`, `entidad_afectada`, `detalle`, `motivo`, `valor_anterior`, `valor_nuevo`, `marca_tiempo`                                                      | `marca_tiempo`, `identificador_unico` (único, disperso)                                            |
| `telemetria_sensor`   | Latidos de estaciones: lector, cámara, cola pendiente                                                                                                                                                   | `sensor_id + marca_tiempo`                                                                         |
| `alerta`              | `tarjeta_no_asignada`, `tarjeta_bloqueada`, `suplantacion`; `atendida`                                                                                                                                  | `atendida + marca_tiempo`, `identificador_unico`                                                   |

Todos los documentos llevan `identificador_unico`. El `_id` de los eventos de
lectura es el mismo `evento_id` de TiDB, así que reenviar desde el outbox o
desde la estación nunca crea duplicados (se usa _upsert_).

## 2.3 Cambiar el modelo

1. Crea una migración nueva en `backend/app/Database/Migrations/`
   (`php spark make:migration NombreDelCambio`) con el `ALTER TABLE`.
   No edites la migración inicial si ya hay datos en producción.
2. Actualiza `tidb_schema.sql` para que una instalación nueva quede igual.
3. Si el campo se edita desde un catálogo genérico, agrégalo a
   `CatalogoController::ENTIDADES` (reglas de validación).
4. TiDB admite `ALTER TABLE … ADD COLUMN` en línea, sin bloquear la tabla.
