/**
 * Registro guiado del rostro (expediente del alumno).
 *
 * CompreFace compara contra TODAS las fotos registradas de un sujeto, así que
 * varias fotos con distintos ángulos y distancias dan un reconocimiento mucho
 * más estable que una sola foto de frente. El escaneo pide 7 posturas con un
 * óvalo de referencia y toma cada foto tras una cuenta regresiva.
 *
 * La vista previa se ve como espejo (más natural para el alumno), pero la foto
 * se guarda SIN espejear, igual que la toma el simulador o la estación.
 */
import { api } from './api.js';
import { esc, toast, modal, avisarError } from './ui.js';

const PASOS = [
  { id: 'frente', texto: 'Mira de frente y coloca tu cara dentro del óvalo', ovalo: 1 },
  { id: 'izquierda', texto: 'Gira un poco la cabeza hacia tu izquierda', ovalo: 1 },
  { id: 'derecha', texto: 'Gira un poco la cabeza hacia tu derecha', ovalo: 1 },
  { id: 'arriba', texto: 'Levanta un poco la barbilla', ovalo: 1 },
  { id: 'abajo', texto: 'Baja un poco la barbilla', ovalo: 1 },
  { id: 'cerca', texto: 'Acércate a la cámara hasta llenar el óvalo', ovalo: 1.3 },
  { id: 'lejos', texto: 'Aléjate un poco hasta que tu cara quepa en el óvalo pequeño', ovalo: 0.7 },
];
const NOMBRE_PASO = { frente: 'De frente', izquierda: 'Izquierda', derecha: 'Derecha', arriba: 'Barbilla arriba', abajo: 'Barbilla abajo', cerca: 'Cerca', lejos: 'Lejos' };
const ANCHO_FOTO = 960;
const espera = (ms) => new Promise((r) => setTimeout(r, ms));

const escanerHtml = `
  <div class="escaner" id="escaner">
    <video autoplay muted playsinline></video>
    <svg class="escaner-mascara" viewBox="0 0 400 300" preserveAspectRatio="xMidYMid slice" aria-hidden="true">
      <defs><mask id="hueco"><rect width="400" height="300" fill="#fff"/><ellipse id="ovalo-hueco" cx="200" cy="145" rx="78" ry="104" fill="#000"/></mask></defs>
      <rect width="400" height="300" fill="rgba(20,12,48,.55)" mask="url(#hueco)"/>
      <ellipse id="ovalo" cx="200" cy="145" rx="78" ry="104" fill="none" stroke="#fff" stroke-width="3" stroke-dasharray="8 6"/>
    </svg>
    <div class="escaner-indicacion" id="indicacion">Pulsa “Comenzar escaneo”</div>
    <div class="escaner-cuenta" id="cuenta"></div>
    <div class="escaner-aviso d-none" id="aviso-luz"><i class="bi bi-brightness-high"></i> Poca luz: acércate a una ventana o enciende la luz</div>
  </div>`;

/** Abre la cámara dentro de un contenedor .escaner. Devuelve el stream o null. */
async function abrirCamara(escaner) {
  if (!navigator.mediaDevices?.getUserMedia) {
    toast(window.isSecureContext ? 'Este navegador no permite usar la cámara.' : 'La cámara solo funciona en https o en localhost.', 'aviso');
    return null;
  }
  try {
    const s = await navigator.mediaDevices.getUserMedia({ video: { width: { ideal: 1280 }, height: { ideal: 720 }, facingMode: 'user' }, audio: false });
    const v = escaner.querySelector('video');
    v.srcObject = s;
    await v.play().catch(() => {});
    return s;
  } catch (e) {
    toast(e?.name === 'NotAllowedError' ? 'Permite el uso de la cámara en el navegador (icono junto a la dirección).' : 'No se pudo abrir la cámara.', 'aviso');
    return null;
  }
}

