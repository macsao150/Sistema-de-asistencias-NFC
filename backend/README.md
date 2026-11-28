# Backend (API REST · CodeIgniter 4)

API del sistema de asistencias y proceso `worker`. Ver la documentación
general en `../docs/` (arquitectura en `01-arquitectura.md`).

```bash
composer install
php spark serve            # desarrollo sin Docker (requiere .env con TIDB_* y MONGO_*)
php spark worker:run       # proceso en segundo plano
```
