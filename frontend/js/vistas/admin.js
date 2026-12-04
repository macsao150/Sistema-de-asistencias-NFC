/**
 * Administración: usuarios y permisos, configuración general (con el estado
 * técnico de los servicios), auditoría de cambios y el panel de avisos.
 *
 * - Usuarios y configuración dependen de TiDB.
 * - La auditoría y los avisos dependen de MongoDB. Si MongoDB cae, la API de
 *   auditoría responde 503 pero incluye los cambios recientes que esperan en
 *   el outbox de TiDB; aquí se muestran con la etiqueta "Pendiente de sincronizar".
 */
import { api, sesion, descargar } from "../api.js";
import { TZ } from "../zona.js";
import {
  esc,
  vacio,
  opciones,
  alEnviar,
  toast,
  modal,
  cerrarModal,
  confirmar,
  avisarError,
  fechaCorta,
  hora,
  kpi,
  dos,
  hoyISO,
} from "../ui.js";

const ROLES = [
  {
    r: "administrador",
    t: "Administración",
    d: "Acceso total: catálogos, horarios, sensores, usuarios y configuración.",
  },
  {
    r: "prefecto",
    t: "Prefectura",
    d: "Alumnos, tarjetas, registro manual y atención de alertas.",
  },
  {
    r: "directivo",
    t: "Dirección",
    d: "Consulta de panel, reportes y auditoría (solo lectura).",
  },
  {
    r: "profesor",
    t: "Docente",
    d: "Su clase en vivo, historial y registro manual de sus grupos.",
  },
];
const NOMBRE_ROL = Object.fromEntries(ROLES.map((x) => [x.r, x.t]));

