<?php

namespace App\Services;

use App\Libraries\Data\Mongo;
use App\Libraries\Data\Tidb;
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use MongoDB\BSON\Document;
use MongoDB\Client;
use MongoDB\Database as MongoDatabase;
use RuntimeException;
use Throwable;

/**
 * Respaldos de las dos bases de datos.
 *
 * 1) MANUAL (botón en Configuración) → copia DENTRO de cada servicio:
 *      TiDB:    base nueva  <TIDB_DATABASE>_resp_AAAAMMDD_HHMMSS  con una copia de cada tabla.
 *      MongoDB: colecciones respaldo_AAAAMMDD_HHMMSS__<colección> en la misma base
 *               (así funciona aunque el usuario de Atlas solo tenga permiso sobre esa base).
 *    Se conservan las últimas RESPALDO_COPIAS_MAX copias (5 por defecto).
 *
 * 2) AUTOMÁTICO (worker, diario a RESPALDO_HORA) → archivos en el servidor:
 *      writable/respaldos/AAAA-MM-DD_HHMMSS/tidb.sql.gz
 *      writable/respaldos/AAAA-MM-DD_HHMMSS/mongo/<colección>.jsonl.gz   (Extended JSON)
 *    Se borran los que tengan más de RESPALDO_RETENCION_DIAS días (14 por defecto).
 *
 * 3) DESCARGA .sql (botón en Configuración) → archivo de TiDB que la administración
 *    guarda en su computadora. Se genera al momento y no se conserva en el servidor.
 *
 * Tolerancia a fallos: cada base se respalda por separado. Si una está caída,
 * la otra se respalda igual y el resultado queda como "parcial". El historial
 * se guarda en un archivo JSON (no depende de ninguna base de datos).
 *
 * Las operaciones de respaldo usan conexiones propias con tiempos límite
 * largos (120 s): las de la app (3 s) son para peticiones interactivas.
 */
class RespaldoService
{
    private const CACHE_SOLICITUD = 'respaldo_solicitud';
    private const CACHE_EN_CURSO  = 'respaldo_en_curso';
    private const PREFIJO_MONGO   = 'respaldo_';
    private const LOTE            = 500;
    private const LOTE_SQL        = 2000;

    private string $dir;

    public function __construct()
    {
        $this->dir = rtrim((string) (env('RESPALDO_DIR') ?: WRITEPATH . 'respaldos'), '/');
        if (! is_dir($this->dir)) {
            @mkdir($this->dir, 0775, true);
        }
    }

    // ================================================================ API / worker

    /** Registra una solicitud de respaldo manual; el worker la ejecuta en ≤ 10 s. */
    public function solicitarManual(string $usuario): array
    {
        if (cache(self::CACHE_EN_CURSO) || cache(self::CACHE_SOLICITUD)) {
            throw new \App\Libraries\Api\ApiException(409, 'respaldo_en_curso', 'Ya hay un respaldo en curso. Espera a que termine.');
        }
        $s = ['id' => date('Ymd_His'), 'solicitado_por' => $usuario, 'solicitado_en' => date(DATE_ATOM)];
        cache()->save(self::CACHE_SOLICITUD, $s, 3600);

        return $s;
    }

    /** Llamado por el worker en cada vuelta. */
    public function ejecutarPendientes(): array
    {
        $r = [];
        if ($s = cache(self::CACHE_SOLICITUD)) {
            cache()->delete(self::CACHE_SOLICITUD);
            $r['manual'] = $this->respaldoEnServicio('manual', $s['solicitado_por'] ?? 'sistema', $s['id'] ?? null)['estado'];
        }
        if ($this->tocaAutomatico()) {
            $r['automatico'] = $this->respaldoEnArchivos()['estado'];
        }

        return $r;
    }

    public function estado(): array
    {
        $hist = $this->historial();
        $ultimoAuto = null;
        foreach ($hist as $h) {
            if ($h['tipo'] === 'automatico') {
                $ultimoAuto = $h;
                break;
            }
        }

        return [
            'en_curso'   => cache(self::CACHE_EN_CURSO) ?: null,
            'solicitud'  => cache(self::CACHE_SOLICITUD) ?: null,
            'historial'  => array_slice($hist, 0, 30),
            'copias'     => $this->listarCopias(),
            'automatico' => [
                'hora'           => $this->horaAutomatica(),
                'retencion_dias' => $this->retencionDias(),
                'ultimo'         => $ultimoAuto,
                'proximo'        => $this->proximoAutomatico(),
                'archivos'       => $this->listarArchivos(),
            ],
            'copias_max' => $this->copiasMax(),
        ];
    }

