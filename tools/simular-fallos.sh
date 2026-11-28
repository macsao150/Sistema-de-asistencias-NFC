#!/usr/bin/env bash
# ---------------------------------------------------------------------------
# Plan de pruebas de tolerancia a fallos (entorno LOCAL con docker-compose.local.yml).
#
#   ./tools/simular-fallos.sh estado          muestra /api/health
#   ./tools/simular-fallos.sh mongo           escenario A: MongoDB caído
#   ./tools/simular-fallos.sh tidb            escenario B: TiDB caído
#   ./tools/simular-fallos.sh facial          escenario C: CompreFace caído
#   ./tools/simular-fallos.sh total           escenario E: ambas bases caídas
#   ./tools/simular-fallos.sh restaurar       levanta todo de nuevo
#   ./tools/simular-fallos.sh lectura UID     envía una lectura como la estación NFC-OFI-01
#
# El escenario D (estación sin red) se prueba con el cliente de la estación:
#   apaga la red o usa una API_URL inválida, pasa tarjetas y luego restablece.
# No lo ejecutes contra producción: detiene contenedores.
# ---------------------------------------------------------------------------
set -euo pipefail
cd "$(dirname "$0")/.."
DC="docker compose -f docker-compose.yml -f docker-compose.local.yml"
URL="http://localhost:${APP_PORT:-8080}/api"

estado() { curl -s -m 10 "$URL/health" || echo '{"general":"backend_no_responde"}'; echo; }
esperar() { echo "Esperando ${1}s a que el sistema detecte el cambio…"; sleep "$1"; estado; }

case "${1:-estado}" in
  estado)    estado ;;
  mongo)     $DC stop mongo;  echo "Escenario A: banner amarillo, avisos y telemetría ocultos; la asistencia se guarda y la evidencia va a outbox_eventos."; esperar 20 ;;
  tidb)      $DC stop tidb;   echo "Escenario B: banner rojo, login/edición/reportes deshabilitados; las lecturas responden 202 y quedan 'pendiente_consolidar' en MongoDB."; esperar 20 ;;
  facial)    $DC stop compreface-mock compreface 2>/dev/null || true; echo "Escenario C: las lecturas quedan como 'nfc_pendiente_facial'."; esperar 20 ;;
  total)     $DC stop tidb mongo; echo "Escenario E: pantalla 'Servicio no disponible' con reintento 5/10/20/30 s."; esperar 20 ;;
  restaurar) $DC start tidb mongo compreface-mock 2>/dev/null || $DC up -d
             echo "Al recuperarse: banner verde 5 s; el worker vacía el outbox y consolida las lecturas pendientes."; esperar 35 ;;
  lectura)
    UID_TARJETA="${2:?Uso: lectura 04:A1:B2:C3}"
    LLAVE=$($DC exec -T backend php spark estacion:llave NFC-OFI-01 | sed -n 's/^STATION_KEY=//p' | tr -d '\r')
    TS=$(date +%Y-%m-%dT%H:%M:%S%:z)
    curl -s -m 15 -X POST "$URL/estacion/eventos" -H "Content-Type: application/json" \
      -H "X-Station-Id: NFC-OFI-01" -H "X-Station-Key: $LLAVE" \
      -d "{\"identificador_unico\":\"$UID_TARJETA|NFC-OFI-01|$TS\",\"uid\":\"$UID_TARJETA\",\"marca_tiempo\":\"$TS\"}"; echo ;;
  *) sed -n '3,15p' "$0"; exit 1 ;;
esac
