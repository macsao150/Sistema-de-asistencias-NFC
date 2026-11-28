/**
 * 15 · Reportes de asistencia y 16 · Detalle del reporte.
 * Los reportes dependen solo de TiDB: si cae, los botones de exportar se
 * deshabilitan (data-requiere="tidb") y la vista muestra el aviso estándar.
 */
import { api, descargar } from '../api.js';
import { esc, kpi, dos, vacio, opciones, pct, avisarError, fechaCorta, hoyISO } from '../ui.js';

function filtrosDesde(params) {
  return {
    desde: params.desde || hoyISO().slice(0, 8) + '01',
    hasta: params.hasta || hoyISO(),
    grupo_id: params.grupo_id || '', materia_id: params.materia_id || '', profesor_id: params.profesor_id || '',
  };
}
const qs = (f) => new URLSearchParams(Object.entries(f).filter(([, v]) => v)).toString();

async function barraFiltros(f, usuario) {
  const [grupos, materias, profesores] = await Promise.all([api('/catalogos/grupos'), api('/catalogos/materias'), api('/profesores')]);
  return `<form class="tarjeta mb-3 row g-2 align-items-end" id="f-filtros">
    <div class="col-md-2"><label class="form-label">Desde</label><input class="form-control" type="date" name="desde" value="${f.desde}"></div>
    <div class="col-md-2"><label class="form-label">Hasta</label><input class="form-control" type="date" name="hasta" value="${f.hasta}"></div>
    <div class="col-md-2"><label class="form-label">Grupo</label><select class="form-select" name="grupo_id">${opciones(grupos, f.grupo_id, 'grupo_id', 'nombre', 'Todos')}</select></div>
    <div class="col-md-2"><label class="form-label">Materia</label><select class="form-select" name="materia_id">${opciones(materias, f.materia_id, 'materia_id', 'nombre', 'Todas')}</select></div>
    ${usuario.rol !== 'profesor' ? `<div class="col-md-2"><label class="form-label">Profesor</label><select class="form-select" name="profesor_id">${opciones(profesores, f.profesor_id, 'profesor_id', 'nombre', 'Todos')}</select></div>` : ''}
    <div class="col-md-2"><button class="btn btn-light w-100" type="submit" data-requiere="tidb">Aplicar</button></div></form>`;
}

export async function lista({ cont, params, usuario }) {
  const f = filtrosDesde(params);
  const [r, filtros] = await Promise.all([api('/reportes/resumen?' + qs(f)), barraFiltros(f, usuario)]);
  const t = r.totales;
  cont.innerHTML = `
    <div class="encabezado"><div><h1>Reportes de asistencia</h1><p>Analiza las asistencias de tu institución.</p></div>
      <div class="d-flex gap-2 no-imprimir"><button class="btn btn-light" onclick="window.print()" data-requiere="tidb"><i class="bi bi-filetype-pdf"></i> Exportar PDF</button>
      <button class="btn btn-primary" id="btn-csv" data-requiere="tidb"><i class="bi bi-filetype-csv"></i> Exportar CSV</button></div></div>
    ${filtros}
    <div class="row g-3 mb-3">
      <div class="col-sm-6 col-xl-3">${kpi('Clases registradas', t.clases || 0, 'En el periodo', 'bi-calendar-check')}</div>
      <div class="col-sm-6 col-xl-3">${kpi('Asistencias', t.asistencias || 0, `De ${t.registros || 0} registros esperados`, 'bi-check-lg', 'ic-verde')}</div>
      <div class="col-sm-6 col-xl-3">${kpi('Retardos', dos(t.retardos), 'Incluidos en las asistencias', 'bi-clock', 'ic-ambar')}</div>
      <div class="col-sm-6 col-xl-3">${kpi('Faltas', dos(t.faltas), t.registros ? `${(100 * t.faltas / t.registros).toFixed(1)}% de los registros` : '—', 'bi-x-lg', 'ic-rojo')}</div>
    </div>
    <div class="row g-3 mb-3">
      <div class="col-xl-7"><div class="tarjeta h-100"><h2>Asistencia por semana</h2><div class="sub mb-3">Porcentaje de alumnos presentes o con retardo</div>
        ${r.semanas.length ? `<div class="barra-pct">${r.semanas.map((s, i) => `<div class="col"><div class="fw-semibold text-dark">${Math.round(s.porcentaje)}%</div>
          <div class="barra" style="height:${Math.max(6, 0.8 * s.porcentaje)}px"></div>Semana ${i + 1}</div>`).join('')}</div>` : vacio('Sin datos en el periodo.', 'bi-bar-chart')}</div></div>
      <div class="col-xl-5"><div class="tarjeta h-100"><h2 class="mb-3">Distribución de registros</h2>
        ${[['A tiempo', t.a_tiempo, 'var(--c-ok)'], ['Con retardo', t.retardos, 'var(--c-warn)'], ['Falta', t.faltas, 'var(--c-error)'], ['Registro manual', t.manuales, 'var(--c-primario)'], ['Facial pendiente', t.pendientes_facial, '#8a83a0']]
          .map(([n, v, c]) => `<div class="d-flex justify-content-between small mb-1"><span>${n}</span><b>${v || 0}</b></div>
          <div class="progress mb-3" style="height:6px"><div class="progress-bar" style="width:${t.registros ? 100 * (v || 0) / t.registros : 0}%;background:${c}"></div></div>`).join('')}</div></div>
    </div>
    <div class="tarjeta"><h2 class="mb-3">Reportes disponibles</h2><div class="tabla-scroll"><table class="tabla">
      <thead><tr><th>Periodo</th><th>Grupo</th><th>Materia</th><th>Profesor</th><th>Asistencia</th><th>Acciones</th></tr></thead><tbody>
      ${r.grupos.map((g) => `<tr><td>${fechaCorta(f.desde)} – ${fechaCorta(f.hasta)}</td><td>${esc(g.grupo)}</td><td>${esc(g.materia)}</td><td>${esc(g.profesor)}</td><td>${pct(g.porcentaje)}</td>
        <td><a href="#/reportes/detalle?${qs({ ...f, grupo_id: g.grupo_id, materia_id: g.materia_id })}">Ver detalle</a></td></tr>`).join('') || `<tr><td colspan="6">${vacio('Sin registros.')}</td></tr>`}
      </tbody></table></div></div>`;
  conectarFiltros(cont, 'reportes');
  cont.querySelector('#btn-csv').onclick = () => descargar('/reportes/exportar.csv?' + qs(f), `asistencias_${f.desde}_${f.hasta}.csv`).catch(avisarError);
}