// ------------------------------------------------------------------ usuarios
export async function usuarios({ cont }) {
  const { usuarios: us } = await api("/usuarios");
  const yo = sesion.usuario?.uid;
  const recargar = () => usuarios({ cont });
  cont.innerHTML = `
    <div class="encabezado"><div><h1>Usuarios y permisos</h1><p>Controla quién accede al sistema y qué puede hacer.</p></div>
      <button class="btn btn-primary" id="btn-invitar" data-requiere="tidb"><i class="bi bi-person-plus"></i> Invitar usuario</button></div>
    <div class="row g-3 mb-3">${ROLES.map(
      (
        x,
      ) => `<div class="col-md-6 col-xl-3"><div class="tarjeta h-100"><div class="fw-semibold">${x.t}</div>
      <div class="small text-secundario">${x.d}</div><div class="mt-2 fs-5 fw-semibold">${dos(us.filter((u) => u.rol === x.r).length)}</div></div></div>`,
    ).join("")}</div>
    <div class="tarjeta"><div class="tabla-scroll"><table class="tabla">
      <thead><tr><th>Usuario</th><th>Rol</th><th>Estado</th><th>Acciones</th></tr></thead><tbody>
      ${
        us
          .map(
            (
              u,
            ) => `<tr><td class="fw-medium">${esc(u.nombre_mostrar || u.nombre_usuario)}<small>${esc(u.nombre_usuario)}</small></td>
        <td><select class="form-select form-select-sm" style="width:auto" data-rol="${u.usuario_id}" data-requiere="tidb">${ROLES.map((x) => `<option value="${x.r}" ${x.r === u.rol ? "selected" : ""}>${x.t}</option>`).join("")}</select></td>
        <td><span class="etq ${Number(u.activo) ? "etq-ok" : "etq-neutro"}">${Number(u.activo) ? "Activo" : "Desactivado"}</span></td>
        <td>${
          String(u.usuario_id) === String(yo)
            ? '<span class="small text-secundario">Tu cuenta</span>'
            : `<button class="btn-link-app" data-activo="${u.usuario_id}" data-valor="${Number(u.activo) ? 0 : 1}" data-requiere="tidb">${Number(u.activo) ? "Desactivar" : "Reactivar"}</button>`
        }</td></tr>`,
          )
          .join("") || `<tr><td colspan="4">${vacio("Sin usuarios.")}</td></tr>`
      }
      </tbody></table></div><div class="small text-secundario mt-2">Cada cambio de rol o de acceso queda en la auditoría con el valor anterior y el nuevo.</div></div>`;

  const actualizar = async (id, datos) => {
    try {
      const r = await api(`/usuarios/${id}`, { metodo: "PUT", datos });
      toast(r.mensaje);
    } catch (e) {
      avisarError(e);
    }
    recargar();
  };
  cont.querySelectorAll("[data-rol]").forEach(
    (s) =>
      (s.onchange = async () => {
        if (
          !(await confirmar(
            "Cambiar rol",
            `El usuario tendrá los permisos de ${NOMBRE_ROL[s.value]} en su siguiente acción.`,
            "Cambiar rol",
          ))
        )
          return recargar();
        actualizar(s.dataset.rol, { rol: s.value });
      }),
  );
  cont.querySelectorAll("[data-activo]").forEach(
    (b) =>
      (b.onclick = async () => {
        if (
          b.dataset.valor === "0" &&
          !(await confirmar(
            "Desactivar usuario",
            "El usuario no podrá iniciar sesión. Su historial se conserva.",
            "Desactivar",
          ))
        )
          return;
        actualizar(b.dataset.activo, { activo: Number(b.dataset.valor) });
      }),
  );
  cont.querySelector("#btn-invitar").onclick = () => {
    const c =
      modal(`<form id="f-usr" novalidate><div class="modal-header"><div><h5 class="modal-title">Invitar usuario</h5>
        <div class="small text-secundario">Se genera una contraseña temporal para el primer acceso.</div></div></div>
      <div class="modal-body"><div class="mb-3"><label class="form-label">Nombre completo *</label><input class="form-control" name="nombre" required></div>
        <div class="mb-3"><label class="form-label">Correo *</label><input class="form-control" type="email" name="correo" required></div>
        <div><label class="form-label">Rol *</label><select class="form-select" name="rol">${opciones(ROLES, "prefecto", "r", "t")}</select></div></div>
      <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancelar</button><button class="btn btn-primary" type="submit" data-requiere="tidb">Crear usuario</button></div></form>`);
    alEnviar(c.querySelector("#f-usr"), async (d) => {
      const r = await api("/usuarios", { metodo: "POST", datos: d });
      cerrarModal();
      setTimeout(
        () =>
          modal(`<div class="modal-header"><h5 class="modal-title">Usuario creado</h5></div>
        <div class="modal-body small"><p class="mb-1">Usuario: <b>${esc(d.correo.toLowerCase())}</b></p><p>Contraseña temporal: <code class="fs-6">${esc(r.contrasena_temporal)}</code></p>
        <p class="text-secundario mb-0">Compártela por un canal seguro; no se volverá a mostrar.</p></div>
        <div class="modal-footer"><button class="btn btn-primary" data-bs-dismiss="modal">Entendido</button></div>`),
        350,
      );
      recargar();
    });
  };
}

// ------------------------------------------------------------------ configuración
const ETQ_SALUD = {
  ok: ["etq-ok", "Operando"],
  caido: ["etq-error", "Sin conexión"],
  degradado: ["etq-warn", "Degradado"],
};
const NOMBRE_SERVICIO = {
  tidb: "TiDB · base principal",
  mongo: "MongoDB · evidencias y bitácora",
  facial: "CompreFace · reconocimiento facial",
  tiempo_real: "Tiempo real (WebSocket)",
};
const etqSalud = (s) => {
  const [c, t] = ETQ_SALUD[s] || ["etq-neutro", s || "—"];
  return `<span class="etq ${c}">${esc(t)}</span>`;
};

