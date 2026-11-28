# Scripts de base de datos

**No es obligatorio ejecutarlos.** Al arrancar, el backend prepara todo solo
(`php spark app:inicializar`): crea la base, las tablas, los datos base y los
índices de MongoDB. Estos scripts sirven para preparar las bases a mano, por
ejemplo desde la consola de TiDB Cloud o de Atlas, antes del primer
despliegue, o si tu política no permite que la aplicación cree tablas.

Todos se pueden ejecutar más de una vez sin dañar datos.

## TiDB (en este orden)

| Archivo | Qué hace |
|---|---|
| `tidb/01_esquema.sql` | Crea la base `asistencias` y las 22 tablas con llaves e índices |
| `tidb/02_datos_base.sql` | Roles (administrador, prefecto, directivo, profesor), configuración por defecto e inventario de bases. **Sin los roles no se puede crear ningún usuario** |
| `tidb/03_primer_administrador.sql` | Plantilla para crear el primer administrador. Es más fácil con `php spark usuario:admin correo "Nombre"` |

En TiDB Cloud: **SQL Editor** › pega el contenido › Run. Con cliente:

```bash
mysql -h <host> -P 4000 -u <usuario> -p --ssl-mode=VERIFY_IDENTITY \
      --ssl-ca=/etc/ssl/certs/ca-certificates.crt < tidb/01_esquema.sql
```

Si usas otro nombre de base, cambia `asistencias` en los scripts y en `TIDB_DATABASE`.

## MongoDB

| Archivo | Qué hace |
|---|---|
| `mongo/01_colecciones_e_indices.js` | Crea las 5 colecciones con validación de estructura (modo aviso), sus índices y una expiración de 90 días para la telemetría |

```bash
mongosh "mongodb+srv://<usuario>:<contraseña>@<cluster>.mongodb.net/asistencias" mongo/01_colecciones_e_indices.js
```

o pégalo en la pestaña *Mongosh* de Atlas o en MongoDB Compass.

## Datos de demostración

Se cargan con el backend, no con SQL:
`docker compose exec backend php spark db:seed DemoSeeder` (solo en una base vacía).

> Los archivos SQL son copia de `backend/app/Database/schema/`. Si cambias el
> esquema, agrega una migración nueva y actualiza ambos (ver docs/02).
