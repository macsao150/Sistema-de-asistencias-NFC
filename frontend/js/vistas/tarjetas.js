/** 09 · Tarjetas NFC y 10 · Vincular tarjeta NFC (bloquear y reemplazar en modales). */
import { api } from "../api.js";
import { tiempoReal } from "../realtime.js";
import {
  esc,
  kpi,
  dos,
  vacio,
  opciones,
  alEnviar,
  toast,
  modal,
  cerrarModal,
  avisarError,
  fechaCorta,
  hora,
} from "../ui.js";

export async function lista({ cont, usuario }) {
  const puede = ["administrador", "prefecto"].includes(usuario.rol);
  cont.innerHTML = `
    <div class="encabezado"><div><h1>Tarjetas NFC</h1><p>Consulta la asignación y el estado de las credenciales.</p></div>
      ${puede ? '<a class="btn btn-primary" href="#/tarjetas/vincular" data-requiere="tidb"><i class="bi bi-plus-lg"></i> Vincular tarjeta</a>' : ""}</div>
    <div class="row g-3 mb-3" id="kpis"></div>
    <div class="tarjeta"><div class="d-flex justify-content-between flex-wrap gap-2 mb-3"><h2>Credenciales de estudiantes</h2>
      <input class="form-control" id="q" placeholder="Buscar por alumno, matrícula o UID de tarjeta…" style="max-width:340px"></div>
      <div class="alert alert-light border small d-none" id="aviso-lecturas"><i class="bi bi-info-circle"></i> La última lectura de cada tarjeta no está disponible por el momento.</div>
      <div class="tabla-scroll"><table class="tabla"><thead><tr><th>UID de tarjeta</th><th>Alumno</th><th>Matrícula</th><th>Última lectura</th><th>Estado</th><th>Acciones</th></tr></thead><tbody id="filas"></tbody></table></div>
    </div>`;
  const cargar = async (q = "") => {
    const r = await api("/tarjetas" + (q ? `?q=${encodeURIComponent(q)}` : ""));
    const t = r.tarjetas;
    cont
      .querySelector("#aviso-lecturas")
      .classList.toggle("d-none", r.ultimas_lecturas_disponibles);
    if (!q) {
      const alumnos = await api("/alumnos?estado=sin_tarjeta").catch(() => []);
      cont.querySelector("#kpis").innerHTML = [
        kpi(
          "Tarjetas asignadas",
          t.filter((x) => x.alumno_id && Number(x.activa)).length,
          "Alumnos con credencial",
          "bi-credit-card",
        ),
        kpi(
          "Sin tarjeta",
          dos(alumnos.length),
          "Alumnos pendientes",
          "bi-person-dash",
          "ic-ambar",
        ),
        kpi(
          "Tarjetas bloqueadas",
          dos(t.filter((x) => !Number(x.activa)).length),
          "No permiten registrar asistencia",
          "bi-lock",
          "ic-rojo",
        ),
      ]
        .map((h) => `<div class="col-md-4">${h}</div>`)
        .join("");
    }
    cont.querySelector("#filas").innerHTML =
      t
        .map(
          (x) => `<tr>
      <td class="mono">${esc(x.uid)}</td><td>${esc(x.alumno || "Sin asignar")}</td><td>${esc(x.matricula || "—")}</td>
      <td>${x.ultima_lectura ? `${fechaCorta(x.ultima_lectura)} · ${hora(x.ultima_lectura)}` : "—"}</td>
      <td>${Number(x.activa) ? '<span class="etq etq-ok">Activa</span>' : '<span class="etq etq-error">Bloqueada</span>'}</td>
      <td>${
        !puede
          ? ""
          : Number(x.activa) && x.alumno_id
            ? `<button class="btn-link-app" data-bloq="${x.tarjeta_id}" data-requiere="tidb">Bloquear</button> · <button class="btn-link-app" data-reemp="${x.tarjeta_id}" data-requiere="tidb">Reemplazar</button>`
            : `<button class="btn-link-app" data-motivo="${esc(x.motivo_bloqueo || "Sin motivo registrado")}">Ver motivo</button>`
      }</td></tr>`,
        )
        .join("") ||
      `<tr><td colspan="6">${vacio("No hay tarjetas.")}</td></tr>`;
    const porId = Object.fromEntries(t.map((x) => [x.tarjeta_id, x]));
    cont
      .querySelectorAll("[data-bloq]")
      .forEach(
        (b) =>
          (b.onclick = () => bloquear(porId[b.dataset.bloq], () => cargar(q))),
      );
    cont
      .querySelectorAll("[data-reemp]")
      .forEach(
        (b) =>
          (b.onclick = () =>
            reemplazar(porId[b.dataset.reemp], () => cargar(q))),
      );
    cont
      .querySelectorAll("[data-motivo]")
      .forEach((b) => (b.onclick = () => toast(b.dataset.motivo, "info")));
  };
  let tm;
  cont.querySelector("#q").oninput = (e) => {
    clearTimeout(tm);
    tm = setTimeout(() => cargar(e.target.value).catch(avisarError), 300);
  };
  await cargar();
}

