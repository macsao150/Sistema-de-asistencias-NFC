# 7. Estación del salón

Programa en Python que corre junto a cada lector. Hay dos modos:

- **aula**: toma asistencia (tarjeta + foto).
- **registro**: lector de prefectura para vincular tarjetas nuevas; envía el
  UID a la pantalla **Tarjetas › Vincular**, que lo muestra solo.

## 7.1 Hardware sugerido

| Pieza       | Opción probada en diseño                           | Notas                                           |
| ----------- | -------------------------------------------------- | ----------------------------------------------- |
| Computadora | Raspberry Pi 4/5 (2 GB+) o mini PC                 | Raspberry Pi OS 64 bits / Debian 12             |
| Lector NFC  | ACS ACR122U (USB, PC/SC)                           | Cualquier lector PC/SC compatible con ISO 14443 |
| Cámara      | Cámara USB 720p o Pi Camera con `libcamera` + V4L2 | A la altura del rostro, con buena luz frontal   |
| Tarjetas    | MIFARE Classic / NTAG                              | Solo se usa el UID                              |
| Red         | Cable de preferencia                               | Sin red funciona con la cola local              |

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

| Archivo                | Responsabilidad                                                                      |
| ---------------------- | ------------------------------------------------------------------------------------ |
| `estacion/__main__.py` | Bucle principal, mensajes al alumno, latido cada 30 s                                |
| `estacion/hardware.py` | Lector PC/SC (`pyscard`, APDU `FF CA 00 00 00`), cámara OpenCV y versiones simuladas |
| `estacion/cola.py`     | Cola SQLite (WAL) con carga cifrada Fernet; llave derivada de `STATION_KEY`          |
| `estacion/sync.py`     | Envía la cola en orden cronológico; decide confirmar, reintentar o descartar         |
| `estacion/api.py`      | Cliente HTTP con `X-Station-Id` / `X-Station-Key` y tiempos límite                   |
| `estacion/config.py`   | Lee `.env`                                                                           |

Reglas de la cola:

| Respuesta del servidor | Qué hace la estación                                                            |
| ---------------------- | ------------------------------------------------------------------------------- |
| 200                    | Borra la lectura y muestra el resultado (nombre + mensaje)                      |
| 202 (TiDB caído)       | La borra: el servidor la guardó y la consolidará                                |
| Red, 429, 5xx, 503     | La conserva y reintenta con espera creciente, sin adelantar lecturas más nuevas |
| 401/403                | La conserva; avisa en el log que la llave está mal; reintenta cada 60 s         |
| Otro 4xx               | La aparta en la tabla `descartadas` con el motivo                               |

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

## 7.5 Estación en Windows

1. Instala Python 3.10 o superior desde python.org y marca **Add python.exe to PATH**.
2. En PowerShell, dentro de `station`:
   ```powershell
   python -m venv .venv
   .venv\Scripts\Activate.ps1
   pip install -r requirements.txt
   copy .env.example .env
   notepad .env
   ```
3. En `.env`, cambia `QUEUE_PATH` por una ruta de Windows, por ejemplo
   `QUEUE_PATH=C:\asistencia-estacion\cola.sqlite3`.
4. Con un lector PC/SC (ACR122U y similares), Windows usa su propio servicio
   **Tarjeta inteligente** (`SCardSvr`); no hace falta `pcscd`. Si Windows no
   reconoce el lector, instala el controlador del fabricante (en el ACR122U,
   el "PC/SC Driver" de ACS).

## 7.6 El lector no detecta la tarjeta

Prueba el lector sin el servidor:

```bash
python -m estacion --probar-lector
```

Muestra los lectores que ve el sistema y el UID de cada tarjeta que acercas.

| Lo que ves                                                        | Causa y solución                                                                                                                                                                                                                                                       |
| ----------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `Lectores PC/SC detectados: ninguno`                              | El sistema no ve el lector como lector de tarjetas. En Windows, revisa el **Administrador de dispositivos › Lectores de tarjetas inteligentes** y que el servicio **Tarjeta inteligente** esté _En ejecución_ (`services.msc`). En Linux: `sudo systemctl start pcscd` |
| Aparece el lector, pero al acercar la tarjeta no pasa nada        | La tarjeta no es de 13.56 MHz (por ejemplo, una de 125 kHz) o está muy lejos. Prueba otra tarjeta y acércala hasta tocar el lector unos 2 segundos                                                                                                                     |
| El lector pita, pero no aparece el UID                            | En Windows, desactiva _Smart Card Plug and Play_ (gpedit.msc › Configuración del equipo › Plantillas administrativas › Componentes de Windows › Tarjeta inteligente) y reconecta el lector                                                                             |
| Al acercar la tarjeta en el Bloc de notas **se escriben números** | Es un lector **tipo teclado (HID)**, no PC/SC. Pon `NFC_READER=teclado` en `.env`. La ventana de la estación debe tener el foco                                                                                                                                        |
| `No module named 'smartcard'`                                     | Falta instalar dependencias: `pip install -r requirements.txt`                                                                                                                                                                                                         |