export async function detalle({ cont, params, usuario }) {
  const f = filtrosDesde(params);
  const [r, res] = await Promise.all([api('/reportes/alumnos?' + qs(f)), api('/reportes/resumen?' + qs(f))]);
  const t = res.totales;
  const g = res.grupos[0];
  cont.innerHTML = `
    <div class="encabezado"><div><h1>Detalle del reporte</h1><p>${g ? `Asistencia de ${esc(g.materia)} · Grupo ${esc(g.grupo)}.` : 'Selecciona un grupo y materia.'}</p></div>
      <div class="d-flex gap-2 no-imprimir"><a class="btn btn-light" href="#/reportes?${qs({ desde: f.desde, hasta: f.hasta })}">Volver</a>
      <button class="btn btn-primary" onclick="window.print()"><i class="bi bi-download"></i> Descargar PDF</button></div></div>
    <div class="tarjeta mb-3"><div class="fw-semibold">${g ? `${esc(g.materia)} · Grupo ${esc(g.grupo)}` : 'Varios grupos'}</div>
      <div class="small text-secundario">${fechaCorta(f.desde)} – ${fechaCorta(f.hasta)}${g ? ' · ' + esc(g.profesor) : ''} · ${t.clases || 0} clases · ${r.alumnos.length} alumnos</div></div>
    <div class="row g-3 mb-3">
      <div class="col-sm-6 col-xl-3">${kpi('Asistencia del grupo', pct(t.porcentaje), `${t.asistencias || 0} asistencias de ${t.registros || 0}`, 'bi-graph-up')}</div>
      <div class="col-sm-6 col-xl-3">${kpi('Registros NFC', t.nfc || 0, `${t.pendientes_facial || 0} con facial pendiente`, 'bi-credit-card', 'ic-verde')}</div>
      <div class="col-sm-6 col-xl-3">${kpi('Registros manuales', dos(t.manuales), 'Con motivo y responsable', 'bi-pencil-square', 'ic-ambar')}</div>
      <div class="col-sm-6 col-xl-3">${kpi('Alumnos con alertas', dos(r.alumnos.filter((a) => a.alerta).length), `Menos de ${r.umbral}% de asistencia`, 'bi-exclamation-lg', 'ic-rojo')}</div>
    </div>
    <div class="tarjeta"><h2 class="mb-3">Desglose por alumno</h2><div class="tabla-scroll"><table class="tabla">
      <thead><tr><th>Alumno</th><th>Matrícula</th><th>Asistencias</th><th>Retardos*</th><th>Faltas</th><th>Porcentaje</th><th>Acción</th></tr></thead><tbody>
      ${r.alumnos.map((a) => `<tr><td class="fw-medium">${esc(a.nombre)}</td><td>${esc(a.matricula)}</td><td>${a.asistencias} / ${a.registros}</td><td>${a.retardos}</td><td>${a.faltas}</td>
        <td>${a.alerta ? `<span class="etq etq-error">${pct(a.porcentaje)}</span>` : pct(a.porcentaje)}</td><td><a href="#/alumnos/${a.alumno_id}">Ver expediente</a></td></tr>`).join('') || `<tr><td colspan="7">${vacio('Sin registros.')}</td></tr>`}
      </tbody></table></div><div class="small text-secundario mt-2">* Los retardos están incluidos en las asistencias.</div></div>`;
}

function conectarFiltros(cont, ruta) {
  const f = cont.querySelector('#f-filtros');
  f.onsubmit = (e) => {
    e.preventDefault();
    location.hash = `#/${ruta}?` + qs(Object.fromEntries(new FormData(f)));
  };
}
