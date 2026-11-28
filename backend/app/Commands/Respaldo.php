<?php

namespace App\Commands;

use App\Services\RespaldoService;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

/**
 *   php spark respaldo:crear              copia dentro de TiDB y MongoDB (igual que el botón)
 *   php spark respaldo:crear --archivos   archivos en el servidor (igual que el diario)
 *   php spark respaldo:listar
 */
class Respaldo extends BaseCommand
{
    protected $group       = 'Asistencias';
    protected $name        = 'respaldo:crear';
    protected $description = 'Crea un respaldo de TiDB y MongoDB (en el servicio o, con --archivos, en el servidor).';
    protected $options     = ['--archivos' => 'Genera archivos en writable/respaldos en lugar de copias en el servicio.'];

    public function run(array $params)
    {
        $svc = new RespaldoService();
        $r   = (array_key_exists('archivos', $params) || CLI::getOption('archivos'))
            ? $svc->respaldoEnArchivos('manual', 'cli')
            : $svc->respaldoEnServicio('manual', 'cli');
        foreach ($r['bases'] as $base => $b) {
            CLI::write(sprintf('%-6s %s  %s', $base, $b['estado'] === 'ok' ? 'OK' : 'ERROR', $b['ubicacion'] ?? $b['error'] ?? ''), $b['estado'] === 'ok' ? 'green' : 'red');
        }
        CLI::write("Respaldo {$r['id']}: {$r['estado']}");

        return $r['estado'] === 'error' ? EXIT_ERROR : EXIT_SUCCESS;
    }
}
