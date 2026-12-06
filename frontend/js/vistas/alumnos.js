/** 02 · Alumnos, 03 · Nuevo alumno, 04 · Expediente del alumno (+ foto de referencia facial). */
import { api } from '../api.js';
import { registrarRostro, probarRostro } from '../rostro.js';
import { esc, kpi, dos, vacio, opciones, alEnviar, toast, modal, cerrarModal, etqEstado, etqEvidencia, fechaCorta, hora, avisarError } from '../ui.js';

const subnav = (activo) => `<div class="btn-group mb-3">
  <a class="btn btn-light ${activo === 'alumnos' ? 'active' : ''}" href="#/alumnos">Alumnos</a>
  <a class="btn btn-light" href="#/grupos">Grupos y salones</a><a class="btn btn-light" href="#/materias">Materias</a></div>`;

export async function lista({ cont, params, usuario }) {
  const [grupos] = await Promise.all([api('/catalogos/grupos')]);
  let filtros = { q: '', estado: '', grupo_id: params?.grupo_id || '' };

  cont.innerHTML = `
    <div class="encabezado"><div><h1>Alumnos</h1><p>Administra las inscripciones y tarjetas de tus alumnos.</p></div>
      <a class="btn btn-primary" href="#/alumnos/nuevo" data-requiere="tidb"><i class="bi bi-plus-lg"></i> Nuevo alumno</a></div>
    ${subnav('alumnos')}
    <div class="row g-3 mb-3" id="kpis"></div>
    <div class="tarjeta">
      <div class="d-flex justify-content-between flex-wrap gap-2 mb-3"><h2>Alumnos inscritos</h2>
        <div class="d-flex gap-2 flex-wrap">
          <input class="form-control" id="q" placeholder="Buscar por nombre, matrícula o correo…" style="min-width:260px">
          <select class="form-select" id="estado" style="width:auto"><option value="">Todos los estados</option><option value="activo">Activos</option><option value="baja">Baja</option><option value="sin_tarjeta">Sin tarjeta</option></select>
          <select class="form-select" id="grupo" style="width:auto">${opciones(grupos, filtros.grupo_id, 'grupo_id', 'nombre', 'Filtrar grupo')}</select>
        </div></div>
      <div class="tabla-scroll"><table class="tabla"><thead><tr><th>Alumno</th><th>Matrícula</th><th>Grupo</th><th>Tarjeta NFC</th><th>Estado</th><th>Foto facial</th><th>Acciones</th></tr></thead>
      <tbody id="filas"></tbody></table></div>
      <div class="small text-secundario mt-3" id="pie"></div>
      <div class="small text-secundario mt-1"><i class="bi bi-person-bounding-box"></i> Foto facial: registra una imagen de referencia para apoyar la verificación de identidad.</div>
    </div>`;

  const cargar = async () => {
    const qs = new URLSearchParams(Object.entries(filtros).filter(([, v]) => v)).toString();
    const alumnos = await api('/alumnos' + (qs ? '?' + qs : ''));
    if (!filtros.q && !filtros.estado && !filtros.grupo_id) {
      const sin = alumnos.filter((a) => a.activo && !a.uid).length;
      cont.querySelector('#kpis').innerHTML = [
        kpi('Alumnos inscritos', alumnos.filter((a) => a.activo).length, `${grupos.length} grupos activos`, 'bi-people'),
        kpi('Tarjeta vinculada', alumnos.filter((a) => a.uid).length, `${alumnos.length ? (100 * alumnos.filter((a) => a.uid).length / alumnos.length).toFixed(1) : 0}% del alumnado`, 'bi-credit-card', 'ic-verde'),
        kpi('Sin tarjeta', dos(sin), 'Pendientes de asignación', 'bi-exclamation-lg', 'ic-ambar'),
      ].map((h) => `<div class="col-md-4">${h}</div>`).join('');
    }
    cont.querySelector('#filas').innerHTML = alumnos.map((a) => `<tr>
      <td class="fw-medium">${esc(a.nombre)}</td><td>${esc(a.matricula)}</td><td>${esc(a.grupos || '—')}</td>
      <td class="mono">${a.uid ? esc(a.uid) : '<span class="text-secundario">Sin tarjeta</span>'}</td>
      <td>${a.activo ? '<span class="etq etq-ok">Activo</span>' : '<span class="etq etq-neutro">Baja</span>'}</td>
      <td>${Number(a.foto_registrada) ? '<span class="etq etq-morado">Registrada</span>' : '<span class="text-secundario small">Sin registrar</span>'}</td>
      <td>${a.uid ? `<a href="#/alumnos/${a.alumno_id}">Ver expediente</a>` : `<a href="#/tarjetas/vincular?alumno=${a.alumno_id}">Vincular tarjeta</a> · <a href="#/alumnos/${a.alumno_id}">Expediente</a>`}</td></tr>`).join('')
      || `<tr><td colspan="7">${vacio('No se encontraron alumnos.')}</td></tr>`;
    cont.querySelector('#pie').textContent = `Mostrando ${alumnos.length} registros`;
  };
  let t;
  cont.querySelector('#q').oninput = (e) => { filtros.q = e.target.value; clearTimeout(t); t = setTimeout(() => cargar().catch(avisarError), 300); };
  cont.querySelector('#estado').onchange = (e) => { filtros.estado = e.target.value; cargar().catch(avisarError); };
  cont.querySelector('#grupo').onchange = (e) => { filtros.grupo_id = e.target.value; cargar().catch(avisarError); };
  await cargar();
}

