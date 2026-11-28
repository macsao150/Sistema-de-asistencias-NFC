<?php

namespace App\Libraries\Resilience;

use CodeIgniter\Cache\CacheInterface;

/**
 * Cortacircuitos (circuit breaker) por servicio.
 *
 * Estados:
 *  - cerrado:      todo normal, las llamadas pasan.
 *  - abierto:      tras N fallos consecutivos (por defecto 3) se bloquean las
 *                  llamadas durante X segundos (por defecto 30) y se responde
 *                  de inmediato en modo degradado, sin esperar timeouts.
 *  - semi_abierto: pasado ese tiempo se deja pasar UNA llamada de prueba; si
 *                  funciona se cierra, si falla se vuelve a abrir.
 *
 * El estado se guarda en la caché de CodeIgniter (por defecto en archivos en
 * writable/cache) para que sea compartido por todos los procesos PHP del
 * contenedor. Si se ejecutan varias réplicas del backend, cambie el handler
 * de caché a Redis (ver docs/04-tolerancia-a-fallos.md).
 */
class CircuitBreaker
{
    private CacheInterface $cache;

    public function __construct(
        private readonly string $servicio,
        private readonly int $umbralFallos = 3,
        private readonly int $segundosAbierto = 30,
        ?CacheInterface $cache = null,
    ) {
        $this->cache = $cache ?? cache();
    }

    public static function para(string $servicio): self
    {
        return new self(
            $servicio,
            (int) (env('CB_FAILURE_THRESHOLD') ?: 3),
            (int) (env('CB_OPEN_SECONDS') ?: 30),
        );
    }

    private function key(): string
    {
        return 'cb_' . $this->servicio;
    }

    /** @return array{fallos:int, abierto_hasta:int, ultimo_error:?string, ultimo_cambio:int} */
    public function estadoInterno(): array
    {
        $s = $this->cache->get($this->key());

        return is_array($s) ? $s + ['ultimo_error' => null, 'ultimo_cambio' => 0]
            : ['fallos' => 0, 'abierto_hasta' => 0, 'ultimo_error' => null, 'ultimo_cambio' => 0];
    }

    private function guardar(array $s): void
    {
        // TTL amplio: el estado se limpia solo si nadie lo usa en un día.
        $this->cache->save($this->key(), $s, 86400);
    }

    /** cerrado | abierto | semi_abierto */
    public function estado(): string
    {
        $s = $this->estadoInterno();
        if ($s['abierto_hasta'] === 0) {
            return 'cerrado';
        }

        return time() < $s['abierto_hasta'] ? 'abierto' : 'semi_abierto';
    }

    /** ¿Se permite intentar una llamada al servicio ahora? */
    public function permite(): bool
    {
        return $this->estado() !== 'abierto';
    }

    public function registrarExito(): void
    {
        $s = $this->estadoInterno();
        if ($s['fallos'] !== 0 || $s['abierto_hasta'] !== 0) {
            $this->guardar(['fallos' => 0, 'abierto_hasta' => 0, 'ultimo_error' => null, 'ultimo_cambio' => time()]);
        }
    }

    public function registrarFallo(string $error = ''): void
    {
        $s = $this->estadoInterno();
        $s['fallos']++;
        $s['ultimo_error'] = mb_substr($error, 0, 300);
        if ($s['fallos'] >= $this->umbralFallos || $this->estado() === 'semi_abierto') {
            $s['abierto_hasta'] = time() + $this->segundosAbierto;
            $s['ultimo_cambio'] = time();
            log_message('warning', "[cortacircuitos] {$this->servicio} ABIERTO por {$this->segundosAbierto}s: {$error}");
        }
        $this->guardar($s);
    }

    /**
     * Ejecuta $fn protegida por el cortacircuitos.
     *
     * @template T
     * @param callable(): T $fn
     * @param callable(\Throwable): bool $esFalloDeServicio decide si una
     *        excepción cuenta como caída del servicio (true) o es un error
     *        de negocio/consulta (false, se relanza sin abrir el circuito).
     * @return T
     */
    public function ejecutar(callable $fn, callable $esFalloDeServicio)
    {
        if (! $this->permite()) {
            throw new ServiceUnavailableException($this->servicio, "Cortacircuitos abierto para {$this->servicio}");
        }

        try {
            $r = $fn();
            $this->registrarExito();

            return $r;
        } catch (ServiceUnavailableException $e) {
            $this->registrarFallo($e->getMessage());

            throw $e;
        } catch (\Throwable $e) {
            if ($esFalloDeServicio($e)) {
                $this->registrarFallo($e->getMessage());

                throw new ServiceUnavailableException($this->servicio, $e->getMessage(), $e);
            }

            throw $e;
        }
    }
}
