<?php

namespace App\Services;

use App\Libraries\Data\Mongo;
use App\Libraries\Data\Tidb;
use App\Libraries\Resilience\ServiceUnavailableException;
use CodeIgniter\Database\BaseConnection;
use MongoDB\BSON\ObjectId;
use Throwable;

/**
 * Escenario B: consolida en TiDB los eventos que llegaron mientras TiDB
 * estaba caído y quedaron en MongoDB con estado_consolidacion = "pendiente_consolidar".
 *
 * Se procesan en orden cronológico usando la marca de tiempo ORIGINAL de la
 * lectura, de modo que el horario, grupo y tolerancia se validan como si la
 * lectura se hubiera procesado en su momento (validación retroactiva).
 */
class ReconciliationService
{
    public function __construct(private ?AttendanceService $asistencias = null)
    {
        $this->asistencias ??= new AttendanceService();
    }

    /** @return array{consolidados:int, rechazados:int, pendientes:int} */
    public function procesar(int $lote = 100): array
    {
        $res = ['consolidados' => 0, 'rechazados' => 0, 'pendientes' => 0];
        if (! Tidb::breaker()->permite() || ! Mongo::breaker()->permite()) {
            return $res;
        }

        $eventos = Mongo::run(static fn ($db) => $db->selectCollection(Mongo::EVENTOS)->find(
            ['estado_consolidacion' => 'pendiente_consolidar'],
            ['sort' => ['marca_tiempo' => 1], 'limit' => $lote],
        )->toArray());

        foreach ($eventos as $doc) {
            $doc = EvidenceStore::aJson($doc);
            try {
                $this->consolidarUno($doc) ? $res['consolidados']++ : $res['rechazados']++;
            } catch (ServiceUnavailableException $e) {
                break; // alguna base volvió a caer; se reintenta en la siguiente vuelta
            } catch (Throwable $e) {
                log_message('error', "[reconciliacion] evento {$doc['id']}: " . $e->getMessage());
            }
        }

        $res['pendientes'] = $this->pendientes();
        if ($res['consolidados'] + $res['rechazados'] > 0) {
            log_message('info', "[reconciliacion] {$res['consolidados']} consolidados, {$res['rechazados']} rechazados");
        }

        return $res;
    }

    private function consolidarUno(array $doc): bool
    {
        $ts      = AttendanceService::fecha($doc['marca_tiempo']);
        $imagen  = isset($doc['imagen_base64']) ? base64_decode($doc['imagen_base64']) : null;
        $facial  = $doc['facial_previo'] ?? ['resultado' => 'sin_captura', 'sujeto' => null, 'similitud' => null];

        // Si en su momento CompreFace tampoco estaba, se intenta ahora.
        if ($facial['resultado'] === 'servicio_no_disponible' && $imagen) {
            $facial = $this->asistencias->verificarRostro($imagen);
        }
        // En la reconciliación no se puede pedir al alumno que reintente.
        $e = [
            'identificador_unico' => $doc['identificador_unico'], 'uid' => $doc['uid_tarjeta'] ?? null,
            'matricula' => $doc['matricula'] ?? null,
            'dispositivo' => $doc['dispositivo'], 'sensor_id' => $doc['sensor_id'] ?? null,
            'marca_tiempo' => $doc['marca_tiempo'], 'intensidad_senal' => $doc['intensidad_senal'] ?? null,
            'tipo_movimiento' => $doc['tipo_movimiento'] ?? 'entrada', 'origen' => 'reconciliacion',
        ];

        $d = Tidb::transaccion(fn (BaseConnection $db) => $this->asistencias->evaluarYConsolidar($db, $e, $ts, $doc['id'], $facial));
        if ($d['resultado'] === 'reintentar') {
            $d['resultado'] = 'rechazada';
        }

        if (! empty($d['duplicado'])) {
            // Ya se había consolidado (p. ej. el worker se detuvo antes de marcarlo).
            Mongo::run(static fn ($db) => $db->selectCollection(Mongo::EVENTOS)->updateOne(
                ['_id' => new ObjectId($doc['id'])],
                ['$set' => ['estado_consolidacion' => 'consolidado', 'asistencia_id' => $d['asistencia_id']], '$unset' => ['imagen_base64' => '']],
            ));

            return true;
        }

        $this->asistencias->guardarEvidencia($e, $ts, $doc['id'], $facial, $d, $imagen);

        if ($d['asistencia_id'] && ! empty($d['sesion']['sesion_id'])) {
            \App\Libraries\Realtime\Publisher::publicar('sesion:' . $d['sesion']['sesion_id'], 'asistencia', [
                'alumno_id' => $d['alumno']['alumno_id'], 'estado' => $d['estado'], 'evidencia' => $d['evidencia'], 'reconciliado' => true,
            ]);
        }

        return (bool) $d['asistencia_id'];
    }

    public function pendientes(): int
    {
        try {
            return Mongo::run(static fn ($db) => $db->selectCollection(Mongo::EVENTOS)->countDocuments(['estado_consolidacion' => 'pendiente_consolidar']));
        } catch (Throwable) {
            return -1;
        }
    }
}
