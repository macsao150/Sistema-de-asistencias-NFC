<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Inserta los datos base indispensables (roles, configuración por defecto e
 * inventario de bases) desde app/Database/schema/tidb_datos_base.sql.
 * Usa INSERT IGNORE: es seguro aunque los datos ya existan.
 */
class DatosBase extends Migration
{
    public function up()
    {
        $sql = file_get_contents(APPPATH . 'Database/schema/tidb_datos_base.sql');
        $sql = preg_replace('/--.*$/m', '', $sql);
        foreach (array_filter(array_map('trim', explode(';', $sql))) as $stmt) {
            $this->db->query($stmt);
        }
    }

    public function down()
    {
        // Los roles y la configuración no se borran: otros registros dependen de ellos.
    }
}
