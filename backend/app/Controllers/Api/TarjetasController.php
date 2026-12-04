<?php

namespace App\Controllers\Api;

use App\Libraries\Api\ApiException;
use App\Libraries\Data\Mongo;
use App\Libraries\Data\Tidb;
use App\Services\AttendanceService;
use App\Services\Bitacora;
use CodeIgniter\Database\BaseConnection;
use Throwable;

/**
 * Tarjetas NFC (pantallas 09 y 10): vincular, bloquear y reemplazar.
 * Regla: una tarjeta activa por alumno y una tarjeta pertenece a un solo alumno.
 */
class TarjetasController extends BaseApiController
{
    public function index()
    {
        $q = trim((string) $this->request->getGet('q'));
        $tarjetas = Tidb::run(static function (BaseConnection $db) use ($q) {
            $b = $db->table('tarjeta_nfc t')->select('t.*, a.nombre AS alumno, a.matricula')
                ->join('alumno a', 'a.alumno_id = t.alumno_id', 'left');
            if ($q !== '') {
                $b->groupStart()->like('t.uid', $q)->orLike('a.nombre', $q)->orLike('a.matricula', $q)->groupEnd();
            }

            return $b->orderBy('t.activa', 'DESC')->orderBy('a.nombre')->get(1000)->getResultArray();
        });

        // Última lectura de cada tarjeta (MongoDB). Si Mongo está caído se omite.
        $ultimas = [];
        $mongoOk = true;
        try {
            $ultimas = Mongo::run(static function ($m) {
                $out = [];
                foreach ($m->selectCollection(Mongo::EVENTOS)->aggregate([
                    ['$sort' => ['marca_tiempo' => -1]],
                    ['$group' => ['_id' => '$uid_tarjeta', 'ultima' => ['$first' => '$marca_tiempo']]],
                    ['$limit' => 5000],
                ]) as $r) {
                    $out[$r['_id']] = $r['ultima']->toDateTime()->setTimezone(new \DateTimeZone(app_timezone()))->format(DATE_ATOM);
                }

                return $out;
            });
        } catch (Throwable) {
            $mongoOk = false;
        }
        foreach ($tarjetas as &$t) {
            $t['ultima_lectura'] = $ultimas[$t['uid']] ?? null;
        }

        return $this->ok(['tarjetas' => $tarjetas, 'ultimas_lecturas_disponibles' => $mongoOk]);
    }

    /** GET /api/tarjetas/ultima-lectura?dispositivo=NFC-REG-01 — para la pantalla "Vincular tarjeta". */
    public function ultimaLectura()
    {
        $disp = (string) ($this->request->getGet('dispositivo') ?: 'NFC-REG-01');
        $l    = cache('lectura_registro_' . md5($disp));
        if (! $l) {
            return $this->ok(['lectura' => null]);
        }
        $t = Tidb::run(static fn (BaseConnection $db) => $db->table('tarjeta_nfc t')->select('t.*, a.nombre AS alumno')
            ->join('alumno a', 'a.alumno_id = t.alumno_id', 'left')->where('t.uid', $l['uid'])->get()->getRowArray());

        return $this->ok(['lectura' => $l + [
            // Antigüedad según el reloj del servidor: el navegador decide si la lectura
            // es nueva sin depender de su propio reloj.
            'hace_segundos' => max(0, time() - strtotime($l['marca_tiempo'])),
            'disponible' => ! $t || ($t['alumno_id'] === null && $t['activa']),
            'asignada_a' => $t['alumno'] ?? null,
            'bloqueada'  => $t && ! $t['activa'],
        ]]);
    }

