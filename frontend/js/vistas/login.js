/** Pantallas 23 (Iniciar sesión) y 24 (Recuperar contraseña). */
import { api, sesion } from '../api.js';
import { estado } from '../estado.js';
import { alEnviar } from '../ui.js';

const presentacion = (titulo, texto) => `
  <section class="presentacion">
    <div class="marca p-0"><img src="img/logo.svg" alt="" class="marca-logo"><div><div class="nombre">asistencias</div><div class="sub">CONTROL ESCOLAR · NFC</div></div></div>
    <img class="ilustracion" src="img/ilustracion-salon.svg" alt="Maestra frente al pizarrón y alumno registrando su entrada con la tarjeta NFC">
    <h1>${titulo}</h1>
    <p class="lead-login">${texto}</p>
    <div class="puntos">
      <div class="punto"><i class="bi bi-credit-card-2-front ic-morado"></i><div><div class="fw-semibold">Registro con NFC</div><div class="small text-secundario">Lecturas vinculadas a cada estudiante.</div></div></div>
      <div class="punto"><i class="bi bi-pencil-square ic-ambar"></i><div><div class="fw-semibold">Gestión con respaldo</div><div class="small text-secundario">Asistencia manual cuando sea necesario.</div></div></div>
      <div class="punto"><i class="bi bi-bar-chart ic-teal"></i><div><div class="fw-semibold">Decisiones con datos</div><div class="small text-secundario">Horarios, incidencias y reportes claros.</div></div></div>
    </div>
    <div class="small text-secundario mt-4">Plataforma de asistencia institucional · 2026</div>
  </section>`;

/** Logo que se muestra arriba del formulario cuando la presentación se oculta (celular). */
const marcaMovil = '<div class="marca marca-movil p-0 mb-4"><img src="img/logo.svg" alt="" class="marca-logo"><div><div class="nombre">asistencias</div><div class="sub">CONTROL ESCOLAR · NFC</div></div></div>';

export function login({ alEntrar }) {
  const raiz = document.getElementById('raiz');
  raiz.innerHTML = `
    <div class="login">
      ${presentacion('Cada entrada cuenta.', 'La asistencia de tu institución, conectada en un solo lugar.')}
      <section class="acceso">
        <form id="f-login" novalidate>
          ${marcaMovil}
          <div class="banners mb-3 position-static" id="banners"></div>
          <div class="etiqueta-mini mb-2">ACCESO INSTITUCIONAL</div>
          <h2 class="h3 fw-bold titulo-acceso">Bienvenido de nuevo</h2>
          <p class="text-secundario">Ingresa con la cuenta que te asignó tu institución.</p>
          <div class="mb-3"><label class="form-label">Correo institucional</label>
            <input class="form-control" name="correo" type="email" autocomplete="username" placeholder="nombre@institucion.edu.mx" required></div>
          <div class="mb-2"><label class="form-label">Contraseña</label>
            <div class="input-group"><input class="form-control" name="contrasena" type="password" autocomplete="current-password" required>
            <button class="btn btn-light border" type="button" id="ver-pass">Mostrar</button></div></div>
          <div class="d-flex justify-content-between small mb-4"><span class="text-secundario"><i class="bi bi-lock"></i> Acceso seguro</span>
            <a href="#/recuperar">Olvidé mi contraseña</a></div>
          <button class="btn btn-primary w-100 py-2" type="submit" data-requiere="tidb">Iniciar sesión</button>
          <div class="alert alert-danger small mt-3 d-none" id="login-error"></div>
          <div class="border rounded-3 p-3 mt-4 small"><b>Tu acceso depende de tu rol</b><div class="text-secundario">Administración, prefectura y docentes autorizados.</div></div>
          <p class="text-secundario small mt-3 text-center">¿No tienes una cuenta? Solicita acceso a tu administrador.</p>
        </form>
      </section>
    </div>`;
  estado.pintar();
  const f = document.getElementById('f-login');
  f.querySelector('#ver-pass').onclick = (e) => {
    const i = f.elements.contrasena; i.type = i.type === 'password' ? 'text' : 'password';
    e.target.textContent = i.type === 'password' ? 'Mostrar' : 'Ocultar';
  };
  alEnviar(f, async (d) => {
    const err = document.getElementById('login-error');
    err.classList.add('d-none');
    try {
      const r = await api('/auth/login', { metodo: 'POST', datos: d });
      sesion.guardar(r);
      location.hash = '#/';
      alEntrar();
    } catch (e) {
      if (e.status === 401 || e.status === 403 || e.status === 429) {
        err.textContent = e.message; err.classList.remove('d-none');
        return;
      }
      throw e;
    }
  });
}

export function recuperar() {
  const raiz = document.getElementById('raiz');
  raiz.innerHTML = `
    <div class="login">
      ${presentacion('Vuelve a tu comunidad.', 'Recupera tu acceso y continúa gestionando la asistencia de tu institución.')}
      <section class="acceso">
        <form id="f-rec" novalidate>
          ${marcaMovil}
          <div class="banners mb-3 position-static" id="banners"></div>
          <div class="etiqueta-mini mb-2">ACCESO INSTITUCIONAL</div>
          <h2 class="h3 fw-bold titulo-acceso">Recupera tu contraseña</h2>
          <p class="text-secundario">Ingresa tu correo institucional. Si existe una cuenta asociada, recibirás un enlace para crear una nueva contraseña.</p>
          <div class="mb-4"><label class="form-label">Correo institucional</label>
            <input class="form-control" name="correo" type="email" placeholder="nombre@institucion.edu.mx" required></div>
          <button class="btn btn-primary w-100 py-2" type="submit">Enviar enlace de recuperación</button>
          <div class="alert alert-success small mt-3 d-none" id="rec-ok"></div>
          <a class="d-block text-center mt-3" href="#/login">Volver a iniciar sesión</a>
          <div class="border rounded-3 p-3 mt-4 small"><b>¿No recibiste el correo?</b><div class="text-secundario">Revisa la carpeta de correo no deseado. Si no tienes acceso al correo institucional, contacta al administrador.</div></div>
        </form>
      </section>
    </div>`;
  estado.pintar();
  alEnviar(document.getElementById('f-rec'), async (d) => {
    const r = await api('/auth/recuperar', { metodo: 'POST', datos: d });
    const ok = document.getElementById('rec-ok');
    ok.textContent = r.mensaje; ok.classList.remove('d-none');
  });
}