**Lectores tipo teclado.** Escriben el UID en decimal (`3283280132`) o en
hexadecimal (`C3B2E104`), y la estación lo convierte al formato del sistema
(`C3:B2:E1:04`). Algunos modelos entregan los bytes al revés; si el UID no
coincide con el que muestra otro lector, usa `NFC_TECLADO_INVERTIR=1`. Lo
importante es **vincular y leer las tarjetas con el mismo tipo de lector**,
porque la prefectura registra el UID tal como lo entrega su lector.

## 7.7 Simulador de pantalla (pruebas en vivo)

La estación real no tiene pantalla para el alumno (es una fase futura). Para las
demostraciones hay un **simulador** que se abre aparte de la app, en
`https://<tu-app>/simulador/` (en local: `http://localhost:8080/simulador/`).
No forma parte del panel: no tiene menú ni usuarios.

1. Ábrelo en la computadora del salón o en una pantalla grande, y pulsa el engrane.
2. Escribe el **mismo ID y la misma llave** que usa el lector (Sensores › Ver llave),
   por ejemplo `NFC-OFI-01`. La llave se guarda solo en ese navegador.
3. Deja corriendo la estación (`python -m estacion`). Cada vez que un alumno pasa
   su tarjeta, el simulador muestra en grande el resultado:
   verde (registrada), ámbar (retardo), azul (ya estaba registrada),
   rojo (rechazada, con el motivo) o naranja (vuelve a intentarlo).
4. **Matrícula como respaldo.** Si falla la tarjeta o el rostro, el alumno pulsa
   _¿Falló tu tarjeta o tu rostro? Usa tu matrícula_ y la escribe en el teclado.
   Se aplican las mismas reglas (clase en el salón, grupo, tolerancia). La asistencia
   queda con evidencia **"Matrícula · revisar"** y se genera la alerta
   _Registro con matrícula_ para que prefectura la revise.
5. **Rostro con la cámara del simulador.** En `station/.env` (o `.env.local`) pon
   `ROSTRO_EN_SIMULADOR=1` y deja `CAMERA_INDEX=` vacío. Al pasar la tarjeta, la
   estación avisa al servidor y el simulador muestra **"Mira a la cámara"** con una
   cuenta regresiva de 3 s, toma la foto con la cámara del navegador y la envía con
   la lectura. El resultado dice _Rostro verificado_, _rostro no corresponde_ (rojo),
   _no se pudo confirmar_ (naranja, vuelve a pasar la tarjeta) o, si el alumno no
   tiene foto registrada, que queda en revisión.
   - El navegador pide permiso para la cámara: acéptalo. Solo funciona en
     `http://localhost…` o en `https://…` (no en `http://192.168…`).
   - En el engrane puedes desactivar _Tomar la foto del rostro con la cámara_.
   - Si el simulador está cerrado o sin cámara, tras `ESPERA_ROSTRO_SECONDS` (25 s)
     la estación registra la lectura solo con la tarjeta: nunca se pierde.
   - Para que el rostro se compare hace falta CompreFace en marcha y la foto del
     alumno registrada (Alumnos › ficha › _Registrar rostro_).
6. **Modo prueba** (abajo a la derecha): envía un UID escrito a mano, útil si no hay
   lector. También pide el rostro.

El simulador consulta `GET /api/estacion/ultimo-resultado` cada 1.5 s y
`GET /api/estacion/lectura-pendiente` cada 1 s; registra con
`POST /api/estacion/eventos` (con `imagen_base64`, o `{matricula}` en lugar de `{uid}`).

## 7.8 Personalizar

- **Retroalimentación** (LED, zumbador, pantalla): cambia `avisar()` en
  `__main__.py`; recibe el texto y el tipo (`ok`, `aviso`, `error`).
- **Otro lector** (PN532 por I²C/SPI, lector serie): escribe una clase con
  `esperar_uid(timeout) -> str | None` y una propiedad `descripcion`, y
  devuélvela en `crear_lector()` (`hardware.py`).
- **Resolución o calidad de foto**: `Camara.capturar_jpeg()`.
- **Modo registro** en prefectura: `STATION_MODE=registro` y un sensor de tipo
  _Registro de tarjetas_ en el pane

