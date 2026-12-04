/**
 * Asistencia en vivo (administración) y "Mi clase en vivo" (profesor).
 * Pantallas "Asistencia en vivo · Administración" y "25 · Mi clase en vivo".
 *
 * La lista se actualiza por WebSocket (canal sesion:<id>). Si el WebSocket no
 * está disponible, se vuelve a consultar cada 10 s (ver realtime.js).
 */
import { api } from "../api.js";
import { tiempoReal } from "../realtime.js";
import { TZ } from "../zona.js";
import {
  esc,
  hora,
  etqEstado,
  etqEvidencia,
  kpi,
  dos,
  vacio,
  modal,
  cerrarModal,
  avisarError,
  fechaCorta,
  horaActual,
  hoyISO,
} from "../ui.js";

export async function render({ cont, params, usuario, navegar }) {
  let datos = null;
  let quitar = null;
  let filtro = { q: "", estado: "" };
  let resaltar = new Set();

  async function cargar(sesionId = params.sesion) {
    datos = sesionId
      ? await api(`/sesiones/${sesionId}`)
      : await api(
          "/sesiones/actual" +
            (params.grupo ? `?grupo_id=${params.grupo}` : ""),
        );
    pintar();
    suscribir();
  }

  function suscribir() {
    quitar?.();
    if (!datos?.sesion) return;
    quitar = tiempoReal.escuchar(
      `sesion:${datos.sesion.sesion_id}`,
      (m) => {
        if (m.tipo === "asistencia" && m.datos?.alumno_id)
          resaltar.add(Number(m.datos.alumno_id));
        recargarSilencioso();
      },
      recargarSilencioso,
    );
  }

  async function recargarSilencioso() {
    if (!datos?.sesion) return;
    try {
      datos = await api(`/sesiones/${datos.sesion.sesion_id}`);
      pintarLista();
      pintarKpis();
    } catch {
      /* el gestor de estado ya muestra el aviso */
    }
  }

  function estadoClase(s) {
    const ahora = horaActual();
    const hoy = hoyISO();
    if (s.fecha !== hoy)
      return ["etq-neutro", "Clase de " + fechaCorta(s.fecha)];
    if (ahora < s.hora_inicio) return ["etq-morado", "Próxima clase"];
    if (ahora < s.hora_fin) return ["etq-ok", "Clase en curso"];
    return ["etq-neutro", "Clase finalizada"];
  }

  function pintar() {
    if (!datos?.sesion) {
      cont.innerHTML = `${encabezado()}<div class="tarjeta">${vacio("No tienes clases programadas para hoy.", "bi-calendar-x")}</div>`;
      return;
    }
    const s = datos.sesion;
    const [cls, txt] = estadoClase(s);
    const limite = sumarMin(s.hora_inicio, s.tolerancia_minutos);
    cont.innerHTML = `
      ${encabezado()}
      <div class="tarjeta mb-3 d-flex flex-wrap align-items-center gap-3">
        <div class="kpi"><div class="icono ic-morado" style="width:44px;height:44px"><i class="bi bi-door-open"></i></div></div>
        <div class="flex-grow-1"><div class="fw-semibold fs-5">${esc(s.materia)} · Grupo ${esc(s.grupo)}</div>
          <div class="text-secundario">${esc(s.profesor)} · Salón ${esc(s.salon)}</div></div>
        <div><div class="small text-secundario fw-semibold" style="font-size:10px">HORARIO DE CLASE</div><div class="fs-5">${hora(s.hora_inicio)} – ${hora(s.hora_fin)}</div></div>
        <span class="etq ${cls}">${txt}</span>
        <button class="btn btn-light" id="btn-cambiar"><i class="bi bi-chevron-down"></i> Cambiar grupo</button>
      </div>
      <div class="row g-3 mb-3" id="kpis"></div>
      <div class="row g-3">
        <div class="col-xl-8">
          <div class="tarjeta">
            <div class="d-flex justify-content-between align-items-start mb-3">
              <div><h2>Lista de asistencia</h2><div class="sub">Entradas registradas en la clase actual</div></div>
              <span class="etq etq-ok"><span class="punto-vivo"></span> En vivo</span>
            </div>
            <div class="d-flex gap-2 mb-3 flex-wrap">
              <div class="input-group flex-grow-1" style="min-width:220px"><span class="input-group-text bg-white"><i class="bi bi-search"></i></span>
                <input class="form-control" id="buscar" placeholder="Buscar por nombre o matrícula" value="${esc(filtro.q)}"></div>
              <select class="form-select" id="f-estado" style="max-width:200px">
                <option value="">Todos los estados</option><option value="presente">Presente</option><option value="retardo">Retardo</option>
                <option value="sin_registro">Sin registro</option><option value="falta">Falta</option><option value="justificada">Justificada</option>
              </select>
            </div>
            <div class="tabla-scroll"><table class="tabla"><thead><tr><th>Alumno</th><th>Entrada</th><th>Registro</th><th>Estado</th><th>Acciones</th></tr></thead>
              <tbody id="lista"></tbody></table></div>
            <div class="small text-secundario mt-3"><i class="bi bi-info-circle"></i> Los alumnos sin registro se consideran falta al finalizar la clase.
              <span class="ms-2"><i class="bi bi-exclamation-triangle-fill" style="color:var(--c-warn)"></i> = registrado solo con NFC, verificación facial pendiente.</span></div>
          </div>
        </div>
        <div class="col-xl-4 d-flex flex-column gap-3">
          <div class="tarjeta" id="tarjeta-sensor" data-requiere-ocultar="mongo">
            <h2 class="mb-2">Sensor del salón</h2><div class="text-secundario small">Cargando…</div>
          </div>
          <div class="tarjeta">
            <div class="p-3 rounded-3" style="background:var(--c-fondo)"><div class="fw-medium">Tolerancia de entrada: ${s.tolerancia_minutos} minutos</div>
              <div class="small text-secundario">Después de las ${limite} se registra retardo.</div></div>
          </div>
          <div class="tarjeta" id="tarjeta-horario"><h2>Horario de hoy</h2></div>
        </div>
      </div>`;
    cont.querySelector("#f-estado").value = filtro.estado;
    cont.querySelector("#buscar").oninput = (e) => {
      filtro.q = e.target.value;
      pintarLista();
    };
    cont.querySelector("#f-estado").onchange = (e) => {
      filtro.estado = e.target.value;
      pintarLista();
    };
    cont.querySelector("#btn-cambiar").onclick = cambiarGrupo;
    pintarKpis();
    pintarLista();
    pintarLaterales();
  }

  function encabezado() {
    return `<div class="encabezado">
      <div><h1>${usuario.rol === "profesor" ? "Mi clase en vivo" : "Asistencia en vivo"}</h1><p>Supervisa las entradas del grupo y gestiona las incidencias de hoy.</p></div>
      <div class="d-flex gap-2">
        <button class="btn btn-light" id="btn-exportar" ${datos?.sesion ? "" : "disabled"}><i class="bi bi-download"></i> Exportar lista</button>
        ${usuario.rol !== "directivo" ? `<button class="btn btn-primary" id="btn-manual" data-requiere="tidb" ${datos?.sesion ? "" : "disabled"}><i class="bi bi-plus-lg"></i> Registro manual</button>` : ""}
      </div></div>`;
  }

  function pintarKpis() {
    const r = datos.resumen;
    const limite = sumarMin(
      datos.sesion.hora_inicio,
      datos.sesion.tolerancia_minutos,
    );
    cont.querySelector("#kpis").innerHTML = [
      kpi(
        "Alumnos del grupo",
        dos(r.total),
        "Inscritos en esta sesión",
        "bi-people",
      ),
      kpi(
        "Presentes",
        dos(r.presente + (r.justificada || 0)),
        "Llegaron a tiempo",
        "bi-check-lg",
        "ic-verde",
      ),
      kpi(
        "Retardos",
        dos(r.retardo),
        `Entrada después de las ${limite}`,
        "bi-clock",
        "ic-ambar",
      ),
      kpi(
        r.falta ? "Faltas" : "Sin registro",
        dos(r.sin_registro + (r.falta || 0)),
        r.falta ? "Clase cerrada sin registro" : "Pendientes de asistencia",
        "bi-dash-lg",
        "ic-rojo",
      ),
    ]
      .map((h) => `<div class="col-sm-6 col-xl-3">${h}</div>`)
      .join("");
    const exp = cont.querySelector("#btn-exportar");
    if (exp) exp.onclick = exportar;
    const man = cont.querySelector("#btn-manual");
    if (man)
      man.onclick = () =>
        navegar(`registro-manual?sesion=${datos.sesion.sesion_id}`);
  }

  function pintarLista() {
    const q = filtro.q.toLowerCase();
    const filas = datos.alumnos.filter(
      (a) =>
        (!q || a.nombre.toLowerCase().includes(q) || a.matricula.includes(q)) &&
        (!filtro.estado || a.estado === filtro.estado),
    );
    const tb = cont.querySelector("#lista");
    if (!tb) return;
    tb.innerHTML = filas.length
      ? filas
          .map(
            (a) => `
      <tr class="${resaltar.has(Number(a.alumno_id)) ? "fila-nueva" : ""}">
        <td><span class="fw-medium">${esc(a.nombre)}</span><small>${esc(a.matricula)}</small></td>
        <td>${a.fecha_hora_registro && a.estado !== "falta" ? hora(a.fecha_hora_registro) : "—"}</td>
        <td>${etqEvidencia(a)}</td>
        <td>${etqEstado(a.estado)}</td>
        <td>${
          a.asistencia_id && a.estado !== "falta"
            ? `<button class="btn-link-app" data-ver="${a.asistencia_id}">Ver registro</button>`
            : usuario.rol !== "directivo"
              ? `<button class="btn btn-suave" data-marcar="${a.alumno_id}" data-requiere="tidb"><i class="bi bi-plus-lg"></i> Marcar asistencia</button>`
              : ""
        }</td>
      </tr>`,
          )
          .join("")
      : `<tr><td colspan="5">${vacio("No hay alumnos con ese filtro.")}</td></tr>`;
    resaltar = new Set();
    tb.querySelectorAll("[data-ver]").forEach(
      (b) => (b.onclick = () => verRegistro(b.dataset.ver)),
    );
    tb.querySelectorAll("[data-marcar]").forEach(
      (b) =>
        (b.onclick = () =>
          navegar(
            `registro-manual?sesion=${datos.sesion.sesion_id}&alumno=${b.dataset.marcar}`,
          )),
    );
  }

  async function pintarLaterales() {
    const s = datos.sesion;
    // Horario del día
    try {
      const hoy = await api("/sesiones/hoy");
      const delSalon = hoy.filter(
        (x) => x.salon_id === s.salon_id || usuario.rol === "profesor",
      );
      cont.querySelector("#tarjeta-horario").innerHTML =
        `<div class="d-flex justify-content-between"><h2>Horario de hoy</h2>
          ${usuario.rol === "administrador" ? `<a class="small" href="#/horarios/editar?salon=${s.salon_id}">Editar horario</a>` : ""}</div>
        <div class="sub mb-2">${esc(new Date().toLocaleDateString("es-MX", { weekday: "long", timeZone: TZ }))}</div>
        ${
          delSalon
            .map(
              (
                x,
              ) => `<div class="horario-item ${x.sesion_id === s.sesion_id ? "actual" : ""}" role="button" data-ses="${x.sesion_id}">
          <span>${hora(x.hora_inicio)}</span><div><div class="fw-medium">${esc(x.materia)} · ${esc(x.grupo)}</div><div class="small text-secundario">${esc(x.profesor)}</div></div>
          ${x.sesion_id === s.sesion_id ? '<i class="bi bi-check2 ms-auto"></i>' : ""}</div>`,
            )
            .join("") || vacio("Sin clases hoy")
        }`;
      cont
        .querySelectorAll("[data-ses]")
        .forEach((el) => (el.onclick = () => cargar(el.dataset.ses)));
    } catch {
      /* no crítico */
    }
    // Sensor (solo roles con acceso a sensores)
    const ts = cont.querySelector("#tarjeta-sensor");
    if (usuario.rol === "profesor") {
      ts.remove();
      return;
    }
    try {
      const { sensores } = await api("/sensores");
      const se = sensores.find(
        (x) => x.salon_id === s.salon_id && x.tipo === "aula",
      );
      ts.innerHTML = se
        ? `
        <div class="d-flex justify-content-between align-items-start"><h2>Sensor del salón</h2>
          <span class="etq ${se.en_linea ? "etq-ok" : "etq-error"}">${se.en_linea ? "En línea" : "Sin conexión"}</span></div>
        <div class="d-flex gap-3 align-items-center mt-3"><div class="icono ic-morado kpi"><i class="bi bi-broadcast"></i></div>
          <div><div class="fw-semibold">${esc(se.identificador_dispositivo)}</div>
          <div class="small text-secundario">${esc(se.salon)} · Último latido ${se.ultimo_latido ? hora(se.ultimo_latido) : "sin datos"}</div></div></div>
        ${!se.en_linea ? '<div class="alert alert-warning small mt-3 mb-0">El lector no se comunica. Puedes usar el registro manual mientras se restablece.</div>' : ""}
        ${usuario.rol === "administrador" ? `<a class="d-inline-block mt-3 small" href="#/sensores/${se.sensor_id}"><i class="bi bi-sliders"></i> Configurar sensor</a>` : ""}`
        : '<h2>Sensor del salón</h2><div class="small text-secundario mt-2">Este salón no tiene sensor asignado.</div>';
    } catch {
      ts.innerHTML =
        '<h2>Sensor del salón</h2><div class="small text-secundario mt-2">Telemetría no disponible por el momento.</div>';
    }
  }

  async function cambiarGrupo() {
    try {
      const hoy = await api("/sesiones/hoy");
      const c =
        modal(`<div class="modal-header"><h5 class="modal-title">Cambiar grupo</h5><button class="btn-close" data-bs-dismiss="modal"></button></div>
        <div class="modal-body"><p class="text-secundario">Elige una de las clases de hoy.</p>
        <div class="list-group">${
          hoy
            .map(
              (
                x,
              ) => `<button class="list-group-item list-group-item-action d-flex justify-content-between" data-ses="${x.sesion_id}">
          <span><b>${esc(x.materia)} · ${esc(x.grupo)}</b><br><small class="text-secundario">${esc(x.profesor)} · ${esc(x.salon)}</small></span>
          <span class="small">${hora(x.hora_inicio)}–${hora(x.hora_fin)}<br><small class="text-secundario">${x.asistieron} de ${x.inscritos}</small></span></button>`,
            )
            .join("") || vacio("Sin clases hoy")
        }</div></div>`);
      c.querySelectorAll("[data-ses]").forEach(
        (b) =>
          (b.onclick = () => {
            cerrarModal();
            cargar(b.dataset.ses).catch(avisarError);
          }),
      );
    } catch (e) {
      avisarError(e);
    }
  }

  function exportar() {
    const s = datos.sesion;
    const filas = [
      ["Matrícula", "Alumno", "Entrada", "Estado", "Registro"],
    ].concat(
      datos.alumnos.map((a) => [
        a.matricula,
        a.nombre,
        a.fecha_hora_registro ? hora(a.fecha_hora_registro) : "",
        a.estado,
        a.evidencia || "",
      ]),
    );
    const csv =
      "﻿" +
      filas
        .map((f) =>
          f.map((v) => `"${String(v).replace(/"/g, '""')}"`).join(","),
        )
        .join("\n");
    const a = Object.assign(document.createElement("a"), {
      href: URL.createObjectURL(new Blob([csv], { type: "text/csv" })),
      download: `lista_${s.materia}_${s.grupo}_${s.fecha}.csv`,
    });
    a.click();
  }

  await cargar();
  return () => quitar?.();
}

