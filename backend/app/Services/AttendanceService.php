<?php

namespace App\Services;

use App\Libraries\Data\Mongo;
use App\Libraries\Data\Tidb;
use App\Libraries\Facial\CompreFaceClient;
use App\Libraries\Realtime\Publisher;
use App\Libraries\Resilience\ServiceUnavailableException;
use CodeIgniter\Database\BaseConnection;
use DateTimeImmutable;
use DateTimeZone;
use Throwable;

/**
 * NÚCLEO DEL SISTEMA: procesa cada lectura de una estación de salón
 * (tarjeta NFC + foto) y decide si se registra asistencia.
 *
 * Flujo normal (documento de diseño, sección 1):
 *   1. Idempotencia: si el identificador_unico ya se procesó, se devuelve el
 *      mismo resultado sin volver a registrar.
 *   2. Verificación facial en CompreFace (con cortacircuitos).
 *   3. Validación académica en TiDB: tarjeta -> alumno -> sensor -> salón ->
 *      horario vigente -> grupo -> sesión -> estado (presente/retardo).
 *   4. Consolidación en TiDB (tabla asistencia, llave única alumno+sesión).
 *   5. Evidencia en MongoDB (evento_lectura_nfc, verificacion_facial, alerta)
 *      o en outbox_eventos si MongoDB está caído.
 *   6. Aviso en tiempo real al panel del profesor.
 *
 * Comportamiento ante fallos:
 *   - CompreFace caído   -> se registra con evidencia "nfc_pendiente_facial" (Escenario C).
 *   - MongoDB caído      -> la asistencia se consolida; la evidencia va al outbox (Escenario A).
 *   - TiDB caído         -> el evento se guarda en MongoDB como "pendiente_consolidar"
 *                           y ReconciliationService lo consolida al volver TiDB (Escenario B).
 *   - Ambas bases caídas -> HTTP 503; la estación conserva el evento en SQLite (Escenarios D/E).
 */
class AttendanceService
{
    public const DIAS = [1 => 'lunes', 2 => 'martes', 3 => 'miercoles', 4 => 'jueves', 5 => 'viernes', 6 => 'sabado', 7 => 'domingo'];

    public const MOTIVOS = [
        'tarjeta_no_asignada' => 'La tarjeta no está asignada a ningún alumno.',
        'tarjeta_bloqueada'   => 'La tarjeta está bloqueada.',
        'alumno_inactivo'     => 'El alumno está dado de baja.',
        'sensor_no_registrado'=> 'La estación no está registrada en el sistema.',
        'sin_clase_en_salon'  => 'No hay una clase programada en este salón en este momento.',
        'grupo_incorrecto'    => 'El alumno no pertenece al grupo que tiene clase en este salón.',
        'rostro_no_coincide'  => 'El rostro no corresponde al dueño de la tarjeta.',
        'rostro_no_concluyente' => 'No se pudo confirmar el rostro. Intenta de nuevo mirando a la cámara.',
        'matricula_no_encontrada' => 'No hay ningún alumno con esa matrícula.',
    ];

    private CompreFaceClient $facial;

    public function __construct(?CompreFaceClient $facial = null)
    {
        $this->facial = $facial ?? new CompreFaceClient();
    }