# 7. Estación del salón

Programa en Python que corre junto a cada lector. Hay dos modos:

- **aula**: toma asistencia (tarjeta + foto).
- **registro**: lector de prefectura para vincular tarjetas nuevas; envía el
  UID a la pantalla **Tarjetas › Vincular**, que lo muestra solo.

## 7.1 Hardware sugerido

| Pieza       | Opción probada en diseño                           | Notas                                           |
| ----------- | -------------------------------------------------- | ----------------------------------------------- |
| Computadora | Raspberry Pi 4/5 (2 GB+) o mini PC                 | Raspberry Pi OS 64 bits / Debian 12             |
| Lector NFC  | ACS ACR122U (USB, PC/SC)                           | Cualquier lector PC/SC compatible con ISO 14443 |
| Cámara      | Cámara USB 720p o Pi Camera con `libcamera` + V4L2 | A la altura del rostro, con buena luz frontal   |
| Tarjetas    | MIFARE Classic / NTAG                              | Solo se usa el UID                              |
| Red         | Cable de preferencia                               | Sin red funciona con la cola local              |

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

| Archivo                | Responsabilidad                                                                      |
| ---------------------- | ------------------------------------------------------------------------------------ |
| `estacion/__main__.py` | Bucle principal, mensajes al alumno, latido cada 30 s                                |
| `estacion/hardware.py` | Lector PC/SC (`pyscard`, APDU `FF CA 00 00 00`), cámara OpenCV y versiones simuladas |
| `estacion/cola.py`     | Cola SQLite (WAL) con carga cifrada Fernet; llave derivada de `STATION_KEY`          |
| `estacion/sync.py`     | Envía la cola en orden cronológico; decide confirmar, reintentar o descartar         |
| `estacion/api.py`      | Cliente HTTP con `X-Station-Id` / `X-Station-Key` y tiempos límite                   |
| `estacion/config.py`   | Lee `.env`                                                                           |

Reglas de la cola:

| Respuesta del servidor | Qué hace la estación                                                            |
| ---------------------- | ------------------------------------------------------------------------------- |
| 200                    | Borra la lectura y muestra el resultado (nombre + mensaje)                      |
| 202 (TiDB caído)       | La borra: el servidor la guardó y la consolidará                                |
| Red, 429, 5xx, 503     | La conserva y reintenta con espera creciente, sin adelantar lecturas más nuevas |
| 401/403                | La conserva; avisa en el log que la llave está mal; reintenta cada 60 s         |
| Otro 4xx               | La aparta en la tabla `descartadas` con el motivo                               |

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

## 7.5 Estación en Windows

1. Instala Python 3.10 o superior desde python.org y marca **Add python.exe to PATH**.
2. En PowerShell, dentro de `station`:
   ```powershell
   python -m venv .venv
   .venv\Scripts\Activate.ps1
   pip install -r requirements.txt
   copy .env.example .env
   notepad .env
   ```
3. En `.env`, cambia `QUEUE_PATH` por una ruta de Windows, por ejemplo
   `QUEUE_PATH=C:\asistencia-estacion\cola.sqlite3`.
4. Con un lector PC/SC (ACR122U y similares), Windows usa su propio servicio
   **Tarjeta inteligente** (`SCardSvr`); no hace falta `pcscd`. Si Windows no
   reconoce el lector, instala el controlador del fabricante (en el ACR122U,
   el "PC/SC Driver" de ACS).

## 7.6 El lector no detecta la tarjeta

Prueba el lector sin el servidor:

```bash
python -m estacion --probar-lector
```

Muestra los lectores que ve el sistema y el UID de cada tarjeta que acercas.

| Lo que ves                                                        | Causa y solución                                                                                                                                                                                                                                                       |
| ----------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `Lectores PC/SC detectados: ninguno`                              | El sistema no ve el lector como lector de tarjetas. En Windows, revisa el **Administrador de dispositivos › Lectores de tarjetas inteligentes** y que el servicio **Tarjeta inteligente** esté _En ejecución_ (`services.msc`). En Linux: `sudo systemctl start pcscd` |
| Aparece el lector, pero al acercar la tarjeta no pasa nada        | La tarjeta no es de 13.56 MHz (por ejemplo, una de 125 kHz) o está muy lejos. Prueba otra tarjeta y acércala hasta tocar el lector unos 2 segundos                                                                                                                     |
| El lector pita, pero no aparece el UID                            | En Windows, desactiva _Smart Card Plug and Play_ (gpedit.msc › Configuración del equipo › Plantillas administrativas › Componentes de Windows › Tarjeta inteligente) y reconecta el lector                                                                             |
| Al acercar la tarjeta en el Bloc de notas **se escriben números** | Es un lector **tipo teclado (HID)**, no PC/SC. Pon `NFC_READER=teclado` en `.env`. La ventana de la estación debe tener el foco                                                                                                                                        |
| `No module named 'smartcard'`                                     | Falta instalar dependencias: `pip install -r requirements.txt`                                                                                                                                                                                                         |