function bloquear(t, alTerminar) {
  const c =
    modal(`<form id="f-bloq" novalidate><div class="modal-header"><div><h5 class="modal-title">Bloquear tarjeta</h5>
    <div class="small text-secundario">La credencial dejará de registrar entradas. El historial se conserva.</div></div></div>
    <div class="modal-body"><div class="small mb-2"><b>Alumno:</b> ${esc(t.alumno)} · <span class="mono">${esc(t.uid)}</span></div>
    <label class="form-label">Motivo *</label><select class="form-select" name="motivo"><option>Pérdida o reposición</option><option>Robo</option><option>Daño</option><option>Uso indebido</option></select></div>
    <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancelar</button><button class="btn btn-danger" type="submit" data-requiere="tidb">Confirmar bloqueo</button></div></form>`);
  alEnviar(c.querySelector("#f-bloq"), async (d) => {
    const r = await api(`/tarjetas/${t.tarjeta_id}/bloquear`, {
      metodo: "POST",
      datos: d,
    });
    cerrarModal();
    toast(r.mensaje);
    alTerminar();
  });
}

function reemplazar(t, alTerminar) {
  const c =
    modal(`<form id="f-reemp" novalidate><div class="modal-header"><div><h5 class="modal-title">Reemplazar tarjeta</h5>
    <div class="small text-secundario">Primero se bloquea la credencial anterior.</div></div></div>
    <div class="modal-body"><div class="small mb-3"><b>Alumno:</b> ${esc(t.alumno)}<br><b>Credencial anterior:</b> <span class="mono">${esc(t.uid)}</span></div>
      <label class="form-label">UID de la nueva credencial *</label>
      <div class="input-group"><input class="form-control mono" name="uid_nuevo" placeholder="04:AB:19:7C:82" required>
      <button type="button" class="btn btn-light border" id="leer">Leer del lector</button></div>
      <div class="small text-secundario mt-1">Acerca la nueva tarjeta al lector de registro (NFC-REG-01) y pulsa "Leer del lector".</div></div>
    <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancelar</button><button class="btn btn-primary" type="submit" data-requiere="tidb">Bloquear anterior y vincular nueva</button></div></form>`);
  c.querySelector("#leer").onclick = async () => {
    try {
      const { lectura } = await api("/tarjetas/ultima-lectura");
      // Solo una lectura del último minuto y que no sea la credencial anterior.
      if (!lectura || lectura.hace_segundos > 60 || lectura.uid === t.uid)
        return toast(
          "Aún no hay lecturas recientes en el lector de registro. Acerca la nueva tarjeta y vuelve a intentar.",
          "aviso",
        );
      c.querySelector("[name=uid_nuevo]").value = lectura.uid;
      if (!lectura.disponible)
        toast(
          "Esa tarjeta no está disponible (ya asignada o bloqueada).",
          "aviso",
        );
    } catch (e) {
      avisarError(e);
    }
  };
  alEnviar(c.querySelector("#f-reemp"), async (d) => {
    const r = await api(`/tarjetas/${t.tarjeta_id}/reemplazar`, {
      metodo: "POST",
      datos: d,
    });
    cerrarModal();
    toast(r.mensaje);
    alTerminar();
  });
}

