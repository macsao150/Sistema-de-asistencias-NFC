/** 11 · Sensores y 12 · Configurar sensor. La telemetría depende de MongoDB/caché. */
import { api } from '../api.js';
import { esc, kpi, dos, vacio, opciones, alEnviar, toast, modal, cerrarModal, hora, fechaCorta, avisarError } from '../ui.js';

export async function lista({ cont, usuario }) {
  const { sensores, telemetria_disponible } = await api('/sensores');
  const off = sensores.filter((s) => s.activo && !s.en_linea);
  const admin = usuario.rol === 'administrador';
  cont.innerHTML = `
    <div class="encabezado"><div><h1>Sensores</h1><p>Supervisa los lectores instalados en tus salones.</p></div>
      ${admin ? '<button class="btn btn-primary" id="btn-nuevo" data-requiere="tidb"><i class="bi bi-plus-lg"></i> Registrar sensor</button>' : ''}</div>
    ${!telemetria_disponible ? '<div class="alert alert-warning small"><i class="bi bi-exclamation-triangle"></i> El historial de telemetría no está disponible; se muestra el último latido recibido por el servidor.</div>' : ''}
    <div class="row g-3 mb-3">
      <div class="col-md-4">${kpi('Sensores registrados', dos(sensores.length), 'Salones y lector de registro', 'bi-broadcast')}</div>
      <div class="col-md-4">${kpi('En línea', dos(sensores.length - off.length), 'Recibiendo lecturas NFC', 'bi-wifi', 'ic-verde')}</div>
      <div class="col-md-4">${kpi('Sin conexión', dos(off.length), 'Requiere revisión', 'bi-wifi-off', 'ic-rojo')}</div>
    </div>
    ${off.map((s) => `<div class="alert alert-danger small d-flex justify-content-between align-items-center">
      <span><i class="bi bi-wifi-off"></i> ${esc(s.salon)} sin conexión${s.ultimo_latido ? ' desde las ' + hora(s.ultimo_latido) : ''}. El docente puede registrar la asistencia manualmente.</span>
      <button class="btn btn-sm btn-light" data-inc="${s.sensor_id}">Ver incidencia</button></div>`).join('')}
    <div class="row g-3">${sensores.map((s) => `
      <div class="col-md-6 col-xl-4"><div class="tarjeta h-100">
        <div class="d-flex justify-content-between"><div><div class="fw-semibold">${esc(s.salon)}</div><div class="mono small text-secundario">${esc(s.identificador_dispositivo)}</div></div>
        <span class="etq ${s.en_linea ? 'etq-ok' : 'etq-error'}">${s.en_linea ? 'En línea' : 'Sin conexión'}</span></div>
        <div class="small mt-3">${s.tipo === 'registro' ? 'Registro de tarjetas' : esc(s.clase_actual || 'Sin clase en curso')}</div>
        <div class="small text-secundario">Última comunicación: ${s.ultimo_latido ? `${fechaCorta(s.ultimo_latido)} · ${hora(s.ultimo_latido)}` : 'sin datos'}</div>
        ${s.cola_pendiente ? `<div class="small mt-1" style="color:var(--c-warn)"><i class="bi bi-hourglass-split"></i> ${s.cola_pendiente} lecturas en cola local</div>` : ''}
        ${admin ? `<div class="d-flex gap-3 mt-3 small"><a href="#/sensores/${s.sensor_id}"><i class="bi bi-sliders"></i> Configurar sensor</a>
          <button class="btn-link-app" data-llave="${s.sensor_id}" data-requiere="tidb"><i class="bi bi-key"></i> Ver llave</button></div>` : ''}
      </div></div>`).join('') || vacio('No hay sensores registrados.')}</div>`;

  cont.querySelectorAll('[data-inc]').forEach((b) => b.onclick = () => {
    const s = sensores.find((x) => String(x.sensor_id) === b.dataset.inc);
    modal(`<div class="modal-header"><div><h5 class="modal-title">Incidencia del sensor</h5><div class="small text-secundario">Revisa el lector y conserva la continuidad de la clase.</div></div></div>
      <div class="modal-body small"><p><b>Dispositivo:</b> ${esc(s.identificador_dispositivo)}<br><b>Ubicación:</b> ${esc(s.salon)}<br>
      <b>Estado de conexión:</b> Sin conexión${s.ultimo_latido ? ' desde las ' + hora(s.ultimo_latido) : ''}</p>
      <p class="text-secundario">Recomendación: revisa la alimentación y la conexión de red del equipo. Mientras tanto la estación guarda las lecturas en su cola local y las enviará al reconectarse; el docente puede usar el registro manual.</p></div>
      <div class="modal-footer"><a class="btn btn-light" href="#/registro-manual" data-bs-dismiss="modal">Registrar asistencia manual</a><button class="btn btn-primary" data-bs-dismiss="modal">Cerrar</button></div>`);
  });
  const mostrarLlave = (id, llave) => modal(`<div class="modal-header"><h5 class="modal-title">Llave de la estación</h5></div><div class="modal-body small">
        <p>Configura la estación con estos valores (archivo <code>station/.env</code>):</p>
        <pre class="bg-light p-3 rounded mono" style="white-space:pre-wrap;word-break:break-all">STATION_ID=${esc(id)}\nSTATION_KEY=${esc(llave)}</pre>
        <p class="text-secundario mb-0">Puedes volver a consultarla aquí cuando la necesites. No la compartas fuera de la institución.</p></div>
        <div class="modal-footer"><button class="btn btn-primary" data-bs-dismiss="modal">Entendido</button></div>`);
  cont.querySelectorAll('[data-llave]').forEach((b) => b.onclick = async () => {
    try {
      const r = await api(`/sensores/${b.dataset.llave}/llave`);
      mostrarLlave(r.identificador_dispositivo, r.llave_estacion);
    } catch (e) { avisarError(e); }
  });
  cont.querySelector('#btn-nuevo')?.addEventListener('click', async () => {
    const salones = await api('/catalogos/salones');
    const c = modal(`<form id="f-sensor" novalidate><div class="modal-header"><div><h5 class="modal-title">Registrar sensor</h5><div class="small text-secundario">Asocia un lector nuevo con un salón.</div></div></div>
      <div class="modal-body"><div class="mb-3"><label class="form-label">Identificador *</label><input class="form-control mono" name="identificador_dispositivo" placeholder="NFC-A202-07" required></div>
      <div class="mb-3"><label class="form-label">Nombre</label><input class="form-control" name="nombre" placeholder="Sensor de Aula 202"></div>
      <div class="mb-3"><label class="form-label">Salón asignado *</label><select class="form-select" name="salon_id">${opciones(salones, '', 'salon_id', 'nombre')}</select></div>
      <div class="mb-3"><label class="form-label">Tipo *</label><select class="form-select" name="tipo"><option value="aula">Aula (toma de asistencia)</option><option value="registro">Registro de tarjetas</option></select></div></div>
      <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancelar</button><button class="btn btn-primary" type="submit" data-requiere="tidb">Registrar sensor</button></div></form>`);
    alEnviar(c.querySelector('#f-sensor'), async (d) => {
      const r = await api('/sensores', { metodo: 'POST', datos: d });
      cerrarModal();
      await lista({ cont, usuario });
      mostrarLlave(d.identificador_dispositivo.toUpperCase(), r.llave_estacion);
    });
  });
}

