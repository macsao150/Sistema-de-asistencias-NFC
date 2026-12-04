/**
 * Zona horaria de la institución. La define el servidor (APP_TIMEZONE) y llega
 * con /api/health; mientras tanto se usa la última conocida en este navegador.
 * Se exporta como enlace vivo: quien importe TZ siempre lee el valor actual.
 */
const PREDETERMINADA = "America/Mazatlan";
const CLAVE = "asistencias.zona-horaria";

function inicial() {
  try {
    return localStorage.getItem(CLAVE) || PREDETERMINADA;
  } catch {
    return PREDETERMINADA;
  }
}

export let TZ = inicial();

export function fijarZona(z) {
  if (!z || z === TZ) return;
  try {
    new Intl.DateTimeFormat("es-MX", { timeZone: z });
  } catch {
    return;
  } // zona inválida
  TZ = z;
  try {
    localStorage.setItem(CLAVE, z);
  } catch {
    /* modo privado */
  }
}
