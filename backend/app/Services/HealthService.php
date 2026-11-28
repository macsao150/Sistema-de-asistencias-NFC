<?php

namespace App\Services;

use App\Libraries\Data\Mongo;
use App\Libraries\Data\Tidb;
use App\Libraries\Facial\CompreFaceClient;
use App\Libraries\Realtime\Publisher;
use App\Libraries\Resilience\CircuitBreaker;

/**
 * Estado de los servicios para GET /api/health:
 *   { tidb: "ok"|"caido", mongo: "ok"|"caido", facial: "ok"|"caido", ... }
 *
 * El resultado se guarda en caché unos segundos (HEALTH_CACHE_SECONDS) para
 * que muchos navegadores consultando cada 15 s no saturen las bases.
 * Cuando un estado cambia se publica el evento "salud" en el canal global
 * del WebSocket, de modo que los navegadores reaccionan al instante.
 */
class HealthService
{
    public function estado(bool $forzar = false): array
    {
        $cache = cache();
        $ttl   = (int) (env('HEALTH_CACHE_SECONDS') ?: 5);
        if (! $forzar && ($c = $cache->get('health_estado'))) {
            return $c;
        }

        $estado = [
            'tidb'   => Tidb::salud(),
            'mongo'  => Mongo::salud(),
            'facial' => (new CompreFaceClient())->salud(),
        ];
        $estado['tiempo_real'] = CircuitBreaker::para('tiempo_real')->permite() ? 'ok' : 'caido';
        $estado['general']     = match (true) {
            $estado['tidb'] === 'caido' && $estado['mongo'] === 'caido' => 'caido',
            in_array('caido', [$estado['tidb'], $estado['mongo'], $estado['facial']], true) => 'degradado',
            default => 'ok',
        };
        $estado['marca_tiempo'] = date(DATE_ATOM);

        $anterior = $cache->get('health_ultimo');
        $cache->save('health_estado', $estado, $ttl);
        $cache->save('health_ultimo', $estado, 86400);

        if ($anterior && $this->cambio($anterior, $estado)) {
            log_message('warning', '[salud] cambio de estado: ' . json_encode($estado));
            Publisher::publicar('global', 'salud', $estado);
        }

        return $estado;
    }

    private function cambio(array $a, array $b): bool
    {
        foreach (['tidb', 'mongo', 'facial'] as $k) {
            if (($a[$k] ?? null) !== ($b[$k] ?? null)) {
                return true;
            }
        }

        return false;
    }
}
