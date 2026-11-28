-- =====================================================================
--  01 · Esquema de TiDB (TiDB Cloud / MySQL 8)
--  Ejecútalo en la consola SQL de TiDB Cloud (SQL Editor) o con:
--    mysql --comments -h <host> -P 4000 -u <usuario> -p --ssl-mode=VERIFY_IDENTITY \
--          --ssl-ca=/etc/ssl/certs/ca-certificates.crt < 01_esquema.sql
--  Es idempotente (CREATE ... IF NOT EXISTS).
--
--  NOTA: el backend aplica este mismo esquema solo al arrancar
--  (php spark app:inicializar). Este archivo es una copia de
--  backend/app/Database/schema/tidb_schema.sql; si cambias uno, cambia el otro.
-- =====================================================================

CREATE DATABASE IF NOT EXISTS asistencias CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE asistencias;
CREATE TABLE IF NOT EXISTS rol (
  rol_id      INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  nombre      VARCHAR(50) NOT NULL,
  UNIQUE KEY uq_rol_nombre (nombre)
);

CREATE TABLE IF NOT EXISTS usuario (
  usuario_id      INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  nombre_usuario  VARCHAR(100) NOT NULL,             -- correo institucional
  nombre_mostrar  VARCHAR(150) NULL,                 -- [ext] nombre visible en la UI
  contrasena_hash VARCHAR(255) NOT NULL,
  permisos        VARCHAR(255) NULL,                 -- lista separada por comas, opcional
  activo          BOOLEAN NOT NULL DEFAULT TRUE,
  rol_id          INT NOT NULL,
  UNIQUE KEY uq_usuario_nombre (nombre_usuario),
  CONSTRAINT fk_usuario_rol FOREIGN KEY (rol_id) REFERENCES rol (rol_id)
);

CREATE TABLE IF NOT EXISTS profesor (
  profesor_id     INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  usuario_id      INT NOT NULL,
  nombre          VARCHAR(150) NOT NULL,
  datos_generales VARCHAR(255) NULL,
  numero_empleado VARCHAR(30) NULL,                  -- [ext]
  UNIQUE KEY uq_profesor_usuario (usuario_id),
  CONSTRAINT fk_profesor_usuario FOREIGN KEY (usuario_id) REFERENCES usuario (usuario_id)
);

CREATE TABLE IF NOT EXISTS carrera (
  carrera_id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  nombre     VARCHAR(120) NOT NULL
);

CREATE TABLE IF NOT EXISTS periodo_academico (
  periodo_id   INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  nombre       VARCHAR(80) NOT NULL,
  fecha_inicio DATE NOT NULL,
  fecha_fin    DATE NOT NULL,
  activo       BOOLEAN NOT NULL DEFAULT FALSE        -- [ext] periodo vigente
);

CREATE TABLE IF NOT EXISTS salon (
  salon_id  INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  nombre    VARCHAR(80) NOT NULL,
  ubicacion VARCHAR(150) NULL,
  capacidad INT NULL                                 -- [ext]
);

CREATE TABLE IF NOT EXISTS grupo (
  grupo_id      INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  nombre        VARCHAR(80) NOT NULL,
  carrera_id    INT NOT NULL,
  periodo_id    INT NOT NULL,
  salon_base_id INT NULL,                            -- [ext]
  turno         VARCHAR(20) NULL,                    -- [ext] Matutino / Vespertino
  CONSTRAINT fk_grupo_carrera FOREIGN KEY (carrera_id) REFERENCES carrera (carrera_id),
  CONSTRAINT fk_grupo_periodo FOREIGN KEY (periodo_id) REFERENCES periodo_academico (periodo_id),
  CONSTRAINT fk_grupo_salon   FOREIGN KEY (salon_base_id) REFERENCES salon (salon_id)
);

CREATE TABLE IF NOT EXISTS alumno (
  alumno_id  INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  matricula  VARCHAR(30) NOT NULL,
  nombre     VARCHAR(150) NOT NULL,
  carrera_id INT NOT NULL,
  activo     BOOLEAN NOT NULL DEFAULT TRUE,
  correo     VARCHAR(150) NULL,                      -- [ext]
  UNIQUE KEY uq_alumno_matricula (matricula),
  CONSTRAINT fk_alumno_carrera FOREIGN KEY (carrera_id) REFERENCES carrera (carrera_id)
);

CREATE TABLE IF NOT EXISTS alumno_grupo (
  alumno_id INT NOT NULL,
  grupo_id  INT NOT NULL,
  PRIMARY KEY (alumno_id, grupo_id),
  CONSTRAINT fk_ag_alumno FOREIGN KEY (alumno_id) REFERENCES alumno (alumno_id),
  CONSTRAINT fk_ag_grupo  FOREIGN KEY (grupo_id)  REFERENCES grupo (grupo_id)
);

