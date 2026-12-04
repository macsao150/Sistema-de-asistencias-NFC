<?php

namespace App\Controllers\Api;

use App\Libraries\Auth\Contexto;
use App\Libraries\Data\Tidb;
use App\Libraries\Resilience\ServiceUnavailableException;
use App\Services\Bitacora;
use App\Services\RespaldoService;
use Throwable;

/**
 * Respaldos (solo administración).
 *   GET  /api/respaldos  estado, historial, copias en cada servicio y archivos del respaldo diario
 *   POST /api/respaldos  pide un respaldo manual; lo ejecuta el worker en ≤ 10 s (respuesta 202)
 *   GET  /api/respaldos/descargar.sql  archivo .sql de TiDB para guardarlo en la computadora
 *
 * No depende de que las bases estén arriba: el historial vive en un archivo y
 * la solicitud en la caché, así que la pantalla siempre puede mostrar el estado.
 */
class RespaldosController extends BaseApiController
{
    public function index()
    {
        return $this->ok((new RespaldoService())->estado());
    }

    public function crear()
    {
        $s = (new RespaldoService())->solicitarManual((string) (Contexto::$usuario['nombre'] ?? 'administración'));

        return $this->ok($s + ['mensaje' => 'Respaldo solicitado. Se creará en TiDB y MongoDB en unos segundos.'], 202);
    }

    /**
     * GET /api/respaldos/descargar.sql
     * Genera el .sql al momento y lo envía. Si TiDB está caído responde 503 con
     * el formato de error de siempre, y la pantalla lo explica sin romperse.
     */
    public function descargarSql()
    {
        if (! Tidb::disponible()) {
            throw new ServiceUnavailableException('tidb', 'TiDB no está disponible. Intenta descargar el respaldo cuando se restablezca.');
        }
        try {
            $r = (new RespaldoService())->archivoSqlParaDescargar();
        } catch (ServiceUnavailableException $e) {
            throw $e;
        } catch (Throwable $e) {
            log_message('error', '[respaldo] descarga .sql: ' . $e->getMessage());

            throw new ServiceUnavailableException('tidb', 'No se pudo generar el archivo .sql. Intenta de nuevo en unos segundos.');
        }

        try {
            Bitacora::registrar('descarga_respaldo_sql', $r['nombre'], "Descarga de respaldo .sql ({$r['tablas']} tablas, {$r['registros']} registros)");
        } catch (Throwable) {
            // La bitácora no debe impedir la descarga.
        }

        $contenido = file_get_contents($r['archivo']);
        @unlink($r['archivo']);

        return $this->response->setHeader('Content-Type', 'application/sql; charset=utf-8')
            ->setHeader('Content-Disposition', 'attachment; filename="' . $r['nombre'] . '"')
            ->setHeader('Cache-Control', 'no-store')
            ->setBody($contenido);
    }
}
