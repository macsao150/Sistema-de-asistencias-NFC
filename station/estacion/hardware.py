"""
Lector NFC (PC/SC con pyscard) y cámara (OpenCV), más sus versiones simuladas.

Para usar otro hardware (p. ej. un PN532 por I2C) basta con escribir una clase
con el mismo método `esperar_uid(timeout)` y elegirla en `crear_lector`.
"""
from __future__ import annotations

import logging
import sys
import time

log = logging.getLogger("estacion.hardware")

# APDU estándar PC/SC para obtener el UID de la tarjeta.
APDU_UID = [0xFF, 0xCA, 0x00, 0x00, 0x00]


class LectorPcsc:
    def __init__(self, filtro_nombre: str = ""):
        from smartcard.System import readers  # import diferido: solo si hay hardware
        from smartcard.CardRequest import CardRequest
        from smartcard.CardType import AnyCardType
        from smartcard.Exceptions import CardRequestTimeoutException, NoCardException
        self._readers, self._CardRequest, self._AnyCardType = readers, CardRequest, AnyCardType
        self._errores = (CardRequestTimeoutException, NoCardException)
        self.filtro = filtro_nombre.lower()
        self.nombre = self._buscar()

    def _buscar(self):
        lista = [r for r in self._readers() if self.filtro in str(r).lower()]
        if not lista:
            raise RuntimeError("No se encontró un lector NFC PC/SC. ¿Está conectado y pcscd en ejecución?")
        return lista[0]

    def esperar_uid(self, timeout: float = 1.0) -> str | None:
        try:
            req = self._CardRequest(timeout=timeout, cardType=self._AnyCardType(), readers=[self.nombre], newcardonly=True)
            servicio = req.waitforcard()
            servicio.connection.connect()
            datos, sw1, sw2 = servicio.connection.transmit(APDU_UID)
            servicio.connection.disconnect()
            if (sw1, sw2) != (0x90, 0x00):
                log.warning("El lector respondió %02X%02X al pedir el UID", sw1, sw2)
                return None
            return ":".join(f"{b:02X}" for b in datos)
        except self._errores:
            return None

    @property
    def descripcion(self) -> str:
        return str(self.nombre)


class LectorSimulado:
    """Lee UIDs desde la terminal (una línea por tarjeta). Útil para pruebas sin hardware."""

    descripcion = "simulado (teclado)"

    def __init__(self):
        print("Modo simulado: escribe un UID (p. ej. 04:A1:B2:C3) y Enter. Prefijo 'NOFACE ' simula una foto sin rostro.", flush=True)
        self.ultima_foto: bytes | None = None

    def esperar_uid(self, timeout: float = 1.0) -> str | None:
        import select
        listo, _, _ = select.select([sys.stdin], [], [], timeout)
        if not listo:
            return None
        linea = sys.stdin.readline()
        if not linea:  # EOF
            time.sleep(timeout)
            return None
        linea = linea.strip()
        self.ultima_foto = b"NOFACE" if linea.upper().startswith("NOFACE ") else None
        return linea.split()[-1] if linea else None


class Camara:
    def __init__(self, indice: int):
        import cv2
        self._cv2 = cv2
        self.indice = indice
        self._cap = None

    def _abrir(self):
        if self._cap is None or not self._cap.isOpened():
            self._cap = self._cv2.VideoCapture(self.indice)
            self._cap.set(self._cv2.CAP_PROP_FRAME_WIDTH, 640)
            self._cap.set(self._cv2.CAP_PROP_FRAME_HEIGHT, 480)

    def capturar_jpeg(self) -> bytes | None:
        """Una foto JPEG (calidad 85) o None si la cámara no responde: el servidor la marca como 'sin captura'."""
        try:
            self._abrir()
            for _ in range(3):  # descarta cuadros viejos del búfer
                self._cap.grab()
            ok, cuadro = self._cap.read()
            if not ok:
                self._cap.release(); self._cap = None
                return None
            ok, jpg = self._cv2.imencode(".jpg", cuadro, [self._cv2.IMWRITE_JPEG_QUALITY, 85])
            return jpg.tobytes() if ok else None
        except Exception as e:  # noqa: BLE001 - la cámara nunca debe tumbar la estación
            log.warning("Cámara no disponible: %s", e)
            return None

    @property
    def estado(self) -> str:
        return "ok" if self._cap is not None and self._cap.isOpened() else "sin_datos"


class CamaraSimulada:
    estado = "simulada"

    def __init__(self, lector: LectorSimulado | None = None):
        self.lector = lector

    def capturar_jpeg(self) -> bytes | None:
        if self.lector and self.lector.ultima_foto:
            return self.lector.ultima_foto
        return None


def crear_lector(simular: bool, filtro: str):
    return LectorSimulado() if simular else LectorPcsc(filtro)


def crear_camara(simular: bool, indice: int | None, lector=None):
    if simular:
        return CamaraSimulada(lector)
    if indice is None:
        return None
    try:
        return Camara(indice)
    except ImportError:
        log.warning("OpenCV no está instalado: la estación funcionará solo con NFC.")
        return None