**Lectores tipo teclado.** Escriben el UID en decimal (`3283280132`) o en
hexadecimal (`C3B2E104`), y la estación lo convierte al formato del sistema
(`C3:B2:E1:04`). Algunos modelos entregan los bytes al revés; si el UID no
coincide con el que muestra otro lector, usa `NFC_TECLADO_INVERTIR=1`. Lo
importante es **vincular y leer las tarjetas con el mismo tipo de lector**,
porque la prefectura registra el UID tal como lo entrega su lector.

## 7.7 Simulador de pantalla (pruebas en vivo)

La estación real no tiene pantalla para el alumno (es una fase futura). Para las
demostraciones hay un **simulador** que se abre aparte de la app, en
`https://<tu-app>/simulador/` (en local: `http://localhost:8080/simulador/`).
No forma parte del panel: no tiene menú ni usuarios.

1. Ábrelo en la computadora del salón o en una pantalla grande, y pulsa el engrane.
2. Escribe el **mismo ID y la misma llave** que usa el lector (Sensores › Ver llave),
   por ejemplo `NFC-OFI-01`. La llave se guarda solo en ese navegador.
3. Deja corriendo la estación (`python -m estacion`). Cada vez que un alumno pasa
   su tarjeta, el simulador muestra en grande el resultado:
   verde (registrada), ámbar (retardo), azul (ya estaba registrada),
   rojo (rechazada, con el motivo) o naranja (vuelve a intentarlo).
4. **Matrícula como respaldo.** Si falla la tarjeta o el rostro, el alumno pulsa
   _¿Falló tu tarjeta o tu rostro? Usa tu matrícula_ y la escribe en el teclado.
   Se aplican las mismas reglas (clase en el salón, grupo, tolerancia). La asistencia
   queda con evidencia **"Matrícula · revisar"** y se genera la alerta
   _Registro con matrícula_ para que prefectura la revise.
5. **Rostro con la cámara del simulador.** En `station/.env` (o `.env.local`) pon
   `ROSTRO_EN_SIMULADOR=1` y deja `CAMERA_INDEX=` vacío. Al pasar la tarjeta, la
   estación avisa al servidor y el simulador muestra **"Mira a la cámara"** con una
   cuenta regresiva de 3 s, toma la foto con la cámara del navegador y la envía con
   la lectura. El resultado dice _Rostro verificado_, _rostro no corresponde_ (rojo),
   _no se pudo confirmar_ (naranja, vuelve a pasar la tarjeta) o, si el alumno no
   tiene foto registrada, que queda en revisión.
   - El navegador pide permiso para la cámara: acéptalo. Solo funciona en
     `http://localhost…` o en `https://…` (no en `http://192.168…`).
   - En el engrane puedes desactivar _Tomar la foto del rostro con la cámara_.
   - Si el simulador está cerrado o sin cámara, tras `ESPERA_ROSTRO_SECONDS` (25 s)
     la estación registra la lectura solo con la tarjeta: nunca se pierde.
   - Para que el rostro se compare hace falta CompreFace en marcha y la foto del
     alumno registrada (Alumnos › ficha › _Tomar o subir foto_).
6. **Modo prueba** (abajo a la derecha): envía un UID escrito a mano, útil si no hay
   lector. También pide el rostro.

El simulador consulta `GET /api/estacion/ultimo-resultado` cada 1.5 s y
`GET /api/estacion/lectura-pendiente` cada 1 s; registra con
`POST /api/estacion/eventos` (con `imagen_base64`, o `{matricula}` en lugar de `{uid}`).

## 7.8 Personalizar

- **Retroalimentación** (LED, zumbador, pantalla): cambia `avisar()` en
  `__main__.py`; recibe el texto y el tipo (`ok`, `aviso`, `error`).
- **Otro lector** (PN532 por I²C/SPI, lector serie): escribe una clase con
  `esperar_uid(timeout) -> str | None` y una propiedad `descripcion`, y
  devuélvela en `crear_lector()` (`hardware.py`).
- **Resolución o calidad de foto**: `Camara.capturar_jpeg()`.
- **Modo registro** en prefectura: `STATION_MODE=registro` y un sensor de tipo
  _Registro de tarjetas_ en el panel.
