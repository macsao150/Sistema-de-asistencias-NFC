<?php

namespace App\Commands;

use App\Libraries\Data\Mongo;
use App\Libraries\Data\Tidb;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Throwable;

/**
 * php spark app:inicializar [--demo]
 * Espera a que TiDB responda, ejecuta migraciones, crea índices de Mongo y,
 * con --demo, carga los datos de ejemplo del diseño de Figma.
 * Lo ejecuta el contenedor "backend" al arrancar (docker/entrypoint.sh).
 * Si MongoDB no está disponible NO falla: los índices se crean después.
 */
class Inicializar extends BaseCommand
{
    protected $group       = 'Asistencias';
    protected $name        = 'app:inicializar';
    protected $description = 'Migraciones + índices + (opcional) datos demo.';
    protected $options     = ['--demo' => 'Carga datos de demostración si la base está vacía.'];

    public function run(array $params)
    {
        for ($i = 1; $i <= 30; $i++) {
            $this->crearBaseSiNoExiste();
            Tidb::reset();
            cache()->delete('cb_tidb');
            if (Tidb::salud() === 'ok') {
                break;
            }
            CLI::write("Esperando a TiDB ({$i}/30)...", 'yellow');
            sleep(3);
        }

        try {
            command('migrate --all');
            CLI::write('Migraciones aplicadas.', 'green');
        } catch (Throwable $e) {
            CLI::error('No se pudieron aplicar migraciones: ' . $e->getMessage());
        }

        try {
            Mongo::crearIndices();
            CLI::write('Índices de MongoDB listos.', 'green');
        } catch (Throwable $e) {
            CLI::write('MongoDB no disponible; los índices se crearán con "php spark mongo:indices".', 'yellow');
        }

        if (array_key_exists('demo', $params) || CLI::getOption('demo')) {
            try {
                $vacio = Tidb::run(static fn ($db) => $db->table('usuario')->countAllResults() === 0);
                if ($vacio) {
                    command('db:seed DemoSeeder');
                    CLI::write('Datos de demostración cargados.', 'green');
                }
            } catch (Throwable $e) {
                CLI::error('No se cargaron datos demo: ' . $e->getMessage());
            }
        }
        $this->adminInicial();
        foreach (['tidb', 'mongo', 'facial', 'tiempo_real'] as $s) {
            cache()->delete('cb_' . $s);
        }
        CLI::write('Inicialización completa.', 'green');
    }

    /**
     * Primer administrador por variables de entorno, para servicios sin consola
     * (p. ej. Render gratis): ADMIN_INICIAL_CORREO y ADMIN_INICIAL_CONTRASENA.
     * Solo actúa si todavía no hay ningún administrador; nunca cambia uno existente.
     * Después del primer arranque puedes borrar las dos variables.
     */
    private function adminInicial(): void
    {
        $correo = strtolower(trim((string) env('ADMIN_INICIAL_CORREO', '')));
        $clave  = (string) env('ADMIN_INICIAL_CONTRASENA', '');
        if ($correo === '' || $clave === '') {
            return;
        }
        if (! filter_var($correo, FILTER_VALIDATE_EMAIL) || strlen($clave) < 10) {
            CLI::error('ADMIN_INICIAL_*: se necesita un correo válido y una contraseña de al menos 10 caracteres.');

            return;
        }
        try {
            $creado = Tidb::transaccion(static function ($db) use ($correo, $clave) {
                $rol = $db->table('rol')->where('nombre', 'administrador')->get()->getRow();
                if (! $rol || $db->table('usuario')->where('rol_id', $rol->rol_id)->countAllResults() > 0) {
                    return false;
                }
                $db->table('usuario')->insert(['nombre_usuario' => $correo, 'nombre_mostrar' => 'Administración',
                    'rol_id' => $rol->rol_id, 'activo' => 1, 'contrasena_hash' => password_hash($clave, PASSWORD_DEFAULT)]);

                return true;
            });
            CLI::write($creado ? "Administrador inicial creado: {$correo}" : 'Ya existe un administrador; ADMIN_INICIAL_* se ignora.', 'green');
        } catch (Throwable $e) {
            CLI::error('No se pudo crear el administrador inicial: ' . $e->getMessage());
        }
    }

    /** CREATE DATABASE IF NOT EXISTS (en TiDB Cloud se puede crear también desde su consola). */
    private function crearBaseSiNoExiste(): void
    {
        $c = config(\Config\Database::class)->default;
        try {
            mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
            $m = mysqli_init();
            $m->options(MYSQLI_OPT_CONNECT_TIMEOUT, 3);
            if (is_array($c['encrypt'])) {
                $m->ssl_set(null, null, $c['encrypt']['ssl_ca'] ?? null, null, null);
            }
            $m->real_connect($c['hostname'], $c['username'], $c['password'], '', (int) $c['port'], null,
                is_array($c['encrypt']) ? MYSQLI_CLIENT_SSL : 0);
            $m->query('CREATE DATABASE IF NOT EXISTS `' . str_replace('`', '', $c['database']) . '` CHARACTER SET utf8mb4');
            $m->close();
        } catch (Throwable $e) {
            // Aún no responde o el usuario no tiene permiso: se reintenta en el bucle.
        }
    }
}
