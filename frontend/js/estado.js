/**
 * GESTOR CENTRALIZADO DE ESTADO DE SERVICIOS (documento de diseño, 6.2 y 6.3)
 *
 * Fuente de verdad sobre qué servicios están disponibles. Se alimenta de:
 *   1. GET /api/health cada 15 s  -> { tidb, mongo, facial, tiempo_real }
 *   2. Las respuestas de la API (un 503 con "servicio" marca ese servicio caído al instante)
 *   3. Los avisos "salud" que llegan por WebSocket
 *
 * Con ese estado la interfaz reacciona SOLA, sin que cada pantalla tenga que
 * preocuparse:
 *
 *   MongoDB caído  -> banner AMARILLO; se ocultan los elementos con
 *                     data-requiere-ocultar="mongo" (alertas, telemetría).
 *   TiDB caído     -> banner ROJO; se deshabilitan los elementos con
 *                     data-requiere="tidb" (inicio de sesión, edición manual, reportes).
 *                     Los formularios conservan lo escrito (ver ui.js -> borradores).
 *   CompreFace     -> banner INFORMATIVO de verificación facial fuera de servicio.
 *   Todo caído o backend inalcanzable -> pantalla "Servicio no disponible. Último
 *                     dato actualizado a las HH:MM" con reintento automático
 *                     (espera creciente 5, 10, 20 y máximo 30 s) y botón manual.
 *   Recuperación   -> banner VERDE 5 s: "De nuevo en línea. Todo se sincronizó correctamente".
 */

import { TZ, fijarZona } from "./zona.js";
const INTERVALO_MS = 15000;
const BACKOFF = [5, 10, 20, 30];

const MENSAJES = {
  mongo:
    "Algunas funciones de seguimiento y telemetría no están disponibles. Tu asistencia se está registrando con normalidad.",
  tidb: "No pudimos completar la operación en este momento. Intenta de nuevo en unos minutos. Las lecturas de los salones se siguen recibiendo; la edición y los reportes están en pausa.",
  facial:
    "La verificación facial está temporalmente fuera de servicio. Las entradas se registran solo con NFC y quedan marcadas para revisión.",
  recuperado: "De nuevo en línea. Todo se sincronizó correctamente.",
};

class EstadoServicios extends EventTarget {
  constructor() {
    super();
    this.s = {
      tidb: "ok",
      mongo: "ok",
      facial: "ok",
      tiempo_real: "ok",
      backend: "ok",
    };
    this.ultimoDato = new Date();
    this.intentoCaida = 0;
    this.timer = null;
    this.timerCaida = null;
    this.huboFalla = false;
    this.observador = null;
  }

  /** Inicia el sondeo periódico y observa el DOM para aplicar reglas a lo que se dibuje. */
  iniciar() {
    this.verificar();
    this.timer = setInterval(() => this.verificar(), INTERVALO_MS);
    this.observador = new MutationObserver(() => this.aplicarAtributos());
    this.observador.observe(document.body, { childList: true, subtree: true });
    window.addEventListener("online", () => this.verificar());
  }

  disponible(servicio) {
    return this.s[servicio] === "ok" && this.s.backend === "ok";
  }

  get caidaTotal() {
    return (
      this.s.backend === "caido" ||
      (this.s.tidb === "caido" && this.s.mongo === "caido")
    );
  }

  async verificar() {
    const ctrl = new AbortController();
    const t = setTimeout(() => ctrl.abort(), 10000);
    try {
      const r = await fetch("/api/health", {
        signal: ctrl.signal,
        cache: "no-store",
      });
      if (!r.ok && r.status !== 503) throw new Error("health " + r.status);
      const h = await r.json();
      fijarZona(h.zona_horaria);
      if (h.codigo === "backend_no_disponible") throw new Error("backend");
      this.actualizar({
        tidb: h.tidb,
        mongo: h.mongo,
        facial: h.facial,
        tiempo_real: h.tiempo_real,
        backend: "ok",
      });
    } catch {
      this.actualizar({ backend: "caido" });
    } finally {
      clearTimeout(t);
    }
  }

  /** Lo llaman api.js y realtime.js. */
  reportarFallo(servicio) {
    if (servicio && this.s[servicio] !== "caido") {
      this.actualizar({ [servicio]: "caido" });
      setTimeout(() => this.verificar(), 1500); // confirma con el health check
    }
  }

  reportarExito() {
    this.ultimoDato = new Date();
    if (this.s.backend === "caido") this.actualizar({ backend: "ok" });
  }

  actualizar(parcial) {
    const antes = { ...this.s };
    Object.assign(this.s, parcial);
    const cambio = Object.keys(this.s).some((k) => antes[k] !== this.s[k]);
    if (!cambio) return;

    const estabaMal = ["tidb", "mongo", "backend"].some(
      (k) => antes[k] === "caido",
    );
    const estaBien = ["tidb", "mongo", "backend"].every(
      (k) => this.s[k] === "ok",
    );
    if (
      ["tidb", "mongo", "backend", "facial"].some((k) => this.s[k] === "caido")
    )
      this.huboFalla = true;

    this.pintar();
    this.aplicarAtributos();
    if (estabaMal && estaBien && this.huboFalla) {
      this.huboFalla = this.s.facial === "caido";
      this.bannerTemporal(
        "verde",
        "bi-check-circle",
        MENSAJES.recuperado,
        5000,
      );
    }
    this.dispatchEvent(
      new CustomEvent("cambio", { detail: { ...this.s }, bubbles: false }),
    );
  }

