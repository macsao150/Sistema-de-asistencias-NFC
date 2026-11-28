/**
 * Conexión WebSocket con el gateway de tiempo real (/ws).
 *
 * - Se reconecta sola con espera creciente (1, 2, 4… hasta 30 s).
 * - Mientras NO hay WebSocket, las pantallas suscritas reciben un "tic" cada
 *   10 s para volver a consultar la API (modo sondeo). Así la lista del
 *   profesor sigue actualizándose aunque el gateway esté caído.
 *
 * Uso:
 *   const quitar = tiempoReal.escuchar('sesion:12', (msg) => ..., () => recargar());
 *   quitar();  // al salir de la pantalla
 */
import { sesion } from './api.js';
import { estado } from './estado.js';

class TiempoReal {
  constructor() {
    this.ws = null;
    this.oyentes = new Map(); // canal -> Set<{alMensaje, alSondeo}>
    this.intento = 0;
    this.sondeo = null;
    this.conectado = false;
  }

  conectar() {
    if (!sesion.token || this.ws) return;
    const proto = location.protocol === 'https:' ? 'wss' : 'ws';
    let ws;
    try {
      ws = new WebSocket(`${proto}://${location.host}/ws?token=${encodeURIComponent(sesion.token)}`);
    } catch {
      return this.programarReconexion();
    }
    this.ws = ws;
    ws.onopen = () => {
      this.conectado = true;
      this.intento = 0;
      this.detenerSondeo();
      for (const canal of this.oyentes.keys()) this.enviar({ accion: 'suscribir', canal });
      this.emitirEstado();
    };
    ws.onmessage = (ev) => {
      let m; try { m = JSON.parse(ev.data); } catch { return; }
      if (m.tipo === 'salud') estado.verificar();
      for (const o of this.oyentes.get(m.canal) || []) o.alMensaje?.(m);
    };
    ws.onclose = () => {
      this.ws = null;
      this.conectado = false;
      this.emitirEstado();
      this.iniciarSondeo();
      this.programarReconexion();
    };
    ws.onerror = () => ws.close();
  }

  desconectar() {
    this.intento = -1;
    this.ws?.close();
    this.ws = null;
    this.detenerSondeo();
  }

  programarReconexion() {
    if (this.intento < 0 || !sesion.token) return;
    const espera = Math.min(30, 2 ** this.intento) * 1000;
    this.intento += 1;
    setTimeout(() => this.conectar(), espera);
  }

  enviar(obj) { if (this.ws?.readyState === 1) this.ws.send(JSON.stringify(obj)); }

  escuchar(canal, alMensaje, alSondeo) {
    if (!this.oyentes.has(canal)) {
      this.oyentes.set(canal, new Set());
      this.enviar({ accion: 'suscribir', canal });
    }
    const o = { alMensaje, alSondeo };
    this.oyentes.get(canal).add(o);
    if (!this.conectado) this.iniciarSondeo();
    return () => {
      this.oyentes.get(canal)?.delete(o);
      if (!this.oyentes.get(canal)?.size) {
        this.oyentes.delete(canal);
        if (canal !== 'global') this.enviar({ accion: 'desuscribir', canal });
      }
    };
  }

  iniciarSondeo() {
    if (this.sondeo) return;
    this.sondeo = setInterval(() => {
      for (const set of this.oyentes.values()) for (const o of set) o.alSondeo?.();
    }, 10000);
  }

  detenerSondeo() { clearInterval(this.sondeo); this.sondeo = null; }

  emitirEstado() { window.dispatchEvent(new CustomEvent('tiempo-real', { detail: { conectado: this.conectado } })); }
}

export const tiempoReal = new TiempoReal();
