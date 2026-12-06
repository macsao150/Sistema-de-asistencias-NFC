<?php

namespace App\Controllers\Api;

use App\Libraries\Api\ApiException;
use App\Libraries\Data\Tidb;
use App\Services\AttendanceService;
use App\Services\Bitacora;
use CodeIgniter\Database\BaseConnection;

/**
 * Horarios (pantallas 13 y 14). Los horarios NO se guardan en las
 * estaciones: se consultan en cada lectura, así que un cambio aquí se
 * refleja de inmediato en el siguiente registro.
 *
 * Validación de cruces: un bloque no puede empalmarse con otro del mismo
 * salón, del mismo profesor o del mismo grupo en el mismo día y vigencia.
 */
class HorariosController extends BaseApiController
{
    private const REGLAS = [
        'materia_id'  => 'required|is_natural_no_zero',
        'grupo_id'    => 'required|is_natural_no_zero',
        'profesor_id' => 'required|is_natural_no_zero',
        'salon_id'    => 'required|is_natural_no_zero',
        'dia'         => 'required|in_list[lunes,martes,miercoles,jueves,viernes,sabado,domingo]',
        'hora_inicio' => 'required|regex_match[/^\d{2}:\d{2}(:\d{2})?$/]',
        'hora_fin'    => 'required|regex_match[/^\d{2}:\d{2}(:\d{2})?$/]',
        'tolerancia_minutos'    => 'permit_empty|is_natural',
        'fecha_inicio_vigencia' => 'required|valid_date[Y-m-d]',
        'fecha_fin_vigencia'    => 'permit_empty|valid_date[Y-m-d]',
    ];

    /**
     * GET /api/horarios?salon_id=&grupo_id=&profesor_id=&dia=&todos=1
     * Por omisión solo los bloques vigentes (o futuros): un bloque quitado que
     * tenía clases se conserva para el historial, pero ya no aparece aquí.
     */
    public function index()
    {
        $f = array_filter([
            'h.salon_id' => $this->entero('salon_id'), 'h.grupo_id' => $this->entero('grupo_id'),
            'h.profesor_id' => $this->entero('profesor_id'), 'h.dia' => $this->request->getGet('dia'),
        ]);
        $todos = $this->request->getGet('todos') === '1';
        $hoy   = date('Y-m-d');

        return $this->ok(Tidb::run(static fn (BaseConnection $db) => $db->table('horario h')
            ->select('h.*, m.nombre AS materia, g.nombre AS grupo, p.nombre AS profesor, sa.nombre AS salon')
            ->join('materia m', 'm.materia_id = h.materia_id')->join('grupo g', 'g.grupo_id = h.grupo_id')
            ->join('profesor p', 'p.profesor_id = h.profesor_id')->join('salon sa', 'sa.salon_id = h.salon_id')
            ->where($f)
            ->when(! $todos, static fn ($q) => $q->groupStart()->where('h.fecha_fin_vigencia IS NULL')->orWhere('h.fecha_fin_vigencia >=', $hoy)->groupEnd())
            ->orderBy("FIELD(h.dia,'lunes','martes','miercoles','jueves','viernes','sabado','domingo')", '', false)
            ->orderBy('h.hora_inicio')->get()->getResultArray()));
    }

    public function crear()
    {
        $d  = $this->normalizar($this->validar($this->datos(), self::REGLAS));
        $id = Tidb::transaccion(function (BaseConnection $db) use ($d) {
            $this->verificarCruces($db, $d);
            $db->table('horario')->insert($d);

            return (int) $db->insertID();
        });
        Bitacora::registrar('alta_horario', 'horario #' . $id, "Bloque {$d['dia']} {$d['hora_inicio']}-{$d['hora_fin']}", null, null, null, $d);

        return $this->ok(['horario_id' => $id, 'mensaje' => 'Bloque agregado al horario.'], 201);
    }

    public function actualizar(int $id)
    {
        $d     = $this->normalizar($this->validar($this->datos(), self::REGLAS));
        $antes = Tidb::transaccion(function (BaseConnection $db) use ($d, $id) {
            $antes = $db->table('horario')->where('horario_id', $id)->get()->getRowArray() ?? throw ApiException::noEncontrado('El bloque');
            $this->verificarCruces($db, $d, $id);
            $db->table('horario')->where('horario_id', $id)->update($d);

            return $antes;
        });
        Bitacora::registrar('actualizacion_horario', 'horario #' . $id, 'Actualización de horario', null, null, $antes, $d);

        return $this->ok(['mensaje' => 'Horario actualizado. El cambio se aplica a las siguientes lecturas.']);
    }

