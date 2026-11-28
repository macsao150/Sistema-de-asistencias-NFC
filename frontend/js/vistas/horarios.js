/** 13 · Horarios (semana por salón) y 14 · Editar horario (bloques de un día + copiar a otros días). */
import { api } from '../api.js';
import { esc, vacio, opciones, alEnviar, toast, modal, cerrarModal, hora, confirmar, avisarError, hoyISO } from '../ui.js';

const DIAS = ['lunes', 'martes', 'miercoles', 'jueves', 'viernes'];
const TODOS_DIAS = [...DIAS, 'sabado', 'domingo'];
const NOMBRE = { lunes: 'Lunes', martes: 'Martes', miercoles: 'Miércoles', jueves: 'Jueves', viernes: 'Viernes', sabado: 'Sábado', domingo: 'Domingo' };

export async function semana({ cont, params, usuario }) {
  const salones = (await api('/catalogos/salones')).filter((s) => s.nombre !== 'Prefectura');
  const salonId = params.salon || salones[0]?.salon_id;
  const bloques = salonId ? await api(`/horarios?salon_id=${salonId}`) : [];
  const horas = [...new Set(bloques.map((b) => b.hora_inicio))].sort();
  // Sábado y domingo aparecen solo si el salón tiene clases esos días.
  const dias = TODOS_DIAS.filter((d) => DIAS.includes(d) || bloques.some((b) => b.dia === d));
  const salon = salones.find((s) => String(s.salon_id) === String(salonId));
  cont.innerHTML = `
    <div class="encabezado"><div><h1>Horarios</h1><p>Organiza materias y docentes por salón.</p></div>
      ${usuario.rol === 'administrador' ? `<a class="btn btn-primary" href="#/horarios/editar?salon=${salonId}" data-requiere="tidb"><i class="bi bi-pencil"></i> Editar horario</a>` : ''}</div>
    <div class="tarjeta mb-3 d-flex gap-3 flex-wrap align-items-end">
      <div><label class="form-label">Salón</label><select class="form-select" id="salon">${opciones(salones, salonId, 'salon_id', (s) => `${s.nombre}${s.sensores ? ' · ' + s.sensores : ''}`)}</select></div>
    </div>
    <div class="tarjeta"><h2 class="mb-3">Horario semanal · ${esc(salon?.nombre || '')}</h2>
      <div style="overflow-x:auto"><div class="rejilla-horario" style="grid-template-columns:70px repeat(${dias.length}, minmax(120px, 1fr))">
        <div class="cab">Hora</div>${dias.map((d) => `<div class="cab">${NOMBRE[d]}</div>`).join('')}
        ${horas.map((h) => `<div class="cab">${hora(h)}</div>${dias.map((d) => {
          const b = bloques.find((x) => x.dia === d && x.hora_inicio === h);
          return b ? `<div class="celda"><b>${esc(b.materia)}</b>${esc(b.profesor)}<br>Grupo ${esc(b.grupo)} · ${hora(b.hora_inicio)}–${hora(b.hora_fin)}</div>` : '<div></div>';
        }).join('')}`).join('')}
      </div></div>
      ${!horas.length ? vacio('Este salón no tiene clases programadas.', 'bi-calendar') : ''}
      <div class="small text-secundario mt-3">Sin cruces de horario · Los cambios se reflejan de inmediato en las lecturas de los sensores.</div></div>`;
  cont.querySelector('#salon').onchange = (e) => { location.hash = `#/horarios?salon=${e.target.value}`; };
}

