/** 01 · Resumen general: indicadores del día, últimos 5 días, alertas y clases de hoy. */
import { api } from "../api.js";
import { tiempoReal } from "../realtime.js";
import { esc, kpi, dos, hora, vacio, fechaCorta } from "../ui.js";

const nombreCorto = (u) =>
  (u?.nombre || "").trim().split(/\s+/)[0] || "de nuevo";

/** Dibujo plano del banner: credencial NFC registrada. Decorativo. */
const ILUSTRACION_HERO = `<svg class="ilustracion-hero" viewBox="0 0 300 170" aria-hidden="true">
  <circle cx="210" cy="85" r="78" fill="#fff" opacity=".07"/><circle cx="210" cy="85" r="52" fill="#fff" opacity=".07"/>
  <g transform="rotate(-12 150 95)"><rect x="80" y="55" width="140" height="88" rx="14" fill="#fff"/><rect x="80" y="55" width="140" height="26" rx="14" fill="#ede9fe"/><rect x="80" y="70" width="140" height="11" fill="#ede9fe"/>
  <circle cx="106" cy="110" r="14" fill="#c4b5fd"/><rect x="128" y="100" width="70" height="8" rx="4" fill="#e9e5f5"/><rect x="128" y="114" width="46" height="8" rx="4" fill="#e9e5f5"/>
  <path d="M190 64a8 8 0 0 1 6 6M190 58a14 14 0 0 1 12 12" stroke="#8b5cf6" stroke-width="3" fill="none" stroke-linecap="round"/></g>
  <path d="M238 40a22 22 0 0 1 22 22M238 26a36 36 0 0 1 36 36" stroke="#f9a8d4" stroke-width="5" fill="none" stroke-linecap="round"/>
  <circle cx="236" cy="128" r="24" fill="#10b981"/><path d="M225 128l8 8 14-15" stroke="#fff" stroke-width="5" fill="none" stroke-linecap="round" stroke-linejoin="round"/>
</svg>`;

