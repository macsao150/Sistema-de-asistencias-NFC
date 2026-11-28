<?php

namespace App\Commands;

use App\Libraries\Auth\Token;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

/** php spark estacion:llave NFC-OFI-01 — imprime la STATION_KEY que debe configurarse en esa estación. */
class EstacionLlave extends BaseCommand
{
    protected $group       = 'Asistencias';
    protected $name        = 'estacion:llave';
    protected $description = 'Genera la llave de autenticación de una estación de salón.';
    protected $usage       = 'estacion:llave <IDENTIFICADOR_DISPOSITIVO>';

    public function run(array $params)
    {
        $id = strtoupper($params[0] ?? '');
        if ($id === '') {
            CLI::error('Indica el identificador, p. ej.: php spark estacion:llave NFC-OFI-01');

            return EXIT_ERROR;
        }
        CLI::write("STATION_ID={$id}");
        CLI::write('STATION_KEY=' . Token::llaveEstacion($id));
    }
}
