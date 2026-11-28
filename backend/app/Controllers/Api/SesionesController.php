<?php

namespace App\Controllers\Api;

use App\Libraries\Api\ApiException;
use App\Libraries\Auth\Contexto;
use App\Libraries\Data\Tidb;
use App\Services\SessionService;
use CodeIgniter\Database\BaseConnection;

/**
 * Clases (sesiones) y lista en vivo.
 * Un profesor solo ve sus propias sesiones; administración, prefectura y
 * directivos ven todas.
 */
class SesionesController extends BaseApiController
{
    /** GET /api/sesiones/actual?grupo_id= */
    public function actual()
    {
        $svc    = new SessionService();
        $sesion = $svc->actual(Contexto::esProfesor() ? Contexto::profesorId() : null, $this->entero('grupo_id'));
        if (! $sesion) {
            return $this->ok(['sesion' => null, 'alumnos' => [], 'resumen' => null]);
        }

        return $this->ok($svc->lista((int) $sesion['sesion_id']));
    }

    /** GET /api/sesiones/hoy — clases del día con conteo de asistencia. */
    public function hoy()
    {
        (new SessionService())->abrirSesionesDelDia();
        $prof = Contexto::esProfesor() ? Contexto::profesorId() : null;

        return $this->ok(Tidb::run(static function (BaseConnection $db) use ($prof) {
            return SessionService::consultaSesiones($db)
                ->select('(SELECT COUNT(*) FROM alumno_grupo ag WHERE ag.grupo_id = g.grupo_id) AS inscritos', false)
                ->select("(SELECT COUNT(*) FROM asistencia a WHERE a.sesion_id = s.sesion_id AND a.estado IN ('presente','retardo','justificada')) AS asistieron", false)
                ->select('(SELECT se.identificador_dispositivo FROM sensor se WHERE se.salon_id = sa.salon_id AND se.tipo = \'aula\' LIMIT 1) AS sensor', false)
                ->where('s.fecha', date('Y-m-d'))
                ->when($prof, static fn ($b) => $b->where('h.profesor_id', $prof))
                ->orderBy('h.hora_inicio')->get()->getResultArray();
        }));
    }

    /** GET /api/sesiones/{id} — lista de alumnos de la clase. */
    public function lista(int $id)
    {
        $r = (new SessionService())->lista($id);
        $this->verificarAcceso($r['sesion']);

        return $this->ok($r);
    }

    /** GET /api/sesiones/historial?desde=&hasta=&grupo_id=&materia_id= — clases anteriores. */
    public function historial()
    {
        $prof  = Contexto::esProfesor() ? Contexto::profesorId() : $this->entero('profesor_id');
        $desde = $this->request->getGet('desde') ?: date('Y-m-01');
        $hasta = $this->request->getGet('hasta') ?: date('Y-m-d');
        $grupo = $this->entero('grupo_id');
        $mat   = $this->entero('materia_id');

        return $this->ok(Tidb::run(static function (BaseConnection $db) use ($prof, $desde, $hasta, $grupo, $mat) {
            return SessionService::consultaSesiones($db)
                ->select('(SELECT COUNT(*) FROM alumno_grupo ag WHERE ag.grupo_id = g.grupo_id) AS inscritos', false)
                ->select("(SELECT COUNT(*) FROM asistencia a WHERE a.sesion_id = s.sesion_id AND a.estado IN ('presente','retardo','justificada')) AS asistieron", false)
                ->select('(SELECT COUNT(*) FROM asistencia a WHERE a.sesion_id = s.sesion_id AND a.registro_manual = 1) AS manuales', false)
                ->where('s.fecha >=', $desde)->where('s.fecha <=', $hasta)
                ->when($prof, static fn ($b) => $b->where('h.profesor_id', $prof))
                ->when($grupo, static fn ($b) => $b->where('g.grupo_id', $grupo))
                ->when($mat, static fn ($b) => $b->where('m.materia_id', $mat))
                ->orderBy('s.fecha', 'DESC')->orderBy('h.hora_inicio', 'DESC')->get(500)->getResultArray();
        }));
    }

    private function verificarAcceso(array $sesion): void
    {
        if (Contexto::esProfesor() && (int) $sesion['profesor_id'] !== Contexto::profesorId()) {
            throw ApiException::prohibido('Solo puedes consultar las clases de tus grupos asignados.');
        }
    }
}
