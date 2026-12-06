<?php

namespace App\Controllers\Api;

use App\Libraries\Api\ApiException;
use App\Libraries\Auth\Contexto;
use App\Libraries\Data\Tidb;
use App\Libraries\Realtime\Publisher;
use App\Services\AttendanceService;
use App\Services\EvidenceStore;
use CodeIgniter\Database\BaseConnection;
use Throwable;

/**
 * Endpoints usados por el programa Python de cada salón (carpeta station/).
 * Autenticación: filtro "station" (cabeceras X-Station-Id y X-Station-Key).
 */
class EstacionController extends BaseApiController
{
    /**
     * GET /api/estacion/config
     * Devuelve el sensor_id, salón, tipo y las clases de hoy. La estación lo
     * guarda en caché local para seguir funcionando si pierde conexión.
     */
    public function config()
    {
        $disp = Contexto::$estacion;
        $data = Tidb::run(static function (BaseConnection $db) use ($disp) {
            $s = $db->table('sensor se')->select('se.sensor_id, se.tipo, se.activo, se.nombre, se.salon_id, sa.nombre AS salon, se.tolerancia_minutos')
                ->join('salon sa', 'sa.salon_id = se.salon_id')->where('se.identificador_dispositivo', $disp)->get()->getRowArray();
            if (! $s) {
                throw ApiException::noEncontrado('La estación ' . $disp);
            }
            $dia = AttendanceService::DIAS[(int) date('N')];
            $s['clases_hoy'] = $db->table('horario h')->select('h.hora_inicio, h.hora_fin, m.nombre AS materia, g.nombre AS grupo')
                ->join('materia m', 'm.materia_id = h.materia_id')->join('grupo g', 'g.grupo_id = h.grupo_id')
                ->where(['h.salon_id' => $s['salon_id'], 'h.dia' => $dia])
                ->where('h.fecha_inicio_vigencia <=', date('Y-m-d'))
                ->groupStart()->where('h.fecha_fin_vigencia IS NULL')->orWhere('h.fecha_fin_vigencia >=', date('Y-m-d'))->groupEnd()
                ->orderBy('h.hora_inicio')->get()->getResultArray();

            return $s;
        });

        return $this->ok($data + ['hora_servidor' => date(DATE_ATOM)]);
    }

    /**
     * POST /api/estacion/eventos — lectura NFC + foto, o matrícula como respaldo.
     * 200 = procesado (ver "resultado"), 202 = aceptado pendiente de consolidar,
     * 503 = no se pudo guardar en ninguna base: la estación debe conservarlo y reintentar.
     */
    public function eventos()
    {
        $d = $this->validar($this->datos(), [
            'identificador_unico' => 'required|max_length[100]',
            'uid'                 => 'required_without[matricula]|max_length[100]',
            'matricula'           => 'required_without[uid]|max_length[30]',
            'marca_tiempo'        => 'required|valid_date',
        ]);
        $d['dispositivo'] = Contexto::$estacion;

        $r = (new AttendanceService())->procesarEventoEstacion($d);

        // Último resultado de esta estación: lo muestra el simulador de pantalla (/simulador/).
        cache()->save('resultado_estacion_' . md5(Contexto::$estacion), $r['cuerpo'] + [
            'recibido' => date(DATE_ATOM), 'por_matricula' => ! empty($d['matricula']),
        ], 300);

        return $this->ok($r['cuerpo'], $r['http']);
    }

