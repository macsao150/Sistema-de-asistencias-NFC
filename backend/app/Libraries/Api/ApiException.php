<?php

namespace App\Libraries\Api;

use RuntimeException;

/**
 * Error de negocio o de validación que se devuelve al cliente con el formato
 * estandarizado { codigo, mensaje, reintentable, servicio, detalles }.
 */
class ApiException extends RuntimeException
{
    public function __construct(
        public readonly int $status,
        public readonly string $codigo,
        string $mensaje,
        public readonly array $detalles = [],
        public readonly bool $reintentable = false,
    ) {
        parent::__construct($mensaje, $status);
    }

    public static function validacion(array $errores, string $mensaje = 'Revisa los campos marcados.'): self
    {
        return new self(422, 'validacion', $mensaje, $errores);
    }

    public static function noEncontrado(string $que = 'El registro'): self
    {
        return new self(404, 'no_encontrado', "{$que} no existe o fue eliminado.");
    }

    public static function prohibido(string $mensaje = 'No tienes permiso para realizar esta acción.'): self
    {
        return new self(403, 'prohibido', $mensaje);
    }

    public static function conflicto(string $mensaje, array $detalles = []): self
    {
        return new self(409, 'conflicto', $mensaje, $detalles);
    }
}