    // ================================================================ copia en el servicio

    public function respaldoEnServicio(string $tipo, string $usuario, ?string $id = null): array
    {
        $id ??= date('Ymd_His');

        return $this->conCandado($tipo, $id, function () use ($tipo, $usuario, $id) {
            $reg = ['id' => $id, 'tipo' => $tipo, 'destino' => 'servicio', 'usuario' => $usuario,
                'inicio' => date(DATE_ATOM), 'bases' => []];

            $reg['bases']['tidb']  = $this->paso(fn () => $this->copiarTidb($id));
            $reg['bases']['mongo'] = $this->paso(fn () => $this->copiarMongo($id));

            return $this->cerrarRegistro($reg);
        });
    }

    private function copiarTidb(string $id): array
    {
        $db      = $this->conexionTidb();
        $origen  = $db->getDatabase();
        $destino = $origen . '_resp_' . $id;
        $tablas  = $this->tablasTidb($db, $origen);
        $db->query('CREATE DATABASE `' . $destino . '`');
        $filas = 0;
        foreach ($tablas as $t) {
            $db->query("CREATE TABLE `{$destino}`.`{$t}` LIKE `{$origen}`.`{$t}`");
            $db->query("INSERT INTO `{$destino}`.`{$t}` SELECT * FROM `{$origen}`.`{$t}`");
            $filas += $db->affectedRows();
        }
        $borradas = $this->podarCopiasTidb($db, $origen);
        $db->close();

        return ['ubicacion' => "base {$destino}", 'tablas' => count($tablas), 'registros' => $filas, 'copias_antiguas_borradas' => $borradas];
    }

    private function copiarMongo(string $id): array
    {
        $mdb   = $this->mongoLargo();
        $total = 0;
        $colls = $this->coleccionesOriginales($mdb);
        foreach ($colls as $c) {
            $total += $this->copiarColeccion($mdb, $c, self::PREFIJO_MONGO . $id . '__' . $c, false);
        }
        $borradas = $this->podarCopiasMongo($mdb);

        return ['ubicacion' => 'colecciones ' . self::PREFIJO_MONGO . $id . '__*', 'colecciones' => count($colls), 'documentos' => $total, 'copias_antiguas_borradas' => $borradas];
    }

    // ================================================================ archivos en el servidor

    public function respaldoEnArchivos(string $tipo = 'automatico', string $usuario = 'sistema'): array
    {
        $id = date('Ymd_His');

        return $this->conCandado($tipo, $id, function () use ($tipo, $usuario, $id) {
            $carpeta = $this->dir . '/' . date('Y-m-d_His');
            @mkdir($carpeta . '/mongo', 0775, true);
            $reg = ['id' => $id, 'tipo' => $tipo, 'destino' => 'archivos', 'usuario' => $usuario,
                'inicio' => date(DATE_ATOM), 'bases' => []];

            $reg['bases']['tidb']  = $this->paso(fn () => $this->volcarTidb($carpeta . '/tidb.sql.gz'));
            $reg['bases']['mongo'] = $this->paso(fn () => $this->volcarMongo($carpeta . '/mongo'));
            $reg['carpeta']        = basename($carpeta);
            $reg['podados']        = $this->podarArchivos();

            return $this->cerrarRegistro($reg);
        });
    }

    private function volcarTidb(string $archivo): array
    {
        $db = $this->conexionTidb();
        $gz = gzopen($archivo, 'wb6') ?: throw new RuntimeException('No se pudo crear ' . $archivo);
        try {
            $r = $this->volcadoSqlTidb($db, static fn (string $s) => gzwrite($gz, $s), 'mysql ... < tidb.sql (descomprimido)');
        } finally {
            gzclose($gz);
            $db->close();
        }

        return ['ubicacion' => basename(dirname($archivo)) . '/tidb.sql.gz', 'bytes' => filesize($archivo)] + $r;
    }