export async function configuracion({ cont }) {
  const { valores: v, periodo_activo: p } = await api("/configuracion");
  cont.innerHTML = `
    <div class="encabezado"><div><h1>Configuración general</h1><p>Reglas de asistencia de la institución y estado técnico de los servicios.</p></div></div>
    <div class="row g-3"><div class="col-lg-7">
      <form class="tarjeta" id="f-conf" data-borrador="configuracion" novalidate>
        <h2>Reglas de asistencia</h2><p class="sub mb-3">Se aplican a las siguientes lecturas. La tolerancia de un horario o sensor tiene prioridad.</p>
        <div class="row g-3">
          <div class="col-12"><label class="form-label">Nombre de la institución</label><input class="form-control" name="institucion_nombre" value="${esc(v.institucion_nombre || "")}"></div>
          <div class="col-md-6"><label class="form-label">Tolerancia por defecto (min)</label><input class="form-control" type="number" min="0" name="tolerancia_minutos" value="${esc(v.tolerancia_minutos ?? 10)}"></div>
          <div class="col-md-6"><label class="form-label">Umbral de alerta de asistencia (%)</label><input class="form-control" type="number" min="0" max="100" name="umbral_alerta_asistencia" value="${esc(v.umbral_alerta_asistencia ?? 80)}"></div>
          <div class="col-md-6"><label class="form-label">Zona horaria</label><input class="form-control" value="${esc(TZ)}" readonly><div class="form-text">La define el servidor con la variable APP_TIMEZONE.</div></div>
          <div class="col-md-6"><label class="form-label">Al cerrar la clase</label><select class="form-select" name="cierre_marca_falta">
            <option value="1">Marcar falta a quien no registró</option><option value="0" ${v.cierre_marca_falta === "0" ? "selected" : ""}>Dejar sin registro</option></select></div>
        </div>
        <button class="btn btn-primary mt-3" type="submit" data-requiere="tidb">Guardar configuración</button>
      </form>
      <div class="tarjeta mt-3"><h2>Periodo académico</h2>
        <p class="small mb-0">${p ? `<b>${esc(p.nombre)}</b> · ${fechaCorta(p.fecha_inicio)} – ${fechaCorta(p.fecha_fin)}` : "No hay un periodo activo."}</p>
        <button class="btn btn-light btn-sm mt-2" id="btn-periodo" data-requiere="tidb"><i class="bi bi-calendar-plus"></i> Nuevo periodo</button></div>
    </div>
    <div class="col-lg-5"><div class="tarjeta" id="estado-tecnico"><h2>Estado de los servicios</h2><div class="vacio"><div class="spinner-border spinner-border-sm"></div></div></div>
      <div class="tarjeta mt-3" id="respaldos"><h2>Respaldos</h2><div class="vacio"><div class="spinner-border spinner-border-sm"></div></div></div></div></div>`;

  alEnviar(cont.querySelector("#f-conf"), async (d) => {
    const r = await api("/configuracion", { metodo: "PUT", datos: d });
    toast(r.mensaje);
  });
  cont.querySelector("#btn-periodo").onclick = () => {
    const c =
      modal(`<form id="f-per" novalidate><div class="modal-header"><div><h5 class="modal-title">Nuevo periodo académico</h5>
        <div class="small text-secundario">Al activarlo, el periodo anterior deja de estar activo.</div></div></div>
      <div class="modal-body"><div class="row g-3"><div class="col-12"><label class="form-label">Nombre *</label><input class="form-control" name="nombre" placeholder="Enero – Junio 2027" required></div>
        <div class="col-6"><label class="form-label">Inicio *</label><input class="form-control" type="date" name="fecha_inicio" required></div>
        <div class="col-6"><label class="form-label">Fin *</label><input class="form-control" type="date" name="fecha_fin" required></div>
        <div class="col-12"><div class="form-check"><input class="form-check-input" type="checkbox" name="activo" id="per-act" checked><label class="form-check-label" for="per-act">Activar ahora</label></div></div></div></div>
      <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancelar</button><button class="btn btn-primary" type="submit" data-requiere="tidb">Crear periodo</button></div></form>`);
    alEnviar(c.querySelector("#f-per"), async (d) => {
      await api("/catalogos/periodos", { metodo: "POST", datos: d });
      cerrarModal();
      toast("Periodo creado.");
      configuracion({ cont });
    });
  };

  // El estado técnico se carga aparte: si falla, el resto de la página sigue usable.
  const caja = cont.querySelector("#estado-tecnico");
  try {
    const s = await api("/sistema/estado");
    caja.innerHTML = `<h2>Estado de los servicios</h2><p class="sub mb-3">Actualizado a las ${hora(s.salud.marca_tiempo)}.</p>
      <table class="tabla"><tbody>${Object.entries(NOMBRE_SERVICIO)
        .map(
          ([
            k,
            n,
          ]) => `<tr><td>${n}<small>Cortacircuitos: ${esc(s.cortacircuitos[k]?.estado || "—")}${s.cortacircuitos[k]?.ultimo_error ? " · " + esc(s.cortacircuitos[k].ultimo_error) : ""}</small></td>
        <td class="text-end">${etqSalud(s.salud[k])}</td></tr>`,
        )
        .join("")}</tbody></table>
      <div class="row g-2 mt-2 small">
        <div class="col-6"><div class="text-secundario">Cambios por enviar a MongoDB</div><b>${s.outbox_pendientes ?? "—"}</b></div>
        <div class="col-6"><div class="text-secundario">Lecturas por consolidar en TiDB</div><b>${s.eventos_por_consolidar ?? "—"}</b></div>
        <div class="col-12"><div class="text-secundario">Última vuelta del proceso de sincronización</div><b>${s.worker_ultima_vuelta ? `${fechaCorta(s.worker_ultima_vuelta.marca_tiempo)} · ${hora(s.worker_ultima_vuelta.marca_tiempo)}` : "Sin registro: revisa que el servicio worker esté en ejecución"}</b></div></div>`;
  } catch (e) {
    caja.innerHTML = `<h2>Estado de los servicios</h2>${vacio("No se pudo consultar el estado técnico. " + (e.message || ""), "bi-exclamation-triangle")}`;
  }

  return panelRespaldos(cont.querySelector("#respaldos"));
}

