/**
 * Simulador de la pantalla de la estación (solo pruebas en vivo).
 *
 * - Se identifica como estación con su ID y llave (las mismas del lector real).
 * - Cada 1.5 s pregunta al servidor el último resultado de esa estación y se lo
 *   muestra al alumno a pantalla completa (verde, ámbar, azul o rojo).
 * - Rostro: si la estación corre con ROSTRO_EN_SIMULADOR=1, al leer la tarjeta
 *   deja una "lectura pendiente". Esta pantalla la toma (cada 1 s), pide al alumno
 *   que mire a la cámara, toma la foto con la cámara del navegador y envía el
 *   evento con la foto. Sin cámara, lo envía solo con la tarjeta.
 * - Si falla la tarjeta o el rostro, el alumno puede registrarse con su matrícula.
 *   El servidor lo guarda con evidencia "matricula" y genera una alerta para revisión.
 */
const CLAVE = "asistencias.simulador";
const MOSTRAR_MS = 7000; // tiempo que se ve cada resultado
const SONDEO_MS = 1500; // consulta del último resultado
const RECIENTE_S = 20; // un resultado más viejo que esto ya no se muestra
const PENDIENTE_MS = 1000; // consulta de lecturas que esperan la foto
const CUENTA_ROSTRO = 3; // segundos de cuenta regresiva antes de la foto

const $ = (id) => document.getElementById(id);
const esc = (s) =>
  String(s ?? "").replace(
    /[&<>"']/g,
    (c) =>
      ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" })[
        c
      ],
  );

let cfg = leerConfig();
let zona = "America/Mazatlan";
let estacion = null; // respuesta de /estacion/config
let vistos = new Set(); // evento_id ya mostrados
let base = true; // el primer sondeo solo marca lo que ya existía
let temporizador = null;
let sondeando = false;
let ocupado = false; // tomando una foto o enviando: no interrumpir la pantalla
let camara = null; // MediaStream de la cámara del navegador
let camaraError = "";

// ------------------------------------------------------------------ configuración
function leerConfig() {
  try {
    return JSON.parse(localStorage.getItem(CLAVE)) || {};
  } catch {
    return {};
  }
}
function guardarConfig(c) {
  cfg = c;
  try {
    localStorage.setItem(CLAVE, JSON.stringify(c));
  } catch {
    /* modo privado: dura esta sesión */
  }
}
const apiBase = () => (cfg.api || "/api").replace(/\/+$/, "");

class ErrorEstacion extends Error {
  constructor(mensaje, status = 0, cuerpo = null) {
    super(mensaje);
    this.status = status;
    this.cuerpo = cuerpo;
  }
}

async function llamar(ruta, { metodo = "GET", datos } = {}) {
  const ctrl = new AbortController();
  const t = setTimeout(() => ctrl.abort(), 70000); // el plan gratis de Render tarda ~1 min en despertar
  let resp;
  try {
    resp = await fetch(apiBase() + ruta, {
      method: metodo,
      headers: {
        "X-Station-Id": cfg.id || "",
        "X-Station-Key": cfg.llave || "",
        ...(datos ? { "Content-Type": "application/json" } : {}),
      },
      body: datos ? JSON.stringify(datos) : undefined,
      cache: "no-store",
      signal: ctrl.signal,
    });
  } catch {
    throw new ErrorEstacion("Sin conexión con el servidor.");
  } finally {
    clearTimeout(t);
  }
  let cuerpo = null;
  try {
    cuerpo = await resp.json();
  } catch {
    /* sin cuerpo JSON */
  }
  if (!resp.ok && resp.status !== 202) {
    const msg =
      resp.status === 401
        ? "Estación no autorizada. Revisa el ID y la llave."
        : resp.status === 503
          ? "El sistema no está disponible en este momento."
          : cuerpo?.mensaje || `Error ${resp.status}`;
    throw new ErrorEstacion(msg, resp.status, cuerpo);
  }
  return { status: resp.status, cuerpo };
}

const usarCamara = () => cfg.camara !== false; // activada por omisión

