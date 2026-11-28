<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Crea todas las tablas a partir de app/Database/schema/tidb_schema.sql.
 * Se usa un archivo SQL plano para que el mismo esquema pueda revisarse o
 * ejecutarse a mano en la consola SQL de TiDB Cloud.
 */
class CrearEsquema extends Migration
{
    public function up()
    {
        $sql = file_get_contents(APPPATH . 'Database/schema/tidb_schema.sql');
        $sql = preg_replace('/--.*$/m', '', $sql);
        foreach (array_filter(array_map('trim', explode(';', $sql))) as $stmt) {
            $this->db->query($stmt);
        }
    }

    public function down()
    {
        $tablas = ['configuracion', 'prueba_fallo', 'exportacion_datos', 'respaldo', 'base_datos', 'outbox_eventos',
            'asistencia', 'registro_facial', 'tarjeta_nfc', 'sesion', 'horario', 'sensor', 'materia', 'alumno_grupo',
            'alumno', 'grupo', 'salon', 'periodo_academico', 'carrera', 'profesor', 'usuario', 'rol'];
        foreach ($tablas as $t) {
            $this->db->query("DROP TABLE IF EXISTS {$t}");
        }
    }
}