    /** POST /api/tarjetas/vincular { alumno_id, uid } */
    public function vincular()
    {
        $d   = $this->validar($this->datos(), ['alumno_id' => 'required|is_natural_no_zero', 'uid' => 'required|max_length[100]']);
        $uid = AttendanceService::normalizarUid($d['uid']);

        Tidb::transaccion(static function (BaseConnection $db) use ($d, $uid) {
            $t = $db->table('tarjeta_nfc')->where('uid', $uid)->get()->getRowArray();
            if ($t && $t['alumno_id'] !== null && (int) $t['alumno_id'] !== (int) $d['alumno_id']) {
                throw ApiException::conflicto('Esta tarjeta ya pertenece a otro estudiante.');
            }
            if ($t && ! $t['activa']) {
                throw ApiException::conflicto('Esta tarjeta está bloqueada y no puede reutilizarse.');
            }
            if ($db->table('tarjeta_nfc')->where(['alumno_id' => $d['alumno_id'], 'activa' => 1])->where('uid !=', $uid)->countAllResults()) {
                throw ApiException::conflicto('El alumno ya tiene una tarjeta activa. Usa "Reemplazar" para cambiarla.');
            }
            if ($t) {
                $db->table('tarjeta_nfc')->where('tarjeta_id', $t['tarjeta_id'])->update(['alumno_id' => $d['alumno_id'], 'fecha_asociacion' => date('Y-m-d')]);
            } else {
                $db->table('tarjeta_nfc')->insert(['uid' => $uid, 'alumno_id' => $d['alumno_id'], 'fecha_asociacion' => date('Y-m-d'), 'activa' => 1]);
            }
        });
        Bitacora::registrar('vinculacion_nfc', 'alumno #' . $d['alumno_id'], "Tarjeta {$uid} vinculada");

        return $this->ok(['mensaje' => 'Tarjeta vinculada correctamente.', 'uid' => $uid], 201);
    }

    /** POST /api/tarjetas/{id}/bloquear { motivo } */
    public function bloquear(int $id)
    {
        $d = $this->validar($this->datos(), ['motivo' => 'required|max_length[200]']);
        $t = Tidb::run(static function (BaseConnection $db) use ($id, $d) {
            $t = $db->table('tarjeta_nfc')->where('tarjeta_id', $id)->get()->getRowArray() ?? throw ApiException::noEncontrado('La tarjeta');
            $db->table('tarjeta_nfc')->where('tarjeta_id', $id)->update(['activa' => 0, 'motivo_bloqueo' => $d['motivo']]);

            return $t;
        });
        Bitacora::registrar('bloqueo_tarjeta', 'tarjeta ' . $t['uid'], 'Tarjeta bloqueada', $d['motivo']);

        return $this->ok(['mensaje' => 'Tarjeta bloqueada. Ya no permite registrar asistencia.']);
    }

    /** POST /api/tarjetas/{id}/reemplazar { uid_nuevo, motivo? } — bloquea la anterior y vincula la nueva. */
    public function reemplazar(int $id)
    {
        $d   = $this->validar($this->datos(), ['uid_nuevo' => 'required|max_length[100]']);
        $uid = AttendanceService::normalizarUid($d['uid_nuevo']);
        $motivo = $d['motivo'] ?? 'Reposición de credencial';

        $t = Tidb::transaccion(static function (BaseConnection $db) use ($id, $uid, $motivo) {
            $t = $db->table('tarjeta_nfc')->where('tarjeta_id', $id)->get()->getRowArray() ?? throw ApiException::noEncontrado('La tarjeta');
            if ($t['alumno_id'] === null) {
                throw ApiException::conflicto('La tarjeta anterior no está asignada a ningún alumno.');
            }
            $nueva = $db->table('tarjeta_nfc')->where('uid', $uid)->get()->getRowArray();
            if ($nueva && ($nueva['alumno_id'] !== null || ! $nueva['activa'])) {
                throw ApiException::conflicto('La nueva tarjeta no está disponible.');
            }
            $db->table('tarjeta_nfc')->where('tarjeta_id', $id)->update(['activa' => 0, 'motivo_bloqueo' => $motivo]);
            if ($nueva) {
                $db->table('tarjeta_nfc')->where('tarjeta_id', $nueva['tarjeta_id'])->update(['alumno_id' => $t['alumno_id'], 'fecha_asociacion' => date('Y-m-d')]);
            } else {
                $db->table('tarjeta_nfc')->insert(['uid' => $uid, 'alumno_id' => $t['alumno_id'], 'fecha_asociacion' => date('Y-m-d'), 'activa' => 1]);
            }

            return $t;
        });
        Bitacora::registrar('reemplazo_tarjeta', 'alumno #' . $t['alumno_id'], "Tarjeta {$t['uid']} reemplazada por {$uid}", $motivo);

        return $this->ok(['mensaje' => 'Credencial anterior bloqueada y nueva tarjeta vinculada.']);
    }
}
