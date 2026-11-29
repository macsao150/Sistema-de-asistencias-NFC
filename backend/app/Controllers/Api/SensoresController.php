<?php

namespace App\Controllers\Api;

use App\Libraries\Api\ApiException;
use App\Libraries\Auth\Token;
use App\Libraries\Data\Mongo;
use App\Libraries\Data\Tidb;
use App\Services\AttendanceService;
use App\Services\Bitacora;
use CodeIgniter\Database\BaseConnection;
use Throwable;

/**
 * Sensores / estaciones (pantallas 11 y 12) y su telemetría.
 *
 * El estado "En línea / Sin conexión" se calcula con el último latido
 * (heartbeat). Se lee primero de la caché del backend (no depende de
 * ninguna base) y se complementa con MongoDB si está disponible.
 */
class SensoresController extends BaseApiController
{
    public function index()
    {
        $sensores = Tidb::run(static function (BaseConnection $db) {
            $dia  = AttendanceService::DIAS[(int) date('N')];
            $hora = date('H:i:s');

            return $db->table('sensor se')
                ->select("se.*, sa.nombre AS salon,
                    (SELECT CONCAT(m.nombre, ' · ', g.nombre) FROM horario h JOIN materia m ON m.materia_id = h.materia_id JOIN grupo g ON g.grupo_id = h.grupo_id
                      WHERE h.salon_id = se.salon_id AND h.dia = '{$dia}' AND h.hora_inicio <= '{$hora}' AND h.hora_fin > '{$hora}' LIMIT 1) AS clase_actual", false)
                ->join('salon sa', 'sa.salon_id = se.salon_id')->orderBy('se.sensor_id')->get()->getResultArray();
        });

        $limite = (int) (env('SENSOR_OFFLINE_SECONDS') ?: 180);
        foreach ($sensores as &$s) {
            $hb = cache('hb_' . md5($s['identificador_dispositivo']));
            $s['ultimo_latido']   = $hb['marca_tiempo'] ?? null;
            $s['cola_pendiente']  = $hb['cola_pendiente'] ?? null;
            $s['lector_nfc']      = $hb['lector_nfc'] ?? null;
            $s['camara']          = $hb['camara'] ?? null;
        }
        unset($s);

        // Complemento desde MongoDB (útil si el backend se reinició y perdió la caché).
        $telemetriaOk = true;
        try {
            Mongo::run(static function ($m) use (&$sensores) {
                foreach ($sensores as &$s) {
                    if ($s['ultimo_latido']) {
                        continue;
                    }
                    $doc = $m->selectCollection(Mongo::TELEMETRIA)->findOne(['dispositivo' => $s['identificador_dispositivo']], ['sort' => ['marca_tiempo' => -1]]);
                    if ($doc) {
                        $s['ultimo_latido'] = $doc['marca_tiempo']->toDateTime()->setTimezone(new \DateTimeZone(app_timezone()))->format(DATE_ATOM);
                    }
                }
            });
        } catch (Throwable) {
            $telemetriaOk = false;
        }

        foreach ($sensores as &$s) {
            $s['en_linea'] = $s['ultimo_latido'] && (time() - strtotime($s['ultimo_latido'])) <= $limite;
        }

        return $this->ok(['sensores' => $sensores, 'telemetria_disponible' => $telemetriaOk]);
    }

    public function crear()
    {
        $d = $this->validar($this->datos(), [
            'identificador_dispositivo' => 'required|alpha_dash|max_length[100]',
            'nombre'    => 'permit_empty|max_length[100]',
            'salon_id'  => 'required|is_natural_no_zero',
            'tipo'      => 'required|in_list[aula,registro]',
            'tolerancia_minutos' => 'permit_empty|is_natural',
        ]);
        $id = Tidb::run(static function (BaseConnection $db) use ($d) {
            if ($db->table('sensor')->where('identificador_dispositivo', $d['identificador_dispositivo'])->countAllResults()) {
                throw ApiException::validacion(['identificador_dispositivo' => 'Ya existe un sensor con este identificador.']);
            }
            $db->table('sensor')->insert([
                'identificador_dispositivo' => strtoupper($d['identificador_dispositivo']), 'nombre' => $d['nombre'] ?? null,
                'salon_id' => $d['salon_id'], 'tipo' => $d['tipo'], 'activo' => 1,
                'tolerancia_minutos' => ($d['tolerancia_minutos'] ?? '') === '' ? null : (int) $d['tolerancia_minutos'],
            ]);

            return (int) $db->insertID();
        });
        Bitacora::registrar('alta_sensor', strtoupper($d['identificador_dispositivo']), 'Registro de sensor');

        return $this->ok([
            'sensor_id'      => $id,
            'llave_estacion' => Token::llaveEstacion(strtoupper($d['identificador_dispositivo'])),
            'mensaje'        => 'Sensor registrado. Copia la llave en la configuración de la estación (STATION_KEY).',
        ], 201);
    }

    /** GET /api/sensores/{id}/llave (administrador): vuelve a mostrar la llave de la estación. */
    public function llave(int $id)
    {
        $s = Tidb::run(static fn ($db) => $db->table('sensor')->select('identificador_dispositivo')->where('sensor_id', $id)->get()->getRowArray());
        if (! $s) {
            throw ApiException::noEncontrado('Sensor');
        }
        Bitacora::registrar('consulta_llave_sensor', $s['identificador_dispositivo'], 'Consulta de la llave de la estación');

        return $this->ok([
            'identificador_dispositivo' => $s['identificador_dispositivo'],
            'llave_estacion'            => Token::llaveEstacion($s['identificador_dispositivo']),
        ]);
    }

    public function actualizar(int $id)
    {
        $d = $this->validar($this->datos(), [
            'nombre' => 'permit_empty|max_length[100]', 'salon_id' => 'permit_empty|is_natural_no_zero',
            'tolerancia_minutos' => 'permit_empty|is_natural', 'activo' => 'permit_empty|in_list[0,1,true,false]',
        ]);
        $upd = array_intersect_key($d, array_flip(['nombre', 'salon_id', 'tolerancia_minutos', 'activo']));
        if (array_key_exists('tolerancia_minutos', $upd) && $upd['tolerancia_minutos'] === '') {
            $upd['tolerancia_minutos'] = null;
        }
        if (isset($upd['activo'])) {
            $upd['activo'] = in_array($upd['activo'], [1, '1', true, 'true'], true) ? 1 : 0;
        }
        $antes = Tidb::run(static function (BaseConnection $db) use ($id, $upd) {
            $antes = $db->table('sensor')->where('sensor_id', $id)->get()->getRowArray() ?? throw ApiException::noEncontrado('El sensor');
            if ($upd) {
                $db->table('sensor')->where('sensor_id', $id)->update($upd);
            }

            return $antes;
        });
        Bitacora::registrar('configuracion_sensor', $antes['identificador_dispositivo'], 'Configuración de sensor', null, null, $antes, $upd);

        return $this->ok(['mensaje' => 'Configuración guardada. Se aplica a las siguientes lecturas.']);
    }

    /** GET /api/sensores/{id}/lecturas — últimas lecturas (MongoDB). */
    public function lecturas(int $id)
    {
        $docs = Mongo::run(static fn ($m) => $m->selectCollection(Mongo::EVENTOS)->find(
            ['sensor_id' => $id], ['sort' => ['marca_tiempo' => -1], 'limit' => 50, 'projection' => ['imagen_base64' => 0]],
        )->toArray());

        return $this->ok(array_map([\App\Services\EvidenceStore::class, 'aJson'], $docs));
    }
}
