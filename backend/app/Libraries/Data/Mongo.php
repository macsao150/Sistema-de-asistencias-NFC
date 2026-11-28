<?php

namespace App\Libraries\Data;

use App\Libraries\Resilience\CircuitBreaker;
use App\Libraries\Resilience\ServiceUnavailableException;
use MongoDB\Client;
use MongoDB\Collection;
use MongoDB\Database;
use MongoDB\Driver\Exception\BulkWriteException;
use MongoDB\Driver\Exception\ConnectionException;
use MongoDB\Driver\Exception\ConnectionTimeoutException;
use MongoDB\Driver\Exception\RuntimeException as MongoRuntimeException;
use MongoDB\Driver\Exception\ServerException;
use Throwable;

/**
 * Puerta de acceso ÚNICA a MongoDB Atlas (base documental).
 *
 * Colecciones (según el diagrama E-R revisado):
 *   evento_lectura_nfc   cada intento de registro (NFC + resultado final)
 *   verificacion_facial  resultado de CompreFace por evento
 *   bitacora_auditoria   cambios manuales y administrativos
 *   telemetria_sensor    latidos (heartbeats) y errores de estaciones
 *   alerta               suplantación, tarjeta no asignada, fallas, etc.
 *
 * Todas las operaciones pasan por el cortacircuitos 'mongo' y tienen tiempo
 * límite de 3 s (MONGO_TIMEOUT_MS). Si MongoDB no responde se lanza
 * ServiceUnavailableException('mongo'); los servicios que escriben evidencia
 * la capturan y usan la cola outbox_eventos de TiDB (ver EvidenceStore).
 */
class Mongo
{
    public const SERVICIO = 'mongo';

    public const EVENTOS       = 'evento_lectura_nfc';
    public const VERIFICACION  = 'verificacion_facial';
    public const BITACORA      = 'bitacora_auditoria';
    public const TELEMETRIA    = 'telemetria_sensor';
    public const ALERTAS       = 'alerta';

    private static ?Client $client = null;

    public static function breaker(): CircuitBreaker
    {
        return CircuitBreaker::para(self::SERVICIO);
    }

    private static function client(): Client
    {
        if (self::$client === null) {
            $ms = (int) (env('MONGO_TIMEOUT_MS') ?: 3000);
            self::$client = new Client((string) env('MONGO_URI', 'mongodb://mongo:27017'), [
                'serverSelectionTimeoutMS' => $ms,
                'connectTimeoutMS'         => $ms,
                'socketTimeoutMS'          => $ms,
                'retryWrites'              => true,
                'appname'                  => 'asistencias-backend',
            ], [
                // Devuelve arrays PHP en lugar de objetos BSON.
                'typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array'],
            ]);
        }

        return self::$client;
    }

    public static function database(): Database
    {
        return self::client()->selectDatabase((string) env('MONGO_DATABASE', 'asistencias'));
    }

    public static function coleccion(string $nombre): Collection
    {
        return self::database()->selectCollection($nombre);
    }

    /**
     * Ejecuta $fn(Database) protegido por cortacircuitos.
     *
     * @template T
     * @param callable(Database): T $fn
     * @return T
     */
    public static function run(callable $fn)
    {
        return self::breaker()->ejecutar(static fn () => $fn(self::database()), [self::class, 'esFalloDeConexion']);
    }

    public static function salud(): string
    {
        if (! self::breaker()->permite()) {
            return 'caido';
        }

        try {
            self::run(static fn (Database $db) => $db->command(['ping' => 1]));

            return 'ok';
        } catch (Throwable) {
            return 'caido';
        }
    }

    public static function esFalloDeConexion(Throwable $e): bool
    {
        if ($e instanceof BulkWriteException) {
            // Llave duplicada (E11000) = idempotencia, no caída del servicio.
            return false;
        }

        return $e instanceof ConnectionException
            || $e instanceof ConnectionTimeoutException
            || ($e instanceof MongoRuntimeException && ! $e instanceof ServerException
                && str_contains(strtolower($e->getMessage()), 'no suitable servers'))
            || $e instanceof ServiceUnavailableException;
    }

    public static function esLlaveDuplicada(Throwable $e): bool
    {
        return str_contains($e->getMessage(), 'E11000');
    }

    /** Crea los índices (idempotente). Se ejecuta con: php spark mongo:indices */
    public static function crearIndices(): void
    {
        self::run(static function (Database $db): void {
            $db->selectCollection(self::EVENTOS)->createIndex(['identificador_unico' => 1], ['unique' => true]);
            $db->selectCollection(self::EVENTOS)->createIndex(['estado_consolidacion' => 1, 'marca_tiempo' => 1]);
            $db->selectCollection(self::EVENTOS)->createIndex(['uid_tarjeta' => 1, 'marca_tiempo' => -1]);
            $db->selectCollection(self::VERIFICACION)->createIndex(['evento_id' => 1], ['unique' => true]);
            $db->selectCollection(self::BITACORA)->createIndex(['marca_tiempo' => -1]);
            $db->selectCollection(self::BITACORA)->createIndex(['identificador_unico' => 1], ['unique' => true, 'sparse' => true]);
            $db->selectCollection(self::TELEMETRIA)->createIndex(['sensor_id' => 1, 'marca_tiempo' => -1]);
            $db->selectCollection(self::ALERTAS)->createIndex(['atendida' => 1, 'marca_tiempo' => -1]);
            $db->selectCollection(self::ALERTAS)->createIndex(['identificador_unico' => 1], ['unique' => true, 'sparse' => true]);
        });
    }
}
