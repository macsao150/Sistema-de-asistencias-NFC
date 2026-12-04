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
     * El archivo se ENVÍA MIENTRAS SE GENERA (por partes). Así el navegador recibe
     * datos desde el primer segundo y ni Nginx, ni Render, ni el navegador cortan
     * por tiempo de espera aunque TiDB en la nube tarde. Si TiDB está caído se
     * responde 503 con el formato de error de siempre, antes de enviar nada.
     */
    public function descargarSql()
    {
        if (! Tidb::disponible()) {
            throw new ServiceUnavailableException('tidb', 'TiDB no está disponible. Intenta descargar el respaldo cuando se restablezca.');
        }
        try {
            $volcar = (new RespaldoService())->preparaDescargaSql();
        } catch (Throwable $e) {
            log_message('error', '[respaldo] descarga .sql: ' . $e->getMessage());

            throw new ServiceUnavailableException('tidb', 'No se pudo conectar a TiDB para generar el archivo. Intenta de nuevo en unos segundos.');
        }

        @set_time_limit(600);
        @ignore_user_abort(false);
        $nombre = 'respaldo_tidb_' . date('Ymd_His') . '.sql';
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: application/sql; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $nombre . '"');
        header('Cache-Control: no-store');
        header('X-Accel-Buffering: no'); // Nginx: no acumular, enviar conforme llega
        flush();

        $r = null;
        try {
            $r = $volcar(static function (string $s): void {
                echo $s;
                flush();
            });
        } catch (Throwable $e) {
            log_message('error', '[respaldo] descarga .sql interrumpida: ' . $e->getMessage());
            echo "\n-- ERROR: la conexión con TiDB se interrumpió. Este archivo está INCOMPLETO; vuelve a descargarlo.\n";
            flush();
        }

        if ($r) {
            try {
                Bitacora::registrar('descarga_respaldo_sql', $nombre, "Descarga de respaldo .sql ({$r['tablas']} tablas, {$r['registros']} registros)");
            } catch (Throwable) {
                // La bitácora no debe afectar la descarga.
            }
        }

        // Todo ya se envió; CodeIgniter no tiene nada más que mandar.
        return $this->response->setBody('');
    }
}
