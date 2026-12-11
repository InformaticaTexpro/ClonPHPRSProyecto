'use strict';

(function () {
  const guard = window.VentasRequestGuard;
  const API = '/api/cotizaciones';
  const token = () => localStorage.getItem('token');

  const $ = id => document.getElementById(id);
  let loadController, clientController, clientTimer;
  let selectedClient = '', activeClient = -1;
  const estado = {
    resumen: null,
    listado: [],
    total: 0,
    page: 1,
    limit: 20,
  };

  function formatCLP(value) {
    const n = Number(value || 0);
    return new Intl.NumberFormat('es-CL', { style: 'currency', currency: 'CLP', maximumFractionDigits: 0 }).format(n);
  }

  function escHtml(value) {
    if (value == null) return '';
    return String(value)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#x27;');
  }

  function setText(id, value) {
    const el = document.getElementById(id);
    if (el) {
      el.textContent = value;
    }
  }

  function showStatus(message, tipo = 'error') {
    const el = document.getElementById('dashboardStatus');
    if (!el) return;
    el.hidden = false;
    el.dataset.tipo = tipo;
    el.textContent = message;
  }

  function hideStatus() {
    const el = document.getElementById('dashboardStatus');
    if (!el) return;
    el.hidden = true;
    el.textContent = '';
    delete el.dataset.tipo;
  }

  function setLoading(isLoading) {
    const overlay = document.getElementById('cotizacionesLoading');
    const main = document.getElementById('cotizacionesMain');
    if (overlay) {
      overlay.classList.toggle('is-open', isLoading);
      overlay.setAttribute('aria-hidden', isLoading ? 'false' : 'true');
    }
    if (main) {
      main.setAttribute('aria-busy', isLoading ? 'true' : 'false');
    }
  }

  function resetDates() {
    const formatter = new Intl.DateTimeFormat('es-CL', {timeZone: 'America/Santiago', year: 'numeric', month: '2-digit', day: '2-digit'});
    const {year, month, day} = Object.fromEntries(formatter.formatToParts(new Date()).map(({type, value}) => [type, value]));
    $('filtroDesde').value = `${year}-${month}-01`;
    $('filtroHasta').value = `${year}-${month}-${day}`;
  }

  function getFilters() {
    const data = {
      desde: $('filtroDesde').value,
      hasta: $('filtroHasta').value,
      vendedor: document.getElementById('filtroVendedor')?.value?.trim() || '',
      estado: document.getElementById('filtroEstado')?.value?.trim() || '',
      cliente: document.getElementById('filtroCliente')?.value?.trim() || '',
      numero: document.getElementById('filtroNumero')?.value?.trim() || '',
    };
    if (data.vendedor === '') delete data.vendedor;
    if (data.estado === '') delete data.estado;
    if (data.cliente === '') delete data.cliente;
    if (data.numero === '') delete data.numero;
    if (selectedClient) {
      delete data.cliente;
      data.clienteCod = selectedClient;
    }
    return data;
  }

  async function fetchJson(url, signal) {
    const {response: res, data} = await guard.json(url, {
      signal,
      headers: { Authorization: `Bearer ${token()}` },
    });
    if (!res.ok || !data.ok) {
      throw new Error(data.error || `HTTP ${res.status}`);
    }
    return data;
  }

  function closeClients() {
    clearTimeout(clientTimer);
    clientController?.abort();
    const input = $('filtroCliente');
    const list = $('cotizacionesClientes');
    list.replaceChildren();
    list.hidden = true;
    activeClient = -1;
    input.setAttribute('aria-expanded', 'false');
    input.removeAttribute('aria-activedescendant');
  }

  async function searchClients(query) {
    if (guard.isLeaving()) return;
    const {signal} = clientController = new AbortController();
    const params = new URLSearchParams({q: query, vendedor: $('filtroVendedor').value});
    try {
      const {clientes} = await fetchJson(`${API}/clientes?${params}`, signal);
      if (signal.aborted || guard.isLeaving() || !clientes.length) return;
      const list = $('cotizacionesClientes');
      list.replaceChildren(...clientes.map(({codigo, nombre}, index) => {
        const option = document.createElement('li');
        option.id = `cotizacionesCliente-${index}`;
        option.dataset.codigo = codigo;
        option.textContent = `${codigo} · ${nombre}`;
        option.setAttribute('role', 'option');
        option.setAttribute('aria-selected', 'false');
        return option;
      }));
      list.hidden = false;
      $('filtroCliente').setAttribute('aria-expanded', 'true');
    } catch (error) {
      if (!signal.aborted && !guard.isLeaving() && error.name !== 'AbortError') showStatus(error.message);
    }
  }

  function selectClient(option) {
    selectedClient = option.dataset.codigo;
    $('filtroCliente').value = option.textContent;
    void cargarTodo();
  }

  function bindClients() {
    const input = $('filtroCliente');
    const list = $('cotizacionesClientes');
    input.addEventListener('input', () => {
      selectedClient = '';
      closeClients();
      const query = input.value.trim();
      if (query.length >= 2) clientTimer = setTimeout(() => void searchClients(query), 180);
    });
    input.addEventListener('blur', closeClients);
    list.addEventListener('pointerdown', event => event.preventDefault());
    list.addEventListener('click', event => {
      const option = event.target.closest('[data-codigo]');
      if (option) selectClient(option);
    });
    input.addEventListener('keydown', event => {
      if (event.key === 'Enter') {
        event.preventDefault();
        if (activeClient >= 0) selectClient(list.children[activeClient]);
        else void cargarTodo();
      } else if (event.key === 'Escape' && !list.hidden) {
        event.stopPropagation();
        closeClients();
      } else if (!list.hidden && ['ArrowDown', 'ArrowUp'].includes(event.key)) {
        event.preventDefault();
        const total = list.children.length;
        const step = event.key === 'ArrowDown' ? 1 : -1;
        activeClient = activeClient < 0 && step < 0 ? total - 1 : (activeClient + step + total) % total;
        [...list.children].forEach((option, index) => option.setAttribute('aria-selected', String(index === activeClient)));
        input.setAttribute('aria-activedescendant', list.children[activeClient].id);
        list.children[activeClient].scrollIntoView({block: 'nearest'});
      }
    });
  }

  function renderResumenCards() {
    if (!estado.resumen) {
      setText('kpiMesCount', '—');
      setText('kpiMesMonto', 'Monto cotizado: —');
      setText('kpiTotalCount', '—');
      setText('kpiTotalMonto', 'Monto histórico: —');
      setText('kpiMontoMes', '—');
      setText('kpiMontoTotal', '—');
      return;
    }

    const mes = estado.resumen.mes || {};
    const total = estado.resumen.total || {};
    setText('kpiMesCount', `${Number(mes.totalCotizaciones || 0).toLocaleString('es-CL')}`);
    setText('kpiMesMonto', `Monto cotizado: ${formatCLP(mes.montoCotizado || 0)}`);
    setText('kpiTotalCount', `${Number(total.totalCotizaciones || 0).toLocaleString('es-CL')}`);
    setText('kpiTotalMonto', `Monto histórico: ${formatCLP(total.montoCotizado || 0)}`);
    setText('kpiMontoMes', formatCLP(mes.montoCotizado || 0));
    setText('kpiMontoTotal', formatCLP(total.montoCotizado || 0));
  }

  function renderListado() {
    const tbody = document.getElementById('tbodyCotizaciones');
    if (!tbody) return;
    if (!estado.listado.length) {
      tbody.innerHTML = '<tr class="tabla-empty"><td colspan="10">Sin registros con los filtros actuales</td></tr>';
      setText('contadorCotizaciones', '0 registros');
      return;
    }

    tbody.innerHTML = estado.listado.map(row => `
      <tr>
        <td><strong>${escHtml(row.CotNum)}</strong></td>
        <td>${escHtml(row.fecha_formato || '—')}</td>
        <td>${escHtml(row.CodAux || '—')}</td>
        <td>${escHtml(row.Cliente || row.cliente || row.CodAux || '—')}</td>
        <td>${escHtml(row.VenCod || '—')}</td>
        <td>${escHtml(row.CtEstado || '—')}</td>
        <td style="text-align:right">${formatCLP(row.CtSubTotal || 0)}</td>
        <td style="text-align:right">${formatCLP(row.CtTotalDesc || 0)}</td>
        <td style="text-align:right">${formatCLP(row.CtMonto || 0)}</td>
        <td style="text-align:center">
          <button class="btn-buscar btn-buscar--ghost" type="button" data-ver="${escHtml(row.CotNum)}">Ver detalle</button>
        </td>
      </tr>
    `).join('');

    tbody.querySelectorAll('[data-ver]').forEach(btn => {
      btn.addEventListener('click', () => abrirDetalle(btn.dataset.ver));
    });
    const totalRegistros = Number(estado.total || estado.listado.length || 0).toLocaleString('es-CL');
    setText('contadorCotizaciones', `${totalRegistros} registros`);
  }

  function renderFiltros(data) {
    const vendedores = Array.isArray(data.vendedores) ? data.vendedores : [];
    const estados = Array.isArray(data.estados) ? data.estados : [];

    const selVendedor = document.getElementById('filtroVendedor');
    if (selVendedor) {
      const actual = selVendedor.selectedOptions[0];
      selVendedor.innerHTML = '<option value="">Todos los vendedores</option>' + vendedores.map(v => {
        const codigo = String(v.codigo || '').trim();
        const nombre = String(v.nombre || codigo).trim() || codigo;
        return `<option value="${escHtml(codigo)}">${escHtml(codigo)}${nombre && nombre !== codigo ? ` - ${escHtml(nombre)}` : ''}</option>`;
      }).join('');
      restoreOption(selVendedor, actual);
    }

    const selEstado = document.getElementById('filtroEstado');
    if (selEstado) {
      const actual = selEstado.selectedOptions[0];
      selEstado.innerHTML = '<option value="">Todos los estados</option>' + estados.map(e => `<option value="${escHtml(e)}">${escHtml(e)}</option>`).join('');
      restoreOption(selEstado, actual);
    }
  }

  function restoreOption(select, option) {
    if (!option?.value) return;
    select.value = option.value;
    if (!select.value) {
      select.add(option);
      select.value = option.value;
    }
  }

  async function cargarTodo() {
    if (guard.isLeaving()) return;
    closeClients();
    loadController?.abort();
    const filtros = getFilters();
    const {desde, hasta} = filtros;
    if (!desde || !hasta || desde > hasta) {
      setLoading(false);
      showStatus('Selecciona un rango válido. Desde debe ser anterior o igual a Hasta.');
      return;
    }
    const {signal} = loadController = new AbortController();
    hideStatus();
    setLoading(true);
    try {
      const [options, summary, list] = await Promise.all([
        fetchJson(`${API}/filtros?${new URLSearchParams({desde, hasta})}`, signal),
        fetchJson(`${API}/resumen?${new URLSearchParams(filtros)}`, signal),
        fetchJson(`${API}?${new URLSearchParams({...filtros, page: '1', limit: '0'})}`, signal),
      ]);
      if (signal.aborted || guard.isLeaving()) return;
      renderFiltros(options);
      estado.resumen = summary;
      estado.listado = Array.isArray(list.cotizaciones) ? list.cotizaciones : [];
      estado.total = Number(list.total || 0);
      renderResumenCards();
      renderListado();
    } catch (err) { if (signal.aborted || guard.isLeaving() || err.name === 'AbortError') return;
      console.error('[cotizaciones]', err);
      showStatus(err instanceof Error ? err.message : String(err || 'Error cargando cotizaciones'));
    } finally {
      if (!signal.aborted && !guard.isLeaving()) setLoading(false);
    }
  }

  function limpiarFiltros() {
    const selVendedor = document.getElementById('filtroVendedor');
    const selEstado = document.getElementById('filtroEstado');
    const inputCliente = document.getElementById('filtroCliente');
    const inputNumero = document.getElementById('filtroNumero');
    if (selVendedor) selVendedor.value = '';
    if (selEstado) selEstado.value = '';
    if (inputCliente) inputCliente.value = '';
    if (inputNumero) inputNumero.value = '';
    selectedClient = '';
    resetDates();
    cargarTodo();
  }

  async function abrirDetalle(cotNum) {
    if (!cotNum) return;
    const modal = document.getElementById('modalCotizacion');
    const tbody = document.getElementById('tbodyDetalleCotizacion');
    if (!modal || !tbody) return;
    modal.classList.add('is-open');
    modal.setAttribute('aria-hidden', 'false');
    tbody.innerHTML = '<tr class="tabla-empty"><td colspan="8">Cargando...</td></tr>';
    try {
      const data = await fetchJson(`${API}/detalle/${encodeURIComponent(cotNum)}`);
      const cot = data.cotizacion || {};
      setText('modalCotizacionTitulo', `Cotización ${cot.CotNum || cotNum}`);
      setText('modalCotizacionSubtitulo', cot.fecha_formato ? `Emitida el ${cot.fecha_formato}` : 'Detalle de cotización');
      setText('modalCliente', cot.Cliente || cot.cliente || cot.CodAux || '—');
      setText('modalContacto', cot.Contacto || cot.NomCon || '—');
      setText('modalVendedor', cot.VenCod || '—');
      setText('modalEstado', cot.CtEstado || '—');
      setText('modalTotal', formatCLP(cot.CtMonto || 0));
      setText('modalTotalNeto', formatCLP(cot.TotalNeto || cot.totalNeto || 0));
      const detalle = Array.isArray(cot.detalle) ? cot.detalle : [];
      if (!detalle.length) {
        tbody.innerHTML = '<tr class="tabla-empty"><td colspan="8">Sin detalle disponible</td></tr>';
        return;
      }
      tbody.innerHTML = detalle.map(row => `
        <tr>
          <td>${escHtml(row.CtLinea || '—')}</td>
          <td>${escHtml(row.CodProd || '—')}</td>
          <td>${escHtml(row.DetProd || '—')}</td>
          <td style="text-align:right">${Number(row.CtCant || 0).toLocaleString('es-CL')}</td>
          <td style="text-align:right">${formatCLP(row.CtPrecio || 0)}</td>
          <td style="text-align:right">${formatCLP(row.CtSubTotal || 0)}</td>
          <td style="text-align:right">${formatCLP(row.CtTotDesc || 0)}</td>
          <td style="text-align:right">${formatCLP(row.CtTotLinea || 0)}</td>
        </tr>
      `).join('');
    } catch (err) { if (guard.isLeaving() || err.name === 'AbortError') return;
      console.error('[abrirDetalle]', err);
      tbody.innerHTML = '<tr class="tabla-empty"><td colspan="8">No se pudo cargar el detalle</td></tr>';
    }
  }

  function cerrarModal() {
    const modal = document.getElementById('modalCotizacion');
    if (!modal) return;
    modal.classList.remove('is-open');
    modal.setAttribute('aria-hidden', 'true');
  }

  function bindEvents() {
    document.getElementById('btnActualizar')?.addEventListener('click', async () => {
      await cargarTodo();
    });
    document.getElementById('btnLimpiarFiltros')?.addEventListener('click', limpiarFiltros);
    bindClients();
    ['filtroDesde', 'filtroHasta', 'filtroVendedor', 'filtroEstado'].forEach(id => {
      document.getElementById(id)?.addEventListener('change', () => {
        cargarTodo();
      });
    });
    $('filtroNumero').addEventListener('keydown', event => {
      if (event.key === 'Enter') {
        event.preventDefault();
        cargarTodo();
      }
    });

    document.getElementById('modalCotizacion')?.addEventListener('click', event => {
      if (event.target instanceof HTMLElement && event.target.dataset.close === 'true') {
        cerrarModal();
      }
    });
    document.addEventListener('keydown', event => {
      if (event.key === 'Escape') {
        cerrarModal();
      }
    });
  }

  function initHeader() {
    setText('headerDate', new Date().toLocaleDateString('es-CL', {
      weekday: 'long',
      year: 'numeric',
      month: 'long',
      day: 'numeric',
    }));
  }

  function init() {
    resetDates();
    initHeader();
    bindEvents();
    cargarTodo();
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();
