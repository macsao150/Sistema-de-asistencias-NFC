/**
 * Utilidades de interfaz: escape de HTML, formatos, etiquetas de estado,
 * avisos (toasts), ventanas modales, manejo de errores de formularios y
 * borradores que sobreviven a una caída de TiDB.
 */
import { estado } from "./estado.js";

/** Escapa texto para insertarlo en HTML (evita inyección). */
export const esc = (v) =>
  String(v ?? "").replace(
    /[&<>"']/g,
    (c) =>
      ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" })[
        c
      ],
  );

export const $ = (sel, raiz = document) => raiz.querySelector(sel);
export const $$ = (sel, raiz = document) => [...raiz.querySelectorAll(sel)];

// ------------------------------------------------------------------ formatos
import { TZ } from "./zona.js";
export const hoyISO = () =>
  new Date().toLocaleDateString("en-CA", { timeZone: TZ });
/** Hora actual HH:MM:SS en la zona de la institución (no la del navegador). */
export const horaActual = () =>
  new Date().toLocaleTimeString("en-GB", { hour12: false, timeZone: TZ });
export const fechaLarga = (d = new Date()) => {
  const t = new Date(d).toLocaleDateString("es-MX", {
    weekday: "long",
    day: "numeric",
    month: "short",
    year: "numeric",
    timeZone: TZ,
  });
  return t.charAt(0).toUpperCase() + t.slice(1).replace(".", "");
};
export const fechaCorta = (iso) => {
  if (!iso) return "—";
  const d = new Date(
    String(iso).length === 10
      ? `${iso}T12:00:00`
      : String(iso).replace(" ", "T"),
  );
  return d
    .toLocaleDateString("es-MX", {
      day: "numeric",
      month: "short",
      year: "numeric",
      ...(String(iso).length > 10 ? { timeZone: TZ } : {}),
    })
    .replace(".", "");
};
export const hora = (v) => {
  if (!v) return "—";
  const s = String(v);
  if (/^\d{2}:\d{2}/.test(s)) return s.slice(0, 5);
  const d = new Date(s.replace(" ", "T"));
  return isNaN(d)
    ? s.slice(11, 16)
    : d.toLocaleTimeString("es-MX", {
        hour: "2-digit",
        minute: "2-digit",
        hour12: false,
        timeZone: TZ,
      });
};
export const pct = (v) =>
  v === null || v === undefined ? "—" : `${Number(v).toFixed(1)}%`;
export const dos = (n) => String(n ?? 0).padStart(2, "0");

// --------------------------------------------------------- etiquetas de estado
const ESTADOS = {
  presente: ["etq-ok", "Presente"],
  retardo: ["etq-warn", "Retardo"],
  falta: ["etq-error", "Falta"],
  justificada: ["etq-morado", "Justificada"],
  sin_registro: ["etq-neutro", "Sin registro"],
};
export const etqEstado = (e) => {
  const [c, t] = ESTADOS[e] || ["etq-neutro", e];
  return `<span class="etq ${c}">${esc(t)}</span>`;
};

/** Cómo se validó: NFC + rostro, solo NFC (pendiente facial) o manual. */
export const etqEvidencia = (a) => {
  if (!a?.evidencia)
    return '<span class="text-secundario small">Sin lectura</span>';
  if (a.evidencia === "nfc_facial")
    return '<span class="small" title="Validado con tarjeta y rostro"><i class="bi bi-shield-check text-success"></i> NFC + rostro</span>';
  if (a.evidencia === "nfc_pendiente_facial")
    return '<span class="small" title="Registrado solo con NFC: verificación facial pendiente"><i class="bi bi-exclamation-triangle-fill" style="color:var(--c-warn)"></i> Solo NFC · facial pendiente</span>';
  if (a.evidencia === "matricula")
    return '<span class="small" title="Registrado con la matrícula porque falló la tarjeta o el rostro: revisar"><i class="bi bi-123" style="color:var(--c-warn)"></i> Matrícula · revisar</span>';
  if (a.evidencia === "manual")
    return '<span class="small" title="Registro manual con motivo"><i class="bi bi-pencil-square" style="color:var(--c-primario)"></i> Manual</span>';
  if (a.evidencia === "cierre_automatico")
    return '<span class="small text-secundario">Cierre de clase</span>';
  return esc(a.evidencia);
};

export const vacio = (texto, icono = "bi-inbox") =>
  `<div class="vacio"><i class="bi ${icono}"></i>${esc(texto)}</div>`;

