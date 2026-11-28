<?php

namespace App\Libraries\Resilience;

use RuntimeException;
use Throwable;

/**
 * Se lanza cuando un servicio externo (tidb, mongo, facial, tiempo_real)
 * no está disponible: el cortacircuitos está abierto, se agotó el tiempo
 * límite o se perdió la conexión.
 *
 * El manejador global de excepciones (App\Libraries\Api\ApiExceptionHandler)
 * la convierte en una respuesta HTTP 503 con el formato estandarizado:
 *   { codigo, mensaje, reintentable: true, servicio }
 */
class ServiceUnavailableException extends RuntimeException
{
    public function __construct(
        public readonly string $servicio,
        string $mensaje = '',
        ?Throwable $previous = null,
    ) {
        parent::__construct($mensaje !== '' ? $mensaje : "Servicio {$servicio} no disponible", 503, $previous);
    }
}
