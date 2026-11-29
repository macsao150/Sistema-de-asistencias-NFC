/**
 * Arranque de la aplicación: sesión, menú lateral por rol y enrutador por hash.
 *
 * Rutas: #/resumen, #/en-vivo, #/alumnos, #/alumnos/nuevo, #/alumnos/12, ...
 * Cada vista vive en js/vistas/<archivo>.js y exporta render(ctx), que puede
 * devolver una función de limpieza (por ejemplo, para dejar de escuchar el WebSocket).
 */
import { api, sesion } from "./api.js";
import { estado } from "./estado.js";
import { tiempoReal } from "./realtime.js";
import {
  esc,
  fechaLarga,
  montar,
  modal,
  cerrarModal,
  alEnviar,
  toast,
} from "./ui.js";

const R = { A: "administrador", P: "prefecto", D: "directivo", T: "profesor" };
const TODOS = Object.values(R);

/** ruta -> [módulo, función, título, roles] */
const RUTAS = {
  resumen: ["resumen", "render", "Resumen", [R.A, R.P, R.D]],
  "en-vivo": ["envivo", "render", "Asistencia en vivo", TODOS],
  alumnos: ["alumnos", "lista", "Alumnos", [R.A, R.P]],
  "alumnos/nuevo": ["alumnos", "nuevo", "Nuevo alumno", [R.A, R.P]],
  "alumnos/:id": [
    "alumnos",
    "expediente",
    "Expediente del alumno",
    [R.A, R.P, R.D, R.T],
  ],
  profesores: ["profesores", "lista", "Profesores", [R.A]],
  "profesores/nuevo": ["profesores", "nuevo", "Nuevo profesor", [R.A]],
  grupos: ["catalogos", "grupos", "Grupos y salones", [R.A]],
  materias: ["catalogos", "materias", "Materias", [R.A]],
  tarjetas: ["tarjetas", "lista", "Tarjetas NFC", [R.A, R.P, R.D]],
  "tarjetas/vincular": [
    "tarjetas",
    "vincular",
    "Vincular tarjeta NFC",
    [R.A, R.P],
  ],
  sensores: ["sensores", "lista", "Sensores", [R.A, R.P, R.D]],
  "sensores/:id": ["sensores", "configurar", "Configurar sensor", [R.A]],
  horarios: ["horarios", "semana", "Horarios", [R.A, R.P, R.D]],
  "horarios/editar": ["horarios", "editar", "Editar horario", [R.A]],
  reportes: ["reportes", "lista", "Reportes de asistencia", TODOS],
  "reportes/detalle": ["reportes", "detalle", "Detalle del reporte", TODOS],
  "registro-manual": ["manual", "render", "Registro manual", [R.A, R.P, R.T]],
  historial: ["historial", "render", "Historial del docente", [R.T, R.A]],
  usuarios: ["admin", "usuarios", "Usuarios y permisos", [R.A]],
  configuracion: ["admin", "configuracion", "Configuración general", [R.A]],
  auditoria: ["admin", "auditoria", "Auditoría de cambios", [R.A, R.D]],
  ayuda: ["ayuda", "render", "Centro de ayuda", TODOS],
};

const MENU = [
  ["resumen", "bi-grid", "Resumen"],
  ["en-vivo", "bi-check2-circle", "Asistencia en vivo"],
  ["alumnos", "bi-people", "Alumnos"],
  ["profesores", "bi-person-badge", "Profesores"],
  ["tarjetas", "bi-credit-card-2-front", "Tarjetas NFC"],
  ["sensores", "bi-broadcast", "Sensores"],
  ["horarios", "bi-calendar3", "Horarios"],
  ["historial", "bi-clock-history", "Mis clases"],
  ["reportes", "bi-bar-chart", "Reportes"],
  ["auditoria", "bi-journal-check", "Auditoría"],
  ["usuarios", "bi-person-gear", "Usuarios y permisos"],
];
const MENU_PIE = [
  ["configuracion", "bi-sliders", "Configuración"],
  ["ayuda", "bi-question-circle", "Centro de ayuda"],
];
const NOMBRE_ROL = {
  administrador: "Administración",
  prefecto: "Prefectura",
  directivo: "Dirección",
  profesor: "Docente",
};

