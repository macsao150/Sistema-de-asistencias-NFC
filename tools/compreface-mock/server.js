/**
 * SIMULADOR de CompreFace SOLO PARA DESARROLLO Y PRUEBAS.
 * Implementa el subconjunto de la API que usa el backend:
 *   POST /api/v1/recognition/faces?subject=X   registra una imagen para el sujeto
 *   POST /api/v1/recognition/recognize         reconoce: si la imagen (bytes) es
 *                                              idéntica a una registrada, devuelve
 *                                              ese sujeto con similitud 0.99
 *   GET  /api/v1/recognition/subjects
 * Una imagen cuyo contenido empiece con "NOFACE" simula "no se detectó rostro".
 * En producción se usa CompreFace real (ver docs/03-...md).
 */
const http = require('http');
const crypto = require('crypto');
const caras = new Map(); // hash -> subject
const leer = (req) => new Promise((r) => { let b = ''; req.on('data', (c) => (b += c)); req.on('end', () => r(b)); });
const json = (res, code, obj) => { res.writeHead(code, { 'Content-Type': 'application/json' }); res.end(JSON.stringify(obj)); };

http.createServer(async (req, res) => {
  const url = new URL(req.url, 'http://x');
  if (req.headers['x-api-key'] !== (process.env.API_KEY || 'mock')) return json(res, 401, { message: 'bad key' });
  if (req.method === 'GET' && url.pathname === '/api/v1/recognition/subjects') return json(res, 200, { subjects: [...new Set(caras.values())] });
  if (req.method === 'POST') {
    const body = JSON.parse((await leer(req)) || '{}');
    const bin = Buffer.from(body.file || '', 'base64');
    if (bin.subarray(0, 6).toString() === 'NOFACE') return json(res, 400, { message: 'No face is found in the given image', code: 28 });
    const h = crypto.createHash('sha256').update(bin).digest('hex');
    if (url.pathname === '/api/v1/recognition/faces') {
      caras.set(h, url.searchParams.get('subject'));
      return json(res, 201, { image_id: h.slice(0, 32), subject: url.searchParams.get('subject') });
    }
    if (url.pathname === '/api/v1/recognition/recognize') {
      const s = caras.get(h);
      return json(res, 200, { result: [{ box: {}, subjects: s ? [{ subject: s, similarity: 0.99 }] : [] }] });
    }
  }
  json(res, 404, { message: 'not found' });
}).listen(8000, () => console.log('[compreface-mock] :8000'));
