<?php

namespace App\Services;

use App\Libraries\Auth\Contexto;
use App\Libraries\Realtime\Publisher;
use CodeIgniter\Database\BaseConnection;
use Throwable;

/**
 * Bitácora de auditoría (colección bitacora_auditoria) y alertas (colección alerta).
 *
 * Ambas se escriben con EvidenceStore, así que si MongoDB está caído quedan
 * en outbox_eventos y se sincronizan después. Nunca interrumpen la operación
 * principal: si no se pueden guardar en ningún lado se escribe en el log.
 */
class Bitacora
{
    public static function registrar(
        string $accion,
        string $entidad,
        string $detalle,
        ?string $motivo = null,
        ?int $asistenciaId = null,
        mixed $antes = null,
        mixed $despues = null,
        ?BaseConnection $db = null,
    ): void {
        $ahora = date(DATE_ATOM);
        $doc   = [
            'identificador_unico' => 'bit|' . bin2hex(random_bytes(8)) . '|' . $ahora,
            'usuario_id'          => Contexto::usuarioId(),
            'usuario_nombre'      => Contexto::$usuario['nombre'] ?? 'sistema',
            'asistencia_id'       => $asistenciaId,
            'accion'              => $accion,
            'entidad_afectada'    => $entidad,
            'motivo'              => $motivo,
            'detalle'             => $detalle,
            'valor_anterior'      => $antes,
            'valor_nuevo'         => $despues,
            'marca_tiempo'        => $ahora,
        ];

        try {
            EvidenceStore::guardar('bitacora', $doc, $asistenciaId, $db);
        } catch (Throwable $e) {
            log_message('critical', '[bitacora] NO se pudo guardar en Mongo ni en outbox: ' . json_encode($doc, JSON_UNESCAPED_UNICODE));
        }
    }

    /**
     * @param string $tipo suplantacion | tarjeta_no_asignada | tarjeta_bloqueada | falla_hardware | inasistencia_recurrente | sensor_sin_conexion
     */
    public static function alerta(string $tipo, string $mensaje, ?int $sensorId = null, ?int $alumnoId = null, ?string $identificador = null, ?BaseConnection $db = null): void
    {
        $ahora = date(DATE_ATOM);
        $doc   = [
            'identificador_unico' => $identificador ?? ('alerta|' . $tipo . '|' . bin2hex(random_bytes(6))),
            'tipo'                => $tipo,
            'sensor_id'           => $sensorId,
            'alumno_id'           => $alumnoId,
            'mensaje'             => $mensaje,
            'atendida'            => false,
            'marca_tiempo'        => $ahora,
        ];

        try {
            EvidenceStore::guardar('alerta', $doc, null, $db);
        } catch (Throwable $e) {
            log_message('critical', '[alerta] NO se pudo guardar: ' . json_encode($doc, JSON_UNESCAPED_UNICODE));
        }
        Publisher::publicar('global', 'alerta', ['tipo' => $tipo, 'mensaje' => $mensaje, 'marca_tiempo' => $ahora]);
    }
}
