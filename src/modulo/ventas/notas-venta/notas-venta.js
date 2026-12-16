'use strict';

(() => {
  const supervised = document.body.hasAttribute('data-notas-venta-jefatura');
  const api = supervised ? '/api/jefatura-comercial/notas-venta' : '/api/notas-venta';
  const guard = window.VentasRequestGuard;
  const $ = id => document.getElementById(id);
  const clp = new Intl.NumberFormat('es-CL',{style:'currency',currency:'CLP',minimumFractionDigits:0,maximumFractionDigits:0});
  const decimal = new Intl.NumberFormat('es-CL',{maximumFractionDigits:6});
  const count = new Intl.NumberFormat('es-CL');
  const money = value => {
    if (value == null || value === '') return '—';
    const amount = Number(value);
    return clp.format(Math.abs(amount) < .5 ? 0 : amount);
  };
  const date = value => value ? value.slice(0,10).split('-').reverse().join('-') : '—';
  const text = value => value == null || String(value).trim() === '' ? '—' : String(value).trim();
  const esc = value => text(value).replace(/[&<>"']/g,char=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[char]));
  const filters = {desde:'filtroDesde',hasta:'filtroHasta',...(supervised ? {} : {vendedor:'filtroVendedor'}),
    cliente:'filtroCliente',numero:'filtroNumero'};
  const vendorSelect = $('filtroVendedor');
  const stateFilter = $('filtroEstado');
  const allStates = $('nvTodosEstados');
  const stateOptions = $('nvEstadosOpciones');
  const defaultStates = ['A','C','P'];
  const selectedStates = new Set(defaultStates);
  const modal = $('modalCotizacion');
  const body = $('tbodyDetalleCotizacion');
  const clientInput = $('filtroCliente');
  const suggestions = $('nvClientes');
  const sortButtons = document.querySelectorAll('[data-orden]');
  let selectedClient = '', suggestionController, suggestionTimer, activeSuggestion = -1;
  let page = 1, loadController, detailController, detailTrigger, states = {};
  let orden = 'fecha', direccion = 'desc', appliedFilters, needsRefresh = true;

  function quantity(value) {
    if (value == null || value === '') return '—';
    const number = Number(value);
    const integer = Math.round(number);
    return decimal.format(Math.abs(number-integer) < .0005 ? integer : number);
  }

  function status(message='') {
    $('dashboardStatus').hidden = !message;
    $('dashboardStatus').dataset.tipo = 'error';
    $('dashboardStatus').textContent = message;
  }

  async function request(path, signal) {
    if (supervised && path !== '/contexto') {
      const separator = path.includes('?') ? '&' : '?';
      path += separator + new URLSearchParams({vendedorId:vendorSelect.value});
    }
    const {response,data} = await guard.json(api+path,{
      signal, headers:{Authorization:'Bearer '+(localStorage.getItem('token')||''),Accept:'application/json'}
    });
    if (!response.ok || !data.ok) throw new Error(data.error || 'No se pudo consultar Notas de Venta.');
    return data;
  }

  function closeSuggestions() {
    clearTimeout(suggestionTimer);
    suggestionController?.abort();
    suggestions.replaceChildren();
    suggestions.hidden = true;
    activeSuggestion = -1;
    clientInput.setAttribute('aria-expanded','false');
    clientInput.removeAttribute('aria-activedescendant');
  }

  async function suggestClients(query) {
    if (guard.isLeaving() || (supervised && !vendorSelect.value)) return;
    const {signal} = suggestionController = new AbortController();
    try {
      const {clientes} = await request('/clientes?'+new URLSearchParams({q:query}),signal);
      if (signal.aborted || guard.isLeaving() || !clientes.length) return;
      suggestions.replaceChildren(...clientes.map(({codigo,nombre},index)=>{
        const option = document.createElement('li');
        option.id = 'nvCliente-'+index;
        option.setAttribute('role','option');
        option.setAttribute('aria-selected','false');
        option.dataset.codigo = codigo;
        option.textContent = codigo+' · '+nombre;
        return option;
      }));
      suggestions.hidden = false;
      clientInput.setAttribute('aria-expanded','true');
    } catch (error) {
      if (!signal.aborted && !guard.isLeaving() && error.name !== 'AbortError') status(error.message);
    }
  }

  function selectClient(option) {
    selectedClient = option.dataset.codigo;
    clientInput.value = option.textContent;
    refresh();
  }

  function renderSort() {
    sortButtons.forEach(button=>{
      const active = button.dataset.orden === orden;
      const header = button.closest('th');
      if (active) header.setAttribute('aria-sort',direccion==='asc'?'ascending':'descending');
      else header.removeAttribute('aria-sort');
      button.querySelector('span').textContent = active ? (direccion==='asc'?'↑':'↓') : '';
    });
  }

  function showOptions(select, options, first) {
    const selected = select.value;
    const previousLabel = select.selectedOptions[0]?.textContent;
    select.replaceChildren(new Option(first,''), ...options.map(([value,label])=>new Option(label,value)));
    if (selected && !options.some(([value])=>value===selected)) select.add(new Option(previousLabel,selected));
    select.value = selected;
  }

  function syncStateFilter() {
    const total = selectedStates.size;
    const all = Object.keys(states).length;
    allStates.checked = all > 0 && total === all;
    stateOptions.querySelectorAll('input').forEach(input => { input.checked = selectedStates.has(input.value); });
    $('filtroEstadoTexto').textContent = allStates.checked ? 'Todos los estados'
      : total === 0 ? 'Sin estados seleccionados'
      : total === 1 ? states[selectedStates.values().next().value]
      : total + ' estados seleccionados';
  }

  function renderList(data) {
    const rows = data.notas;
    $('tbodyNotasVenta').innerHTML = rows.map(row => {
      const state = text(row.estado);
      const badge = Object.hasOwn(states,state) ? ' nv-estado--'+state : '';
      return '<tr><td><strong>'+esc(row.NVNumero)+'</strong></td><td>'+esc(date(row.fecha))+'</td><td>'+esc(row.CodAux)
        +'</td><td>'+esc(row.cliente)+'</td><td>'+esc(row.VenCod)+'</td><td><span class="nv-estado'+badge+'">'
        +esc(states[state] ?? state)+'</span></td><td class="numero">'+money(row.neto)
        +'</td><td><button class="btn-buscar btn-buscar--ghost" type="button" data-nv="'+esc(row.NVNumero)+'">Ver detalle</button></td></tr>';
    }).join('') || '<tr class="tabla-empty"><td colspan="8">Sin registros con los filtros actuales</td></tr>';
    const pages = Math.max(1,Math.ceil(data.total/data.limit));
    $('contadorNotasVenta').textContent = count.format(data.total)+' registros';
    $('nvPage').textContent = 'Página '+data.page+' de '+pages;
    $('nvPrev').disabled = data.page <= 1;
    $('nvNext').disabled = data.page >= pages;
  }

  function renderSummary(data) {
    $('kpiPeriodoCount').textContent = count.format(data.cantidadPeriodo);
    $('kpiTotalCount').textContent = count.format(data.cantidad);
    $('kpiNetoPeriodo').textContent = money(data.netoPeriodo);
  }

  async function load(refresh=true) {
    if (guard.isLeaving() || (supervised && !vendorSelect.value)) return;
    if (refresh) {
      const params = new URLSearchParams(Object.entries(filters).map(([key,id])=>[key,$(id).value.trim()]));
      params.set('estados', [...selectedStates].sort().join(','));
      if (!params.get('desde') || !params.get('hasta') || params.get('desde') > params.get('hasta')) {
        status('Selecciona un rango válido. Desde debe ser anterior o igual a Hasta.');
        return;
      }
      if (selectedClient) {
        params.delete('cliente');
        params.set('clienteCod',selectedClient);
      }
      appliedFilters = params;
      needsRefresh = true;
    }
    if (!appliedFilters) return;
    const params = appliedFilters;
    loadController?.abort();
    const {signal} = loadController = new AbortController();
    status();
    $('notasVentaLoading').classList.add('is-open');
    $('notasVentaLoading').setAttribute('aria-hidden','false');
    $('mainWrapper').setAttribute('aria-busy','true');
    $('nvPrev').disabled = $('nvNext').disabled = true;
    try {
      const [list,summary,options] = await Promise.all([
        request('?'+new URLSearchParams({...Object.fromEntries(params),orden,direccion,page,limit:20}),signal),
        needsRefresh ? request('/resumen?'+params,signal) : null,
        needsRefresh ? request('/filtros?'+new URLSearchParams({desde:params.get('desde'),hasta:params.get('hasta')}),signal) : null
      ]);
      if (signal.aborted || guard.isLeaving()) return;
      if (options) {
        states = options.estados;
        if (!supervised) {
          showOptions(vendorSelect, options.vendedores.map(row=>[row.codigo,row.nombre ? row.codigo+' - '+row.nombre : row.codigo]), 'Todos los vendedores');
        }
        if (!stateOptions.children.length) {
          stateOptions.innerHTML = Object.entries(states).map(([code,label]) =>
            `<label><input type="checkbox" value="${esc(code)}"> ${esc(label)}</label>`).join('');
          allStates.disabled = false;
          syncStateFilter();
        }
      }
      if (summary) renderSummary(summary);
      renderList(list);
      needsRefresh = false;
    } catch (error) {
      if (!signal.aborted && !guard.isLeaving() && error.name !== 'AbortError') status(error.message);
    } finally {
      if (!signal.aborted && !guard.isLeaving()) {
        $('notasVentaLoading').classList.remove('is-open');
        $('notasVentaLoading').setAttribute('aria-hidden','true');
        $('mainWrapper').setAttribute('aria-busy','false');
      }
    }
  }

  const detailFields = ['modalCliente','modalCodigoCliente','modalContacto','modalVendedor','modalEstado','modalOrigen',
    'modalOC','modalTotalNeto'];

  function renderDocuments(id, documents, empty) {
    $(id).replaceChildren(...(documents.length ? documents.map(({folio})=>{
      const item = document.createElement('span');
      item.textContent = text(folio);
      return item;
    }) : [empty]));
  }

  async function openDetail(trigger) {
    if (guard.isLeaving()) return;
    detailController?.abort();
    const {signal} = detailController = new AbortController();
    detailTrigger = trigger;
    const number = trigger.dataset.nv;
    modal.classList.add('is-open','nv-detail-loading');
    modal.setAttribute('aria-hidden','false');
    $('modalCotizacionTitulo').textContent = 'Nota de Venta '+number;
    $('modalCotizacionSubtitulo').textContent = 'Detalle de nota de venta';
    detailFields.forEach(id=>$(id).textContent='—');
    renderDocuments('modalGuias',[],'—');
    renderDocuments('modalFacturas',[],'—');
    $('modalObservacion').textContent = 'Sin observaciones';
    body.innerHTML = '<tr class="tabla-empty"><td colspan="9">Cargando…</td></tr>';
    modal.querySelector('button[data-close]').focus();
    try {
      const {nota,detalle,guias,facturas} = await request('/detalle/'+encodeURIComponent(number),signal);
      if (signal.aborted || guard.isLeaving()) return;
      $('modalCotizacionSubtitulo').textContent = 'Fecha: '+date(nota.fecha);
      const values = [nota.cliente,nota.CodAux,nota.NomCon,[nota.VenCod,nota.vendedor].filter(Boolean).join(' - '),
        states[text(nota.estado)] ?? nota.estado,nota.CotNum,nota.NumOC,
        money(nota.neto)];
      detailFields.forEach((id,index)=>$(id).textContent=text(values[index]));
      renderDocuments('modalGuias',guias,'Sin guía');
      renderDocuments('modalFacturas',facturas,'Sin factura');
      $('modalObservacion').textContent = nota.nvObser?.trim() || 'Sin observaciones';
      body.innerHTML = detalle.map(row => '<tr>'+[row.nvLinea,row.CodProd,row.producto,row.CodUMed,quantity(row.nvCant),
        money(row.nvPrecio),money(row.nvSubTotal),money(row.nvTotDesc),money(row.nvTotLinea)]
        .map((value,index)=>'<td'+(index>=4?' class="numero"':'')+'>'+esc(value)+'</td>').join('')+'</tr>').join('')
        || '<tr class="tabla-empty"><td colspan="9">Sin detalle disponible</td></tr>';
    } catch (error) {
      if (!signal.aborted && !guard.isLeaving() && error.name!=='AbortError') {
        body.innerHTML = '<tr class="tabla-empty"><td colspan="9">'+esc(error.message)+'</td></tr>';
      }
    } finally {
      if (!signal.aborted && !guard.isLeaving()) modal.classList.remove('nv-detail-loading');
    }
  }

  function closeDetail() {
    if (!detailTrigger) return;
    detailController?.abort();
    modal.classList.remove('is-open','nv-detail-loading');
    modal.setAttribute('aria-hidden','true');
    detailTrigger.focus();
    detailTrigger = null;
  }

  function setDefaultDates(now = new Date()) {
    const formatter = new Intl.DateTimeFormat('es-CL',{timeZone:'America/Santiago',year:'numeric',month:'2-digit',day:'2-digit'});
    const {year,month,day} = Object.fromEntries(formatter.formatToParts(now).map(({type,value})=>[type,value]));
    $('filtroDesde').value = year+'-'+month+'-01';
    $('filtroHasta').value = year+'-'+month+'-'+day;
  }
  const now = new Date();
  setDefaultDates(now);
  $('headerDate').textContent = now.toLocaleDateString('es-CL',{dateStyle:'full',timeZone:'America/Santiago'});
  const refresh = () => { closeSuggestions(); stateFilter.open=false; page=1; void load(); };
  $('btnActualizar').addEventListener('click',refresh);
  $('btnLimpiarFiltros').addEventListener('click',()=>{
    setDefaultDates();
    for (const field of ['cliente','numero']) $(filters[field]).value='';
    vendorSelect.value = supervised ? 'todos' : '';
    selectedStates.clear();
    defaultStates.forEach(code => selectedStates.add(code));
    syncStateFilter();
    selectedClient = '';
    orden = 'fecha';
    direccion = 'desc';
    renderSort();
    refresh();
  });
  vendorSelect.addEventListener('change',()=>{
    if (supervised) {
      closeDetail();
      selectedClient = '';
      clientInput.value = '';
    }
    refresh();
  });
  stateFilter.addEventListener('change',event=>{
    const input = event.target;
    if (input === allStates) {
      selectedStates.clear();
      if (input.checked) Object.keys(states).forEach(code => selectedStates.add(code));
    } else if (input.checked) selectedStates.add(input.value);
    else selectedStates.delete(input.value);
    syncStateFilter();
  });
  stateFilter.addEventListener('keydown',event=>{
    if (event.key === 'Escape' && stateFilter.open) {
      event.preventDefault();
      event.stopPropagation();
      stateFilter.open = false;
      stateFilter.querySelector('summary').focus();
    }
  });
  document.addEventListener('click',event=>{
    if (stateFilter.open && !stateFilter.contains(event.target)) stateFilter.open = false;
  });
  for (const field of ['desde','hasta','numero']) $(filters[field]).addEventListener('keydown',event=>{
    if (event.key==='Enter') { event.preventDefault(); refresh(); }
  });
  clientInput.addEventListener('input',()=>{
    selectedClient = '';
    closeSuggestions();
    const query = clientInput.value.trim();
    if (query.length >= 2) suggestionTimer = setTimeout(()=>void suggestClients(query),180);
  });
  clientInput.addEventListener('blur',closeSuggestions);
  suggestions.addEventListener('pointerdown',event=>event.preventDefault());
  suggestions.addEventListener('click',event=>{
    const option = event.target.closest('[data-codigo]');
    if (option) selectClient(option);
  });
  clientInput.addEventListener('keydown',event=>{
    if (event.key==='Enter') {
      event.preventDefault();
      if (activeSuggestion >= 0) selectClient(suggestions.children[activeSuggestion]);
      else refresh();
    } else if (event.key==='Escape' && !suggestions.hidden) {
      event.stopPropagation();
      closeSuggestions();
    } else if (!suggestions.hidden && ['ArrowDown','ArrowUp'].includes(event.key)) {
      event.preventDefault();
      const total = suggestions.children.length;
      const step = event.key==='ArrowDown' ? 1 : -1;
      activeSuggestion = activeSuggestion < 0 && step < 0 ? total-1 : (activeSuggestion+step+total)%total;
      [...suggestions.children].forEach((option,index)=>option.setAttribute('aria-selected',String(index===activeSuggestion)));
      clientInput.setAttribute('aria-activedescendant',suggestions.children[activeSuggestion].id);
      suggestions.children[activeSuggestion].scrollIntoView({block:'nearest'});
    }
  });
  sortButtons.forEach(button=>button.addEventListener('click',()=>{
    direccion = orden===button.dataset.orden && direccion==='asc' ? 'desc' : 'asc';
    orden = button.dataset.orden;
    page = 1;
    renderSort();
    void load(false);
  }));
  $('nvPrev').addEventListener('click',()=>{ page--; void load(false); });
  $('nvNext').addEventListener('click',()=>{ page++; void load(false); });
  $('tbodyNotasVenta').addEventListener('click',event=>{
    const trigger=event.target.closest('[data-nv]');
    if (trigger) void openDetail(trigger);
  });
  modal.addEventListener('click',event=>{ if (event.target.dataset.close) closeDetail(); });
  document.addEventListener('keydown',event=>{ if (event.key==='Escape') closeDetail(); });
  renderSort();
  async function loadTeam() {
    vendorSelect.disabled = true;
    vendorSelect.replaceChildren(new Option('Cargando vendedores…',''));
    try {
      const {vendedores} = await request('/contexto');
      if (guard.isLeaving()) return;
      vendorSelect.replaceChildren(new Option('Todos mis vendedores','todos',true,true),
        ...vendedores.map(({usuarioId,nombre,codigoPrincipal})=>
        new Option(nombre+' ('+codigoPrincipal+')',usuarioId)));
      vendorSelect.disabled = false;
      await load();
    } catch (error) {
      if (guard.isLeaving() || error.name === 'AbortError') return;
      vendorSelect.replaceChildren(new Option('Vendedores no disponibles',''));
      status(error.message);
    }
  }
  if (supervised) void loadTeam();
  else void load();
})();
