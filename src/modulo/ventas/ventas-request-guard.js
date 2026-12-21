'use strict';

(() => {
  document.documentElement.classList.add('ventas-guard');
  const active = new Map();
  const cola = [];
  let limite = Infinity;
  let plazo = 0;
  let enCurso = 0;
  let profundidadLote = 0;
  let dashboard = false;
  let mostrarSalida;
  let leaving = false;
  let pending = null;
  let dialog;

  function getDialog() {
    if (dialog) return dialog;
    dialog = document.createElement('dialog');
    dialog.className = 'ventas-leave-dialog';
    dialog.setAttribute('aria-modal', 'true');
    dialog.setAttribute('aria-labelledby', 'ventasLeaveTitle');
    dialog.setAttribute('aria-describedby', 'ventasLeaveDescription');
    dialog.innerHTML = `<header class="tabla-header"><h2 id="ventasLeaveTitle" class="tabla-titulo">Procesamiento en curso</h2></header>
      <p id="ventasLeaveDescription">Todavía se está procesando información. Puedes continuar esperando o cancelar la carga pendiente y salir.</p>
      <form method="dialog">
        <button class="btn-buscar btn-buscar--ghost" autofocus>Continuar esperando</button>
        <button type="button" class="btn-buscar ventas-leave-action">Cancelar y salir</button>
      </form>`;
    if (dashboard) {
      dialog.querySelector('h2').textContent = 'Dashboard en proceso de carga';
      dialog.querySelector('p').textContent = 'El Dashboard todavía está consultando información. Si cambias de menú, se interrumpirá la carga pendiente del navegador.';
      dialog.querySelector('button').textContent = 'Permanecer aquí';
      dialog.querySelector('.ventas-leave-action').textContent = 'Cambiar de menú';
    }
    const stay = event => {
      event.preventDefault();
      const link = pending?.link;
      pending = null;
      dialog.close();
      link?.focus({preventScroll:true});
    };
    dialog.addEventListener('submit', stay);
    dialog.addEventListener('cancel', stay);
    dialog.addEventListener('keydown', event => {
      if (event.key === 'Escape') event.stopPropagation();
      if (event.key !== 'Tab') return;
      const [first,last] = dialog.querySelectorAll('button');
      if (document.activeElement === (event.shiftKey ? first : last)) {
        event.preventDefault();
        (event.shiftKey ? last : first).focus();
      }
    });
    dialog.querySelector('.ventas-leave-action').addEventListener('click', () => {
      if (!pending || leaving) return;
      const {href} = pending;
      leaving = true;
      pending = null;
      for (const controller of active.keys()) controller.abort();
      active.clear();
      dialog.close();
      mostrarSalida?.();
      location.assign(href);
    });
    document.body.append(dialog);
    return dialog;
  }

  document.addEventListener('click', event => {
    const link = event.target.closest?.('#sidebarNav a[href]');
    if (!link || event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey
      || link.hasAttribute('download') || (link.target && link.target !== '_self')) return;
    const target = new URL(link.href,location.href);
    if (target.origin !== location.origin || target.protocol !== location.protocol || !target.pathname.startsWith('/src/modulo/')
      || (target.pathname === location.pathname && target.search === location.search)) return;
    if (!active.size && !leaving) return;
    event.preventDefault();
    event.stopPropagation();
    if (leaving || dialog?.open) return;
    pending = {link, href:target.href};
    getDialog().showModal();
  }, true);

  window.addEventListener('pageshow', event => {
    if (event.persisted && leaving) location.reload();
  });

  function procesarCola() {
    if (leaving || profundidadLote) return;
    while (enCurso < limite && cola.length) cola.shift().iniciar();
  }

  window.VentasRequestGuard = {
    isLeaving: () => leaving,
    configurarDashboard(concurrencia, tiempoEspera, alSalir) {
      dashboard = true;
      limite = concurrencia;
      plazo = tiempoEspera;
      mostrarSalida = alSalir;
    },
    actualizarCola(operacion) {
      profundidadLote++;
      try { operacion(); }
      finally {
        profundidadLote--;
        procesarCola();
      }
    },
    cancelarRutas(prefijos) {
      for (const [controller, url] of active) {
        if (typeof url === 'string' && prefijos.some(prefijo => url.startsWith(prefijo))) controller.abort();
      }
    },
    json(url, options = {}, prioridad = Infinity) {
      const controller = new AbortController();
      if (leaving) controller.abort();
      const signal = options.signal ? AbortSignal.any([controller.signal,options.signal]) : controller.signal;
      return new Promise((resolve, reject) => {
        if (signal.aborted) return reject(signal.reason);
        let iniciada = false;
        let temporizador;
        const terminar = (notificar, resultado) => {
          if (!active.delete(controller)) return;
          signal.removeEventListener('abort', cancelar);
          clearTimeout(temporizador);
          if (iniciada) enCurso--;
          else cola.splice(cola.indexOf(solicitud), 1);
          notificar(resultado);
          procesarCola();
        };
        const cancelar = () => terminar(reject, signal.reason);
        const iniciar = async () => {
          iniciada = true;
          enCurso++;
          if (plazo) temporizador = setTimeout(() => controller.abort(
            new DOMException('Se agotó el tiempo de espera.', 'TimeoutError')), plazo);
          try {
            const response = await fetch(url, {...options,signal});
            signal.throwIfAborted();
            const data = await response.json();
            signal.throwIfAborted();
            terminar(resolve, {response,data});
          } catch (error) {
            terminar(reject, error);
          }
        };
        const solicitud = {iniciar, prioridad};
        active.set(controller, url);
        signal.addEventListener('abort', cancelar, {once:true});
        const siguiente = cola.findIndex(pendiente => pendiente.prioridad > prioridad);
        cola.splice(siguiente === -1 ? cola.length : siguiente, 0, solicitud);
        procesarCola();
      });
    }
  };
})();