    /**
     * Punto de entrada para POST /api/estacion/eventos.
     *
     * @param array $e {identificador_unico, uid|matricula, dispositivo, sensor_id?, marca_tiempo, imagen_base64?, intensidad_senal?, tipo_movimiento?, origen?}
     *                 Con "matricula" (sin uid) el alumno se identifica por su matrícula: es el
     *                 respaldo cuando falla su tarjeta o su rostro. Queda con evidencia "matricula"
     *                 y genera una alerta para que prefectura lo revise.
     * @return array{http:int, cuerpo:array}
     */
    public function procesarEventoEstacion(array $e): array
    {
        $e['matricula']  = isset($e['matricula']) ? trim((string) $e['matricula']) : '';
        $e['uid']        = $e['matricula'] === '' ? self::normalizarUid((string) ($e['uid'] ?? '')) : null;
        $ts              = self::fecha($e['marca_tiempo']);
        $eventoId        = EvidenceStore::idDeterminista($e['identificador_unico']);
        // Una foto (imagen_base64) o hasta 3 cuadros seguidos (imagenes_base64): se usa el que mejor reconozca.
        $imagenes = [];
        foreach (array_slice((array) ($e['imagenes_base64'] ?? []), 0, 3) as $b64) {
            if (is_string($b64) && ($bin = base64_decode($b64, true))) {
                $imagenes[] = $bin;
            }
        }
        if (! $imagenes && ! empty($e['imagen_base64']) && ($bin = base64_decode($e['imagen_base64'], true))) {
            $imagenes[] = $bin;
        }
        unset($e['imagenes_base64']);

        // 1) Idempotencia en MongoDB (si está disponible).
        $previo = $this->buscarEventoPrevio($eventoId);
        if ($previo && ($previo['estado_consolidacion'] ?? '') !== 'pendiente_consolidar') {
            return ['http' => 200, 'cuerpo' => $this->respuestaDesdeEvento($previo, true)];
        }

        // 2) Verificación facial (independiente de las bases de datos).
        $facialRes = $this->verificarRostros($imagenes);
        $imagen    = $imagenes[$facialRes['indice'] ?? 0] ?? null;
        unset($facialRes['indice']);

        // 3-6) Validación y consolidación en TiDB.
        try {
            $decision = Tidb::transaccion(fn (BaseConnection $db) => $this->evaluarYConsolidar($db, $e, $ts, $eventoId, $facialRes));
        } catch (ServiceUnavailableException $ex) {
            if ($ex->servicio !== 'tidb') {
                throw $ex;
            }

            return $this->guardarPendienteDeConsolidar($e, $ts, $eventoId, $facialRes, $imagen);
        }

        $this->guardarEvidencia($e, $ts, $eventoId, $facialRes, $decision, $imagen);
        $this->notificar($decision);

        return ['http' => 200, 'cuerpo' => self::respuesta($decision)];
    }