CREATE TABLE IF NOT EXISTS materia (
  materia_id      INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  nombre          VARCHAR(120) NOT NULL,
  clave           VARCHAR(20) NULL,                  -- [ext] MAT-001
  horas_semanales INT NULL,                          -- [ext]
  profesor_id     INT NULL,                          -- [ext] profesor responsable
  activo          BOOLEAN NOT NULL DEFAULT TRUE,     -- [ext]
  CONSTRAINT fk_materia_profesor FOREIGN KEY (profesor_id) REFERENCES profesor (profesor_id)
);

CREATE TABLE IF NOT EXISTS sensor (
  sensor_id                 INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  salon_id                  INT NOT NULL,
  tipo                      VARCHAR(20) NOT NULL,    -- aula | registro
  identificador_dispositivo VARCHAR(100) NOT NULL,   -- NFC-OFI-01
  activo                    BOOLEAN NOT NULL DEFAULT TRUE,
  nombre                    VARCHAR(100) NULL,       -- [ext]
  tolerancia_minutos        INT NULL,                -- [ext] sobrescribe la del horario
  UNIQUE KEY uq_sensor_disp (identificador_dispositivo),
  CONSTRAINT fk_sensor_salon FOREIGN KEY (salon_id) REFERENCES salon (salon_id)
);

CREATE TABLE IF NOT EXISTS horario (
  horario_id            INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  materia_id            INT NOT NULL,
  grupo_id              INT NOT NULL,
  profesor_id           INT NOT NULL,
  salon_id              INT NOT NULL,
  dia                   VARCHAR(15) NOT NULL,        -- lunes..domingo (minúsculas, sin acento)
  hora_inicio           TIME NOT NULL,
  hora_fin              TIME NOT NULL,
  tolerancia_minutos    INT NOT NULL DEFAULT 10,
  fecha_inicio_vigencia DATE NOT NULL,
  fecha_fin_vigencia    DATE NULL,
  KEY ix_horario_salon_dia (salon_id, dia),
  CONSTRAINT fk_horario_materia  FOREIGN KEY (materia_id)  REFERENCES materia (materia_id),
  CONSTRAINT fk_horario_grupo    FOREIGN KEY (grupo_id)    REFERENCES grupo (grupo_id),
  CONSTRAINT fk_horario_profesor FOREIGN KEY (profesor_id) REFERENCES profesor (profesor_id),
  CONSTRAINT fk_horario_salon    FOREIGN KEY (salon_id)    REFERENCES salon (salon_id)
);

CREATE TABLE IF NOT EXISTS sesion (
  sesion_id  INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  horario_id INT NOT NULL,
  fecha      DATE NOT NULL,
  cerrada    BOOLEAN NOT NULL DEFAULT FALSE,         -- [ext] ya se generaron las faltas
  UNIQUE KEY uq_sesion_horario_fecha (horario_id, fecha),
  CONSTRAINT fk_sesion_horario FOREIGN KEY (horario_id) REFERENCES horario (horario_id)
);

CREATE TABLE IF NOT EXISTS tarjeta_nfc (
  tarjeta_id       INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  uid              VARCHAR(100) NOT NULL,
  alumno_id        INT NULL,                         -- NULL = tarjeta sin asignar
  fecha_asociacion DATE NOT NULL,
  activa           BOOLEAN NOT NULL DEFAULT TRUE,    -- [ext] bloqueo de credencial
  motivo_bloqueo   VARCHAR(255) NULL,                -- [ext]
  UNIQUE KEY uq_tarjeta_uid (uid),
  KEY ix_tarjeta_alumno (alumno_id),
  CONSTRAINT fk_tarjeta_alumno FOREIGN KEY (alumno_id) REFERENCES alumno (alumno_id)
);

CREATE TABLE IF NOT EXISTS registro_facial (
  registro_facial_id   INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  alumno_id            INT NOT NULL,
  referencia_plantilla VARCHAR(255) NOT NULL,        -- sujeto/imagen en CompreFace
  modelo               VARCHAR(100) NOT NULL,
  activo               BOOLEAN NOT NULL DEFAULT TRUE,
  fecha_registro       TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY ix_rf_alumno (alumno_id),
  CONSTRAINT fk_rf_alumno FOREIGN KEY (alumno_id) REFERENCES alumno (alumno_id)
);

