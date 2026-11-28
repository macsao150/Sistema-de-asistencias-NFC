/**
 * Gateway de tiempo real (WebSockets).
 *
 *  Navegador  --ws://host/ws?token=JWT-->  este servidor  <--POST /publicar--  backend PHP
 *
 * - Los navegadores se conectan con su token de sesión (el mismo que usa la API)
 *   y se suscriben a canales: "global" y "sesion:<id>".
 * - El backend publica con POST /publicar {canal, tipo, datos} y la cabecera
 *   X-Internal-Secret (REALTIME_SECRET). Este puerto NO se expone a internet.
 * - No guarda estado: si se reinicia, los navegadores se reconectan solos y,
 *   mientras tanto, el frontend consulta la API cada 10 s (modo sondeo).
 *
 * Variables: PORT (8081), APP_SECRET (mismo que el backend), REALTIME_SECRET.
 */
const http = require('http');
const crypto = require('crypto');
const { WebSocketServer } = require('ws');

const PORT = Number(process.env.PORT || 8081);
const APP_SECRET = process.env.APP_SECRET || '';
const INTERNAL_SECRET = process.env.REALTIME_SECRET || '';

/** Valida el token HMAC-SHA256 emitido por App\Libraries\Auth\Token (PHP). */
function validarToken(token) {
  try {
    const [h, p, s] = String(token || '').split('.');
    if (!h || !p || !s) return null;
    const firma = crypto.createHmac('sha256', APP_SECRET).update(`${h}.${p}`).digest('base64url');
    if (firma.length !== s.length || !crypto.timingSafeEqual(Buffer.from(firma), Buffer.from(s))) return null;
    const claims = JSON.parse(Buffer.from(p, 'base64url').toString('utf8'));
    if (!claims.exp || claims.exp < Date.now() / 1000) return null;
    return claims;
  } catch {
    return null;
  }
}

/** canal -> Set<ws> */
const canales = new Map();
function suscribir(ws, canal) {
  if (!/^(global|sesion:\d+)$/.test(canal)) return;
  if (!canales.has(canal)) canales.set(canal, new Set());
  canales.get(canal).add(ws);
  ws.canales.add(canal);
}
function desuscribir(ws, canal) {
  canales.get(canal)?.delete(ws);
  ws.canales.delete(canal);
}
function publicar(canal, mensaje) {
  const subs = canales.get(canal);
  if (!subs) return 0;
  const texto = JSON.stringify(mensaje);
  let n = 0;
  for (const ws of subs) {
    if (ws.readyState === 1) { ws.send(texto); n++; }
  }
  return n;
}

const server = http.createServer((req, res) => {
  if (req.method === 'GET' && req.url === '/salud') {
    res.writeHead(200, { 'Content-Type': 'application/json' });
    return res.end(JSON.stringify({ ok: true, conexiones: wss.clients.size }));
  }
  if (req.method === 'POST' && req.url === '/publicar') {
    if (!INTERNAL_SECRET || req.headers['x-internal-secret'] !== INTERNAL_SECRET) {
      res.writeHead(401); return res.end();
    }
    let body = '';
    req.on('data', (c) => { body += c; if (body.length > 1e6) req.destroy(); });
    req.on('end', () => {
      try {
        const { canal, tipo, datos } = JSON.parse(body);
        const n = publicar(canal, { canal, tipo, datos, ts: new Date().toISOString() });
        res.writeHead(200, { 'Content-Type': 'application/json' });
        res.end(JSON.stringify({ entregados: n }));
      } catch {
        res.writeHead(400); res.end();
      }
    });
    return;
  }
  res.writeHead(404); res.end();
});

const wss = new WebSocketServer({ noServer: true });

server.on('upgrade', (req, socket, head) => {
  const url = new URL(req.url, 'http://x');
  if (!url.pathname.startsWith('/ws')) { socket.destroy(); return; }
  const claims = validarToken(url.searchParams.get('token'));
  if (!claims) {
    socket.write('HTTP/1.1 401 Unauthorized\r\n\r\n'); socket.destroy(); return;
  }
  wss.handleUpgrade(req, socket, head, (ws) => {
    ws.usuario = claims;
    ws.canales = new Set();
    ws.vivo = true;
    suscribir(ws, 'global');
    wss.emit('connection', ws);
  });
});

wss.on('connection', (ws) => {
  ws.on('pong', () => { ws.vivo = true; });
  ws.on('message', (raw) => {
    try {
      const m = JSON.parse(raw);
      if (m.accion === 'suscribir') suscribir(ws, String(m.canal));
      if (m.accion === 'desuscribir') desuscribir(ws, String(m.canal));
    } catch { /* mensaje inválido: se ignora */ }
  });
  ws.on('close', () => { for (const c of ws.canales) canales.get(c)?.delete(ws); });
  ws.send(JSON.stringify({ tipo: 'bienvenida', datos: { usuario: ws.usuario.nombre } }));
});

// Latido para cerrar conexiones muertas (cada 30 s).
setInterval(() => {
  for (const ws of wss.clients) {
    if (!ws.vivo) { ws.terminate(); continue; }
    ws.vivo = false; ws.ping();
  }
}, 30000);

server.listen(PORT, () => console.log(`[tiempo real] escuchando en :${PORT}`));
process.on('SIGTERM', () => { server.close(); process.exit(0); });