export async function nuevo({ cont, navegar }) {
  const [grupos, periodos] = await Promise.all([api('/catalogos/grupos'), api('/catalogos/periodos')]);
  cont.innerHTML = `
    <div class="encabezado"><div><h1>Nuevo alumno</h1><p>Registra los datos e inscripción de un estudiante.</p></div>
      <a class="btn btn-light" href="#/alumnos"><i class="bi bi-arrow-left"></i> Volver a alumnos</a></div>
    <div class="row g-3"><div class="col-lg-8">
      <form class="tarjeta" id="f-alumno" data-borrador="nuevo-alumno" novalidate>
        <h2>Datos del estudiante</h2><p class="sub mb-3">Los campos con * son obligatorios.</p>
        <div class="row g-3">
          <div class="col-md-6"><label class="form-label">Nombre(s) *</label><input class="form-control" name="nombre" placeholder="Escribe el nombre" required></div>
          <div class="col-md-6"><label class="form-label">Apellidos *</label><input class="form-control" name="apellidos" placeholder="Escribe los apellidos"></div>
          <div class="col-md-6"><label class="form-label">Matrícula *</label><input class="form-control" name="matricula" placeholder="Ej. 20260001" required></div>
          <div class="col-md-6"><label class="form-label">Correo institucional</label><input class="form-control" name="correo" type="email" placeholder="alumno@institucion.edu.mx"></div>
          <div class="col-md-6"><label class="form-label">Grupo *</label><select class="form-select" name="grupo_id" required>${opciones(grupos, '', 'grupo_id', (g) => `${g.nombre} · ${g.salon_base || ''}`, 'Seleccionar grupo')}</select></div>
          <div class="col-md-6"><label class="form-label">Cuatrimestre *</label><select class="form-select" disabled>${periodos.map((p) => `<option ${Number(p.activo) ? 'selected' : ''}>${esc(p.nombre)}</option>`).join('')}</select></div>
        </div>
        <hr class="my-4">
        <h2>Foto del alumno · Reconocimiento facial</h2><p class="sub">Podrás registrarla desde el expediente después de guardar, con la autorización correspondiente.</p>
        <h2 class="mt-4">Tarjeta NFC</h2><p class="sub">Puedes vincular una credencial ahora o hacerlo después desde Tarjetas NFC.</p>
        <div class="d-flex gap-2 mt-4"><button class="btn btn-primary" type="submit" data-requiere="tidb">Guardar alumno</button><a class="btn btn-light" href="#/alumnos">Cancelar</a></div>
      </form></div>
      <div class="col-lg-4"><div class="tarjeta"><h2 class="mb-3">Antes de guardar</h2>
        ${[['01', 'Verifica la matrícula', 'Cada alumno debe tener una matrícula única en la institución.'], ['02', 'Asigna su grupo', 'El grupo determina las clases donde aparecerá en la lista de asistencia.'],
          ['03', 'Entrega su tarjeta NFC', 'La tarjeta se asocia a un solo alumno. Puedes registrarla después.'], ['04', 'Registra su foto', 'Obtén la autorización antes de registrar el rostro. Sin foto, la verificación facial queda pendiente.']]
          .map(([n, t, d]) => `<div class="d-flex gap-3 mb-3"><b class="text-secundario">${n}</b><div><div class="fw-medium">${t}</div><div class="small text-secundario">${d}</div></div></div>`).join('')}
      </div></div></div>`;
  alEnviar(cont.querySelector('#f-alumno'), async (d) => {
    const r = await api('/alumnos', { metodo: 'POST', datos: d });
    toast('Alumno registrado.');
    navegar(`alumnos/${r.alumno_id}`);
  });
}

