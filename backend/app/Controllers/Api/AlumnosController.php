<?php

namespace App\Controllers\Api;

use App\Libraries\Api\ApiException;
use App\Libraries\Auth\Contexto;
use App\Libraries\Data\Tidb;
use App\Libraries\Facial\CompreFaceClient;
use App\Libraries\Resilience\ServiceUnavailableException;
use App\Services\Bitacora;
use CodeIgniter\Database\BaseConnection;

/**
 * Alumnos (pantallas 02, 03 y 04 de Figma) y su foto de referencia facial.
 */
class AlumnosController extends BaseApiController
{
    private static function consulta(BaseConnection $db)
    {
        return $db->table('alumno a')
            ->select('a.*, c.nombre AS carrera,
                (SELECT GROUP_CONCAT(g.nombre ORDER BY g.nombre) FROM alumno_grupo ag JOIN grupo g ON g.grupo_id = ag.grupo_id WHERE ag.alumno_id = a.alumno_id) AS grupos,
                (SELECT MIN(ag.grupo_id) FROM alumno_grupo ag WHERE ag.alumno_id = a.alumno_id) AS grupo_id,
                (SELECT t.uid FROM tarjeta_nfc t WHERE t.alumno_id = a.alumno_id AND t.activa = 1 ORDER BY t.tarjeta_id DESC LIMIT 1) AS uid,
                (SELECT COUNT(*) FROM registro_facial rf WHERE rf.alumno_id = a.alumno_id AND rf.activo = 1) AS foto_registrada', false)
            ->join('carrera c', 'c.carrera_id = a.carrera_id', 'left');
    }

    /** GET /api/alumnos?q=&grupo_id=&estado=activo|baja|sin_tarjeta */
    public function index()
    {
        $q      = trim((string) $this->request->getGet('q'));
        $grupo  = $this->entero('grupo_id');
        $estado = $this->request->getGet('estado');
        $prof   = Contexto::esProfesor() ? Contexto::profesorId() : null;

        return $this->ok(Tidb::run(static function (BaseConnection $db) use ($q, $grupo, $estado, $prof) {
            $b = self::consulta($db);
            if ($q !== '') {
                $b->groupStart()->like('a.nombre', $q)->orLike('a.matricula', $q)->orLike('a.correo', $q)->groupEnd();
            }
            if ($grupo) {
                $b->where("EXISTS (SELECT 1 FROM alumno_grupo ag WHERE ag.alumno_id = a.alumno_id AND ag.grupo_id = {$grupo})", null, false);
            }
            if ($prof) {
                $b->where("EXISTS (SELECT 1 FROM alumno_grupo ag JOIN horario h ON h.grupo_id = ag.grupo_id WHERE ag.alumno_id = a.alumno_id AND h.profesor_id = {$prof})", null, false);
            }
            match ($estado) {
                'activo' => $b->where('a.activo', 1),
                'baja' => $b->where('a.activo', 0),
                'sin_tarjeta' => $b->where('a.activo', 1)->where('NOT EXISTS (SELECT 1 FROM tarjeta_nfc t WHERE t.alumno_id = a.alumno_id AND t.activa = 1)', null, false),
                default => null,
            };

            return $b->orderBy('a.nombre')->get(1000)->getResultArray();
        }));
    }

    /** GET /api/alumnos/{id} — expediente con indicadores del mes. */
    public function mostrar(int $id)
    {
        return $this->ok(Tidb::run(static function (BaseConnection $db) use ($id) {
            $a = self::consulta($db)->where('a.alumno_id', $id)->get()->getRowArray() ?? throw ApiException::noEncontrado('El alumno');
            $mes = date('Y-m-01');
            $a['indicadores'] = $db->query(
                "SELECT COUNT(*) AS clases,
                        SUM(x.estado IN ('presente','retardo','justificada')) AS asistencias,
                        SUM(x.estado = 'retardo') AS retardos, SUM(x.estado = 'falta') AS faltas
                 FROM asistencia x JOIN sesion s ON s.sesion_id = x.sesion_id
                 WHERE x.alumno_id = ? AND s.fecha >= ?",
                [$id, $mes],
            )->getRowArray();

            return $a;
        }));
    }

    /** POST /api/alumnos  { nombre, apellidos?, matricula, correo?, grupo_id, carrera_id? } */
    public function crear()
    {
        $d = $this->validar($this->datos(), [
            'nombre'     => 'required|max_length[100]',
            'apellidos'  => 'permit_empty|max_length[100]',
            'matricula'  => 'required|alpha_numeric_punct|max_length[30]',
            'correo'     => 'permit_empty|valid_email',
            'grupo_id'   => 'required|is_natural_no_zero',
            'carrera_id' => 'permit_empty|is_natural_no_zero',
        ]);
        $nombre = trim($d['nombre'] . ' ' . ($d['apellidos'] ?? ''));

        $id = Tidb::transaccion(static function (BaseConnection $db) use ($d, $nombre) {
            if ($db->table('alumno')->where('matricula', $d['matricula'])->countAllResults()) {
                throw ApiException::validacion(['matricula' => 'Ya existe un alumno con esta matrícula.']);
            }
            $grupo = $db->table('grupo')->where('grupo_id', $d['grupo_id'])->get()->getRowArray()
                ?? throw ApiException::validacion(['grupo_id' => 'El grupo no existe.']);
            $db->table('alumno')->insert([
                'matricula' => $d['matricula'], 'nombre' => $nombre, 'correo' => $d['correo'] ?? null,
                'carrera_id' => $d['carrera_id'] ?? $grupo['carrera_id'], 'activo' => 1,
            ]);
            $id = (int) $db->insertID();
            $db->table('alumno_grupo')->insert(['alumno_id' => $id, 'grupo_id' => $d['grupo_id']]);

            return $id;
        });
        Bitacora::registrar('alta_alumno', 'alumno #' . $id, "Alta de {$nombre} ({$d['matricula']})");

        return $this->ok(['alumno_id' => $id, 'mensaje' => 'Alumno registrado.'], 201);
    }

    /** PUT /api/alumnos/{id}  { nombre, correo, grupo_id, activo } */
    public function actualizar(int $id)
    {
        $d = $this->validar($this->datos(), [
            'nombre'   => 'permit_empty|max_length[150]',
            'correo'   => 'permit_empty|valid_email',
            'grupo_id' => 'permit_empty|is_natural_no_zero',
            'activo'   => 'permit_empty|in_list[0,1,true,false]',
        ]);
        $antes = Tidb::transaccion(static function (BaseConnection $db) use ($d, $id) {
            $antes = $db->table('alumno')->where('alumno_id', $id)->get()->getRowArray() ?? throw ApiException::noEncontrado('El alumno');
            $upd = array_intersect_key($d, array_flip(['nombre', 'correo']));
            if (isset($d['activo'])) {
                $upd['activo'] = in_array($d['activo'], [1, '1', true, 'true'], true) ? 1 : 0;
            }
            if ($upd) {
                $db->table('alumno')->where('alumno_id', $id)->update($upd);
            }
            if (! empty($d['grupo_id'])) {
                $db->table('alumno_grupo')->where('alumno_id', $id)->delete();
                $db->table('alumno_grupo')->insert(['alumno_id' => $id, 'grupo_id' => $d['grupo_id']]);
            }

            return $antes;
        });
        Bitacora::registrar('actualizacion_alumno', 'alumno #' . $id, 'Actualización de expediente', null, null, $antes, $d);

        return $this->ok(['mensaje' => 'Alumno actualizado.']);
    }

    /**
     * POST /api/alumnos/{id}/foto  (multipart "foto" o JSON {imagen_base64}, + autorizacion=1)
     * Registra la foto de referencia en CompreFace con sujeto = matrícula
     * y guarda la referencia en registro_facial (TiDB).
     */
    public function foto(int $id)
    {
        $datos = $this->datos();
        if (! in_array($datos['autorizacion'] ?? $this->request->getPost('autorizacion'), ['1', 1, true, 'true'], true)) {
            throw ApiException::validacion(['autorizacion' => 'Confirma que cuentas con la autorización para el uso biométrico.']);
        }
        $file = $this->request->getFile('foto');
        if ($file && $file->isValid()) {
            if ($file->getSize() > 5 * 1024 * 1024 || ! in_array($file->getMimeType(), ['image/jpeg', 'image/png'], true)) {
                throw ApiException::validacion(['foto' => 'Usa una imagen JPG o PNG de máximo 5 MB.']);
            }
            $bin = file_get_contents($file->getTempName());
        } else {
            $bin = base64_decode((string) ($datos['imagen_base64'] ?? ''), true);
            if (! $bin) {
                throw ApiException::validacion(['foto' => 'Selecciona o toma una foto.']);
            }
        }

        $alumno = Tidb::run(static fn (BaseConnection $db) => $db->table('alumno')->where('alumno_id', $id)->get()->getRowArray())
            ?? throw ApiException::noEncontrado('El alumno');

        try {
            $imageId = (new CompreFaceClient())->registrarRostro($alumno['matricula'], $bin);
        } catch (ServiceUnavailableException) {
            throw new ApiException(503, 'servicio_no_disponible',
                'El servicio de reconocimiento facial no está disponible. Intenta registrar la foto más tarde.', [], true);
        } catch (\RuntimeException $e) {
            throw ApiException::validacion(['foto' => $e->getMessage()]);
        }

        Tidb::run(static function (BaseConnection $db) use ($id, $alumno, $imageId) {
            $db->table('registro_facial')->insert([
                'alumno_id' => $id, 'referencia_plantilla' => $alumno['matricula'] . '/' . $imageId,
                'modelo' => 'CompreFace', 'activo' => 1, 'fecha_registro' => date('Y-m-d H:i:s'),
            ]);
        });
        Bitacora::registrar('registro_facial', 'alumno #' . $id, "Foto de referencia registrada para {$alumno['matricula']}");

        return $this->ok(['mensaje' => 'Foto registrada. La verificación facial ya está activa para este alumno.'], 201);
    }
    /**
     * POST /api/alumnos/{id}/rostro  JSON {imagenes:[{base64, paso}], autorizacion:1}
     * Registro guiado: varias fotos (frente, giros, cerca y lejos). Primero se
     * registran las nuevas; si al menos MIN_FOTOS tienen rostro, se borran las
     * anteriores del alumno en CompreFace. Si no, se descartan las nuevas y se
     * conserva el registro previo.
     */
    public function rostro(int $id)
    {
        $min   = 3;
        $datos = $this->datos();
        if (! in_array($datos['autorizacion'] ?? null, ['1', 1, true, 'true'], true)) {
            throw ApiException::validacion(['autorizacion' => 'Confirma que cuentas con la autorización para el uso biométrico.']);
        }
        $imagenes = array_slice(array_values((array) ($datos['imagenes'] ?? [])), 0, 12);
        if (count($imagenes) < $min) {
            throw ApiException::validacion(['imagenes' => "Toma al menos {$min} fotos."]);
        }
        $alumno = Tidb::run(static fn (BaseConnection $db) => $db->table('alumno')->where('alumno_id', $id)->get()->getRowArray())
            ?? throw ApiException::noEncontrado('El alumno');

        $cf = new CompreFaceClient();
        try {
            $anteriores = $cf->rostrosDe($alumno['matricula']);
            $nuevas     = [];
            $pasos      = [];
            foreach ($imagenes as $n => $img) {
                $paso = (string) ($img['paso'] ?? ('Foto ' . ($n + 1)));
                $bin  = base64_decode((string) ($img['base64'] ?? ''), true);
                if (! $bin || strlen($bin) > 5 * 1024 * 1024) {
                    $pasos[] = ['paso' => $paso, 'ok' => false, 'motivo' => 'Imagen no válida.'];
                    continue;
                }
                try {
                    $nuevas[] = $cf->registrarRostro($alumno['matricula'], $bin);
                    $pasos[]  = ['paso' => $paso, 'ok' => true];
                } catch (\RuntimeException $e) {
                    if ($e instanceof ServiceUnavailableException) {
                        throw $e;
                    }
                    $pasos[] = ['paso' => $paso, 'ok' => false, 'motivo' => 'No se detectó un rostro claro.'];
                }
            }
            if (count($nuevas) < $min) {
                foreach ($nuevas as $imageId) {
                    $cf->eliminarRostro($imageId);
                }
                throw new ApiException(422, 'pocas_fotos_validas',
                    "Solo se detectó el rostro en " . count($nuevas) . " de " . count($imagenes) . " fotos. Mejora la luz, quita lentes oscuros o gorra y repite el escaneo.",
                    ['pasos' => $pasos]);
            }
            foreach ($anteriores as $imageId) {
                $cf->eliminarRostro($imageId);
            }
        } catch (ServiceUnavailableException) {
            throw new ApiException(503, 'servicio_no_disponible',
                'El servicio de reconocimiento facial no está disponible. Intenta registrar el rostro más tarde.', [], true);
        }

        Tidb::transaccion(static function (BaseConnection $db) use ($id, $alumno, $nuevas) {
            $db->table('registro_facial')->where('alumno_id', $id)->update(['activo' => 0]);
            foreach ($nuevas as $imageId) {
                $db->table('registro_facial')->insert([
                    'alumno_id' => $id, 'referencia_plantilla' => $alumno['matricula'] . '/' . $imageId,
                    'modelo' => 'CompreFace', 'activo' => 1, 'fecha_registro' => date('Y-m-d H:i:s'),
                ]);
            }
        });
        Bitacora::registrar('registro_facial', 'alumno #' . $id, 'Rostro registrado (' . count($nuevas) . " fotos) para {$alumno['matricula']}");

        return $this->ok([
            'mensaje' => 'Rostro registrado con ' . count($nuevas) . ' fotos. La verificación facial ya está activa.',
            'fotos'   => count($nuevas), 'pasos' => $pasos,
        ], 201);
    }

    /**
     * POST /api/alumnos/{id}/rostro/probar  {imagen_base64}
     * Prueba el reconocimiento con una foto nueva, sin registrar asistencia.
     */
    public function probarRostro(int $id)
    {
        $bin = base64_decode((string) ($this->datos()['imagen_base64'] ?? ''), true);
        if (! $bin) {
            throw ApiException::validacion(['imagen_base64' => 'Falta la foto.']);
        }
        $alumno = Tidb::run(static fn (BaseConnection $db) => $db->table('alumno')->where('alumno_id', $id)->get()->getRowArray())
            ?? throw ApiException::noEncontrado('El alumno');
        $svc = new \App\Services\AttendanceService();
        $f   = $svc->verificarRostro($bin);
        if ($f['resultado'] === 'servicio_no_disponible') {
            throw new ApiException(503, 'servicio_no_disponible', 'El servicio de reconocimiento facial no está disponible.', [], true);
        }
        $r = $svc->compararRostro($f, $alumno['matricula'], true);

        return $this->ok([
            'resultado' => $f['resultado'] === 'sin_rostro' ? 'sin_rostro' : $r['resultado'],
            'similitud' => isset($r['similitud_dueno']) ? round((float) $r['similitud_dueno'], 3) : null,
            'umbral'    => $r['umbral'] ?? (new CompreFaceClient())->umbral(),
            'parecido_a' => ($r['sujeto'] ?? null) !== $alumno['matricula'] ? ($r['sujeto'] ?? null) : null,
        ]);
    }
}
