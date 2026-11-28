<?php

namespace App\Commands;

use App\Services\RespaldoService;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

class RespaldoListar extends BaseCommand
{
    protected $group       = 'Asistencias';
    protected $name        = 'respaldo:listar';
    protected $description = 'Lista las copias en TiDB/MongoDB y los respaldos en archivos.';

    public function run(array $params)
    {
        $svc = new RespaldoService();
        $c   = $svc->listarCopias();
        CLI::write('Copias en TiDB:    ' . (implode(', ', $c['tidb']) ?: '—'));
        CLI::write('Copias en MongoDB: ' . (implode(', ', $c['mongo']) ?: '—'));
        foreach ($c['errores'] as $e) {
            CLI::write("  ({$e} no disponible)", 'yellow');
        }
        CLI::write('Archivos en el servidor:');
        foreach ($svc->listarArchivos() as $a) {
            CLI::write(sprintf('  %s  %.1f MB', $a['carpeta'], $a['bytes'] / 1048576));
        }
    }
}