// ------------------------------------------------------------------ avisos
export function toast(mensaje, tipo = "ok") {
  const colores = {
    ok: "text-bg-success",
    error: "text-bg-danger",
    aviso: "text-bg-warning",
    info: "text-bg-primary",
  };
  const el = document.createElement("div");
  el.className = `toast align-items-center border-0 ${colores[tipo] || ""}`;
  el.setAttribute("role", "status");
  el.innerHTML = `<div class="d-flex"><div class="toast-body">${esc(mensaje)}</div>
    <button type="button" class="btn-close btn-close-white me-2 m-auto" data-bs-dismiss="toast" aria-label="Cerrar"></button></div>`;
  document.getElementById("toasts").appendChild(el);
  const t = new bootstrap.Toast(el, { delay: tipo === "error" ? 7000 : 4000 });
  el.addEventListener("hidden.bs.toast", () => el.remove());
  t.show();
}

/** Muestra un error de la API de forma amable según su tipo. */
export function avisarError(err, contexto = "") {
  if (err?.status === 401) return; // la sesión expiró: app.js redirige
  if (err?.servicio === "tidb")
    return toast(
      "No pudimos completar la operación en este momento. Tus datos se conservaron; intenta de nuevo en unos minutos.",
      "aviso",
    );
  if (err?.servicio === "mongo")
    return toast(
      "Esta información no está disponible por el momento. La operación principal no se vio afectada.",
      "aviso",
    );
  toast(
    (contexto ? contexto + ": " : "") + (err?.message || "Ocurrió un error."),
    "error",
  );
}

// ------------------------------------------------------------------ modal
let modalBs = null;
export function modal(html, { grande = false } = {}) {
  const dlg = document.querySelector("#modal .modal-dialog");
  dlg.classList.toggle("modal-lg", grande);
  document.getElementById("modal-contenido").innerHTML = html;
  modalBs ??= new bootstrap.Modal("#modal");
  // Si el modal anterior todavía se está cerrando (animación), Bootstrap ignora
  // show(): se espera a que termine de ocultarse y se abre el nuevo contenido.
  if (ocultandoModal)
    document
      .getElementById("modal")
      .addEventListener("hidden.bs.modal", () => modalBs.show(), {
        once: true,
      });
  else modalBs.show();
  return document.getElementById("modal-contenido");
}
let ocultandoModal = false;
export const cerrarModal = () => {
  const el = document.getElementById("modal");
  if (!modalBs || !el.classList.contains("show")) return;
  ocultandoModal = true;
  el.addEventListener(
    "hidden.bs.modal",
    () => {
      ocultandoModal = false;
    },
    { once: true },
  );
  modalBs.hide();
};

export function confirmar(titulo, texto, boton = "Confirmar") {
  return new Promise((ok) => {
    const c =
      modal(`<div class="modal-header"><h5 class="modal-title">${esc(titulo)}</h5></div>
      <div class="modal-body"><p class="text-secundario mb-0">${esc(texto)}</p></div>
      <div class="modal-footer"><button class="btn btn-light" data-r="0">Cancelar</button><button class="btn btn-primary" data-r="1">${esc(boton)}</button></div>`);
    let resuelto = false;
    c.querySelectorAll("[data-r]").forEach(
      (b) =>
        (b.onclick = () => {
          resuelto = true;
          cerrarModal();
          ok(b.dataset.r === "1");
        }),
    );
    document.getElementById("modal").addEventListener(
      "hidden.bs.modal",
      () => {
        if (!resuelto) ok(false);
      },
      { once: true },
    );
  });
}

// ------------------------------------------------------------------ formularios
export function leerForm(form) {
  const d = {};
  for (const [k, v] of new FormData(form).entries()) {
    if (v instanceof File) continue;
    if (k.endsWith("[]")) (d[k.slice(0, -2)] ??= []).push(v);
    else d[k] = v;
  }
  form
    .querySelectorAll('input[type=checkbox]:not([name$="[]"])')
    .forEach((c) => {
      if (c.name) d[c.name] = c.checked ? 1 : 0;
    });
  return d;
}

/** Marca los campos con error (422) y muestra el mensaje general. */
export function mostrarErrores(form, err) {
  form
    .querySelectorAll(".is-invalid")
    .forEach((e) => e.classList.remove("is-invalid"));
  form
    .querySelectorAll(".invalid-feedback.dinamico")
    .forEach((e) => e.remove());
  if (err?.detalles && typeof err.detalles === "object") {
    for (const [campo, msg] of Object.entries(err.detalles)) {
      const input = form.querySelector(`[name="${campo}"]`);
      if (!input) continue;
      input.classList.add("is-invalid");
      input.insertAdjacentHTML(
        "afterend",
        `<div class="invalid-feedback dinamico">${esc(msg)}</div>`,
      );
    }
    toast(err.message, "aviso");
  } else {
    avisarError(err);
  }
}

