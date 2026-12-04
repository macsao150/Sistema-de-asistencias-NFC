"""Cliente HTTP de la API para la estación (encabezados X-Station-Id / X-Station-Key)."""
from __future__ import annotations

from dataclasses import dataclass

import requests

from .config import Config


@dataclass
class Respuesta:
    """Resultado normalizado de un envío."""
    tipo: str            # 'ok' | 'pendiente' (202) | 'reintentar' (red/5xx/429) | 'invalido' (4xx) | 'credenciales' (401/403)
    http: int
    cuerpo: dict


class ApiEstacion:
    def __init__(self, cfg: Config):
        self.cfg = cfg
        self.s = requests.Session()
        self.s.headers.update({
            "X-Station-Id": cfg.station_id,
            "X-Station-Key": cfg.station_key,
            "Accept": "application/json",
            "User-Agent": "asistencia-estacion/1.0",
        })
        if cfg.ca_bundle:
            self.s.verify = cfg.ca_bundle

    def _post(self, ruta: str, datos: dict) -> Respuesta:
        try:
            r = self.s.post(self.cfg.api_url + ruta, json=datos, timeout=self.cfg.timeout)
        except requests.RequestException as e:
            return Respuesta("reintentar", 0, {"codigo": "sin_conexion", "mensaje": str(e)})
        try:
            cuerpo = r.json()
        except ValueError:
            cuerpo = {"mensaje": r.text[:200]}
        if r.status_code == 202:
            return Respuesta("pendiente", 202, cuerpo)
        if r.ok:
            return Respuesta("ok", r.status_code, cuerpo)
        if r.status_code in (401, 403):
            return Respuesta("credenciales", r.status_code, cuerpo)
        if r.status_code == 429 or r.status_code >= 500 or cuerpo.get("reintentable"):
            return Respuesta("reintentar", r.status_code, cuerpo)
        return Respuesta("invalido", r.status_code, cuerpo)

    def enviar_evento(self, evento: dict) -> Respuesta:
        return self._post("/estacion/eventos", evento)

    def heartbeat(self, datos: dict) -> Respuesta:
        return self._post("/estacion/heartbeat", datos)

    def lectura_registro(self, uid: str) -> Respuesta:
        return self._post("/estacion/lectura-registro", {"uid": uid})

    def lectura_pendiente(self, datos: dict) -> Respuesta:
        """Avisa al simulador de pantalla que hay una tarjeta esperando la foto del rostro."""
        return self._post("/estacion/lectura-pendiente", datos)

    def lectura_sin_tomar(self, identificador: str) -> bool:
        """True si el simulador NO tomó la lectura pendiente (o no se pudo saber)."""
        try:
            r = self.s.get(self.cfg.api_url + "/estacion/lectura-pendiente",
                           params={"identificador": identificador}, timeout=self.cfg.timeout)
            return bool(r.json().get("pendiente")) if r.ok else True
        except (requests.RequestException, ValueError):
            return True

    def config(self) -> dict | None:
        try:
            r = self.s.get(self.cfg.api_url + "/estacion/config", timeout=self.cfg.timeout)
            return r.json() if r.ok else None
        except (requests.RequestException, ValueError):
            return None