// ------------------------------------------------------------------ cámara
async function iniciarCamara() {
  const estado = $("camara-estado");
  if (!usarCamara()) {
    apagarCamara();
    camaraError = "";
    estado.className = "camara-estado";
    estado.textContent = "Cámara desactivada: se registra solo con la tarjeta.";
    return;
  }
  if (camara) return;
  if (!navigator.mediaDevices?.getUserMedia) {
    camaraError = window.isSecureContext
      ? "Este navegador no permite usar la cámara."
      : "La cámara solo funciona abriendo el simulador en localhost o con https.";
  } else {
    try {
      camara = await navigator.mediaDevices.getUserMedia({
        video: {
          width: { ideal: 1280 },
          height: { ideal: 720 },
          facingMode: "user",
        },
        audio: false,
      });
      $("video").srcObject = camara;
      camaraError = "";
    } catch (e) {
      camaraError =
        e?.name === "NotAllowedError"
          ? "Permite el uso de la cámara en el navegador (icono junto a la dirección)."
          : e?.name === "NotFoundError"
            ? "No se encontró ninguna cámara en esta computadora."
            : "No se pudo abrir la cámara (¿la está usando otro programa?).";
    }
  }
  estado.className = `camara-estado${camaraError ? " mal" : ""}`;
  estado.innerHTML = camaraError
    ? `<i class="bi bi-camera-video-off"></i> ${esc(camaraError)} Se registrará solo con la tarjeta.`
    : '<i class="bi bi-camera-video"></i> Cámara lista para verificar tu rostro.';
}

function apagarCamara() {
  camara?.getTracks().forEach((t) => t.stop());
  camara = null;
  $("video").srcObject = null;
}

/** Foto JPEG (base64 sin prefijo) del cuadro actual del video, o null. */
function tomarFoto() {
  const v = $("video");
  if (!camara || !v.videoWidth) return null;
  const ancho = Math.min(960, v.videoWidth);
  const lienzo = document.createElement("canvas");
  lienzo.width = ancho;
  lienzo.height = Math.round(v.videoHeight * (ancho / v.videoWidth));
  lienzo.getContext("2d").drawImage(v, 0, 0, lienzo.width, lienzo.height);
  return lienzo.toDataURL("image/jpeg", 0.9).split(",")[1] || null;
}

const espera = (ms) => new Promise((r) => setTimeout(r, ms));

/** Pide al alumno que mire a la cámara, toma la foto y envía el evento de la tarjeta. */
async function verificarRostro(lectura) {
  ocupado = true;
  try {
    await iniciarCamara();
    let fotos = [];
    if (camara) {
      clearTimeout(temporizador);
      $("espera").classList.add("oculto");
      $("resultado").classList.add("oculto");
      $("rostro").classList.remove("oculto");
      $("rostro-titulo").textContent = "Mira a la cámara";
      $("rostro-sub").textContent =
        "Tarjeta leída. Coloca tu cara dentro del óvalo.";
      $("video")
        .play()
        .catch(() => {});
      for (let n = CUENTA_ROSTRO; n > 0; n--) {
        $("cuenta-rostro").textContent = n;
        await espera(1000);
      }
      $("cuenta-rostro").textContent = "";
      // 3 cuadros seguidos: el servidor usa el que mejor reconozca.
      fotos = [];
      for (let i = 0; i < 3; i++) {
        const f = tomarFoto();
        if (f) fotos.push(f);
        if (i < 2) await espera(250);
      }
      const marco = $("video").parentElement;
      marco.classList.remove("flash");
      void marco.offsetWidth;
      marco.classList.add("flash");
      $("rostro-titulo").textContent = "Verificando…";
      $("rostro-sub").textContent = "Comparando tu rostro con tu registro.";
    }
    await enviarEvento({
      identificador_unico: lectura.identificador_unico,
      uid: lectura.uid,
      marca_tiempo: lectura.marca_tiempo,
      ...(lectura.sensor_id ? { sensor_id: lectura.sensor_id } : {}),
      ...(fotos.length
        ? { imagen_base64: fotos[0], imagenes_base64: fotos }
        : {}),
    });
  } finally {
    $("rostro").classList.add("oculto");
    ocupado = false;
  }
}

async function buscarPendiente() {
  if (ocupado || !estacion) return;
  ocupado = true;
  let lectura = null;
  try {
    const { cuerpo } = await llamar("/estacion/lectura-pendiente");
    if (cuerpo?.pendiente && cuerpo.hace_segundos <= RECIENTE_S)
      lectura = cuerpo;
  } catch {
    /* el sondeo de resultados ya muestra el estado de la conexión */
  }
  ocupado = false;
  if (lectura) await verificarRostro(lectura);
}