/**
 * Borradores: todo formulario con data-borrador="clave" guarda lo escrito en
 * localStorage. Si TiDB cae al enviar, el usuario no pierde nada y puede
 * reintentar después (requisito del Escenario B).
 */
export function activarBorrador(form) {
  const clave = form.dataset.borrador;
  if (!clave) return;
  const k = `asistencias.borrador.${clave}`;
  try {
    const guardado = JSON.parse(localStorage.getItem(k) || "null");
    if (guardado) {
      for (const [n, v] of Object.entries(guardado)) {
        const el = form.elements.namedItem(n);
        if (el && el.type !== "file" && !el.value) el.value = v;
      }
      form.insertAdjacentHTML(
        "afterbegin",
        '<div class="alert alert-light border small py-2"><i class="bi bi-arrow-counterclockwise"></i> Recuperamos lo que habías escrito antes.</div>',
      );
    }
  } catch {
    /* almacenamiento no disponible */
  }
  form.addEventListener("input", () => {
    try {
      localStorage.setItem(k, JSON.stringify(leerForm(form)));
    } catch {
      /* */
    }
  });
}
export const borrarBorrador = (form) => {
  try {
    localStorage.removeItem(`asistencias.borrador.${form.dataset.borrador}`);
  } catch {
    /* */
  }
};

/**
 * Envía un formulario con estado "guardando…", errores por campo y borrador.
 * @param {HTMLFormElement} form
 * @param {(datos:object)=>Promise<any>} accion
 */
export function alEnviar(form, accion) {
  activarBorrador(form);
  form.addEventListener("submit", async (ev) => {
    ev.preventDefault();
    const btn = form.querySelector("[type=submit]");
    const textoBtn = btn?.innerHTML;
    if (btn) {
      btn.disabled = true;
      btn.innerHTML =
        '<span class="spinner-border spinner-border-sm"></span> Guardando…';
    }
    try {
      await accion(leerForm(form));
      borrarBorrador(form);
    } catch (err) {
      mostrarErrores(form, err);
    } finally {
      if (btn) {
        btn.innerHTML = textoBtn;
        btn.disabled = false;
        estado.aplicarAtributos();
      }
    }
  });
}

export const opciones = (
  lista,
  valor,
  campoId,
  campoTexto,
  vacioTxt = "Seleccionar",
) =>
  `<option value="">${esc(vacioTxt)}</option>` +
  lista
    .map(
      (x) =>
        `<option value="${esc(x[campoId])}" ${String(x[campoId]) === String(valor ?? "") ? "selected" : ""}>${esc(typeof campoTexto === "function" ? campoTexto(x) : x[campoTexto])}</option>`,
    )
    .join("");

/** Tarjeta KPI con el estilo del diseño. */
export const kpi = (titulo, valor, nota, icono, color = "ic-morado") => `
  <div class="tarjeta kpi h-100"><div><div class="titulo">${esc(titulo)}</div><div class="valor">${esc(valor)}</div>
  <div class="nota">${esc(nota)}</div></div><div class="icono ${color}"><i class="bi ${icono}"></i></div></div>`;

/**
 * "Error boundary": dibuja una vista y, si algo falla al construirla,
 * muestra un recuadro con opción de reintentar en lugar de una pantalla en blanco.
 */
export async function montar(contenedor, fn, reintentar) {
  try {
    await fn();
  } catch (err) {
    console.error(err);
    const porServicio =
      err?.servicio === "tidb"
        ? "Esta sección necesita la base de datos principal, que no está disponible en este momento."
        : err?.servicio === "mongo"
          ? "Esta sección depende del registro de seguimiento, que no está disponible en este momento."
          : err?.message || "Ocurrió un error inesperado.";
    contenedor.innerHTML = `<div class="error-vista">
        <i class="bi bi-exclamation-diamond fs-2" style="color:var(--c-error)"></i>
        <h2 class="h5 mt-2">No pudimos mostrar esta sección</h2>
        <p class="text-secundario">${esc(porServicio)}</p>
        <button class="btn btn-light" id="btn-reintentar-vista"><i class="bi bi-arrow-clockwise"></i> Reintentar</button>
      </div>`;
    contenedor.querySelector("#btn-reintentar-vista").onclick = reintentar;
  }
}