    /**
     * Valida y, si procede, inserta la asistencia. Usada también por
     * ReconciliationService con la marca de tiempo ORIGINAL del evento.
     */
    public function evaluarYConsolidar(BaseConnection $db, array $e, DateTimeImmutable $ts, string $eventoId, array $facialRes): array
    {
        $d = ['evento_id' => $eventoId, 'resultado' => 'rechazada', 'motivo_rechazo' => null, 'estado' => null,
            'alumno' => null, 'sesion' => null, 'sensor_id' => $e['sensor_id'] ?? null, 'facial' => $facialRes,
            'evidencia' => null, 'asistencia_id' => null, 'marca_tiempo' => $ts->format(DATE_ATOM), 'uid' => $e['uid']];

        // Idempotencia en TiDB: ¿ya existe una asistencia con este evento?
        $ya = $db->table('asistencia')->where('evento_id', $eventoId)->get()->getRowArray();
        if ($ya) {
            return $this->decisionDesdeAsistencia($db, $ya, $d) + ['duplicado' => true];
        }

        // Sensor
        $sensor = $db->table('sensor')->where('identificador_dispositivo', $e['dispositivo'])->get()->getRowArray();
        if (! $sensor || ! $sensor['activo']) {
            return ['motivo_rechazo' => 'sensor_no_registrado'] + $d;
        }
        $d['sensor_id'] = (int) $sensor['sensor_id'];

        // Alumno: por su tarjeta o, como respaldo, por su matrícula
        $porMatricula = ! empty($e['matricula']);
        if ($porMatricula) {
            $alumno = $db->table('alumno')->where('matricula', $e['matricula'])->get()->getRowArray();
            if (! $alumno) {
                return ['motivo_rechazo' => 'matricula_no_encontrada'] + $d;
            }
        } else {
            $tarjeta = $db->table('tarjeta_nfc')->where('uid', $e['uid'])->get()->getRowArray();
            if (! $tarjeta || $tarjeta['alumno_id'] === null) {
                $d['motivo_rechazo'] = 'tarjeta_no_asignada';
                $d['alerta']         = ['tipo' => 'tarjeta_no_asignada', 'mensaje' => "Tarjeta {$e['uid']} no asignada usada en {$e['dispositivo']}"];

                return $d;
            }
            if (! $tarjeta['activa']) {
                $d['motivo_rechazo'] = 'tarjeta_bloqueada';
                $d['alerta']         = ['tipo' => 'tarjeta_bloqueada', 'mensaje' => "Tarjeta bloqueada {$e['uid']} usada en {$e['dispositivo']}"];

                return $d;
            }
            $alumno = $db->table('alumno')->where('alumno_id', $tarjeta['alumno_id'])->get()->getRowArray();
        }
        $d['alumno'] = $alumno ? ['alumno_id' => (int) $alumno['alumno_id'], 'nombre' => $alumno['nombre'], 'matricula' => $alumno['matricula']] : null;
        if (! $alumno || ! $alumno['activo']) {
            return ['motivo_rechazo' => 'alumno_inactivo'] + $d;
        }

        // Comparación NFC vs rostro
        $tieneRegistroFacial = (bool) $db->table('registro_facial')->where(['alumno_id' => $alumno['alumno_id'], 'activo' => 1])->countAllResults();
        $facial = $this->compararRostro($facialRes, $alumno['matricula'], $tieneRegistroFacial);
        $d['facial'] = $facial;
        if ($facial['resultado'] === 'no_coincide') {
            $d['motivo_rechazo'] = 'rostro_no_coincide';
            $d['alerta'] = ['tipo' => 'suplantacion', 'mensaje' => "Posible suplantación: tarjeta de {$alumno['nombre']} ({$alumno['matricula']}) con rostro de {$facial['sujeto']}"];

            return $d;
        }
        if ($facial['resultado'] === 'no_concluyente') {
            return ['motivo_rechazo' => 'rostro_no_concluyente', 'resultado' => 'reintentar'] + $d;
        }

        // Horario vigente del salón
        $horario = $this->horarioVigente($db, (int) $sensor['salon_id'], $ts);
        if (! $horario) {
            return ['motivo_rechazo' => 'sin_clase_en_salon'] + $d;
        }
        $enGrupo = $db->table('alumno_grupo')->where(['alumno_id' => $alumno['alumno_id'], 'grupo_id' => $horario['grupo_id']])->countAllResults();
        if (! $enGrupo) {
            return ['motivo_rechazo' => 'grupo_incorrecto'] + $d;
        }

        $sesion   = $this->obtenerOCrearSesion($db, (int) $horario['horario_id'], $ts->format('Y-m-d'));
        $d['sesion'] = ['sesion_id' => $sesion, 'grupo_id' => (int) $horario['grupo_id'], 'horario_id' => (int) $horario['horario_id']];

        $tolerancia = $sensor['tolerancia_minutos'] !== null ? (int) $sensor['tolerancia_minutos'] : (int) $horario['tolerancia_minutos'];
        $limite     = new DateTimeImmutable($ts->format('Y-m-d') . ' ' . $horario['hora_inicio'], $ts->getTimezone());
        $estado     = $ts <= $limite->modify("+{$tolerancia} minutes") ? 'presente' : 'retardo';
        $evidencia  = $porMatricula ? 'matricula' : ($facial['resultado'] === 'coincide' ? 'nfc_facial' : 'nfc_pendiente_facial');

        // ¿Ya tenía asistencia en esta sesión?
        $existente = $db->table('asistencia')->where(['alumno_id' => $alumno['alumno_id'], 'sesion_id' => $sesion])->get()->getRowArray();
        $fila = [
            'alumno_id' => (int) $alumno['alumno_id'], 'sesion_id' => $sesion, 'evento_id' => $eventoId,
            'estado' => $estado, 'registro_manual' => 0, 'verificado_nfc' => $porMatricula ? 0 : 1,
            'verificado_facial' => $facial['resultado'] === 'coincide' ? 1 : 0, 'evidencia' => $evidencia,
            'fecha_hora_registro' => $ts->format('Y-m-d H:i:s'),
        ];

        if ($existente) {
            // Una falta generada por el cierre automático se corrige si llega
            // (tarde, por la cola) un evento válido capturado dentro de la clase.
            if ($existente['evidencia'] === 'cierre_automatico') {
                $db->table('asistencia')->where('asistencia_id', $existente['asistencia_id'])
                    ->update($fila + ['fecha_hora_modificacion' => date('Y-m-d H:i:s')]);
                $d['asistencia_id'] = (int) $existente['asistencia_id'];
                $d['corrige_falta'] = true;
            } else {
                return $this->decisionDesdeAsistencia($db, $existente, $d) + ['duplicado' => true];
            }
        } else {
            try {
                $db->table('asistencia')->insert($fila);
                $d['asistencia_id'] = (int) $db->insertID();
            } catch (Throwable $ex) {
                if (str_contains($ex->getMessage(), 'Duplicate') || $ex->getCode() === 1062) {
                    // Carrera entre dos lecturas simultáneas: gana la primera.
                    $existente = $db->table('asistencia')->where(['alumno_id' => $alumno['alumno_id'], 'sesion_id' => $sesion])->get()->getRowArray();

                    return $this->decisionDesdeAsistencia($db, $existente, $d) + ['duplicado' => true];
                }

                throw $ex;
            }
        }

        if ($porMatricula) {
            $d['alerta'] = ['tipo' => 'registro_matricula', 'mensaje' => "Asistencia de {$alumno['nombre']} ({$alumno['matricula']}) registrada con matrícula en {$e['dispositivo']}: revisar"];
        }

        return ['resultado' => $estado === 'presente' ? 'valida' : 'retardo', 'estado' => $estado, 'evidencia' => $evidencia] + $d;
    }

