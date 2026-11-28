<?php

namespace App\Filters;

use App\Libraries\Auth\Token;
use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Exige un token válido (Authorization: Bearer <token>).
 * Uso en rutas:  'filter' => 'auth'                 cualquier usuario
 *                'filter' => 'auth:administrador,prefecto'   roles concretos
 *
 * Roles: administrador, prefecto, directivo, profesor.
 * Los datos del usuario quedan en App\Libraries\Auth\Contexto::$usuario.
 */
class AuthFilter implements FilterInterface
{
    public function before(RequestInterface $request, $arguments = null)
    {
        $h = $request->getHeaderLine('Authorization');
        $t = str_starts_with($h, 'Bearer ') ? substr($h, 7) : (string) $request->getGet('token');
        $claims = $t !== '' ? Token::validar($t) : null;

        if ($claims === null) {
            return service('response')->setStatusCode(401)->setJSON([
                'codigo' => 'no_autenticado', 'mensaje' => 'Tu sesión expiró. Inicia sesión de nuevo.',
                'reintentable' => false, 'servicio' => null,
            ]);
        }
        if ($arguments && ! in_array($claims['rol'], $arguments, true)) {
            return service('response')->setStatusCode(403)->setJSON([
                'codigo' => 'prohibido', 'mensaje' => 'Tu rol no tiene acceso a esta sección.',
                'reintentable' => false, 'servicio' => null,
            ]);
        }
        \App\Libraries\Auth\Contexto::$usuario = $claims;

        return null;
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
        return null;
    }
}
