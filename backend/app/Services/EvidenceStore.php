<?php

namespace App\Services;

use App\Libraries\Data\Mongo;
use App\Libraries\Data\Tidb;
use App\Libraries\Resilience\ServiceUnavailableException;
use CodeIgniter\Database\BaseConnection;
use MongoDB\BSON\ObjectId;
use MongoDB\BSON\UTCDateTime;
use Throwable;

/**
 * Guarda documentos de evidencia/trazabilidad en MongoDB con RESPALDO
 * automático en la tabla outbox_eventos de TiDB.
 *
 *   guardar() ─┬─> MongoDB disponible  -> upsert idempotente en la colección
 *              └─> MongoDB caído       -> fila en outbox_eventos (estado pendiente)
 *                                         y el worker la reenvía al volver (OutboxProcessor)
 *
 * Si AMBAS bases están caídas se lanza ServiceUnavailableException y quien
 * llama decide (la estación conserva el evento en su cola SQLite).
 *
 * Los documentos se identifican con un _id determinista (ver idDeterminista)
 * para que reenviar el mismo evento nunca cree duplicados.
 */
class EvidenceStore
{
    /** Mapea el "tipo" del outbox a la colección de MongoDB. */
    public const COLECCIONES = [
        'evento_lectura' => Mongo::EVENTOS,
        'verificacion'   => Mongo::VERIFICACION,
        'bitacora'       => Mongo::BITACORA,
        'alerta'         => Mongo::ALERTAS,
        'telemetria'     => Mongo::TELEMETRIA,
    ];

    /** ObjectId (24 hex) derivado del identificador único: mismo evento => mismo _id. */
    public static function idDeterminista(string $identificadorUnico): string
    {
        return substr(sha1($identificadorUnico), 0, 24);
    }

    /**
     * @param string $tipo  clave de COLECCIONES
     * @param array  $doc   documento; debe incluir 'identificador_unico'. Las
     *                      fechas van como string ISO-8601 en campos que
     *                      empiezan por 'marca_tiempo' o 'fecha'.
     * @return string 'mongo' | 'outbox'  dónde quedó guardado
     */
    public static function guardar(string $tipo, array $doc, ?int $asistenciaId = null, ?BaseConnection $db = null): string
    {
        $doc['_id'] ??= self::idDeterminista($tipo . '|' . $doc['identificador_unico']);

        try {
            self::escribirEnMongo($tipo, $doc);

            return 'mongo';
        } catch (ServiceUnavailableException $e) {
            if ($e->servicio !== 'mongo') {
                throw $e;
            }
            // Escenario A: MongoDB caído -> cola de salida en TiDB.
            self::encolar($tipo, $doc, $asistenciaId, $db);

            return 'outbox';
        }
    }

    /** Inserta/actualiza el documento en MongoDB (idempotente por _id). */
    public static function escribirEnMongo(string $tipo, array $doc): void
    {
        $coleccion = self::COLECCIONES[$tipo] ?? throw new \InvalidArgumentException("Tipo de evidencia desconocido: {$tipo}");
        $bson      = self::aBson($doc);

        Mongo::run(static function ($mdb) use ($coleccion, $bson): void {
            $mdb->selectCollection($coleccion)->replaceOne(['_id' => $bson['_id']], $bson, ['upsert' => true]);
        });
    }

    public static function encolar(string $tipo, array $doc, ?int $asistenciaId = null, ?BaseConnection $db = null): void
    {
        $fila = [
            'asistencia_id'       => $asistenciaId,
            'tipo'                => $tipo,
            'payload'             => json_encode($doc, JSON_UNESCAPED_UNICODE),
            'estado'              => 'pendiente',
            'intentos'            => 0,
            'orden_procesamiento' => (int) round(microtime(true) * 1_000_000),
            'identificador_unico' => mb_substr((string) $doc['identificador_unico'], 0, 100),
            'fecha_creacion'      => date('Y-m-d H:i:s'),
        ];
        $insert = static function (BaseConnection $c) use ($fila): void {
            // INSERT IGNORE: si ya estaba encolado (reintento), no se duplica.
            $c->table('outbox_eventos')->ignore(true)->insert($fila);
        };

        $db ? $insert($db) : Tidb::run($insert);
        log_message('notice', "[outbox] {$tipo} {$fila['identificador_unico']} encolado (MongoDB no disponible)");
    }

    /** Convierte fechas ISO a UTCDateTime y _id a ObjectId. */
    public static function aBson(array $doc): array
    {
        foreach ($doc as $k => $v) {
            if ($k === '_id' && is_string($v) && preg_match('/^[a-f0-9]{24}$/', $v)) {
                $doc[$k] = new ObjectId($v);
            } elseif ($k === 'evento_id' && is_string($v) && preg_match('/^[a-f0-9]{24}$/', $v)) {
                $doc[$k] = new ObjectId($v);
            } elseif (is_string($v) && (str_starts_with($k, 'marca_tiempo') || str_starts_with($k, 'fecha'))) {
                try {
                    $doc[$k] = new UTCDateTime((new \DateTimeImmutable($v))->getTimestamp() * 1000);
                } catch (Throwable) {
                }
            }
        }

        return $doc;
    }

    /** Convierte un documento leído de Mongo a JSON-friendly. */
    public static function aJson(array $doc): array
    {
        foreach ($doc as $k => $v) {
            if ($v instanceof ObjectId) {
                $doc[$k] = (string) $v;
            } elseif ($v instanceof UTCDateTime) {
                $doc[$k] = $v->toDateTime()->setTimezone(new \DateTimeZone(app_timezone()))->format(DATE_ATOM);
            } elseif (is_array($v)) {
                $doc[$k] = self::aJson($v);
            }
        }
        if (isset($doc['_id'])) {
            $doc['id'] = $doc['_id'];
            unset($doc['_id']);
        }

        return $doc;
    }
}
