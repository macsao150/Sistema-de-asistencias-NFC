-- =====================================================================
--  Datos base indispensables (se pueden ejecutar varias veces).
--  Sin los roles no se puede crear ningún usuario.
--  Se aplica con la migración 2026-11-27-000002_DatosBase.
-- =====================================================================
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
