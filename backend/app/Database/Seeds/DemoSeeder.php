<?php

namespace App\Database\Seeds;

use CodeIgniter\Database\Seeder;

/**
 * Datos de demostración tomados del diseño de Figma (Programación 7-1,
 * Daniel Cuellar, salón de Ofimática, sensor NFC-OFI-01, etc.).
 *
 *   php spark db:seed DemoSeeder
 *
 * Usuarios creados (contraseña = DEMO_PASSWORD, por defecto "Asistencia2026!"):
 *   admin@institucion.edu.mx        administrador
 *   prefectura@institucion.edu.mx   prefecto
 *   direccion@institucion.edu.mx    directivo
 *   daniel.cuellar@institucion.edu.mx, gloria@..., maria.lopez@..., luis.torres@..., ana.garcia@...   profesores
 */
class DemoSeeder extends Seeder
{
    public function run()
    {
        $db   = $this->db;
        $hash = password_hash((string) (env('DEMO_PASSWORD') ?: 'Asistencia2026!'), PASSWORD_DEFAULT);
        $db->transStart();

        foreach (['administrador', 'prefecto', 'directivo', 'profesor'] as $r) {
            $db->table('rol')->ignore(true)->insert(['nombre' => $r]);   // ya pueden existir (migración DatosBase)
        }
        $rol = array_column($db->table('rol')->get()->getResultArray(), 'rol_id', 'nombre');

        $usuario = function (string $correo, string $nombre, string $r) use ($db, $hash, $rol): int {
            $db->table('usuario')->insert(['nombre_usuario' => $correo, 'nombre_mostrar' => $nombre, 'contrasena_hash' => $hash, 'activo' => 1, 'rol_id' => $rol[$r]]);

            return (int) $db->insertID();
        };
        $usuario('admin@institucion.edu.mx', 'Administración', 'administrador');
        $usuario('prefectura@institucion.edu.mx', 'Prefectura', 'prefecto');
        $usuario('direccion@institucion.edu.mx', 'Dirección', 'directivo');

        $prof = [];
        foreach ([
            ['daniel.cuellar', 'Daniel Cuellar', 'DOC-001'], ['gloria', 'Gloria', 'DOC-002'], ['maria.lopez', 'María López', 'DOC-003'],
            ['luis.torres', 'Luis Torres', 'DOC-004'], ['ana.garcia', 'Ana García', 'DOC-005'],
        ] as [$c, $n, $num]) {
            $uid = $usuario("{$c}@institucion.edu.mx", $n, 'profesor');
            $db->table('profesor')->insert(['usuario_id' => $uid, 'nombre' => $n, 'numero_empleado' => $num]);
            $prof[$n] = (int) $db->insertID();
        }

        $db->table('carrera')->insert(['nombre' => 'Ingeniería en Desarrollo de Software']);
        $carrera = (int) $db->insertID();
        $db->table('periodo_academico')->insert(['nombre' => 'Septiembre–diciembre 2026', 'fecha_inicio' => '2026-09-01', 'fecha_fin' => '2026-12-18', 'activo' => 1]);
        $periodo = (int) $db->insertID();

        $salon = [];
        foreach ([['Ofimática', 30, 'Edificio A'], ['Laboratorio 2', 32, 'Edificio B'], ['Aula 103', 30, 'Edificio A'],
            ['Aula 201', 30, 'Edificio C'], ['Biblioteca', 60, 'Edificio central'], ['Prefectura', null, 'Edificio central']] as [$n, $cap, $u]) {
            $db->table('salon')->insert(['nombre' => $n, 'capacidad' => $cap, 'ubicacion' => $u]);
            $salon[$n] = (int) $db->insertID();
        }

        foreach ([['NFC-OFI-01', 'Ofimática', 'aula', 'Sensor de Ofimática'], ['NFC-LAB-02', 'Laboratorio 2', 'aula', 'Sensor de Laboratorio 2'],
            ['NFC-A103-03', 'Aula 103', 'aula', 'Sensor de Aula 103'], ['NFC-A201-04', 'Aula 201', 'aula', 'Sensor de Aula 201'],
            ['NFC-BIB-05', 'Biblioteca', 'aula', 'Sensor de Biblioteca'], ['NFC-REG-01', 'Prefectura', 'registro', 'Lector de registro']] as [$id, $s, $t, $n]) {
            $db->table('sensor')->insert(['identificador_dispositivo' => $id, 'salon_id' => $salon[$s], 'tipo' => $t, 'activo' => 1, 'nombre' => $n]);
        }

        $grupo = [];
        foreach ([['7-1', 'Ofimática', 'Matutino'], ['7-2', 'Laboratorio 2', 'Matutino'], ['7-3', 'Aula 103', 'Matutino'], ['8-1', 'Aula 201', 'Vespertino']] as [$g, $s, $t]) {
            $db->table('grupo')->insert(['nombre' => $g, 'carrera_id' => $carrera, 'periodo_id' => $periodo, 'salon_base_id' => $salon[$s], 'turno' => $t]);
            $grupo[$g] = (int) $db->insertID();
        }

        $mat = [];
        foreach ([['MAT-001', 'Programación', 'Daniel Cuellar', 12], ['MAT-002', 'Redes', 'Gloria', 8], ['MAT-003', 'Matemáticas', 'María López', 6],
            ['MAT-004', 'Bases de datos', 'Luis Torres', 8], ['MAT-005', 'Inglés', 'Ana García', 4]] as [$c, $n, $p, $h]) {
            $db->table('materia')->insert(['clave' => $c, 'nombre' => $n, 'profesor_id' => $prof[$p], 'horas_semanales' => $h, 'activo' => 1]);
            $mat[$n] = (int) $db->insertID();
        }

        // Horarios (lunes a viernes). Bloques continuos por clase.
        $bloques = [
            ['Ofimática', '7-1', 'Programación', 'Daniel Cuellar', '07:00', '09:30'],
            ['Ofimática', '7-1', 'Redes', 'Gloria', '09:30', '11:10'],
            ['Laboratorio 2', '7-2', 'Bases de datos', 'Luis Torres', '07:00', '09:30'],
            ['Laboratorio 2', '7-2', 'Programación', 'Daniel Cuellar', '10:20', '12:00'],
            ['Aula 103', '7-3', 'Redes', 'Gloria', '07:00', '09:30'],
            ['Aula 103', '7-3', 'Matemáticas', 'María López', '09:30', '11:10'],
            ['Aula 201', '8-1', 'Inglés', 'Ana García', '14:00', '16:30'],
        ];
        foreach (['lunes', 'martes', 'miercoles', 'jueves', 'viernes'] as $dia) {
            foreach ($bloques as [$s, $g, $m, $p, $ini, $fin]) {
                if ($dia === 'viernes' && $m === 'Redes' && $g === '7-1') {
                    [$m, $p] = ['Inglés', 'Ana García'];
                }
                $db->table('horario')->insert([
                    'materia_id' => $mat[$m], 'grupo_id' => $grupo[$g], 'profesor_id' => $prof[$p], 'salon_id' => $salon[$s],
                    'dia' => $dia, 'hora_inicio' => "{$ini}:00", 'hora_fin' => "{$fin}:00", 'tolerancia_minutos' => 10,
                    'fecha_inicio_vigencia' => '2026-09-01', 'fecha_fin_vigencia' => '2026-12-18',
                ]);
            }
        }

        // Alumnos del diseño + alumnos generados hasta 30 por grupo.
        $figma = [
            ['20240303', 'Santiago H.', '04:A1:B2:C3'], ['20245603', 'Briseida F.', '04:B2:C3:D4'], ['20287546', 'Suri Romo', '04:C3:D4:E5'],
            ['20248912', 'Valeria G.', '04:D4:E5:F6'], ['20278732', 'Asher M.', null], ['20240118', 'Ramón C.', '04:E5:F6:A7'],
        ];
        $nombres   = ['Ana', 'Luis', 'Carla', 'Jorge', 'Elena', 'Mateo', 'Sofía', 'Diego', 'Lucía', 'Pablo', 'Regina', 'Emilio', 'Paula', 'Andrés', 'Camila'];
        $apellidos = ['Martínez', 'Hernández', 'Gómez', 'Ruiz', 'Navarro', 'Flores', 'Ramos', 'Vega', 'Castro', 'Ortiz', 'Silva', 'Mendoza'];
        $n = 0;
        foreach ($grupo as $g => $gid) {
            $lista = $g === '7-1' ? $figma : [];
            while (count($lista) < ($g === '8-1' ? 20 : 30)) {
                $n++;
                $lista[] = [sprintf('2025%04d', $n), $nombres[$n % count($nombres)] . ' ' . $apellidos[($n * 7) % count($apellidos)], sprintf('04:%02X:%02X:%02X', 0x10 + intdiv($n, 256), $n % 256, ($n * 37) % 256)];
            }
            foreach ($lista as [$matr, $nom, $uidTarjeta]) {
                $db->table('alumno')->insert(['matricula' => $matr, 'nombre' => $nom, 'carrera_id' => $carrera, 'activo' => 1,
                    'correo' => strtolower(preg_replace('/[^a-z]/i', '', iconv('UTF-8', 'ASCII//TRANSLIT', $nom))) . '.' . $matr . '@alumnos.institucion.edu.mx']);
                $aid = (int) $db->insertID();
                $db->table('alumno_grupo')->insert(['alumno_id' => $aid, 'grupo_id' => $gid]);
                if ($uidTarjeta) {
                    $db->table('tarjeta_nfc')->insert(['uid' => $uidTarjeta, 'alumno_id' => $aid, 'fecha_asociacion' => '2026-09-01', 'activa' => 1]);
                }
            }
        }
        // Tarjeta bloqueada sin asignar (pantalla 09).
        $db->table('tarjeta_nfc')->insert(['uid' => '04:F0:A1:B2', 'alumno_id' => null, 'fecha_asociacion' => '2026-09-01', 'activa' => 0, 'motivo_bloqueo' => 'Reportada como extraviada']);

        foreach (['institucion_nombre' => 'Institución educativa', 'tolerancia_minutos' => '10', 'umbral_alerta_asistencia' => '80',
            'zona_horaria' => 'America/Mexico_City', 'cierre_marca_falta' => '1'] as $k => $v) {
            $db->table('configuracion')->replace(['clave' => $k, 'valor' => $v]);
        }

        // Catálogo operativo de bases de datos, respaldos y plan de pruebas (sección 7 y 8 del documento).
        $db->table('base_datos')->ignore(true)->insert(['nombre' => 'TiDB Cloud', 'proveedor' => 'PingCAP', 'estado_salud' => 'ok', 'intervalo_monitoreo' => '10s']);
        $db->table('base_datos')->ignore(true)->insert(['nombre' => 'MongoDB Atlas', 'proveedor' => 'MongoDB Inc.', 'estado_salud' => 'ok', 'intervalo_monitoreo' => '10s']);
        $ids   = array_column($db->table('base_datos')->get()->getResultArray(), 'base_datos_id', 'nombre');
        $tidb  = (int) $ids['TiDB Cloud'];
        $mongo = (int) $ids['MongoDB Atlas'];
        $db->table('respaldo')->insertBatch([
            ['base_datos_id' => $tidb, 'mecanismo' => 'Respaldo automático administrado por TiDB Cloud', 'frecuencia' => 'Diario 02:00-04:00', 'retencion' => 'Mínimo 14 días', 'punto_en_tiempo' => 1, 'manual_previo_cambio' => 1],
            ['base_datos_id' => $mongo, 'mecanismo' => 'Cloud Backup con snapshots programados', 'frecuencia' => 'Diario', 'retencion' => '7 diarios, 4 semanales y 3 mensuales', 'punto_en_tiempo' => 1, 'manual_previo_cambio' => 0],
        ]);
        $db->table('exportacion_datos')->insertBatch([
            ['base_datos_id' => $tidb, 'herramienta' => 'Dumpling / mysqldump', 'formato' => 'SQL o CSV comprimido', 'frecuencia' => 'Semanal completo y al cierre de semestre', 'validacion_restauracion' => 'Importar en clúster temporal y validar integridad referencial y conteos'],
            ['base_datos_id' => $mongo, 'herramienta' => 'mongodump / mongoexport', 'formato' => 'BSON / JSON comprimido', 'frecuencia' => 'Bitácora diaria; eventos semanal', 'validacion_restauracion' => 'mongorestore en base temporal, validar documentos y mezclar sin sobrescribir'],
        ]);
        $db->table('prueba_fallo')->insertBatch([
            ['base_datos_id' => null, 'escenario' => '1. Asistencia válida (NFC + facial)', 'simulacion' => 'Alumno registrado acerca tarjeta y mira a la cámara', 'resultado_esperado' => 'Asistencia en TiDB, evento en MongoDB, actualización en vivo', 'criterio_exito' => 'Registro visible en el panel en < 2 s'],
            ['base_datos_id' => null, 'escenario' => '2. Intento de suplantación', 'simulacion' => 'Alumno A usa la tarjeta del alumno B', 'resultado_esperado' => 'Rechazo, evidencia en MongoDB y alerta', 'criterio_exito' => 'Sin asistencia en TiDB; alerta creada'],
            ['base_datos_id' => null, 'escenario' => '3. Idempotencia', 'simulacion' => 'Doble lectura en menos de 10 s', 'resultado_esperado' => 'Una sola asistencia', 'criterio_exito' => 'Llave única alumno+sesión respetada'],
            ['base_datos_id' => $mongo, 'escenario' => '4. Caída de MongoDB', 'simulacion' => 'docker compose stop mongo', 'resultado_esperado' => 'Asistencia sigue; evidencia en outbox_eventos; banner amarillo', 'criterio_exito' => 'Outbox vacío tras recuperar MongoDB'],
            ['base_datos_id' => $tidb, 'escenario' => '5. Caída de TiDB', 'simulacion' => 'docker compose stop tidb', 'resultado_esperado' => 'Eventos pendiente_consolidar en MongoDB; banner rojo', 'criterio_exito' => 'Consolidación al volver TiDB'],
            ['base_datos_id' => null, 'escenario' => '6. Caída de CompreFace', 'simulacion' => 'docker compose stop compreface', 'resultado_esperado' => 'Modo NFC con nfc_pendiente_facial', 'criterio_exito' => 'No se bloquea el acceso'],
            ['base_datos_id' => null, 'escenario' => '7. Recuperación total', 'simulacion' => 'Restablecer todas las conexiones', 'resultado_esperado' => 'Colas sincronizadas sin duplicados; banner verde', 'criterio_exito' => 'Conteos coinciden'],
        ]);

        $db->transComplete();
    }
}