// ------------------------------------------------------------------ respaldos
const ETQ_RESP = {
  ok: ["etq-ok", "Completo"],
  parcial: ["etq-warn", "Parcial"],
  error: ["etq-error", "Falló"],
};
const etqResp = (e) => {
  const [c, t] = ETQ_RESP[e] || ["etq-neutro", e];
  return `<span class="etq ${c}">${t}</span>`;
};
const TIPO_RESP = {
  manual: "Manual",
  automatico: "Automático",
  previo_a_restauracion: "Previo a restauración",
};
const mb = (b) =>
  b < 1048576
    ? `${Math.max(1, Math.round(b / 1024))} KB`
    : `${(b / 1048576).toFixed(1)} MB`;
const fechaHora = (iso) => (iso ? `${fechaCorta(iso)} · ${hora(iso)}` : "—");
// El id de una copia (AAAAMMDD_HHMMSS) ya está en la hora de la institución: se muestra tal cual, sin convertir.
const MESES = [
  "ene",
  "feb",
  "mar",
  "abr",
  "may",
  "jun",
  "jul",
  "ago",
  "sep",
  "oct",
  "nov",
  "dic",
];
const fechaDeId = (id) =>
  `${+id.slice(6, 8)} ${MESES[+id.slice(4, 6) - 1]} ${id.slice(0, 4)} · ${id.slice(9, 11)}:${id.slice(11, 13)}`;
const QUIEN = { cli: "consola", sistema: "sistema" };

