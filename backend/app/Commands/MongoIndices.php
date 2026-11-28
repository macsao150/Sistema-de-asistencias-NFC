<?php

namespace App\Commands;

use App\Libraries\Data\Mongo;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Throwable;

/**
 * php spark mongo:indices — crea las colecciones e índices de MongoDB (idempotente).
 * Es una acción manual de administración: ignora el cortacircuitos (lo reinicia)
 * para probar la conexión de inmediato, y explica el error en lenguaje claro.
 */
class MongoIndices extends BaseCommand
{
    protected $group       = 'Asistencias';
    protected $name        = 'mongo:indices';
    protected $description = 'Crea los índices de MongoDB (identificador_unico único, etc.).';

    public function run(array $params)
    {
        cache()->delete('cb_mongo');

        try {
            Mongo::crearIndices();
        } catch (Throwable $e) {
            $msg = ($e->getPrevious() ?? $e)->getMessage();
            CLI::error('No se pudo conectar a MongoDB: ' . $msg);
            CLI::write(match (true) {
                str_contains($msg, 'auth')                                  => 'Revisa el usuario y la contraseña de MONGO_URI (sin < >; codifica @ : / ? # %; evita $).',
                str_contains($msg, 'timed out') || str_contains($msg, 'No suitable servers') => 'Revisa que tu IP esté permitida en Atlas (Network Access) y que la URI sea correcta.',
                default                                                     => 'Revisa MONGO_URI en .env y recrea los contenedores con "docker compose ... up -d".',
            }, 'yellow');
            cache()->delete('cb_mongo');

            return EXIT_ERROR;
        }
        CLI::write('Índices de MongoDB listos.', 'green');

        return EXIT_SUCCESS;
    }
}