let limpiarVista = null;

function resolver(hash) {
  const [ruta, query = ""] = hash.replace(/^#\/?/, "").split("?");
  const params = Object.fromEntries(new URLSearchParams(query));
  if (RUTAS[ruta]) return { clave: ruta, params };
  const partes = ruta.split("/");
  for (const clave of Object.keys(RUTAS)) {
    const p = clave.split("/");
    if (
      p.length === partes.length &&
      p.every((x, i) => x.startsWith(":") || x === partes[i])
    ) {
      p.forEach((x, i) => {
        if (x.startsWith(":")) params[x.slice(1)] = partes[i];
      });
      return { clave, params };
    }
  }
  return null;
}

function rutaInicial(rol) {
  return rol === "profesor" ? "en-vivo" : "resumen";
}

export function navegar(ruta) {
  location.hash = "#/" + ruta;
}

// ------------------------------------------------------------------ menú lateral
// En computadora el botón ☰ contrae el menú a solo íconos (y se recuerda la
// preferencia en este navegador); en celular lo abre y cierra encima del contenido.
const CLAVE_MENU = "asistencias.menu-colapsado";
function menuColapsado() {
  try {
    return localStorage.getItem(CLAVE_MENU) === "1";
  } catch {
    return false;
  }
}
function alternarMenu() {
  if (window.matchMedia("(max-width: 991px)").matches) {
    document.getElementById("sidebar").classList.toggle("abierta");
    return;
  }
  const app = document.getElementById("app");
  const colapsado = app.classList.toggle("menu-colapsado");
  try {
    localStorage.setItem(CLAVE_MENU, colapsado ? "1" : "0");
  } catch {
    /* modo privado */
  }
}

// En celular, tocar fuera del menú abierto lo cierra.
document.addEventListener("click", (e) => {
  const sb = document.getElementById("sidebar");
  if (
    sb?.classList.contains("abierta") &&
    !sb.contains(e.target) &&
    !e.target.closest("#btn-menu")
  )
    sb.classList.remove("abierta");
});

// ------------------------------------------------------------------ layout
function pintarLayout(u) {
  const item = ([r, i, t]) => {
    if (!RUTAS[r][3].includes(u.rol)) return "";
    const texto =
      t === "Asistencia en vivo" && u.rol === "profesor"
        ? "Mi clase en vivo"
        : t;
    return `<a href="#/${r}" data-ruta="${r}" title="${texto}"><i class="bi ${i}"></i><span>${texto}</span></a>`;
  };
  document.getElementById("raiz").innerHTML = `
    <div class="app ${menuColapsado() ? "menu-colapsado" : ""}" id="app">
      <aside class="sidebar" id="sidebar">
        <div class="marca"><img src="img/logo.svg" alt="" class="marca-logo"><div><div class="nombre">asistencias</div><div class="sub">CONTROL ESCOLAR · NFC</div></div></div>
        <div class="nav-titulo">Principal</div>
        <nav class="nav-app">${MENU.map(item).join("")}</nav>
        <div class="pie">
          <div class="nav-titulo">Sistema</div>
          <nav class="nav-app">${MENU_PIE.map(item).join("")}</nav>
          <div class="tarjeta-periodo"><div class="fw-medium">${u.rol === "profesor" ? "Panel docente" : "Panel de administración"}</div>
            <div class="text-secundario small" id="periodo-nombre">Periodo actual</div></div>
        </div>
      </aside>
      <div class="principal">
        <header class="topbar">
          <button class="btn btn-light btn-menu" id="btn-menu" aria-label="Abrir o cerrar el menú" title="Abrir o cerrar el menú"><i class="bi bi-list"></i></button>
          <div class="migas flex-grow-1">Control escolar <i class="bi bi-chevron-right mx-2 small"></i> <b id="migas-actual"></b></div>
          <div class="d-flex align-items-center gap-2 text-secundario fecha-hoy"><i class="bi bi-calendar3"></i> ${esc(fechaLarga())}</div>
          <button class="btn btn-link text-secundario position-relative" id="btn-avisos" title="Notificaciones" data-requiere-ocultar="mongo">
            <i class="bi bi-bell fs-5"></i><span class="position-absolute top-0 start-100 translate-middle badge rounded-pill bg-danger d-none" id="avisos-num"></span>
          </button>
          <div class="dropdown">
            <button class="btn btn-link text-decoration-none text-dark d-flex align-items-center gap-2" data-bs-toggle="dropdown">
              <span class="avatar" aria-hidden="true">${esc((u.nombre || "?").trim().charAt(0).toUpperCase())}</span><span class="usuario"><b>${esc(u.nombre)}</b><small>${esc(NOMBRE_ROL[u.rol] || u.rol)}</small></span><i class="bi bi-chevron-down small"></i>
            </button>
            <ul class="dropdown-menu dropdown-menu-end">
              <li><span class="dropdown-item-text small text-secundario">${esc(u.correo || "")}</span></li>
              <li><button class="dropdown-item" id="btn-contrasena" data-requiere="tidb"><i class="bi bi-key"></i> Cambiar contraseña</button></li>
              <li><a class="dropdown-item" href="#/ayuda">Centro de ayuda</a></li>
              <li><hr class="dropdown-divider"></li>
              <li><button class="dropdown-item" id="btn-salir"><i class="bi bi-box-arrow-right"></i> Cerrar sesión</button></li>
            </ul>
          </div>
        </header>
        <div class="banners" id="banners"></div>
        <main class="contenido" id="vista"></main>
        <footer class="pie-pagina">
          <span><i class="bi bi-arrow-repeat"></i> <span id="pie-sync">Las lecturas NFC se actualizan automáticamente.</span></span>
          <span>Acceso: administradores y docentes autorizados</span>
        </footer>
      </div>
    </div>`;
  document.getElementById("btn-salir").onclick = salir;
  document.getElementById("btn-contrasena").onclick = cambiarContrasena;
  document.getElementById("btn-menu").onclick = alternarMenu;
  document.getElementById("btn-avisos").onclick = () =>
    import("./vistas/admin.js").then((m) => m.panelAvisos());
  estado.pintar();
  cargarAvisos();
  api("/catalogos/periodos")
    .then((ps) => {
      const p = ps.find((x) => Number(x.activo) === 1);
      if (p) document.getElementById("periodo-nombre").textContent = p.nombre;
    })
    .catch(() => {});
}

async function cargarAvisos() {
  const u = sesion.usuario;
  if (!u || u.rol === "profesor") {
    document.getElementById("btn-avisos")?.classList.add("d-none");
    return;
  }
  try {
    const alertas = await api("/alertas");
    const n = document.getElementById("avisos-num");
    if (n) {
      n.textContent = alertas.length;
      n.classList.toggle("d-none", !alertas.length);
    }
  } catch {
    /* MongoDB caído: el botón ya se oculta por el gestor de estado */
  }
}

function cambiarContrasena() {
  const c =
    modal(`<form id="f-pass" novalidate><div class="modal-header"><div><h5 class="modal-title">Cambiar contraseña</h5>
      <div class="small text-secundario">Usa al menos 12 caracteres.</div></div></div>
    <div class="modal-body"><div class="mb-3"><label class="form-label">Contraseña actual *</label><input class="form-control" type="password" name="actual" autocomplete="current-password" required></div>
      <div><label class="form-label">Nueva contraseña *</label><input class="form-control" type="password" name="nueva" autocomplete="new-password" minlength="12" required></div></div>
    <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancelar</button><button class="btn btn-primary" type="submit" data-requiere="tidb">Guardar</button></div></form>`);
  alEnviar(c.querySelector("#f-pass"), async (d) => {
    const r = await api("/auth/cambiar-contrasena", {
      metodo: "POST",
      datos: d,
    });
    cerrarModal();
    toast(r?.mensaje || "Contraseña actualizada.");
  });
}

function salir() {
  sesion.cerrar();
  tiempoReal.desconectar();
  location.hash = "#/login";
  arrancar();
}

// ------------------------------------------------------------------ enrutador
async function enrutar() {
  const u = sesion.usuario;
  const hash = location.hash || "";
  if (!u) {
    const vista = hash.startsWith("#/recuperar") ? "recuperar" : "login";
    const m = await import("./vistas/login.js");
    return m[vista]({ alEntrar: arrancar });
  }
  if (!document.getElementById("vista")) pintarLayout(u);

  const r = resolver(hash);
  if (!r || !RUTAS[r.clave][3].includes(u.rol))
    return navegar(rutaInicial(u.rol));

  const [modulo, fn, titulo] = RUTAS[r.clave];
  document.getElementById("migas-actual").textContent =
    titulo === "Asistencia en vivo" && u.rol === "profesor"
      ? "Mi clase en vivo"
      : titulo;
  document.title = `${titulo} · Asistencias`;
  document
    .querySelectorAll(".nav-app a")
    .forEach((a) =>
      a.classList.toggle(
        "activo",
        r.clave === a.dataset.ruta || r.clave.startsWith(a.dataset.ruta + "/"),
      ),
    );
  document.getElementById("sidebar").classList.remove("abierta");

  if (typeof limpiarVista === "function") {
    try {
      limpiarVista();
    } catch {
      /* */
    }
  }
  limpiarVista = null;
  // Cada navegación dibuja en un contenedor nuevo: si una vista anterior termina
  // de cargar tarde, escribe en un nodo desconectado y no pisa la vista actual.
  const cont = document.createElement("div");
  cont.innerHTML =
    '<div class="vacio"><div class="spinner-border text-secondary"></div></div>';
  document.getElementById("vista").replaceChildren(cont);
  const dibujar = () =>
    montar(
      cont,
      async () => {
        const m = await import(`./vistas/${modulo}.js`);
        limpiarVista = await m[fn]({
          cont,
          params: r.params,
          usuario: u,
          navegar,
        });
      },
      dibujar,
    );
  await dibujar();
  animarEntrada(cont);
  window.scrollTo(0, 0);
}

/**
 * Transición al cambiar de módulo: la vista recién dibujada entra con un
 * deslizamiento suave y sus tarjetas aparecen en cascada. La clase se quita
 * al terminar, para que las actualizaciones en vivo no repitan la animación.
 */
function animarEntrada(cont) {
  if (!cont.isConnected) return;
  cont.classList.add("vista-entrando");
  setTimeout(() => cont.classList.remove("vista-entrando"), 900);
}

function arrancar() {
  document.getElementById("raiz").innerHTML = "";
  if (sesion.usuario) tiempoReal.conectar();
  enrutar();
}

// Errores no capturados: nunca dejar la pantalla en blanco.
window.addEventListener("error", (e) =>
  console.error("[app]", e.error || e.message),
);
window.addEventListener("unhandledrejection", (e) => {
  console.error("[app]", e.reason);
  import("./ui.js").then(({ avisarError }) => avisarError(e.reason));
});
window.addEventListener("sesion-expirada", () => {
  tiempoReal.desconectar();
  arrancar();
});
window.addEventListener("hashchange", enrutar);
window.addEventListener("tiempo-real", (e) => {
  const el = document.getElementById("pie-sync");
  if (el)
    el.textContent = e.detail.conectado
      ? `Sincronizado a las ${new Date().toLocaleTimeString("es-MX", { hour: "2-digit", minute: "2-digit", hour12: false, timeZone: "America/Mexico_City" })} · Las lecturas NFC se actualizan automáticamente.`
      : "Actualización en vivo pausada: consultando cada 10 s.";
});
tiempoReal.escuchar("global", (m) => {
  if (m.tipo === "alerta") cargarAvisos();
});

estado.iniciar();
arrancar();

// Al recuperarse los servicios, vuelve a dibujar la vista solo si había quedado
// en el recuadro de error (no se pisa un formulario que el usuario esté llenando).
let saludPrevia = { ...estado.s };
estado.addEventListener("cambio", (e) => {
  const s = e.detail;
  const volvio = ["tidb", "backend", "mongo"].some(
    (k) => saludPrevia[k] === "caido" && s[k] === "ok",
  );
  saludPrevia = { ...s };
  if (volvio && document.querySelector("#vista .error-vista")) enrutar();
});
