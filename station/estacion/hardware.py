"""
Lector NFC (PC/SC con pyscard) y cámara (OpenCV), más sus versiones simuladas.

Para usar otro hardware (p. ej. un PN532 por I2C) basta con escribir una clase
con el mismo método `esperar_uid(timeout)` y elegirla en `crear_lector`.
"""
from __future__ import annotations

import logging
import queue
import re
import sys
import threading
import time

log = logging.getLogger("estacion.hardware")

# APDU estándar PC/SC para obtener el UID de la tarjeta.
APDU_UID = [0xFF, 0xCA, 0x00, 0x00, 0x00]


class LectorPcsc:
    def __init__(self, filtro_nombre: str = ""):
        from smartcard.System import readers  # import diferido: solo si hay hardware
        from smartcard.CardRequest import CardRequest
        from smartcard.CardType import AnyCardType
        from smartcard.Exceptions import CardConnectionException, CardRequestTimeoutException, NoCardException, SmartcardException
        from smartcard.scard import SCARD_LEAVE_CARD
        self._LEAVE_CARD = SCARD_LEAVE_CARD
        self._readers, self._CardRequest, self._AnyCardType = readers, CardRequest, AnyCardType
        self._errores = (CardRequestTimeoutException, NoCardException)
        # Tarjeta retirada a medio leer, lector desconectado, servicio de tarjetas
        # inteligentes reiniciado (Windows)... nunca deben tumbar la estación.
        self._fallos = (CardConnectionException, SmartcardException)
        self.filtro = filtro_nombre.lower()
        self.nombre = self._buscar()

    def _buscar(self):
        lista = [r for r in self._readers() if self.filtro in str(r).lower()]
        if not lista:
            vistos = ", ".join(str(r) for r in self._readers()) or "ninguno"
            ayuda = ("En Windows: revisa en el Administrador de dispositivos que aparezca en 'Lectores de tarjetas "
                     "inteligentes' y que el servicio 'Tarjeta inteligente' esté iniciado."
                     if sys.platform.startswith("win") else "En Linux: sudo systemctl start pcscd.")
            raise RuntimeError(f"No se encontró un lector NFC PC/SC (filtro '{self.filtro}', lectores vistos: {vistos}). {ayuda} "
                               "Si al acercar la tarjeta tu lector escribe números en el Bloc de notas, usa NFC_READER=teclado.")
        return lista[0]

    def esperar_uid(self, timeout: float = 1.0) -> str | None:
        try:
            req = self._CardRequest(timeout=timeout, cardType=self._AnyCardType(), readers=[self.nombre], newcardonly=True)
            servicio = req.waitforcard()
            # LEAVE_CARD: al desconectar no se apaga la tarjeta. Si se apaga, algunos
            # lectores (ACR122U en Windows) la reportan como "retirada y vuelta a
            # poner" y se leería una y otra vez mientras siga sobre el lector.
            try:
                servicio.connection.connect(disposition=self._LEAVE_CARD)
            except TypeError:  # pyscard antiguo sin el parámetro
                servicio.connection.connect()
            datos, sw1, sw2 = servicio.connection.transmit(APDU_UID)
            servicio.connection.disconnect()
            if (sw1, sw2) != (0x90, 0x00):
                log.warning("El lector respondió %02X%02X al pedir el UID", sw1, sw2)
                return None
            return ":".join(f"{b:02X}" for b in datos)
        except self._errores:
            return None
        except self._fallos as e:
            log.warning("Lectura NFC fallida (%s). Acerca la tarjeta de nuevo.", e)
            time.sleep(0.5)
            return None

    @property
    def descripcion(self) -> str:
        return str(self.nombre)


class _LineasTerminal:
    """Lee líneas de la terminal en un hilo aparte (funciona en Windows, Linux y macOS)."""

    def __init__(self):
        self._cola: queue.Queue[str] = queue.Queue()
        threading.Thread(target=self._leer, daemon=True, name="terminal").start()

    def _leer(self):
        for linea in sys.stdin:
            self._cola.put(linea.strip())

    def siguiente(self, timeout: float) -> str | None:
        try:
            return self._cola.get(timeout=timeout)
        except queue.Empty:
            return None


class LectorSimulado:
    """Lee UIDs desde la terminal (una línea por tarjeta). Útil para pruebas sin hardware."""

    descripcion = "simulado (teclado)"

    def __init__(self):
        print("Modo simulado: escribe un UID (p. ej. 04:A1:B2:C3) y Enter. Prefijo 'NOFACE ' simula una foto sin rostro.", flush=True)
        self.ultima_foto: bytes | None = None
        self._terminal = _LineasTerminal()

    def esperar_uid(self, timeout: float = 1.0) -> str | None:
        linea = self._terminal.siguiente(timeout)
        if not linea:
            return None
        self.ultima_foto = b"NOFACE" if linea.upper().startswith("NOFACE ") else None
        return linea.split()[-1]


class LectorTeclado:
    """
    Lectores USB que se comportan como teclado (HID): al acercar la tarjeta
    "escriben" su número y un Enter. Muy comunes y baratos. La ventana de la
    estación debe tener el foco.

    Entregan el UID en decimal (p. ej. 3283280132) o en hexadecimal (04A1B2C3).
    Se convierte al formato del sistema (04:A1:B2:C3). Algunos modelos invierten
    el orden de los bytes: NFC_TECLADO_INVERTIR=1 lo corrige. Lo importante es
    registrar y leer las tarjetas con el mismo tipo de lector.
    """

    def __init__(self, invertir: bool = False):
        self.invertir = invertir
        self._terminal = _LineasTerminal()
        print("Lector tipo teclado: deja esta ventana activa y acerca la tarjeta.", flush=True)

    @property
    def descripcion(self) -> str:
        return "USB tipo teclado" + (" (bytes invertidos)" if self.invertir else "")

    def convertir(self, texto: str) -> str | None:
        t = texto.strip().replace(":", "").replace("-", "").replace(" ", "")
        if not t:
            return None
        # Solo dígitos y no 8/14 de largo (4 o 7 bytes en hex): es decimal. El caso
        # típico es de 10 dígitos (UID de 4 bytes).
        if t.isdigit() and len(t) not in (8, 14):
            n = int(t)
            datos = n.to_bytes(max(4, (n.bit_length() + 7) // 8), "big")
        elif re.fullmatch(r"[0-9A-Fa-f]+", t) and len(t) % 2 == 0:
            datos = bytes.fromhex(t)
        else:
            log.warning("El lector envió algo que no parece un UID: %r", texto)
            return None
        if self.invertir:
            datos = datos[::-1]
        return ":".join(f"{b:02X}" for b in datos)

    def esperar_uid(self, timeout: float = 1.0) -> str | None:
        linea = self._terminal.siguiente(timeout)
        return self.convertir(linea) if linea else None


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


def crear_lector(simular: bool, filtro: str, invertir_teclado: bool = False):
    if simular:
        return LectorSimulado()
    if filtro.strip().lower() == "teclado":
        return LectorTeclado(invertir_teclado)
    return LectorPcsc(filtro)


def listar_lectores() -> list[str]:
    """Nombres de los lectores PC/SC que ve el sistema (para diagnóstico)."""
    from smartcard.System import readers
    return [str(r) for r in readers()]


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