    /**
     * POST /api/estacion/heartbeat — telemetría (estado del lector, cámara, red).
     * Se guarda en MongoDB (o en el outbox si Mongo cae). Nunca falla hacia la estación
     * salvo que ambas bases estén caídas.
     */
    public function heartbeat()
    {
        $d     = $this->datos();
        $ahora = date(DATE_ATOM);
        $doc   = [
            'identificador_unico' => 'hb|' . Contexto::$estacion . '|' . $ahora,
            'sensor_id'           => isset($d['sensor_id']) ? (int) $d['sensor_id'] : null,
            'dispositivo'         => Contexto::$estacion,
            'estado_conexion'     => $d['estado_conexion'] ?? 'en_linea',
            'lector_nfc'          => $d['lector_nfc'] ?? null,
            'camara'              => $d['camara'] ?? null,
            'nivel_senal'         => $d['nivel_senal'] ?? null,
            'errores_fallas'      => $d['errores_fallas'] ?? null,
            'cola_pendiente'      => $d['cola_pendiente'] ?? null,
            'marca_tiempo'        => $ahora,
        ];
        // Última comunicación en caché: el panel de sensores la muestra aunque Mongo esté caído.
        cache()->save('hb_' . md5(Contexto::$estacion), $doc, 86400);

        $donde = 'cache';
        try {
            $donde = EvidenceStore::guardar('telemetria', $doc);
        } catch (Throwable $e) {
            // Telemetría es prescindible: no se reintenta.
        }

        return $this->ok(['ok' => true, 'guardado_en' => $donde, 'hora_servidor' => $ahora]);
    }

    /**
     * POST /api/estacion/lectura-registro — lector de PREFECTURA para vincular
     * tarjetas. Solo deja la última lectura en caché para que la pantalla
     * "Vincular tarjeta NFC" la recoja (GET /api/tarjetas/ultima-lectura).
     */
    public function lecturaRegistro()
    {
        $d = $this->validar($this->datos(), ['uid' => 'required|max_length[100]']);
        $lectura = ['uid' => AttendanceService::normalizarUid($d['uid']), 'dispositivo' => Contexto::$estacion, 'marca_tiempo' => date(DATE_ATOM)];
        cache()->save('lectura_registro_' . md5(Contexto::$estacion), $lectura, 120);
        Publisher::publicar('global', 'lectura_registro', $lectura);

        return $this->ok(['ok' => true]);
    }

    /**
     * GET /api/estacion/ultimo-resultado — el último resultado que recibió esta
     * estación (de la tarjeta real o de una matrícula). Lo consulta la pantalla
     * del simulador para mostrarle al alumno si su asistencia quedó o no.
     */
    public function ultimoResultado()
    {
        $r = cache('resultado_estacion_' . md5(Contexto::$estacion));

        return $this->ok($r ? $r + ['hace_segundos' => max(0, time() - strtotime($r['recibido']))] : ['sin_lecturas' => true]);
    }

    /**
     * POST /api/estacion/lectura-pendiente — modo "rostro en el simulador"
     * (ROSTRO_EN_SIMULADOR=1 en la estación). La estación solo avisa qué tarjeta
     * se leyó; el simulador de pantalla toma la foto con su cámara y envía el
     * evento completo. Si nadie la toma, la estación la envía sola sin foto.
     */
    public function lecturaPendiente()
    {
        $d = $this->validar($this->datos(), [
            'identificador_unico' => 'required|max_length[100]',
            'uid'                 => 'required|max_length[100]',
            'marca_tiempo'        => 'required|valid_date',
        ]);
        cache()->save('lectura_pendiente_' . md5(Contexto::$estacion), [
            'identificador_unico' => $d['identificador_unico'],
            'uid'                 => AttendanceService::normalizarUid($d['uid']),
            'marca_tiempo'        => $d['marca_tiempo'],
            'sensor_id'           => $d['sensor_id'] ?? null,
            'recibido'            => date(DATE_ATOM),
        ], 60);

        return $this->ok(['ok' => true]);
    }

    /**
     * GET /api/estacion/lectura-pendiente — el simulador la toma (y se borra).
     * La estación también la consulta con ?identificador=… cuando se vence la
     * espera: si sigue ahí, nadie tomó la foto y la estación la registra sin ella.
     */
    public function tomarLecturaPendiente()
    {
        $clave = 'lectura_pendiente_' . md5(Contexto::$estacion);
        $l     = cache($clave);
        $solo  = (string) ($this->request->getGet('identificador') ?? '');
        if (! $l || ($solo !== '' && $l['identificador_unico'] !== $solo)) {
            return $this->ok(['pendiente' => false]);
        }
        cache()->delete($clave);

        return $this->ok(['pendiente' => true, 'hace_segundos' => max(0, time() - strtotime($l['recibido']))] + $l);
    }
}
