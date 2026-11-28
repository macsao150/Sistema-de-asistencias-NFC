# 6. Frontend

Aplicación de una sola página **sin paso de compilación**: HTML, Bootstrap 5,
Bootstrap Icons y módulos JavaScript nativos. Nginx la sirve tal cual desde
`frontend/`. Las librerías están en `frontend/vendor/` (no depende de un CDN,
así que funciona aunque la red de la escuela bloquee sitios externos).

El diseño sigue el archivo de Figma (colores en `css/app.css`: primario
`#7352af`, barra lateral `#f2edf8`, fondo `#f8f7fc`, tipografía Inter).

## 6.1 Archivos

```
frontend/
├── index.html            contenedores #raiz, #toasts, #modal
├── css/app.css           variables de diseño, banners, tablas, etiquetas, responsive
├── vendor/               Bootstrap 5.3.3, Bootstrap Icons 1.11.3, Inter
└── js/
    ├── app.js            rutas, menú por rol, layout, navegación
    ├── api.js            cliente HTTP: tiempo límite 10 s, errores estandarizados, sesión
    ├── estado.js         gestor de salud de los servicios: banners, overlay, atributos data-requiere
    ├── realtime.js       WebSocket con reconexión y respaldo por sondeo
    ├── ui.js             utilidades: formato, toasts, modales, formularios, borradores, montar()
    └── vistas/           una por sección; cada una exporta funciones render
        ├── login.js       inicio de sesión y recuperación
        ├── resumen.js     panel general
        ├── envivo.js      asistencia en vivo (clase actual)
        ├── manual.js      registro manual con motivo
        ├── historial.js   clases anteriores del docente
        ├── alumnos.js     lista, alta (asistente) y expediente
        ├── profesores.js  lista y alta
        ├── catalogos.js   grupos y salones, materias
        ├── tarjetas.js    tarjetas NFC: vincular, bloquear, reemplazar
        ├── sensores.js    sensores y su configuración
        ├── horarios.js    semana por salón y edición de bloques
        ├── reportes.js    reportes, detalle, exportar CSV/PDF
        ├── admin.js       usuarios, configuración, auditoría, avisos
        └── ayuda.js       centro de ayuda
```

## 6.2 Rutas y permisos

`app.js` define la tabla `RUTAS`:

```js
'sensores/:id': ['sensores', 'configurar', 'Configurar sensor', [R.A]],
//  ruta           módulo      función       título              roles
```

El enrutador carga el módulo (`import()` diferido), llama a la función con
`{ cont, params, usuario, navegar }` y la dibuja dentro de `montar()`.
El menú lateral solo muestra las rutas permitidas para el rol. **El backend
vuelve a validar el rol**: ocultar un enlace no es la seguridad.

### Agregar una pantalla
1. Crea `js/vistas/mi-vista.js`:

   ```js
   import { api } from '../api.js';
   import { esc, vacio } from '../ui.js';

   export async function render({ cont, params, usuario }) {
     const datos = await api('/mi-recurso');            // si falla, montar() muestra el error
     cont.innerHTML = `<div class="encabezado"><div><h1>Mi vista</h1></div></div>
       <div class="tarjeta">${datos.map((d) => esc(d.nombre)).join('<br>') || vacio('Sin datos')}</div>`;
     return () => { /* opcional: limpiar intervalos o suscripciones al salir */ };
   }
   ```
2. Agrégala a `RUTAS` y, si va en el menú, a `MENU`.
3. Usa siempre `esc()` al insertar texto que venga de la API.

## 6.3 Cómo se comunica un error al usuario

| Situación | Qué ve el usuario | Dónde |
|---|---|---|
| Validación (422) | Campos marcados en rojo con su mensaje | `mostrarErrores()` en `ui.js` |
| Conflicto, no encontrado, permiso | Aviso (toast) con el mensaje del servidor | `avisarError()` |
| Un servicio cae (503 con `servicio`) | Banner del color correspondiente al instante | `api.js` → `estado.reportarFallo()` |
| La vista no se puede construir | Recuadro “No pudimos mostrar esta sección” + Reintentar | `montar()` |
| Sin red o tiempo agotado | “No hay conexión con el servidor…” / “El servidor tardó demasiado…” | `api.js` |
| Todo caído | Pantalla completa con hora del último dato y reintento 5/10/20/30 s | `estado.js` |
| Recuperación | Banner verde 5 s | `estado.js` |
| Sesión vencida (401) | Regresa al inicio de sesión | `api.js` |

### Atributos que reaccionan solos al estado
- `data-requiere="tidb"`: el elemento se **deshabilita** mientras TiDB esté caído
  (botones de guardar, exportar, iniciar sesión).
- `data-requiere-ocultar="mongo"`: el elemento se **oculta** mientras MongoDB
  esté caído (campana de avisos, paneles de telemetría).
- `data-borrador="clave"` en un `<form>`: guarda lo escrito en el navegador y
  lo restaura; se borra al guardar con éxito. No lo uses en formularios con
  contraseñas.

Un `MutationObserver` aplica los atributos también a lo que se dibuja después
(modales, tablas recargadas), así que basta con escribirlos en el HTML.

### Formularios
```js
alEnviar(form, async (datos) => {
  await api('/recurso', { metodo: 'POST', datos });
  toast('Guardado.');
});
```
`alEnviar` deshabilita el botón mientras envía, muestra los errores por campo
y conserva el borrador si algo falla.

## 6.4 Tiempo real

```js
const quitar = tiempoReal.escuchar('sesion:12', (msg) => {...}, () => recargar());
return quitar;   // la vista devuelve la función de limpieza
```
El segundo callback se usa cuando el WebSocket no está disponible (sondeo cada 10 s).

## 6.5 Fechas y horas
Toda hora visible usa la zona de la institución (`America/Mexico_City`,
constante `TZ` en `ui.js`), no la del navegador. Usa `hora()`, `fechaCorta()`,
`hoyISO()` y `horaActual()`; no construyas fechas con `new Date()` directamente
para comparar con horarios.

## 6.6 Cambiar el aspecto
- Colores, radios y sombras: variables `--c-*` al inicio de `css/app.css`.
- Nombre/marca de la barra lateral: `pintarLayout()` en `app.js`.
- Textos de los banners: `MENSAJES` en `estado.js`.