/** Foto del cuadro actual, sin espejear. {base64, url, luz} */
function capturar(video) {
  const ancho = Math.min(ANCHO_FOTO, video.videoWidth);
  const cv = Object.assign(document.createElement('canvas'), { width: ancho, height: Math.round(video.videoHeight * (ancho / video.videoWidth)) });
  const g = cv.getContext('2d');
  g.drawImage(video, 0, 0, cv.width, cv.height);
  // Luz promedio en el centro (donde va la cara), de 0 a 255.
  const w = Math.round(cv.width * 0.4), h = Math.round(cv.height * 0.6);
  const px = g.getImageData(Math.round((cv.width - w) / 2), Math.round((cv.height - h) / 2), w, h).data;
  let suma = 0;
  for (let i = 0; i < px.length; i += 16) suma += 0.299 * px[i] + 0.587 * px[i + 1] + 0.114 * px[i + 2];
  const url = cv.toDataURL('image/jpeg', 0.9);
  return { base64: url.split(',')[1], url, luz: suma / (px.length / 16) };
}

function ajustarOvalo(escaner, escala, color = '#fff') {
  for (const id of ['ovalo', 'ovalo-hueco']) {
    const e = escaner.querySelector('#' + id);
    e.setAttribute('rx', String(78 * escala));
    e.setAttribute('ry', String(104 * escala));
  }
  escaner.querySelector('#ovalo').setAttribute('stroke', color);
}

function destello(escaner) {
  escaner.classList.remove('flash'); void escaner.offsetWidth; escaner.classList.add('flash');
}

async function cuentaRegresiva(escaner, n = 3, ms = 800) {
  const c = escaner.querySelector('#cuenta');
  for (let i = n; i > 0; i--) { c.textContent = i; await espera(ms); }
  c.textContent = '';
}

/** Prueba el reconocimiento con una foto nueva y pinta el resultado. */
async function probar(a, escaner, video, salida) {
  ajustarOvalo(escaner, 1);
  escaner.querySelector('#indicacion').textContent = 'Prueba: mira de frente a la cámara';
  await cuentaRegresiva(escaner, 3, 700);
  const f = capturar(video);
  destello(escaner);
  salida.innerHTML = '<div class="small text-secundario"><span class="spinner-border spinner-border-sm"></span> Comparando…</div>';
  try {
    const r = await api(`/alumnos/${a.alumno_id}/rostro/probar`, { metodo: 'POST', datos: { imagen_base64: f.base64 }, espera: 30000 });
    const pct = (x) => (x == null ? '—' : `${Math.round(x * 100)}%`);
    const ok = r.resultado === 'coincide';
    const texto = ok ? `Reconocido · similitud ${pct(r.similitud)} (mínimo ${pct(r.umbral)})`
      : r.resultado === 'sin_rostro' ? 'No se detectó un rostro en la foto de prueba. Revisa la luz y el encuadre.'
      : r.resultado === 'no_coincide' ? `Se parece más a otra matrícula (${esc(r.parecido_a)}). Repite el escaneo con mejor luz.`
      : `Similitud ${pct(r.similitud)}, por debajo del mínimo ${pct(r.umbral)}. Repite el escaneo o ajusta FACIAL_UMBRAL_SIMILITUD.`;
    salida.innerHTML = `<div class="alert ${ok ? 'alert-success' : 'alert-warning'} small mb-0"><i class="bi ${ok ? 'bi-check-circle' : 'bi-exclamation-triangle'}"></i> ${texto}</div>`;
    escaner.querySelector('#indicacion').textContent = ok ? '¡Listo! Rostro reconocido' : 'Resultado de la prueba abajo';
    ajustarOvalo(escaner, 1, ok ? '#34d399' : '#fbbf24');
  } catch (e) {
    salida.innerHTML = `<div class="alert alert-danger small mb-0">${esc(e.message)}</div>`;
  }
}