    /**
     * DELETE /api/horarios/{id}. Si el bloque ya tiene clases registradas no
     * se borra (se perdería historial): se termina su vigencia ayer.
     */
    public function eliminar(int $id)
    {
        $msg = Tidb::transaccion(static function (BaseConnection $db) use ($id) {
            $db->table('horario')->where('horario_id', $id)->get()->getRowArray() ?? throw ApiException::noEncontrado('El bloque');
            if ($db->table('sesion')->where('horario_id', $id)->countAllResults()) {
                $db->table('horario')->where('horario_id', $id)->update(['fecha_fin_vigencia' => date('Y-m-d', strtotime('-1 day'))]);

                return 'Bloque quitado del horario. Sus clases anteriores se conservan en el historial.';
            }
            $db->table('horario')->where('horario_id', $id)->delete();

            return 'Bloque eliminado.';
        });
        Bitacora::registrar('baja_horario', 'horario #' . $id, $msg);

        return $this->ok(['mensaje' => $msg]);
    }

    /** POST /api/horarios/copiar { salon_id, dia_origen, dias_destino[] } — reemplaza los bloques de los días destino. */
    public function copiar()
    {
        $d = $this->validar($this->datos(), [
            'salon_id' => 'required|is_natural_no_zero',
            'dia_origen' => 'required|in_list[lunes,martes,miercoles,jueves,viernes,sabado,domingo]',
            'dias_destino' => 'required',
        ]);
        $destinos = array_values(array_intersect((array) $d['dias_destino'], AttendanceService::DIAS));

        $n = Tidb::transaccion(function (BaseConnection $db) use ($d, $destinos) {
            $origen = $db->table('horario')->where(['salon_id' => $d['salon_id'], 'dia' => $d['dia_origen']])->get()->getResultArray();
            $n = 0;
            foreach ($destinos as $dia) {
                if ($dia === $d['dia_origen']) {
                    continue;
                }
                // Bloques sin historial se borran; con historial se cierran.
                foreach ($db->table('horario')->where(['salon_id' => $d['salon_id'], 'dia' => $dia])->get()->getResultArray() as $h) {
                    $db->table('sesion')->where('horario_id', $h['horario_id'])->countAllResults()
                        ? $db->table('horario')->where('horario_id', $h['horario_id'])->update(['fecha_fin_vigencia' => date('Y-m-d', strtotime('-1 day'))])
                        : $db->table('horario')->where('horario_id', $h['horario_id'])->delete();
                }
                foreach ($origen as $h) {
                    unset($h['horario_id']);
                    $h['dia'] = $dia;
                    $h['fecha_inicio_vigencia'] = max($h['fecha_inicio_vigencia'], date('Y-m-d'));
                    $this->verificarCruces($db, $h);
                    $db->table('horario')->insert($h);
                    $n++;
                }
            }

            return $n;
        });
        Bitacora::registrar('copia_horario', 'salon #' . $d['salon_id'], "Distribución de {$d['dia_origen']} copiada a " . implode(', ', $destinos));

        return $this->ok(['mensaje' => "Se copiaron {$n} bloques."]);
    }

    private function normalizar(array $d): array
    {
        $out = array_intersect_key($d, self::REGLAS);
        foreach (['hora_inicio', 'hora_fin'] as $k) {
            $out[$k] = strlen($out[$k]) === 5 ? $out[$k] . ':00' : $out[$k];
        }
        if ($out['hora_fin'] <= $out['hora_inicio']) {
            throw ApiException::validacion(['hora_fin' => 'La hora de fin debe ser posterior a la de inicio.']);
        }
        $out['tolerancia_minutos'] = ($out['tolerancia_minutos'] ?? '') === '' ? 10 : (int) $out['tolerancia_minutos'];
        $out['fecha_fin_vigencia'] = ($out['fecha_fin_vigencia'] ?? '') ?: null;

        return $out;
    }

    private function verificarCruces(BaseConnection $db, array $d, ?int $excluir = null): void
    {
        foreach (['salon_id' => 'el salón', 'profesor_id' => 'el profesor', 'grupo_id' => 'el grupo'] as $campo => $que) {
            $b = $db->table('horario')->where($campo, $d[$campo])->where('dia', $d['dia'])
                ->where('hora_inicio <', $d['hora_fin'])->where('hora_fin >', $d['hora_inicio'])
                ->groupStart()->where('fecha_fin_vigencia IS NULL')->orWhere('fecha_fin_vigencia >=', $d['fecha_inicio_vigencia'])->groupEnd();
            if (! empty($d['fecha_fin_vigencia'])) {
                $b->where('fecha_inicio_vigencia <=', $d['fecha_fin_vigencia']);
            }
            if ($excluir) {
                $b->where('horario_id !=', $excluir);
            }
            if ($b->countAllResults()) {
                throw ApiException::conflicto("Cruce de horario: {$que} ya tiene una clase en ese bloque.");
            }
        }
    }
}
