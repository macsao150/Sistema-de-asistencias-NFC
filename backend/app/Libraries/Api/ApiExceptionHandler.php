<?php

namespace App\Libraries\Api;

use App\Libraries\Data\Mongo;
use App\Libraries\Data\Tidb;
use App\Libraries\Resilience\ServiceUnavailableException;
use CodeIgniter\Debug\BaseExceptionHandler;
use CodeIgniter\Debug\ExceptionHandlerInterface;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;
use Throwable;

/**
 * Manejador global: TODA excepción que llegue aquí se responde en JSON con
 * el formato estandarizado del documento de diseño (sección 6.3, punto 6):
 *
 *   { "codigo": "...", "mensaje": "...", "reintentable": bool, "servicio": "tidb|mongo|facial|null" }
 *
 * Nunca se exponen trazas ni mensajes técnicos al usuario: el detalle técnico
 * se escribe en writable/logs.
 */
class ApiExceptionHandler extends BaseExceptionHandler implements ExceptionHandlerInterface
{
    public const MENSAJES_SERVICIO = [
        'tidb'   => 'No pudimos completar la operación en este momento. Intenta de nuevo en unos minutos.',
        'mongo'  => 'Algunas funciones de seguimiento y telemetría no están disponibles en este momento.',
        'facial' => 'La verificación facial está temporalmente fuera de servicio.',
    ];

    public function handle(
        Throwable $exception,
        RequestInterface $request,
        ResponseInterface $response,
        int $statusCode,
        int $exitCode,
    ): void {
        [$status, $body] = self::mapear($exception);

        if ($status >= 500) {
            log_message($status === 503 ? 'warning' : 'error', '[api] {cls}: {msg} en {file}:{line}', [
                'cls' => $exception::class, 'msg' => $exception->getMessage(),
                'file' => $exception->getFile(), 'line' => $exception->getLine(),
            ]);
        }

        $response->setStatusCode($status);
        if ($status === 503) {
            $response->setHeader('Retry-After', '15');
        }
        $response->setJSON($body)->send();

        if ($exitCode !== 0 && is_cli() === false) {
            exit($exitCode);
        }
    }

    /** @return array{0:int,1:array} */
    public static function mapear(Throwable $e): array
    {
        if ($e instanceof ApiException) {
            return [$e->status, [
                'codigo' => $e->codigo, 'mensaje' => $e->getMessage(),
                'reintentable' => $e->reintentable, 'servicio' => null, 'detalles' => $e->detalles ?: null,
            ]];
        }

        // Pérdida de conexión de TiDB que no pasó por Tidb::run().
        if (! $e instanceof ServiceUnavailableException && Tidb::esFalloDeConexion($e)) {
            Tidb::breaker()->registrarFallo($e->getMessage());
            $e = new ServiceUnavailableException('tidb', $e->getMessage(), $e);
        }
        if (! $e instanceof ServiceUnavailableException && class_exists(\MongoDB\Driver\Exception\Exception::class)
            && $e instanceof \MongoDB\Driver\Exception\Exception && Mongo::esFalloDeConexion($e)) {
            Mongo::breaker()->registrarFallo($e->getMessage());
            $e = new ServiceUnavailableException('mongo', $e->getMessage(), $e);
        }

        if ($e instanceof ServiceUnavailableException) {
            return [503, [
                'codigo'       => 'servicio_no_disponible',
                'mensaje'      => self::MENSAJES_SERVICIO[$e->servicio] ?? 'Servicio no disponible temporalmente.',
                'reintentable' => true,
                'servicio'     => $e->servicio,
            ]];
        }

        if ($e instanceof PageNotFoundException) {
            return [404, ['codigo' => 'ruta_no_encontrada', 'mensaje' => 'La ruta solicitada no existe.', 'reintentable' => false, 'servicio' => null]];
        }

        $debug = ENVIRONMENT !== 'production'
            ? ['debug' => $e::class . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine()]
            : [];

        return [500, [
            'codigo' => 'error_interno', 'mensaje' => 'Ocurrió un error inesperado. Si persiste, contacta al administrador.',
            'reintentable' => true, 'servicio' => null,
        ] + $debug];
    }
}
