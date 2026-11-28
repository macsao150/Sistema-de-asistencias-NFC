<?php

namespace App\Controllers\Api;

use App\Libraries\Data\Mongo;
use App\Libraries\Data\Tidb;
use App\Services\EvidenceStore;
use CodeIgniter\Database\BaseConnection;
use MongoDB\BSON\ObjectId;
use MongoDB\BSON\UTCDateTime;
use Throwable;

/**
 * Bitácora de auditoría y alertas (MongoDB).
 *
 * Si MongoDB está caído:
 *   - GET /api/auditoria devuelve 503 {servicio:"mongo"} y además, como
 *     ayuda, las entradas de bitácora que están esperando en el outbox de
 *     TiDB (?incluir_outbox=1), para que no "desaparezcan" del panel.
 *   - GET /api/alertas responde 503 y el frontend oculta el panel de alertas.
 */
class AuditoriaController extends BaseApiController
{
    /** GET /api/auditoria?desde=&hasta=&usuario_id=&accion= */
    public function index()
    {
        $filtro = [];
        $desde  = $this->request->getGet('desde');
        $hasta  = $this->request->getGet('hasta');
        if ($desde || $hasta) {
            $filtro['marca_tiempo'] = array_filter([
                '$gte' => $desde ? new UTCDateTime(strtotime($desde . ' 00:00:00') * 1000) : null,
                '$lte' => $hasta ? new UTCDateTime(strtotime($hasta . ' 23:59:59') * 1000) : null,
            ]);
        }
        if ($u = $this->entero('usuario_id')) {
            $filtro['usuario_id'] = $u;
        }
        if ($a = $this->request->getGet('accion')) {
            $filtro['accion'] = $a;
        }

        try {
            $docs = Mongo::run(static fn ($m) => $m->selectCollection(Mongo::BITACORA)
                ->find($filtro, ['sort' => ['marca_tiempo' => -1], 'limit' => 300])->toArray());
        } catch (\App\Libraries\Resilience\ServiceUnavailableException $e) {
            $pendientes = [];
            try {
                $pendientes = Tidb::run(static fn (BaseConnection $db) => array_map(
                    static fn ($r) => json_decode($r['payload'], true) + ['pendiente_sincronizar' => true],
                    $db->table('outbox_eventos')->where(['tipo' => 'bitacora', 'estado' => 'pendiente'])
                        ->orderBy('orden_procesamiento', 'DESC')->get(300)->getResultArray(),
                ));
            } catch (Throwable) {
            }

            return $this->ok([
                'codigo' => 'servicio_no_disponible', 'servicio' => 'mongo', 'reintentable' => true,
                'mensaje' => 'La bitácora completa no está disponible. Se muestran solo los cambios recientes pendientes de sincronizar.',
                'registros' => $pendientes,
            ], 503);
        }

        return $this->ok(['registros' => array_map([EvidenceStore::class, 'aJson'], $docs)]);
    }

    /** GET /api/alertas?atendida=0 */
    public function alertas()
    {
        $soloPendientes = $this->request->getGet('atendida') !== '1';
        $docs = Mongo::run(static fn ($m) => $m->selectCollection(Mongo::ALERTAS)
            ->find($soloPendientes ? ['atendida' => false] : [], ['sort' => ['marca_tiempo' => -1], 'limit' => 100])->toArray());

        return $this->ok(array_map([EvidenceStore::class, 'aJson'], $docs));
    }

    /** POST /api/alertas/{id}/atender */
    public function atender(string $id)
    {
        Mongo::run(static fn ($m) => $m->selectCollection(Mongo::ALERTAS)
            ->updateOne(['_id' => new ObjectId($id)], ['$set' => ['atendida' => true, 'atendida_en' => new UTCDateTime()]]));

        return $this->ok(['ok' => true]);
    }
}
