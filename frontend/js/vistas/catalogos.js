/**
 * Catálogos: grupos y salones, y materias.
 * Usa el CRUD genérico /api/catalogos/<entidad> (ver CatalogoController::ENTIDADES).
 * Todo depende de TiDB: los botones que escriben llevan data-requiere="tidb".
 */
import { api } from '../api.js';
import { esc, vacio, opciones, alEnviar, toast, modal, cerrarModal, confirmar, avisarError } from '../ui.js';

const TURNOS = ['Matutino', 'Vespertino', 'Nocturno', 'Mixto'].map((t) => ({ t }));

/** Formulario modal genérico para crear o editar un registro de catálogo. */
function formCatalogo({ titulo, sub, entidad, registro, pk, campos, alGuardar }) {
  const c = modal(`<form id="f-cat" novalidate><div class="modal-header"><div><h5 class="modal-title">${esc(titulo)}</h5>
      <div class="small text-secundario">${esc(sub)}</div></div></div>
    <div class="modal-body"><div class="row g-3">${campos}</div></div>
    <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancelar</button>
      <button class="btn btn-primary" type="submit" data-requiere="tidb">Guardar</button></div></form>`);
  alEnviar(c.querySelector('#f-cat'), async (d) => {
    const r = registro
      ? await api(`/catalogos/${entidad}/${registro[pk]}`, { metodo: 'PUT', datos: d })
      : await api(`/catalogos/${entidad}`, { metodo: 'POST', datos: d });
    cerrarModal(); toast(r?.mensaje || 'Cambios guardados.'); alGuardar();
  });
}

function conectarEliminar(cont, entidad, recargar) {
  cont.querySelectorAll(`[data-borrar-${entidad}]`).forEach((b) => b.onclick = async () => {
    if (!(await confirmar('Eliminar registro', '¿Eliminar este registro? Si ya está en uso no se podrá eliminar.', 'Eliminar'))) return;
    try { const r = await api(`/catalogos/${entidad}/${b.getAttribute(`data-borrar-${entidad}`)}`, { metodo: 'DELETE' }); toast(r.mensaje); recargar(); } catch (e) { avisarError(e); }
  });
}

export async function grupos({ cont }) {
  const [gs, salones, carreras, periodos] = await Promise.all([
    api('/catalogos/grupos'), api('/catalogos/salones'), api('/catalogos/carreras'), api('/catalogos/periodos')]);
  const recargar = () => grupos({ cont });
  cont.innerHTML = `
    <div class="encabezado"><div><h1>Grupos y salones</h1><p>Administra los grupos del periodo y los espacios donde se imparten las clases.</p></div>
      <div class="d-flex gap-2"><button class="btn btn-light" id="btn-salon" data-requiere="tidb"><i class="bi bi-door-open"></i> Nuevo salón</button>
      <button class="btn btn-primary" id="btn-grupo" data-requiere="tidb"><i class="bi bi-plus-lg"></i> Nuevo grupo</button></div></div>
    <div class="row g-3"><div class="col-xl-7"><div class="tarjeta"><h2 class="mb-3">Grupos</h2><div class="tabla-scroll"><table class="tabla">
      <thead><tr><th>Grupo</th><th>Carrera</th><th>Turno</th><th>Salón base</th><th>Alumnos</th><th>Acciones</th></tr></thead><tbody>
      ${gs.map((g) => `<tr><td class="fw-medium">${esc(g.nombre)}<small>${esc(g.periodo || '')}</small></td><td>${esc(g.carrera || '—')}</td><td>${esc(g.turno || '—')}</td>
        <td>${esc(g.salon_base || '—')}</td><td>${g.alumnos}</td>
        <td class="text-nowrap"><button class="btn-link-app" data-editar-grupo="${g.grupo_id}" data-requiere="tidb">Editar</button>
        · <a href="#/alumnos?grupo_id=${g.grupo_id}">Ver alumnos</a></td></tr>`).join('') || `<tr><td colspan="6">${vacio('Aún no hay grupos.')}</td></tr>`}
      </tbody></table></div></div></div>
    <div class="col-xl-5"><div class="tarjeta"><h2 class="mb-3">Salones</h2><div class="tabla-scroll"><table class="tabla">
      <thead><tr><th>Salón</th><th>Capacidad</th><th>Sensor</th><th>Acciones</th></tr></thead><tbody>
      ${salones.map((s) => `<tr><td class="fw-medium">${esc(s.nombre)}<small>${esc(s.ubicacion || '')}</small></td><td>${s.capacidad ?? '—'}</td>
        <td class="mono small">${esc(s.sensores || 'Sin sensor')}</td>
        <td class="text-nowrap"><button class="btn-link-app" data-editar-salon="${s.salon_id}" data-requiere="tidb">Editar</button>
        · <button class="btn-link-app" data-borrar-salones="${s.salon_id}" data-requiere="tidb">Eliminar</button></td></tr>`).join('') || `<tr><td colspan="4">${vacio('Aún no hay salones.')}</td></tr>`}
      </tbody></table></div></div></div></div>`;

  const abrirGrupo = (g) => formCatalogo({
    titulo: g ? `Editar grupo ${g.nombre}` : 'Nuevo grupo', sub: 'Los alumnos se inscriben desde su expediente.',
    entidad: 'grupos', registro: g, pk: 'grupo_id', alGuardar: recargar,
    campos: `<div class="col-6"><label class="form-label">Nombre *</label><input class="form-control" name="nombre" value="${esc(g?.nombre || '')}" placeholder="7-1" required></div>
      <div class="col-6"><label class="form-label">Turno</label><select class="form-select" name="turno">${opciones(TURNOS, g?.turno, 't', 't', 'Sin turno')}</select></div>
      <div class="col-12"><label class="form-label">Carrera *</label><select class="form-select" name="carrera_id">${opciones(carreras, g?.carrera_id, 'carrera_id', 'nombre')}</select></div>
      <div class="col-6"><label class="form-label">Periodo *</label><select class="form-select" name="periodo_id">${opciones(periodos, g?.periodo_id ?? periodos.find((p) => Number(p.activo))?.periodo_id, 'periodo_id', 'nombre')}</select></div>
      <div class="col-6"><label class="form-label">Salón base</label><select class="form-select" name="salon_base_id">${opciones(salones, g?.salon_base_id, 'salon_id', 'nombre', 'Sin salón base')}</select></div>`,
  });
  const abrirSalon = (s) => formCatalogo({
    titulo: s ? `Editar ${s.nombre}` : 'Nuevo salón', sub: 'Después asocia un sensor desde la sección Sensores.',
    entidad: 'salones', registro: s, pk: 'salon_id', alGuardar: recargar,
    campos: `<div class="col-12"><label class="form-label">Nombre *</label><input class="form-control" name="nombre" value="${esc(s?.nombre || '')}" required></div>
      <div class="col-8"><label class="form-label">Ubicación</label><input class="form-control" name="ubicacion" value="${esc(s?.ubicacion || '')}" placeholder="Edificio B, planta alta"></div>
      <div class="col-4"><label class="form-label">Capacidad</label><input class="form-control" type="number" min="0" name="capacidad" value="${s?.capacidad ?? ''}"></div>`,
  });
  cont.querySelector('#btn-grupo').onclick = () => abrirGrupo(null);
  cont.querySelector('#btn-salon').onclick = () => abrirSalon(null);
  cont.querySelectorAll('[data-editar-grupo]').forEach((b) => b.onclick = () => abrirGrupo(gs.find((g) => String(g.grupo_id) === b.dataset.editarGrupo)));
  cont.querySelectorAll('[data-editar-salon]').forEach((b) => b.onclick = () => abrirSalon(salones.find((s) => String(s.salon_id) === b.dataset.editarSalon)));
  conectarEliminar(cont, 'salones', recargar);
}

