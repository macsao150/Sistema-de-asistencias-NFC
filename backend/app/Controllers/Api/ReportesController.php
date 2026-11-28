<?php

namespace App\Controllers\Api;

use App\Libraries\Auth\Contexto;
use App\Libraries\Data\Tidb;
use App\Services\Bitacora;
use CodeIgniter\Database\BaseConnection;

/**
 * Reportes (pantallas 15 y 16). Los reportes institucionales dependen SOLO
 * de TiDB (sección 6.1). Si TiDB cae se responde 503 y el frontend
 * deshabilita el botón de reportes.
 *
 * Filtros (query string): desde, hasta, grupo_id, materia_id, profesor_id, carrera_id
 */
class ReportesController extends BaseApiController
{
    private function filtros(): array
    {
        return [
            'desde'       => $this->request->getGet('desde') ?: date('Y-m-01'),
            'hasta'       => $this->request->getGet('hasta') ?: date('Y-m-d'),
            'grupo_id'    => $this->entero('grupo_id'),
            'materia_id'  => $this->entero('materia_id'),
            'profesor_id' => Contexto::esProfesor() ? Contexto::profesorId() : $this->entero('profesor_id'),
            'carrera_id'  => $this->entero('carrera_id'),
        ];
    }

    private static function base(BaseConnection $db, array $f)
    {
        return $db->table('asistencia x')
            ->join('sesion s', 's.sesion_id = x.sesion_id')
            ->join('horario h', 'h.horario_id = s.horario_id')
            ->join('grupo g', 'g.grupo_id = h.grupo_id')
            ->where('s.fecha >=', $f['desde'])->where('s.fecha <=', $f['hasta'])
            ->when($f['grupo_id'], static fn ($b) => $b->where('h.grupo_id', $f['grupo_id']))
            ->when($f['materia_id'], static fn ($b) => $b->where('h.materia_id', $f['materia_id']))
            ->when($f['profesor_id'], static fn ($b) => $b->where('h.profesor_id', $f['profesor_id']))
            ->when($f['carrera_id'], static fn ($b) => $b->where('g.carrera_id', $f['carrera_id']));
    }

    private const AGREGADOS = "COUNT(*) AS registros,
        SUM(x.estado IN ('presente','retardo','justificada')) AS asistencias,
        SUM(x.estado = 'presente') AS a_tiempo, SUM(x.estado = 'retardo') AS retardos,
        SUM(x.estado = 'falta') AS faltas, SUM(x.estado = 'justificada') AS justificadas,
        SUM(x.registro_manual = 1) AS manuales, SUM(x.verificado_nfc = 1) AS nfc,
        SUM(x.evidencia = 'nfc_pendiente_facial') AS pendientes_facial,
        COUNT(DISTINCT x.sesion_id) AS clases";

    /** GET /api/reportes/resumen */
    public function resumen()
    {
        $f = $this->filtros();

        return $this->ok(Tidb::run(static function (BaseConnection $db) use ($f) {
            $tot = self::base($db, $f)->select(self::AGREGADOS, false)->get()->getRowArray();
            $tot['porcentaje'] = $tot['registros'] ? round(100 * $tot['asistencias'] / $tot['registros'], 1) : null;

            $semanas = self::base($db, $f)->select("YEARWEEK(s.fecha, 1) AS semana, MIN(s.fecha) AS desde, " . self::AGREGADOS, false)
                ->groupBy('YEARWEEK(s.fecha, 1)')->orderBy('semana')->get()->getResultArray();
            foreach ($semanas as &$s) {
                $s['porcentaje'] = $s['registros'] ? round(100 * $s['asistencias'] / $s['registros'], 1) : null;
            }

            $grupos = self::base($db, $f)
                ->select('g.grupo_id, g.nombre AS grupo, m.materia_id, m.nombre AS materia, p.nombre AS profesor, ' . self::AGREGADOS, false)
                ->join('materia m', 'm.materia_id = h.materia_id')->join('profesor p', 'p.profesor_id = h.profesor_id')
                ->groupBy('g.grupo_id, g.nombre, m.materia_id, m.nombre, p.nombre')->get()->getResultArray();
            foreach ($grupos as &$g) {
                $g['porcentaje'] = $g['registros'] ? round(100 * $g['asistencias'] / $g['registros'], 1) : null;
            }

            return ['filtros' => $f, 'totales' => $tot, 'semanas' => $semanas, 'grupos' => $grupos];
        }));
    }

    /** GET /api/reportes/alumnos — desglose por alumno con alerta de baja asistencia. */
    public function alumnos()
    {
        $f      = $this->filtros();
        $umbral = (float) (env('UMBRAL_ALERTA_ASISTENCIA') ?: 80);

        return $this->ok(Tidb::run(static function (BaseConnection $db) use ($f, $umbral) {
            $filas = self::base($db, $f)->select('a.alumno_id, a.nombre, a.matricula, ' . self::AGREGADOS, false)
                ->join('alumno a', 'a.alumno_id = x.alumno_id')
                ->groupBy('a.alumno_id, a.nombre, a.matricula')->orderBy('a.nombre')->get()->getResultArray();
            foreach ($filas as &$r) {
                $r['porcentaje'] = $r['registros'] ? round(100 * $r['asistencias'] / $r['registros'], 1) : null;
                $r['alerta']     = $r['porcentaje'] !== null && $r['porcentaje'] < $umbral;
            }

            return ['filtros' => $f, 'umbral' => $umbral, 'alumnos' => $filas];
        }));
    }

    /** GET /api/reportes/exportar.csv — descarga CSV (abre bien en Excel). */
    public function exportarCsv()
    {
        $f     = $this->filtros();
        $filas = Tidb::run(static fn (BaseConnection $db) => self::base($db, $f)
            ->select('s.fecha, h.hora_inicio, h.hora_fin, m.nombre AS materia, g.nombre AS grupo, p.nombre AS profesor,
                      a.matricula, a.nombre AS alumno, x.estado, x.evidencia, x.registro_manual, x.motivo_manual, x.fecha_hora_registro')
            ->join('alumno a', 'a.alumno_id = x.alumno_id')->join('materia m', 'm.materia_id = h.materia_id')
            ->join('profesor p', 'p.profesor_id = h.profesor_id')
            ->orderBy('s.fecha')->orderBy('h.hora_inicio')->orderBy('a.nombre')->get(100000)->getResultArray());

        $fh = fopen('php://temp', 'w+');
        fwrite($fh, "\xEF\xBB\xBF"); // BOM para que Excel respete acentos
        fputcsv($fh, ['Fecha', 'Inicio', 'Fin', 'Materia', 'Grupo', 'Profesor', 'Matrícula', 'Alumno', 'Estado', 'Evidencia', 'Manual', 'Motivo', 'Registro']);
        foreach ($filas as $r) {
            fputcsv($fh, array_values($r));
        }
        rewind($fh);
        $csv = stream_get_contents($fh);
        Bitacora::registrar('exportacion', 'reporte', "Exportación CSV {$f['desde']} a {$f['hasta']} (" . count($filas) . ' filas)');

        return $this->response->setHeader('Content-Type', 'text/csv; charset=utf-8')
            ->setHeader('Content-Disposition', "attachment; filename=asistencias_{$f['desde']}_{$f['hasta']}.csv")
            ->setBody($csv);
    }
}