// ------------------------------------------------------------------ barra superior
function conexion(tipo, texto) {
  $("conexion").className = `conexion ${tipo}`;
  $("conexion-texto").textContent = texto;
}

function horaZona(conSegundos = false) {
  return new Date().toLocaleTimeString("en-GB", {
    hour: "2-digit",
    minute: "2-digit",
    ...(conSegundos ? { second: "2-digit" } : {}),
    hour12: false,
    timeZone: zona,
  });
}

function tic() {
  $("reloj").textContent = horaZona();
  pintarClase();
}

function pintarClase() {
  const el = $("clase-actual");
  if (!estacion) {
    el.textContent = cfg.id
      ? "Conectando con el sistema…"
      : "Configura la estación con el botón de engrane.";
    return;
  }
  const ahora = horaZona(true);
  const clases = estacion.clases_hoy || [];
  const actual = clases.find(
    (c) => c.hora_inicio <= ahora && ahora < c.hora_fin,
  );
  const siguiente = clases.find((c) => c.hora_inicio > ahora);
  const hm = (h) => String(h).slice(0, 5);
  el.innerHTML = actual
    ? `Clase actual: <b>${esc(actual.materia)}</b> · ${esc(actual.grupo)} · ${hm(actual.hora_inicio)}–${hm(actual.hora_fin)}`
    : siguiente
      ? `Sin clase en este momento. Siguiente: <b>${esc(siguiente.materia)}</b> · ${esc(siguiente.grupo)} a las ${hm(siguiente.hora_inicio)}`
      : "No hay más clases hoy en este salón.";
}

async function conectar() {
  if (!cfg.id || !cfg.llave) {
    conexion("", "Sin configurar");
    $("titulo-estacion").textContent = "Estación sin configurar";
    pintarClase();
    abrir("capa-config");
    return false;
  }
  conexion("espera", "Conectando…");
  try {
    const h = await fetch(apiBase() + "/health", { cache: "no-store" })
      .then((r) => r.json())
      .catch(() => null);
    if (h?.zona_horaria) zona = h.zona_horaria;
    const { cuerpo } = await llamar("/estacion/config");
    estacion = cuerpo;
    $("titulo-estacion").textContent = `${cfg.id} · ${cuerpo.salon || ""}`;
    $("sub-estacion").textContent =
      cuerpo.tipo === "registro"
        ? "Esta estación es de registro de tarjetas: no toma asistencia"
        : "Simulador de pantalla para pruebas";
    conexion("ok", "En línea");
    tic();
    return true;
  } catch (e) {
    estacion = null;
    conexion("mal", e.status === 401 ? "No autorizada" : "Sin conexión");
    $("titulo-estacion").textContent = cfg.id;
    $("clase-actual").textContent = e.message;
    if (e.status === 401) abrir("capa-config", e.message);
    return false;
  }
}

// ------------------------------------------------------------------ resultados
const VISTAS = {
  valida: ["valida", "bi-check-lg", "Asistencia registrada"],
  retardo: ["retardo", "bi-clock-history", "Asistencia con retardo"],
  duplicado: ["duplicado", "bi-info-lg", "Ya estabas registrado"],
  reintentar: ["reintentar", "bi-arrow-repeat", "Vuelve a intentarlo"],
  rechazada: ["rechazada", "bi-x-lg", "Asistencia no registrada"],
  pendiente_consolidar: ["pendiente", "bi-cloud-arrow-up", "Lectura recibida"],
};
// Cuándo ofrecer la matrícula de inmediato (falló la tarjeta o el rostro).
const OFRECER_MATRICULA = [
  "tarjeta_no_asignada",
  "tarjeta_bloqueada",
  "rostro_no_coincide",
  "rostro_no_concluyente",
];

