"""
Sincronización de la cola con el servidor.

- Envía en orden cronológico; si la lectura más antigua falla por red o 5xx,
  espera (backoff 5, 10, 20, 30, 60 s) y no se adelanta ninguna otra.
- 200/202: la lectura se borra de la cola (202 = el servidor la guardó en
  MongoDB "pendiente de consolidar" porque TiDB está caído; él la consolidará).
- 4xx de validación: se aparta a la tabla `descartadas` con el motivo.
- 401/403: credenciales mal configuradas; se conserva todo y se reintenta
  cada 60 s para no perder lecturas mientras alguien corrige la llave.
"""
from __future__ import annotations

import logging
import threading

from .api import ApiEstacion, Respuesta
from .cola import Cola

log = logging.getLogger("estacion.sync")
BACKOFF = [5, 10, 20, 30, 60]


class Sincronizador:
    def __init__(self, api: ApiEstacion, cola: Cola):
        self.api, self.cola = api, cola
        self.en_linea = True
        self._despertar = threading.Event()
        self._parar = threading.Event()
        self._lock = threading.Lock()
        self._fallos = 0
        self.ultimo_resultado: dict[str, Respuesta] = {}

    def vaciar(self) -> int:
        """Envía todo lo que esté listo. Devuelve cuántas lecturas se confirmaron."""
        enviados = 0
        with self._lock:
            while not self._parar.is_set():
                item = self.cola.siguiente()
                if not item:
                    break
                id_, evento = item
                r = self.api.enviar_evento(evento)
                self.ultimo_resultado[evento["identificador_unico"]] = r
                while len(self.ultimo_resultado) > 50:  # solo interesa la lectura recién hecha
                    self.ultimo_resultado.pop(next(iter(self.ultimo_resultado)))
                if r.tipo in ("ok", "pendiente"):
                    self.cola.confirmar(id_)
                    enviados += 1
                    self._marcar_en_linea()
                elif r.tipo == "invalido":
                    log.error("Lectura %s descartada por el servidor (%s): %s", evento["identificador_unico"], r.http, r.cuerpo.get("mensaje"))
                    self.cola.descartar(id_, evento["identificador_unico"], f"{r.http} {r.cuerpo.get('mensaje', '')}")
                    self._marcar_en_linea()
                else:
                    espera = 60 if r.tipo == "credenciales" else BACKOFF[min(self._fallos, len(BACKOFF) - 1)]
                    self._fallos += 1
                    if self.en_linea:
                        log.warning("Servidor no disponible (%s). %d lecturas en cola. Reintento en %ss.",
                                    r.cuerpo.get("mensaje") or r.http, self.cola.pendientes(), espera)
                    if r.tipo == "credenciales":
                        log.error("El servidor rechazó STATION_ID/STATION_KEY. Revisa el archivo .env.")
                    self.en_linea = False
                    self.cola.posponer(id_, espera, f"{r.http} {r.cuerpo.get('mensaje', '')}")
                    break
        return enviados

    def _marcar_en_linea(self):
        if not self.en_linea:
            log.info("Conexión restablecida. Enviando lecturas acumuladas…")
        self.en_linea, self._fallos = True, 0

    def despertar(self):
        self._despertar.set()

    def bucle(self):
        """Hilo en segundo plano: revisa la cola cada 2 s o cuando se le despierta."""
        while not self._parar.is_set():
            try:
                n = self.vaciar()
                if n:
                    log.info("%d lecturas sincronizadas; quedan %d.", n, self.cola.pendientes())
            except Exception:  # noqa: BLE001
                log.exception("Error inesperado al sincronizar")
            self._despertar.wait(2)
            self._despertar.clear()

    def parar(self):
        self._parar.set()
        self._despertar.set()
