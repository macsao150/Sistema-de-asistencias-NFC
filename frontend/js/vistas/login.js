/** Pantallas 23 (Iniciar sesión) y 24 (Recuperar contraseña). */
import { api, sesion } from '../api.js';
import { estado } from '../estado.js';
import { alEnviar } from '../ui.js';

const presentacion = (titulo, texto) => `
  <section class="presentacion">
    <div class="marca p-0"><div class="nombre text-white">asistencias</div><div class="sub text-white-50">CONTROL ESCOLAR · NFC</div></div>
    <h1>${titulo}</h1>
    <p class="opacity-75">${texto}</p>
    <div class="punto"><b>01</b><div><div class="fw-semibold">Registro con NFC</div><div class="opacity-75 small">Lecturas vinculadas a cada estudiante.</div></div></div>
    <div class="punto"><b>02</b><div><div class="fw-semibold">Gestión con respaldo</div><div class="opacity-75 small">Asistencia manual cuando sea necesario.</div></div></div>
    <div class="punto"><b>03</b><div><div class="fw-semibold">Decisiones con datos</div><div class="opacity-75 small">Horarios, incidencias y reportes claros.</div></div></div>
    <div class="small opacity-50 mt-5">Plataforma de asistencia institucional · 2026</div>
  </section>`;

export function login({ alEntrar }) {
  const raiz = document.getElementById('raiz');
  raiz.innerHTML = `
    <div class="login">
      ${presentacion('Cada entrada cuenta.', 'La asistencia de tu institución, conectada en un solo lugar.')}
      <section class="acceso">
        <form id="f-login" novalidate>
          <div class="banners mb-3 position-static" id="banners"></div>
          <div class="etiqueta-mini mb-2">ACCESO INSTITUCIONAL</div>
          <h2 class="h3 fw-semibold">Bienvenido de nuevo</h2>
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
          <div class="banners mb-3 position-static" id="banners"></div>
          <div class="etiqueta-mini mb-2">ACCESO INSTITUCIONAL</div>
          <h2 class="h3 fw-semibold">Recupera tu contraseña</h2>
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