export async function materias({ cont }) {
  const [ms, profesores] = await Promise.all([api('/catalogos/materias'), api('/profesores')]);
  const recargar = () => materias({ cont });
  cont.innerHTML = `
    <div class="encabezado"><div><h1>Materias</h1><p>Catálogo de materias y docente titular.</p></div>
      <button class="btn btn-primary" id="btn-materia" data-requiere="tidb"><i class="bi bi-plus-lg"></i> Nueva materia</button></div>
    <div class="tarjeta"><div class="tabla-scroll"><table class="tabla">
      <thead><tr><th>Clave</th><th>Materia</th><th>Horas/semana</th><th>Profesor titular</th><th>Estado</th><th>Acciones</th></tr></thead><tbody>
      ${ms.map((m) => `<tr><td class="mono small">${esc(m.clave || '—')}</td><td class="fw-medium">${esc(m.nombre)}</td><td>${m.horas_semanales ?? '—'}</td>
        <td>${esc(m.profesor || 'Sin asignar')}</td><td><span class="etq ${Number(m.activo) ? 'etq-ok' : 'etq-neutro'}">${Number(m.activo) ? 'Activa' : 'Inactiva'}</span></td>
        <td class="text-nowrap"><button class="btn-link-app" data-editar="${m.materia_id}" data-requiere="tidb">Editar</button>
        · <button class="btn-link-app" data-borrar-materias="${m.materia_id}" data-requiere="tidb">Eliminar</button></td></tr>`).join('') || `<tr><td colspan="6">${vacio('Aún no hay materias.')}</td></tr>`}
      </tbody></table></div><div class="small text-secundario mt-2">Una materia con clases registradas no se elimina: desactívala para conservar el historial.</div></div>`;

  const abrir = (m) => formCatalogo({
    titulo: m ? `Editar ${m.nombre}` : 'Nueva materia', sub: 'El horario de cada grupo se define en Horarios.',
    entidad: 'materias', registro: m, pk: 'materia_id', alGuardar: recargar,
    campos: `<div class="col-8"><label class="form-label">Nombre *</label><input class="form-control" name="nombre" value="${esc(m?.nombre || '')}" required></div>
      <div class="col-4"><label class="form-label">Clave</label><input class="form-control mono" name="clave" value="${esc(m?.clave || '')}"></div>
      <div class="col-6"><label class="form-label">Horas por semana</label><input class="form-control" type="number" min="0" name="horas_semanales" value="${m?.horas_semanales ?? ''}"></div>
      <div class="col-6"><label class="form-label">Estado</label><select class="form-select" name="activo"><option value="1">Activa</option><option value="0" ${m && !Number(m.activo) ? 'selected' : ''}>Inactiva</option></select></div>
      <div class="col-12"><label class="form-label">Profesor titular</label><select class="form-select" name="profesor_id">${opciones(profesores, m?.profesor_id, 'profesor_id', 'nombre', 'Sin asignar')}</select></div>`,
  });
  cont.querySelector('#btn-materia').onclick = () => abrir(null);
  cont.querySelectorAll('[data-editar]').forEach((b) => b.onclick = () => abrir(ms.find((m) => String(m.materia_id) === b.dataset.editar)));
  conectarEliminar(cont, 'materias', recargar);
}
