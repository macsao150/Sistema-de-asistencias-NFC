<?php

namespace App\Commands;

use App\Libraries\Data\Tidb;
use App\Services\HealthService;
use App\Services\OutboxProcessor;
use App\Services\ReconciliationService;
use App\Services\SessionService;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Throwable;

/**
 * Proceso en segundo plano (contenedor "worker").
 *
 *   php spark worker:run            bucle infinito (cada WORKER_INTERVAL s, 10 por defecto)
 *   php spark worker:run --una-vez  una sola vuelta (útil para cron o pruebas)
 *
 * En cada vuelta, y cada tarea aislada en su propio try/catch para que la
 * caída de una base no detenga las demás:
 *   1. Health check (actualiza base_datos.estado_salud y avisa por WebSocket).
 *   2. Vacía outbox_eventos -> MongoDB                       (Escenario A)
 *   3. Consolida eventos "pendiente_consolidar" -> TiDB      (Escenario B)
 *   4. Abre las sesiones del día y cierra las terminadas (genera faltas).
 *   5. Respaldos: el manual pedido desde Configuración y el automático diario.
 *   6. Purga filas del outbox ya enviadas (una vez por hora).
 */
class Worker extends BaseCommand
{
    protected $group       = 'Asistencias';
    protected $name        = 'worker:run';
    protected $description = 'Sincroniza colas, reconcilia eventos y cierra sesiones.';
    protected $options     = ['--una-vez' => 'Ejecuta una sola vuelta y termina.'];

    public function run(array $params)
    {
        $intervalo = (int) (env('WORKER_INTERVAL') ?: 10);
        $unaVez    = array_key_exists('una-vez', $params) || CLI::getOption('una-vez');
        $ultimaPurga = 0;

        do {
            $inicio = microtime(true);
            Tidb::reset(); // fuerza reconexión limpia en cada vuelta
            $r = [];

            $r['salud'] = $this->tarea('salud', static function () {
                $s = (new HealthService())->estado(true);
                try {
                    Tidb::run(static function ($db) use ($s) {
                        $db->table('base_datos')->where('nombre', 'TiDB Cloud')->update(['estado_salud' => $s['tidb']]);
                        $db->table('base_datos')->where('nombre', 'MongoDB Atlas')->update(['estado_salud' => $s['mongo']]);
                    });
                } catch (Throwable) {
                }

                return $s;
            });
            $r['outbox']        = $this->tarea('outbox', static fn () => (new OutboxProcessor())->vaciar());
            $r['reconciliacion'] = $this->tarea('reconciliacion', static fn () => (new ReconciliationService())->procesar());
            $r['sesiones']      = $this->tarea('sesiones', static function () {
                $svc = new SessionService();

                return ['abiertas' => $svc->abrirSesionesDelDia(), 'cerradas' => $svc->cerrarSesionesTerminadas()];
            });
            // Respaldos: el manual que se pidió desde Configuración y el automático diario.
            $r['respaldos'] = $this->tarea('respaldos', static fn () => (new \App\Services\RespaldoService())->ejecutarPendientes());
            if ($r['respaldos'] === []) {
                unset($r['respaldos']);
            }

            if (time() - $ultimaPurga > 3600) {
                $this->tarea('purga', static fn () => (new OutboxProcessor())->purgar());
                $ultimaPurga = time();
            }

            cache()->save('worker_ultima_vuelta', ['marca_tiempo' => date(DATE_ATOM), 'resultado' => $r], 3600);
            CLI::write(date('H:i:s') . ' ' . json_encode($r, JSON_UNESCAPED_UNICODE));

            if (! $unaVez) {
                $espera = max(1, $intervalo - (int) (microtime(true) - $inicio));
                sleep($espera);
            }
        } while (! $unaVez);
    }

    private function tarea(string $nombre, callable $fn): mixed
    {
        try {
            return $fn();
        } catch (Throwable $e) {
            log_message('warning', "[worker] {$nombre}: " . $e->getMessage());

            return ['error' => mb_substr($e->getMessage(), 0, 160)];
        }
    }
}
