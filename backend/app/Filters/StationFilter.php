<?php

namespace App\Filters;

use App\Libraries\Auth\Token;
use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Autentica a las estaciones de salón (programa Python).
 * Cabeceras requeridas:
 *   X-Station-Id:  identificador del dispositivo, p. ej. NFC-OFI-01
 *   X-Station-Key: HMAC(identificador, STATION_SECRET)  -> php spark estacion:llave NFC-OFI-01
 * No consulta TiDB, para que funcione aunque la base relacional esté caída.
 */
class StationFilter implements FilterInterface
{
    public function before(RequestInterface $request, $arguments = null)
    {
        $id  = trim($request->getHeaderLine('X-Station-Id'));
        $key = trim($request->getHeaderLine('X-Station-Key'));

        if ($id === '' || $key === '' || ! hash_equals(Token::llaveEstacion($id), $key)) {
            return service('response')->setStatusCode(401)->setJSON([
                'codigo' => 'estacion_no_autorizada', 'mensaje' => 'Estación no autorizada.',
                'reintentable' => false, 'servicio' => null,
            ]);
        }
        \App\Libraries\Auth\Contexto::$estacion = $id;

        return null;
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
        return null;
    }
}