/** Modal de registro guiado. alGuardar() se llama al terminar. */
export function registrarRostro(a, alGuardar) {
  let stream = null;
  let fotos = [];
  let ocupado = false;
  const c = modal(`<div class="modal-header"><div><h5 class="modal-title">Registrar rostro del alumno</h5>
      <div class="small text-secundario">${esc(a.nombre)} · ${esc(a.matricula)} · ${PASOS.length} fotos con distintos ángulos y distancias</div></div></div>
    <div class="modal-body">
      <div class="row g-3">
        <div class="col-lg-8">${escanerHtml}
          <div class="pasos-escaner mt-2" id="pasos">${PASOS.map((p, i) => `<span data-i="${i}" title="${NOMBRE_PASO[p.id]}">${i + 1}</span>`).join('')}</div>
        </div>
        <div class="col-lg-4">
          <div class="small mb-2"><b>Consejos</b></div>
          <ul class="small text-secundario ps-3 mb-3">
            <li>Luz de frente, sin contraluz (no te pongas de espaldas a una ventana).</li>
            <li>Sin gorra, cubrebocas ni lentes oscuros.</li>
            <li>Usa de preferencia la misma cámara del salón o del simulador.</li>
          </ul>
          <div class="miniaturas" id="miniaturas"></div>
          <div class="mt-2" id="prueba"></div>
          <label class="btn btn-link-app p-0 mt-2 small"><i class="bi bi-upload"></i> O sube de 3 a 10 fotos<input type="file" accept="image/jpeg,image/png" multiple hidden id="archivos"></label>
        </div>
      </div>
      <div class="form-check mt-3"><input class="form-check-input" type="checkbox" id="autorizo"><label class="form-check-label small" for="autorizo">
        Cuento con la autorización para el uso biométrico del alumno o de su tutor, cuando corresponda, conforme al aviso de privacidad.</label></div>
    </div>
    <div class="modal-footer">
      <button class="btn btn-light" data-bs-dismiss="modal">Cerrar</button>
      <button class="btn btn-light" id="btn-escanear"><i class="bi bi-person-bounding-box"></i> Comenzar escaneo</button>
      <button class="btn btn-primary" id="btn-guardar" disabled data-requiere="tidb">Registrar rostro</button>
    </div>`, { grande: true });

  const escaner = c.querySelector('#escaner');
  const video = escaner.querySelector('video');
  const btnEsc = c.querySelector('#btn-escanear');
  const btnGuardar = c.querySelector('#btn-guardar');
  const marcarPaso = (i, clase) => c.querySelector(`#pasos [data-i="${i}"]`)?.setAttribute('class', clase);
  const listo = () => { btnGuardar.disabled = ocupado || fotos.length < 3 || !c.querySelector('#autorizo').checked; };
  const pintarMiniaturas = () => {
    c.querySelector('#miniaturas').innerHTML = fotos.map((f) => `<figure class="${f.ok === false ? 'mal' : ''}"><img src="${f.url}" alt=""><figcaption>${esc(NOMBRE_PASO[f.paso] || f.paso)}${f.ok === false ? ' ✖' : ''}</figcaption></figure>`).join('');
  };
  c.querySelector('#autorizo').onchange = listo;

  abrirCamara(escaner).then((s) => { stream = s; if (!s) escaner.querySelector('#indicacion').textContent = 'Sin cámara: sube fotos con el enlace de la derecha'; });

  btnEsc.onclick = async () => {
    if (ocupado) return;
    if (!stream) { stream = await abrirCamara(escaner); if (!stream) return; }
    ocupado = true; listo();
    btnEsc.disabled = true;
    fotos = []; pintarMiniaturas();
    c.querySelector('#prueba').innerHTML = '';
    c.querySelectorAll('#pasos span').forEach((s) => s.removeAttribute('class'));
    let oscuras = 0;
    for (const [i, p] of PASOS.entries()) {
      marcarPaso(i, 'activo');
      ajustarOvalo(escaner, p.ovalo);
      escaner.querySelector('#indicacion').textContent = p.texto;
      await espera(1300);
      await cuentaRegresiva(escaner);
      const f = capturar(video);
      destello(escaner);
      const oscura = f.luz < 60;
      if (oscura) oscuras++;
      escaner.querySelector('#aviso-luz').classList.toggle('d-none', !oscura);
      fotos.push({ ...f, paso: p.id });
      marcarPaso(i, 'hecho');
      pintarMiniaturas();
      await espera(350);
    }
    ajustarOvalo(escaner, 1);
    escaner.querySelector('#indicacion').textContent = oscuras > 2 ? 'Hay poca luz: mejora la iluminación y repite' : 'Escaneo completo. Revisa las fotos y registra el rostro';
    btnEsc.innerHTML = '<i class="bi bi-arrow-repeat"></i> Repetir escaneo';
    btnEsc.disabled = false;
    ocupado = false; listo();
  };

  c.querySelector('#archivos').onchange = async (e) => {
    const archivos = [...e.target.files].slice(0, 10);
    fotos = await Promise.all(archivos.map((f, i) => new Promise((ok) => {
      const lector = new FileReader();
      lector.onload = () => ok({ url: lector.result, base64: String(lector.result).split(',')[1], paso: `Foto ${i + 1}` });
      lector.readAsDataURL(f);
    })));
    pintarMiniaturas();
    if (fotos.length < 3) toast('Selecciona al menos 3 fotos.', 'aviso');
    listo();
  };

  btnGuardar.onclick = async () => {
    ocupado = true; listo();
    btnGuardar.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Registrando…';
    try {
      const r = await api(`/alumnos/${a.alumno_id}/rostro`, {
        metodo: 'POST', espera: 120000,
        datos: { autorizacion: 1, imagenes: fotos.map((f) => ({ base64: f.base64, paso: f.paso })) },
      });
      toast(r.mensaje);
      (r.pasos || []).forEach((p, i) => { if (fotos[i]) fotos[i].ok = p.ok; });
      pintarMiniaturas();
      alGuardar?.();
      btnGuardar.innerHTML = '<i class="bi bi-check-lg"></i> Registrado';
      if (stream) await probar(a, escaner, video, c.querySelector('#prueba'));
      else c.querySelector('#prueba').innerHTML = '<div class="alert alert-success small mb-0">Rostro registrado.</div>';
      ocupado = false;
      return;
    } catch (err) {
      (err.detalles?.pasos || []).forEach((p, i) => { if (fotos[i]) fotos[i].ok = p.ok; });
      pintarMiniaturas();
      avisarError(err);
      btnGuardar.innerHTML = 'Registrar rostro';
    }
    ocupado = false; listo();
  };

  document.getElementById('modal').addEventListener('hidden.bs.modal', () => stream?.getTracks().forEach((t) => t.stop()), { once: true });
}

