'use strict';

(function () {
  if (window.GICOTEXRealtime) return;

  const POLL_MS = 8 * 1000;
  const LECTURA_MAX_MS = 30 * 1000;
  const NO_LEIDOS = '/api/mensajeria/no-leidos';
  const BADGE_ALERTAS = '/api/alertas/badge';
  const TOAST_WRAP_ID = 'gicotexRealtimeToasts';
  const REALTIME_STYLE_ID = 'gicotexRealtimeStyles';

  const state = {
    pollTimer: null,
    unreadTotal: 0,
    unreadInitialized: false,
  };

  function getToken() {
    return localStorage.getItem('token') || sessionStorage.getItem('token') || '';
  }

  const lecturas = new Map();
  const alRetomar = new Set();
  let tokenActual = getToken();
  let suspendido = false;
  let ingreso;
  let despachoInicial = false;
  let liberarIngreso;

  function entrada(url) {
    const destino = new URL(url, location.origin);
    if (destino.origin !== location.origin) throw new TypeError('La lectura debe ser local.');
    destino.searchParams.sort();
    const clave = destino.pathname + destino.search;
    if (!lecturas.has(clave)) lecturas.set(clave, {url:clave, consumidores:new Set(), inicio:-Infinity});
    return lecturas.get(clave);
  }

  function publicar(registro, datos) {
    registro.datos = datos;
    for (const consumidor of registro.consumidores) {
      try { consumidor(datos); }
      catch (error) { console.warn('[consumidor notificaciones]', error.message); }
    }
  }

  function cancelar(registro) {
    const anterior = registro.activa;
    registro.activa = null;
    registro.pendiente = null;
    anterior?.controller.abort();
  }

  function cambiarSesion() {
    const token = getToken();
    if (token === tokenActual) return;
    tokenActual = token;
    for (const registro of lecturas.values()) {
      cancelar(registro);
      registro.inicio = -Infinity;
      publicar(registro, null);
    }
    if (token && !suspendido) queueMicrotask(retomar);
  }

  function solicitar(registro, {renovar = false, intervalo = 0, disponible = () => true} = {}) {
    cambiarSesion();
    if (suspendido || !tokenActual || !disponible()) return Promise.resolve(null);
    if (renovar) cancelar(registro);
    if (registro.activa) {
      if (intervalo && performance.now() - registro.inicio >= intervalo) {
        registro.pendiente = disponible;
      }
      return registro.activa.promesa;
    }
    if (intervalo && performance.now() - registro.inicio < intervalo) return Promise.resolve(registro.datos ?? null);

    const token = tokenActual;
    const controller = new AbortController();
    const signal = AbortSignal.any([controller.signal, AbortSignal.timeout(LECTURA_MAX_MS)]);
    const actual = {controller};
    registro.inicio = performance.now();
    registro.activa = actual;
    actual.promesa = (async () => {
      let cancelarEspera;
      try {
        const abortada = new Promise((_, reject) => {
          cancelarEspera = () => reject(signal.reason);
          signal.addEventListener('abort', cancelarEspera, {once:true});
        });
        const descarga = (async () => {
          const res = await fetch(registro.url, {headers:{Authorization:`Bearer ${token}`}, signal});
          const datos = await res.json();
          if (!res.ok || !datos?.ok) throw new Error(`HTTP ${res.status}`);
          return datos;
        })();
        const datos = await Promise.race([descarga, abortada]);
        if (registro.activa !== actual || getToken() !== token || signal.aborted) return null;
        publicar(registro, datos);
        return datos;
      } catch (error) {
        if (registro.activa === actual && getToken() === token && !controller.signal.aborted) {
          console.warn('[lecturas notificaciones]', registro.url.split('?')[0], error.message);
        }
        return null;
      } finally {
        signal.removeEventListener('abort', cancelarEspera);
        if (registro.activa === actual) {
          registro.activa = null;
          const pendiente = registro.pendiente;
          registro.pendiente = null;
          if (pendiente) void solicitar(registro, {disponible:pendiente});
        }
      }
    })();
    return actual.promesa;
  }

  function iniciarSondeo(accion) {
    if (!ingreso) {
      ingreso = document.getElementById('dashboardProgreso') && !despachoInicial
        ? new Promise(resolve => {
          const limite = setTimeout(resolve, POLL_MS);
          liberarIngreso = () => { clearTimeout(limite); resolve(); };
        })
        : Promise.resolve();
    }
    void ingreso.then(() => { if (!suspendido) accion(); });
  }

  function retomar() {
    if (suspendido || !getToken()) return;
    for (const accion of alRetomar) accion();
  }

  function suspender() {
    suspendido = true;
    for (const registro of lecturas.values()) cancelar(registro);
  }

  window.addEventListener('pagehide', suspender);
  window.addEventListener('pageshow', () => {
    if (!suspendido || window.VentasRequestGuard?.isLeaving()) return;
    suspendido = false;
    cambiarSesion();
    retomar();
  });
  window.addEventListener('texpro:auth-updated', cambiarSesion);
  window.addEventListener('storage', event => {
    if (event.key === 'token' || event.key === null) cambiarSesion();
  });

  window.GICOTEXLecturas = {
    leer: (url, opciones) => solicitar(entrada(url), opciones),
    suscribir(url, consumidor) {
      cambiarSesion();
      const registro = entrada(url);
      registro.consumidores.add(consumidor);
      if (registro.datos) consumidor(registro.datos);
    },
    iniciarSondeo,
    primerDespacho() {
      despachoInicial = true;
      liberarIngreso?.();
      liberarIngreso = null;
    },
    alRetomar: accion => alRetomar.add(accion),
    suspender,
  };

  function ensureStyles() {
    if (document.getElementById(REALTIME_STYLE_ID)) return;
    const style = document.createElement('style');
    style.id = REALTIME_STYLE_ID;
    style.textContent = `
      .gicotex-toast-wrap {
        position: fixed;
        right: 16px;
        bottom: 16px;
        z-index: 4000;
        display: flex;
        flex-direction: column;
        gap: 10px;
        pointer-events: none;
      }
      .gicotex-toast {
        min-width: 260px;
        max-width: 360px;
        background: rgba(10, 16, 25, 0.96);
        color: #fff;
        border-radius: 16px;
        padding: 12px 14px;
        box-shadow: 0 18px 36px rgba(0, 0, 0, 0.22);
        border: 1px solid rgba(255, 255, 255, 0.08);
        pointer-events: auto;
      }
      .gicotex-toast__title {
        font-weight: 800;
        font-size: 0.92rem;
        margin: 0 0 4px;
      }
      .gicotex-toast__body {
        font-size: 0.83rem;
        line-height: 1.35;
        color: rgba(255, 255, 255, 0.9);
        margin: 0;
      }
    `;
    document.head.appendChild(style);
  }

  function ensureToastWrap() {
    ensureStyles();
    let wrap = document.getElementById(TOAST_WRAP_ID);
    if (!wrap) {
      wrap = document.createElement('div');
      wrap.id = TOAST_WRAP_ID;
      wrap.className = 'gicotex-toast-wrap';
      document.body.appendChild(wrap);
    }
    return wrap;
  }

  function escapeHtml(value) {
    return String(value ?? '')
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#39;');
  }

  function showToast(title, body) {
    const wrap = ensureToastWrap();
    const toast = document.createElement('div');
    toast.className = 'gicotex-toast';
    toast.innerHTML = `
      <div class="gicotex-toast__title">${escapeHtml(title)}</div>
      <p class="gicotex-toast__body">${escapeHtml(body)}</p>
    `;
    wrap.appendChild(toast);
    setTimeout(() => {
      toast.style.opacity = '0';
      toast.style.transform = 'translateY(8px)';
      toast.style.transition = 'opacity .2s ease, transform .2s ease';
      setTimeout(() => toast.remove(), 220);
    }, 3200);
  }

  function setBadge(id, value) {
    const el = document.getElementById(id);
    if (!el) return;
    const total = Number(value || 0);
    if (total > 0) {
      el.textContent = total > 99 ? '99+' : String(total);
      el.style.display = 'flex';
    } else {
      el.textContent = '0';
      el.style.display = 'none';
    }
  }

  function publicarChat(data) {
    const total = Number(data?.data?.total || 0);
    const previous = Number(state.unreadTotal || 0);
    const initialized = state.unreadInitialized;
    state.unreadTotal = total;
    state.unreadInitialized = Boolean(data);
    setBadge('unreadHeaderCount', total);
    setBadge('texproMensajeriaBadge', total);
    window.GICOTEXMensajeriaWidgetRealtime?.publicarNoLeidos?.(total);
    if (data && initialized && total > previous) {
      const delta = total - previous;
      showToast('Nuevo mensaje', delta === 1 ? 'Tienes un mensaje sin leer.' : `Tienes ${delta} mensajes nuevos sin leer.`);
    }
  }

  function publicarAlertas(data) {
    const total = Number(data?.total || 0);
    setBadge('navBadgeAlertas', total);
    setBadge('texproAlertasCampanaBadge', total);
  }

  const refreshChatBadge = opciones => solicitar(entrada(NO_LEIDOS), opciones);
  const refreshAlertBadge = opciones => solicitar(entrada(BADGE_ALERTAS), opciones);

  async function syncBadges(opciones) {
    await Promise.all([refreshChatBadge(opciones), refreshAlertBadge(opciones)]);
  }

  let presenciaEnCurso;
  function syncPresence() {
    if (suspendido || !getToken()) return Promise.resolve();
    if (presenciaEnCurso) return presenciaEnCurso;
    const apis = [window.GICOTEXMensajeriaRealtime, window.GICOTEXMensajeriaWidgetRealtime].filter(Boolean);
    presenciaEnCurso = Promise.allSettled(apis.map(async api => api.refreshPresence?.()))
      .finally(() => { presenciaEnCurso = null; });
    return presenciaEnCurso;
  }

  let chatEnCurso;
  function syncChatViews() {
    if (suspendido || !getToken()) return Promise.resolve();
    if (chatEnCurso) return chatEnCurso;
    const apis = [window.GICOTEXMensajeriaRealtime, window.GICOTEXMensajeriaWidgetRealtime].filter(Boolean);
    chatEnCurso = Promise.allSettled(apis.map(async api => {
      const tasks = [];
      if (typeof api.refreshConversations === 'function') tasks.push(api.refreshConversations());
      if (typeof api.refreshActiveConversation === 'function') tasks.push(api.refreshActiveConversation());
      return Promise.all(tasks);
    })).finally(() => { chatEnCurso = null; });
    return chatEnCurso;
  }

  function startPolling() {
    if (state.pollTimer) return;
    state.pollTimer = setInterval(() => {
      void syncBadges({intervalo:POLL_MS});
      syncChatViews();
    }, POLL_MS);
  }

  function stopPolling() {
    if (!state.pollTimer) return;
    clearInterval(state.pollTimer);
    state.pollTimer = null;
  }

  async function connect() {
    return null;
  }

  function init() {
    window.GICOTEXLecturas.suscribir(NO_LEIDOS, publicarChat);
    window.GICOTEXLecturas.suscribir(BADGE_ALERTAS, publicarAlertas);
    const actualizar = () => {
      if (suspendido || !getToken()) return;
      void syncBadges();
      void syncPresence().catch(() => {});
      void syncChatViews();
    };
    alRetomar.add(actualizar);
    iniciarSondeo(() => { actualizar(); startPolling(); });

    let foco;
    const refreshOnFocus = () => {
      if (document.hidden || suspendido) return;
      clearTimeout(foco);
      foco = setTimeout(() => { if (!document.hidden) iniciarSondeo(actualizar); }, 50);
    };
    window.addEventListener('focus', refreshOnFocus, { passive: true });
    document.addEventListener('visibilitychange', () => {
      if (!document.hidden) {
        refreshOnFocus();
      }
    }, { passive: true });
  }

  window.GICOTEXRealtime = {
    connect,
    syncBadges,
    showToast,
    refreshChatBadge,
    refreshAlertBadge,
    syncPresence,
    syncChatViews,
    startPolling,
    stopPolling,
    isConnected: () => false,
  };

  window.dispatchEvent(new Event('gicotex:lecturas-listas'));

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init, { once: true });
  } else {
    init();
  }
})();