export async function expediente({ cont, params, usuario }) {
  const a = await api(`/alumnos/${params.id}`);
  const ind = a.indicadores || {};
  const puedeEditar = ['administrador', 'prefecto'].includes(usuario.rol);
  cont.innerHTML = `
    <div class="encabezado"><div><h1>Expediente del alumno</h1><p>Consulta la asistencia y la tarjeta de ${esc(a.nombre)}.</p></div>
      ${puedeEditar ? '<button class="btn btn-primary" id="btn-editar" data-requiere="tidb"><i class="bi bi-pencil"></i> Editar alumno</button>' : ''}</div>
    <div class="row g-3 mb-3">
      <div class="col-lg-5"><div class="tarjeta h-100 d-flex gap-3">
        <div class="foto-ref">${Number(a.foto_registrada) ? '<i class="bi bi-person-check fs-1"></i>' : 'Sin foto'}</div>
        <div><div class="fw-semibold fs-5">${esc(a.nombre)}</div>
          <dl class="row small mb-0 mt-2"><dt class="col-5 fw-normal text-secundario">Matrícula</dt><dd class="col-7">${esc(a.matricula)}</dd>
          <dt class="col-5 fw-normal text-secundario">Grupo</dt><dd class="col-7">${esc(a.grupos || '—')}</dd>
          <dt class="col-5 fw-normal text-secundario">Estado</dt><dd class="col-7">${a.activo ? 'Activo' : 'Baja'}</dd>
          <dt class="col-5 fw-normal text-secundario">Tarjeta NFC</dt><dd class="col-7 mono">${esc(a.uid || 'Sin tarjeta')}</dd></dl></div>
      </div></div>
      <div class="col-lg-7"><div class="tarjeta h-100">
        <h2>${Number(a.foto_registrada) ? 'Rostro registrado' : 'Rostro sin registrar'}</h2>
        <p class="sub">${Number(a.foto_registrada) ? `La verificación facial está activa · ${Number(a.foto_registrada)} ${Number(a.foto_registrada) === 1 ? 'foto' : 'fotos'} de referencia.${Number(a.foto_registrada) < 3 ? ' Conviene repetir el registro guiado para mejorar el reconocimiento.' : ''}` : 'Reconocimiento facial pendiente: registra el rostro con la autorización correspondiente.'}</p>
        <div class="d-flex gap-2 flex-wrap">
          ${puedeEditar ? `<button class="btn btn-light" id="btn-foto" data-requiere="tidb"><i class="bi bi-person-bounding-box"></i> ${Number(a.foto_registrada) ? 'Volver a registrar rostro' : 'Registrar rostro'}</button>` : ''}
          ${puedeEditar && Number(a.foto_registrada) ? '<button class="btn btn-light" id="btn-probar-rostro"><i class="bi bi-person-check"></i> Probar reconocimiento</button>' : ''}
        </div>
        <div class="small text-secundario mt-2">Se toman varias fotos (de frente, de lado, cerca y lejos) para apoyar la verificación de identidad.</div>
      </div></div>
    </div>
    <div class="row g-3 mb-3">
      <div class="col-md-4">${kpi('Asistencias del mes', ind.asistencias ?? 0, `De ${ind.clases ?? 0} clases registradas`, 'bi-check-lg', 'ic-verde')}</div>
      <div class="col-md-4">${kpi('Retardos', dos(ind.retardos), 'Incluido en las asistencias', 'bi-clock', 'ic-ambar')}</div>
      <div class="col-md-4">${kpi('Faltas', dos(ind.faltas), ind.clases ? `${Math.round(100 * (ind.faltas || 0) / ind.clases)}% de inasistencia` : '—', 'bi-x-lg', 'ic-rojo')}</div>
    </div>
    <div class="tarjeta"><h2 class="mb-3">Historial de asistencia</h2>
      <div class="tabla-scroll"><table class="tabla"><thead><tr><th>Fecha</th><th>Materia</th><th>Entrada</th><th>Estado</th><th>Registro</th></tr></thead><tbody id="hist"></tbody></table></div></div>`;

  api(`/alumnos/${params.id}/asistencias`).then((h) => {
    cont.querySelector('#hist').innerHTML = h.map((x) => `<tr><td>${fechaCorta(x.fecha)}</td><td>${esc(x.materia)}</td>
      <td>${x.estado !== 'falta' ? hora(x.fecha_hora_registro) : '—'}</td><td>${etqEstado(x.estado)}</td><td>${etqEvidencia(x)}</td></tr>`).join('')
      || `<tr><td colspan="5">${vacio('Sin registros en el periodo.')}</td></tr>`;
  }).catch(avisarError);

  cont.querySelector('#btn-editar')?.addEventListener('click', () => editar(a, () => expediente({ cont, params, usuario })));
  cont.querySelector('#btn-foto')?.addEventListener('click', () => registrarRostro(a, () => expediente({ cont, params, usuario })));
  cont.querySelector('#btn-probar-rostro')?.addEventListener('click', () => probarRostro(a));
}

