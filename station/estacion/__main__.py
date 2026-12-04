"""
Estación de asistencia. Uso:

    python -m estacion                 # hardware real, según .env
    python -m estacion --simular       # UIDs desde el teclado, sin cámara
    python -m estacion --modo registro # lector de prefectura (vincular tarjetas)
    python -m estacion --estado        # muestra la cola local y termina
    python -m estacion --probar-lector # diagnóstico: lectores detectados y UID leídos

Flujo en modo aula, por cada tarjeta:
  1. Lee el UID (se ignora la misma tarjeta dentro de DEBOUNCE_SECONDS).
  2. Toma una foto (si hay cámara).
  3. Arma el evento con identificador único UID|ESTACION|marca_tiempo y lo
     guarda PRIMERO en la cola cifrada (nunca se pierde una lectura).
  4. Intenta enviar la cola en orden; muestra el resultado al alumno o, si no
     hay red, "Lectura guardada; se enviará al reconectar".
"""
from __future__ import annotations

import argparse
import base64
import logging
import signal
import threading
import time
from datetime import datetime

from . import config as cfgmod
from .api import ApiEstacion
from .cola import Cola
from .hardware import crear_camara, crear_lector
from .sync import Sincronizador

log = logging.getLogger("estacion")


def ahora_iso() -> str:
    # Con zona horaria explícita: el servidor calcula retardos con esta hora.
    return datetime.now().astimezone().isoformat(timespec="milliseconds")


def avisar(texto: str, tipo: str = "info"):
    """Retroalimentación para el alumno. Sustituye por LED/zumbador/pantalla según el equipo."""
    marca = {"ok": "✔", "aviso": "!", "error": "✖"}.get(tipo, "·")
    print(f"[{datetime.now():%H:%M:%S}] {marca} {texto}", flush=True)


def latido(api: ApiEstacion, cola: Cola, sync: Sincronizador, lector, camara, cfg, sensor_id, parar: threading.Event):
    while not parar.is_set():
        r = api.heartbeat({
            "sensor_id": sensor_id, "estado_conexion": "en_linea",
            "lector_nfc": getattr(lector, "descripcion", "sin_datos"),
            "camara": getattr(camara, "estado", "sin_camara") if camara else "sin_camara",
            "cola_pendiente": cola.pendientes(),
        })
        if r.tipo == "ok" and not sync.en_linea:
            # El servidor volvió: no esperar el backoff para vaciar la cola.
            cola.reiniciar_esperas()
            sync.despertar()
        parar.wait(cfg.heartbeat_seconds)


def probar_lector(archivo_env: str | None) -> None:
    """Diagnóstico sin servidor: qué lectores ve el sistema y qué UID entregan."""
    import os
    from pathlib import Path
    from .hardware import crear_lector, listar_lectores
    if cfgmod.load_dotenv:
        cfgmod.load_dotenv(archivo_env or Path.cwd() / ".env")
    filtro = os.getenv("NFC_READER", "").strip()
    invertir = os.getenv("NFC_TECLADO_INVERTIR", "0").strip() == "1"
    if filtro.lower() != "teclado":
        try:
            lectores = listar_lectores()
        except Exception as e:  # noqa: BLE001
            print(f"No se pudo consultar los lectores PC/SC: {e}")
            lectores = []
        print("Lectores PC/SC detectados:", ", ".join(lectores) if lectores else "ninguno")
    try:
        lector = crear_lector(False, filtro, invertir)
    except Exception as e:  # noqa: BLE001
        print(f"\nNo se pudo abrir el lector: {e}")
        if isinstance(e, ImportError):
            print("Instala las dependencias: pip install -r requirements.txt")
        return
    print(f"Usando: {lector.descripcion}. Acerca una tarjeta (Ctrl+C para salir).")
    try:
        while True:
            uid = lector.esperar_uid(timeout=1.0)
            if uid:
                print(f"  Tarjeta leída: {uid}", flush=True)
    except KeyboardInterrupt:
        print("\nFin de la prueba.")


