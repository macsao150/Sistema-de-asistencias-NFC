<?php

use CodeIgniter\Router\RouteCollection;

/**
 * Rutas de la API REST. Todas viven bajo /api.
 *
 * Filtros:
 *   station                         estaciones de salón (X-Station-Id / X-Station-Key)
 *   auth                            cualquier usuario con sesión
 *   auth:rol1,rol2                  solo esos roles
 *
 * Roles: administrador, prefecto, directivo, profesor
 *
 * @var RouteCollection $routes
 */
$routes->setAutoRoute(false);

$routes->group('api', ['namespace' => 'App\Controllers\Api'], static function (RouteCollection $r): void {
    // ---------------- Público
    $r->get('health', 'HealthController::index');
    $r->post('auth/login', 'AuthController::login');
    $r->post('auth/recuperar', 'AuthController::recuperar');

    // ---------------- Estaciones de salón (programa Python)
    $r->group('estacion', ['filter' => 'station'], static function (RouteCollection $r): void {
        $r->get('config', 'EstacionController::config');
        $r->post('eventos', 'EstacionController::eventos');
        $r->post('heartbeat', 'EstacionController::heartbeat');
        $r->post('lectura-registro', 'EstacionController::lecturaRegistro');
        $r->get('ultimo-resultado', 'EstacionController::ultimoResultado');
        $r->post('lectura-pendiente', 'EstacionController::lecturaPendiente');
        $r->get('lectura-pendiente', 'EstacionController::tomarLecturaPendiente');
    });

    // ---------------- Cualquier usuario autenticado
    $r->group('', ['filter' => 'auth'], static function (RouteCollection $r): void {
        $r->get('auth/yo', 'AuthController::yo');
        $r->post('auth/cambiar-contrasena', 'AuthController::cambiarContrasena');

        $r->get('sesiones/actual', 'SesionesController::actual');
        $r->get('sesiones/hoy', 'SesionesController::hoy');
        $r->get('sesiones/historial', 'SesionesController::historial');
        $r->get('sesiones/(:num)', 'SesionesController::lista/$1');

        $r->get('asistencias/(:num)', 'AsistenciasController::detalle/$1');
        $r->get('alumnos/(:num)/asistencias', 'AsistenciasController::porAlumno/$1');

        $r->get('reportes/resumen', 'ReportesController::resumen');
        $r->get('reportes/alumnos', 'ReportesController::alumnos');
        $r->get('reportes/exportar.csv', 'ReportesController::exportarCsv');

        // Catálogos de solo lectura para filtros y formularios.
        $r->get('catalogos/(:segment)', 'CatalogoController::index/$1');
        $r->get('horarios', 'HorariosController::index');
        $r->get('profesores', 'ProfesoresController::index');
        $r->get('alumnos', 'AlumnosController::index');
        $r->get('alumnos/(:num)', 'AlumnosController::mostrar/$1');
    });

    // ---------------- Registro manual: profesores (solo sus clases), prefectura y administración
    $r->post('asistencias', 'AsistenciasController::guardarManual', ['filter' => 'auth:administrador,prefecto,profesor']);

    // ---------------- Panel: administración, prefectura y directivos
    $r->group('', ['filter' => 'auth:administrador,prefecto,directivo'], static function (RouteCollection $r): void {
        $r->get('dashboard', 'DashboardController::index');
        $r->get('sensores', 'SensoresController::index');
        $r->get('sensores/(:num)/lecturas', 'SensoresController::lecturas/$1');
        $r->get('tarjetas', 'TarjetasController::index');
        $r->get('auditoria', 'AuditoriaController::index');
        $r->get('alertas', 'AuditoriaController::alertas');
    });

    // ---------------- Alumnos y tarjetas: administración y prefectura
    $r->group('', ['filter' => 'auth:administrador,prefecto'], static function (RouteCollection $r): void {
        $r->post('alumnos', 'AlumnosController::crear');
        $r->put('alumnos/(:num)', 'AlumnosController::actualizar/$1');
        $r->post('alumnos/(:num)/foto', 'AlumnosController::foto/$1');
        $r->post('alumnos/(:num)/rostro', 'AlumnosController::rostro/$1');
        $r->post('alumnos/(:num)/rostro/probar', 'AlumnosController::probarRostro/$1');

        $r->get('tarjetas/ultima-lectura', 'TarjetasController::ultimaLectura');
        $r->post('tarjetas/vincular', 'TarjetasController::vincular');
        $r->post('tarjetas/(:num)/bloquear', 'TarjetasController::bloquear/$1');
        $r->post('tarjetas/(:num)/reemplazar', 'TarjetasController::reemplazar/$1');
        $r->post('alertas/(:segment)/atender', 'AuditoriaController::atender/$1');
    });

    // ---------------- Solo administración
    $r->group('', ['filter' => 'auth:administrador'], static function (RouteCollection $r): void {
        $r->get('sistema/estado', 'HealthController::detalle');

        $r->post('catalogos/(:segment)', 'CatalogoController::crear/$1');
        $r->put('catalogos/(:segment)/(:num)', 'CatalogoController::actualizar/$1/$2');
        $r->delete('catalogos/(:segment)/(:num)', 'CatalogoController::eliminar/$1/$2');

        $r->post('profesores', 'ProfesoresController::crear');
        $r->put('profesores/(:num)', 'ProfesoresController::actualizar/$1');

        $r->post('sensores', 'SensoresController::crear');
        $r->put('sensores/(:num)', 'SensoresController::actualizar/$1');
        $r->get('sensores/(:num)/llave', 'SensoresController::llave/$1');

        $r->post('horarios', 'HorariosController::crear');
        $r->post('horarios/copiar', 'HorariosController::copiar');
        $r->put('horarios/(:num)', 'HorariosController::actualizar/$1');
        $r->delete('horarios/(:num)', 'HorariosController::eliminar/$1');

        $r->get('usuarios', 'UsuariosController::index');
        $r->post('usuarios', 'UsuariosController::crear');
        $r->put('usuarios/(:num)', 'UsuariosController::actualizar/$1');

        $r->get('configuracion', 'ConfiguracionController::index');
        $r->put('configuracion', 'ConfiguracionController::guardar');

        $r->get('respaldos', 'RespaldosController::index');
        $r->get('respaldos/descargar.sql', 'RespaldosController::descargarSql');
        $r->post('respaldos', 'RespaldosController::crear');
    });
});

// Cualquier otra ruta bajo /api -> 404 JSON (lo genera el manejador global).
