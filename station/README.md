# Estación de asistencia

Programa que corre junto a cada lector NFC (Raspberry Pi o mini PC). Lee la
tarjeta, toma la foto, guarda la lectura en una cola local cifrada y la envía
a la API. La guía completa está en `../docs/07-estacion.md`.

```bash
python3 -m venv .venv && . .venv/bin/activate
pip install -r requirements.txt
cp .env.example .env        # API_URL, STATION_ID y STATION_KEY
python -m estacion --simular   # prueba sin hardware
```
