/** Centro de ayuda: guías rápidas por rol y preguntas frecuentes (contenido estático, funciona sin bases de datos). */
import { esc } from '../ui.js';

const GUIAS = [
  ['bi-credit-card-2-front', 'Vincular una tarjeta NFC', 'Alumnos › Expediente o Tarjetas › Vincular. Acerca la tarjeta al lector de prefectura; el UID aparece solo. Confirma y queda activa.', ['administrador', 'prefecto']],
  ['bi-check2-circle', 'Tomar asistencia en clase', 'Al iniciar tu bloque, los alumnos acercan su tarjeta al lector del salón y miran a la cámara. La lista se actualiza en vivo.', ['profesor', 'administrador', 'prefecto']],
  ['bi-pencil-square', 'Registrar asistencia manual', 'Usa Registro manual cuando un alumno no traiga tarjeta o el sensor falle. El motivo es obligatorio y queda en la auditoría.', ['profesor', 'administrador', 'prefecto']],
  ['bi-calendar3', 'Configurar horarios', 'Horarios › Editar: agrega bloques por día y copia la distribución a otros días. El sistema impide cruces de salón, profesor y grupo.', ['administrador']],
  ['bi-bar-chart', 'Exportar reportes', 'Reportes: filtra por periodo, grupo o materia y exporta a CSV o PDF. Los retardos cuentan como asistencia.', ['administrador', 'prefecto', 'directivo', 'profesor']],
  ['bi-broadcast', 'Revisar un sensor sin conexión', 'Sensores muestra los lectores fuera de línea. La estación guarda las lecturas en su cola local y las envía al reconectarse.', ['administrador', 'prefecto', 'directivo']],
];

const FAQ = [
  ['¿Qué significa el aviso amarillo en la parte superior?',
    'Uno de los servicios de apoyo (registro de seguimiento o reconocimiento facial) está fallando. Puedes seguir trabajando: la asistencia se guarda y la evidencia se sincroniza sola cuando el servicio vuelve.'],
  ['¿Y el aviso rojo?',
    'La base de datos principal no responde. Las lecturas NFC se siguen recibiendo y se consolidan después, pero no puedes iniciar sesión, editar registros ni generar reportes. Lo que estés escribiendo en un formulario se conserva en tu navegador.'],
  ['Apareció “Servicio no disponible”. ¿Perdí mi trabajo?',
    'No. La pantalla reintenta la conexión automáticamente y muestra la hora del último dato. Al volver verás “De nuevo en línea” y los formularios recuperan lo que habías escrito.'],
  ['Un alumno pasó su tarjeta, pero aparece “Facial pendiente”.',
    'El reconocimiento facial no estaba disponible o no se pudo capturar el rostro. La asistencia se registró con NFC y la foto quedó guardada para verificarse después.'],
  ['El sistema rechazó una tarjeta por “posible suplantación”.',
    'La tarjeta pertenece a un alumno, pero el rostro coincide con otra persona. Se generó una alerta para prefectura; revisa el caso antes de corregir la asistencia manualmente.'],
  ['Un alumno pasó la tarjeta dos veces.', 'Solo cuenta la primera lectura de cada clase; las repeticiones se ignoran sin duplicar registros.'],
  ['¿Cuándo se cuenta un retardo?', 'Después de la tolerancia del horario (10 minutos por defecto). La tolerancia se ajusta por horario, por sensor o en Configuración.'],
  ['¿Qué pasa con quien no registró asistencia?', 'Al terminar el bloque se marca falta automáticamente. Si después llega una lectura válida o un registro manual, la falta se corrige.'],
  ['Olvidé mi contraseña.', 'En la pantalla de acceso usa “¿Olvidaste tu contraseña?”. Si no recibes el correo, pide a administración una contraseña temporal.'],
];

export function render({ cont, usuario }) {
  const guias = GUIAS.filter((g) => g[3].includes(usuario.rol));
  cont.innerHTML = `
    <div class="encabezado"><div><h1>Centro de ayuda</h1><p>Guías rápidas y respuestas a las dudas más comunes.</p></div></div>
    <div class="tarjeta mb-3"><input class="form-control" id="buscar-ayuda" placeholder="Buscar en la ayuda…" aria-label="Buscar en la ayuda"></div>
    <h2 class="mb-2">Guías rápidas</h2>
    <div class="row g-3 mb-4" id="guias">${guias.map(([i, t, d]) => `<div class="col-md-6 col-xl-4" data-texto="${esc((t + ' ' + d).toLowerCase())}"><div class="tarjeta h-100">
      <div class="icono ic-morado mb-2" style="width:36px;height:36px"><i class="bi ${i}"></i></div><div class="fw-semibold">${esc(t)}</div><div class="small text-secundario mt-1">${esc(d)}</div></div></div>`).join('')}</div>
    <h2 class="mb-2">Preguntas frecuentes</h2>
    <div class="accordion" id="faq">${FAQ.map(([p, r], n) => `<div class="accordion-item" data-texto="${esc((p + ' ' + r).toLowerCase())}">
      <h3 class="accordion-header"><button class="accordion-button collapsed" type="button" data-bs-toggle="collapse" data-bs-target="#faq-${n}">${esc(p)}</button></h3>
      <div id="faq-${n}" class="accordion-collapse collapse" data-bs-parent="#faq"><div class="accordion-body small">${esc(r)}</div></div></div>`).join('')}</div>
    <div class="tarjeta mt-4 small text-secundario"><i class="bi bi-life-preserver"></i> ¿No encontraste lo que buscabas? Contacta a administración del sistema
      e indica la hora aproximada y la pantalla donde ocurrió el problema.</div>`;
  cont.querySelector('#buscar-ayuda').oninput = (e) => {
    const q = e.target.value.trim().toLowerCase();
    cont.querySelectorAll('[data-texto]').forEach((el) => { el.classList.toggle('d-none', q && !el.dataset.texto.includes(q)); });
  };
}
