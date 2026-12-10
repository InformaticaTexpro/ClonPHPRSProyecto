'use strict';
window.TexproJefaturaClientes = function ({api, tasks, esc, money, pct, month}) {
  const root = document.getElementById('jcClassified');
  const output = document.getElementById('classifiedDetail');
  const breadcrumb = document.getElementById('classifiedBreadcrumb');
  const status = document.getElementById('classifiedStatus');
  const names = {nuevos:'Clientes nuevos', recuperados:'Clientes recuperados'};
  const docNames = {F:'Factura',N:'Nota de crédito',D:'Nota de débito'};
  const collator = new Intl.Collator('es-CL', {numeric:true,sensitivity:'base'});
  const decimal = new Intl.NumberFormat('es-CL',{maximumFractionDigits:4});
  const cache = new Map();
  const sorting = new Map();
  const defaults = [['ventaAtribuida','descending'],['ventaAtribuida','descending'],['fecha','descending'],['codigo','ascending']];
  const titles = ['Ranking por vendedor','Clientes','Documentos','Productos'];
  const loading = ['', 'Cargando clientes…', 'Cargando documentos…', 'Cargando detalle…'];
  const actions = ['nombre','cliente','folio'];
  const columns = [
    [['posicion','Posición','number'],['nombre','Vendedor','text'],['clientes','Clientes','number'],
      ['ventaAtribuida','Venta atribuida','number',money],['participacion','Participación','number',pct]],
    [['cliente','Cliente','text'],['identificacion','RUT / Código','text'],['fecha','Fecha clasificación','date'],
      ['ventaAtribuida','Venta atribuida','number',money],['documentos','Documentos','number']],
    [['fecha','Fecha','date'],['tipo','Tipo','text'],['folio','Folio','number'],['vendedor','Vendedor','text'],
      ['ventaOriginal','Venta original','number',money],['ventaAtribuida','Venta atribuida','number',money]],
    [['codigo','Código','text'],['producto','Producto','text'],['cantidad','Cantidad','number',value=>decimal.format(value)],
      ['precioUnitario','Precio unitario','number',money],['totalLinea','Total línea','number',money]]
  ];
  let report, chart, currentData, shownRows = [], selection = 'nuevos', path = [];

  function setData(data, period) {
    tasks.cancel('classified');
    cache.clear();
    sorting.clear();
    path = [];
    currentData = null;
    chart?.destroy();
    chart = null;
    report = data ? {data, period} : null;
    output.replaceChildren();
    breadcrumb.replaceChildren();
    setStatus();
    root.hidden = !report;
    if (!report) return;
    renderChart(data.meses);
    void navigate([]);
  }

  function renderChart(months) {
    if (typeof window.Chart !== 'function') return;
    const series = Object.keys(names);
    chart = new Chart(document.getElementById('classifiedChart'), {
      type:months.length === 1 ? 'bar' : 'line',
      data:{labels:months.map(row=>month(row.mes)+(row.parcial?' · parcial':'')),
        datasets:series.map((kind, index)=>({
          label:names[kind], data:months.map(row=>row[kind+'Cantidad']),
          borderColor:index ? '#F5A623' : '#00A885', backgroundColor:index ? '#F5A623' : '#00A885', tension:.25
        }))},
      options:{responsive:true, maintainAspectRatio:false, scales:{y:{beginAtZero:true,ticks:{precision:0}}},
        interaction:{mode:'index',intersect:false},plugins:{
          legend:{position:'bottom',onClick:(_,item)=>select(series[item.datasetIndex])},
          tooltip:{callbacks:{afterLabel:item=>`Venta: ${money(months[item.dataIndex][series[item.datasetIndex]+'Venta'])}`}}
        }}
    });
  }

  function select(kind) {
    selection = kind;
    if (report) void navigate([]);
  }

  function showBreadcrumb() {
    const labels = [names[selection], ...path.map(item=>item.label)];
    breadcrumb.innerHTML = path.length ? labels.map((label,index)=>index === labels.length-1
      ? `<span aria-current="location">${esc(label)}</span>`
      : `<button type="button" data-depth="${index}">${esc(label)}</button><span aria-hidden="true">›</span>`).join('') : '';
    root.querySelectorAll('[data-classification]').forEach(button =>
      button.setAttribute('aria-pressed',String(button.dataset.classification === selection)));
  }

  function sortValue(value, type) {
    if (value == null || ['', 'sin dato', '—', '-'].includes(String(value).trim().toLowerCase())) return null;
    if (type === 'text') return String(value);
    const comparable = type === 'date' ? Date.parse(value) : Number(value);
    return Number.isFinite(comparable) ? comparable : null;
  }

  function sortRows(rows, key, direction, type) {
    return [...rows].sort((a,b)=>{
      const left=sortValue(a[key],type), right=sortValue(b[key],type);
      if (left === null) return right === null ? 0 : 1;
      if (right === null) return -1;
      const order = type === 'text' ? collator.compare(left,right) : left-right;
      return direction === 'ascending' ? order : -order;
    });
  }

  const navigationKey = (next = path) => JSON.stringify([selection,...next.map(({id,type})=>[id,type])]);
  const activeSort = () => sorting.get(navigationKey()) ?? defaults[path.length];

  function dateLabel(value) {
    return String(value).slice(0,10).split('-').reverse().join('-');
  }

  function tableColumns(depth) {
    return depth === 1 && selection === 'recuperados' ? [...columns[depth],
      ['ultimaCompra','Última compra','date'],['diasInactividad','Días de inactividad','number']
    ] : columns[depth];
  }

  function summary() {
    const vendor = path[0]?.row;
    const client = path[1]?.row;
    const doc = currentData.documento;
    const fields = doc ? [['Cliente',doc.cliente],['Fecha',dateLabel(doc.fecha)],['Vendedor',doc.vendedor],
      ['Venta original',money(doc.ventaOriginal)],['Venta atribuida',money(doc.ventaAtribuida)]]
      : client ? [['Clasificación',names[selection]],['Fecha',dateLabel(client.fecha)],
        ['Venta atribuida',money(client.ventaAtribuida)],['Documentos',client.documentos]]
      : vendor ? [['Clientes',vendor.clientes],['Venta atribuida',money(vendor.ventaAtribuida)]] : [];
    return fields.length ? `<dl class="jc-classified-summary">${fields.map(([label,value])=>
      `<div><dt>${esc(label)}</dt><dd>${esc(value ?? '—')}</dd></div>`).join('')}</dl>` : '';
  }

  function render() {
    const depth = path.length;
    const cols = tableColumns(depth);
    const [key, direction] = activeSort();
    const rows = currentData.ranking ?? currentData.clientes ?? currentData.documentos ?? currentData.productos;
    shownRows = sortRows(rows,key,direction,cols.find(([field])=>field===key)[2]);
    const align = (field,type) => field === 'posicion' ? ' jc-position' : type === 'number' ? ' num' : '';
    const header = cols.map(([field,label,type])=>`<th scope="col" class="${align(field,type).trim()}"${key===field?` aria-sort="${direction}"`:''}>
      <button type="button" data-classified-sort="${field}">${label}<span class="jc-sort-arrow" aria-hidden="true">${key===field?(direction==='ascending'?'↑':'↓'):'↕'}</span></button></th>`);
    const body = shownRows.map((row,index)=>`<tr${actions[depth]?' class="jc-classified-interactive"':''}>${cols.map(([field,,type,format])=>{
      const raw = row[field];
      const available = sortValue(raw,type) !== null;
      const label = available ? esc(format ? format(raw) : type === 'date' ? dateLabel(raw) : raw) : '—';
      const content = field === actions[depth] ? `<button type="button" class="jc-classified-link" data-level-row="${index}">${label}<span aria-hidden="true">›</span></button>`
        : type === 'date' && available ? `<time datetime="${esc(raw)}">${label}</time>` : label;
      return `<td class="${align(field,type).trim()}">${content}</td>`;
    }).join('')}</tr>`);
    output.innerHTML = `<h3 id="classifiedLevelTitle" tabindex="-1">${titles[depth]}</h3>${summary()}`
      +(body.length ? `<div class="jc-table jc-classified-table" tabindex="0" role="region" aria-labelledby="classifiedLevelTitle">
        <table aria-labelledby="classifiedLevelTitle"><thead><tr>${header.join('')}</tr></thead><tbody>${body.join('')}</tbody></table></div>`
        : '<p class="jc-classified-empty">Sin datos en el período.</p>');
  }

  function setStatus(message = '', error = false) {
    output.setAttribute('aria-busy',String(Boolean(message) && !error));
    status.toggleAttribute('data-error',error);
    status.textContent = message;
  }

  function openLevel(next, data, focus) {
    path = next;
    currentData = data.clientes ? {...data,clientes:data.clientes.map(row=>({...row,identificacion:row.rut || row.codigo}))} : data;
    showBreadcrumb();
    render();
    if (focus) output.querySelector('h3').focus();
  }

  async function navigate(next, focus = false) {
    if (tasks.leaving) return;
    tasks.cancel('classified');
    setStatus();
    if (!next.length) {
      const ranking = sortRows(report.data.ranking[selection],'ventaAtribuida','descending','number')
        .map((row,index)=>({...row,posicion:index+1}));
      openLevel(next,{ranking},focus);
      return;
    }
    const url = '/clientes-clasificados' + (next[1] ? `/${next[1].id}/documentos` : '')
      + (next[2] ? `/${next[2].type}/${next[2].id}/productos` : '');
    const key = navigationKey(next);
    if (cache.has(key)) {
      openLevel(next,cache.get(key),focus);
      return;
    }
    setStatus(loading[next.length]);
    const request = tasks.begin('classified');
    try {
      const data = await api(url,{...report.period, clasificacion:selection, vendedorId:next[0].id, snapshot:report.data.snapshot},request.signal);
      if (tasks.leaving || request.signal.aborted) return;
      cache.set(key,data);
      openLevel(next,data,focus);
      setStatus();
    } catch (error) {
      if (!tasks.leaving && !request.signal.aborted && error.name !== 'AbortError') setStatus(error.message,true);
    } finally {
      request.finish();
    }
  }

  output.addEventListener('click',event=>{
    const header = event.target.closest('[data-classified-sort]');
    if (header) {
      const key = header.dataset.classifiedSort;
      const [current,direction] = activeSort();
      const scroll = output.querySelector('.jc-classified-table').scrollLeft;
      sorting.set(navigationKey(),[key,current===key && direction==='descending'?'ascending':'descending']);
      render();
      output.querySelector('.jc-classified-table').scrollLeft = scroll;
      output.querySelector(`[data-classified-sort="${key}"]`).focus({preventScroll:true});
      return;
    }
    const button = event.target.closest('[data-level-row]');
    if (!button) return;
    const row = shownRows[Number(button.dataset.levelRow)];
    const depth = path.length;
    const level = depth === 0 ? {id:row.id,label:row.nombre}
      : depth === 1 ? {id:row.id,label:row.cliente}
      : {id:row.nroInt,type:row.tipo,label:`${docNames[row.tipo]} ${row.folio}`};
    void navigate([...path,{...level,row}],event.detail===0);
  });
  root.querySelectorAll('[data-classification]').forEach(button=>button.addEventListener('click',()=>select(button.dataset.classification)));
  breadcrumb.addEventListener('click',event=>{
    const button = event.target.closest('[data-depth]');
    if (button && report) void navigate(path.slice(0,Number(button.dataset.depth)),event.detail===0);
  });
  return {setData};
};