export async function editar({ cont, params }) {
  const [salones, materias, profesores, grupos] = await Promise.all([
    api('/catalogos/salones'), api('/catalogos/materias'), api('/profesores'), api('/catalogos/grupos')]);
  const salonId = params.salon || salones[0]?.salon_id;
  const dia = params.dia || 'martes';
  const bloques = await api(`/horarios?salon_id=${salonId}&dia=${dia}`);
  const salon = salones.find((s) => String(s.salon_id) === String(salonId));
  cont.innerHTML = `
    <div class="encabezado"><div><h1>Editar horario</h1><p>Configura el horario del salón ${esc(salon?.nombre || '')}.</p></div>
      <a class="btn btn-light" href="#/horarios?salon=${salonId}"><i class="bi bi-arrow-left"></i> Volver</a></div>
    <div class="row g-3"><div class="col-xl-8"><div class="tarjeta">
      <div class="d-flex justify-content-between flex-wrap gap-2 mb-3"><div><h2>Bloques del ${NOMBRE[dia].toLowerCase()}</h2><div class="sub">Salón ${esc(salon?.nombre || '')}</div></div>
        <div class="d-flex gap-2"><select class="form-select" id="salon">${opciones(salones, salonId, 'salon_id', 'nombre')}</select>
        <select class="form-select" id="dia">${Object.keys(NOMBRE).map((d) => `<option value="${d}" ${d === dia ? 'selected' : ''}>${NOMBRE[d]}</option>`).join('')}</select></div></div>
      <div class="tabla-scroll"><table class="tabla"><thead><tr><th>Inicio</th><th>Fin</th><th>Materia</th><th>Profesor</th><th>Grupo</th><th>Acción</th></tr></thead><tbody>
      ${bloques.map((b) => `<tr><td>${hora(b.hora_inicio)}</td><td>${hora(b.hora_fin)}</td><td>${esc(b.materia)}</td><td>${esc(b.profesor)}</td><td>${esc(b.grupo)}</td>
        <td><button class="btn-link-app" data-quitar="${b.horario_id}" data-requiere="tidb">Quitar</button></td></tr>`).join('') || `<tr><td colspan="6">${vacio('Sin bloques este día.')}</td></tr>`}
      </tbody></table></div>
      <button class="btn btn-light mt-3" id="btn-agregar" data-requiere="tidb"><i class="bi bi-plus-lg"></i> Agregar bloque</button>
    </div></div>
    <div class="col-xl-4"><div class="tarjeta"><h2>Aplicar a otros días</h2><p class="sub">Copia esta distribución a los días que tengan las mismas clases. Reemplaza los bloques de esos días.</p>
      ${TODOS_DIAS.filter((d) => d !== dia).map((d) => `<div class="form-check"><input class="form-check-input" type="checkbox" value="${d}" id="cp-${d}"><label class="form-check-label" for="cp-${d}">${NOMBRE[d]}</label></div>`).join('')}
      <button class="btn btn-light mt-3" id="btn-copiar" data-requiere="tidb">Copiar selección</button></div></div></div>`;

  const ir = (s, d) => { location.hash = `#/horarios/editar?salon=${s}&dia=${d}`; };
  cont.querySelector('#salon').onchange = (e) => ir(e.target.value, dia);
  cont.querySelector('#dia').onchange = (e) => ir(salonId, e.target.value);
  const recargar = () => editar({ cont, params: { salon: salonId, dia } });

  cont.querySelectorAll('[data-quitar]').forEach((b) => b.onclick = async () => {
    if (!(await confirmar('Quitar bloque', '¿Quitar este bloque del horario? Si ya tiene clases registradas, se conservará el historial.', 'Quitar'))) return;
    try { const r = await api(`/horarios/${b.dataset.quitar}`, { metodo: 'DELETE' }); toast(r.mensaje); recargar(); } catch (e) { avisarError(e); }
  });

  cont.querySelector('#btn-copiar').onclick = async () => {
    const dias = [...cont.querySelectorAll('[id^=cp-]:checked')].map((c) => c.value);
    if (!dias.length) return toast('Selecciona al menos un día.', 'aviso');
    if (!(await confirmar('Copiar distribución', `La copia reemplazará los bloques de: ${dias.map((d) => NOMBRE[d]).join(', ')}.`, 'Confirmar copia'))) return;
    try { const r = await api('/horarios/copiar', { metodo: 'POST', datos: { salon_id: salonId, dia_origen: dia, dias_destino: dias } }); toast(r.mensaje); } catch (e) { avisarError(e); }
  };

  cont.querySelector('#btn-agregar').onclick = () => {
    const hoy = hoyISO();
    const c = modal(`<form id="f-bloque" novalidate><div class="modal-header"><div><h5 class="modal-title">Agregar bloque de clase</h5><div class="small text-secundario">Se valida que no haya cruces de salón, profesor ni grupo.</div></div></div>
      <div class="modal-body"><input type="hidden" name="salon_id" value="${salonId}"><input type="hidden" name="dia" value="${dia}">
        <div class="row g-3">
          <div class="col-6"><label class="form-label">Inicio *</label><input class="form-control" type="time" name="hora_inicio" required></div>
          <div class="col-6"><label class="form-label">Fin *</label><input class="form-control" type="time" name="hora_fin" required></div>
          <div class="col-12"><label class="form-label">Materia *</label><select class="form-select" name="materia_id">${opciones(materias, '', 'materia_id', 'nombre')}</select></div>
          <div class="col-12"><label class="form-label">Profesor *</label><select class="form-select" name="profesor_id">${opciones(profesores, '', 'profesor_id', 'nombre')}</select></div>
          <div class="col-6"><label class="form-label">Grupo *</label><select class="form-select" name="grupo_id">${opciones(grupos, '', 'grupo_id', 'nombre')}</select></div>
          <div class="col-6"><label class="form-label">Tolerancia (min)</label><input class="form-control" type="number" name="tolerancia_minutos" value="10" min="0"></div>
          <div class="col-6"><label class="form-label">Vigente desde *</label><input class="form-control" type="date" name="fecha_inicio_vigencia" value="${hoy}"></div>
          <div class="col-6"><label class="form-label">Hasta</label><input class="form-control" type="date" name="fecha_fin_vigencia"></div>
        </div></div>
      <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancelar</button><button class="btn btn-primary" type="submit" data-requiere="tidb">Agregar al horario</button></div></form>`);
    alEnviar(c.querySelector('#f-bloque'), async (d) => {
      await api('/horarios', { metodo: 'POST', datos: d });
      cerrarModal(); toast('Bloque agregado.'); recargar();
    });
  };
}
