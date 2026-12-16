'use strict';

(() => {
  const $ = id => document.getElementById(id);
  const clp = value => new Intl.NumberFormat('es-CL', { style: 'currency', currency: 'CLP', maximumFractionDigits: 0 }).format(Number(value) || 0);
  const count = value => new Intl.NumberFormat('es-CL', { maximumFractionDigits: 6 }).format(Number(value) || 0);
  const pct = value => new Intl.NumberFormat('es-CL', { minimumFractionDigits: 1, maximumFractionDigits: 1 }).format(Number(value) || 0) + ' %';
  const escape = value => String(value ?? '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#39;');
  const fecha = value => String(value || '').replace(/^(\d{4})-(\d{2})-(\d{2})$/, '$3/$2/$1');
  const colors = ['#00b284', '#45B7D1', '#F5A623', '#9b7fd3', '#F06543', '#4ECDC4', '#708090'];
  const mesesCortos = ['Ene', 'Feb', 'Mar', 'Abr', 'May', 'Jun', 'Jul', 'Ago', 'Sep', 'Oct', 'Nov', 'Dic'];
  const charts = {};
  let vendedores = new Map();
  let filtros = null;
  let sequence = 0;
  let detailSequence = 0;
  let mainAbort = null;
  let detailAbort = null;
  let sortKey = 'valorMuestras';
  let sortDirection = 'desc';
  let sortTouched = false;
  let busy = false;
  let catalogLoaded = false;
  let focusedBefore = null;
  let contexto = '';
  let detalleComercial = false;
  const consultasComerciales = new WeakMap();
  const columnasComerciales = {venta:'Venta', clientesNuevos:'Nuevos', clientesRecuperados:'Recuperados'};

  async function api(path, params, signal) {
    const query = new URLSearchParams(params);
    if (contexto) query.set('contexto', contexto);
    const response = await fetch('/api/gerencia/comercial/' + path + '?' + query, {
      signal: signal ? AbortSignal.any([signal, AbortSignal.timeout(120000)]) : AbortSignal.timeout(120000),
      headers: { Authorization: 'Bearer ' + (localStorage.getItem('token') || ''), Accept: 'application/json' },
    });
    const body = await response.json().catch(() => ({}));
    if (!response.ok || body.ok === false) throw new Error('No fue posible cargar el Control de Muestras.');
    return body.data ?? body;
  }

  function destroy(name) { charts[name]?.destroy(); delete charts[name]; }
  function lineRows(rows) {
    return rows.length ? rows.map(row => `<tr><td>${escape(row.linea)}</td><td class="numero">${clp(row.monto)}</td><td class="numero">${pct(row.participacion)}</td></tr>`).join('')
      : '<tr><td colspan="3" class="tabla-empty">Sin muestras en el período.</td></tr>';
  }

  function donut(name, canvas, rows, estado) {
    destroy(name);
    const negativos = rows.some(row => Number(row.monto) < 0);
    const visible = rows.some(row => Number(row.monto) > 0) && !negativos;
    $(canvas).hidden = !visible;
    $(estado).textContent = negativos ? 'La distribución contiene ajustes negativos; consulte los importes de la tabla.' : visible ? '' : 'Sin muestras en el período.';
    if (!visible) return;
    if (typeof Chart === 'undefined') { $(estado).textContent = 'No fue posible cargar el gráfico. Los importes están disponibles en la tabla.'; return; }
    charts[name] = new Chart($(canvas), {
      type: 'doughnut', data: { labels: rows.map(row => row.linea), datasets: [{ data: rows.map(row => row.monto), backgroundColor: rows.map((_, i) => colors[i % colors.length]), borderWidth: 1 }] },
      options: { responsive: true, maintainAspectRatio: false, animation: false, plugins: { legend: { display: false }, tooltip: { callbacks: { label: context => context.label + ': ' + clp(context.raw) } } } },
    });
  }

  function evolution(rows) {
    destroy('evolucion');
    $('chartEvolucion').hidden = !rows.length;
    $('evolucionEstado').textContent = rows.length ? '' : 'Sin muestras en el período.';
    if (!rows.length) return;
    if (typeof Chart === 'undefined') { $('evolucionEstado').textContent = 'No fue posible cargar el gráfico.'; return; }
    const days = new Map(rows.map(row => [row.fecha, row]));
    const values = [];
    const end = new Date(filtros.hasta + 'T12:00:00Z');
    const start = new Date(filtros.desde + 'T12:00:00Z');
    // Para rangos muy extensos conservar los dias con actividad sin crear millones de puntos vacios.
    if ((end - start) / 86400000 > 3660) {
      values.push(...rows);
    } else {
      for (let date = start; date <= end; date.setUTCDate(date.getUTCDate() + 1)) {
        const key = date.toISOString().slice(0, 10);
        values.push(days.get(key) || { fecha: key, valorMuestras: 0, ventaPotencial: 0 });
      }
    }
    charts.evolucion = new Chart($('chartEvolucion'), {
      type: 'line', data: { labels: values.map(row => fecha(row.fecha)), datasets: [
        { label: 'Valor de Muestras', data: values.map(row => row.valorMuestras), borderColor: colors[0], backgroundColor: colors[0], tension: .2, pointRadius: values.length > 60 ? 0 : 3 },
        { label: 'Venta Potencial PRODIN', data: values.map(row => row.ventaPotencial), borderColor: colors[1], backgroundColor: colors[1], tension: .2, pointRadius: values.length > 60 ? 0 : 3 },
      ] }, options: { responsive: true, maintainAspectRatio: false, animation: false, interaction: { mode: 'index', intersect: false }, scales: { y: { ticks: { callback: clp } }, x: { ticks: { maxTicksLimit: 10 } } }, plugins: { legend: { position: 'bottom' }, tooltip: { callbacks: { label: context => context.dataset.label + ': ' + clp(context.parsed.y) } } } },
    });
  }

  function renderEvolucionMensual(data) {
    $('evolucionMensualTitulo').textContent = 'Evolución mensual — ' + data.anio;
    if (typeof Chart === 'undefined') { $('evolucionMensualEstado').textContent = 'No fue posible cargar el gráfico.'; return; }
    charts.evolucionMensual = new Chart($('chartEvolucionMensual'), {
      type: 'bar',
      data: { labels: mesesCortos, datasets: [
        { label: 'Monto de Muestras', data: data.meses.map(row => row.montoMuestras), backgroundColor: colors[0] },
        { label: 'Venta Potencial', data: data.meses.map(row => row.ventaPotencial), backgroundColor: colors[1] },
      ] },
      options: {
        responsive: true, maintainAspectRatio: false, animation: false,
        interaction: { mode: 'index', intersect: false },
        scales: { x: { stacked: false, ticks: { autoSkip: false, maxRotation: 0 } }, y: { stacked: false, ticks: { callback: clp } } },
        plugins: { legend: { position: 'bottom' }, datalabels: false,
          tooltip: { callbacks: { label: context => context.dataset.label + ': ' + clp(context.parsed.y) } } },
      },
    });
  }

  function closeDistribution(restore = false) {
    const modal = $('distribucionLayer').classList.contains('is-modal');
    $('distribucionLayer').hidden = true;
    destroy('distribucion');
    if (modal && $('detalleLayer').hidden) document.body.style.overflow = '';
    if (restore && modal) focusedBefore?.focus();
  }

  function closeDetail(restore = true) {
    detailSequence += 1;
    detailAbort?.abort();
    const abierto = !$('detalleLayer').hidden;
    $('detalleLayer').hidden = true;
    $('detalleBody').innerHTML = '';
    if ($('distribucionLayer').hidden) document.body.style.overflow = '';
    if (abierto && restore) focusedBefore?.focus();
  }

  function showDistribution(id, source) {
    if (busy || !filtros || !$('detalleLayer').hidden) return;
    const vendedor = vendedores.get(Number(id));
    if (!vendedor) return;
    closeDistribution();
    $('distribucionSubtitulo').textContent = `${vendedor.vendedor} (${vendedor.codigoPrincipal}) · ${fecha(filtros.desde)} – ${fecha(filtros.hasta)}`;
    $('distribucionBody').innerHTML = lineRows(vendedor.lineas || []);
    $('distribucionLayer').hidden = false;
    donut('distribucion', 'chartDistribucion', vendedor.lineas || [], 'distribucionEstado');
    focusedBefore = source;
    document.body.style.overflow = 'hidden';
    $('distribucionCerrar').focus();
  }

  async function showDetail(id, source) {
    if (busy || !filtros) return;
    const vendedor = vendedores.get(Number(id));
    if (!vendedor) return;
    closeDistribution(); closeDetail(false);
    focusedBefore = source;
    const current = ++detailSequence;
    detailAbort = new AbortController();
    $('detalleSubtitulo').textContent = `${vendedor.vendedor} (${vendedor.codigoPrincipal}) · ${fecha(filtros.desde)} – ${fecha(filtros.hasta)}`;
    $('detalleEstado').textContent = 'Cargando detalle...';
    ['detalleFolios', 'detalleMuestras', 'detallePotencial', 'detalleDiferencia'].forEach(key => { $(key).textContent = '—'; });
    $('detalleLayer').hidden = false; document.body.style.overflow = 'hidden'; $('detalleCerrar').focus();
    try {
      const data = await api('control-muestras/vendedor-detalle', { ...filtros, vendedorId: id }, detailAbort.signal);
      if (current !== detailSequence) return;
      const items = data.items || [];
      $('detalleEstado').textContent = items.length ? '' : 'No existen muestras para el período seleccionado.';
      $('detalleBody').innerHTML = items.map(item => `<tr><td>${escape(item.folio)}</td><td>${escape(fecha(item.fecha))}</td><td>${escape(item.producto)}</td><td class="numero">${count(item.cantidad)}</td><td class="numero">${clp(item.valorMuestras)}</td><td class="numero">${clp(item.ventaPotencial)}</td><td>${escape(item.linea)}</td></tr>`).join('');
      $('detalleFolios').textContent = count(data.resumen.folios);
      $('detalleMuestras').textContent = clp(data.resumen.valorMuestras);
      $('detallePotencial').textContent = clp(data.resumen.ventaPotencial);
      $('detalleDiferencia').textContent = clp(data.resumen.diferencia);
    } catch (error) {
      if (current === detailSequence && error.name !== 'AbortError') $('detalleEstado').textContent = 'No fue posible cargar el detalle de muestras.';
    }
  }

  function clearResults() {
    filtros = null; vendedores.clear();
    document.querySelectorAll('.control-comercial-dialogo[open]').forEach(dialogo => dialogo.close());
    $('exportarMuestrasVendedores').disabled = true;
    closeDistribution(); closeDetail(false);
    Object.keys(charts).forEach(destroy);
    ['kpiFolios', 'kpiMuestras', 'kpiPotencial', 'kpiDiferencia', 'kpiPorcentaje'].forEach(id => { $(id).textContent = '—'; });
    ['lineasBody', 'lineasFoot', 'vendedoresBody'].forEach(id => { $(id).innerHTML = ''; });
    $('controlAvisos').hidden = true;
    $('evolucionEstado').textContent = ''; $('lineasEstado').textContent = '';
    $('evolucionMensualEstado').textContent = '';
  }

  function render(data) {
    filtros = { desde: data.filtros.desde, hasta: data.filtros.hasta };
    if (data.filtros.vendedorId) filtros.vendedorId = data.filtros.vendedorId;
    const r = data.resumen;
    $('kpiFolios').textContent = count(r.folios); $('kpiMuestras').textContent = clp(r.valorMuestras);
    $('kpiPotencial').textContent = clp(r.ventaPotencial); $('kpiDiferencia').textContent = clp(r.diferencia); $('kpiPorcentaje').textContent = pct(r.porcentajeDiferencia);
    $('controlAvisos').textContent = (data.advertencias || []).join(' '); $('controlAvisos').hidden = !data.advertencias?.length;
    $('controlEstado').textContent = r.folios ? `${fecha(filtros.desde)} – ${fecha(filtros.hasta)}` : 'No existen muestras para el período seleccionado.';
    evolution(data.evolucion || []); donut('lineas', 'chartLineas', data.lineas || [], 'lineasEstado');
    $('lineasBody').innerHTML = lineRows(data.lineas || []);
    $('lineasFoot').innerHTML = `<tr><th>TOTAL</th><th class="numero">${clp(r.valorMuestras)}</th><th class="numero">${pct(r.valorMuestras ? 100 : 0)}</th></tr>`;
    vendedores = new Map((data.vendedores || []).map(v => [Number(v.usuarioId), v]));
    configurarColumnasComerciales(data.capacidades?.detalleComercial === true);
    renderVendedores();
    renderEvolucionMensual(data.evolucionMensual);
    $('exportarMuestrasVendedores').disabled = false;
  }

  function configurarColumnasComerciales(activo) {
    if (activo === detalleComercial) return;
    detalleComercial = activo;
    const tabla = document.querySelector('.control-vendedores');
    tabla.classList.toggle('control-vendedores-comercial', activo);
    if (activo) {
      tabla.tHead.rows[0].lastElementChild.insertAdjacentHTML('beforebegin', Object.entries(columnasComerciales).map(([key,label]) =>
        `<th class="${key === 'venta' ? 'numero' : 'control-clientes'}" data-comercial aria-sort="none"><button class="control-sort" data-sort="${key}" type="button">${label} <span class="control-sort-icon" aria-hidden="true">↕</span></button></th>`).join(''));
    } else {
      tabla.querySelectorAll('[data-comercial]').forEach(node => node.remove());
      if (sortKey in columnasComerciales) { sortKey = 'valorMuestras'; sortDirection = 'desc'; sortTouched = false; }
    }
  }

  function abrirModalComercial(id, titulo, subtitulo, cabeceras) {
    let modal = $(id);
    if (!modal) {
      modal = document.createElement('dialog');
      modal.id = id;
      modal.className = 'control-comercial-dialogo control-panel';
      modal.setAttribute('aria-labelledby', id+'Titulo');
      modal.innerHTML = `<div class="modal-header"><div class="modal-titulo-grupo"><h2 class="modal-titulo" id="${id}Titulo"></h2>
        <p class="modal-subtitulo"></p></div><button type="button" class="modal-cerrar" aria-label="Cerrar" autofocus>×</button></div>
        <div class="modal-body"><p role="status" class="control-comercial-estado"></p>
        <div class="control-tabla" role="region" aria-label="Resultados" tabindex="0"><table class="modal-tabla">
        <thead><tr></tr></thead><tbody></tbody></table></div></div>`;
      modal.querySelector('button').addEventListener('click', () => modal.close());
      modal.addEventListener('close', () => {
        if (!modal.open) consultasComerciales.get(modal)?.abort();
      });
      modal.addEventListener('click', event => {
        if (event.target !== modal) return;
        const rect = modal.getBoundingClientRect();
        if (event.clientX < rect.left || event.clientX > rect.right || event.clientY < rect.top || event.clientY > rect.bottom) modal.close();
      });
      document.body.append(modal);
    }
    modal.querySelector('h2').textContent = titulo;
    modal.querySelector('.modal-subtitulo').textContent = subtitulo;
    modal.querySelector('[role=status]').textContent = 'Cargando detalle comercial…';
    modal.querySelector('thead tr').innerHTML = cabeceras.map(label => `<th scope="col">${label}</th>`).join('');
    modal.querySelector('tbody').replaceChildren();
    modal.showModal();
    return modal;
  }

  async function cargarModalComercial(id, titulo, subtitulo, cabeceras, recurso, parametros, renderizar) {
    const modal = abrirModalComercial(id,titulo,subtitulo,cabeceras);
    consultasComerciales.get(modal)?.abort();
    const solicitud = new AbortController();
    consultasComerciales.set(modal, solicitud);
    const estado = modal.querySelector('[role=status]');
    try {
      const resultado = await api('control-muestras/'+recurso, parametros, solicitud.signal);
      if (modal.open && !solicitud.signal.aborted) renderizar(resultado, modal.querySelector('tbody'), estado);
    } catch {
      if (modal.open && !solicitud.signal.aborted) estado.textContent = 'No fue posible cargar el detalle comercial.';
    }
  }

  function clientesComerciales(id, tipo) {
    const vendedor = vendedores.get(Number(id));
    const rango = fecha(filtros.desde)+' – '+fecha(filtros.hasta);
    const recuperados = tipo === 'recuperados';
    const parametros = {...filtros, vendedorId:id, tipo};
    void cargarModalComercial('muestrasClientesComerciales', (recuperados ? 'Clientes Recuperados' : 'Clientes Nuevos')+' — '+vendedor.vendedor,
      rango, ['Código cliente','Cliente',...(recuperados ? ['Última compra previa'] : []),'Venta del rango','Productos'],
      'clientes', parametros, (data, tbody, estado) => {
        estado.textContent = [
          data.clientes.length ? '' : 'Sin clientes con venta atribuida positiva.',
          data.ajustesSinDetalle ? 'Hay ajustes de venta sin un desglose verificable por cliente.' : '',
        ].filter(Boolean).join(' ');
        tbody.innerHTML = data.clientes.map(cliente => `<tr><td>${escape(cliente.codigo)}</td><td>${escape(cliente.cliente)}</td>
          ${recuperados ? `<td>${fecha(cliente.ultimaCompra) || '—'}</td>` : ''}<td class="numero">${clp(cliente.venta)}</td>
          <td><button class="control-action" type="button" aria-haspopup="dialog">Ver productos</button></td></tr>`).join('');
        tbody.querySelectorAll('button').forEach((boton,i) => boton.addEventListener('click', () => {
          const cliente = data.clientes[i];
          void cargarModalComercial('muestrasProductosComerciales','Productos — '+cliente.cliente,vendedor.vendedor+' · '+rango,
            ['Código producto','Producto','Cantidad','Venta'],'productos',{...parametros, cliente:cliente.codigo},(data, tbody, estado) => {
              estado.textContent = data.desgloseDisponible ? '' : 'La venta atribuida incluye ajustes sin desglose verificable por producto.';
              tbody.innerHTML = data.productos.map(producto => `<tr><td>${escape(producto.codigo)}</td><td>${escape(producto.producto)}</td>
                <td class="numero">${count(producto.cantidad)}</td><td class="numero">${clp(producto.venta)}</td></tr>`).join('');
            });
        }));
      });
  }

  async function exportarVendedores() {
    const boton = $('exportarMuestrasVendedores');
    if (!filtros || busy || boton.disabled) return;
    const {signal} = mainAbort;
    const seleccion = filtros;
    boton.disabled = true;
    let url;
    const enlace = document.createElement('a');
    try {
      const data = await api('control-muestras', { ...seleccion, exportar: '1' }, signal);
      if (signal.aborted) return;
      url = URL.createObjectURL(window.ControlMuestrasExcel.generar(data));
      enlace.href = url;
      enlace.download = 'control_muestras_vendedores_' + seleccion.hasta + '.xlsx';
      document.body.append(enlace);
      enlace.click();
    } catch {
      if (!signal.aborted) $('controlEstado').textContent = 'No fue posible generar el archivo Excel.';
    } finally {
      enlace.remove();
      if (url) setTimeout(() => URL.revokeObjectURL(url), 1000);
      if (!signal.aborted) boton.disabled = false;
    }
  }

  function renderVendedores() {
    const rows = [...vendedores.values()].sort((a, b) => {
      const order = sortKey === 'vendedor' ? a.vendedor.localeCompare(b.vendedor, 'es') : Number(a[sortKey]) - Number(b[sortKey]);
      return (sortDirection === 'asc' ? order : -order) || Number(a.usuarioId) - Number(b.usuarioId);
    });
    document.querySelectorAll('[data-sort]').forEach(button => {
      const active = button.dataset.sort === sortKey;
      button.closest('th').setAttribute('aria-sort', active ? (sortDirection === 'asc' ? 'ascending' : 'descending') : 'none');
      button.querySelector('.control-sort-icon').textContent = active ? (sortDirection === 'asc' ? '↑' : '↓') : '↕';
    });
    const celdaClientes = (tipo, cantidad, venta) => `<td class="control-clientes">
      <button type="button" class="control-action control-clientes-boton" data-clientes="${tipo}" aria-haspopup="dialog"
        aria-label="${count(cantidad)} clientes ${tipo}, venta atribuida ${clp(venta)}">
        <span>${count(cantidad)}</span><span class="control-clientes-monto">${clp(venta)}</span>
      </button></td>`;
    const comercial = v => detalleComercial ? `<td class="numero">${clp(v.venta)}</td>
      ${celdaClientes('nuevos',v.clientesNuevos,v.ventaClientesNuevos)}
      ${celdaClientes('recuperados',v.clientesRecuperados,v.ventaClientesRecuperados)}` : '';
    $('vendedoresBody').innerHTML = rows.length ? rows.map(v => `<tr data-vendedor="${Number(v.usuarioId)}" data-usuario-id="${Number(v.usuarioId)}"><td><button class="control-name" data-detail="${Number(v.usuarioId)}" aria-haspopup="dialog" aria-controls="detalleLayer">${escape(v.vendedor)} (${escape(v.codigoPrincipal)})</button></td><td class="numero">${count(v.folios)}</td><td class="numero">${clp(v.valorMuestras)}</td><td class="numero">${clp(v.ventaPotencial)}</td><td class="numero">${clp(v.diferencia)}</td><td class="numero">${pct(v.porcentajeDiferencia)}</td>${comercial(v)}<td class="control-accion"><button class="control-action" data-distribution="${Number(v.usuarioId)}" data-usuario-id="${Number(v.usuarioId)}" aria-haspopup="dialog" aria-controls="distribucionLayer">Ver distribución</button></td></tr>`).join('') : `<tr><td colspan="${detalleComercial ? 10 : 7}" class="tabla-empty">No existen muestras para el período seleccionado.</td></tr>`;
  }

  function setLoading(value) {
    busy = value;
    $('controlLoading').hidden = !value;
    $('controlMuestrasResultados').setAttribute('aria-busy', String(value));
    $('controlMuestrasResultados').classList.toggle('is-loading', value);
    $('controlResultadosContenido').inert = value;
    $('controlFiltros').querySelectorAll('input,select,button').forEach(el => { el.disabled = value; });
    $('btnActualizar').textContent = value ? 'Cargando...' : 'Actualizar';
  }
  async function actualizar(event) {
    event?.preventDefault();
    if (busy) return;
    const desde = $('desdeFilter').value, hasta = $('hastaFilter').value;
    if (!desde || !hasta || desde > hasta) { clearResults(); $('controlEstado').textContent = 'Seleccione un rango de fechas válido: Desde debe ser anterior o igual a Hasta.'; return; }
    const current = ++sequence;
    mainAbort?.abort(); mainAbort = new AbortController();
    setLoading(true);
    try {
      clearResults(); $('controlEstado').textContent = 'Cargando Control de Muestras...';
      if (!catalogLoaded) {
        const catalog = await api('control-muestras/vendedores', {}, mainAbort.signal);
        if (current !== sequence) return;
        $('vendedorFilter').innerHTML = '<option value="">TODOS</option>' + catalog.vendedores.map(v => `<option value="${Number(v.usuarioId)}">${escape(v.nombre)} (${escape(v.codigoPrincipal)})</option>`).join('');
        catalogLoaded = true;
      }
      const params = { desde, hasta }; if ($('vendedorFilter').value) params.vendedorId = $('vendedorFilter').value;
      const data = await api('control-muestras', params, mainAbort.signal);
      if (current === sequence) render(data);
    } catch (error) {
      if (current === sequence && error.name !== 'AbortError') $('controlEstado').textContent = 'No fue posible cargar el Control de Muestras.';
    } finally { if (current === sequence) setLoading(false); }
  }

  document.addEventListener('DOMContentLoaded', async () => {
    const now = new Date();
    const iso = date => `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`;
    $('desdeFilter').value = iso(new Date(now.getFullYear(), now.getMonth(), 1)); $('hastaFilter').value = iso(now);
    $('headerDate').textContent = now.toLocaleDateString('es-CL', { dateStyle: 'long' });
    $('controlFiltros').addEventListener('submit', actualizar);
    $('exportarMuestrasVendedores').addEventListener('click', exportarVendedores);
    ['vendedorFilter', 'desdeFilter', 'hastaFilter'].forEach(id => $(id).addEventListener('change', () => { sequence += 1; mainAbort?.abort(); setLoading(false); clearResults(); $('controlEstado').textContent = 'Presione Actualizar para consultar los filtros seleccionados.'; }));
    document.querySelector('.control-vendedores thead').addEventListener('click', event => {
      const button = event.target.closest('[data-sort]');
      if (!button || busy || !filtros) return;
      const key = button.dataset.sort;
      sortDirection = sortTouched && sortKey === key && sortDirection === 'asc' ? 'desc' : 'asc';
      sortKey = key; sortTouched = true;
      renderVendedores();
    });
    $('vendedoresBody').addEventListener('click', event => {
      const clientes = event.target.closest('[data-clientes]');
      if (clientes) {
        clientesComerciales(clientes.closest('[data-usuario-id]').dataset.usuarioId, clientes.dataset.clientes);
        return;
      }
      const distribution = event.target.closest('[data-distribution]');
      if (distribution) {
        event.stopPropagation();
        showDistribution(distribution.dataset.usuarioId, distribution);
        return;
      }
      const row = event.target.closest('[data-usuario-id]');
      if (row) showDetail(row.dataset.usuarioId, row.querySelector('[data-detail]'));
    });
    $('distribucionCerrar').addEventListener('click', () => closeDistribution(true));
    $('detalleCerrar').addEventListener('click', () => closeDetail());
    for (const [id, close] of [['distribucionLayer', () => closeDistribution(true)], ['detalleLayer', () => closeDetail()]]) {
      $(id).addEventListener('click', event => { if (event.target === $(id) && $(id).classList.contains('is-modal')) close(); });
      $(id).addEventListener('keydown', event => {
        if (event.key !== 'Tab' || !$(id).classList.contains('is-modal')) return;
        const controls = [...$(id).querySelectorAll('button,a,input,select,[tabindex="0"]')].filter(el => !el.disabled);
        const first = controls[0], last = controls[controls.length - 1];
        if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last.focus(); }
        else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first.focus(); }
      });
    }
    document.addEventListener('keydown', event => { if (event.key === 'Escape' && !event.target.closest?.('.control-comercial-dialogo')) { if (!$('detalleLayer').hidden) closeDetail(); else closeDistribution(true); } });
    await window.appSidebarReady;
    contexto = document.querySelector('#sidebarNav [data-menu-muestras][aria-current="page"]')?.dataset.menuMuestras || '';
    await actualizar();
  });
})();
