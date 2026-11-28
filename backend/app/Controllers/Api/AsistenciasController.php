<?php

namespace App\Controllers\Api;

use App\Libraries\Api\ApiException;
use App\Libraries\Auth\Contexto;
use App\Libraries\Data\Tidb;
use App\Libraries\Realtime\Publisher;
use App\Services\Bitacora;
use App\Services\SessionService;
use CodeIgniter\Database\BaseConnection;

/**
 * Registro y modificación MANUAL de asistencias (pantalla 17 de Figma).
 *
 * Regla de auditoría: se guarda quién, cuándo, valor anterior, valor nuevo y
 * motivo en bitacora_auditoria (MongoDB, o outbox si MongoDB cae).
 * Requiere TiDB: si TiDB cae se responde 503 y el frontend conserva el
 * formulario para reintentar.
 */
class AsistenciasController extends BaseApiController
{
    public const ESTADOS = ['presente', 'retardo', 'falta', 'justificada'];

    /** POST /api/asistencias  { sesion_id, alumno_id, hora_entrada, motivo, observaciones?, estado? } */
    public function guardarManual()
    {
        $d = $this->validar($this->datos(), [
            'sesion_id'    => 'required|is_natural_no_zero',
            'alumno_id'    => 'required|is_natural_no_zero',
            'hora_entrada' => 'permit_empty|regex_match[/^\d{2}:\d{2}(:\d{2})?$/]',
            'motivo'       => 'required|min_length[3]|max_length[200]',
            'estado'       => 'permit_empty|in_list[presente,retardo,falta,justificada,auto]',
        ], ['motivo' => ['required' => 'El motivo es obligatorio para un registro manual.']]);

        $r = Tidb::transaccion(function (BaseConnection $db) use ($d) {
            $sesion = SessionService::consultaSesiones($db)->where('s.sesion_id', $d['sesion_id'])->get()->getRowArray()
                ?? throw ApiException::noEncontrado('La clase');
            if (Contexto::esProfesor() && (int) $sesion['profesor_id'] !== Contexto::profesorId()) {
                throw ApiException::prohibido('Solo puedes registrar asistencia en tus propias clases.');
            }
            $enGrupo = $db->table('alumno_grupo')->where(['alumno_id' => $d['alumno_id'], 'grupo_id' => $sesion['grupo_id']])->countAllResults();
            if (! $enGrupo) {
                throw ApiException::validacion(['alumno_id' => 'El alumno no pertenece al grupo de esta clase.']);
            }

            $hora   = ($d['hora_entrada'] ?? '') ?: date('H:i:s');
            $estado = ($d['estado'] ?? 'auto') === 'auto' || empty($d['estado'])
                ? SessionService::estadoPorHora($sesion['fecha'], $hora, $sesion)
                : $d['estado'];
            $motivo = trim($d['motivo'] . (! empty($d['observaciones']) ? ' · ' . $d['observaciones'] : ''));

            $previo = $db->table('asistencia')->where(['alumno_id' => $d['alumno_id'], 'sesion_id' => $d['sesion_id']])->get()->getRowArray();
            $fila   = [
                'estado' => $estado, 'registro_manual' => 1, 'evidencia' => 'manual',
                'registrado_por_usuario_id' => Contexto::usuarioId(), 'motivo_manual' => mb_substr($motivo, 0, 255),
            ];
            if ($previo) {
                $db->table('asistencia')->where('asistencia_id', $previo['asistencia_id'])
                    ->update($fila + ['fecha_hora_modificacion' => date('Y-m-d H:i:s')]);
                $id = (int) $previo['asistencia_id'];
            } else {
                $db->table('asistencia')->insert($fila + [
                    'alumno_id' => $d['alumno_id'], 'sesion_id' => $d['sesion_id'], 'verificado_nfc' => 0, 'verificado_facial' => 0,
                    'fecha_hora_registro' => $sesion['fecha'] . ' ' . (strlen($hora) === 5 ? "{$hora}:00" : $hora),
                ]);
                $id = (int) $db->insertID();
            }

            Bitacora::registrar(
                $previo ? 'modificacion_asistencia' : 'asistencia_manual',
                'asistencia',
                "{$sesion['materia']} · Grupo {$sesion['grupo']} · {$sesion['fecha']} · alumno {$d['alumno_id']}",
                $motivo,
                $id,
                $previo ? ['estado' => $previo['estado'], 'evidencia' => $previo['evidencia']] : null,
                ['estado' => $estado, 'evidencia' => 'manual', 'hora_entrada' => $hora],
                $db,
            );

            return ['asistencia_id' => $id, 'estado' => $estado, 'sesion_id' => (int) $d['sesion_id'], 'alumno_id' => (int) $d['alumno_id']];
        });

        Publisher::publicar('sesion:' . $r['sesion_id'], 'asistencia', $r + ['evidencia' => 'manual']);

        return $this->ok($r + ['mensaje' => 'Asistencia guardada.'], 201);
    }

