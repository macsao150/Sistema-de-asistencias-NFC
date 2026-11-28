<?php

namespace App\Controllers\Api;

use App\Libraries\Data\Tidb;
use App\Services\Bitacora;
use CodeIgniter\Database\BaseConnection;

/** Configuración general (pantalla 20). Tabla clave/valor en TiDB. */
class ConfiguracionController extends BaseApiController
{
    private const CLAVES = [
        'institucion_nombre'        => 'permit_empty|max_length[150]',
        'tolerancia_minutos'        => 'permit_empty|is_natural',
        'umbral_alerta_asistencia'  => 'permit_empty|is_natural',
        'zona_horaria'              => 'permit_empty|max_length[60]',
        'cierre_marca_falta'        => 'permit_empty|in_list[0,1]',
    ];

    public function index()
    {
        $filas = Tidb::run(static fn (BaseConnection $db) => $db->table('configuracion')->get()->getResultArray());
        $periodo = Tidb::run(static fn (BaseConnection $db) => $db->table('periodo_academico')->where('activo', 1)->get()->getRowArray());

        return $this->ok(['valores' => array_column($filas, 'valor', 'clave'), 'periodo_activo' => $periodo]);
    }

    public function guardar()
    {
        $d = $this->validar($this->datos(), self::CLAVES);
        $d = array_intersect_key($d, self::CLAVES);
        Tidb::transaccion(static function (BaseConnection $db) use ($d) {
            foreach ($d as $k => $v) {
                $db->table('configuracion')->replace(['clave' => $k, 'valor' => (string) $v]);
            }
        });
        Bitacora::registrar('configuracion_general', 'configuracion', 'Actualización de configuración', null, null, null, $d);

        return $this->ok(['mensaje' => 'Configuración guardada.']);
    }
}