def main(argv=None):
    p = argparse.ArgumentParser(prog="estacion", description="Estación de asistencia NFC + facial")
    p.add_argument("--simular", action="store_true", help="lee UIDs desde el teclado en lugar del lector NFC")
    p.add_argument("--modo", choices=["aula", "registro"], help="sobrescribe STATION_MODE")
    p.add_argument("--env", help="ruta del archivo .env")
    p.add_argument("--estado", action="store_true", help="muestra cuántas lecturas hay en la cola y termina")
    p.add_argument("--probar-lector", action="store_true", help="muestra los lectores detectados y los UID que lee, sin enviar nada")
    p.add_argument("-v", "--verbose", action="store_true")
    a = p.parse_args(argv)
    logging.basicConfig(level=logging.DEBUG if a.verbose else logging.INFO, format="%(asctime)s %(levelname)s %(name)s: %(message)s")

    if a.probar_lector:
        probar_lector(a.env)
        return

    cfg = cfgmod.cargar(a.env)
    modo = a.modo or cfg.modo
    cola = Cola(cfg.queue_path, cfg.station_key)
    if a.estado:
        print(f"Lecturas en cola: {cola.pendientes()}  ({cfg.queue_path})")
        return
    cola.reiniciar_esperas()

    api = ApiEstacion(cfg)
    sync = Sincronizador(api, cola)
    conf = api.config()
    sensor_id = conf.get("sensor_id") if conf else None
    if conf:
        log.info("Estación %s · %s · %d clases hoy", cfg.station_id, conf.get("salon"), len(conf.get("clases_hoy") or []))
        desfase = abs(datetime.fromisoformat(conf["hora_servidor"]).timestamp() - time.time())
        if desfase > 60:
            log.warning("El reloj de la estación difiere %.0f s del servidor. Configura NTP: los retardos se calculan con la hora de la estación.", desfase)
    else:
        log.warning("No se pudo obtener la configuración del servidor; se trabajará en modo sin conexión.")

    lector = crear_lector(a.simular, cfg.nfc_reader, cfg.nfc_teclado_invertir)
    camara = crear_camara(a.simular, cfg.camera_index, lector) if modo == "aula" else None
    log.info("Modo %s · lector %s · cámara %s · %d lecturas en cola", modo, lector.descripcion,
             "sí" if camara else "no", cola.pendientes())

    parar = threading.Event()
    signal.signal(signal.SIGTERM, lambda *_: parar.set())
    threading.Thread(target=sync.bucle, daemon=True, name="sync").start()
    threading.Thread(target=latido, args=(api, cola, sync, lector, camara, cfg, sensor_id, parar), daemon=True, name="latido").start()

    ultimo: dict[str, float] = {}
    try:
        while not parar.is_set():
            uid = lector.esperar_uid(timeout=1.0)
            if not uid:
                continue
            t = time.monotonic()
            # Ventana deslizante: mientras la tarjeta siga sobre el lector (el
            # lector la vuelve a reportar cada pocos segundos), se renueva la
            # ventana y no cuenta como una lectura nueva. Hay que retirarla y
            # acercarla otra vez, tras DEBOUNCE_SECONDS, para registrar de nuevo.
            previo = ultimo.get(uid, -1e9)
            ultimo[uid] = t
            if t - previo < cfg.debounce_seconds:
                log.debug("Tarjeta %s sigue sobre el lector; se ignora la repetición", uid)
                continue

            if modo == "registro":
                r = api.lectura_registro(uid)
                avisar(f"Tarjeta {uid} leída. Continúa en la pantalla de vinculación." if r.tipo == "ok"
                       else "No se pudo enviar la lectura. Revisa la conexión e intenta de nuevo.", "ok" if r.tipo == "ok" else "error")
                continue

            ts = ahora_iso()
            foto = camara.capturar_jpeg() if camara else None
            evento = {
                "identificador_unico": f"{uid}|{cfg.station_id}|{ts}",
                "uid": uid, "marca_tiempo": ts, "sensor_id": sensor_id,
                "imagen_base64": base64.b64encode(foto).decode() if foto else None,
            }
            cola.agregar(evento)
            sync.vaciar()
            r = sync.ultimo_resultado.pop(evento["identificador_unico"], None)
            if r is None or r.tipo == "reintentar" or r.tipo == "credenciales":
                avisar("Lectura guardada. Se enviará en cuanto vuelva la conexión.", "aviso")
            elif r.tipo == "pendiente":
                avisar(r.cuerpo.get("mensaje") or "Lectura recibida; se confirmará en unos minutos.", "aviso")
            elif r.tipo == "invalido":
                avisar(r.cuerpo.get("mensaje") or "Lectura no válida.", "error")
            else:
                c = r.cuerpo
                tipo = {"valida": "ok", "retardo": "ok", "duplicado": "ok", "reintentar": "aviso"}.get(c.get("resultado"), "error")
                nombre = f"{c['alumno']['nombre']} · " if c.get("alumno") else ""
                avisar(f"{nombre}{c.get('mensaje', '')}", tipo)
    except KeyboardInterrupt:
        pass
    finally:
        parar.set(); sync.parar()
        log.info("Estación detenida. %d lecturas quedan en cola y se enviarán al reiniciar.", cola.pendientes())
        cola.cerrar()


if __name__ == "__main__":
    main()
