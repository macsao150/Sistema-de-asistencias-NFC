/** 01 · Resumen general: indicadores del día, últimos 5 días, alertas y clases de hoy. */
import { api } from '../api.js';
import { tiempoReal } from '../realtime.js';
import { esc, kpi, dos, hora, vacio, fechaCorta } from '../ui.js';

export async function render({ cont }) {
  const pintar = async () => {
    const [d, hoy] = await Promise.all([api('/dashboard'), api('/sesiones/hoy')]);
    const pctHoy = d.esperados_hoy ? Math.round(100 * d.a_tiempo / d.esperados_hoy) : 0;
    const max = Math.max(100, ...d.ultimos_dias.map((x) => Number(x.porcentaje) || 0));
    cont.innerHTML = `
      <div class="encabezado"><div><h1>Resumen general</h1><p>Indicadores, actividad y alertas de la institución.</p></div>
        <a class="btn btn-primary" href="#/en-vivo">Ver asistencia</a></div>
      <div class="row g-3 mb-3">
        <div class="col-sm-6 col-xl-3">${kpi('Alumnos inscritos', d.inscritos, `${d.grupos} grupos del periodo`, 'bi-people')}</div>
        <div class="col-sm-6 col-xl-3">${kpi('A tiempo hoy', d.a_tiempo, `${pctHoy}% de lo esperado`, 'bi-check-lg', 'ic-verde')}</div>
        <div class="col-sm-6 col-xl-3">${kpi('Retardos hoy', dos(d.retardos), `${d.pendientes_facial} con verificación facial pendiente`, 'bi-clock', 'ic-ambar')}</div>
        <div class="col-sm-6 col-xl-3">${kpi('Sin registro hoy', dos(d.sin_registro), 'Se revisan al finalizar la clase', 'bi-dash-lg', 'ic-rojo')}</div>
      </div>
      <div class="row g-3 mb-3">
        <div class="col-xl-7"><div class="tarjeta h-100"><h2>Asistencia de los últimos 5 días</h2><div class="sub mb-3">Porcentaje de alumnos presentes o con retardo</div>
          ${d.ultimos_dias.length ? `<div class="barra-pct">${d.ultimos_dias.map((x, i) => `<div class="col ${i === d.ultimos_dias.length - 1 ? 'hoy' : ''}">
            <div class="fw-semibold text-dark">${Math.round(x.porcentaje)}%</div><div class="barra" style="height:${Math.max(6, 80 * x.porcentaje / max)}px"></div>${fechaCorta(x.fecha).replace(/ \d{4}$/, '')}</div>`).join('')}</div>` : vacio('Aún no hay registros en los últimos días.', 'bi-bar-chart')}
        </div></div>
        <div class="col-xl-5"><div class="tarjeta h-100" data-requiere-ocultar="mongo"><h2>Requieren atención</h2><div id="atencion" class="mt-3"><div class="text-secundario small">Cargando…</div></div></div></div>
      </div>
      <div class="tarjeta"><h2 class="mb-3">Clases de hoy</h2>
        <div class="tabla-scroll"><table class="tabla"><thead><tr><th>Materia y grupo</th><th>Profesor</th><th>Salón</th><th>Horario</th><th>Asistencia</th><th>Acciones</th></tr></thead><tbody>
        ${hoy.map((c) => `<tr><td class="fw-medium">${esc(c.materia)} · ${esc(c.grupo)}</td><td>${esc(c.profesor)}</td><td>${esc(c.salon)}</td>
          <td>${hora(c.hora_inicio)}–${hora(c.hora_fin)}</td><td>${c.asistieron} de ${c.inscritos}</td>
          <td><a href="#/en-vivo?sesion=${c.sesion_id}">Abrir lista</a></td></tr>`).join('') || `<tr><td colspan="6">${vacio('No hay clases programadas hoy.')}</td></tr>`}
        </tbody></table></div></div>`;
    cargarAtencion(d);
  };

  async function cargarAtencion(d) {
    const el = cont.querySelector('#atencion');
    const items = [];
    try {
      const { sensores } = await api('/sensores');
      sensores.filter((s) => s.activo && !s.en_linea).forEach((s) => items.push(
        `<div class="d-flex gap-3 mb-3"><div class="icono ic-rojo kpi"><i class="bi bi-wifi-off"></i></div><div><div class="fw-medium">${esc(s.salon)} · Sin conexión</div>
        <div class="small text-secundario">${s.ultimo_latido ? 'Desde las ' + hora(s.ultimo_latido) : 'Sin latidos recientes'} · Usar registro manual</div></div></div>`));
    } catch { /* */ }
    if (d.alumnos_sin_tarjeta) items.push(`<div class="d-flex gap-3 mb-3"><div class="icono ic-ambar kpi"><i class="bi bi-credit-card"></i></div><div>
      <div class="fw-medium">${d.alumnos_sin_tarjeta} alumnos sin tarjeta asignada</div><div class="small text-secundario">Completa la vinculación antes de la siguiente clase.</div>
      <a class="small" href="#/tarjetas/vincular">Revisar pendientes</a></div></div>`);
    try {
      const alertas = await api('/alertas');
      alertas.slice(0, 4).forEach((a) => items.push(`<div class="d-flex gap-3 mb-3"><div class="icono ic-rojo kpi"><i class="bi bi-shield-exclamation"></i></div>
        <div><div class="fw-medium">${esc(({ suplantacion: 'Posible suplantación', tarjeta_bloqueada: 'Tarjeta bloqueada', tarjeta_no_asignada: 'Tarjeta sin asignar' })[a.tipo] || a.tipo.replace(/_/g, ' '))}</div><div class="small text-secundario">${esc(a.mensaje)} · ${hora(a.marca_tiempo)}</div></div></div>`));
    } catch { /* MongoDB caído: la tarjeta se oculta */ }
    if (el) el.innerHTML = items.join('') || vacio('Todo en orden.', 'bi-check-circle');
  }

  await pintar();
  let t = null;
  const refrescar = () => { clearTimeout(t); t = setTimeout(() => pintar().catch(() => {}), 1500); };
  const quitar = tiempoReal.escuchar('global', (m) => { if (['asistencia', 'alerta'].includes(m.tipo)) refrescar(); }, refrescar);
  return () => { quitar(); clearTimeout(t); };
}
