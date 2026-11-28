<?php

namespace App\Controllers\Api;

use App\Libraries\Data\Tidb;
use CodeIgniter\Database\BaseConnection;

/** Resumen general (pantalla 01): indicadores del día y de los últimos 5 días hábiles. */
class DashboardController extends BaseApiController
{
    public function index()
    {
        (new \App\Services\SessionService())->abrirSesionesDelDia();

        return $this->ok(Tidb::run(static function (BaseConnection $db) {
            $hoy = date('Y-m-d');
            $inscritos = $db->table('alumno')->where('activo', 1)->countAllResults();
            $grupos    = $db->query('SELECT COUNT(*) AS n FROM grupo g JOIN periodo_academico p ON p.periodo_id = g.periodo_id AND p.activo = 1')->getRow()->n;
            $dia = $db->query(
                "SELECT SUM(x.estado = 'presente') AS a_tiempo, SUM(x.estado = 'retardo') AS retardos,
                        SUM(x.estado = 'falta') AS faltas, SUM(x.evidencia = 'nfc_pendiente_facial') AS pendientes_facial
                 FROM asistencia x JOIN sesion s ON s.sesion_id = x.sesion_id WHERE s.fecha = ?", [$hoy])->getRowArray();
            $esperados = (int) $db->query(
                'SELECT COUNT(*) AS n FROM sesion s JOIN horario h ON h.horario_id = s.horario_id
                 JOIN alumno_grupo ag ON ag.grupo_id = h.grupo_id WHERE s.fecha = ?', [$hoy])->getRow()->n;
            $ultimos = $db->query(
                "SELECT s.fecha, ROUND(100 * SUM(x.estado IN ('presente','retardo','justificada')) / NULLIF(COUNT(*),0), 1) AS porcentaje
                 FROM asistencia x JOIN sesion s ON s.sesion_id = x.sesion_id
                 WHERE s.fecha >= ? GROUP BY s.fecha ORDER BY s.fecha DESC LIMIT 5", [date('Y-m-d', strtotime('-10 days'))])->getResultArray();
            $sinTarjeta = $db->query('SELECT COUNT(*) AS n FROM alumno a WHERE a.activo = 1 AND NOT EXISTS
                (SELECT 1 FROM tarjeta_nfc t WHERE t.alumno_id = a.alumno_id AND t.activa = 1)')->getRow()->n;

            $registrados = (int) $dia['a_tiempo'] + (int) $dia['retardos'] + (int) $dia['faltas'];

            return [
                'inscritos' => $inscritos, 'grupos' => (int) $grupos,
                'a_tiempo' => (int) $dia['a_tiempo'], 'retardos' => (int) $dia['retardos'],
                'faltas' => (int) $dia['faltas'], 'pendientes_facial' => (int) $dia['pendientes_facial'],
                'esperados_hoy' => $esperados, 'sin_registro' => max(0, $esperados - $registrados),
                'ultimos_dias' => array_reverse($ultimos), 'alumnos_sin_tarjeta' => (int) $sinTarjeta,
            ];
        }));
    }
}
