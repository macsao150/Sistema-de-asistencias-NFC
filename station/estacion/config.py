"""Lectura de la configuración desde variables de entorno / archivo .env."""
from __future__ import annotations

import os
from dataclasses import dataclass
from pathlib import Path

try:
    from dotenv import load_dotenv
except ImportError:  # python-dotenv es opcional si las variables ya vienen del entorno
    load_dotenv = None


@dataclass(frozen=True)
class Config:
    api_url: str
    station_id: str
    station_key: str
    modo: str
    nfc_reader: str
    nfc_teclado_invertir: bool
    camera_index: int | None
    queue_path: Path
    connect_timeout: float
    read_timeout: float
    heartbeat_seconds: int
    debounce_seconds: float
    ca_bundle: str | None
    rostro_en_simulador: bool = False
    espera_rostro_seconds: float = 25.0

    @property
    def timeout(self) -> tuple[float, float]:
        return (self.connect_timeout, self.read_timeout)


def cargar(archivo_env: str | None = None) -> Config:
    if load_dotenv:
        load_dotenv(archivo_env or Path.cwd() / ".env")

    def req(nombre: str) -> str:
        valor = os.getenv(nombre, "").strip()
        if not valor:
            raise SystemExit(f"Falta la variable {nombre} en .env (ver .env.example).")
        return valor

    cam = os.getenv("CAMERA_INDEX", "0").strip()
    modo = os.getenv("STATION_MODE", "aula").strip().lower()
    if modo not in ("aula", "registro"):
        raise SystemExit("STATION_MODE debe ser 'aula' o 'registro'.")

    return Config(
        api_url=req("API_URL").rstrip("/"),
        station_id=req("STATION_ID").upper(),
        station_key=req("STATION_KEY"),
        modo=modo,
        nfc_reader=os.getenv("NFC_READER", "").strip(),
        nfc_teclado_invertir=os.getenv("NFC_TECLADO_INVERTIR", "0").strip() == "1",
        camera_index=int(cam) if cam != "" else None,
        queue_path=Path(os.getenv("QUEUE_PATH", "./cola.sqlite3")),
        connect_timeout=float(os.getenv("HTTP_CONNECT_TIMEOUT", "3")),
        read_timeout=float(os.getenv("HTTP_READ_TIMEOUT", "10")),
        heartbeat_seconds=int(os.getenv("HEARTBEAT_SECONDS", "30")),
        debounce_seconds=float(os.getenv("DEBOUNCE_SECONDS", "3")),
        ca_bundle=os.getenv("CA_BUNDLE", "").strip() or None,
        rostro_en_simulador=os.getenv("ROSTRO_EN_SIMULADOR", "0").strip() == "1",
        espera_rostro_seconds=float(os.getenv("ESPERA_ROSTRO_SECONDS", "25")),
    )