export async function configurar({ cont, params, navegar }) {
  const [{ sensores }, salones] = await Promise.all([api('/sensores'), api('/catalogos/salones')]);
  const s = sensores.find((x) => String(x.sensor_id) === String(params.id));
  if (!s) { cont.innerHTML = vacio('El sensor no existe.'); return; }
  cont.innerHTML = `
    <div class="encabezado"><div><h1>Configurar sensor</h1><p>Asigna un salón y define las reglas de asistencia.</p></div>
      <a class="btn btn-light" href="#/sensores"><i class="bi bi-arrow-left"></i> Volver</a></div>
    <div class="row g-3"><div class="col-lg-8">
      <form class="tarjeta" id="f-conf" data-borrador="sensor-${s.sensor_id}" novalidate>
        <h2>Configuración de ${esc(s.identificador_dispositivo)}</h2><p class="sub mb-3">Los cambios se aplican a las siguientes lecturas del sensor.</p>
        <div class="row g-3">
          <div class="col-md-6"><label class="form-label">Nombre del sensor</label><input class="form-control" name="nombre" value="${esc(s.nombre || '')}"></div>
          <div class="col-md-6"><label class="form-label">Identificador</label><input class="form-control mono" value="${esc(s.identificador_dispositivo)}" disabled></div>
          <div class="col-md-6"><label class="form-label">Salón asignado *</label><select class="form-select" name="salon_id">${opciones(salones, s.salon_id, 'salon_id', 'nombre')}</select></div>
          <div class="col-md-6"><label class="form-label">Tolerancia de entrada</label><select class="form-select" name="tolerancia_minutos">
            <option value="">Usar la del horario</option>${[5, 10, 15, 20].map((m) => `<option value="${m}" ${Number(s.tolerancia_minutos) === m ? 'selected' : ''}>${m} minutos</option>`).join('')}</select></div>
          <div class="col-12"><div class="form-check"><input class="form-check-input" type="checkbox" name="activo" id="chk-act" ${Number(s.activo) ? 'checked' : ''}><label class="form-check-label" for="chk-act">Sensor activo</label></div></div>
        </div>
        <div class="small text-secundario mt-3">Registro repetido: se ignora en la misma clase. Cierre de asistencia: al finalizar el bloque, los alumnos sin registro quedan como falta. Las asistencias manuales conservan el autor, la hora y el motivo.</div>
        <button class="btn btn-primary mt-3" type="submit" data-requiere="tidb">Guardar cambios</button>
      </form></div>
      <div class="col-lg-4"><div class="tarjeta"><h2 class="mb-3">Estado del dispositivo</h2>
        <span class="etq ${s.en_linea ? 'etq-ok' : 'etq-error'}">${s.en_linea ? 'En línea' : 'Sin conexión'}</span>
        <dl class="small mt-3 mb-0"><dt class="fw-normal text-secundario">Última comunicación</dt><dd>${s.ultimo_latido ? `${fechaCorta(s.ultimo_latido)} · ${hora(s.ultimo_latido)}` : 'sin datos'}</dd>
        <dt class="fw-normal text-secundario">Lector NFC / cámara</dt><dd>${esc(s.lector_nfc || '—')} / ${esc(s.camara || '—')}</dd>
        <dt class="fw-normal text-secundario">Zona horaria</dt><dd>Ciudad de México · UTC−6</dd></dl></div></div></div>`;
  alEnviar(cont.querySelector('#f-conf'), async (d) => {
    const r = await api(`/sensores/${s.sensor_id}`, { metodo: 'PUT', datos: d });
    toast(r.mensaje); navegar('sensores');
  });
}
