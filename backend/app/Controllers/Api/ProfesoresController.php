<?php

namespace App\Controllers\Api;

use App\Libraries\Api\ApiException;
use App\Libraries\Data\Tidb;
use App\Services\Bitacora;
use CodeIgniter\Database\BaseConnection;

/**
 * Profesores (pantallas 05 y 06). Dar de alta un profesor crea también su
 * usuario con rol "profesor" y una contraseña temporal.
 */
class ProfesoresController extends BaseApiController
{
    public function index()
    {
        return $this->ok(Tidb::run(static fn (BaseConnection $db) => $db->table('profesor p')
            ->select('p.*, u.nombre_usuario AS correo, u.activo,
                (SELECT GROUP_CONCAT(DISTINCT m.nombre) FROM materia m WHERE m.profesor_id = p.profesor_id) AS materias,
                (SELECT GROUP_CONCAT(DISTINCT g.nombre ORDER BY g.nombre) FROM horario h JOIN grupo g ON g.grupo_id = h.grupo_id WHERE h.profesor_id = p.profesor_id) AS grupos', false)
            ->join('usuario u', 'u.usuario_id = p.usuario_id')
            ->orderBy('p.nombre')->get()->getResultArray()));
    }

    /** POST /api/profesores { nombre, apellidos?, correo, numero_empleado, materia_id? } */
    public function crear()
    {
        $d = $this->validar($this->datos(), [
            'nombre'          => 'required|max_length[100]',
            'apellidos'       => 'permit_empty|max_length[100]',
            'correo'          => 'required|valid_email',
            'numero_empleado' => 'required|max_length[30]',
            'materia_id'      => 'permit_empty|is_natural_no_zero',
        ]);
        $nombre   = trim($d['nombre'] . ' ' . ($d['apellidos'] ?? ''));
        $temporal = bin2hex(random_bytes(6));

        $id = Tidb::transaccion(static function (BaseConnection $db) use ($d, $nombre, $temporal) {
            $correo = strtolower($d['correo']);
            if ($db->table('usuario')->where('nombre_usuario', $correo)->countAllResults()) {
                throw ApiException::validacion(['correo' => 'Ya existe un usuario con este correo.']);
            }
            $rol = $db->table('rol')->where('nombre', 'profesor')->get()->getRow()->rol_id;
            $db->table('usuario')->insert([
                'nombre_usuario' => $correo, 'nombre_mostrar' => $nombre, 'rol_id' => $rol, 'activo' => 1,
                'contrasena_hash' => password_hash($temporal, PASSWORD_DEFAULT),
            ]);
            $uid = (int) $db->insertID();
            $db->table('profesor')->insert(['usuario_id' => $uid, 'nombre' => $nombre, 'numero_empleado' => $d['numero_empleado']]);
            $pid = (int) $db->insertID();
            if (! empty($d['materia_id'])) {
                $db->table('materia')->where('materia_id', $d['materia_id'])->update(['profesor_id' => $pid]);
            }

            return $pid;
        });
        Bitacora::registrar('alta_profesor', $d['numero_empleado'], "Alta de profesor {$nombre}");

        // Aquí se conectaría el envío del correo de invitación (ver docs).
        return $this->ok(['profesor_id' => $id, 'contrasena_temporal' => $temporal,
            'mensaje' => 'Profesor registrado. Comparte la contraseña temporal o configura el envío de invitaciones por correo.'], 201);
    }

    /** PUT /api/profesores/{id} { nombre, numero_empleado, activo } */
    public function actualizar(int $id)
    {
        $d = $this->validar($this->datos(), [
            'nombre' => 'permit_empty|max_length[150]', 'numero_empleado' => 'permit_empty|max_length[30]',
            'activo' => 'permit_empty|in_list[0,1,true,false]',
        ]);
        Tidb::transaccion(static function (BaseConnection $db) use ($d, $id) {
            $p = $db->table('profesor')->where('profesor_id', $id)->get()->getRowArray() ?? throw ApiException::noEncontrado('El profesor');
            $upd = array_intersect_key($d, array_flip(['nombre', 'numero_empleado']));
            if ($upd) {
                $db->table('profesor')->where('profesor_id', $id)->update($upd);
            }
            if (isset($d['activo'])) {
                $db->table('usuario')->where('usuario_id', $p['usuario_id'])->update(['activo' => in_array($d['activo'], [1, '1', true, 'true'], true) ? 1 : 0]);
            }
            if (! empty($d['nombre'])) {
                $db->table('usuario')->where('usuario_id', $p['usuario_id'])->update(['nombre_mostrar' => $d['nombre']]);
            }
        });
        Bitacora::registrar('actualizacion_profesor', 'profesor #' . $id, 'Actualización de profesor', null, null, null, $d);

        return $this->ok(['mensaje' => 'Profesor actualizado.']);
    }
}
