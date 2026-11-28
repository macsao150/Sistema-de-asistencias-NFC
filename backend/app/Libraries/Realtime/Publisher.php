<?php

namespace App\Libraries\Realtime;

use App\Libraries\Resilience\CircuitBreaker;
use Throwable;

/**
 * Publica eventos en el gateway de WebSockets (carpeta realtime/).
 *
 * El backend PHP no mantiene conexiones abiertas: hace un POST interno a
 * REALTIME_URL/publicar y el gateway reenvía el mensaje a los navegadores
 * suscritos al canal. Canales usados:
 *   sesion:{sesion_id}   lista en vivo del profesor
 *   global               resumen, alertas y cambios de estado de servicios
 *
 * Si el gateway está caído NO se interrumpe nada: el registro de asistencia
 * ya quedó guardado y el frontend, al no tener WebSocket, recurre a consultar
 * la API cada 10 s (ver frontend/js/realtime.js).
 */
class Publisher
{
    public static function publicar(string $canal, string $tipo, array $datos): void
    {
        $url = rtrim((string) env('REALTIME_URL', 'http://realtime:8081'), '/') . '/publicar';
        $cb  = CircuitBreaker::para('tiempo_real');
        if (! $cb->permite()) {
            return;
        }

        try {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_POST           => true,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT_MS => 800,
                CURLOPT_TIMEOUT_MS     => 1500,
                CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'X-Internal-Secret: ' . env('REALTIME_SECRET', '')],
                CURLOPT_POSTFIELDS     => json_encode(['canal' => $canal, 'tipo' => $tipo, 'datos' => $datos], JSON_UNESCAPED_UNICODE),
            ]);
            $ok   = curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            if ($ok === false || $code >= 500 || $code === 0) {
                $cb->registrarFallo("HTTP {$code}");
            } else {
                $cb->registrarExito();
            }
        } catch (Throwable $e) {
            $cb->registrarFallo($e->getMessage());
            log_message('notice', '[tiempo real] no se pudo publicar: ' . $e->getMessage());
        }
    }
}