    // ------------------------------------------------------------------ facial

    /**
     * Varias fotos del mismo intento: se queda con la de mayor similitud.
     * "indice" dice cuál foto se eligió (para guardarla como evidencia).
     */
    public function verificarRostros(array $imagenes): array
    {
        $mejor = ['resultado' => 'sin_captura', 'sujeto' => null, 'similitud' => null, 'indice' => 0];
        $orden = ['sin_captura' => 0, 'servicio_no_disponible' => 1, 'sin_rostro' => 2, 'reconocido' => 3];
        $candidatos = [];
        foreach (array_values($imagenes) as $i => $img) {
            $r = $this->verificarRostro($img) + ['indice' => $i];
            foreach ($r['candidatos'] ?? [] as $c) {
                $candidatos[$c['sujeto']] = max($candidatos[$c['sujeto']] ?? 0, $c['similitud']);
            }
            if ($orden[$r['resultado']] > $orden[$mejor['resultado']]
                || ($r['resultado'] === $mejor['resultado'] && (float) $r['similitud'] > (float) $mejor['similitud'])) {
                $mejor = $r;
            }
            if ($r['resultado'] === 'servicio_no_disponible') {
                break; // no insistir con un servicio caído
            }
        }
        arsort($candidatos);
        $mejor['candidatos'] = array_map(static fn ($s, $v) => ['sujeto' => (string) $s, 'similitud' => $v], array_keys($candidatos), $candidatos);

        return $mejor;
    }

    /** @return array{resultado:string, sujeto:?string, similitud:?float} */
    public function verificarRostro(?string $imagen): array
    {
        if ($imagen === null || $imagen === false || $imagen === '') {
            return ['resultado' => 'sin_captura', 'sujeto' => null, 'similitud' => null];
        }

        try {
            $r = $this->facial->reconocer($imagen);
            if (! $r['hay_rostro']) {
                return ['resultado' => 'sin_rostro', 'sujeto' => null, 'similitud' => null];
            }

            return ['resultado' => 'reconocido', 'sujeto' => $r['sujeto'], 'similitud' => $r['similitud'],
                'candidatos' => array_map(static fn ($s, $v) => ['sujeto' => (string) $s, 'similitud' => $v], array_keys($r['candidatos'] ?? []), $r['candidatos'] ?? [])];
        } catch (ServiceUnavailableException) {
            return ['resultado' => 'servicio_no_disponible', 'sujeto' => null, 'similitud' => null];
        } catch (Throwable $ex) {
            log_message('error', '[facial] ' . $ex->getMessage());

            return ['resultado' => 'servicio_no_disponible', 'sujeto' => null, 'similitud' => null];
        }
    }

