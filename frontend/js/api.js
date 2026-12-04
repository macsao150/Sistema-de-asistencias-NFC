/**
 * Cliente HTTP de la API.
 *
 * - Tiempo límite de 10 s por petición (documento de diseño, 6.3 punto 2).
 * - Todas las respuestas de error se convierten en ErrorApi con el formato
 *   estandarizado { codigo, mensaje, reintentable, servicio }.
 * - Un 503 con "servicio" avisa al gestor de estado (js/estado.js) para que
 *   la interfaz cambie de inmediato (banner, botones deshabilitados) sin
 *   esperar al siguiente health check.
 * - Un 401 cierra la sesión y lleva al inicio de sesión.
 */
import { estado } from './estado.js';

const TIMEOUT_MS = 10000;
const CLAVE_SESION = 'asistencias.sesion';

export class ErrorApi extends Error {
  constructor({ codigo = 'error', mensaje = 'Ocurrió un error.', reintentable = false, servicio = null, detalles = null, status = 0, datos = null } = {}) {
    super(mensaje);
    Object.assign(this, { codigo, reintentable, servicio, detalles, status, datos });
  }
}

export const sesion = {
  leer() {
    try { return JSON.parse(localStorage.getItem(CLAVE_SESION)) || null; } catch { return null; }
  },
  guardar(datos) { try { localStorage.setItem(CLAVE_SESION, JSON.stringify(datos)); } catch { /* modo privado */ } },
  cerrar() { try { localStorage.removeItem(CLAVE_SESION); } catch { /* */ } },
  get token() { return this.leer()?.token || null; },
  get usuario() { return this.leer()?.usuario || null; },
};

/**
 * @param {string} ruta  p. ej. '/sesiones/actual'
 * @param {{metodo?:string, datos?:any, form?:FormData, crudo?:boolean, espera?:number}} opciones
 */
export async function api(ruta, { metodo = 'GET', datos, form, crudo = false, espera = TIMEOUT_MS } = {}) {
  const ctrl = new AbortController();
  const timer = setTimeout(() => ctrl.abort(), espera);
  const headers = { Accept: 'application/json' };
  if (sesion.token) headers.Authorization = `Bearer ${sesion.token}`;
  let body;
  if (form) body = form;
  else if (datos !== undefined) { headers['Content-Type'] = 'application/json'; body = JSON.stringify(datos); }

  let resp;
  try {
    resp = await fetch(`/api${ruta}`, { method: metodo, headers, body, signal: ctrl.signal });
  } catch (e) {
    // Sin respuesta: red caída, backend apagado o tiempo agotado.
    estado.reportarFallo('backend');
    throw new ErrorApi({
      codigo: e.name === 'AbortError' ? 'tiempo_agotado' : 'sin_conexion',
      mensaje: e.name === 'AbortError'
        ? 'El servidor tardó demasiado en responder. Intenta de nuevo.'
        : 'No hay conexión con el servidor. Revisa tu red e intenta de nuevo.',
      reintentable: true, servicio: 'backend',
    });
  } finally {
    clearTimeout(timer);
  }

  if (crudo && resp.ok) return resp;

  let cuerpo = null;
  const tipo = resp.headers.get('Content-Type') || '';
  if (tipo.includes('application/json')) {
    try { cuerpo = await resp.json(); } catch { cuerpo = null; }
  }

  if (resp.ok) {
    estado.reportarExito();
    return cuerpo;
  }

  if (resp.status === 401 && ruta !== '/auth/login') {
    sesion.cerrar();
    window.dispatchEvent(new CustomEvent('sesion-expirada'));
  }
  if (resp.status === 503 && cuerpo?.servicio) {
    estado.reportarFallo(cuerpo.servicio);
  }

  throw new ErrorApi({
    status: resp.status,
    codigo: cuerpo?.codigo || `http_${resp.status}`,
    mensaje: cuerpo?.mensaje || 'Ocurrió un error inesperado. Intenta de nuevo.',
    reintentable: cuerpo?.reintentable ?? resp.status >= 500,
    servicio: cuerpo?.servicio || null,
    detalles: cuerpo?.detalles || null,
    datos: cuerpo,
  });
}

/** Descarga un archivo (CSV, .sql) respetando el token. Archivos grandes: más tiempo de espera. */
export async function descargar(ruta, nombre, espera = 180000) {
  const resp = await api(ruta, { crudo: true, espera });
  const blob = await resp.blob();
  const url = URL.createObjectURL(blob);
  const a = Object.assign(document.createElement('a'), { href: url, download: nombre });
  document.body.appendChild(a); a.click(); a.remove();
  setTimeout(() => URL.revokeObjectURL(url), 2000);
}
