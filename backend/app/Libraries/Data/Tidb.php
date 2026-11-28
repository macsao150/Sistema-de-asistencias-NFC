<?php

namespace App\Libraries\Data;

use App\Libraries\Resilience\CircuitBreaker;
use App\Libraries\Resilience\ServiceUnavailableException;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\Exceptions\DatabaseException;
use Config\Database;
use Throwable;

/**
 * Puerta de acceso ÚNICA a TiDB Cloud (base relacional, compatible con MySQL).
 *
 * Ningún controlador ni servicio debe llamar a db_connect() directamente:
 * siempre se usa Tidb::db() o Tidb::run(). Así se garantiza que:
 *
 *  1. Se respete el cortacircuitos 'tidb' (si está abierto se responde 503 al
 *     instante, sin esperar).
 *  2. La conexión tenga tiempo límite de 3 s (TIDB_TIMEOUT). CodeIgniter fija
 *     el connect timeout de mysqli en 10 s, por eso antes de conectar se hace
 *     una sonda TCP con el tiempo límite configurado y se ajusta
 *     mysqlnd.net_read_timeout para las lecturas.
 *  3. Cualquier pérdida de conexión se traduzca en ServiceUnavailableException('tidb'),
 *     que el manejador global convierte en HTTP 503 { servicio: "tidb" }.
 *
 * Para conectar otra base MySQL/TiDB basta con cambiar las variables TIDB_* del
 * archivo .env (ver docs/03-conectar-bases-de-datos-y-servicios.md).
 */
class Tidb
{
    public const SERVICIO = 'tidb';

    private static ?BaseConnection $conn = null;

    /** Códigos de error de MySQL/mysqlnd que indican caída de servidor o red. */
    private const CODIGOS_CONEXION = [1040, 1053, 1205, 2002, 2003, 2005, 2006, 2013, 2026, 2055, 8027, 9001, 9002, 9005];

    public static function breaker(): CircuitBreaker
    {
        return CircuitBreaker::para(self::SERVICIO);
    }

    /** Devuelve la conexión lista para usar o lanza ServiceUnavailableException. */
    public static function db(): BaseConnection
    {
        if (self::$conn !== null && self::$conn->connID) {
            return self::$conn;
        }

        return self::breaker()->ejecutar(static function () {
            $timeout = (int) (env('TIDB_TIMEOUT') ?: 3);
            @ini_set('mysqlnd.net_read_timeout', (string) $timeout);
            @ini_set('default_socket_timeout', (string) $timeout);

            self::sondaTcp($timeout);

            $conn = Database::connect('default');
            $conn->initialize();
            if (! $conn->connID) {
                throw new ServiceUnavailableException(self::SERVICIO, 'No se pudo conectar a TiDB');
            }

            return self::$conn = $conn;
        }, [self::class, 'esFalloDeConexion']);
    }

    /**
     * Ejecuta $fn(BaseConnection) protegido por el cortacircuitos. Si la
     * conexión se pierde a mitad de la operación se registra el fallo.
     *
     * @template T
     * @param callable(BaseConnection): T $fn
     * @return T
     */
    public static function run(callable $fn)
    {
        $db = self::db();

        try {
            return $fn($db);
        } catch (Throwable $e) {
            if (self::esFalloDeConexion($e)) {
                self::breaker()->registrarFallo($e->getMessage());
                self::reset();

                throw new ServiceUnavailableException(self::SERVICIO, 'Se perdió la conexión con TiDB', $e);
            }

            throw $e;
        }
    }

    /**
     * Ejecuta $fn dentro de una transacción. Si algo falla se hace rollback.
     *
     * @template T
     * @param callable(BaseConnection): T $fn
     * @return T
     */
    public static function transaccion(callable $fn)
    {
        return self::run(static function (BaseConnection $db) use ($fn) {
            $db->transException(true)->transBegin();

            try {
                $r = $fn($db);
                $db->transCommit();

                return $r;
            } catch (Throwable $e) {
                try {
                    $db->transRollback();
                } catch (Throwable) {
                    // Si la conexión murió el rollback también falla; TiDB
                    // descarta la transacción abierta por su cuenta.
                }

                throw $e;
            }
        });
    }

    /** Health check: 'ok' | 'caido'. No espera si el circuito está abierto. */
    public static function salud(): string
    {
        if (! self::breaker()->permite()) {
            return 'caido';
        }

        try {
            self::run(static fn (BaseConnection $db) => $db->query('SELECT 1')->getRow());
            self::breaker()->registrarExito();

            return 'ok';
        } catch (Throwable $e) {
            return 'caido';
        }
    }

    public static function disponible(): bool
    {
        return self::breaker()->permite() && self::salud() === 'ok';
    }

    public static function reset(): void
    {
        try {
            self::$conn?->close();
        } catch (Throwable) {
        }
        self::$conn = null;
    }

    public static function esFalloDeConexion(Throwable $e): bool
    {
        if ($e instanceof ServiceUnavailableException) {
            return true;
        }
        for ($x = $e; $x !== null; $x = $x->getPrevious()) {
            if ($x instanceof \mysqli_sql_exception && in_array($x->getCode(), self::CODIGOS_CONEXION, true)) {
                return true;
            }
            $msg = strtolower($x->getMessage());
            foreach (['gone away', 'lost connection', 'connection refused', 'timed out', 'unable to connect',
                'no route to host', 'network is unreachable', 'getaddrinfo', 'name or service not known',
                'unknown mysql server host', 'connection reset', 'broken pipe', 'php_network', 'error while reading'] as $p) {
                if (str_contains($msg, $p)) {
                    return true;
                }
            }
            if ($x instanceof DatabaseException && str_contains($msg, 'unable to connect')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Sonda TCP previa con tiempo límite corto. Prueba el host principal y,
     * si existe, el host de respaldo (TIDB_FAILOVER_HOST). Si ninguno responde
     * se falla en <= $timeout segundos en lugar de los 10 s de mysqli.
     */
    private static function sondaTcp(int $timeout): void
    {
        $cfg   = config(Database::class)->default;
        $hosts = [[$cfg['hostname'], (int) $cfg['port']]];
        foreach ($cfg['failover'] ?? [] as $f) {
            $hosts[] = [$f['hostname'], (int) ($f['port'] ?? 4000)];
        }
        $errores = [];
        foreach ($hosts as [$h, $p]) {
            $fp = @fsockopen($h, $p, $errno, $errstr, $timeout);
            if ($fp) {
                fclose($fp);

                return;
            }
            $errores[] = "{$h}:{$p} ({$errstr})";
        }

        throw new ServiceUnavailableException(self::SERVICIO, 'TiDB inalcanzable: ' . implode(', ', $errores));
    }
}
