<?php

namespace App\Controllers\Api;

use App\Libraries\Resilience\CircuitBreaker;
use App\Services\HealthService;

/**
 * GET /api/health  (público)
 * Respuesta: { tidb, mongo, facial, tiempo_real, general, marca_tiempo }
 * Siempre responde 200 aunque todo esté caído: el estado va en el cuerpo.
 * El frontend lo consulta cada 15 s (gestor de estado de servicios).
 */
class HealthController extends BaseApiController
{
    public function index()
    {
        return $this->ok((new HealthService())->estado() + ['zona_horaria' => app_timezone()]);
    }

    /** GET /api/sistema/estado (administrador): detalle de cortacircuitos y colas. */
    public function detalle()
    {
        $cb = [];
        foreach (['tidb', 'mongo', 'facial', 'tiempo_real'] as $s) {
            $b       = CircuitBreaker::para($s);
            $cb[$s]  = ['estado' => $b->estado()] + $b->estadoInterno();
        }

        return $this->ok([
            'salud'           => (new HealthService())->estado(true),
            'cortacircuitos'  => $cb,
            'outbox_pendientes'       => (new \App\Services\OutboxProcessor())->pendientes(),
            'eventos_por_consolidar'  => (new \App\Services\ReconciliationService())->pendientes(),
            'worker_ultima_vuelta'    => cache('worker_ultima_vuelta'),
        ]);
    }
}