  // ------------------------------------------------------------ interfaz

  pintar() {
    const cont = document.getElementById("banners");
    if (cont) {
      const b = [];
      if (this.s.backend === "ok" && this.s.tidb === "caido")
        b.push(["rojo", "bi-x-octagon", MENSAJES.tidb]);
      if (this.s.backend === "ok" && this.s.mongo === "caido")
        b.push(["amarillo", "bi-exclamation-triangle", MENSAJES.mongo]);
      if (this.s.backend === "ok" && this.s.facial === "caido")
        b.push(["info", "bi-person-bounding-box", MENSAJES.facial]);
      cont
        .querySelectorAll(".banner:not(.temporal)")
        .forEach((n) => n.remove());
      for (const [color, icono, texto] of b) {
        cont.insertAdjacentHTML(
          "beforeend",
          `<div class="banner banner-${color}" role="status"><i class="bi ${icono}"></i><span>${texto}</span></div>`,
        );
      }
    }
    this.pintarCaidaTotal();
  }

  bannerTemporal(color, icono, texto, ms) {
    const cont = document.getElementById("banners");
    if (!cont) return;
    const el = document.createElement("div");
    el.className = `banner banner-${color} temporal`;
    el.setAttribute("role", "status");
    el.innerHTML = `<i class="bi ${icono}"></i><span>${texto}</span>`;
    cont.prepend(el);
    setTimeout(() => el.remove(), ms);
  }

  pintarCaidaTotal() {
    let overlay = document.getElementById("pantalla-caida");
    if (!this.caidaTotal) {
      overlay?.remove();
      clearTimeout(this.timerCaida);
      this.intentoCaida = 0;
      return;
    }
    if (!overlay) {
      overlay = document.createElement("div");
      overlay.id = "pantalla-caida";
      overlay.className = "pantalla-caida";
      document.body.appendChild(overlay);
    }
    const hhmm = this.ultimoDato.toLocaleTimeString("es-MX", {
      hour: "2-digit",
      minute: "2-digit",
      hour12: false,
      timeZone: TZ,
    });
    const espera = BACKOFF[Math.min(this.intentoCaida, BACKOFF.length - 1)];
    overlay.innerHTML = `
      <div class="caja" role="alertdialog" aria-live="assertive">
        <i class="bi bi-cloud-slash"></i>
        <h2 class="h4 mt-3">Servicio no disponible</h2>
        <p class="text-secundario mb-1">Último dato actualizado a las <b>${hhmm}</b>.</p>
        <p class="text-secundario small">Las estaciones de los salones siguen guardando las lecturas y se enviarán al restablecerse el servicio.</p>
        <button class="btn btn-primary mt-2" id="btn-reintentar-caida"><i class="bi bi-arrow-clockwise"></i> Reintentar ahora</button>
        <p class="small text-secundario mt-3 mb-0">Reintento automático en <span id="cuenta-caida">${espera}</span> s</p>
      </div>`;
    overlay.querySelector("#btn-reintentar-caida").onclick = () => {
      this.intentoCaida = 0;
      this.verificar();
    };

    clearTimeout(this.timerCaida);
    let restante = espera;
    const tick = () => {
      restante -= 1;
      const span = document.getElementById("cuenta-caida");
      if (span) span.textContent = String(Math.max(restante, 0));
      if (restante <= 0) {
        this.intentoCaida += 1;
        this.verificar().then(() => {
          if (this.caidaTotal) this.pintarCaidaTotal();
        });
      } else {
        this.timerCaida = setTimeout(tick, 1000);
      }
    };
    this.timerCaida = setTimeout(tick, 1000);
  }

  /**
   * data-requiere="tidb"            -> se deshabilita si TiDB no está disponible
   * data-requiere-ocultar="mongo"   -> se oculta si MongoDB no está disponible
   * data-requiere-ocultar="facial"  -> idem para CompreFace
   */
  aplicarAtributos() {
    document.querySelectorAll("[data-requiere]").forEach((el) => {
      const ok = el.dataset.requiere
        .split(",")
        .every((s) => this.disponible(s.trim()));
      if (!ok && !el.disabled) {
        el.disabled = true;
        el.dataset.deshabilitadoPorServicio = "1";
        el.title =
          "No disponible temporalmente. Intenta de nuevo en unos minutos.";
      } else if (ok && el.dataset.deshabilitadoPorServicio) {
        el.disabled = false;
        delete el.dataset.deshabilitadoPorServicio;
        el.removeAttribute("title");
      }
    });
    document.querySelectorAll("[data-requiere-ocultar]").forEach((el) => {
      const ok = el.dataset.requiereOcultar
        .split(",")
        .every((s) => this.disponible(s.trim()));
      if (ok) el.removeAttribute("data-oculto-por-servicio");
      else el.setAttribute("data-oculto-por-servicio", "");
    });
  }
}

export const estado = new EstadoServicios();
