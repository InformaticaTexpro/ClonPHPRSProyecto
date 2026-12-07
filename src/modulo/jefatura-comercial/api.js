'use strict';
window.TexproJefaturaApi = {
  async request(path, {query, signal} = {}) {
    const suffix = query ? '?' + new URLSearchParams(query) : '';
    const response = await fetch('/api/jefatura-comercial' + path + suffix, {
      signal,
      headers: {Authorization: 'Bearer ' + (localStorage.getItem('token') || ''), Accept: 'application/json'}
    });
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
    if (!body || typeof body !== 'object' || Array.isArray(body)) throw fail(invalid);
    if (!response.ok || body.ok !== true) {
      const message = typeof body.error === 'string' && !/<\/?[a-z]/i.test(body.error) ? body.error : '';
      throw fail(message || 'No se pudo cargar la información.');
    }
    return body;
  }
};