    /**
     * Convierte el resultado bruto de CompreFace en una decisión:
     *   coincide | no_coincide | no_concluyente | servicio_no_disponible | sin_registro_facial | sin_captura
     */
    public function compararRostro(array $f, string $matricula, bool $tieneRegistroFacial): array
    {
        $umbral = $this->facial->umbral();
        if (in_array($f['resultado'], ['servicio_no_disponible', 'sin_captura'], true)) {
            return $f;
        }
        if (! $tieneRegistroFacial) {
            return ['resultado' => 'sin_registro_facial'] + $f;
        }
        if ($f['resultado'] === 'sin_rostro') {
            return ['resultado' => 'no_concluyente'] + $f;
        }
        $sim = (float) ($f['similitud'] ?? 0);
        // Similitud con el dueño de la tarjeta, aunque no haya quedado primero.
        $delDueno = (string) $f['sujeto'] === $matricula ? $sim : null;
        foreach ($f['candidatos'] ?? [] as $c) {
            if ((string) $c['sujeto'] === $matricula) {
                $delDueno = max((float) $delDueno, (float) $c['similitud']);
            }
        }
        $f['similitud_dueno'] = $delDueno;
        $f['umbral']          = $umbral;
        // Coincide si el dueño supera el umbral y nadie más se le adelanta claramente.
        if ($delDueno !== null && $delDueno >= $umbral && ($sim - $delDueno) < 0.03) {
            return ['resultado' => 'coincide'] + $f;
        }
        if ($f['sujeto'] !== null && (string) $f['sujeto'] !== $matricula && $sim >= $umbral) {
            return ['resultado' => 'no_coincide'] + $f;
        }

        return ['resultado' => 'no_concluyente'] + $f;
    }

    // ------------------------------------------------------------- horarios

    public function horarioVigente(BaseConnection $db, int $salonId, DateTimeImmutable $ts): ?array
    {
        $anticipacion = (int) (env('MINUTOS_ANTICIPACION') ?: 15);
        $hora         = $ts->format('H:i:s');
        $desde        = $ts->modify("+{$anticipacion} minutes")->format('H:i:s');
        $fecha        = $ts->format('Y-m-d');

        return $db->table('horario')
            ->where('salon_id', $salonId)
            ->where('dia', self::DIAS[(int) $ts->format('N')])
            ->where('hora_inicio <=', $desde)
            ->where('hora_fin >', $hora)
            ->where('fecha_inicio_vigencia <=', $fecha)
            ->groupStart()->where('fecha_fin_vigencia IS NULL')->orWhere('fecha_fin_vigencia >=', $fecha)->groupEnd()
            ->orderBy('hora_inicio', 'ASC')
            ->get(1)->getRowArray();
    }

    public function obtenerOCrearSesion(BaseConnection $db, int $horarioId, string $fecha): int
    {
        $row = $db->table('sesion')->where(['horario_id' => $horarioId, 'fecha' => $fecha])->get()->getRowArray();
        if ($row) {
            return (int) $row['sesion_id'];
        }
        $db->table('sesion')->ignore(true)->insert(['horario_id' => $horarioId, 'fecha' => $fecha, 'cerrada' => 0]);

        return (int) $db->table('sesion')->where(['horario_id' => $horarioId, 'fecha' => $fecha])->get()->getRow()->sesion_id;
    }

    // ------------------------------------------------------ Escenario B (TiDB caído)

    private function guardarPendienteDeConsolidar(array $e, DateTimeImmutable $ts, string $eventoId, array $facialRes, ?string $imagen): array
    {
        $doc = $this->docEvento($e, $ts, $eventoId, [
            'resultado' => 'pendiente_consolidar', 'motivo_rechazo' => null, 'estado_consolidacion' => 'pendiente_consolidar',
        ]);
        $doc['facial_previo'] = $facialRes;
        if ($imagen) {
            $doc['imagen_base64'] = base64_encode($imagen);
        }

        try {
            EvidenceStore::escribirEnMongo('evento_lectura', $doc);
        } catch (ServiceUnavailableException) {
            // Escenario E: ninguna base disponible -> 503 para que la estación reintente.
            throw new ServiceUnavailableException('tidb', 'TiDB y MongoDB no disponibles');
        }

        Publisher::publicar('global', 'evento_pendiente', ['dispositivo' => $e['dispositivo'], 'marca_tiempo' => $ts->format(DATE_ATOM)]);

        return ['http' => 202, 'cuerpo' => [
            'resultado' => 'pendiente_consolidar', 'evento_id' => $eventoId,
            'mensaje'   => 'Lectura recibida. Se confirmará en cuanto el sistema se restablezca.',
            'servicio_degradado' => 'tidb',
        ]];
    }

