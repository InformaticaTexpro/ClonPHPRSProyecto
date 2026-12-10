'use strict';
window.TexproJefaturaApi = {
  createTasks() {
    const active = new Map();
    let leaving = false;
    const cancel = name => {
      const controller = active.get(name);
      active.delete(name);
      controller?.abort();
    };
    return {
      get leaving() { return leaving; },
      hasActive: () => active.size > 0,
      cancel,
      begin(name) {
        cancel(name);
        const controller = new AbortController();
        if (leaving) controller.abort();
        else active.set(name, controller);
        return {
          signal:controller.signal,
          finish() { if (active.get(name) === controller) active.delete(name); }
        };
      },
      leave() {
        leaving = true;
        for (const name of active.keys()) cancel(name);
      }
    };
  },
  guardSidebarNavigation(tasks, dialog, navigate = href => location.assign(href)) {
    let pending = null;
    document.addEventListener('click', event => {
      const link = event.target.closest?.('#sidebarNav a[href]');
      if (!link || event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.metaKey
        || event.altKey || event.shiftKey || link.hasAttribute('download') || (link.target && link.target !== '_self')) return;
      const url = new URL(link.href);
      if (url.origin !== location.origin || url.protocol !== location.protocol || !url.pathname.startsWith('/src/modulo/')
        || (url.pathname === location.pathname && url.search === location.search)) return;
      if (!tasks.hasActive() && !tasks.leaving) return;
      event.preventDefault();
      event.stopPropagation();
      if (tasks.leaving || dialog.open) return;
      pending = {href:url.href, link};
      dialog.showModal();
    }, true);
    dialog.addEventListener('keydown', event => {
      if (event.key === 'Escape') event.stopPropagation();
      if (event.key !== 'Tab') return;
      const buttons = dialog.querySelectorAll('button:not(:disabled)');
      const first = buttons[0], last = buttons[buttons.length - 1];
      if (event.shiftKey ? document.activeElement === first : document.activeElement === last) {
        event.preventDefault();
        (event.shiftKey ? last : first).focus();
      }
    });
    const keepWaiting = event => {
      event.preventDefault();
      const link = pending?.link;
      pending = null;
      dialog.close();
      link?.focus({preventScroll:true});
    };
    dialog.addEventListener('submit', keepWaiting);
    dialog.addEventListener('cancel', keepWaiting);
    dialog.querySelector('[data-leave-dashboard]').addEventListener('click', () => {
      if (!pending || tasks.leaving) return;
      const {href} = pending;
      tasks.leave();
      pending = null;
      dialog.close();
      navigate(href);
    });
    window.addEventListener('pageshow', event => {
      if (event.persisted && tasks.leaving) location.reload();
    });
  },
  async request(path, {query, signal} = {}) {
    const suffix = query ? '?' + new URLSearchParams(query) : '';
    const response = await fetch('/api/jefatura-comercial' + path + suffix, {
      signal,
      headers: {Authorization: 'Bearer ' + (localStorage.getItem('token') || ''), Accept: 'application/json'}
    });
    signal?.throwIfAborted();
    if (response.status === 401 && window.TexproSession) return window.TexproSession.handleUnauthorized();
    const fail = message => Object.assign(new Error(message), {status: response.status});
    const invalid = 'El servidor devolvió una respuesta inválida. Revise el registro de la API.';
    const type = (response.headers.get('Content-Type') || '').split(';')[0].trim().toLowerCase();
    if (type !== 'application/json' && !type.endsWith('+json')) throw fail(invalid);
    let body;
    try { body = await response.json(); }
    catch (error) {
      if (error.name === 'AbortError') throw error;
      throw fail(invalid);
    }
    signal?.throwIfAborted();
    if (!body || typeof body !== 'object' || Array.isArray(body)) throw fail(invalid);
    if (!response.ok || body.ok !== true) {
      const message = typeof body.error === 'string' && !/<\/?[a-z]/i.test(body.error) ? body.error : '';
      throw fail(message || 'No se pudo cargar la información.');
    }
    return body;
  }
};
