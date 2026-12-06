<?php

namespace App\Libraries\Facial;

use App\Libraries\Resilience\CircuitBreaker;
use App\Libraries\Resilience\ServiceUnavailableException;
use Throwable;

/**
 * Cliente del motor de identificación facial CompreFace
 * (https://github.com/exadel-inc/CompreFace), servicio de "Recognition".
 *
 * Variables de entorno:
 *   COMPREFACE_URL          p. ej. http://compreface:8000
 *   COMPREFACE_API_KEY      API key del servicio de reconocimiento creado en la UI de CompreFace
 *   COMPREFACE_TIMEOUT      segundos (8 por defecto: en CPU la primera lectura tarda)
 *   FACIAL_UMBRAL_SIMILITUD 0.80 por defecto
 *
 * El "subject" de CompreFace es la MATRÍCULA del alumno. Así, al reconocer un
 * rostro se compara la matrícula devuelta con la del dueño de la tarjeta NFC.
 *
 * Si se quiere usar otro motor (AWS Rekognition, Azure Face, un modelo propio),
 * basta con escribir otra clase con los mismos métodos públicos
 * (reconocer, registrarRostro, rostrosDe, eliminarRostro, salud) y cambiarla en
 * app/Config/Services.php -> facial().
 */
class CompreFaceClient
{
    public const SERVICIO = 'facial';

    private string $baseUrl;
    private string $apiKey;
    private int $timeout;

    public function __construct()
    {
        $this->baseUrl = rtrim((string) env('COMPREFACE_URL', 'http://compreface:8000'), '/');
        $this->apiKey  = (string) env('COMPREFACE_API_KEY', '');
        $this->timeout = (int) (env('COMPREFACE_TIMEOUT') ?: 8);
    }

    public function breaker(): CircuitBreaker
    {
        return CircuitBreaker::para(self::SERVICIO);
    }

    public function umbral(): float
    {
        return (float) (env('FACIAL_UMBRAL_SIMILITUD') ?: 0.80);
    }

    /**
     * Reconoce el rostro de la imagen.
     *
     * Devuelve el sujeto más parecido y hasta 3 candidatos (sujeto => similitud),
     * para poder comparar con el dueño de la tarjeta aunque no quede primero.
     *
     * @return array{sujeto:?string, similitud:?float, hay_rostro:bool, candidatos:array<string,float>}
     * @throws ServiceUnavailableException si CompreFace no responde
     */
    public function reconocer(string $imagenBinaria): array
    {
        return $this->breaker()->ejecutar(function () use ($imagenBinaria) {
            [$code, $json] = $this->post(
                '/api/v1/recognition/recognize?limit=1&prediction_count=3&det_prob_threshold=0.8',
                ['file' => base64_encode($imagenBinaria)],
            );

            // CompreFace responde 400 con code 28 cuando no encuentra un rostro.
            if ($code === 400 && (($json['code'] ?? null) === 28 || str_contains(strtolower($json['message'] ?? ''), 'no face'))) {
                return ['sujeto' => null, 'similitud' => null, 'hay_rostro' => false, 'candidatos' => []];
            }
            if ($code >= 500 || $code === 0) {
                throw new ServiceUnavailableException(self::SERVICIO, "CompreFace respondió HTTP {$code}");
            }
            if ($code >= 400) {
                throw new \RuntimeException('CompreFace: ' . ($json['message'] ?? "HTTP {$code}"));
            }

            $candidatos = [];
            foreach ($json['result'][0]['subjects'] ?? [] as $s) {
                $candidatos[(string) $s['subject']] = (float) $s['similarity'];
            }
            $sujeto = $json['result'][0]['subjects'][0] ?? null;

            return [
                'sujeto'     => $sujeto['subject'] ?? null,
                'similitud'  => isset($sujeto['similarity']) ? (float) $sujeto['similarity'] : null,
                'hay_rostro' => true,
                'candidatos' => $candidatos,
            ];
        }, static fn (Throwable $e) => ! $e instanceof \RuntimeException || $e instanceof ServiceUnavailableException);
    }

