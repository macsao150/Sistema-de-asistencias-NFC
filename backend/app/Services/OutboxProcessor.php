<?php

namespace App\Services;

use App\Libraries\Data\Mongo;
use App\Libraries\Data\Tidb;
use App\Libraries\Resilience\ServiceUnavailableException;
use CodeIgniter\Database\BaseConnection;
use Throwable;

/**
 * Vacía la cola outbox_eventos (TiDB) hacia MongoDB cuando MongoDB vuelve.
 *
 *  - Procesa en ORDEN (orden_procesamiento = microsegundos de creación).
 *  - Es idempotente: cada documento lleva su _id determinista y se escribe
 *    con upsert, así que reenviar dos veces no duplica nada.
 *  - Si MongoDB vuelve a caer a mitad del proceso se detiene y lo retoma en
 *    la siguiente vuelta del worker.
 *  - Tras 10 intentos fallidos por errores de datos (no de conexión) la fila
 *    pasa a estado "error" para revisión manual (ver docs/05-operacion.md).
 */
class OutboxProcessor
{
    public const MAX_INTENTOS = 10;

    /** @return array{enviados:int, errores:int, pendientes:int} */
    public function vaciar(int $lote = 200): array
    {
        $enviados = 0;
        $errores  = 0;

        if (! Mongo::breaker()->permite()) {
            return ['enviados' => 0, 'errores' => 0, 'pendientes' => $this->pendientes()];
        }

        $filas = Tidb::run(static fn (BaseConnection $db) => $db->table('outbox_eventos')
            ->where('estado', 'pendiente')->orderBy('orden_procesamiento', 'ASC')->orderBy('outbox_id', 'ASC')
            ->get($lote)->getResultArray());

        foreach ($filas as $f) {
            try {
                EvidenceStore::escribirEnMongo($f['tipo'], json_decode($f['payload'], true));
                Tidb::run(static fn (BaseConnection $db) => $db->table('outbox_eventos')
                    ->where('outbox_id', $f['outbox_id'])->update(['estado' => 'enviado', 'intentos' => $f['intentos'] + 1, 'ultimo_error' => null]));
                $enviados++;
            } catch (ServiceUnavailableException $e) {
                if ($e->servicio === 'mongo') {
                    break; // MongoDB cayó otra vez: se reintenta en la próxima vuelta.
                }

                throw $e;
            } catch (Throwable $e) {
                $errores++;
                $intentos = $f['intentos'] + 1;
                Tidb::run(static fn (BaseConnection $db) => $db->table('outbox_eventos')->where('outbox_id', $f['outbox_id'])->update([
                    'intentos' => $intentos, 'ultimo_error' => mb_substr($e->getMessage(), 0, 250),
                    'estado'   => $intentos >= self::MAX_INTENTOS ? 'error' : 'pendiente',
                ]));
            }
        }

        if ($enviados > 0) {
            log_message('info', "[outbox] {$enviados} evento(s) sincronizados con MongoDB");
        }

        return ['enviados' => $enviados, 'errores' => $errores, 'pendientes' => $this->pendientes()];
    }

    public function pendientes(): int
    {
        try {
            return Tidb::run(static fn (BaseConnection $db) => $db->table('outbox_eventos')->where('estado', 'pendiente')->countAllResults());
        } catch (Throwable) {
            return -1;
        }
    }

    /** Borra filas ya enviadas con más de N días. */
    public function purgar(int $dias = 7): void
    {
        Tidb::run(static fn (BaseConnection $db) => $db->table('outbox_eventos')
            ->where('estado', 'enviado')->where('fecha_creacion <', date('Y-m-d H:i:s', strtotime("-{$dias} days")))->delete());
    }
}