/**
 * Tarjeta de respaldos. El botón pide un respaldo DENTRO de TiDB y MongoDB; lo
 * ejecuta el worker en segundo plano y aquí se consulta el avance cada 3 s.
 * Si una base está caída, el respaldo de la otra se hace igual ("Parcial").
 */
function panelRespaldos(caja) {
  let timer = null;
  let activo = true;
  let esperando = false;

  const pintar = async () => {
    if (!activo) return;
    let r;
    try {
      r = await api("/respaldos");
    } catch (e) {
      caja.innerHTML = `<h2>Respaldos</h2>${vacio("No se pudo consultar el estado de los respaldos. " + (e.message || ""), "bi-exclamation-triangle")}`;
      return;
    }
    const ocupado = r.en_curso || r.solicitud;
    if (esperando && !ocupado && r.historial[0]) {
      const h = r.historial[0];
      const fallos = Object.entries(h.bases)
        .filter(([, b]) => b.estado !== "ok")
        .map(([k]) => (k === "tidb" ? "TiDB" : "MongoDB"));
      toast(
        h.estado === "ok"
          ? "Respaldo creado en TiDB y MongoDB."
          : h.estado === "parcial"
            ? `Respaldo parcial: ${fallos.join(" y ")} no estaba disponible. La otra base sí se respaldó.`
            : "No se pudo crear el respaldo. Revisa el estado de los servicios.",
        h.estado === "ok" ? "ok" : "aviso",
      );
      esperando = false;
    }
    const a = r.automatico;
    caja.innerHTML = `<h2>Respaldos</h2>
      <p class="sub mb-3">El botón crea una copia <b>dentro</b> de TiDB y de MongoDB. Se conservan las últimas ${r.copias_max}.</p>
      <button class="btn btn-primary w-100" id="btn-respaldo" ${ocupado ? "disabled" : ""}>
        ${ocupado ? '<span class="spinner-border spinner-border-sm"></span> Creando respaldo…' : '<i class="bi bi-database-check"></i> Crear respaldo ahora'}</button>
      <button class="btn btn-light w-100 mt-2" id="btn-sql" data-requiere="tidb"><i class="bi bi-filetype-sql"></i> Descargar copia .sql (TiDB)</button>
      <div class="small text-secundario mt-1">Archivo para guardar en tu computadora. Se genera al momento y no se queda en el servidor.</div>
      <div class="row g-2 mt-3 small">
        <div class="col-6"><div class="text-secundario">Copias en TiDB</div><b>${r.copias.errores.includes("tidb") ? "No disponible" : r.copias.tidb.length}</b>
          ${r.copias.tidb[0] ? `<div class="text-secundario">Última: ${fechaDeId(r.copias.tidb[0])}</div>` : ""}</div>
        <div class="col-6"><div class="text-secundario">Copias en MongoDB</div><b>${r.copias.errores.includes("mongo") ? "No disponible" : r.copias.mongo.length}</b>
          ${r.copias.mongo[0] ? `<div class="text-secundario">Última: ${fechaDeId(r.copias.mongo[0])}</div>` : ""}</div>
      </div>
      <hr>
      <div class="fw-semibold">Respaldo automático diario</div>
      <div class="small text-secundario mb-2">${a.proximo ? `Todos los días a las ${esc(a.hora)} en archivos del servidor · se guardan ${a.retencion_dias} días.` : "Desactivado (RESPALDO_AUTOMATICO=0)."}</div>
      <div class="row g-2 small">
        <div class="col-6"><div class="text-secundario">Último</div><b>${a.ultimo ? `${fechaHora(a.ultimo.inicio)} ${etqResp(a.ultimo.estado)}` : "Aún no se ejecuta"}</b></div>
        <div class="col-6"><div class="text-secundario">Próximo</div><b>${fechaHora(a.proximo)}</b></div>
        <div class="col-12"><div class="text-secundario">En el servidor</div><b>${a.archivos.length} respaldos · ${mb(a.archivos.reduce((x, f) => x + f.bytes, 0))}</b></div>
      </div>
      <hr>
      <div class="fw-semibold mb-2">Historial</div>
      ${
        r.historial.length
          ? `<table class="tabla small"><tbody>${r.historial
              .slice(0, 8)
              .map(
                (h) => `<tr>
        <td>${fechaHora(h.inicio)}<small>${TIPO_RESP[h.tipo] || esc(h.tipo)} · ${h.destino === "servicio" ? "en el servicio" : "archivos"} · ${esc(QUIEN[h.usuario] || h.usuario || "")}</small></td>
        <td class="text-end">${etqResp(h.estado)}${Object.entries(h.bases)
          .filter(([, b]) => b.estado !== "ok")
          .map(
            ([k, b]) =>
              `<small class="text-danger" title="${esc(b.error || "")}">${k === "tidb" ? "TiDB" : "MongoDB"}: falló</small>`,
          )
          .join("")}</td></tr>`,
              )
              .join("")}</tbody></table>`
          : vacio("Sin respaldos todavía.", "bi-database")
      }
      <div class="small text-secundario mt-2">Para restaurar una copia: <code>php spark respaldo:restaurar &lt;id&gt;</code> (ver docs/05).</div>`;

    caja.querySelector("#btn-respaldo").onclick = async (ev) => {
      ev.target.disabled = true;
      try {
        const s = await api("/respaldos", { metodo: "POST" });
        toast(s.mensaje);
        esperando = true;
      } catch (e) {
        avisarError(e);
      }
      pintar();
    };
    caja.querySelector("#btn-sql").onclick = async (ev) => {
      const b = ev.currentTarget;
      const html = b.innerHTML;
      b.disabled = true;
      b.innerHTML =
        '<span class="spinner-border spinner-border-sm"></span> Generando archivo…';
      try {
        const ahora = new Date()
          .toLocaleString("sv-SE", { timeZone: TZ })
          .replace(/[-: ]/g, "")
          .replace(/^(\d{8})(\d{6}).*/, "$1_$2");
        await descargar(
          "/respaldos/descargar.sql",
          `respaldo_tidb_${ahora}.sql`,
        );
        toast(
          "Copia .sql descargada. Guárdala en un lugar seguro: contiene todos los datos.",
        );
      } catch (e) {
        avisarError(e);
      } finally {
        b.disabled = false;
        b.innerHTML = html;
      }
    };
    clearTimeout(timer);
    if (ocupado || esperando) timer = setTimeout(pintar, 3000);
  };
  pintar();
  return () => {
    activo = false;
    clearTimeout(timer);
  };
}

