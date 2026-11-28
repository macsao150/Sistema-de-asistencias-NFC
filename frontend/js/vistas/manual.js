/**
 * 17 · Registro manual. El motivo es obligatorio; se guardan autor, hora y
 * motivo en la bitácora. Si TiDB no está disponible el botón se deshabilita
 * y lo escrito queda como borrador para reintentar después.
 */
import { api } from '../api.js';
import { esc, hora, alEnviar, opciones, toast, fechaCorta, etqEstado, horaActual } from '../ui.js';

const MOTIVOS = ['Olvidó su tarjeta NFC', 'Falla de lectura NFC', 'Falla de reconocimiento facial', 'Sensor sin conexión', 'Justificante médico', 'Corrección de registro', 'Otro'];

export async function render({ cont, params, usuario, navegar }) {
  const ses = params.sesion
    ? await api(`/sesiones/${params.sesion}`)
    : await api('/sesiones/actual');
  if (!ses?.sesion) {
    cont.innerHTML = '<div class="tarjeta">No hay una clase seleccionada. Abre la clase desde "Asistencia en vivo".</div>';
    return;
  }
  const s = ses.sesion;
  const ahora = horaActual().slice(0, 5);
  cont.innerHTML = `
    <div class="encabezado"><div><h1>Registro manual</h1><p>Registra una asistencia cuando no hay lectura NFC.</p></div>
      <a class="btn btn-light" href="#/en-vivo?sesion=${s.sesion_id}"><i class="bi bi-arrow-left"></i> Volver a la clase</a></div>
    <div class="tarjeta mb-3 small">${esc(s.materia)} · Grupo ${esc(s.grupo)} · ${esc(s.profesor)} · ${fechaCorta(s.fecha)}, ${hora(s.hora_inicio)}–${hora(s.hora_fin)} · ${esc(s.salon)}</div>
    <div class="row g-3">
      <div class="col-lg-7">
        <form class="tarjeta" id="f-manual" data-borrador="manual-${s.sesion_id}" novalidate>
          <h2>Datos del registro manual</h2><p class="sub mb-3">Los campos con * son obligatorios.</p>
          <input type="hidden" name="sesion_id" value="${s.sesion_id}">
          <div class="mb-3"><label class="form-label">Alumno *</label>
            <select class="form-select" name="alumno_id" required>${opciones(ses.alumnos, params.alumno, 'alumno_id', (a) => `${a.nombre} · Matrícula ${a.matricula} · ${a.estado.replace('_', ' ')}`)}</select></div>
          <div class="row g-3 mb-3">
            <div class="col-sm-6"><label class="form-label">Hora real de entrada *</label><input class="form-control" type="time" name="hora_entrada" value="${ahora}" required></div>
            <div class="col-sm-6"><label class="form-label">Estado</label>
              <select class="form-select" name="estado"><option value="auto">Calcular con la tolerancia</option><option value="presente">Presente</option>
              <option value="retardo">Retardo</option><option value="justificada">Justificada</option><option value="falta">Falta</option></select></div>
          </div>
          <div class="mb-3"><label class="form-label">Motivo *</label>
            <select class="form-select" name="motivo" required>${MOTIVOS.map((m) => `<option>${m}</option>`).join('')}</select></div>
          <div class="mb-3"><label class="form-label">Observaciones</label>
            <textarea class="form-control" name="observaciones" rows="3" placeholder="Ej. El alumno se identificó con el docente al ingresar al salón."></textarea></div>
          <p class="small text-secundario">El estado se calcula con la hora de entrada y la tolerancia de la clase (${s.tolerancia_minutos} min).</p>
          <div class="d-flex gap-2"><button class="btn btn-primary" type="submit" data-requiere="tidb">Guardar asistencia</button>
            <a class="btn btn-light" href="#/en-vivo?sesion=${s.sesion_id}">Cancelar</a></div>
        </form>
      </div>
      <div class="col-lg-5"><div class="tarjeta" id="vista-previa"></div></div>
    </div>`;

  const f = cont.querySelector('#f-manual');
  const previa = () => {
    const a = ses.alumnos.find((x) => String(x.alumno_id) === f.alumno_id.value);
    const h = f.hora_entrada.value || ahora;
    const [hh, mm] = s.hora_inicio.split(':').map(Number);
    const lim = hh * 60 + mm + Number(s.tolerancia_minutos);
    const [eh, em] = h.split(':').map(Number);
    const est = f.estado.value === 'auto' ? (eh * 60 + em <= lim ? 'presente' : 'retardo') : f.estado.value;
    cont.querySelector('#vista-previa').innerHTML = `<h2 class="mb-3">Vista previa del registro</h2>
      ${a ? `<div class="fw-semibold">${esc(a.nombre)}</div><div class="small text-secundario mb-2">Matrícula ${esc(a.matricula)} · Grupo ${esc(s.grupo)}</div>
      <div class="mb-2">${etqEstado(est)} · Entrada ${esc(h)}</div>
      <div class="small text-secundario">Inicio: ${hora(s.hora_inicio)} · Retardo después de ${String(Math.floor(lim / 60)).padStart(2, '0')}:${String(lim % 60).padStart(2, '0')}</div>
      ${a.asistencia_id ? `<div class="alert alert-warning small mt-3 mb-0">Este alumno ya tiene un registro (${esc(a.estado)}). Se modificará y quedará en la bitácora el valor anterior.</div>` : ''}` : '<div class="text-secundario">Selecciona un alumno.</div>'}
      <div class="small text-secundario mt-3">Registrado por ${esc(usuario.nombre)}. Se guardarán la hora real de entrada, la hora de captura, el autor y el motivo.</div>`;
  };
  f.addEventListener('input', previa);
  f.addEventListener('change', previa);
  previa();

  alEnviar(f, async (d) => {
    const r = await api('/asistencias', { metodo: 'POST', datos: d });
    toast(`Asistencia guardada como ${r.estado}.`);
    navegar(`en-vivo?sesion=${s.sesion_id}`);
  });
}
