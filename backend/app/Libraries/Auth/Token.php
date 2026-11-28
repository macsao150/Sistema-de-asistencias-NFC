<?php

namespace App\Libraries\Auth;

/**
 * Tokens de sesión firmados con HMAC-SHA256 (formato similar a JWT).
 *
 * Son "sin estado": validar un token NO requiere consultar TiDB. Gracias a
 * esto, si TiDB cae, los usuarios que ya iniciaron sesión siguen viendo la
 * interfaz y los avisos de estado (aunque las operaciones que requieren TiDB
 * respondan 503). El inicio de sesión nuevo sí requiere TiDB (sección 6.1).
 *
 * Las estaciones de salón usan una llave derivada: HMAC(identificador_dispositivo,
 * STATION_SECRET). Así el backend puede autenticarlas aunque TiDB esté caído.
 */
class Token
{
    private static function secreto(): string
    {
        $s = (string) env('APP_SECRET', '');
        if (strlen($s) < 32) {
            throw new \RuntimeException('APP_SECRET debe tener al menos 32 caracteres');
        }

        return $s;
    }

    private static function b64(string $d): string
    {
        return rtrim(strtr(base64_encode($d), '+/', '-_'), '=');
    }

    private static function unb64(string $d): string
    {
        return (string) base64_decode(strtr($d, '-_', '+/'), true);
    }

    public static function emitir(array $claims, int $ttl = 28800): string
    {
        $claims += ['iat' => time(), 'exp' => time() + $ttl];
        $h = self::b64(json_encode(['alg' => 'HS256', 'typ' => 'JWT']));
        $p = self::b64(json_encode($claims, JSON_UNESCAPED_UNICODE));

        return "{$h}.{$p}." . self::b64(hash_hmac('sha256', "{$h}.{$p}", self::secreto(), true));
    }

    public static function validar(string $token): ?array
    {
        $partes = explode('.', $token);
        if (count($partes) !== 3) {
            return null;
        }
        [$h, $p, $s] = $partes;
        if (! hash_equals(self::b64(hash_hmac('sha256', "{$h}.{$p}", self::secreto(), true)), $s)) {
            return null;
        }
        $claims = json_decode(self::unb64($p), true);
        if (! is_array($claims) || ($claims['exp'] ?? 0) < time()) {
            return null;
        }

        return $claims;
    }

    /** Llave que se configura en cada estación (ver: php spark estacion:llave NFC-OFI-01). */
    public static function llaveEstacion(string $dispositivo): string
    {
        return hash_hmac('sha256', $dispositivo, (string) env('STATION_SECRET', ''));
    }
}