/** Modal para probar el reconocimiento sin registrar asistencia. */
export function probarRostro(a) {
  let stream = null;
  const c = modal(`<div class="modal-header"><div><h5 class="modal-title">Probar reconocimiento</h5>
      <div class="small text-secundario">${esc(a.nombre)} · ${esc(a.matricula)} · no registra asistencia</div></div></div>
    <div class="modal-body">${escanerHtml}<div class="mt-3" id="prueba"></div></div>
    <div class="modal-footer"><button class="btn btn-light" data-bs-dismiss="modal">Cerrar</button>
      <button class="btn btn-primary" id="btn-probar"><i class="bi bi-person-check"></i> Probar</button></div>`, { grande: true });
  const escaner = c.querySelector('#escaner');
  const b = c.querySelector('#btn-probar');
  abrirCamara(escaner).then((s) => { stream = s; escaner.querySelector('#indicacion').textContent = s ? 'Coloca tu cara en el óvalo y pulsa Probar' : 'Sin cámara'; });
  b.onclick = async () => {
    if (!stream) return;
    b.disabled = true;
    await probar(a, escaner, escaner.querySelector('video'), c.querySelector('#prueba'));
    b.disabled = false;
  };
  document.getElementById('modal').addEventListener('hidden.bs.modal', () => stream?.getTracks().forEach((t) => t.stop()), { once: true });
}

