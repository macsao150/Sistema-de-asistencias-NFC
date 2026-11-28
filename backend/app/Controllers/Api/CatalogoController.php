<?php

namespace App\Controllers\Api;

use App\Libraries\Api\ApiException;
use App\Libraries\Data\Tidb;
use App\Services\Bitacora;
use CodeIgniter\Database\BaseConnection;
use Throwable;

/**
 * CRUD genérico para catálogos sencillos:
 *   /api/catalogos/carreras, periodos, salones, grupos, materias
 *
 * Para agregar un catálogo nuevo basta con añadir una entrada en ENTIDADES
 * (tabla, llave primaria, campos editables con sus reglas y la consulta de
 * listado). Los catálogos con lógica especial (alumnos, profesores, tarjetas,
 * sensores, horarios, usuarios) tienen su propio controlador.
 */
class CatalogoController extends BaseApiController
{
    private const ENTIDADES = [
        'carreras' => [
            'tabla' => 'carrera', 'pk' => 'carrera_id', 'etiqueta' => 'La carrera',
            'reglas' => ['nombre' => 'required|max_length[120]'],
        ],
        'periodos' => [
            'tabla' => 'periodo_academico', 'pk' => 'periodo_id', 'etiqueta' => 'El periodo',
            'reglas' => ['nombre' => 'required|max_length[80]', 'fecha_inicio' => 'required|valid_date[Y-m-d]',
                'fecha_fin' => 'required|valid_date[Y-m-d]', 'activo' => 'permit_empty|in_list[0,1,true,false]'],
        ],
        'salones' => [
            'tabla' => 'salon', 'pk' => 'salon_id', 'etiqueta' => 'El salón',
            'reglas' => ['nombre' => 'required|max_length[80]', 'ubicacion' => 'permit_empty|max_length[150]',
                'capacidad' => 'permit_empty|is_natural'],
            'select' => "salon.*, (SELECT GROUP_CONCAT(identificador_dispositivo) FROM sensor WHERE sensor.salon_id = salon.salon_id AND sensor.activo = 1) AS sensores",
        ],
        'grupos' => [
            'tabla' => 'grupo', 'pk' => 'grupo_id', 'etiqueta' => 'El grupo',
            'reglas' => ['nombre' => 'required|max_length[80]', 'carrera_id' => 'required|is_natural_no_zero',
                'periodo_id' => 'required|is_natural_no_zero', 'salon_base_id' => 'permit_empty|is_natural_no_zero',
                'turno' => 'permit_empty|in_list[Matutino,Vespertino,Nocturno,Mixto]'],
            'select' => 'grupo.*, salon.nombre AS salon_base, carrera.nombre AS carrera, periodo_academico.nombre AS periodo,
                         (SELECT COUNT(*) FROM alumno_grupo ag WHERE ag.grupo_id = grupo.grupo_id) AS alumnos',
            'joins'  => [['salon', 'salon.salon_id = grupo.salon_base_id', 'left'], ['carrera', 'carrera.carrera_id = grupo.carrera_id', 'left'],
                ['periodo_academico', 'periodo_academico.periodo_id = grupo.periodo_id', 'left']],
        ],
        'materias' => [
            'tabla' => 'materia', 'pk' => 'materia_id', 'etiqueta' => 'La materia',
            'reglas' => ['nombre' => 'required|max_length[120]', 'clave' => 'permit_empty|max_length[20]',
                'horas_semanales' => 'permit_empty|is_natural', 'profesor_id' => 'permit_empty|is_natural_no_zero',
                'activo' => 'permit_empty|in_list[0,1,true,false]'],
            'select' => 'materia.*, profesor.nombre AS profesor',
            'joins'  => [['profesor', 'profesor.profesor_id = materia.profesor_id', 'left']],
        ],
    ];

    private function cfg(string $entidad): array
    {
        return self::ENTIDADES[$entidad] ?? throw ApiException::noEncontrado('El catálogo ' . $entidad);
    }

    public function index(string $entidad)
    {
        $c = $this->cfg($entidad);

        return $this->ok(Tidb::run(static function (BaseConnection $db) use ($c) {
            $b = $db->table($c['tabla'])->select($c['select'] ?? '*', false);
            foreach ($c['joins'] ?? [] as $j) {
                $b->join(...$j);
            }

            return $b->orderBy($c['tabla'] . '.' . $c['pk'], 'ASC')->get()->getResultArray();
        }));
    }

    public function crear(string $entidad)
    {
        $c = $this->cfg($entidad);
        $d = $this->limpiar($this->validar($this->datos(), $c['reglas']), $c);
        $id = Tidb::run(static function (BaseConnection $db) use ($c, $d) {
            $db->table($c['tabla'])->insert($d);

            return (int) $db->insertID();
        });
        Bitacora::registrar('alta_' . $c['tabla'], $c['tabla'], json_encode($d, JSON_UNESCAPED_UNICODE), null, null, null, $d);

        return $this->ok([$c['pk'] => $id] + $d, 201);
    }

    public function actualizar(string $entidad, int $id)
    {
        $c = $this->cfg($entidad);
        $d = $this->limpiar($this->validar($this->datos(), $c['reglas']), $c);
        $antes = Tidb::run(static function (BaseConnection $db) use ($c, $d, $id) {
            $antes = $db->table($c['tabla'])->where($c['pk'], $id)->get()->getRowArray() ?? throw ApiException::noEncontrado($c['etiqueta']);
            $db->table($c['tabla'])->where($c['pk'], $id)->update($d);

            return $antes;
        });
        Bitacora::registrar('actualizacion_' . $c['tabla'], $c['tabla'] . ' #' . $id, 'Actualización de ' . $c['tabla'], null, null, $antes, $d);

        return $this->ok([$c['pk'] => $id] + $d);
    }

    public function eliminar(string $entidad, int $id)
    {
        $c = $this->cfg($entidad);

        try {
            Tidb::run(static fn (BaseConnection $db) => $db->table($c['tabla'])->where($c['pk'], $id)->delete());
        } catch (\App\Libraries\Resilience\ServiceUnavailableException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw ApiException::conflicto("{$c['etiqueta']} está en uso y no se puede eliminar. Desactívalo en su lugar.");
        }
        Bitacora::registrar('baja_' . $c['tabla'], $c['tabla'] . ' #' . $id, 'Eliminación de ' . $c['tabla']);

        return $this->ok(['ok' => true]);
    }

    private function limpiar(array $d, array $c): array
    {
        $out = [];
        foreach (array_keys($c['reglas']) as $k) {
            if (array_key_exists($k, $d)) {
                $v = $d[$k];
                $out[$k] = $v === '' ? null : (is_bool($v) ? (int) $v : ($v === 'true' ? 1 : ($v === 'false' ? 0 : $v)));
            }
        }
        if ($c['tabla'] === 'periodo_academico' && ! empty($out['activo'])) {
            // Solo un periodo activo a la vez.
            Tidb::run(static fn ($db) => $db->table('periodo_academico')->where('activo', 1)->update(['activo' => 0]));
        }

        return $out;
    }
}
