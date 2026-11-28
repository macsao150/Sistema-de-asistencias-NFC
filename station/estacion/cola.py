"""
Cola local de lecturas (escenario D del documento de diseño: estación sin red).

- SQLite en disco: sobrevive a reinicios y cortes de luz (journal WAL).
- La carga útil (UID, foto) se guarda cifrada con Fernet (AES-128-CBC + HMAC).
  La llave se deriva de STATION_KEY, así que una copia robada del archivo no
  sirve sin la configuración de la estación.
- Cada lectura tiene un identificador único "UID|ESTACION|marca_tiempo"
  (UNIQUE): una lectura nunca se encola dos veces y el servidor la trata
  de forma idempotente aunque se reenvíe.
- Se envía en orden cronológico (marca_tiempo, id), que es lo que espera el
  servidor para calcular retardos con la hora original.
"""
from __future__ import annotations

import base64
import hashlib
import json
import sqlite3
import threading
import time
from pathlib import Path

from cryptography.fernet import Fernet, InvalidToken


def _llave_fernet(station_key: str) -> bytes:
    # PBKDF2 con sal fija por aplicación: derivación determinista y lenta.
    raw = hashlib.pbkdf2_hmac("sha256", station_key.encode(), b"asistencia-estacion-cola-v1", 200_000)
    return base64.urlsafe_b64encode(raw)


class Cola:
    def __init__(self, ruta: Path, station_key: str):
        ruta.parent.mkdir(parents=True, exist_ok=True)
        self._fernet = Fernet(_llave_fernet(station_key))
        self._lock = threading.Lock()
        self._db = sqlite3.connect(str(ruta), check_same_thread=False, isolation_level=None)
        self._db.execute("PRAGMA journal_mode=WAL")
        self._db.execute("PRAGMA synchronous=NORMAL")
        self._db.execute(
            """CREATE TABLE IF NOT EXISTS lecturas (
                 id INTEGER PRIMARY KEY AUTOINCREMENT,
                 identificador_unico TEXT NOT NULL UNIQUE,
                 marca_tiempo TEXT NOT NULL,
                 carga BLOB NOT NULL,
                 intentos INTEGER NOT NULL DEFAULT 0,
                 proximo_intento REAL NOT NULL DEFAULT 0,
                 ultimo_error TEXT,
                 creado REAL NOT NULL)"""
        )
        self._db.execute("CREATE INDEX IF NOT EXISTS ix_orden ON lecturas (marca_tiempo, id)")
        self._db.execute(
            """CREATE TABLE IF NOT EXISTS descartadas (
                 identificador_unico TEXT PRIMARY KEY, motivo TEXT, creado REAL)"""
        )

    # ------------------------------------------------------------------ escritura
    def agregar(self, evento: dict) -> bool:
        """Encola una lectura. Devuelve False si ya existía (lectura repetida)."""
        carga = self._fernet.encrypt(json.dumps(evento).encode())
        with self._lock:
            cur = self._db.execute(
                "INSERT OR IGNORE INTO lecturas (identificador_unico, marca_tiempo, carga, creado) VALUES (?,?,?,?)",
                (evento["identificador_unico"], evento["marca_tiempo"], carga, time.time()),
            )
            return cur.rowcount == 1

    def confirmar(self, id_: int) -> None:
        with self._lock:
            self._db.execute("DELETE FROM lecturas WHERE id = ?", (id_,))

    def posponer(self, id_: int, espera: float, error: str) -> None:
        with self._lock:
            self._db.execute(
                "UPDATE lecturas SET intentos = intentos + 1, proximo_intento = ?, ultimo_error = ? WHERE id = ?",
                (time.time() + espera, error[:500], id_),
            )

    def reiniciar_esperas(self) -> None:
        """Al arrancar o al detectar que el servidor volvió: reintentar ya, sin esperar el backoff."""
        with self._lock:
            self._db.execute("UPDATE lecturas SET proximo_intento = 0")

    def descartar(self, id_: int, identificador: str, motivo: str) -> None:
        """El servidor rechazó la lectura como inválida (4xx): no tiene caso reintentar."""
        with self._lock:
            self._db.execute("INSERT OR REPLACE INTO descartadas VALUES (?,?,?)", (identificador, motivo[:500], time.time()))
            self._db.execute("DELETE FROM lecturas WHERE id = ?", (id_,))

    # ------------------------------------------------------------------ lectura
    def siguiente(self) -> tuple[int, dict] | None:
        """La lectura más antigua lista para enviarse (respeta el backoff de la cabeza)."""
        with self._lock:
            fila = self._db.execute(
                "SELECT id, carga, proximo_intento FROM lecturas ORDER BY marca_tiempo, id LIMIT 1"
            ).fetchone()
        if not fila:
            return None
        id_, carga, proximo = fila
        if proximo > time.time():
            return None  # Se conserva el orden: no se adelanta a la más antigua.
        try:
            return id_, json.loads(self._fernet.decrypt(carga))
        except InvalidToken:
            # Llave cambiada o archivo dañado: se aparta para no bloquear la cola.
            self.descartar(id_, f"ilegible#{id_}", "No se pudo descifrar (¿cambió STATION_KEY?)")
            return self.siguiente()

    def pendientes(self) -> int:
        with self._lock:
            return self._db.execute("SELECT COUNT(*) FROM lecturas").fetchone()[0]

    def cerrar(self) -> None:
        with self._lock:
            self._db.close()
