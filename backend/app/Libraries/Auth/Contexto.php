<?php

namespace App\Libraries\Auth;

/**
 * Datos de quién hace la petición actual (los llena AuthFilter / StationFilter).
 */
class Contexto
{
    /** @var array{uid:int, rol:string, nombre:string, profesor_id:?int}|null */
    public static ?array $usuario = null;

    public static ?string $estacion = null;

    public static function usuarioId(): ?int
    {
        return isset(self::$usuario['uid']) ? (int) self::$usuario['uid'] : null;
    }

    public static function rol(): ?string
    {
        return self::$usuario['rol'] ?? null;
    }

    public static function profesorId(): ?int
    {
        return isset(self::$usuario['profesor_id']) ? (int) self::$usuario['profesor_id'] : null;
    }

    public static function esProfesor(): bool
    {
        return self::rol() === 'profesor';
    }
}
