<?php

namespace App\Commands;

use App\Services\RespaldoService;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

/**
 * php spark respaldo:restaurar 20261128_121500 [--base tidb|mongo|ambas]
 *
 * Restaura una copia hecha en el servicio (botón o respaldo:crear). REEMPLAZA
 * los datos actuales; antes crea automáticamente otra copia del estado actual
 * para poder deshacerlo. Se pide confirmación escribiendo RESTAURAR.
 */
class RespaldoRestaurar extends BaseCommand
{
    protected $group       = 'Asistencias';
    protected $name        = 'respaldo:restaurar';
    protected $description = 'Restaura una copia de respaldo (reemplaza los datos actuales).';
    protected $usage       = 'respaldo:restaurar <id> [--base tidb|mongo|ambas]';
    protected $options     = ['--base' => 'tidb, mongo o ambas (por defecto ambas).'];

    public function run(array $params)
    {
        $id   = $params[0] ?? '';
        $base = CLI::getOption('base') ?: 'ambas';
        if (! preg_match('/^\d{8}_\d{6}$/', $id) || ! in_array($base, ['tidb', 'mongo', 'ambas'], true)) {
            CLI::error('Uso: php spark respaldo:restaurar AAAAMMDD_HHMMSS [--base tidb|mongo|ambas]  (ver: php spark respaldo:listar)');

            return EXIT_ERROR;
        }
        CLI::write("Se reemplazarán los datos actuales de {$base} con el respaldo {$id}.", 'yellow');
        if (CLI::prompt('Escribe RESTAURAR para continuar') !== 'RESTAURAR') {
            CLI::write('Cancelado.');

            return EXIT_SUCCESS;
        }
        $r = (new RespaldoService())->restaurar($id, $base);
        foreach ($r as $k => $v) {
            CLI::write("{$k}: {$v}", 'green');
        }

        return EXIT_SUCCESS;
    }
}
