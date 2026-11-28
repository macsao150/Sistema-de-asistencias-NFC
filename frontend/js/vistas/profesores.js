/** Profesores: lista y alta (crea también su usuario con contraseña temporal). */
import { api } from '../api.js';
import { esc, kpi, dos, vacio, opciones, alEnviar, toast, modal, confirmar, avisarError } from '../ui.js';

export async function lista({ cont }) {
  const profesores = await api('/profesores');
  const activos = profesores.filter((p) => Number(p.activo));
  cont.innerHTML = `
    <div class="encabezado"><div><h1>Profesores</h1><p>Docentes con acceso al sistema y sus grupos asignados.</p></div>
      <a class="btn btn-primary" href="#/profesores/nuevo" data-requiere="tidb"><i class="bi bi-plus-lg"></i> Nuevo profesor</a></div>
    <div class="row g-3 mb-3">
      <div class="col-md-4">${kpi('Profesores registrados', dos(profesores.length), 'En el periodo actual', 'bi-person-badge')}</div>
      <div class="col-md-4">${kpi('Con acceso activo', dos(activos.length), 'Pueden iniciar sesión', 'bi-shield-check', 'ic-verde')}</div>
      <div class="col-md-4">${kpi('Sin grupos asignados', dos(profesores.filter((p) => !p.grupos).length), 'Asígnalos en Horarios', 'bi-calendar-x', 'ic-ambar')}</div>
    </div>
    <div class="tarjeta"><div class="tabla-scroll"><table class="tabla">
      <thead><tr><th>Profesor</th><th>No. empleado</th><th>Materias</th><th>Grupos</th><th>Acceso</th><th>Acción</th></tr></thead><tbody>
      ${profesores.map((p) => `<tr><td class="fw-medium">${esc(p.nombre)}<small>${esc(p.correo)}</small></td><td class="mono small">${esc(p.numero_empleado || '—')}</td>
        <td>${esc(p.materias || '—')}</td><td>${esc(p.grupos || '—')}</td>
        <td><span class="etq ${Number(p.activo) ? 'etq-ok' : 'etq-neutro'}">${Number(p.activo) ? 'Activo' : 'Desactivado'}</span></td>
        <td><button class="btn-link-app" data-alternar="${p.profesor_id}" data-activo="${Number(p.activo)}" data-requiere="tidb">${Number(p.activo) ? 'Desactivar' : 'Reactivar'}</button></td></tr>`).join('')
        || `<tr><td colspan="6">${vacio('Aún no hay profesores.')}</td></tr>`}
      </tbody></table></div></div>`;
  cont.querySelectorAll('[data-alternar]').forEach((b) => b.onclick = async () => {
    const activar = b.dataset.activo !== '1';
    if (!activar && !(await confirmar('Desactivar acceso', 'El profesor ya no podrá iniciar sesión. Su historial de clases se conserva.', 'Desactivar'))) return;
    try {
      const r = await api(`/profesores/${b.dataset.alternar}`, { metodo: 'PUT', datos: { activo: activar ? 1 : 0 } });
      toast(r.mensaje); lista({ cont });
    } catch (e) { avisarError(e); }
  });
}

export async function nuevo({ cont, navegar }) {
  const materias = await api('/catalogos/materias');
  cont.innerHTML = `
    <div class="encabezado"><div><h1>Nuevo profesor</h1><p>Registra al docente y genera su acceso al sistema.</p></div>
      <a class="btn btn-light" href="#/profesores"><i class="bi bi-arrow-left"></i> Volver</a></div>
    <div class="row g-3"><div class="col-lg-8">
      <form class="tarjeta" id="f-prof" data-borrador="profesor-nuevo" novalidate>
        <h2>Datos del profesor</h2><p class="sub mb-3">Los campos marcados con * son obligatorios.</p>
        <div class="row g-3">
          <div class="col-md-6"><label class="form-label">Nombre(s) *</label><input class="form-control" name="nombre" required></div>
          <div class="col-md-6"><label class="form-label">Apellidos</label><input class="form-control" name="apellidos"></div>
          <div class="col-md-6"><label class="form-label">Correo institucional *</label><input class="form-control" type="email" name="correo" placeholder="nombre@institucion.edu.mx" required></div>
          <div class="col-md-6"><label class="form-label">Número de empleado *</label><input class="form-control mono" name="numero_empleado" required></div>
          <div class="col-12"><label class="form-label">Materia titular</label><select class="form-select" name="materia_id">${opciones(materias, '', 'materia_id', 'nombre', 'Asignar después')}</select></div>
        </div>
        <button class="btn btn-primary mt-3" type="submit" data-requiere="tidb">Registrar profesor</button>
      </form></div>
      <div class="col-lg-4"><div class="tarjeta"><h2>¿Qué sigue?</h2><ol class="small text-secundario mb-0 ps-3">
        <li>Se crea su usuario con rol <b>profesor</b> y una contraseña temporal.</li>
        <li>Asígnale clases en <a href="#/horarios">Horarios</a>.</li>
        <li>Al iniciar sesión verá solo sus grupos y podrá registrar asistencia manual con motivo.</li></ol></div></div></div>`;
  alEnviar(cont.querySelector('#f-prof'), async (d) => {
    const r = await api('/profesores', { metodo: 'POST', datos: d });
    modal(`<div class="modal-header"><h5 class="modal-title">Profesor registrado</h5></div>
      <div class="modal-body small"><p>${esc(r.mensaje)}</p>
        <p class="mb-1">Usuario: <b>${esc(d.correo.toLowerCase())}</b></p>
        <p>Contraseña temporal: <code class="fs-6">${esc(r.contrasena_temporal)}</code></p>
        <p class="text-secundario mb-0">Esta contraseña no se volverá a mostrar. El profesor puede cambiarla en su menú de usuario › Cambiar contraseña.</p></div>
      <div class="modal-footer"><button class="btn btn-primary" data-bs-dismiss="modal">Entendido</button></div>`);
    navegar('profesores');
  });
}