// ------------------------------------------------------------------ auditoría
const ACCIONES = {
  asistencia_manual: "Asistencia manual",
  modificacion_asistencia: "Corrección de asistencia",
  vinculacion_nfc: "Vinculación de tarjeta",
  bloqueo_tarjeta: "Bloqueo de tarjeta",
  reemplazo_tarjeta: "Reemplazo de tarjeta",
  registro_facial: "Registro facial",
  alta_alumno: "Alta de alumno",
  actualizacion_alumno: "Edición de alumno",
  alta_profesor: "Alta de profesor",
  alta_usuario: "Alta de usuario",
  permisos_usuario: "Cambio de permisos",
  alta_horario: "Alta de horario",
  baja_horario: "Baja de horario",
  copia_horario: "Copia de horario",
  alta_sensor: "Alta de sensor",
  configuracion_sensor: "Configuración de sensor",
  configuracion_general: "Configuración general",
  exportacion: "Exportación de datos",
  inicio_sesion: "Inicio de sesión",
  cambio_contrasena: "Cambio de contraseña",
};
const nombreAccion = (a) =>
  ACCIONES[a] ||
  String(a || "")
    .replace(/_/g, " ")
    .replace(/^./, (c) => c.toUpperCase());

export async function auditoria({ cont, params }) {
  const f = {
    desde: params.desde || hoyISO().slice(0, 8) + "01",
    hasta: params.hasta || hoyISO(),
    accion: params.accion || "",
  };
  let registros;
  let aviso = "";
  try {
    ({ registros } = await api(
      "/auditoria?" +
        new URLSearchParams(Object.entries(f).filter(([, x]) => x)),
    ));
  } catch (e) {
    // 503 de MongoDB: la API manda lo pendiente del outbox en datos.registros.
    if (e.servicio !== "mongo" || !e.datos) throw e;
    registros = e.datos.registros || [];
    aviso = `<div class="alert alert-warning small"><i class="bi bi-exclamation-triangle"></i> ${esc(e.message)}</div>`;
  }
  const manuales = registros.filter(
    (r) =>
      r.accion === "asistencia_manual" ||
      r.accion === "modificacion_asistencia",
  ).length;
  cont.innerHTML = `
    <div class="encabezado"><div><h1>Auditoría de cambios</h1><p>Quién cambió qué, cuándo y por qué.</p></div></div>
    ${aviso}
    <form class="tarjeta mb-3 d-flex gap-2 align-items-end flex-wrap" id="f-aud">
      <div><label class="form-label">Desde</label><input class="form-control" type="date" name="desde" value="${f.desde}"></div>
      <div><label class="form-label">Hasta</label><input class="form-control" type="date" name="hasta" value="${f.hasta}"></div>
      <div><label class="form-label">Acción</label><select class="form-select" name="accion">${opciones(
        Object.entries(ACCIONES).map(([k, t]) => ({ k, t })),
        f.accion,
        "k",
        "t",
        "Todas",
      )}</select></div>
      <button class="btn btn-light" type="submit">Aplicar</button></form>
    <div class="row g-3 mb-3">
      <div class="col-md-4">${kpi("Cambios registrados", registros.length, "En el periodo", "bi-journal-check")}</div>
      <div class="col-md-4">${kpi("Asistencias manuales", dos(manuales), "Altas y correcciones con motivo", "bi-pencil-square", "ic-ambar")}</div>
      <div class="col-md-4">${kpi("Pendientes de sincronizar", dos(registros.filter((r) => r.pendiente_sincronizar).length), "Se enviarán al restablecerse MongoDB", "bi-hourglass-split", "ic-rojo")}</div>
    </div>
    <div class="tarjeta"><div class="tabla-scroll"><table class="tabla">
      <thead><tr><th>Fecha y hora</th><th>Usuario</th><th>Acción</th><th>Detalle</th><th>Motivo</th><th></th></tr></thead><tbody>
      ${
        registros
          .map(
            (
              r,
              i,
            ) => `<tr><td class="text-nowrap">${fechaCorta(r.marca_tiempo)} · ${hora(r.marca_tiempo)}</td><td>${esc(r.usuario_nombre || "sistema")}</td>
        <td>${esc(nombreAccion(r.accion))}${r.pendiente_sincronizar ? '<br><span class="etq etq-warn">Pendiente de sincronizar</span>' : ""}</td>
        <td>${esc(r.detalle || r.entidad_afectada || "—")}</td><td>${esc(r.motivo || "—")}</td>
        <td>${r.valor_anterior || r.valor_nuevo ? `<button class="btn-link-app" data-ver="${i}">Ver cambio</button>` : ""}</td></tr>`,
          )
          .join("") ||
        `<tr><td colspan="6">${vacio("Sin cambios en el periodo.")}</td></tr>`
      }
      </tbody></table></div><div class="small text-secundario mt-2">Se muestran los 300 cambios más recientes del filtro.</div></div>`;

  cont.querySelector("#f-aud").onsubmit = (e) => {
    e.preventDefault();
    location.hash =
      "#/auditoria?" +
      new URLSearchParams([...new FormData(e.target)].filter(([, x]) => x));
  };
  const json = (x) => esc(x ? JSON.stringify(x, null, 2) : "—");
  cont.querySelectorAll("[data-ver]").forEach(
    (b) =>
      (b.onclick = () => {
        const r = registros[b.dataset.ver];
        modal(
          `<div class="modal-header"><div><h5 class="modal-title">${esc(nombreAccion(r.accion))}</h5><div class="small text-secundario">${esc(r.usuario_nombre || "sistema")} · ${fechaCorta(r.marca_tiempo)} · ${hora(r.marca_tiempo)}</div></div></div>
      <div class="modal-body"><div class="row g-3"><div class="col-md-6"><div class="small fw-semibold mb-1">Antes</div><pre class="bg-light p-2 rounded small mono mb-0">${json(r.valor_anterior)}</pre></div>
        <div class="col-md-6"><div class="small fw-semibold mb-1">Después</div><pre class="bg-light p-2 rounded small mono mb-0">${json(r.valor_nuevo)}</pre></div></div>
        ${r.motivo ? `<p class="small mt-3 mb-0"><b>Motivo:</b> ${esc(r.motivo)}</p>` : ""}</div>
      <div class="modal-footer"><button class="btn btn-primary" data-bs-dismiss="modal">Cerrar</button></div>`,
          { grande: true },
        );
      }),
  );
}

