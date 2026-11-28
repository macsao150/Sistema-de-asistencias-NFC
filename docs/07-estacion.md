# 7. Estación del salón

Programa en Python que corre junto a cada lector. Hay dos modos:

- **aula**: toma asistencia (tarjeta + foto).
- **registro**: lector de prefectura para vincular tarjetas nuevas; envía el
  UID a la pantalla **Tarjetas › Vincular**, que lo muestra solo.

## 7.1 Hardware sugerido

| Pieza | Opción probada en diseño | Notas |
|---|---|---|
| Computadora | Raspberry Pi 4/5 (2 GB+) o mini PC | Raspberry Pi OS 64 bits / Debian 12 |
| Lector NFC | ACS ACR122U (USB, PC/SC) | Cualquier lector PC/SC compatible con ISO 14443 |
| Cámara | Cámara USB 720p o Pi Camera con `libcamera` + V4L2 | A la altura del rostro, con buena luz frontal |
| Tarjetas | MIFARE Classic / NTAG | Solo se usa el UID |
| Red | Cable de preferencia | Sin red funciona con la cola local |

## 7.2 Instalación

```bash
sudo apt update && sudo apt install -y python3-venv pcscd libpcsclite-dev swig
sudo systemctl enable --now pcscd
sudo useradd -r -m -d /opt/asistencia-estacion asistencia
sudo cp -r station/* /opt/asistencia-estacion/ && sudo cp station/.env.example /opt/asistencia-estacion/.env
cd /opt/asistencia-estacion
sudo python3 -m venv .venv && sudo .venv/bin/pip install -r requirements.txt
sudo nano .env            # API_URL, STATION_ID, STATION_KEY
sudo chown -R asistencia: /opt/asistencia-estacion && sudo chmod 600 .env
sudo -u asistencia .venv/bin/python -m estacion      # prueba en primer plano (Ctrl+C para salir)
sudo cp asistencia-estacion.service /etc/systemd/system/
sudo systemctl daemon-reload && sudo systemctl enable --now asistencia-estacion
journalctl -u asistencia-estacion -f
```

`STATION_KEY`: se muestra al **Registrar sensor** en el panel o con
`docker compose exec backend php spark estacion:llave NFC-OFI-01`.

Activa NTP (`timedatectl set-ntp true`): la hora de la estación es la que
cuenta para retardos. Al arrancar, la estación avisa si su reloj difiere más
de 60 s del servidor.

## 7.3 Cómo funciona

```
lector ──UID──▶ antirrebote (3 s) ──▶ foto ──▶ evento ──▶ COLA SQLite cifrada ──▶ envío en orden ──▶ API
                                                                ▲                      │
                                                                └──── reintento ◀──────┘ (red/5xx: 5,10,20,30,60 s)
```

| Archivo | Responsabilidad |
|---|---|
| `estacion/__main__.py` | Bucle principal, mensajes al alumno, latido cada 30 s |
| `estacion/hardware.py` | Lector PC/SC (`pyscard`, APDU `FF CA 00 00 00`), cámara OpenCV y versiones simuladas |
| `estacion/cola.py` | Cola SQLite (WAL) con carga cifrada Fernet; llave derivada de `STATION_KEY` |
| `estacion/sync.py` | Envía la cola en orden cronológico; decide confirmar, reintentar o descartar |
| `estacion/api.py` | Cliente HTTP con `X-Station-Id` / `X-Station-Key` y tiempos límite |
| `estacion/config.py` | Lee `.env` |

Reglas de la cola:

| Respuesta del servidor | Qué hace la estación |
|---|---|
| 200 | Borra la lectura y muestra el resultado (nombre + mensaje) |
| 202 (TiDB caído) | La borra: el servidor la guardó y la consolidará |
| Red, 429, 5xx, 503 | La conserva y reintenta con espera creciente, sin adelantar lecturas más nuevas |
| 401/403 | La conserva; avisa en el log que la llave está mal; reintenta cada 60 s |
| Otro 4xx | La aparta en la tabla `descartadas` con el motivo |

Al reiniciar o cuando el latido vuelve a responder, la espera se reinicia y la
cola se vacía de inmediato.

## 7.4 Pruebas sin hardware

```bash
cd station && python3 -m venv .venv && . .venv/bin/activate
pip install requests python-dotenv cryptography
cp .env.example .env    # API_URL=http://localhost:8080/api, STATION_ID=NFC-OFI-01, STATION_KEY=…, QUEUE_PATH=./cola.sqlite3
python -m estacion --simular
# escribe 04:A1:B2:C3 y Enter
# 'NOFACE 04:A1:B2:C3' simula una foto sin rostro
python -m estacion --estado     # lecturas en cola
```

## 7.5 Personalizar

- **Retroalimentación** (LED, zumbador, pantalla): cambia `avisar()` en
  `__main__.py`; recibe el texto y el tipo (`ok`, `aviso`, `error`).
- **Otro lector** (PN532 por I²C/SPI, lector serie): escribe una clase con
  `esperar_uid(timeout) -> str | None` y una propiedad `descripcion`, y
  devuélvela en `crear_lector()` (`hardware.py`).
- **Resolución o calidad de foto**: `Camara.capturar_jpeg()`.
- **Modo registro** en prefectura: `STATION_MODE=registro` y un sensor de tipo
  *Registro de tarjetas* en el panel.