function mostrar(r, { porMatricula = false } = {}) {
  if (!r) return;
  if (r.evento_id) vistos.add(r.evento_id);
  $("rostro").classList.add("oculto");
  const [clase, icono, titulo] = VISTAS[r.resultado] || VISTAS.rechazada;
  const caja = $("resultado");
  caja.className = `resultado ${clase}`;
  $("res-icono").className = `bi ${icono}`;
  $("res-titulo").textContent = titulo;
  $("res-alumno").textContent = r.alumno
    ? `${r.alumno.nombre} · ${r.alumno.matricula}`
    : "";
  // Si el mensaje del servidor repite el título, se muestra uno más útil para el alumno.
  const repetido = (r.mensaje || "").replace(/\.$/, "") === titulo;
  $("res-mensaje").textContent =
    r.resultado === "valida" && repetido
      ? "Llegaste a tiempo. ¡Buena clase!"
      : r.resultado === "retardo"
        ? "Llegaste después de la tolerancia de la clase."
        : r.mensaje || "";
  const detalle = [];
  detalle.push(horaZona());
  const registrada = ["valida", "retardo"].includes(r.resultado);
  if ((porMatricula || r.por_matricula) && registrada)
    detalle.push("Registrada con matrícula: quedará en revisión");
  else if (r.facial === "coincide") detalle.push("Rostro verificado");
  if (r.similitud != null && r.umbral != null)
    detalle.push(
      `Similitud ${Math.round(r.similitud * 100)}% (mínimo ${Math.round(r.umbral * 100)}%)`,
    );
  else if (r.facial === "sin_captura" && registrada)
    detalle.push(
      "Solo tarjeta (sin foto): queda pendiente de verificar el rostro",
    );
  else if (r.facial === "sin_registro_facial" && registrada)
    detalle.push(
      "No tienes foto registrada: tu docente revisará este registro",
    );
  else if (r.facial === "servicio_no_disponible")
    detalle.push("Reconocimiento facial no disponible: queda pendiente");
  $("res-detalle").textContent = detalle.join(" · ");
  const ofrecer =
    !porMatricula &&
    (r.resultado === "reintentar" ||
      OFRECER_MATRICULA.includes(r.motivo_rechazo));
  $("res-matricula").classList.toggle("oculto", !ofrecer);

  $("espera").classList.add("oculto");
  caja.classList.remove("oculto");
  // Reinicia la animación de la barra de cuenta regresiva.
  const barra = $("cuenta-barra");
  barra.style.transition = "none";
  barra.style.transform = "scaleX(1)";
  void barra.offsetWidth;
  const ms = ofrecer ? MOSTRAR_MS + 5000 : MOSTRAR_MS;
  barra.style.transition = `transform ${ms}ms linear`;
  barra.style.transform = "scaleX(0)";
  clearTimeout(temporizador);
  temporizador = setTimeout(volverAEspera, ms);
}

function mostrarError(mensaje) {
  mostrar({
    resultado: "rechazada",
    mensaje: `${mensaje} Avisa a tu docente para que registre tu asistencia.`,
  });
}

function volverAEspera() {
  clearTimeout(temporizador);
  $("resultado").classList.add("oculto");
  $("espera").classList.remove("oculto");
}

async function sondear() {
  if (sondeando || ocupado || !estacion) return;
  sondeando = true;
  try {
    const { cuerpo: r } = await llamar("/estacion/ultimo-resultado");
    conexion("ok", "En línea");
    if (r && !r.sin_lecturas && r.evento_id) {
      const nuevo = !vistos.has(r.evento_id);
      vistos.add(r.evento_id);
      if (nuevo && !base && r.hace_segundos <= RECIENTE_S) mostrar(r);
    }
    base = false;
  } catch (e) {
    conexion("mal", e.status === 401 ? "No autorizada" : "Sin conexión");
  } finally {
    sondeando = false;
  }
}

// ------------------------------------------------------------------ envíos
function idUnico(prefijo, valor) {
  const r = crypto.getRandomValues(new Uint32Array(1))[0].toString(36);
  return `${prefijo}|${valor}|${cfg.id}|${new Date().toISOString()}|${r}`;
}

async function enviarEvento(datos, opciones = {}) {
  try {
    const { cuerpo } = await llamar("/estacion/eventos", {
      metodo: "POST",
      datos: {
        marca_tiempo: new Date().toISOString(),
        origen: "simulador",
        ...datos,
      },
    });
    mostrar(cuerpo, opciones);
    return true;
  } catch (e) {
    if (e.status === 422)
      mostrar(
        {
          resultado: "rechazada",
          mensaje: e.cuerpo?.mensaje || "Datos no válidos.",
        },
        opciones,
      );
    else mostrarError(e.message);
    return false;
  }
}

