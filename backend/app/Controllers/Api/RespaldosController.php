<?php

namespace App\Controllers\Api;

use App\Libraries\Auth\Contexto;
use App\Services\RespaldoService;

/**
 * Respaldos (solo administración).
 *   GET  /api/respaldos  estado, historial, copias en cada servicio y archivos del respaldo diario
 *   POST /api/respaldos  pide un respaldo manual; lo ejecuta el worker en ≤ 10 s (respuesta 202)
 *
 * No depende de que las bases estén arriba: el historial vive en un archivo y
 * la solicitud en la caché, así que la pantalla siempre puede mostrar el estado.
 */
class RespaldosController extends BaseApiController
{
    public function index()
    {
        return $this->ok((new RespaldoService())->estado());
    }

    public function crear()
    {
        $s = (new RespaldoService())->solicitarManual((string) (Contexto::$usuario['nombre'] ?? 'administración'));

        return $this->ok($s + ['mensaje' => 'Respaldo solicitado. Se creará en TiDB y MongoDB en unos segundos.'], 202);
    }
}