async function editar(a, alGuardar) {
  const grupos = await api('/catalogos/grupos');
  const c = modal(`<form id="f-edit" novalidate><div class="modal-header"><div><h5 class="modal-title">Editar alumno</h5><div class="small text-secundario">Actualiza los datos del expediente seleccionado.</div></div></div>
    <div class="modal-body">
      <div class="mb-3"><label class="form-label">Nombre</label><input class="form-control" name="nombre" value="${esc(a.nombre)}"></div>
      <div class="mb-3"><label class="form-label">Correo</label><input class="form-control" name="correo" value="${esc(a.correo || '')}"></div>
      <div class="mb-3"><label class="form-label">Grupo</label><select class="form-select" name="grupo_id">${opciones(grupos, a.grupo_id, 'grupo_id', 'nombre')}</select></div>
      <div class="form-check"><input class="form-check-input" type="checkbox" name="activo" id="chk-activo" ${a.activo ? 'checked' : ''}><label class="form-check-label" for="chk-activo">Alumno activo</label></div>
    </div><div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancelar</button><button class="btn btn-primary" type="submit" data-requiere="tidb">Guardar alumno</button></div></form>`);
  alEnviar(c.querySelector('#f-edit'), async (d) => {
    await api(`/alumnos/${a.alumno_id}`, { metodo: 'PUT', datos: d });
    cerrarModal(); toast('Alumno actualizado.'); alGuardar();
  });
}

