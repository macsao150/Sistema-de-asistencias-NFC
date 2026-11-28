<?php

namespace App\Commands;

use App\Libraries\Data\Tidb;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

/**
 * Crea (o reactiva) un usuario administrador. Útil en producción sin datos demo.
 *
 *   php spark usuario:admin admin@mi-escuela.edu.mx "Nombre visible"
 *
 * Genera una contraseña temporal y la muestra una sola vez.
 */
class CrearAdmin extends BaseCommand
{
    protected $group       = 'Asistencias';
    protected $name        = 'usuario:admin';
    protected $description = 'Crea un usuario administrador con contraseña temporal.';
    protected $usage       = 'usuario:admin <correo> [nombre]';

    public function run(array $params)
    {
        $correo = strtolower(trim($params[0] ?? ''));
        if (! filter_var($correo, FILTER_VALIDATE_EMAIL)) {
            CLI::error('Indica un correo válido: php spark usuario:admin admin@mi-escuela.edu.mx "Nombre"');

            return EXIT_ERROR;
        }
        $nombre   = $params[1] ?? 'Administración';
        $temporal = bin2hex(random_bytes(8));

        Tidb::transaccion(static function ($db) use ($correo, $nombre, $temporal) {
            $rol = $db->table('rol')->where('nombre', 'administrador')->get()->getRow();
            if (! $rol) {
                throw new \RuntimeException('No existen los roles. Ejecuta primero: php spark migrate');
            }
            $datos = ['nombre_mostrar' => $nombre, 'rol_id' => $rol->rol_id, 'activo' => 1,
                'contrasena_hash' => password_hash($temporal, PASSWORD_DEFAULT)];
            if ($db->table('usuario')->where('nombre_usuario', $correo)->countAllResults()) {
                $db->table('usuario')->where('nombre_usuario', $correo)->update($datos);
            } else {
                $db->table('usuario')->insert($datos + ['nombre_usuario' => $correo]);
            }
        });

        CLI::write("Usuario administrador listo: {$correo}", 'green');
        CLI::write("Contraseña temporal: {$temporal}", 'yellow');
        CLI::write('Cámbiala al entrar (menú de usuario › Cambiar contraseña).');

        return EXIT_SUCCESS;
    }
}
