<?php

namespace App\Controllers\Api;

use App\Libraries\Api\ApiException;
use App\Libraries\Auth\Contexto;
use CodeIgniter\Controller;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Base de todos los controladores de la API.
 *
 * Los errores NO se manejan aquí: cualquier excepción (ApiException,
 * ServiceUnavailableException, errores de SQL) sube hasta el manejador
 * global App\Libraries\Api\ApiExceptionHandler, que responde con el formato
 * { codigo, mensaje, reintentable, servicio }.
 */
abstract class BaseApiController extends Controller
{
    /** Cuerpo JSON de la petición como array. */
    protected function datos(): array
    {
        if (str_contains($this->request->getHeaderLine('Content-Type'), 'application/json')) {
            try {
                $json = $this->request->getJSON(true);
            } catch (\Throwable) {
                throw new \App\Libraries\Api\ApiException(400, 'json_invalido', 'El cuerpo de la petición no es JSON válido.');
            }

            return is_array($json) ? $json : [];
        }

        return $this->request->getPost() ?? [];
    }

    protected function ok(mixed $datos = null, int $status = 200): ResponseInterface
    {
        return $this->response->setStatusCode($status)->setJSON($datos ?? ['ok' => true]);
    }

    /**
     * Valida $datos con reglas de CodeIgniter; lanza 422 con los errores por campo.
     */
    protected function validar(array $datos, array $reglas, array $mensajes = []): array
    {
        $v = service('validation');
        $v->reset();
        $v->setRules($reglas, $mensajes);
        if (! $v->run($datos)) {
            throw ApiException::validacion($v->getErrors());
        }

        return $datos;
    }

    protected function requerirRol(string ...$roles): void
    {
        if (! in_array(Contexto::rol(), $roles, true)) {
            throw ApiException::prohibido();
        }
    }

    protected function entero(string $campo, ?int $def = null): ?int
    {
        $v = $this->request->getGet($campo);

        return $v === null || $v === '' ? $def : (int) $v;
    }
}
