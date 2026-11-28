<?php

namespace App\Services;

use App\Libraries\Data\Tidb;
use App\Libraries\Realtime\Publisher;
use CodeIgniter\Database\BaseConnection;
use DateTimeImmutable;

/**
 * Sesiones de clase (horario + fecha).
 *
 * Identificación única de la sesión: materia, profesor, grupo, salón, fecha
 * y horario. Todo eso se obtiene a partir de (horario_id, fecha).
 */
class SessionService
{
    /** Consulta base de una sesión con todos sus datos descriptivos. */
    public static function consultaSesiones(BaseConnection $db)
    {
        return $db->table('sesion s')
            ->select('s.sesion_id, s.fecha, s.cerrada, h.horario_id, h.hora_inicio, h.hora_fin, h.tolerancia_minutos, h.dia,
                      m.materia_id, m.nombre AS materia, g.grupo_id, g.nombre AS grupo, p.profesor_id, p.nombre AS profesor,
                      sa.salon_id, sa.nombre AS salon')
            ->join('horario h', 'h.horario_id = s.horario_id')
            ->join('materia m', 'm.materia_id = h.materia_id')
            ->join('grupo g', 'g.grupo_id = h.grupo_id')
            ->join('profesor p', 'p.profesor_id = h.profesor_id')
            ->join('salon sa', 'sa.salon_id = h.salon_id');
    }

    /** Crea (si no existen) las sesiones de todos los horarios de la fecha. */
    public function abrirSesionesDelDia(?DateTimeImmutable $hoy = null): int
    {
        $hoy ??= new DateTimeImmutable('now');
        $fecha = $hoy->format('Y-m-d');
        $dia   = AttendanceService::DIAS[(int) $hoy->format('N')];

        return Tidb::run(static function (BaseConnection $db) use ($fecha, $dia) {
            $horarios = $db->table('horario')->select('horario_id')->where('dia', $dia)
                ->where('fecha_inicio_vigencia <=', $fecha)
                ->groupStart()->where('fecha_fin_vigencia IS NULL')->orWhere('fecha_fin_vigencia >=', $fecha)->groupEnd()
                ->get()->getResultArray();
            $n = 0;
            foreach ($horarios as $h) {
                $db->table('sesion')->ignore(true)->insert(['horario_id' => $h['horario_id'], 'fecha' => $fecha, 'cerrada' => 0]);
                $n += $db->affectedRows();
            }

            return $n;
        });
    }

    /**
     * Cierra las sesiones cuya hora de fin ya pasó: cada alumno del grupo sin
     * registro queda como "falta" (evidencia cierre_automatico). Si después
     * llega por la cola un evento válido de esa clase, la falta se corrige.
     */
    public function cerrarSesionesTerminadas(): int
    {
        $margen = (int) (env('MINUTOS_GRACIA_CIERRE') ?: 5);
        $limite = new DateTimeImmutable("-{$margen} minutes");

        return Tidb::run(static function (BaseConnection $db) use ($limite) {
            $sesiones = $db->table('sesion s')->select('s.sesion_id, s.fecha, h.grupo_id, h.hora_fin')
                ->join('horario h', 'h.horario_id = s.horario_id')
                ->where('s.cerrada', 0)
                ->groupStart()
                    ->where('s.fecha <', $limite->format('Y-m-d'))
                    ->orGroupStart()->where('s.fecha', $limite->format('Y-m-d'))->where('h.hora_fin <=', $limite->format('H:i:s'))->groupEnd()
                ->groupEnd()
                ->get(200)->getResultArray();

            foreach ($sesiones as $s) {
                $db->transBegin();
                $db->query(
                    'INSERT IGNORE INTO asistencia (alumno_id, sesion_id, estado, registro_manual, verificado_nfc, verificado_facial, evidencia, fecha_hora_registro)
                     SELECT ag.alumno_id, ?, "falta", 0, 0, 0, "cierre_automatico", ?
                     FROM alumno_grupo ag JOIN alumno a ON a.alumno_id = ag.alumno_id AND a.activo = 1
                     WHERE ag.grupo_id = ?',
                    [$s['sesion_id'], $s['fecha'] . ' ' . $s['hora_fin'], $s['grupo_id']],
                );
                $db->table('sesion')->where('sesion_id', $s['sesion_id'])->update(['cerrada' => 1]);
                $db->transCommit();
                Publisher::publicar('sesion:' . $s['sesion_id'], 'sesion_cerrada', ['sesion_id' => (int) $s['sesion_id']]);
            }

            return count($sesiones);
        });
    }

    /** Lista de alumnos del grupo con su estado en la sesión. */
    public function lista(int $sesionId): array
    {
        return Tidb::run(static function (BaseConnection $db) use ($sesionId) {
            $sesion = self::consultaSesiones($db)->where('s.sesion_id', $sesionId)->get()->getRowArray();
            if (! $sesion) {
                throw \App\Libraries\Api\ApiException::noEncontrado('La clase');
            }
            $alumnos = $db->table('alumno_grupo ag')
                ->select('a.alumno_id, a.nombre, a.matricula, x.asistencia_id, x.estado, x.evidencia, x.registro_manual,
                          x.verificado_nfc, x.verificado_facial, x.fecha_hora_registro, x.motivo_manual, x.evento_id,
                          (SELECT t.uid FROM tarjeta_nfc t WHERE t.alumno_id = a.alumno_id AND t.activa = 1 LIMIT 1) AS uid')
                ->join('alumno a', 'a.alumno_id = ag.alumno_id AND a.activo = 1')
                ->join('asistencia x', 'x.alumno_id = a.alumno_id AND x.sesion_id = ' . (int) $sesionId, 'left')
                ->where('ag.grupo_id', $sesion['grupo_id'])
                ->orderBy('x.fecha_hora_registro IS NULL', 'ASC', false)->orderBy('x.fecha_hora_registro', 'ASC')->orderBy('a.nombre', 'ASC')
                ->get()->getResultArray();

            $resumen = ['total' => count($alumnos), 'presente' => 0, 'retardo' => 0, 'falta' => 0, 'justificada' => 0, 'sin_registro' => 0];
            foreach ($alumnos as &$a) {
                $a['estado'] ??= 'sin_registro';
                $resumen[$a['estado']] = ($resumen[$a['estado']] ?? 0) + 1;
            }

            return ['sesion' => $sesion, 'alumnos' => $alumnos, 'resumen' => $resumen];
        });
    }

    /**
     * Sesión "actual" para el panel en vivo: la que está en curso ahora,
     * o la siguiente del día, o la última que terminó.
     */
    public function actual(?int $profesorId = null, ?int $grupoId = null): ?array
    {
        $this->abrirSesionesDelDia();
        $hoy  = date('Y-m-d');
        $hora = date('H:i:s');

        return Tidb::run(static function (BaseConnection $db) use ($profesorId, $grupoId, $hoy, $hora) {
            $q = fn () => self::consultaSesiones($db)->where('s.fecha', $hoy)
                ->when($profesorId, static fn ($b) => $b->where('h.profesor_id', $profesorId))
                ->when($grupoId, static fn ($b) => $b->where('h.grupo_id', $grupoId));

            return $q()->where('h.hora_inicio <=', $hora)->where('h.hora_fin >', $hora)->orderBy('h.hora_inicio')->get(1)->getRowArray()
                ?? $q()->where('h.hora_inicio >', $hora)->orderBy('h.hora_inicio')->get(1)->getRowArray()
                ?? $q()->orderBy('h.hora_fin', 'DESC')->get(1)->getRowArray();
        });
    }

    public static function estadoPorHora(string $fecha, string $horaEntrada, array $sesion): string
    {
        $inicio = new DateTimeImmutable("{$fecha} {$sesion['hora_inicio']}");
        $entrada = new DateTimeImmutable("{$fecha} {$horaEntrada}");

        return $entrada <= $inicio->modify('+' . (int) $sesion['tolerancia_minutos'] . ' minutes') ? 'presente' : 'retardo';
    }
}