CREATE TABLE IF NOT EXISTS asistencia (
  asistencia_id             INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  alumno_id                 INT NOT NULL,
  sesion_id                 INT NOT NULL,
  evento_id                 VARCHAR(24) NULL,        -- ObjectId del evento en MongoDB
  registrado_por_usuario_id INT NULL,                -- solo en registros manuales
  estado                    VARCHAR(20) NOT NULL,    -- presente | retardo | falta | justificada
  registro_manual           BOOLEAN NOT NULL DEFAULT FALSE,
  verificado_nfc            BOOLEAN NOT NULL DEFAULT FALSE,
  verificado_facial         BOOLEAN NOT NULL DEFAULT FALSE,
  evidencia                 VARCHAR(30) NULL,        -- nfc_facial | nfc_pendiente_facial | manual | cierre_automatico
  motivo_manual             VARCHAR(255) NULL,
  fecha_hora_registro       TIMESTAMP NOT NULL,
  fecha_hora_modificacion   TIMESTAMP NULL,
  UNIQUE KEY uq_asistencia_alumno_sesion (alumno_id, sesion_id),   -- idempotencia
  KEY ix_asistencia_sesion (sesion_id),
  CONSTRAINT fk_asis_alumno  FOREIGN KEY (alumno_id) REFERENCES alumno (alumno_id),
  CONSTRAINT fk_asis_sesion  FOREIGN KEY (sesion_id) REFERENCES sesion (sesion_id),
  CONSTRAINT fk_asis_usuario FOREIGN KEY (registrado_por_usuario_id) REFERENCES usuario (usuario_id)
);

-- Cola de respaldo cuando MongoDB no está disponible (Escenario A).
CREATE TABLE IF NOT EXISTS outbox_eventos (
  outbox_id           INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  asistencia_id       INT NULL,
  tipo                VARCHAR(30) NOT NULL,          -- evento_lectura | verificacion | bitacora | alerta | telemetria
  payload             JSON NOT NULL,
  estado              VARCHAR(30) NOT NULL DEFAULT 'pendiente',   -- pendiente | enviado | error
  intentos            INT NOT NULL DEFAULT 0,
  orden_procesamiento BIGINT NOT NULL,               -- microsegundos epoch: orden cronológico
  identificador_unico VARCHAR(100) NOT NULL,
  fecha_creacion      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  ultimo_error        VARCHAR(255) NULL,             -- [ext]
  UNIQUE KEY uq_outbox_ident (tipo, identificador_unico),
  KEY ix_outbox_estado (estado, orden_procesamiento),
  CONSTRAINT fk_outbox_asistencia FOREIGN KEY (asistencia_id) REFERENCES asistencia (asistencia_id)
);

-- ---------- Catálogo operativo de bases de datos, respaldos y pruebas ----------
CREATE TABLE IF NOT EXISTS base_datos (
  base_datos_id       INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  nombre              VARCHAR(80) NOT NULL,
  proveedor           VARCHAR(80) NULL,
  estado_salud        VARCHAR(20) NULL,              -- ok | caido (lo actualiza el worker)
  intervalo_monitoreo VARCHAR(20) NULL,
  UNIQUE KEY uq_bd_nombre (nombre)
);

CREATE TABLE IF NOT EXISTS respaldo (
  respaldo_id          INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  base_datos_id        INT NOT NULL,
  mecanismo            VARCHAR(100) NOT NULL,
  frecuencia           VARCHAR(50) NULL,
  retencion            VARCHAR(100) NULL,
  punto_en_tiempo      BOOLEAN NULL,
  manual_previo_cambio BOOLEAN NULL,
  CONSTRAINT fk_respaldo_bd FOREIGN KEY (base_datos_id) REFERENCES base_datos (base_datos_id)
);

CREATE TABLE IF NOT EXISTS exportacion_datos (
  exportacion_id          INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  base_datos_id           INT NOT NULL,
  herramienta             VARCHAR(100) NOT NULL,
  formato                 VARCHAR(50) NULL,
  frecuencia              VARCHAR(80) NULL,
  validacion_restauracion VARCHAR(255) NULL,
  CONSTRAINT fk_export_bd FOREIGN KEY (base_datos_id) REFERENCES base_datos (base_datos_id)
);

CREATE TABLE IF NOT EXISTS prueba_fallo (
  prueba_id          INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  base_datos_id      INT NULL,
  escenario          VARCHAR(100) NOT NULL,
  simulacion         VARCHAR(255) NULL,
  resultado_esperado VARCHAR(255) NULL,
  criterio_exito     VARCHAR(255) NULL,
  CONSTRAINT fk_prueba_bd FOREIGN KEY (base_datos_id) REFERENCES base_datos (base_datos_id)
);

-- [ext] Configuración general (pantalla 20 de Figma).
CREATE TABLE IF NOT EXISTS configuracion (
  clave VARCHAR(80) NOT NULL PRIMARY KEY,
  valor VARCHAR(500) NULL
);