    /**
     * Registra una foto de referencia para el sujeto (matrícula).
     *
     * @return string image_id asignado por CompreFace
     */
    public function registrarRostro(string $sujeto, string $imagenBinaria): string
    {
        return $this->breaker()->ejecutar(function () use ($sujeto, $imagenBinaria) {
            [$code, $json] = $this->post(
                '/api/v1/recognition/faces?subject=' . rawurlencode($sujeto) . '&det_prob_threshold=0.8',
                ['file' => base64_encode($imagenBinaria)],
            );
            if ($code >= 500 || $code === 0) {
                throw new ServiceUnavailableException(self::SERVICIO, "CompreFace respondió HTTP {$code}");
            }
            if ($code >= 400) {
                throw new \RuntimeException(($json['code'] ?? null) === 28
                    ? 'No se detectó un rostro en la imagen. Usa una foto de frente y bien iluminada.'
                    : 'CompreFace rechazó la imagen: ' . ($json['message'] ?? "HTTP {$code}"));
            }

            return (string) ($json['image_id'] ?? '');
        }, static fn (Throwable $e) => ! $e instanceof \RuntimeException || $e instanceof ServiceUnavailableException);
    }

    /**
     * image_id de las fotos registradas para el sujeto (matrícula).
     *
     * @return list<string>
     */
    public function rostrosDe(string $sujeto): array
    {
        return $this->breaker()->ejecutar(function () use ($sujeto) {
            [$code, $json] = $this->request('GET', '/api/v1/recognition/faces?size=100&subject=' . rawurlencode($sujeto), null);
            if ($code >= 500 || $code === 0) {
                throw new ServiceUnavailableException(self::SERVICIO, "CompreFace respondió HTTP {$code}");
            }

            return array_values(array_map(static fn ($f) => (string) $f['image_id'], $json['faces'] ?? []));
        }, static fn (Throwable $e) => ! $e instanceof \RuntimeException || $e instanceof ServiceUnavailableException);
    }

    /** Borra una foto de referencia (ignora si ya no existía). */
    public function eliminarRostro(string $imageId): void
    {
        $this->breaker()->ejecutar(function () use ($imageId) {
            [$code] = $this->request('DELETE', '/api/v1/recognition/faces/' . rawurlencode($imageId), null);
            if ($code >= 500 || $code === 0) {
                throw new ServiceUnavailableException(self::SERVICIO, "CompreFace respondió HTTP {$code}");
            }
        }, static fn (Throwable $e) => ! $e instanceof \RuntimeException || $e instanceof ServiceUnavailableException);
    }

    public function salud(): string
    {
        if (! $this->breaker()->permite()) {
            return 'caido';
        }

        try {
            $this->breaker()->ejecutar(function () {
                [$code] = $this->request('GET', '/api/v1/recognition/subjects', null);
                if ($code === 0 || $code >= 500) {
                    throw new ServiceUnavailableException(self::SERVICIO, "HTTP {$code}");
                }
            }, static fn () => true);

            return 'ok';
        } catch (Throwable) {
            return 'caido';
        }
    }

    /** @return array{0:int,1:array} */
    private function post(string $path, array $body): array
    {
        return $this->request('POST', $path, $body);
    }

    /** @return array{0:int,1:array} */
    private function request(string $method, string $path, ?array $body): array
    {
        $ch = curl_init($this->baseUrl . $path);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => $this->timeout,
            CURLOPT_TIMEOUT        => $this->timeout,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'x-api-key: ' . $this->apiKey],
            CURLOPT_POSTFIELDS     => $body !== null ? json_encode($body) : null,
        ]);
        $raw  = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = curl_error($ch);
        curl_close($ch);

        if ($raw === false) {
            throw new ServiceUnavailableException(self::SERVICIO, 'CompreFace no respondió: ' . $err);
        }

        return [$code, json_decode((string) $raw, true) ?: []];
    }
}
