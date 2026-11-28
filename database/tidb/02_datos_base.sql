-- =====================================================================
--  02 · Datos base de TiDB (roles, configuración, inventario de bases)
--  Ejecútalo después de 01_esquema.sql. Se puede repetir sin problema.
--  Copia de backend/app/Database/schema/tidb_datos_base.sql
-- =====================================================================
USE asistencias;

INSERT IGNORE INTO rol (nombre) VALUES ('administrador'), ('prefecto'), ('directivo'), ('profesor');

INSERT IGNORE INTO configuracion (clave, valor) VALUES
  ('institucion_nombre', 'Institución educativa'),
  ('tolerancia_minutos', '10'),
  ('umbral_alerta_asistencia', '80'),
  ('zona_horaria', 'America/Mexico_City'),
  ('cierre_marca_falta', '1');

INSERT IGNORE INTO base_datos (nombre, proveedor, estado_salud, intervalo_monitoreo) VALUES
  ('TiDB Cloud', 'PingCAP', 'ok', '10s'),
  ('MongoDB Atlas', 'MongoDB Inc.', 'ok', '10s');