export async function vincular({ cont, params, navegar }) {
  const [alumnos, sensores] = await Promise.all([
    api("/alumnos?estado=sin_tarjeta"),
    api("/sensores")
      .then((r) => r.sensores)
      .catch(() => []),
  ]);
  const lectores = sensores.filter((s) => s.tipo === "registro");
  cont.innerHTML = `
    <div class="encabezado"><div><h1>Vincular tarjeta NFC</h1><p>Asocia una credencial con un alumno inscrito.</p></div>
      <a class="btn btn-light" href="#/tarjetas"><i class="bi bi-arrow-left"></i> Volver</a></div>
    <div class="row g-3"><div class="col-lg-8">
      <form class="tarjeta" id="f-vinc" novalidate>
        <div class="d-flex gap-4 small text-secundario mb-3"><span><b class="text-dark">1</b> Seleccionar alumno</span><span><b class="text-dark">2</b> Leer tarjeta NFC</span><span><b class="text-dark">3</b> Confirmar asignación</span></div>
        <h2>Alumno y nueva credencial</h2><p class="sub mb-3">Selecciona un alumno y acerca la tarjeta al lector autorizado.</p>
        <div class="mb-3"><label class="form-label">Alumno *</label><select class="form-select" name="alumno_id" required>${opciones(alumnos, params.alumno, "alumno_id", (a) => `${a.nombre} · ${a.matricula} · Grupo ${a.grupos || "—"}`, alumnos.length ? "Seleccionar alumno" : "Todos los alumnos tienen tarjeta")}</select></div>
        <div class="mb-3"><label class="form-label">Lector de registro *</label><select class="form-select" id="lector">${lectores.map((l) => `<option value="${esc(l.identificador_dispositivo)}">${esc(l.identificador_dispositivo)} · ${esc(l.salon)} · ${l.en_linea ? "En línea" : "Sin conexión"}</option>`).join("") || '<option value="NFC-REG-01">NFC-REG-01</option>'}</select></div>
        <div id="deteccion" class="p-3 rounded-3 mb-3" style="background:var(--c-fondo)"><div class="small text-secundario"><span class="spinner-grow spinner-grow-sm"></span> Esperando lectura… acerca la tarjeta al lector.</div></div>
        <label class="form-label">UID (también puedes escribirlo)</label><input class="form-control mono mb-3" name="uid" placeholder="04:AB:19:7C:82" required>
        <div class="d-flex gap-2"><button class="btn btn-primary" type="submit" data-requiere="tidb">Confirmar vínculo</button><button type="button" class="btn btn-light" id="releer">Volver a leer</button></div>
      </form></div>
      <div class="col-lg-4"><div class="tarjeta"><div class="etiqueta-mini">ASIGNACIÓN SEGURA</div><h2 class="mt-1">Una tarjeta por alumno</h2>
        <p class="small text-secundario">El sistema evita asociar una tarjeta que ya pertenece a otro estudiante.</p>
        <h2 class="mt-3">¿Es una reposición?</h2><p class="small text-secundario">Bloquea la credencial anterior antes de entregar la nueva. El historial se conserva.</p>
        <p class="small text-secundario mb-0">El cambio quedará registrado en Auditoría con tu cuenta y la fecha.</p></div></div></div>`;

  const f = cont.querySelector("#f-vinc");
  const det = cont.querySelector("#deteccion");
  // Solo cuentan las tarjetas acercadas DESPUÉS de abrir esta pantalla: la
  // lectura que ya existía al entrar se ignora, igual que la que se mostró (o
  // se descartó con "Volver a leer") y cualquiera de más de 15 s.
  let ultimo = null;
  let base = true; // la primera consulta solo toma nota de lo que ya había
  const RECIENTE_S = 15;
  const leer = async () => {
    try {
      const { lectura } = await api(
        `/tarjetas/ultima-lectura?dispositivo=${encodeURIComponent(cont.querySelector("#lector").value)}`,
      );
      if (base) {
        base = false;
        ultimo = lectura?.marca_tiempo ?? null;
        return;
      }
      if (
        !lectura ||
        lectura.marca_tiempo === ultimo ||
        lectura.hace_segundos > RECIENTE_S
      )
        return;
      ultimo = lectura.marca_tiempo;
      f.uid.value = lectura.uid;
      det.innerHTML = lectura.disponible
        ? `<div class="fw-medium" style="color:var(--c-ok)"><i class="bi bi-check-circle"></i> Tarjeta detectada correctamente</div><div class="mono mt-1">UID ${esc(lectura.uid)}</div><div class="small text-secundario">Disponible · No está vinculada a otro estudiante</div>`
        : `<div class="fw-medium" style="color:var(--c-error)"><i class="bi bi-x-circle"></i> Tarjeta no disponible</div><div class="mono mt-1">UID ${esc(lectura.uid)}</div><div class="small text-secundario">${lectura.bloqueada ? "Está bloqueada." : "Ya pertenece a " + esc(lectura.asignada_a)}</div>`;
    } catch {
      /* sigue esperando */
    }
  };
  // No se reinicia "ultimo": la tarjeta ya leída solo vuelve a aparecer si se acerca otra vez.
  cont.querySelector("#releer").onclick = () => {
    f.uid.value = "";
    det.innerHTML =
      '<div class="small text-secundario"><span class="spinner-grow spinner-grow-sm"></span> Esperando lectura… acerca la tarjeta al lector.</div>';
  };
  const quitar = tiempoReal.escuchar(
    "global",
    (m) => {
      if (m.tipo === "lectura_registro") leer();
    },
    leer,
  );
  const t = setInterval(leer, 3000);
  alEnviar(f, async (d) => {
    const r = await api("/tarjetas/vincular", { metodo: "POST", datos: d });
    toast(r.mensaje);
    navegar("tarjetas");
  });
  return () => {
    quitar();
    clearInterval(t);
  };
}
