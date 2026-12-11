'use strict';

(() => {
  document.documentElement.classList.add('ventas-guard');
  const active = new Set();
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
      for (const controller of active) controller.abort();
      active.clear();
      dialog.close();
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

  window.VentasRequestGuard = {
    isLeaving: () => leaving,
    async json(url, options = {}) {
      const controller = new AbortController();
      if (leaving) controller.abort();
      const signal = options.signal ? AbortSignal.any([controller.signal,options.signal]) : controller.signal;
      signal.throwIfAborted();
      active.add(controller);
      try {
        const response = await fetch(url, {...options,signal});
        signal.throwIfAborted();
        const data = await response.json();
        signal.throwIfAborted();
        return {response,data};
      } finally {
        active.delete(controller);
      }
    }
  };
})();