export async function render({ cont, usuario }) {
  const pintar = async () => {
    const [d, hoy] = await Promise.all([
      api("/dashboard"),
      api("/sesiones/hoy"),
    ]);
    const pctHoy = d.esperados_hoy
      ? Math.round((100 * d.a_tiempo) / d.esperados_hoy)
      : 0;
    const max = Math.max(
      100,
      ...d.ultimos_dias.map((x) => Number(x.porcentaje) || 0),
    );
    cont.innerHTML = `
      <div class="encabezado encabezado-hero"><div><div class="etiqueta-hero">RESUMEN GENERAL</div><h1>Hola, ${esc(nombreCorto(usuario))}</h1><p>Indicadores, actividad y alertas de la institución.</p>
        <a class="btn btn-light" href="#/en-vivo"><i class="bi bi-broadcast"></i> Ver asistencia</a></div>${ILUSTRACION_HERO}</div>
      <div class="row g-3 mb-3">
        <div class="col-sm-6 col-xl-3">${kpi("Alumnos inscritos", d.inscritos, `${d.grupos} grupos del periodo`, "bi-people")}</div>
        <div class="col-sm-6 col-xl-3">${kpi("A tiempo hoy", d.a_tiempo, `${pctHoy}% de lo esperado`, "bi-check-lg", "ic-verde")}</div>
        <div class="col-sm-6 col-xl-3">${kpi("Retardos hoy", dos(d.retardos), `${d.pendientes_facial} con verificación facial pendiente`, "bi-clock", "ic-ambar")}</div>
        <div class="col-sm-6 col-xl-3">${kpi("Sin registro hoy", dos(d.sin_registro), "Se revisan al finalizar la clase", "bi-dash-lg", "ic-rojo")}</div>
      </div>
      <div class="row g-3 mb-3">
        <div class="col-xl-7"><div class="tarjeta h-100"><h2>Asistencia de los últimos 5 días</h2><div class="sub mb-3">Porcentaje de alumnos presentes o con retardo</div>
          ${
            d.ultimos_dias.length
              ? `<div class="barra-pct">${d.ultimos_dias
                  .map(
                    (
                      x,
                      i,
                    ) => `<div class="col ${i === d.ultimos_dias.length - 1 ? "hoy" : ""}">
            <div class="fw-semibold text-dark">${Math.round(x.porcentaje)}%</div><div class="barra" style="height:${Math.max(6, (80 * x.porcentaje) / max)}px"></div>${fechaCorta(x.fecha).replace(/ \d{4}$/, "")}</div>`,
                  )
                  .join("")}</div>`
              : vacio(
                  "Aún no hay registros en los últimos días.",
                  "bi-bar-chart",
                )
          }
        </div></div>
        <div class="col-xl-5"><div class="tarjeta h-100" data-requiere-ocultar="mongo"><h2>Requieren atención</h2><div id="atencion" class="mt-3"><div class="text-secundario small">Cargando…</div></div></div></div>
      </div>
      <div class="tarjeta"><h2 class="mb-3">Clases de hoy</h2>
        <div class="tabla-scroll"><table class="tabla"><thead><tr><th>Materia y grupo</th><th>Profesor</th><th>Salón</th><th>Horario</th><th>Asistencia</th><th>Acciones</th></tr></thead><tbody>
        ${
          hoy
            .map(
              (
                c,
              ) => `<tr><td class="fw-medium">${esc(c.materia)} · ${esc(c.grupo)}</td><td>${esc(c.profesor)}</td><td>${esc(c.salon)}</td>
          <td>${hora(c.hora_inicio)}–${hora(c.hora_fin)}</td><td>${c.asistieron} de ${c.inscritos}</td>
          <td><a href="#/en-vivo?sesion=${c.sesion_id}">Abrir lista</a></td></tr>`,
            )
            .join("") ||
          `<tr><td colspan="6">${vacio("No hay clases programadas hoy.")}</td></tr>`
        }
        </tbody></table></div></div>`;
    cargarAtencion(d);
  };

  async function cargarAtencion(d) {
    const el = cont.querySelector("#atencion");
    const items = [];
    try {
      const { sensores } = await api("/sensores");
      sensores
        .filter((s) => s.activo && !s.en_linea)
        .forEach((s) =>
          items.push(
            `<div class="d-flex gap-3 mb-3"><div class="icono ic-rojo kpi"><i class="bi bi-wifi-off"></i></div><div><div class="fw-medium">${esc(s.salon)} · Sin conexión</div>
        <div class="small text-secundario">${s.ultimo_latido ? "Desde las " + hora(s.ultimo_latido) : "Sin latidos recientes"} · Usar registro manual</div></div></div>`,
          ),
        );
    } catch {
      /* */
    }
    if (d.alumnos_sin_tarjeta)
      items.push(`<div class="d-flex gap-3 mb-3"><div class="icono ic-ambar kpi"><i class="bi bi-credit-card"></i></div><div>
      <div class="fw-medium">${d.alumnos_sin_tarjeta} alumnos sin tarjeta asignada</div><div class="small text-secundario">Completa la vinculación antes de la siguiente clase.</div>
      <a class="small" href="#/tarjetas/vincular">Revisar pendientes</a></div></div>`);
    try {
      const alertas = await api("/alertas");
      alertas.slice(0, 4).forEach((a) =>
        items.push(`<div class="d-flex gap-3 mb-3"><div class="icono ic-rojo kpi"><i class="bi bi-shield-exclamation"></i></div>
        <div><div class="fw-medium">${esc({ suplantacion: "Posible suplantación", tarjeta_bloqueada: "Tarjeta bloqueada", tarjeta_no_asignada: "Tarjeta sin asignar", registro_matricula: "Registro con matrícula" }[a.tipo] || a.tipo.replace(/_/g, " "))}</div><div class="small text-secundario">${esc(a.mensaje)} · ${hora(a.marca_tiempo)}</div></div></div>`),
      );
    } catch {
      /* MongoDB caído: la tarjeta se oculta */
    }
    if (el)
      el.innerHTML =
        items.join("") || vacio("Todo en orden.", "bi-check-circle");
  }

  await pintar();
  let t = null;
  const refrescar = () => {
    clearTimeout(t);
    t = setTimeout(() => pintar().catch(() => {}), 1500);
  };
  const quitar = tiempoReal.escuchar(
    "global",
    (m) => {
      if (["asistencia", "alerta"].includes(m.tipo)) refrescar();
    },
    refrescar,
  );
  return () => {
    quitar();
    clearTimeout(t);
  };
}
