<?php

namespace App\Controllers\Api;

use App\Libraries\Api\ApiException;
use App\Libraries\Auth\Contexto;
use App\Libraries\Data\Tidb;
use App\Services\Bitacora;
use CodeIgniter\Database\BaseConnection;

/** Usuarios y permisos (pantalla 19). Solo administradores. */
class UsuariosController extends BaseApiController
{
    public function index()
    {
        return $this->ok(Tidb::run(static fn (BaseConnection $db) => [
            'usuarios' => $db->table('usuario u')->select('u.usuario_id, u.nombre_usuario, u.nombre_mostrar, u.activo, u.permisos, r.nombre AS rol')
                ->join('rol r', 'r.rol_id = u.rol_id')->orderBy('r.rol_id')->orderBy('u.nombre_mostrar')->get()->getResultArray(),
            'roles' => $db->table('rol')->get()->getResultArray(),
        ]));
    }

    /** POST /api/usuarios { nombre, correo, rol } */
    public function crear()
    {
        $d = $this->validar($this->datos(), [
            'nombre' => 'required|max_length[150]', 'correo' => 'required|valid_email',
            'rol'    => 'required|in_list[administrador,prefecto,directivo,profesor]',
        ]);
        $temporal = bin2hex(random_bytes(6));
        $id = Tidb::transaccion(static function (BaseConnection $db) use ($d, $temporal) {
            $correo = strtolower($d['correo']);
            if ($db->table('usuario')->where('nombre_usuario', $correo)->countAllResults()) {
                throw ApiException::validacion(['correo' => 'Ya existe un usuario con este correo.']);
            }
            $rol = $db->table('rol')->where('nombre', $d['rol'])->get()->getRow()->rol_id;
            $db->table('usuario')->insert(['nombre_usuario' => $correo, 'nombre_mostrar' => $d['nombre'], 'rol_id' => $rol,
                'activo' => 1, 'contrasena_hash' => password_hash($temporal, PASSWORD_DEFAULT)]);
            $uid = (int) $db->insertID();
            if ($d['rol'] === 'profesor') {
                $db->table('profesor')->insert(['usuario_id' => $uid, 'nombre' => $d['nombre']]);
            }

            return $uid;
        });
        // Aquí se conectaría el envío del correo de invitación (ver docs/03, sección 3.5).
        Bitacora::registrar('alta_usuario', $d['correo'], "Invitación a {$d['nombre']} con rol {$d['rol']}");

        return $this->ok(['usuario_id' => $id, 'contrasena_temporal' => $temporal, 'mensaje' => 'Usuario creado.'], 201);
    }

    /** PUT /api/usuarios/{id} { rol?, activo?, permisos? } */
    public function actualizar(int $id)
    {
        $d = $this->validar($this->datos(), [
            'rol' => 'permit_empty|in_list[administrador,prefecto,directivo,profesor]',
            'activo' => 'permit_empty|in_list[0,1,true,false]', 'permisos' => 'permit_empty|max_length[255]',
        ]);
        if ($id === Contexto::usuarioId() && isset($d['activo']) && ! in_array($d['activo'], [1, '1', true, 'true'], true)) {
            throw ApiException::conflicto('No puedes desactivar tu propia cuenta.');
        }
        $antes = Tidb::run(static function (BaseConnection $db) use ($d, $id) {
            $antes = $db->table('usuario')->select('usuario_id, rol_id, activo, permisos')->where('usuario_id', $id)->get()->getRowArray()
                ?? throw ApiException::noEncontrado('El usuario');
            $upd = [];
            if (! empty($d['rol'])) {
                $upd['rol_id'] = $db->table('rol')->where('nombre', $d['rol'])->get()->getRow()->rol_id;
            }
            if (isset($d['activo'])) {
                $upd['activo'] = in_array($d['activo'], [1, '1', true, 'true'], true) ? 1 : 0;
            }
            if (array_key_exists('permisos', $d)) {
                $upd['permisos'] = $d['permisos'];
            }
            if ($upd) {
                $db->table('usuario')->where('usuario_id', $id)->update($upd);
            }

            return $antes;
        });
        Bitacora::registrar('permisos_usuario', 'usuario #' . $id, 'Cambio de permisos', null, null, $antes, $d);

        return $this->ok(['mensaje' => 'Permisos actualizados.']);
    }
}