// ------------------------------------------------------------------ avisos (campana)
const TIPO_ALERTA = {
  suplantacion: ["etq-error", "Posible suplantación"],
  tarjeta_bloqueada: ["etq-error", "Tarjeta bloqueada"],
  tarjeta_no_asignada: ["etq-warn", "Tarjeta sin asignar"],
  registro_matricula: ["etq-warn", "Registro con matrícula"],
};

export async function panelAvisos() {
  const puedeAtender = ["administrador", "prefecto"].includes(
    sesion.usuario?.rol,
  );
  const c =
    modal(`<div class="modal-header"><div><h5 class="modal-title">Avisos</h5><div class="small text-secundario">Alertas de seguridad pendientes de atender.</div></div>
      <button class="btn-close" data-bs-dismiss="modal"></button></div><div class="modal-body" id="avisos-lista"><div class="vacio"><div class="spinner-border spinner-border-sm"></div></div></div>`);
  const caja = c.querySelector("#avisos-lista");
  const pintar = async () => {
    let alertas;
    try {
      alertas = await api("/alertas");
    } catch (e) {
      caja.innerHTML = vacio(
        e.servicio === "mongo"
          ? "Los avisos no están disponibles mientras se restablece el registro de seguimiento."
          : e.message,
        "bi-bell-slash",
      );
      return;
    }
    const n = document.getElementById("avisos-num");
    if (n) {
      n.textContent = alertas.length;
      n.classList.toggle("d-none", !alertas.length);
    }
    caja.innerHTML =
      alertas
        .map((a) => {
          const [cl, t] = TIPO_ALERTA[a.tipo] || ["etq-neutro", a.tipo];
          return `<div class="d-flex justify-content-between gap-3 border-bottom py-2"><div><span class="etq ${cl}">${esc(t)}</span>
        <div class="small mt-1">${esc(a.mensaje)}</div><div class="small text-secundario">${fechaCorta(a.marca_tiempo)} · ${hora(a.marca_tiempo)}</div></div>
        ${puedeAtender ? `<button class="btn btn-sm btn-light align-self-center" data-atender="${esc(a.id)}">Atendida</button>` : ""}</div>`;
        })
        .join("") || vacio("No hay avisos pendientes.", "bi-bell");
    caja.querySelectorAll("[data-atender]").forEach(
      (b) =>
        (b.onclick = async () => {
          b.disabled = true;
          try {
            await api(`/alertas/${b.dataset.atender}/atender`, {
              metodo: "POST",
            });
            pintar();
          } catch (e) {
            b.disabled = false;
            avisarError(e);
          }
        }),
    );
  };
  pintar();
}
