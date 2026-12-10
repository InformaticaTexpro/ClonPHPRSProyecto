'use strict';
(() => {
  const page = document.body.dataset.jefatura;
  const $ = id => document.getElementById(id);
  const form = $('periodForm');
  const monthlyControl = $('showMonthly');
  const esc = value => String(value ?? '').replace(/[&<>"']/g, ch => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'})[ch]);
  const clp = new Intl.NumberFormat('es-CL', {style:'currency',currency:'CLP',minimumFractionDigits:0,maximumFractionDigits:0});
  const money = value => value == null ? 'Sin meta' : clp.format(value);
  const outsideTotal = value => value < 0 ? 'Sin venta neta' : money(value);
  const pct = value => value == null ? '—' : `${new Intl.NumberFormat('es-CL',{maximumFractionDigits:1}).format(value)} %`;
  const month = value => new Intl.DateTimeFormat('es-CL',{month:'short',year:'numeric',timeZone:'UTC'}).format(new Date(`${value}-01T00:00:00Z`));
  const monthlyCanvas = page === 'dashboard' ? $('monthlyChart') : null;
  const loadingOverlay = page === 'dashboard' ? $('jcLoadingOverlay') : null;
  const teamTableNode = $('teamTable');
  const scrollTop = $('teamScrollTop');
  const exportControl = $('exportCompliance');
  let monthlyChart = null;
  let tableSort = null;
  let dashboardReport = null;
  let visibleVendors = [];
  let visibleMonths = [];
  let tableObserver = null;
  let dashboardMainLoading = true;
  let analyticsVersion = 0;
  let monthlyTransition = false;
  let exporting = false;
  let appliedPeriod = null;
  let reportVersion = 0;
  const kpiDetail = $('kpiDetail');
  let kpiTrigger = null;

  const tasks = window.TexproJefaturaApi.createTasks();
  const api = (path, query, signal) => window.TexproJefaturaApi.request(path,{query,signal});
  const classified = page === 'dashboard' ? window.TexproJefaturaClientes({api,tasks,esc,money,pct,month}) : null;
  function status(message = '', error = false) {
    $('jcStatus').textContent = message;
    $('jcStatus').toggleAttribute('data-error', error);
  }
  const query = () => Object.fromEntries(new FormData(form));
  const selectedPeriod = () => ({desde:form.elements.desde.value,hasta:form.elements.hasta.value});
  const monthlyEnabled = () => page === 'dashboard'
    ? monthlyControl.getAttribute('aria-pressed') === 'true'
    : Boolean(monthlyControl?.checked);
  const cells = (row, blankNulls = false) => `<td class="num">${blankNulls && row.meta == null ? '' : money(row.meta)}</td><td class="num">${blankNulls && row.venta == null ? '' : money(row.venta)}</td><td class="num">${blankNulls && row.cumplimiento == null ? '' : pct(row.cumplimiento)}</td>`;
  const numericColumns = [['meta','Meta'],['venta','Venta'],['cumplimiento','Cumplimiento']];
  const metrics = entries => entries.map(([title,value])=>`<article><span>${esc(title)}</span><strong>${esc(value)}</strong></article>`).join('');

  const periodLimitMessage = 'El período seleccionado no puede superar un año.';
  function periodMonths({desde,hasta}) {
    if (!desde || !hasta || desde > hasta) return 0;
    const index = date => Number(date.slice(0,4)) * 12 + Number(date.slice(5,7));
    return index(hasta) - index(desde) + 1;
  }
  const supportsMonthlyView = period => periodMonths(period) >= 2 && periodMonths(period) <= 12;

  function validatePeriodControls() {
    const period = selectedPeriod();
    const end = form.elements.hasta;
    if (/^\d{4}-\d{2}-\d{2}$/.test(period.desde)) {
      const last = new Date(`${period.desde.slice(0,7)}-01T00:00:00Z`);
      last.setUTCMonth(last.getUTCMonth()+12,0);
      end.max = last.getUTCFullYear() >= 10000 ? '9999-12-30' : last.toISOString().slice(0,10);
    } else end.removeAttribute('max');
    const tooLong = periodMonths(period) > 12;
    end.setCustomValidity(tooLong ? periodLimitMessage : '');
    if (tooLong) status(periodLimitMessage,true);
    else if ($('jcStatus').textContent === periodLimitMessage) status();
  }

  function updateComplianceControls() {
    const allowed = supportsMonthlyView(selectedPeriod());
    monthlyControl.disabled = !allowed || !dashboardReport || dashboardMainLoading || monthlyTransition;
    monthlyControl.setAttribute('aria-disabled',String(monthlyControl.disabled));
    monthlyControl.setAttribute('aria-busy',String(monthlyTransition));
    monthlyControl.textContent = monthlyTransition ? 'Cargando...' : monthlyEnabled() ? 'Ocultar meses' : 'Ver por meses';
    $('monthlyHelp').hidden = allowed;
    exportControl.disabled = !dashboardReport || dashboardMainLoading || exporting || periodMonths(selectedPeriod()) > 12;
    exportControl.setAttribute('aria-busy',String(exporting));
    exportControl.textContent = exporting ? 'Generando...' : 'Exportar a Excel';
  }

  function setDashboardLoading(loading) {
    if (!loadingOverlay) return;
    dashboardMainLoading = loading;
    $('mainWrapper').setAttribute('aria-busy', String(loading));
    loadingOverlay.setAttribute('aria-hidden', String(!loading));
    updateComplianceControls();
  }

  function dashboardMetrics(entries, clients = false) {
    const icons = [
      ['verde', 'M3 17l6-6 4 4 7-8m-5 0h5v5'],
      ['azul', 'M12 2v20m4-16H9a3 3 0 000 6h6a3 3 0 010 6H8'],
      ['naranja', 'M20 12a8 8 0 11-8-8 8 8 0 018 8zm-5 0a3 3 0 11-3-3 3 3 0 013 3z'],
      ['concurso', 'M16 21v-2a4 4 0 00-4-4H7a4 4 0 00-4 4v2m18 0v-2a4 4 0 00-3-4M13 7a3.5 3.5 0 11-7 0 3.5 3.5 0 017 0zm4-3a3.5 3.5 0 010 6'],
      ['azul', 'M5 5h14v14H5zm3 7l3 3 5-6'],
      ['naranja', 'M5 5h14v14H5zm3 7h8'],
      ['verde', 'M20 6l-11 11-5-5'],
      ['rojo', 'M6 6l12 12M18 6L6 18'],
      ['verde', 'M16 21v-2a4 4 0 00-4-4H6a4 4 0 00-4 4v2M13 7a4 4 0 11-8 0 4 4 0 018 0zm6 1v8m-4-4h8'],
      ['azul', 'M3 12a9 9 0 119 9m-9-9V5m0 7h7']
    ];
    const selectedIcons = clients ? icons.slice(-2) : icons;
    return entries.map(([title,value,action,caption,help],index) => {
      const [color,path] = selectedIcons[index];
      const tag = action ? 'button' : 'article';
      return `<${tag} class="kpi-card"${action ? ` type="button" data-kpi-detail="${esc(action)}" aria-haspopup="dialog"` : ''}${help ? ` title="${esc(help)}"` : ''}>
        <span class="kpi-icono kpi-icono--${color}" aria-hidden="true"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="${path}"/></svg></span>
        <span class="kpi-info"><span class="kpi-label">${esc(title)}</span><span class="kpi-valor">${esc(value)}</span>${help ? `<span class="kpi-caption">${esc(help)}</span>` : ''}${caption ? `<span class="kpi-caption">${esc(caption)}</span>` : ''}</span>
      </${tag}>`;
    }).join('');
  }

  function openKpiDetail(trigger) {
    if (tasks.leaving || !dashboardReport || dashboardMainLoading) return;
    const kind = trigger.dataset.kpiDetail;
    const {empresa,detalleCumplimiento,periodo} = dashboardReport;
    const dates = [periodo.desde, periodo.hasta].map(date=>date.split('-').reverse().join('-')).join(' a ');
    $('kpiDetailPhysical').hidden = kind !== 'fuera';
    $('kpiDetailCreditNote').hidden = kind !== 'fuera' || empresa.ventaFisicaFueraEquipo >= 0;
    let title, summary, headers, rows, footer = '';
    if (kind === 'fuera') {
      title = 'Venta fuera del equipo';
      summary = `${empresa.codigosFueraEquipo.length} códigos · ${dates}`;
      const total = outsideTotal(empresa.ventaFisicaFueraEquipo);
      $('kpiDetailOutside').textContent = total;
      headers = ['Código','Vendedor','Venta Softland','Estado'];
      const states = {NO_ASIGNADO:'Usuario GICOTEX · No asignado',ASIGNADO_OTRO_JEFE:'Asignado a otro Jefe Comercial',SIN_USUARIO_GICOTEX:'Sin usuario GICOTEX'};
      rows = empresa.codigosFueraEquipo.map(row=>[row.codigo || 'Sin código',row.nombreVendedor || '—',money(row.venta),states[row.estadoAsignacion]]);
      footer = `<tfoot><tr><th scope="row" colspan="2">Total</th><td>${esc(total)}</td><td></td></tr></tfoot>`;
    } else {
      const missing = kind === 'noCumplen';
      title = missing ? 'No cumplen meta' : 'Cumplen meta';
      const vendors = detalleCumplimiento[kind];
      summary = `${vendors.length} vendedores · ${dates}`;
      headers = ['Vendedor','Código principal','Venta','Meta','Cumplimiento'];
      if (missing) headers.push('Falta para meta');
      rows = vendors.map(row=>[row.nombre,row.codigoPrincipal ?? '—',money(row.venta),money(row.meta),pct(row.cumplimiento),
        ...(missing ? [money(row.faltaMeta)] : [])]);
    }
    $('kpiDetailTitle').textContent = title;
    $('kpiDetailSummary').textContent = summary;
    $('kpiDetailTable').innerHTML = `<table class="dash-tabla"><thead><tr>${headers.map(label=>`<th scope="col">${esc(label)}</th>`).join('')}</tr></thead>
      <tbody>${rows.length ? rows.map(row=>`<tr>${row.map(value=>`<td>${esc(value)}</td>`).join('')}</tr>`).join('') : `<tr><td colspan="${headers.length}">Sin registros para el período.</td></tr>`}</tbody>${footer}</table>`;
    kpiTrigger = trigger;
    kpiDetail.showModal();
  }

  function renderDashboardRankings(data) {
    const {clientes,rankings} = data;
    $('clientMetrics').innerHTML = dashboardMetrics([
      ['Clientes nuevos',clientes.nuevos], ['Clientes recuperados',clientes.recuperados]
    ],true);
    for (const [id, rows, product] of [
      ['topClients', rankings.cliente.top, false], ['topProducts', rankings.producto.top, true]
    ]) {
      $(id).innerHTML = rows.length ? `<div class="jc-table" tabindex="0"><table><thead><tr>
        <th scope="col">Posición</th>${product ? '<th scope="col">Código</th><th scope="col">Producto</th><th scope="col">Categoría</th>' : '<th scope="col">Cliente</th>'}
        <th scope="col" class="num">Venta</th><th scope="col" class="num">Participación</th></tr></thead><tbody>
        ${rows.map((row,i) => `<tr><td>${i+1}</td>${product ? `<td>${esc(row.codigo ?? '—')}</td>` : ''}
          <th scope="row">${esc(row.nombre ?? '—')}</th>${product ? `<td>${esc(row.categoria ?? '—')}</td>` : ''}
          <td class="num">${money(row.venta)}</td><td class="num">${pct(row.participacion)}</td></tr>`).join('')}
        </tbody></table></div>` : '<p>Sin datos en el período.</p>';
    }
  }

  function setAnalyticsState({loading = false, error = '', clear = false} = {}) {
    $('jcAnalytics').setAttribute('aria-busy', String(loading));
    if (!loading && !error && !clear) return;
    if (clear) classified?.setData(null);
    for (const [id, text] of [
      ['clientMetrics','Calculando clientes…'],['topClients','Cargando análisis comercial…'],['topProducts','Cargando análisis comercial…']
    ]) {
      const block = $(id);
      block.replaceChildren();
      if (loading || error) {
        const message = document.createElement('p');
        message.className = 'jc-analytics-state';
        message.setAttribute('role','status');
        message.textContent = error || text;
        message.toggleAttribute('data-error',Boolean(error));
        block.append(message);
      }
    }
  }

  async function loadDashboardAnalytics(period, version) {
    if (tasks.leaving) return;
    const task = tasks.begin('analytics');
    setAnalyticsState({loading:true});
    try {
      const data = await api('/dashboard/analitica',period,task.signal);
      if (tasks.leaving || task.signal.aborted || version !== analyticsVersion) return;
      if (data.periodo?.desde !== period.desde || data.periodo?.hasta !== period.hasta
        || !Number.isFinite(data.clientes?.nuevos) || !Number.isFinite(data.clientes?.recuperados)
        || !Array.isArray(data.rankings?.cliente?.top) || !Array.isArray(data.rankings?.producto?.top)) {
        throw new Error('El reporte analítico llegó incompleto.');
      }
      renderDashboardRankings(data);
      classified?.setData(data.clasificacion, period);
    } catch (error) {
      if (!tasks.leaving && version === analyticsVersion && !task.signal.aborted && error.name !== 'AbortError') {
        setAnalyticsState({error:'No se pudo cargar el análisis comercial. ' + error.message});
      }
    } finally {
      task.finish();
      if (!tasks.leaving && !task.signal.aborted && version === analyticsVersion) setAnalyticsState();
    }
  }

  function renderMonthlyChart(rows) {
    monthlyChart?.destroy();
    monthlyChart = null;
    const message = $('monthlyChartMessage');
    const noChart = !rows.length || typeof window.Chart !== 'function';
    monthlyCanvas.hidden = noChart;
    message.hidden = !noChart;
    message.textContent = !rows.length ? 'Sin datos en el período.' : 'No se pudo cargar el gráfico.';
    if (noChart) return;

    const compactCLP = new Intl.NumberFormat('es-CL', {style:'currency', currency:'CLP', notation:'compact', maximumFractionDigits:1});
    const singleMonth = rows.length === 1;
    monthlyChart = new window.Chart(monthlyCanvas, {
      type: singleMonth ? 'bar' : 'line',
      data: {
        labels: rows.map(row => month(row.mes) + (row.parcial === true ? ' · parcial' : '')),
        datasets: [
          {label:'Venta', data:rows.map(row => row.venta), borderColor:'#00E2A7', backgroundColor:singleMonth ? '#00A885' : 'rgba(0,226,167,.08)', fill:!singleMonth},
          {label:'Meta', data:rows.map(row => row.meta), borderColor:'#F5A623', backgroundColor:'#F5A623', borderDash:[6,4], spanGaps:false}
        ]
      },
      options: {
        responsive: true,
        maintainAspectRatio: false,
        elements: {line:{tension:.35}},
        interaction: {mode:'index', intersect:false},
        plugins: {
          legend: {position:'bottom'},
          tooltip: {callbacks:{label:item => `${item.dataset.label}: ${money(item.parsed.y)}`}}
        },
        scales: {y:{beginAtZero:singleMonth,ticks:{callback:value => compactCLP.format(value)}}}
      }
    });
  }

  function dashboardArea(area) {
    const value = area?.trim();
    if (!value) return null;
    const key = value.toLowerCase();
    const labels = {productos_quimicos:'Productos Químicos', tratamiento_agua:'Tratamiento de Agua', ventas:'Ventas'};
    return Object.hasOwn(labels,key) ? labels[key] : value;
  }

  function tableMonth(row) {
    if (page !== 'dashboard') return month(row.mes) + (row.parcial ? ' · parcial' : '');
    const date = new Date(`${row.mes}-01T00:00:00Z`);
    const name = new Intl.DateTimeFormat('es-CL',{month:'short',timeZone:'UTC'}).format(date).replace(/\.$/,'');
    return `${name} ${row.mes.slice(0,4)}${row.parcial ? ' · parcial' : ''}`;
  }

  function vendorRows(vendors, monthly) {
    return vendors.map(v => `<tr><th scope="row">${esc(v.nombre)}</th><td>${esc((page === 'dashboard' ? dashboardArea(v.area) : v.area) || '—')}</td>
      ${cells(v)}${monthly.map(m => cells(v.meses?.[m.mes] ?? {},page === 'dashboard')).join('')}</tr>`).join('');
  }

  function teamTable(data, monthly) {
    const isMonthly = monthly.length > 0;
    if (!data.vendedores.length) return '<p>Sin vendedores supervisados.</p>';
    const dashboard = page === 'dashboard';
    const header = (key, label, numeric = false) => {
      if (!dashboard) return numeric ? `<th>${label}</th>` : `<th scope="col" ${isMonthly ? 'rowspan="2"' : ''}>${label}</th>`;
      const layout = numeric ? ' class="num"' : isMonthly ? ' rowspan="2"' : '';
      return `<th scope="col"${layout} aria-sort="none"><button type="button" data-sort="${esc(key)}">${label}<span class="jc-sort-arrow" aria-hidden="true"></span></button></th>`;
    };
    const numberHeaders = (suffix = '') => numericColumns.map(([key,label]) => header(key + suffix,label,true)).join('');
    const colgroups = dashboard ? isMonthly
      ? '<colgroup span="2"></colgroup>' + '<colgroup span="3"></colgroup>'.repeat(monthly.length + 1)
      : '<colgroup><col><col><col><col><col></colgroup>'
      : '';
    return `<div class="jc-table${isMonthly?' jc-months':''}" tabindex="0" aria-label="Tabla de vendedores"><table>${colgroups}<thead><tr>
      ${header('nombre','Vendedor')}${header('area','Área')}
      ${isMonthly?`<th colspan="3" scope="colgroup">Período</th>${monthly.map(m=>`<th scope="colgroup" colspan="3">${esc(tableMonth(m))}</th>`).join('')}</tr><tr>${numberHeaders()}${monthly.map(m => numberHeaders(':' + m.mes)).join('')}`:numberHeaders()}
      </tr></thead><tbody>${vendorRows(data.vendedores,monthly)}
      </tbody><tfoot><tr><th scope="row">Total equipo</th><td></td>${cells(data.total)}${monthly.map(m => cells(m,dashboard)).join('')}</tr></tfoot></table></div>`;
  }

  function updateComplianceScroll() {
    if (tasks.leaving) return;
    const viewport = teamTableNode.querySelector('.jc-table');
    const overflow = viewport && viewport.scrollWidth > viewport.clientWidth;
    scrollTop.hidden = !overflow;
    if (!overflow) return;
    scrollTop.firstElementChild.style.width = `${viewport.scrollWidth}px`;
    if (scrollTop.scrollLeft !== viewport.scrollLeft) scrollTop.scrollLeft = viewport.scrollLeft;
  }

  function renderComplianceTable() {
    visibleVendors = dashboardReport.vendedores;
    visibleMonths = monthlyEnabled() ? dashboardReport.meses : [];
    tableObserver?.disconnect();
    teamTableNode.innerHTML = teamTable(dashboardReport,visibleMonths);
    const table = teamTableNode.querySelector('table');
    if (table) {
      enableDashboardSorting(table,visibleVendors,visibleMonths);
      tableObserver = new ResizeObserver(updateComplianceScroll);
      tableObserver.observe(table);
      tableObserver.observe(table.parentElement);
    }
    updateComplianceScroll();
  }

  function enableDashboardSorting(table, vendors, monthly) {
    const buttons = [...table.querySelectorAll('thead button[data-sort]')];
    if (tableSort && !buttons.some(button => button.dataset.sort === tableSort.key)) tableSort = null;

    function applySort() {
      const {key,direction} = tableSort;
      const [field,mes] = key.split(':');
      const value = vendor => field === 'area' ? dashboardArea(vendor.area) : (mes ? vendor.meses?.[mes] : vendor)?.[field];
      const rows = [...vendors].sort((a,b) => {
        const first = value(a), second = value(b);
        if (first == null || second == null) return Number(first == null) - Number(second == null);
        const order = field === 'nombre' || field === 'area'
          ? first.localeCompare(second,'es-CL')
          : first - second;
        return direction === 'ascending' ? order : -order;
      });
      visibleVendors = rows;
      table.tBodies[0].innerHTML = vendorRows(rows,monthly);
      for (const button of buttons) {
        const active = button.dataset.sort === key;
        button.parentElement.setAttribute('aria-sort',active ? direction : 'none');
        button.querySelector('.jc-sort-arrow').textContent = active ? (direction === 'ascending' ? '↑' : '↓') : '';
      }
      updateComplianceScroll();
    }
    if (tableSort) applySort();
    for (const button of buttons) {
      button.addEventListener('click',() => {
        const key = button.dataset.sort;
        const direction = tableSort?.key === key && tableSort.direction === 'ascending' ? 'descending' : 'ascending';
        tableSort = {key,direction};
        applySort();
      });
    }
  }

  // Empaqueta OpenXML en un ZIP sin compresión, como Control de Clientes.
  function xlsxArchive(files) {
    const encoder = new TextEncoder();
    const crcTable = Array.from({length:256},(_,value) => {
      for (let bit=0;bit<8;bit++) value = (value >>> 1) ^ (value & 1 ? 0xedb88320 : 0);
      return value >>> 0;
    });
    const entries = [], directory = [];
    let offset = 0, directorySize = 0;
    for (const [path,content] of Object.entries(files)) {
      const name = encoder.encode(path), data = encoder.encode(content);
      let crc = 0xffffffff;
      for (const byte of data) crc = crcTable[(crc ^ byte) & 255] ^ (crc >>> 8);
      crc ^= 0xffffffff;

      const local = new DataView(new ArrayBuffer(30 + name.length));
      local.setUint32(0,0x04034b50,true);
      local.setUint16(4,20,true);
      local.setUint16(12,33,true);
      local.setUint32(14,crc,true);
      local.setUint32(18,data.length,true);
      local.setUint32(22,data.length,true);
      local.setUint16(26,name.length,true);
      new Uint8Array(local.buffer,30).set(name);

      const central = new DataView(new ArrayBuffer(46 + name.length));
      central.setUint32(0,0x02014b50,true);
      central.setUint16(4,20,true);
      central.setUint16(6,20,true);
      central.setUint16(14,33,true);
      central.setUint32(16,crc,true);
      central.setUint32(20,data.length,true);
      central.setUint32(24,data.length,true);
      central.setUint16(28,name.length,true);
      central.setUint32(42,offset,true);
      new Uint8Array(central.buffer,46).set(name);

      entries.push(local.buffer,data);
      directory.push(central.buffer);
      offset += local.byteLength + data.length;
      directorySize += central.byteLength;
    }
    const end = new DataView(new ArrayBuffer(22));
    end.setUint32(0,0x06054b50,true);
    end.setUint16(8,directory.length,true);
    end.setUint16(10,directory.length,true);
    end.setUint32(12,directorySize,true);
    end.setUint32(16,offset,true);
    return new Blob([...entries,...directory,end.buffer],{type:'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'});
  }

  function complianceWorkbook(rows) {
    const sheetNS = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
    const relNS = 'http://schemas.openxmlformats.org/package/2006/relationships';
    const officeRel = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    const columnName = index => {
      let name = '';
      for (index++;index;index=Math.floor((index-1)/26)) name = String.fromCharCode(65+(index-1)%26) + name;
      return name;
    };
    const sheetRows = rows.map((row,index) => {
      const cells = row.map((value,column) => {
        if (value == null) return '';
        const ref = `${columnName(column)}${index+1}`;
        if (typeof value === 'number') {
          const percent = (column-2)%3 === 2;
          return `<c r="${ref}"${percent ? ' s="1"' : ''}><v>${percent ? value/100 : value}</v></c>`;
        }
        return `<c r="${ref}" t="inlineStr"><is><t xml:space="preserve">${esc(value.replace(/[\u0000-\u0008\u000b\u000c\u000e-\u001f]/g,''))}</t></is></c>`;
      }).join('');
      return `<row r="${index+1}">${cells}</row>`;
    }).join('');
    return xlsxArchive({
      '[Content_Types].xml': '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/></Types>',
      '_rels/.rels': `<Relationships xmlns="${relNS}"><Relationship Id="rId1" Type="${officeRel}/officeDocument" Target="xl/workbook.xml"/></Relationships>`,
      'xl/workbook.xml': `<workbook xmlns="${sheetNS}" xmlns:r="${officeRel}"><sheets><sheet name="Cumplimiento vendedores" sheetId="1" r:id="rId1"/></sheets></workbook>`,
      'xl/_rels/workbook.xml.rels': `<Relationships xmlns="${relNS}"><Relationship Id="rId1" Type="${officeRel}/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="${officeRel}/styles" Target="styles.xml"/></Relationships>`,
      'xl/styles.xml': `<styleSheet xmlns="${sheetNS}"><fonts count="1"><font><sz val="11"/><name val="Calibri"/></font></fonts><fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills><borders count="1"><border/></borders><cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs><cellXfs count="2"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="10" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/></cellXfs><cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>`,
      'xl/worksheets/sheet1.xml': `<worksheet xmlns="${sheetNS}"><sheetFormatPr defaultColWidth="23"/><sheetData>${sheetRows}</sheetData></worksheet>`
    });
  }

  async function exportCompliance() {
    if (tasks.leaving || exportControl.disabled) return;
    const {periodo,total} = dashboardReport;
    const vendors = visibleVendors, months = visibleMonths;
    exporting = true;
    updateComplianceControls();
    try {
      // Cede el turno de la interfaz antes de serializar el archivo en memoria.
      await new Promise(resolve => setTimeout(resolve,0));
      if (tasks.leaving) return;
      const labels = suffix => numericColumns.map(([,label]) => label + suffix);
      const values = row => numericColumns.map(([key]) => row?.[key]);
      const header = ['Vendedor','Área',...labels(months.length ? ' período' : ''),
        ...months.flatMap(row => labels(' ' + tableMonth(row).replace(' · parcial',' (parcial)')))];
      const rows = vendors.map(v => [v.nombre,dashboardArea(v.area),...values(v),
        ...months.flatMap(m => values(v.meses?.[m.mes]))]);
      rows.push(['TOTAL EQUIPO',null,...values(total),...months.flatMap(values)]);
      const suffix = (months.length ? 'Mensual_' : '') + periodo.desde + '_' + periodo.hasta;
      const filename = `Jefatura_Comercial_Cumplimiento_${suffix}`.replace(/[^A-Za-z0-9_-]/g,'_') + '.xlsx';
      const url = URL.createObjectURL(complianceWorkbook([header,...rows]));
      const link = document.createElement('a');
      link.href = url;
      link.download = filename;
      try {
        document.body.append(link);
        link.click();
      } finally {
        link.remove();
        setTimeout(() => URL.revokeObjectURL(url),1000);
      }
    } catch (error) {
      if (!tasks.leaving) status('No se pudo generar el archivo Excel. ' + error.message,true);
    } finally {
      exporting = false;
      if (!tasks.leaving) updateComplianceControls();
    }
  }

  async function report(parameters, requestedMonths = monthlyEnabled(), refreshAnalytics = true) {
    if (tasks.leaving) return;
    if (periodMonths(parameters) > 12) { status(periodLimitMessage,true); return; }
    const version = ++reportVersion;
    const task = tasks.begin('report');
    const loadAnalytics = page === 'dashboard' && (refreshAnalytics || dashboardReport?.periodo?.desde !== parameters.desde
      || dashboardReport?.periodo?.hasta !== parameters.hasta);
    if (loadAnalytics) {
      analyticsVersion++;
      tasks.cancel('analytics');
      setAnalyticsState({clear:true});
    }
    let completedPeriod = null;
    setDashboardLoading(true);
    status(page === 'dashboard' ? '' : 'Cargando información del equipo…');
    try {
      const showMonths = requestedMonths && (page !== 'dashboard' || supportsMonthlyView(parameters));
      const data = await api(`/${page}`, {...parameters,mensual:showMonths?'1':'0'},task.signal);
      if (tasks.leaving || task.signal.aborted || version!==reportVersion) return;
      if (!data.total || !Array.isArray(data.meses) || !Array.isArray(data.vendedores)
        || data.periodo?.desde !== parameters.desde || data.periodo?.hasta !== parameters.hasta) {
        throw new Error('El reporte principal llegó incompleto.');
      }
      const {total:t} = data;
      const indicators = [['Venta equipo',money(t.venta)],['Meta equipo',money(t.meta)],['Cumplimiento equipo',pct(t.cumplimiento)],
        ['Vendedores supervisados',t.vendedores],['Con meta',t.conMeta],['Sin meta',t.sinMeta],['Cumplen meta',t.cumplen],['No cumplen meta',t.noCumplen]];
      if (page === 'dashboard') {
        const e = data.empresa;
        $('companyMetrics').innerHTML = dashboardMetrics([
          ['Venta Empresa',money(e.ventaEmpresa),null,'Venta física registrada en Softland.'],
          ['Venta Física Equipo',money(e.ventaFisicaEquipo),null,'Facturación Softland de los códigos del equipo en el período.'],
          ['Venta Fuera del Equipo',outsideTotal(e.ventaFisicaFueraEquipo),'fuera',`${e.codigosFueraEquipo.length} códigos · Ver detalle`,'Venta física de códigos que no pertenecen al equipo.'],
          ['Cobertura del Equipo',pct(e.coberturaFisicaEquipo),null,'Participación física del equipo en la venta empresa.']]);
        $('teamMetrics').innerHTML = dashboardMetrics([
          ['Venta Mi Equipo',money(e.ventaEquipoAtribuida),null,'Venta reconocida comercialmente al equipo. Incluye compartidas, códigos P/C y Ventas Diferidas.'],
          ['Meta Equipo',money(t.meta)],['Cumplimiento Equipo',pct(t.cumplimiento)],['Vendedores Supervisados',t.vendedores],
          ['Con Meta',t.conMeta],['Sin Meta',t.sinMeta],
          ['Cumplen Meta',t.cumplen,'cumplen','Ver detalle'],['No Cumplen Meta',t.noCumplen,'noCumplen','Ver detalle']]);
      } else $('teamMetrics').innerHTML = metrics(indicators);
      if (monthlyCanvas) renderMonthlyChart(data.meses);
      if (page === 'dashboard') {
        dashboardReport = data;
        monthlyControl.setAttribute('aria-pressed',String(showMonths));
        renderComplianceTable();
      } else {
        teamTableNode.innerHTML = teamTable(data,showMonths ? data.meses : []);
      }
      appliedPeriod = data.periodo;
      completedPeriod = data.periodo;
      status();
    } catch(error) { if (!tasks.leaving && !task.signal.aborted && version===reportVersion && error.name !== 'AbortError') status(error.message,true); }
    finally {
      task.finish();
      if (!tasks.leaving && !task.signal.aborted && version===reportVersion) {
        setDashboardLoading(false);
        if (loadAnalytics && completedPeriod) void loadDashboardAnalytics(completedPeriod,analyticsVersion);
      }
    }
  }

  form.addEventListener('submit',event=>{event.preventDefault();report(query());});
  if (page === 'dashboard') {
    window.TexproJefaturaApi.guardSidebarNavigation(tasks,$('jcLeaveDialog'));
    for (const container of [$('companyMetrics'),$('teamMetrics')]) container.addEventListener('click',event => {
      const trigger = event.target.closest('[data-kpi-detail]');
      if (trigger) openKpiDetail(trigger);
    });
    kpiDetail.addEventListener('close',()=>{ if (!tasks.leaving) kpiTrigger?.focus(); kpiTrigger = null; });
    form.addEventListener('input',() => {
      validatePeriodControls();
      if (monthlyEnabled() && !supportsMonthlyView(selectedPeriod())) {
        monthlyControl.setAttribute('aria-pressed','false');
        renderComplianceTable();
      }
      updateComplianceControls();
    });
    monthlyControl.addEventListener('click',async () => {
      if (monthlyControl.disabled) return;
      monthlyTransition = true;
      try {
        await report(selectedPeriod(),!monthlyEnabled(),false);
      } finally {
        monthlyTransition = false;
        if (!tasks.leaving) updateComplianceControls();
      }
    });
    scrollTop.addEventListener('scroll',() => {
      const viewport = teamTableNode.querySelector('.jc-table');
      if (viewport && viewport.scrollLeft !== scrollTop.scrollLeft) viewport.scrollLeft = scrollTop.scrollLeft;
    });
    teamTableNode.addEventListener('scroll',event => {
      if (event.target.matches('.jc-table') && scrollTop.scrollLeft !== event.target.scrollLeft) {
        scrollTop.scrollLeft = event.target.scrollLeft;
      }
    },true);
    window.addEventListener('resize',updateComplianceScroll);
    exportControl.addEventListener('click',exportCompliance);
  } else {
    monthlyControl?.addEventListener('change',()=>report(appliedPeriod||query()));
  }
  const context = tasks.begin('context');
  api('/contexto',undefined,context.signal).then(data=>{
    context.finish();
    if (tasks.leaving || context.signal.aborted) return;
    form.elements.desde.value=data.periodo.desde;
    form.elements.hasta.value=data.periodo.hasta;
    validatePeriodControls();
    if (loadingOverlay) for (const control of form.elements) control.disabled = false;
    return report(page === 'dashboard' ? {desde:data.periodo.desde, hasta:data.periodo.hasta} : query());
  }).catch(error=>{
    if (tasks.leaving || context.signal.aborted || error.name === 'AbortError') return;
    setDashboardLoading(false);
    if (loadingOverlay) for (const control of form.elements) control.disabled = false;
    status(error.message,true);
  }).finally(context.finish);
})();
