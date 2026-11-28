<?php

namespace App\Controllers\Api;

use App\Libraries\Api\ApiException;
use App\Libraries\Auth\Contexto;
use App\Libraries\Auth\Token;
use App\Libraries\Data\Tidb;
use App\Services\Bitacora;
use CodeIgniter\Database\BaseConnection;

/**
 * Inicio de sesión. Requiere TiDB (tabla usuario). Si TiDB está caído el
 * manejador global responde 503 { servicio: "tidb" } y el frontend
 * deshabilita el botón de inicio de sesión mostrando el banner rojo.
 */
class AuthController extends BaseApiController
{
    public function login()
    {
        $d = $this->validar($this->datos(), [
            'correo'     => 'required|valid_email',
            'contrasena' => 'required',
        ]);

        // Pequeño freno contra fuerza bruta por IP (no depende de las bases).
        $key = 'login_' . md5($this->request->getIPAddress());
        $n   = (int) cache($key);
        if ($n >= 10) {
            throw new ApiException(429, 'demasiados_intentos', 'Demasiados intentos. Espera unos minutos.', [], true);
        }

        $u = Tidb::run(static fn (BaseConnection $db) => $db->table('usuario u')
            ->select('u.usuario_id, u.nombre_usuario, u.nombre_mostrar, u.contrasena_hash, u.activo, u.permisos, r.nombre AS rol, p.profesor_id, p.nombre AS profesor_nombre')
            ->join('rol r', 'r.rol_id = u.rol_id')
            ->join('profesor p', 'p.usuario_id = u.usuario_id', 'left')
            ->where('u.nombre_usuario', strtolower(trim($d['correo'])))
            ->get()->getRowArray());

        if (! $u || ! password_verify($d['contrasena'], $u['contrasena_hash'])) {
            cache()->save($key, $n + 1, 300);

            throw new ApiException(401, 'credenciales_invalidas', 'Correo o contraseña incorrectos.');
        }
        if (! $u['activo']) {
            throw new ApiException(403, 'cuenta_inactiva', 'Tu cuenta está desactivada. Contacta al administrador.');
        }

        $claims = [
            'uid'         => (int) $u['usuario_id'],
            'rol'         => $u['rol'],
            'nombre'      => $u['nombre_mostrar'] ?: ($u['profesor_nombre'] ?: $u['nombre_usuario']),
            'correo'      => $u['nombre_usuario'],
            'profesor_id' => $u['profesor_id'] ? (int) $u['profesor_id'] : null,
        ];
        Contexto::$usuario = $claims;
        Bitacora::registrar('inicio_sesion', 'usuario', "Inicio de sesión de {$claims['correo']}");

        return $this->ok(['token' => Token::emitir($claims), 'usuario' => $claims]);
    }

    /** GET /api/auth/yo — valida el token sin consultar bases de datos. */
    public function yo()
    {
        return $this->ok(['usuario' => Contexto::$usuario]);
    }

    /**
     * POST /api/auth/recuperar — siempre responde igual para no revelar si el
     * correo existe. El envío real de correo se conecta en
     * App\Controllers\Api\AuthController::recuperar (ver docs, sección SMTP).
     */
    public function recuperar()
    {
        $d = $this->validar($this->datos(), ['correo' => 'required|valid_email']);
        log_message('info', '[auth] solicitud de recuperación para ' . $d['correo']);

        return $this->ok(['mensaje' => 'Si existe una cuenta asociada, recibirás un enlace para crear una nueva contraseña.']);
    }

    /** POST /api/auth/cambiar-contrasena (autenticado) */
    public function cambiarContrasena()
    {
        $d = $this->validar($this->datos(), [
            'actual' => 'required',
            'nueva'  => 'required|min_length[12]',
        ]);
        $uid = Contexto::usuarioId();
        Tidb::run(static function (BaseConnection $db) use ($d, $uid) {
            $u = $db->table('usuario')->where('usuario_id', $uid)->get()->getRowArray();
            if (! $u || ! password_verify($d['actual'], $u['contrasena_hash'])) {
                throw ApiException::validacion(['actual' => 'La contraseña actual no es correcta.']);
            }
            $db->table('usuario')->where('usuario_id', $uid)->update(['contrasena_hash' => password_hash($d['nueva'], PASSWORD_DEFAULT)]);
        });
        Bitacora::registrar('cambio_contrasena', 'usuario', 'El usuario cambió su contraseña');

        return $this->ok(['mensaje' => 'Contraseña actualizada.']);
    }
}