    // --------------------------------------------------------------- evidencia

    public function guardarEvidencia(array $e, DateTimeImmutable $ts, string $eventoId, array $facialRes, array $d, ?string $imagen, ?BaseConnection $db = null): void
    {
        if (! empty($d['duplicado'])) {
            return; // el evento original ya dejó su evidencia
        }
        $doc = $this->docEvento($e, $ts, $eventoId, [
            'sensor_id'            => $d['sensor_id'],
            'alumno_id'            => $d['alumno']['alumno_id'] ?? null,
            'sesion_id'            => $d['sesion']['sesion_id'] ?? null,
            'resultado'            => $d['resultado'],
            'estado'               => $d['estado'],
            'motivo_rechazo'       => $d['motivo_rechazo'],
            'evidencia'            => $d['evidencia'],
            'estado_consolidacion' => $d['asistencia_id'] ? 'consolidado' : ($d['resultado'] === 'reintentar' ? 'reintentar' : 'rechazado'),
            'asistencia_id'        => $d['asistencia_id'],
        ]);

        $verif = [
            'identificador_unico'    => $e['identificador_unico'],
            'evento_id'              => $eventoId,
            'alumno_identificado_id' => $d['alumno']['alumno_id'] ?? null,
            'sujeto_compreface'      => $d['facial']['sujeto'] ?? null,
            'resultado'              => $d['facial']['resultado'],
            'confianza'              => $d['facial']['similitud_dueno'] ?? $d['facial']['similitud'] ?? null,
            'coincide_con_tarjeta'   => ($d['facial']['resultado'] ?? '') === 'coincide',
            'marca_tiempo'           => $ts->format(DATE_ATOM),
        ];
        // Escenario C: se conserva la foto para revisión posterior.
        if ($imagen && in_array($d['facial']['resultado'], ['servicio_no_disponible', 'sin_registro_facial', 'no_coincide'], true)) {
            $verif['imagen_base64'] = base64_encode($imagen);
        }

        try {
            $guardar = function (?BaseConnection $c) use ($doc, $verif, $d, $e): void {
                EvidenceStore::guardar('evento_lectura', $doc, $d['asistencia_id'], $c);
                EvidenceStore::guardar('verificacion', $verif, $d['asistencia_id'], $c);
                if (! empty($d['alerta'])) {
                    Bitacora::alerta($d['alerta']['tipo'], $d['alerta']['mensaje'], $d['sensor_id'], $d['alumno']['alumno_id'] ?? null, 'alerta|' . $e['identificador_unico'], $c);
                }
            };
            $guardar($db);
        } catch (Throwable $ex) {
            // La asistencia YA está consolidada; perder evidencia no debe romper la respuesta.
            log_message('critical', '[evidencia] no se pudo guardar el evento ' . $eventoId . ': ' . $ex->getMessage());
        }
    }

    private function docEvento(array $e, DateTimeImmutable $ts, string $eventoId, array $extra): array
    {
        return [
            '_id'                 => $eventoId,
            'identificador_unico' => $e['identificador_unico'],
            'uid_tarjeta'         => $e['uid'] ?? null,
            'matricula'           => ($e['matricula'] ?? '') !== '' ? $e['matricula'] : null,
            'sensor_id'           => $e['sensor_id'] ?? null,
            'dispositivo'         => $e['dispositivo'],
            'marca_tiempo'        => $ts->format(DATE_ATOM),
            'fecha_recepcion'     => date(DATE_ATOM),
            'tipo_movimiento'     => $e['tipo_movimiento'] ?? 'entrada',
            'intensidad_senal'    => $e['intensidad_senal'] ?? null,
            'origen'              => $e['origen'] ?? 'en_linea',
        ] + $extra;
    }

