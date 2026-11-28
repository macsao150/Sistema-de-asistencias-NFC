-- =====================================================================
--  03 · Primer usuario administrador (opcional)
--
--  Forma recomendada, desde el servidor (genera una contraseña temporal):
--    docker compose exec backend php spark usuario:admin admin@mi-escuela.edu.mx "Administración"
--
--  Si prefieres SQL:
--   1. Genera el hash de la contraseña (bcrypt, compatible con PHP):
--        docker compose exec backend php -r "echo password_hash('TuContraseñaSegura', PASSWORD_DEFAULT), PHP_EOL;"
--      o en cualquier equipo con Python:  python3 -c "import bcrypt;print(bcrypt.hashpw(b'TuContraseñaSegura', bcrypt.gensalt()).decode())"
--   2. Reemplaza los dos valores marcados con <...> y ejecuta.
-- =====================================================================
USE asistencias;

INSERT INTO usuario (nombre_usuario, nombre_mostrar, contrasena_hash, activo, rol_id)
SELECT '<admin@mi-escuela.edu.mx>', 'Administración', '<hash-bcrypt>', TRUE, rol_id
FROM rol WHERE nombre = 'administrador';

-- Para los demás usuarios usa el panel: Usuarios y permisos › Invitar usuario.
