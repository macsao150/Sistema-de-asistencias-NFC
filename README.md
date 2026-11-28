# Sistema de asistencias NFC + reconocimiento facial

Control de asistencia escolar: cada alumno acerca su tarjeta NFC al lector del
salón, la estación toma una foto, el servidor verifica el rostro con CompreFace
y registra la asistencia (a tiempo, retardo o falta) en la clase en curso.
Docentes, prefectura, dirección y administración trabajan desde un panel web.

El sistema **sigue funcionando cuando falla cualquiera de sus bases de datos**
o el servicio facial, y le dice al usuario con claridad qué está pasando y qué
puede hacer (ver [docs/04-tolerancia-a-fallos.md](docs/04-tolerancia-a-fallos.md)).

## Componentes

| Carpeta | Qué es | Tecnología |
|---|---|---|
| `backend/` | API REST, reglas de asistencia, resiliencia y proceso `worker` | PHP 8.3 · CodeIgniter 4 |
| `frontend/` | Panel web (SPA sin compilación) servido por Nginx, que también hace de proxy | HTML · Bootstrap 5 · JS módulos |
| `realtime/` | Servidor WebSocket que avisa al panel de nuevas lecturas, alertas y cambios de salud | Node.js · `ws` |
| `station/` | Programa de la estación del salón: lector NFC, cámara y cola local cifrada | Python 3 · pyscard · OpenCV · SQLite |
| `deploy/` | Configuración de Nginx y la imagen todo en uno para Render (`deploy/render/`) | |
| `database/` | Scripts opcionales para preparar TiDB y MongoDB a mano | SQL · mongosh |
| `tools/` | Simulador de CompreFace para pruebas y script de simulación de fallos | |
| `docs/` | Documentación técnica en español | |

Bases de datos y servicios externos: **TiDB Cloud** (relacional, fuente de
verdad de la asistencia), **MongoDB Atlas** (evidencias, bitácora, telemetría,
alertas) y **CompreFace** (reconocimiento facial).

## Arranque rápido (todo local, con datos de demostración)

Requisitos: Docker 24+ con Docker Compose v2.

```bash
cp .env.local.example .env
docker compose -f docker-compose.yml -f docker-compose.local.yml up -d --build
# Primera vez: el backend crea la base, las tablas, los índices de MongoDB y los datos demo (~1 min)
docker compose -f docker-compose.yml -f docker-compose.local.yml logs -f backend
```

Abre <http://localhost:8080>. Usuarios demo (contraseña `Asistencia2026!`, cámbiala con `DEMO_PASSWORD`):

| Rol | Usuario |
|---|---|
| Administración | `admin@institucion.edu.mx` |
| Prefectura | `prefectura@institucion.edu.mx` |
| Dirección | `direccion@institucion.edu.mx` |
| Docente | `daniel.cuellar@institucion.edu.mx` |

Simula una lectura de tarjeta y prueba los fallos:

```bash
./tools/simular-fallos.sh lectura 04:A1:B2:C3   # tarjeta de Santiago H. en el lector de Ofimática
./tools/simular-fallos.sh mongo                  # escenario A, observa el panel
./tools/simular-fallos.sh restaurar
```

## Producción

```bash
cp .env.example .env     # TiDB Cloud, MongoDB Atlas, CompreFace y secretos
docker compose up -d --build
```

Para Render, usa el `render.yaml` de la raíz (New › Blueprint) y sigue
[docs/09-desplegar-en-render.md](docs/09-desplegar-en-render.md).

La guía paso a paso para cada servicio está en
[docs/03-conectar-bases-de-datos-y-servicios.md](docs/03-conectar-bases-de-datos-y-servicios.md)
y la operación diaria en [docs/05-despliegue-y-operacion.md](docs/05-despliegue-y-operacion.md).

## Documentación

1. [Arquitectura](docs/01-arquitectura.md): piezas, flujo de una lectura y organización del código
2. [Modelo de datos](docs/02-modelo-de-datos.md): tablas de TiDB y colecciones de MongoDB
3. [Conectar bases de datos y servicios](docs/03-conectar-bases-de-datos-y-servicios.md): TiDB Cloud, Atlas, CompreFace, correo
4. [Tolerancia a fallos](docs/04-tolerancia-a-fallos.md): escenarios A a E, cortacircuitos, outbox, reconciliación
5. [Despliegue y operación](docs/05-despliegue-y-operacion.md): variables, worker, respaldos, pruebas
6. [Frontend](docs/06-frontend.md): vistas, manejo de errores y cómo agregar pantallas
7. [Estación](docs/07-estacion.md): instalación en Raspberry Pi y hardware
8. [Referencia de la API](docs/08-api.md)
9. [Desplegar en Render](docs/09-desplegar-en-render.md): un solo servicio web desde GitHub, plan gratis o de pago