    private function notificar(array $d): void
    {
        if (empty($d['sesion']['sesion_id']) || ! empty($d['duplicado'])) {
            return;
        }
        Publisher::publicar('sesion:' . $d['sesion']['sesion_id'], 'asistencia', [
            'alumno_id' => $d['alumno']['alumno_id'] ?? null, 'estado' => $d['estado'],
            'evidencia' => $d['evidencia'], 'marca_tiempo' => $d['marca_tiempo'], 'nombre' => $d['alumno']['nombre'] ?? null,
        ]);
        Publisher::publicar('global', 'asistencia', ['sesion_id' => $d['sesion']['sesion_id'], 'estado' => $d['estado']]);
    }

    // ----------------------------------------------------------------- helpers

    private function buscarEventoPrevio(string $eventoId): ?array
    {
        try {
            return Mongo::run(static fn ($db) => $db->selectCollection(Mongo::EVENTOS)
                ->findOne(['_id' => new \MongoDB\BSON\ObjectId($eventoId)], ['projection' => ['imagen_base64' => 0]]));
        } catch (Throwable) {
            return null; // Mongo caído: la idempotencia la garantiza TiDB.
        }
    }

    private function decisionDesdeAsistencia(BaseConnection $db, array $a, array $d): array
    {
        $al = $db->table('alumno')->select('alumno_id, nombre, matricula')->where('alumno_id', $a['alumno_id'])->get()->getRowArray();

        return [
            'resultado' => 'duplicado', 'estado' => $a['estado'], 'evidencia' => $a['evidencia'],
            'alumno' => $al, 'sesion' => ['sesion_id' => (int) $a['sesion_id']], 'asistencia_id' => (int) $a['asistencia_id'],
        ] + $d;
    }

    private function respuestaDesdeEvento(array $ev, bool $duplicado): array
    {
        return [
            'resultado' => $duplicado ? 'duplicado' : ($ev['resultado'] ?? null),
            'estado'    => $ev['estado'] ?? null,
            'evento_id' => (string) $ev['_id'],
            'mensaje'   => 'Este registro ya había sido procesado.',
        ];
    }

    public static function respuesta(array $d): array
    {
        $mensajes = [
            'valida'     => 'Asistencia registrada.',
            'retardo'    => 'Asistencia registrada con retardo.',
            'duplicado'  => 'Tu asistencia ya estaba registrada en esta clase.',
            'reintentar' => self::MOTIVOS['rostro_no_concluyente'],
        ];

        return [
            'resultado'      => $d['resultado'],
            'estado'         => $d['estado'],
            'evidencia'      => $d['evidencia'],
            'motivo_rechazo' => $d['motivo_rechazo'],
            'mensaje'        => $d['motivo_rechazo'] && $d['resultado'] !== 'reintentar'
                ? (self::MOTIVOS[$d['motivo_rechazo']] ?? 'Registro rechazado.')
                : ($mensajes[$d['resultado']] ?? ''),
            'alumno'         => $d['alumno'] ? ['nombre' => $d['alumno']['nombre'], 'matricula' => $d['alumno']['matricula']] : null,
            'facial'         => $d['facial']['resultado'] ?? null,
            // Para calibrar en las pruebas: similitud con el dueño de la tarjeta y umbral usado.
            'similitud'      => isset($d['facial']['similitud_dueno']) ? round((float) $d['facial']['similitud_dueno'], 3) : null,
            'umbral'         => $d['facial']['umbral'] ?? null,
            'evento_id'      => $d['evento_id'],
            'servicio_degradado' => ($d['facial']['resultado'] ?? '') === 'servicio_no_disponible' ? 'facial' : null,
        ];
    }

    public static function normalizarUid(string $uid): string
    {
        $hex = strtoupper(preg_replace('/[^0-9A-Fa-f]/', '', $uid));

        return implode(':', str_split($hex, 2));
    }

    public static function fecha(string $iso): DateTimeImmutable
    {
        return (new DateTimeImmutable($iso))->setTimezone(new DateTimeZone(app_timezone()));
    }
}