/** Modal "Detalle de asistencia" con trazabilidad. */
export async function verRegistro(id) {
  try {
    const r = await api(`/asistencias/${id}`);
    const a = r.asistencia;
    const v = r.verificacion;
    modal(`<div class="modal-header"><div><h5 class="modal-title">Detalle de asistencia</h5><div class="small text-secundario">Trazabilidad del registro seleccionado</div></div>
      <button class="btn-close" data-bs-dismiss="modal"></button></div>
      <div class="modal-body"><dl class="row small mb-0">
        <dt class="col-5 text-secundario fw-normal">Alumno</dt><dd class="col-7">${esc(a.alumno)}</dd>
        <dt class="col-5 text-secundario fw-normal">Matrícula</dt><dd class="col-7">${esc(a.matricula)}</dd>
        <dt class="col-5 text-secundario fw-normal">Clase</dt><dd class="col-7">${esc(r.sesion.materia)} · ${esc(r.sesion.grupo)}</dd>
        <dt class="col-5 text-secundario fw-normal">Fecha</dt><dd class="col-7">${fechaCorta(r.sesion.fecha)}</dd>
        <dt class="col-5 text-secundario fw-normal">Hora de entrada</dt><dd class="col-7">${hora(a.fecha_hora_registro)}</dd>
        <dt class="col-5 text-secundario fw-normal">Estado y origen</dt><dd class="col-7">${etqEstado(a.estado)} ${etqEvidencia(a)}</dd>
        ${
          a.registro_manual
            ? `<dt class="col-5 text-secundario fw-normal">Registrado por</dt><dd class="col-7">${esc(a.registrado_por || "—")}</dd>
        <dt class="col-5 text-secundario fw-normal">Motivo</dt><dd class="col-7">${esc(a.motivo_manual)}</dd>`
            : ""
        }
        ${a.fecha_hora_modificacion ? `<dt class="col-5 text-secundario fw-normal">Modificado</dt><dd class="col-7">${fechaCorta(a.fecha_hora_modificacion)} ${hora(a.fecha_hora_modificacion)}</dd>` : ""}
        ${v ? `<dt class="col-5 text-secundario fw-normal">Verificación facial</dt><dd class="col-7">${esc(v.resultado)}${v.confianza ? ` · similitud ${(v.confianza * 100).toFixed(0)}%` : ""}</dd>` : ""}
      </dl>
      ${!r.evidencia_disponible ? '<div class="alert alert-warning small mt-3 mb-0">La evidencia detallada (lectura NFC y facial) no está disponible por el momento.</div>' : ""}</div>
      <div class="modal-footer"><a class="btn btn-light" href="#/alumnos/${a.alumno_id}" data-bs-dismiss="modal">Ver expediente</a><button class="btn btn-primary" data-bs-dismiss="modal">Cerrar</button></div>`);
  } catch (e) {
    avisarError(e);
  }
}

function sumarMin(hhmmss, min) {
  const [h, m] = hhmmss.split(":").map(Number);
  const t = h * 60 + m + Number(min || 0);
  return `${dos(Math.floor(t / 60))}:${dos(t % 60)}`;
}