    /**
     * Genera un archivo .sql de TiDB para que la administración lo descargue y
     * conserve una copia local. Se escribe en un archivo temporal (no en memoria)
     * para que funcione aunque la base crezca. Quien llama debe borrar el archivo.
     *
     * @return array{archivo:string, nombre:string, tablas:int, registros:int}
     */
    public function archivoSqlParaDescargar(): array
    {
        $db  = $this->conexionTidb();
        $dir = WRITEPATH . 'tmp';
        if (! is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $archivo = tempnam($dir, 'tidb_') ?: throw new RuntimeException('No se pudo crear el archivo temporal.');
        $fh      = fopen($archivo, 'wb') ?: throw new RuntimeException('No se pudo escribir el archivo temporal.');
        try {
            $r = $this->volcadoSqlTidb($db, static fn (string $s) => fwrite($fh, $s), 'mysql -h <host> -u <usuario> -p <base> < este_archivo.sql');
        } catch (Throwable $e) {
            fclose($fh);
            @unlink($archivo);
            throw $e;
        } finally {
            $db->close();
        }
        fclose($fh);

        return ['archivo' => $archivo, 'nombre' => 'respaldo_tidb_' . date('Ymd_His') . '.sql'] + $r;
    }

    /** Escribe CREATE TABLE + INSERT de todas las tablas de la app, por lotes. */
    private function volcadoSqlTidb(BaseConnection $db, callable $escribir, string $comoRestaurar): array
    {
        $origen = $db->getDatabase();
        $escribir("-- Respaldo de TiDB `{$origen}` · " . date(DATE_ATOM) . "\n-- Restaurar: {$comoRestaurar}\n"
            . "SET FOREIGN_KEY_CHECKS=0;\n\n");
        $filas  = 0;
        $tablas = $this->tablasTidb($db, $origen);
        // Una sola consulta para todas las llaves primarias: con TiDB en la nube
        // cada viaje cuenta, y information_schema es lento.
        $pks = array_column($db->query("SELECT TABLE_NAME AS t, MIN(COLUMN_NAME) AS c FROM information_schema.KEY_COLUMN_USAGE
            WHERE TABLE_SCHEMA = ? AND CONSTRAINT_NAME = 'PRIMARY' AND ORDINAL_POSITION = 1 GROUP BY TABLE_NAME", [$origen])->getResultArray(), 'c', 't');
        foreach ($tablas as $t) {
            $create = $db->query("SHOW CREATE TABLE `{$t}`")->getRowArray();
            $escribir("DROP TABLE IF EXISTS `{$t}`;\n" . array_values($create)[1] . ";\n");
            $pk = $pks[$t] ?? null;
            for ($offset = 0; ; $offset += self::LOTE_SQL) {
                $rows = $db->query("SELECT * FROM `{$t}`" . ($pk ? " ORDER BY `{$pk}`" : '') . ' LIMIT ' . self::LOTE_SQL . ' OFFSET ' . $offset)->getResultArray();
                if (! $rows) {
                    break;
                }
                $cols = '`' . implode('`,`', array_keys($rows[0])) . '`';
                $vals = array_map(fn ($r) => '(' . implode(',', array_map(fn ($v) => $v === null ? 'NULL' : $db->escape($v), $r)) . ')', $rows);
                $escribir("INSERT INTO `{$t}` ({$cols}) VALUES\n" . implode(",\n", $vals) . ";\n");
                $filas += count($rows);
            }
            $escribir("\n");
        }
        $escribir("SET FOREIGN_KEY_CHECKS=1;\n");

        return ['tablas' => count($tablas), 'registros' => $filas];
    }

    private function volcarMongo(string $carpeta): array
    {
        $mdb   = $this->mongoLargo();
        $total = 0;
        $colls = $this->coleccionesOriginales($mdb);
        foreach ($colls as $c) {
            $gz = gzopen("{$carpeta}/{$c}.jsonl.gz", 'wb6');
            foreach ($mdb->selectCollection($c)->find([], ['typeMap' => ['root' => 'bson', 'document' => 'bson', 'array' => 'bson']]) as $doc) {
                gzwrite($gz, ($doc instanceof Document ? $doc : Document::fromPHP($doc))->toCanonicalExtendedJSON() . "\n");
                $total++;
            }
            gzclose($gz);
        }

        return ['ubicacion' => basename(dirname($carpeta)) . '/mongo/*.jsonl.gz', 'colecciones' => count($colls), 'documentos' => $total];
    }

    // ================================================================ restauración (solo CLI)

    /**
     * Restaura una copia hecha con el botón (respaldo en el servicio).
     * Antes de restaurar hace una copia de seguridad del estado actual.
     */
    public function restaurar(string $id, string $base): array
    {
        $previo = $this->respaldoEnServicio('previo_a_restauracion', 'cli');
        $r = ['copia_de_seguridad_previa' => $previo['id']];
        if (in_array($base, ['tidb', 'ambas'], true)) {
            $db      = $this->conexionTidb();
            $origen  = $db->getDatabase();
            $fuente  = $origen . '_resp_' . $id;
            $tablas  = $this->tablasTidb($db, $fuente);
            if (! $tablas) {
                throw new RuntimeException("No existe la copia de TiDB {$fuente}");
            }
            $db->query('SET FOREIGN_KEY_CHECKS=0');
            foreach ($tablas as $t) {
                $db->query("DELETE FROM `{$origen}`.`{$t}`");
                $db->query("INSERT INTO `{$origen}`.`{$t}` SELECT * FROM `{$fuente}`.`{$t}`");
            }
            $db->query('SET FOREIGN_KEY_CHECKS=1');
            $db->close();
            $r['tidb'] = count($tablas) . ' tablas restauradas';
        }
        if (in_array($base, ['mongo', 'ambas'], true)) {
            $mdb   = $this->mongoLargo();
            $pref  = self::PREFIJO_MONGO . $id . '__';
            $n     = 0;
            foreach ($mdb->listCollectionNames() as $c) {
                if (str_starts_with($c, $pref)) {
                    $this->copiarColeccion($mdb, $c, substr($c, strlen($pref)), true);
                    $n++;
                }
            }
            if (! $n) {
                throw new RuntimeException("No existe la copia de MongoDB {$pref}*");
            }
            $r['mongo'] = "{$n} colecciones restauradas";
        }
        Bitacora::registrar('restauracion_respaldo', 'respaldo ' . $id, "Restauración de {$base} desde el respaldo {$id}");

        return $r;
    }

    // ================================================================ listados

    public function listarCopias(): array
    {
        $out = ['tidb' => [], 'mongo' => [], 'errores' => []];
        try {
            $out['tidb'] = Tidb::run(function (BaseConnection $db) {
                $pref = $db->getDatabase() . '_resp_';

                return array_values(array_map(static fn ($r) => substr($r['n'], strlen($pref)),
                    $db->query('SELECT SCHEMA_NAME AS n FROM information_schema.SCHEMATA WHERE SCHEMA_NAME LIKE ? ORDER BY SCHEMA_NAME DESC',
                        [str_replace('_', '\_', $pref) . '%'])->getResultArray()));
            });
        } catch (Throwable) {
            $out['errores'][] = 'tidb';
        }
        try {
            $out['mongo'] = Mongo::run(function (MongoDatabase $mdb) {
                $ids = [];
                foreach ($mdb->listCollectionNames() as $c) {
                    if (preg_match('/^' . self::PREFIJO_MONGO . '(\d{8}_\d{6})__/', $c, $m)) {
                        $ids[$m[1]] = true;
                    }
                }
                krsort($ids);

                return array_keys($ids);
            });
        } catch (Throwable) {
            $out['errores'][] = 'mongo';
        }

        return $out;
    }

    public function listarArchivos(): array
    {
        $out = [];
        foreach (glob($this->dir . '/*', GLOB_ONLYDIR) ?: [] as $d) {
            $bytes = 0;
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($d, \FilesystemIterator::SKIP_DOTS)) as $f) {
                $bytes += $f->getSize();
            }
            $out[] = ['carpeta' => basename($d), 'bytes' => $bytes, 'fecha' => date(DATE_ATOM, filemtime($d))];
        }
        usort($out, static fn ($a, $b) => strcmp($b['carpeta'], $a['carpeta']));

        return $out;
    }

    public function historial(): array
    {
        $f = $this->dir . '/historial.json';

        return is_file($f) ? (json_decode((string) file_get_contents($f), true) ?: []) : [];
    }

    // ================================================================ internos

    private function conCandado(string $tipo, string $id, callable $fn): array
    {
        cache()->save(self::CACHE_EN_CURSO, ['id' => $id, 'tipo' => $tipo, 'desde' => date(DATE_ATOM)], 1800);
        try {
            return $fn();
        } finally {
            cache()->delete(self::CACHE_EN_CURSO);
        }
    }

    /** Ejecuta el respaldo de una base aislando sus errores. */
    private function paso(callable $fn): array
    {
        $t = microtime(true);
        try {
            return ['estado' => 'ok'] + $fn() + ['segundos' => round(microtime(true) - $t, 1)];
        } catch (Throwable $e) {
            log_message('error', '[respaldo] ' . $e->getMessage());

            $msg = $e->getMessage();
            if ($e instanceof \MongoDB\Driver\Exception\ConnectionException || str_contains($msg, 'No suitable servers')) {
                $msg = 'MongoDB no está disponible.';
            } elseif ($e instanceof \MongoDB\Driver\Exception\AuthenticationException) {
                $msg = 'MongoDB rechazó el usuario o la contraseña.';
            }

            return ['estado' => 'error', 'error' => mb_substr($msg, 0, 200), 'segundos' => round(microtime(true) - $t, 1)];
        }
    }

    private function cerrarRegistro(array $reg): array
    {
        $estados       = array_column($reg['bases'], 'estado');
        $reg['estado'] = ! in_array('error', $estados, true) ? 'ok' : (in_array('ok', $estados, true) ? 'parcial' : 'error');
        $reg['fin']    = date(DATE_ATOM);

        $hist = $this->historial();
        array_unshift($hist, $reg);
        @file_put_contents($this->dir . '/historial.json', json_encode(array_slice($hist, 0, 100), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), LOCK_EX);

        try {
            Bitacora::registrar('respaldo_' . $reg['tipo'], 'respaldo ' . $reg['id'], "Respaldo {$reg['tipo']} ({$reg['destino']}): {$reg['estado']}");
        } catch (Throwable) {
        }

        return $reg;
    }

    private function conexionTidb(): BaseConnection
    {
        if (! Tidb::disponible()) {
            throw new RuntimeException('TiDB no está disponible.');
        }
        @ini_set('mysqlnd.net_read_timeout', '120');
        @ini_set('default_socket_timeout', '120');
        $db = Database::connect('default', false);
        $db->initialize();
        if (! $db->connID) {
            throw new RuntimeException('No se pudo conectar a TiDB.');
        }

        return $db;
    }

    private function mongoLargo(): MongoDatabase
    {
        $c = new Client((string) env('MONGO_URI', 'mongodb://mongo:27017'), [
            'serverSelectionTimeoutMS' => (int) (env('MONGO_TIMEOUT_MS') ?: 3000),
            'connectTimeoutMS'         => 10000,
            'socketTimeoutMS'          => 120000,
            'appname'                  => 'asistencias-respaldo',
        ]);

        return $c->selectDatabase((string) env('MONGO_DATABASE', 'asistencias'));
    }

    private function tablasTidb(BaseConnection $db, string $schema): array
    {
        return array_column($db->query("SELECT TABLE_NAME AS t FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_TYPE = 'BASE TABLE' ORDER BY TABLE_NAME", [$schema])->getResultArray(), 't');
    }

    private function llavePrimaria(BaseConnection $db, string $schema, string $tabla): ?string
    {
        $r = $db->query("SELECT COLUMN_NAME AS c FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND CONSTRAINT_NAME = 'PRIMARY' ORDER BY ORDINAL_POSITION LIMIT 1", [$schema, $tabla])->getRowArray();

        return $r['c'] ?? null;
    }

    private function coleccionesOriginales(MongoDatabase $mdb): array
    {
        $c = array_values(array_filter(iterator_to_array($mdb->listCollectionNames(), false),
            static fn ($n) => ! str_starts_with($n, self::PREFIJO_MONGO) && ! str_starts_with($n, 'system.')));
        sort($c);

        return $c;
    }

    private function copiarColeccion(MongoDatabase $mdb, string $de, string $a, bool $vaciarDestino): int
    {
        $dest = $mdb->selectCollection($a);
        if ($vaciarDestino) {
            $dest->deleteMany([]);
        }
        $n = 0;
        $lote = [];
        foreach ($mdb->selectCollection($de)->find([], ['typeMap' => ['root' => 'bson', 'document' => 'bson', 'array' => 'bson']]) as $doc) {
            $lote[] = $doc;
            if (count($lote) >= self::LOTE) {
                $dest->insertMany($lote, ['ordered' => false]);
                $n += count($lote);
                $lote = [];
            }
        }
        if ($lote) {
            $dest->insertMany($lote, ['ordered' => false]);
            $n += count($lote);
        }
        if ($n === 0 && ! $vaciarDestino) {
            $mdb->createCollection($a); // deja constancia aunque esté vacía
        }

        return $n;
    }

    private function podarCopiasTidb(BaseConnection $db, string $origen): int
    {
        $pref   = $origen . '_resp_';
        $copias = array_column($db->query('SELECT SCHEMA_NAME AS n FROM information_schema.SCHEMATA WHERE SCHEMA_NAME LIKE ? ORDER BY SCHEMA_NAME DESC',
            [str_replace('_', '\_', $pref) . '%'])->getResultArray(), 'n');
        $borrar = array_slice($copias, $this->copiasMax());
        foreach ($borrar as $n) {
            if (preg_match('/^' . preg_quote($pref, '/') . '\d{8}_\d{6}$/', $n)) { // nunca toca otra base
                $db->query('DROP DATABASE `' . $n . '`');
            }
        }

        return count($borrar);
    }

    private function podarCopiasMongo(MongoDatabase $mdb): int
    {
        $porId = [];
        foreach ($mdb->listCollectionNames() as $c) {
            if (preg_match('/^' . self::PREFIJO_MONGO . '(\d{8}_\d{6})__/', $c, $m)) {
                $porId[$m[1]][] = $c;
            }
        }
        krsort($porId);
        $borrar = array_slice($porId, $this->copiasMax(), null, true);
        foreach ($borrar as $colls) {
            foreach ($colls as $c) {
                $mdb->dropCollection($c);
            }
        }

        return count($borrar);
    }

    private function podarArchivos(): int
    {
        $limite = time() - $this->retencionDias() * 86400;
        $n = 0;
        foreach (glob($this->dir . '/*', GLOB_ONLYDIR) ?: [] as $d) {
            if (preg_match('/^\d{4}-\d{2}-\d{2}_\d{6}$/', basename($d)) && filemtime($d) < $limite) {
                foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($d, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
                    $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
                }
                @rmdir($d);
                $n++;
            }
        }

        return $n;
    }

    private function tocaAutomatico(): bool
    {
        if (strtolower((string) env('RESPALDO_AUTOMATICO', '1')) === '0') {
            return false;
        }
        $hoy = date('Y-m-d');
        if (cache('respaldo_auto_ultimo') === $hoy || date('H:i') < $this->horaAutomatica()) {
            return false;
        }
        foreach ($this->historial() as $h) {
            if ($h['tipo'] === 'automatico' && str_starts_with($h['inicio'], $hoy)) {
                cache()->save('respaldo_auto_ultimo', $hoy, 86400 * 2);

                return false;
            }
        }
        cache()->save('respaldo_auto_ultimo', $hoy, 86400 * 2);

        return true;
    }

    private function proximoAutomatico(): ?string
    {
        if (strtolower((string) env('RESPALDO_AUTOMATICO', '1')) === '0') {
            return null;
        }
        $hoy = new \DateTimeImmutable('today ' . $this->horaAutomatica());
        $yaHoy = cache('respaldo_auto_ultimo') === date('Y-m-d');

        return ($yaHoy || $hoy < new \DateTimeImmutable() ? $hoy->modify('+1 day') : $hoy)->format(DATE_ATOM);
    }

    private function horaAutomatica(): string
    {
        $h = (string) (env('RESPALDO_HORA') ?: '03:00');

        return preg_match('/^\d{2}:\d{2}$/', $h) ? $h : '03:00';
    }

    private function retencionDias(): int
    {
        return max(1, (int) (env('RESPALDO_RETENCION_DIAS') ?: 14));
    }

    private function copiasMax(): int
    {
        return max(1, (int) (env('RESPALDO_COPIAS_MAX') ?: 5));
    }
}
