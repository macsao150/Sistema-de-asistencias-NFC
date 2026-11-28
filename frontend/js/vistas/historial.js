/** 18 · Historial del docente: clases anteriores de sus grupos (solo lectura). */
import { api } from '../api.js';
import { esc, kpi, vacio, fechaCorta, hora, modal, etqEstado, etqEvidencia, avisarError, hoyISO } from '../ui.js';

export async function render({ cont, params }) {
  const desde = params.desde || hoyISO().slice(0, 8) + '01';
  const hasta = params.hasta || hoyISO();
  const clases = await api(`/sesiones/historial?desde=${desde}&hasta=${hasta}`);
  const total = clases.reduce((s, c) => s + Number(c.inscritos), 0);
  const asis = clases.reduce((s, c) => s + Number(c.asistieron), 0);
  cont.innerHTML = `
    <div class="encabezado"><div><h1>Historial del docente</h1><p>Consulta tus clases y revisa los registros anteriores.</p></div>
      <a class="btn btn-primary" href="#/en-vivo">Ir a mi clase</a></div>
    <form class="tarjeta mb-3 d-flex gap-2 align-items-end flex-wrap" id="f-h">
      <div><label class="form-label">Desde</label><input class="form-control" type="date" name="desde" value="${desde}"></div>
      <div><label class="form-label">Hasta</label><input class="form-control" type="date" name="hasta" value="${hasta}"></div>
      <button class="btn btn-light" type="submit">Aplicar</button></form>
    <div class="row g-3 mb-3">
      <div class="col-md-4">${kpi('Clases impartidas', clases.length, 'En el periodo', 'bi-journal')}</div>
      <div class="col-md-4">${kpi('Asistencia promedio', total ? Math.round(100 * asis / total) + '%' : '—', 'De tus grupos', 'bi-graph-up', 'ic-verde')}</div>
      <div class="col-md-4">${kpi('Registros manuales', clases.reduce((s, c) => s + Number(c.manuales), 0), 'Con motivo documentado', 'bi-pencil-square', 'ic-ambar')}</div>
    </div>
    <div class="tarjeta"><h2 class="mb-3">Mis clases anteriores</h2><div class="tabla-scroll"><table class="tabla">
      <thead><tr><th>Fecha</th><th>Grupo</th><th>Materia</th><th>Horario</th><th>Asistencia</th><th>Acción</th></tr></thead><tbody>
      ${clases.map((c) => `<tr><td>${fechaCorta(c.fecha)}</td><td>${esc(c.grupo)}</td><td>${esc(c.materia)}</td><td>${hora(c.hora_inicio)}–${hora(c.hora_fin)}</td>
        <td>${c.asistieron} / ${c.inscritos}</td><td><button class="btn-link-app" data-ses="${c.sesion_id}">Ver lista</button></td></tr>`).join('') || `<tr><td colspan="6">${vacio('Sin clases en el periodo.')}</td></tr>`}
      </tbody></table></div><div class="small text-secundario mt-2">Solo se muestran las clases de tus grupos asignados.</div></div>`;
  cont.querySelector('#f-h').onsubmit = (e) => { e.preventDefault(); location.hash = '#/historial?' + new URLSearchParams(new FormData(e.target)); };
  cont.querySelectorAll('[data-ses]').forEach((b) => b.onclick = async () => {
    try {
      const r = await api(`/sesiones/${b.dataset.ses}`);
      modal(`<div class="modal-header"><div><h5 class="modal-title">Lista de clase anterior</h5><div class="small text-secundario">${esc(r.sesion.materia)} · ${esc(r.sesion.grupo)} · ${fechaCorta(r.sesion.fecha)} · Solo lectura</div></div><button class="btn-close" data-bs-dismiss="modal"></button></div>
        <div class="modal-body"><table class="tabla"><tbody>${r.alumnos.map((a) => `<tr><td>${esc(a.nombre)}<small>${esc(a.matricula)}</small></td><td>${etqEstado(a.estado)}</td><td>${etqEvidencia(a)}</td></tr>`).join('')}</tbody></table>
        <div class="small text-secundario mt-3">Las correcciones de asistencia requieren motivo y quedan en la bitácora. <a href="#/registro-manual?sesion=${r.sesion.sesion_id}" data-bs-dismiss="modal">Corregir un registro</a></div></div>`, { grande: true });
    } catch (e) { avisarError(e); }
  });
}