    /** GET /api/asistencias/{id} — detalle con trazabilidad (pantalla "Detalle de asistencia"). */
    public function detalle(int $id)
    {
        $a = Tidb::run(static fn (BaseConnection $db) => $db->table('asistencia x')
            ->select('x.*, a.nombre AS alumno, a.matricula, u.nombre_mostrar AS registrado_por')
            ->join('alumno a', 'a.alumno_id = x.alumno_id')
            ->join('usuario u', 'u.usuario_id = x.registrado_por_usuario_id', 'left')
            ->where('x.asistencia_id', $id)->get()->getRowArray()) ?? throw ApiException::noEncontrado('El registro');

        $sesion = Tidb::run(static fn ($db) => SessionService::consultaSesiones($db)->where('s.sesion_id', $a['sesion_id'])->get()->getRowArray());
        if (Contexto::esProfesor() && (int) $sesion['profesor_id'] !== Contexto::profesorId()) {
            throw ApiException::prohibido();
        }

        // Evidencia en MongoDB: opcional. Si Mongo está caído se indica sin fallar.
        $evento = null;
        $evidenciaDisponible = true;
        if ($a['evento_id']) {
            try {
                $evento = \App\Libraries\Data\Mongo::run(static fn ($m) => $m->selectCollection('verificacion_facial')
                    ->findOne(['evento_id' => new \MongoDB\BSON\ObjectId($a['evento_id'])], ['projection' => ['imagen_base64' => 0]]));
                $evento = $evento ? \App\Services\EvidenceStore::aJson($evento) : null;
            } catch (\Throwable) {
                $evidenciaDisponible = false;
            }
        }

        return $this->ok(['asistencia' => $a, 'sesion' => $sesion, 'verificacion' => $evento, 'evidencia_disponible' => $evidenciaDisponible]);
    }

    /** GET /api/alumnos/{id}/asistencias?desde=&hasta= */
    public function porAlumno(int $alumnoId)
    {
        $desde = $this->request->getGet('desde') ?: date('Y-m-01', strtotime('-2 months'));
        $hasta = $this->request->getGet('hasta') ?: date('Y-m-d');
        $prof  = Contexto::esProfesor() ? Contexto::profesorId() : null;

        return $this->ok(Tidb::run(static fn (BaseConnection $db) => SessionService::consultaSesiones($db)
            ->select('x.asistencia_id, x.estado, x.evidencia, x.registro_manual, x.fecha_hora_registro, x.motivo_manual')
            ->join('asistencia x', 'x.sesion_id = s.sesion_id')
            ->where('x.alumno_id', $alumnoId)->where('s.fecha >=', $desde)->where('s.fecha <=', $hasta)
            ->when($prof, static fn ($b) => $b->where('h.profesor_id', $prof))
            ->orderBy('s.fecha', 'DESC')->orderBy('h.hora_inicio', 'DESC')->get(300)->getResultArray()));
    }
}