// ------------------------------------------------------------------ ventanas
function abrir(id, error = "") {
  if (id === "capa-config") {
    $("cfg-id").value = cfg.id || "";
    $("cfg-llave").value = cfg.llave || "";
    $("cfg-api").value = cfg.api || "";
    $("cfg-camara").checked = usarCamara();
    $("cfg-error").textContent = error;
    $("cfg-error").classList.toggle("oculto", !error);
  }
  if (id === "capa-matricula") $("matricula").value = "";
  $(id).classList.remove("oculto");
  setTimeout(() => $(id).querySelector("input")?.focus(), 50);
}
function cerrar(id) {
  $(id).classList.add("oculto");
}

document
  .querySelectorAll("[data-cerrar]")
  .forEach((b) =>
    b.addEventListener("click", () => cerrar(b.closest(".capa").id)),
  );
document.addEventListener("keydown", (e) => {
  if (e.key === "Escape")
    document
      .querySelectorAll(".capa:not(.oculto)")
      .forEach((c) => cerrar(c.id));
});

$("btn-config").onclick = () => abrir("capa-config");
$("btn-matricula").onclick = () => abrir("capa-matricula");
$("res-matricula").onclick = () => {
  volverAEspera();
  abrir("capa-matricula");
};

$("teclado").addEventListener("click", (e) => {
  const b = e.target.closest("button");
  if (!b) return;
  const campo = $("matricula");
  if (b.dataset.accion === "borrar") campo.value = campo.value.slice(0, -1);
  else if (b.dataset.accion === "limpiar") campo.value = "";
  else if (campo.value.length < 20) campo.value += b.textContent.trim();
  campo.focus();
});

$("f-matricula").addEventListener("submit", async (e) => {
  e.preventDefault();
  const m = $("matricula").value.trim();
  if (!m) return;
  if (!estacion) {
    cerrar("capa-matricula");
    mostrarError("La estación no está conectada.");
    return;
  }
  const b = $("btn-enviar-matricula");
  b.disabled = true;
  b.textContent = "Registrando…";
  await enviarEvento(
    { matricula: m, identificador_unico: idUnico("mat", m) },
    { porMatricula: true },
  );
  b.disabled = false;
  b.textContent = "Registrar asistencia";
  cerrar("capa-matricula");
});

$("f-uid").addEventListener("submit", async (e) => {
  e.preventDefault();
  const uid = $("uid").value.trim();
  if (!uid || !estacion || ocupado) return;
  $("uid").value = "";
  $("prueba").open = false;
  // Mismo camino que una tarjeta real: pide el rostro y envía con la foto.
  await verificarRostro({
    uid,
    identificador_unico: idUnico("sim", uid),
    marca_tiempo: new Date().toISOString(),
  });
});

$("f-config").addEventListener("submit", async (e) => {
  e.preventDefault();
  const b = $("btn-guardar-config");
  guardarConfig({
    id: $("cfg-id").value.trim().toUpperCase(),
    llave: $("cfg-llave").value.trim(),
    api: $("cfg-api").value.trim(),
    camara: $("cfg-camara").checked,
  });
  b.disabled = true;
  b.textContent = "Conectando…";
  cerrar("capa-config");
  vistos = new Set();
  base = true;
  await conectar();
  iniciarCamara();
  b.disabled = false;
  b.textContent = "Guardar y conectar";
});

// ------------------------------------------------------------------ arranque
tic();
setInterval(tic, 1000);
conectar().then((ok) => {
  if (ok || cfg.id) iniciarCamara();
});
setInterval(sondear, SONDEO_MS);
setInterval(buscarPendiente, PENDIENTE_MS);
setInterval(() => {
  if (!estacion && cfg.id && cfg.llave) conectar();
}, 15000);
// La lista de clases de hoy se refresca cada 5 minutos.
setInterval(() => {
  if (estacion)
    llamar("/estacion/config")
      .then(({ cuerpo }) => {
        estacion = cuerpo;
        pintarClase();
      })
      .catch(() => {});
}, 300000);
