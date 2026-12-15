<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(2);

$root=dirname(__DIR__);
$chrome='C:/Program Files/Google/Chrome/Application/chrome.exe';
if (!is_file($chrome)) $chrome='C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe';
if (!is_file($chrome)) throw new RuntimeException('No hay navegador local.');
$dir=sys_get_temp_dir().'/jefatura-ui-'.bin2hex(random_bytes(6));
mkdir($dir);
$mock=<<<'JS'
const period={desde:'2026-01-15',hasta:'2026-02-10'};
const team=[{id:2,nombre:'Vendedora Químicos',area:'Productos Químicos'}, {id:3,nombre:'Vendedor sin meta',area:'Agua'}];
const total={meta:220,venta:520,cumplimiento:236.36,vendedores:2,conMeta:1,sinMeta:1,cumplen:1,noCumplen:0};
const months=[{mes:'2026-01',parcial:true,meta:120,venta:320,cumplimiento:266.6},{mes:'2026-02',parcial:true,meta:100,venta:200,cumplimiento:200}];
function calendarRows({desde,hasta}) {
  const rows=[];
  const day=date=>date.toISOString().slice(0,10);
  for(let first=new Date(`${desde.slice(0,7)}-01T00:00:00Z`);day(first)<=hasta;first.setUTCMonth(first.getUTCMonth()+1)) {
    const last=new Date(first);
    last.setUTCMonth(last.getUTCMonth()+1,0);
    rows.push({mes:day(first).slice(0,7),parcial:desde>day(first)||hasta<day(last)});
  }
  return rows;
}
const values=(meta,venta)=>({meta,venta,cumplimiento:meta?venta/meta*100:null});
const vendors=[{...team[0],...values(220,370),meses:{'2026-01':values(120,170),'2026-02':values(100,200)}},{...team[1],...values(null,150),meses:{'2026-01':values(null,150),'2026-02':values(null,0)}}];
const dashboardVendors=[
  {...vendors[0],area:'PRODUCTOS_QUIMICOS'},
  {...vendors[1],area:'TRATAMIENTO_AGUA'},
  {id:4,nombre:'Ana Venta Cero',area:'ventas',...values(0,0),meses:{'2026-01':values(0,0),'2026-02':values(0,0)}}
];
const admin={supervisores:[{id:1,nombre:'Jefa A'},{id:7,nombre:'Jefe B'}],vendedoresElegibles:team.map((v,i)=>({...v,codigos:[{cod_vendedor:i?'20':'10',tipo:i?'C':'P'}]})),asignacionesActivas:[{supervisor_usuario_id:1,vendedor_usuario_id:2},{supervisor_usuario_id:7,vendedor_usuario_id:3}]};
let transfers=[], confirmed=0;
const vendorRequests=[], historyRequests=[];
let releaseVendor, releaseHistory, failVendor=false;
const dashboardRequests=[], charts=[], classifiedCharts=[], drillRequests=[];
const classifiedClient='a'.repeat(64);
let releaseDrill, holdDrill=false, failDrill=false;
const analyticsRequests=[], apiSmokeResponses=[];
const dashboardExits=[], unexpectedErrors=[];
window.addEventListener('error',event=>unexpectedErrors.push(event.message));
window.addEventListener('unhandledrejection',event=>unexpectedErrors.push(String(event.reason)));
let holdAnalytics=true;
const downloads=[];
let releaseContext, releaseReport, failReport=false, failDownload=false, exportBlob;
const dashboardContext=new Promise(resolve=>{releaseContext=resolve;});
if(SCENARIO==='dashboard'||SCENARIO==='ventas-vendedor'){
  window.Chart=class {
    constructor(canvas,config){Object.assign(this,{canvas,config,destroyed:false});(canvas.id==='classifiedChart'?classifiedCharts:charts).push(this);}
    destroy(){this.destroyed=true;}
  };
}
if(SCENARIO==='dashboard'){
  const createObjectURL=URL.createObjectURL.bind(URL);
  URL.createObjectURL=blob=>{
    if(failDownload)throw Error('Falla de archivo simulada.');
    exportBlob=blob;
    return createObjectURL(blob);
  };
  const clickAnchor=HTMLAnchorElement.prototype.click;
  HTMLAnchorElement.prototype.click=function(){
    if(this.download)downloads.push({filename:this.download,blob:exportBlob});
    else clickAnchor.call(this);
  };
}
window.confirm=()=>{confirmed++;return true;};
localStorage.setItem('token','local-test');
window.fetch=async(url,opts={})=>{
  const u=new URL(url,'http://test.invalid');const p=u.pathname;const q=u.searchParams;
  let status=200,data={ok:true};
  if(p==='/api/auth/me'){
    const menus=[{id:1,codigo:'jefatura_comercial',nombre:'Dashboard Comercial',url:'/src/modulo/jefatura-comercial/dashboard/index.html',grupo:'Jefatura Comercial'},
      {id:2,codigo:'jefatura_comercial_ventas_vendedor',nombre:'Ventas por Vendedor',url:'/src/modulo/jefatura-comercial/ventas-vendedor/index.html',grupo:'Jefatura Comercial'},
      {id:3,codigo:'jefatura_comercial_historial',nombre:'Historial Cliente',url:'/src/modulo/jefatura-comercial/historial/index.html',grupo:'Jefatura Comercial'}];
    data={ok:true,user:{nombre:'Jefatura TEST',menus:SCENARIO==='historial'?menus:menus.slice(0,2)},allMenus:menus};
  }else if(p==='/api/admin/jefatura-comercial/contexto')Object.assign(data,admin);
  else if(p==='/api/admin/jefatura-comercial/1/supervision'){
    transfers.push(JSON.parse(opts.body).vendedor_usuario_ids);admin.asignacionesActivas=[2,3].map(v=>({supervisor_usuario_id:1,vendedor_usuario_id:v}));Object.assign(data,admin);
  }else if(p.endsWith('/contexto')){
    if(SCENARIO==='dashboard')await dashboardContext;
    Object.assign(data,{vendedores:team,periodo:period});
  }else if(p.endsWith('/test-response')){
    return apiSmokeResponses.shift();
  }else if(p.includes('/clientes-clasificados')){
    drillRequests.push({path:p,params:Object.fromEntries(q),signal:opts.signal});
    if(holdDrill)await new Promise(resolve=>{releaseDrill=resolve;});
    if(failDrill)return new Response(JSON.stringify({ok:false,error:'Error de detalle simulado.'}),{status:503,headers:{'Content-Type':'application/json'}});
    if(p.endsWith('/productos'))Object.assign(data,{documento:{cliente:'Cliente clasificado',fecha:'2026-02-03',vendedor:'CLAUDIA',ventaOriginal:200,ventaAtribuida:125},
      productos:[{codigo:'P-10',producto:'ZULEMA',cantidad:100,precioUnitario:null,totalLinea:2500},
        {codigo:'P-2',producto:'Producto clasificado',cantidad:2,precioUnitario:900,totalLinea:900},
        {codigo:'P-1',producto:'ANA',cantidad:10,precioUnitario:10000,totalLinea:10000}]});
    else if(p.endsWith('/documentos'))data.documentos=[
      {tipo:'F',nroInt:'12',folio:'30',fecha:'2026-02-03',vendedor:'CLAUDIA',ventaOriginal:200,ventaAtribuida:125},
      {tipo:'D',nroInt:'20',folio:'100',fecha:'2026-01-22',vendedor:'ZULEMA',ventaOriginal:10000,ventaAtribuida:2500},
      {tipo:'N',nroInt:'21',folio:'2',fecha:'2024-12-20',vendedor:'ANA',ventaOriginal:-900,ventaAtribuida:-500}];
    else data.clientes=[{id:'b'.repeat(64),cliente:'ZULEMA',codigo:'2',fecha:'2026-01-22',documentos:10,ventaAtribuida:2500,ultimaCompra:null,diasInactividad:null},
      {id:classifiedClient,cliente:'Cliente clasificado',rut:'12.345.678-5',fecha:'2026-02-03',documentos:2,ventaAtribuida:125,ultimaCompra:'2025-01-15',diasInactividad:384},
      {id:'c'.repeat(64),cliente:'ANA',codigo:'10',fecha:'2024-12-20',documentos:100,ventaAtribuida:10000,ultimaCompra:'2023-07-20',diasInactividad:500}];
  }else if(p.endsWith('/dashboard/analitica')){
    const selected={desde:q.get('desde'),hasta:q.get('hasta')};
    const request={selected,signal:opts.signal};
    analyticsRequests.push(request);
    if(holdAnalytics){
      const alternate=await new Promise(resolve=>{request.release=resolve;});
      if(alternate)return alternate;
    }
    Object.assign(data,{periodo:selected,clientes:{nuevos:selected.desde===period.desde?2:3,recuperados:1},
      clasificacion:{snapshot:'fixture',meses:calendarRows(selected).map(row=>({...row,nuevosCantidad:2,nuevosVenta:300,recuperadosCantidad:1,recuperadosVenta:125})),
        ranking:{nuevos:[{id:3,nombre:'Vendedor sin meta',clientes:2,ventaAtribuida:300,participacion:100}],
          recuperados:[{id:4,nombre:'ZULEMA',clientes:2,ventaAtribuida:900,participacion:null},
            {id:3,nombre:'ANA',clientes:100,ventaAtribuida:10000,participacion:14.8},
            {id:2,nombre:'CLAUDIA',clientes:10,ventaAtribuida:2500,participacion:2.5}]}},
      rankings:{cliente:{top:selected.hasta==='2026-11-30'?[]:[{nombre:'Cliente del equipo',venta:250,participacion:48.08}]},
        producto:{top:selected.hasta==='2026-11-30'?[]:[{codigo:'P-01',nombre:'Producto del equipo',categoria:'Químicos',venta:150,participacion:28.85}]}}});
  }else if(p.endsWith('/dashboard')){
    const selected={desde:q.get('desde'),hasta:q.get('hasta')};
    const mensual=q.get('mensual');
    const request={...selected,mensual,signal:opts.signal};
    dashboardRequests.push(request);
    await new Promise((resolve,reject)=>{releaseReport=resolve;request.reject=reject;});
    if(failReport==='html')return new Response('<br /><b>Warning</b>',{status:500,headers:{'Content-Type':'text/html'}});
    if(failReport){status=500;data={ok:false,error:'Error de reporte simulado.'};}
    else {
      const isNovember=selected.desde==='2026-11-01'&&selected.hasta==='2026-11-30';
      const monthlyRows=calendarRows(selected).map(row=>{
        if(isNovember) return {...values(664698047.750001,551275076),...row};
        if(row.mes===months[0].mes) return {...months[0],...row};
        if(row.mes===months[1].mes) return {...months[1],meta:null,...row};
        if(row.mes==='2026-11'&&selected.desde==='2026-10-01') return {...values(120,320),...row};
        return {...values(100,row.mes.endsWith('-12')?60:200),...row};
      });
      const visible=dashboardVendors.map(vendor=>({...vendor,meses:mensual==='1'
        ? Object.fromEntries(monthlyRows.map(m=>[m.mes,vendor.meses[m.mes]??values(vendor.meta,0)])) : {}}));
      Object.assign(data,{total:{...total,vendedores:3,conMeta:2,noCumplen:1,
        ...(isNovember?{venta:551275076,meta:664698047.750001,cumplimiento:82.94,vendedores:37,conMeta:34,sinMeta:3,cumplen:13,noCumplen:21}:{})},
        meses:monthlyRows,vendedores:visible,periodo:selected,
        empresa:isNovember ? {ventaEmpresa:550967631.750001,ventaEquipoAtribuida:551275076,ventaFisicaEquipo:542937459.625001,
          ventaFisicaFueraEquipo:8030172.125,coberturaFisicaEquipo:98.54,
          codigosFueraEquipo:[{codigo:'01',nombreVendedor:'TEXPRO',venta:7399090.875,estadoAsignacion:'NO_ASIGNADO'},
            {codigo:'298',nombreVendedor:'TEXPRO',venta:411498.125,estadoAsignacion:'NO_ASIGNADO'},
            {codigo:'619',nombreVendedor:'TEXPRO',venta:219583.125,estadoAsignacion:'NO_ASIGNADO'}]} :
          selected.desde==='2026-08-01' ? {ventaEmpresa:150,ventaEquipoAtribuida:200,ventaFisicaEquipo:200,
            ventaFisicaFueraEquipo:-50,coberturaFisicaEquipo:100,codigosFueraEquipo:[{codigo:'999',venta:-50,estadoAsignacion:'SIN_USUARIO_GICOTEX'}]} :
          {ventaEmpresa:selected.desde==='2026-01-20'?900:1040,ventaEquipoAtribuida:520,ventaFisicaEquipo:selected.desde==='2026-01-20'?385:525,
          ventaFisicaFueraEquipo:515,coberturaFisicaEquipo:selected.desde==='2026-01-20'?42.78:50.48,
          codigosFueraEquipo:[{codigo:'90',nombreVendedor:'Externo',venta:500,estadoAsignacion:'NO_ASIGNADO'},
            {codigo:'999',venta:15,estadoAsignacion:'SIN_USUARIO_GICOTEX'}]},
        detalleCumplimiento:{cumplen:[{nombre:team[0].nombre,codigoPrincipal:'10',meta:220.125,venta:370.125,cumplimiento:168}],
          noCumplen:[{nombre:'Vendedor con brecha',codigoPrincipal:'32',meta:100.125,venta:59.75,cumplimiento:60,faltaMeta:40.375}]}});
    }
  }
  else if(p==='/api/jefatura-comercial/vendedores-principales'){
    data.vendedores=team.map((row,i)=>({usuarioId:row.id,nombre:row.nombre,codigoPrincipal:i?'30':'10'}));
  }
  else if(p==='/api/jefatura-comercial/ventas-vendedor'){
    vendorRequests.push(Object.fromEntries(q));
    await new Promise(resolve=>{releaseVendor=resolve;});
    if(failVendor){status=500;data={ok:false,error:'Error de vendedor simulado.'};}
    else Object.assign(data,{resumen:{meta:220,progreso:168},totales:{totalVentasCobrado:370,ventaRealLista:500,pctDescuento:26},
      vendedores:[{codVendedor:'10',nombreVendedor:'Vendedora Químicos',totalVentasCobrado:370,ventaRealLista:500}],
      categorias:[{categoria:'Químicos',total:370,participacion:100}],totalCategorias:370,evolucion:[{mes:1,ventas:370,meta:220}],
      clientesNuevosCalendario:{anioAnterior:2025,anioSeleccionado:2026,codigos:[{codigo:'10',nombre:'Químicos'}]},
      cotizaciones:{total:{cantidad:4},mes:{cantidad:2}},muestras:{mes:{monto:23,folios:1}},guiasPendientes:{monto:35,folios:1}});
  }
  else if(p==='/api/jefatura-comercial/ventas-vendedor/historico-mensual'){
    if(q.get('vendedorId')!=='2'||q.has('mes')||q.has('anio')) throw new Error('Alcance incorrecto del histórico');
    Object.assign(data,{anios:[2024,2025,2026],corte:'2026-12-15',corteHomologo:'2025-12-15',
      meses:['Ene','Feb','Mar','Abr','May','Jun','Jul','Ago','Sep','Oct','Nov','Dic']
        .map((nombre,i)=>({mes:i+1,nombre,2024:0,2025:i===0?10000000:0,2026:i===0?11240000:0})),
      totales:{2024:0,2025:10000000,2026:11240000},variaciones:{'2026_vs_2025':12.4,'2025_vs_2024':null}});
  }
  else if(p.endsWith('/clientes'))Object.assign(data,{clientes:q.get('q')==='Ajeno'?[]:[{CodAux:q.get('q')==='Fuera'?'FUERA':'CARTERA',NomAux:q.get('q')==='Fuera'?'Cartera revocada':'Cliente autorizado'}]});
  else if(p.endsWith('/cliente-info')||p.endsWith('/historial-cliente')){
    if(p.endsWith('/historial-cliente')){
      historyRequests.push(Object.fromEntries(q));
      await new Promise(resolve=>{releaseHistory=resolve;});
    }
    if(q.get('codAux')==='FUERA'){status=403;data={ok:false,error:'Cliente fuera de la cartera supervisada.'};}
    else Object.assign(data,{cliente:{rut:'CARTERA',nombre:'Cliente autorizado',telefono:'5550123',telefono2:'5550444',direccion:'Dirección de prueba',ciudad:'Santiago',email:'test@example.invalid'},
      historial:[{Fecha:'2026-02-09',Anio:2026,Mes:2,CodProd:'P-1',DetProd:'Producto prueba',CodVendedor:'90',TotLinea:20},
        {Fecha:'2025-03-09',Anio:2025,Mes:3,CodProd:'P-2',DetProd:'Producto previo',CodVendedor:'91',TotLinea:40}]});
  }
  return new Response(JSON.stringify(data),{status,headers:{'Content-Type':'application/json'}});
};
JS;
$checks=<<<'JS'
(async()=>{
 let n=0;
 const $=id=>document.getElementById(id);
 const assert=(ok,msg)=>{
   if(!ok)throw Error(msg);
   document.body.dataset.lastUiCheck=msg;
   n++;
 };
 const wait=async pred=>{for(let i=0;i<120;i++){if(pred())return;await new Promise(r=>setTimeout(r,20));}throw Error('Tiempo agotado, comprobaciones '+n);};
 const readWorkbook=async ({blob})=>{
   const buffer=await blob.arrayBuffer(), zip=new DataView(buffer), decoder=new TextDecoder();
   const end=zip.byteLength-22;
   if(zip.getUint32(end,true)!==0x06054b50)throw Error('Excel sin directorio ZIP');
   const directory=zip.getUint32(end+16,true);
   if(zip.getUint32(directory,true)!==0x02014b50)throw Error('Directorio ZIP inválido');
   const files={};
   for(let offset=0;offset<directory;){
     if(zip.getUint32(offset,true)!==0x04034b50||zip.getUint16(offset+8,true)!==0)throw Error('Entrada ZIP inválida');
     const size=zip.getUint32(offset+18,true), nameLength=zip.getUint16(offset+26,true);
     const start=offset+30+nameLength+zip.getUint16(offset+28,true);
     const name=decoder.decode(new Uint8Array(buffer,offset+30,nameLength));
     files[name]=new DOMParser().parseFromString(decoder.decode(new Uint8Array(buffer,start,size)),'application/xml');
     if(files[name].querySelector('parsererror'))throw Error('XML inválido: '+name);
     offset=start+size;
   }
   const rows=[...files['xl/worksheets/sheet1.xml'].getElementsByTagName('row')];
   return {files,rows,sheet:files['xl/workbook.xml'].getElementsByTagName('sheet')[0].getAttribute('name')};
 };
 let result;
 try {
  if(SCENARIO==='admin'){
    await window.cargarSupervisionComercial(async(path,opts)=>{const r=await fetch('/api/admin'+path,opts);return r.json();});
    $('supervisionJefe').value='1';$('supervisionJefe').dispatchEvent(new Event('change'));
    assert($('supervisionEquipo').textContent.includes('Vendedora Químicos')&&$('supervisionEquipo').textContent.includes('10 P'),'Equipo y códigos P/C');
    assert($('supervisionDisponibles').textContent.includes('Jefe B')&&$('supervisionDisponibles').textContent.includes('20 C'),'Asignación anterior visible');
    $('supervisionDisponibles').querySelector('input').click();$('supervisionGuardar').click();
    await wait(()=>$('supervisionMensaje').textContent==='Equipo guardado.');
    assert(confirmed===1&&transfers[0].join(',')==='2,3','Reasignación confirmada y guardada');
    assert($('supervisionResumen').textContent.includes('Vendedores asignados: 2')&&$('supervisionEquipo').textContent.includes('Vendedor sin meta'),'Resumen después de reasignar');
  }else if(SCENARIO==='ventas-vendedor'){
    await window.appSidebarReady;
    await wait(()=>$('vendedorFilter').options.length===3&&!$('vendedorFilter').disabled);
    assert([...$('vendedorFilter').options].map(o=>o.value).join(',')===',2,3','Catálogo de Gerencia sustituido por el equipo de Jefatura');
    assert(!document.querySelector('.welcome-text')&&document.querySelectorAll('h1').length===1,'Vista individual sin encabezado redundante');
    assert($('dashboardVendedor').hidden&&!$('mensajeVendedor').hidden,'Estado vacío antes de elegir vendedor');
    $('vendedorFilter').value='2';
    $('vendedorFilter').dispatchEvent(new Event('change'));
    await wait(()=>vendorRequests.length===1);
    assert($('mainWrapper').getAttribute('aria-busy')==='true'&&$('gerenciaLoadingOverlay').getAttribute('aria-hidden')==='false'
      &&$('btnActualizar').disabled,'Selección abre loader y bloquea actualización duplicada');
    $('btnActualizar').click();
    assert(vendorRequests.length===1&&vendorRequests[0].vendedorId==='2','Request individual acotado al vendedor elegido');
    releaseVendor();
    await wait(()=>$('mainWrapper').getAttribute('aria-busy')==='false');
    assert(!$('dashboardVendedor').hidden&&$('kpiTotalVentas').textContent==='$370'&&$('kpiMeta').textContent==='$220'
      &&$('kpiDescuento').textContent==='26%'&&$('kpiProgresoPct').textContent==='168%','KPIs intactos de la interfaz compartida');
    assert(charts.length===3&&$('categoriasBody').textContent.includes('Químicos')&&$('codigosBody').textContent.includes('10')
      &&$('clientesNuevosBody').rows.length===12,'Evolución, categorías, códigos y calendario individual');
    await wait(()=>!$('historicoMensualTabla').hidden);
    const tablaHistorica=$('historicoMensualTabla');
    const grafico=$('chartEvolucion').closest('.grafico-card').getBoundingClientRect();
    const historico=$('historicoMensualTitulo').closest('.grafico-card').getBoundingClientRect();
    assert(innerWidth>1100
      ? Math.abs(grafico.top-historico.top)<1&&grafico.right<historico.left
        &&grafico.width/(grafico.width+historico.width)>=.58&&grafico.width/(grafico.width+historico.width)<=.62
      : grafico.bottom<historico.top&&Math.abs(grafico.left-historico.left)<1,
      'Tarjetas alineadas en escritorio y apiladas en anchos menores');
    assert(tablaHistorica.tBodies[0].rows.length===12&&tablaHistorica.tHead.rows[0].textContent==='Mes202420252026'
      &&tablaHistorica.tFoot.rows[0].cells[0].textContent==='Total'
      &&tablaHistorica.tBodies[0].rows[0].cells[3].textContent==='$11.240.000'
      &&tablaHistorica.tFoot.rows[0].cells[3].textContent==='$11.240.000'
      &&historico.right<=innerWidth,'Meses y total con importe completo y sin desborde');
    const [porcentaje,sinBase]=$('historicoMensualVariaciones').querySelectorAll('dd');
    assert(porcentaje.textContent.replace(/\s/g,'')==='+12,4%'&&getComputedStyle(sinBase,'::before').content==='"—"'
      &&sinBase.getAttribute('aria-label')==='Sin base de comparación','Variación homóloga y base cero');
    assert($('kpiCotizacionesMesValor').textContent==='2'&&$('kpiMuestrasMesValor').textContent==='$23'
      &&$('kpiGuiasPendientes').getClientRects().length,'Cotizaciones, muestras y guías del vendedor');
    failVendor=true;
    $('btnActualizar').click();
    await wait(()=>vendorRequests.length===2);
    releaseVendor();
    await wait(()=>$('mainWrapper').getAttribute('aria-busy')==='false');
    assert(!$('btnActualizar').disabled&&$('mensajeVendedor').textContent.includes('Error de vendedor simulado.'),'Error individual retira loader y permite reintentar');
  }else if(SCENARIO==='historial'||SCENARIO==='historial-ventas'){
    await window.appSidebarReady;
    await wait(()=>$('fechaDesde').options.length>0);
    const jefatura=SCENARIO==='historial';
    if(jefatura)assert(!document.querySelector('.welcome-bar')&&document.querySelectorAll('h1').length===1,'Historial compartido sin título redundante');
    assert($('btnBuscarHistorial').disabled&&$('btnLimpiarHistorial'),'Filtros de años y acciones del Historial de Ventas');
    const search=async query=>{
      $('inputCliente').value=query;
      $('inputCliente').dispatchEvent(new Event('input'));
      await wait(()=>$('listaClientes').textContent.trim());
    };
    await search('Ajeno');
    assert(!$('listaClientes').querySelector('[data-cod]')&&$('listaClientes').textContent.includes('Sin resultados'),'Cliente ajeno no aparece');
    await search('Cliente');
    await wait(()=>$('listaClientes').querySelector('[data-cod]'));
    assert($('histSpinner').classList.contains('hist--hidden'),'Autocomplete mantiene el loader de historial oculto');
    $('listaClientes').querySelector('[data-cod]').click();
    await wait(()=>$('histResumen').textContent.includes('5550444'));
    assert($('clienteChip').textContent.includes('Cliente autorizado')&&$('histResumen').textContent.includes('Dirección de prueba'),'Chip y ficha corporativa compartidos');
    $('fechaDesde').value='2025';$('fechaHasta').value='2026';
    $('btnBuscarHistorial').click();
    await wait(()=>historyRequests.length===1);
    assert(!$('histSpinner').classList.contains('hist--hidden')&&historyRequests[0].desde==='2025-01-01'
      &&historyRequests[0].hasta==='2026-12-31','Buscar usa años completos y loader del panel');
    releaseHistory();
    await wait(()=>$('histResultados').querySelectorAll('table').length===2);
    const yearly=[...$('histResultados').querySelectorAll('table')];
    assert($('histResumen').textContent.includes('$60')&&$('histResumen').textContent.includes('Productos distintos'),'Ficha muestra monto y productos del período');
    assert(yearly[0].querySelector('tbody').rows[0].cells[3].textContent.includes('20')
      &&yearly[1].querySelector('tbody').rows[0].cells[4].textContent.includes('40')
      &&yearly.every(table=>table.querySelector('thead tr').cells.length>=14&&table.tFoot),'Meses, años y totales agrupados por producto');
    assert($('histResultados').querySelector('.hist-busqueda-tabla'),'Filtro de productos compartido');
    $('btnLimpiarHistorial').click();
    assert($('histResultados').classList.contains('hist--hidden')&&$('btnBuscarHistorial').disabled,'Limpiar restablece búsqueda');
    await search('Fuera');
    await wait(()=>$('listaClientes').querySelector('[data-cod]'));
    $('listaClientes').querySelector('[data-cod]').click();
    await wait(()=>$('histEstadoErrorMsg').textContent.includes('fuera de la cartera'));
    assert(!$('histResultados').textContent&&!$('histResumen').textContent,'403 retira cualquier dato previamente visible');
  }else{
    await window.appSidebarReady;
    const loading = () => $('mainWrapper').getAttribute('aria-busy')==='true'
      && $('jcLoadingOverlay').getAttribute('aria-hidden')==='false'
      && getComputedStyle($('jcLoadingOverlay')).display!=='none';
    const ready = () => $('mainWrapper').getAttribute('aria-busy')==='false'
      && $('jcLoadingOverlay').getAttribute('aria-hidden')==='true'
      && getComputedStyle($('jcLoadingOverlay')).display==='none'
      && [...$('periodForm').elements].every(control=>!control.disabled);
    if(SCENARIO==='dashboard'){
      assert(loading()&&dashboardRequests.length===0&&[...$('periodForm').elements].every(control=>control.disabled),'Loader y filtros bloqueados durante contexto');
      assert(!$('sidebar').contains($('jcLoadingOverlay')),'Loader limitado al contenido principal');
      assert($('exportCompliance').type==='button'&&$('exportCompliance').disabled
        &&$('exportCompliance').getClientRects().length,'Exportar visible y bloqueado antes de recibir datos');
      releaseContext();
    }
    await wait(()=>$('periodForm').elements.desde.value===period.desde);
    assert($('sidebarNav').textContent.includes('Jefatura Comercial'),'Sidebar por permisos efectivos');
    const historialMenu=$('sidebarNav').querySelector('a[title="Historial Cliente"]');
    assert(historialMenu && historialMenu.classList.contains('is-locked')===(SCENARIO!=='historial'),
      'Historial se mantiene visible y se bloquea sin permiso');
    if(SCENARIO==='dashboard'){
      await wait(()=>dashboardRequests.length===1);
      assert(loading()&&[...$('periodForm').elements].every(control=>!control.disabled),'Loader se mantiene y los filtros pueden reemplazar el reporte');
      const leaveDialog=$('jcLeaveDialog');
      const menuLink=[...$('sidebarNav').querySelectorAll('a')].find(link=>link.textContent.includes('Ventas por Vendedor'));
      menuLink.href='file:///src/modulo/jefatura-comercial/ventas-vendedor/index.html?desde=2026-01-15#equipo';
      if(matchMedia('(max-width: 768px)').matches) $('headerMenuBtn').click();
      const sidebarPanel=menuLink.closest('.nav-subitems');
      const sidebarGroup=$('sidebarNav').querySelector(`[aria-controls="${sidebarPanel.id}"]`);
      if(sidebarGroup.getAttribute('aria-expanded')==='false') sidebarGroup.click();
      const ordinaryClicks=[];
      menuLink.addEventListener('click',event=>{ordinaryClicks.push(!event.defaultPrevented);event.preventDefault();});
      menuLink.focus();
      menuLink.click();
      const waitButton=leaveDialog.querySelector('[autofocus]');
      const exitButton=leaveDialog.querySelector('[data-leave-dashboard]');
      assert(leaveDialog.open&&leaveDialog.getAttribute('aria-modal')==='true'&&document.activeElement===waitButton
        && leaveDialog.getAttribute('aria-labelledby')==='jcLeaveTitle','El menú abre una advertencia modal accesible mientras carga el reporte');
      assert(waitButton instanceof HTMLButtonElement&&waitButton.type==='submit'&&exitButton instanceof HTMLButtonElement,'Botones nativos para activación con Enter y Espacio');
      waitButton.dispatchEvent(new KeyboardEvent('keydown',{key:'Tab',shiftKey:true,bubbles:true,cancelable:true}));
      assert(document.activeElement===exitButton,'Shift+Tab vuelve a la última acción del diálogo');
      exitButton.dispatchEvent(new KeyboardEvent('keydown',{key:'Tab',bubbles:true,cancelable:true}));
      assert(document.activeElement===waitButton,'Tab vuelve a la primera acción del diálogo');
      waitButton.click();
      await wait(()=>!leaveDialog.open&&document.activeElement===menuLink);
      assert(!dashboardRequests[0].signal.aborted&&ordinaryClicks.length===0&&dashboardExits.length===0,
        'Seguir esperando conserva la petición y devuelve el foco al menú');
      releaseReport();
      await wait(()=>$('teamTable').querySelector('table'));
      assert(ready(),'Loader se oculta y habilita los filtros');
      await wait(()=>analyticsRequests.length===1);
      const firstTable=$('teamTable').querySelector('table');
      assert($('jcAnalytics').getAttribute('aria-busy')==='true'&&$('clientMetrics').textContent.includes('Calculando clientes')
        &&$('topClients').textContent.includes('Cargando análisis')&&!$('exportCompliance').disabled
        &&document.documentElement.scrollWidth===document.documentElement.clientWidth,'Analítica localizada deja operativa la tabla y no desborda');
      assert(analyticsRequests[0].selected.desde===period.desde&&analyticsRequests[0].selected.hasta===period.hasta,'Las peticiones usan las mismas fechas');
      menuLink.click();
      assert(leaveDialog.open&&!dashboardRequests[0].signal.aborted,'El reporte terminado no elimina el aviso mientras sigue la analítica');
      leaveDialog.requestClose();
      await wait(()=>!leaveDialog.open&&document.activeElement===menuLink);
      assert(!analyticsRequests[0].signal.aborted&&dashboardExits.length===0,'El cierre nativo de Escape equivale a seguir esperando');
      analyticsRequests[0].release();
      holdAnalytics=false;
      await wait(()=>$('jcAnalytics').getAttribute('aria-busy')==='false');
      assert($('teamTable').querySelector('table')===firstTable,'Analítica exitosa conserva el nodo de la tabla principal');
      assert($('clientMetrics').textContent.includes('Clientes nuevos')&&$('clientMetrics').textContent.includes('Clientes recuperados')
        &&$('clientMetrics').querySelector('.kpi-valor').textContent==='2','Indicadores de clasificación del equipo');
      assert($('topClients').textContent.includes('Cliente del equipo')&&$('topProducts').textContent.includes('P-01')
        &&$('topProducts').textContent.includes('Químicos'),'Rankings comerciales con categoría y código');
      menuLink.click();
      assert(ordinaryClicks.join()==='true'&&!leaveDialog.open,'Con todas las tareas terminadas el menú conserva la navegación inmediata');
      const panel=$('classifiedDetail');
      assert(! $('jcClassified').hidden&&classifiedCharts[0].config.data.datasets[0].data[0]===2
        &&classifiedCharts[0].config.options.plugins.tooltip.callbacks.afterLabel({dataIndex:0,datasetIndex:1})==='Venta: $125','Evolución por clientes y venta atribuida en tooltip');
      const drillButton=label=>[...panel.querySelectorAll('[data-level-row]')].find(button=>button.textContent.startsWith(label));
      const drillHeader=key=>panel.querySelector(`[data-classified-sort="${key}"]`);
      const sortDirection=key=>drillHeader(key).closest('th').getAttribute('aria-sort');
      const drillCells=index=>[...panel.querySelectorAll('tbody tr')].map(row=>row.cells[index].textContent.trim());
      const drillOrder=(index,...expected)=>drillCells(index).join('|')===expected.join('|');
      const aligned=()=>[...panel.querySelectorAll('th.num')].every(header=>{
        const label=document.createRange();
        label.selectNode(header.querySelector('button').firstChild);
        const cell=panel.querySelector('tbody tr').cells[header.cellIndex];
        return getComputedStyle(header).textAlign==='right'&&getComputedStyle(cell).textAlign==='right'
          &&Math.abs(label.getBoundingClientRect().right-(cell.getBoundingClientRect().right-parseFloat(getComputedStyle(cell).paddingRight)))<1.5;
      });
      const requestCounts=()=>[dashboardRequests.length,analyticsRequests.length,drillRequests.length].join('/');
      const showClass=kind=>document.querySelector(`[data-classification="${kind}"]`).click();
      showClass('recuperados');
      assert(panel.querySelector('h3').textContent==='Ranking por vendedor'&&!$('classifiedBreadcrumb').textContent
        &&document.querySelector('[data-classification="recuperados"]').getAttribute('aria-pressed')==='true','Selector compacto sin repetir la clasificación en el ranking');
      assert(drillOrder(3,'$10.000','$2.500','$900')&&sortDirection('ventaAtribuida')==='descending','Ranking por venta original descendente');
      assert(aligned()&&panel.querySelector('tbody tr').getBoundingClientRect().height<=(innerWidth<=600?54:42),'Encabezados y cifras alineados en filas compactas');
      const beforeSort=requestCounts();
      drillHeader('ventaAtribuida').click();
      assert(drillOrder(3,'$900','$2.500','$10.000')&&drillOrder(0,3,2,1)&&sortDirection('ventaAtribuida')==='ascending'
        &&drillHeader('ventaAtribuida').textContent.endsWith('↑'),'Montos numéricos, indicador ascendente y posiciones comerciales fijas');
      drillHeader('ventaAtribuida').click();
      assert(drillOrder(3,'$10.000','$2.500','$900')&&sortDirection('ventaAtribuida')==='descending','Segundo clic vuelve a descendente');
      drillHeader('clientes').click();
      drillHeader('clientes').click();
      assert(drillOrder(2,2,10,100),'Conteos de clientes en orden numérico');
      drillHeader('participacion').click();
      assert(drillOrder(4,'14,8 %','2,5 %','—'),'Participación descendente con nulo al final');
      drillHeader('participacion').click();
      assert(drillOrder(4,'2,5 %','14,8 %','—'),'Participación ascendente con nulo al final');
      drillHeader('nombre').click();
      drillHeader('nombre').click();
      assert(drillOrder(1,'ANA›','CLAUDIA›','ZULEMA›')&&document.activeElement===drillHeader('nombre')&&requestCounts()===beforeSort,
        'Orden alfabético conserva foco y no genera solicitudes');
      holdDrill=true;
      drillButton('CLAUDIA').click();
      await wait(()=>drillRequests.length===1);
      assert(panel.getAttribute('aria-busy')==='true'&&ready()
        &&drillRequests[0].params.vendedorId==='2'&&panel.querySelector('table')&&$('classifiedStatus').textContent==='Cargando clientes…',
        'Loader de nivel conserva ranking y Dashboard');
      if(matchMedia('(max-width: 768px)').matches&&!$('sidebar').classList.contains('sidebar--mobile-open')) $('headerMenuBtn').click();
      menuLink.click();
      assert(leaveDialog.open,'Un detalle de clientes activo por sí solo también protege la navegación');
      waitButton.click();
      assert(!drillRequests[0].signal.aborted&&!leaveDialog.open,'Seguir esperando mantiene la consulta de clientes');
      showClass('nuevos');
      releaseDrill();
      await new Promise(resolve=>setTimeout(resolve,20));
      assert(drillRequests[0].signal.aborted&&panel.textContent.includes('Vendedor sin meta'),'Respuesta de detalle obsoleta no pisa selección');
      holdDrill=false;
      showClass('recuperados');
      drillButton('CLAUDIA').click();
      await wait(()=>panel.textContent.includes('384'));
      assert(panel.textContent.includes('Cliente clasificado')&&drillRequests[1].params.clasificacion==='recuperados'
        &&panel.querySelector('.jc-classified-summary').textContent.includes('$2.500'),'Lista de clientes y resumen del vendedor');
      assert(aligned()&&drillOrder(3,'$10.000','$2.500','$125'),'Clientes con cifras alineadas y montos descendentes');
      let before=requestCounts();
      drillHeader('ultimaCompra').click();
      drillHeader('ultimaCompra').click();
      assert(drillOrder(5,'20-07-2023','15-01-2025','—')&&sortDirection('ultimaCompra')==='ascending','Últimas compras cronológicas y vacíos al final');
      drillHeader('documentos').click();
      drillHeader('documentos').click();
      assert(drillOrder(4,2,10,100)&&requestCounts()===before,'Documentos por cliente se ordenan localmente');
      const clientScroller=panel.querySelector('.jc-classified-table');
      assert(document.documentElement.scrollWidth===document.documentElement.clientWidth&&(innerWidth>600||clientScroller.scrollWidth>clientScroller.clientWidth),
        'Tabla ancha desplaza solo su contenedor');
      failDrill=true;
      drillButton('Cliente clasificado').click();
      await wait(()=>$('classifiedStatus').hasAttribute('data-error'));
      assert(panel.querySelector('.jc-classified-table')===clientScroller&&panel.querySelector('h3').textContent==='Clientes'
        &&$('classifiedStatus').textContent==='Error de detalle simulado.'&&ready(),'Un error de documentos mantiene visible el nivel anterior');
      failDrill=false;
      drillButton('Cliente clasificado').click();
      await wait(()=>panel.textContent.includes('Venta original'));
      assert(aligned()&&drillOrder(0,'03-02-2026','22-01-2026','20-12-2024')&&sortDirection('fecha')==='descending'
        &&panel.textContent.includes('$200')&&panel.textContent.includes('$125'),'Documentos por fecha y montos original y atribuido alineados');
      before=requestCounts();
      drillHeader('fecha').click();
      assert(drillOrder(0,'20-12-2024','22-01-2026','03-02-2026')&&requestCounts()===before,'Fechas ordenadas cronológicamente sin solicitudes');
      drillButton('30').click();
      await wait(()=>panel.textContent.includes('Producto clasificado'));
      assert(drillRequests.at(-1).path.endsWith('/F/12/productos')&&$('classifiedBreadcrumb').textContent.includes('Factura 30'),'Productos usan Tipo y NroInt, breadcrumb muestra Folio');
      assert(aligned()&&drillOrder(0,'P-1','P-2','P-10')&&sortDirection('codigo')==='ascending','Productos alineados y orden inicial por código');
      before=requestCounts();
      drillHeader('cantidad').click();
      drillHeader('cantidad').click();
      assert(drillOrder(2,2,10,100),'Cantidades se ordenan como números');
      drillHeader('precioUnitario').click();
      drillHeader('precioUnitario').click();
      assert(drillOrder(3,'$900','$10.000','—')&&requestCounts()===before,'Precio unitario se ordena localmente y mantiene nulos al final');
      const detailCount=drillRequests.length;
      $('classifiedBreadcrumb').querySelector('[data-depth="2"]').click();
      assert(drillOrder(0,'20-12-2024','22-01-2026','03-02-2026')&&sortDirection('fecha')==='ascending','Se conserva el orden de documentos al volver');
      $('classifiedBreadcrumb').querySelector('[data-depth="1"]').click();
      assert(drillOrder(4,2,10,100)&&sortDirection('documentos')==='ascending','Se conserva el orden de clientes al volver');
      $('classifiedBreadcrumb').querySelector('[data-depth="0"]').click();
      assert(sortDirection('nombre')==='ascending'&&drillOrder(1,'ANA›','CLAUDIA›','ZULEMA›')&&drillRequests.length===detailCount,
        'Breadcrumb conserva orden del ranking sin solicitudes adicionales');
      assert(getComputedStyle(document.querySelector('.jc-top-grid')).gridTemplateColumns.split(' ').length===(innerWidth>1024?2:1),
        'Rankings se reorganizan en pantallas pequeñas');
      const toggle=$('showMonthly');
      const exportButton=$('exportCompliance');
      const topScroll=$('teamScrollTop');
      const currentTable=()=>$('teamTable').querySelector('table');
      const sortButton=key=>[...currentTable().tHead.querySelectorAll('button')].find(button=>button.dataset.sort===key);
      const names=()=>[...currentTable().tBodies[0].rows].map(row=>row.cells[0].textContent);
      const metaValues=()=>[...currentTable().tBodies[0].rows].map(row=>row.cells[2].textContent).join('|');
      const numericHeadersAligned=()=>[...currentTable().tHead.querySelectorAll('th.num')].every(header=>{
        const button=header.querySelector('button');
        const label=document.createRange();
        label.selectNode(button.firstChild);
        return getComputedStyle(header).textAlign==='right'
          &&Math.abs(label.getBoundingClientRect().right-button.getBoundingClientRect().right)<1;
      });
      const stickyVendor=()=>{
        const scroller=currentTable().parentElement;
        const vendor=currentTable().tHead.rows[0].cells[0];
        const left=vendor.getBoundingClientRect().left;
        scroller.scrollLeft=90;
        return scroller.scrollLeft>0&&Math.abs(vendor.getBoundingClientRect().left-left)<1
          &&getComputedStyle(vendor).backgroundColor!=='rgba(0, 0, 0, 0)';
      };
      assert(toggle.type==='button'&&!toggle.disabled&&toggle.getClientRects().length&&toggle.textContent==='Ver por meses'
        &&toggle.getAttribute('aria-pressed')==='false'&&toggle.getAttribute('aria-disabled')==='false'
        &&$('monthlyHelp').hidden&&dashboardRequests[0].mensual==='0'&&!exportButton.disabled,'Dos meses parciales permiten desglose y exportación');
      assert([...currentTable().tHead.rows[0].cells].map(cell=>cell.textContent.trim()).join('|')==='Vendedor|Área|Meta|Venta|Cumplimiento'
        &&currentTable().tHead.rows.length===1&&currentTable().tHead.querySelectorAll('button').length===5,'Tabla normal de cinco encabezados ordenables');
      assert([...currentTable().tHead.querySelectorAll('th')].every(th=>th.getAttribute('aria-sort')==='none')
        &&names().join('|')===dashboardVendors.map(vendor=>vendor.nombre).join('|'),'Orden inicial conservado desde el backend');
      assert([...currentTable().tBodies[0].rows].map(row=>row.cells[1].textContent).join('|')==='Productos Químicos|Tratamiento de Agua|Ventas','Etiquetas legibles de área');
      const numberStyles=[...currentTable().tBodies[0].rows[0].querySelectorAll('.num')].map(cell=>{
        const styles=getComputedStyle(cell);
        return [styles.textAlign,styles.fontVariantNumeric,styles.whiteSpace].join('/');
      });
      assert(numericHeadersAligned()&&numberStyles.every(style=>style==='right/tabular-nums/nowrap'),
        'Encabezados y celdas numéricas alineados sin partir montos');
      const tableRegion=currentTable().parentElement;
      assert((tableRegion.scrollWidth>tableRegion.clientWidth)===(innerWidth<=600)
        &&tableRegion.clientWidth===$('teamTable').clientWidth,'Vista normal de ancho completo con scroll solo en móvil');
      assert(topScroll.hidden===(innerWidth>600),'Barra superior visible solo si hay overflow en vista normal');
      if(innerWidth<=600)assert(stickyVendor(),'Vendedor fijo al desplazar tabla normal');
      const footer=currentTable().tFoot;
      sortButton('nombre').click();
      assert(names()[0]==='Ana Venta Cero'&&sortButton('nombre').parentElement.getAttribute('aria-sort')==='ascending'
        &&sortButton('nombre').textContent.includes('↑'),'Primera pulsación ordena el vendedor en ascendente');
      sortButton('nombre').click();
      assert(names().at(-1)==='Ana Venta Cero'&&sortButton('nombre').parentElement.getAttribute('aria-sort')==='descending'
        &&sortButton('nombre').textContent.includes('↓'),'Segunda pulsación ordena en descendente');
      sortButton('area').click();
      assert(names()[0]==='Vendedora Químicos'&&sortButton('nombre').parentElement.getAttribute('aria-sort')==='none','Orden por área y un solo encabezado activo');
      sortButton('meta').click();
      assert(metaValues()==='$0|$220|Sin meta','Meta ascendente mantiene el cero y la meta nula al final');
      sortButton('meta').click();
      assert(metaValues()==='$220|$0|Sin meta','Meta descendente mantiene la meta nula al final');
      assert(currentTable().lastElementChild===footer&&footer.rows[0].cells[0].textContent==='Total equipo'
        &&footer.rows[0].cells[3].textContent==='$520','Ordenamiento conserva el total del equipo al final');
      assert(topScroll.hidden===(innerWidth>600),'Ordenar recalcula la barra superior');
      if(innerWidth>600){
        const section=$('teamTable').closest('section');
        section.style.width='430px';
        window.dispatchEvent(new Event('resize'));
        await wait(()=>!topScroll.hidden);
        assert(topScroll.scrollWidth===tableRegion.scrollWidth,'Al estrechar la tabla se recalcula el ancho del scroll');
        section.style.width='';
        window.dispatchEvent(new Event('resize'));
        await wait(()=>topScroll.hidden);
        assert(topScroll.hidden,'Al recuperar el ancho se oculta la barra auxiliar');
      }

      const exportIdle=()=>!exportButton.disabled&&exportButton.getAttribute('aria-busy')==='false'&&exportButton.textContent==='Exportar a Excel';
      exportButton.click();
      assert(exportButton.disabled&&exportButton.textContent==='Generando...'&&exportButton.getAttribute('aria-busy')==='true'
        &&ready(),'Exportación ocupa solo su botón y mantiene oculto el loader general');
      exportButton.click();
      await wait(()=>downloads.length===1&&exportIdle());
      const normalFile=await readWorkbook(downloads[0]);
      const rowTexts=row=>[...row.getElementsByTagName('t')].map(cell=>cell.textContent);
      const cell=(row,address)=>[...row.getElementsByTagName('c')].find(item=>item.getAttribute('r')===address);
      assert(downloads[0].filename==='Jefatura_Comercial_Cumplimiento_2026-01-15_2026-02-10.xlsx'
        &&normalFile.sheet==='Cumplimiento vendedores'&&rowTexts(normalFile.rows[0]).join('|')==='Vendedor|Área|Meta|Venta|Cumplimiento','XLSX normal tiene nombre, hoja y cinco columnas');
      assert(normalFile.rows.slice(1,-1).map(row=>rowTexts(row)[0]).join('|')===names().join('|')
        &&rowTexts(normalFile.rows.at(-1))[0]==='TOTAL EQUIPO','XLSX sigue el orden visible y deja el total al final');
      assert(cell(normalFile.rows[1],'C2').querySelector('v').textContent==='220'&&cell(normalFile.rows[1],'D2').querySelector('v').textContent==='370'
        &&!cell(normalFile.rows[1],'C2').hasAttribute('t')&&cell(normalFile.rows[1],'E2').getAttribute('s')==='1'
        &&Math.abs(Number(cell(normalFile.rows[1],'E2').querySelector('v').textContent)-370/220)<1e-10,'Meta y venta numéricas, cumplimiento como porcentaje real');
      assert(cell(normalFile.rows[2],'C3').querySelector('v').textContent==='0'&&!cell(normalFile.rows[3],'C4')&&!cell(normalFile.rows[3],'E4')
        &&downloads.length===1&&dashboardRequests.length===1,'Nulos vacíos, cero real y ninguna petición extra ni doble exportación');
      failDownload=true;
      exportButton.click();
      await wait(()=>exportIdle()&&$('jcStatus').hasAttribute('data-error'));
      assert(downloads.length===1&&$('jcStatus').textContent.includes('Falla de archivo simulada.'),'Error Excel restaura el botón y muestra el mensaje');
      failDownload=false;
      const cards=[...$('teamMetrics').querySelectorAll('.kpi-card')];
      assert(cards.length===8&&cards.every(card=>card.querySelector('.kpi-icono svg')&&card.querySelector('.kpi-valor').textContent)
        &&$('teamTable').textContent.includes('Vendedora Químicos'),'Ocho indicadores de equipo con iconos');
      assert(cards.map(card=>card.querySelector('.kpi-label').textContent).join('|')===
        'Venta Mi Equipo|Meta Equipo|Cumplimiento Equipo|Vendedores Supervisados|Con Meta|Sin Meta|Cumplen Meta|No Cumplen Meta','Orden de KPI de Mi Equipo');
      const companyCards=[...$('companyMetrics').querySelectorAll('.kpi-label')].map(node=>node.textContent);
      assert(companyCards.join('|')==='Venta Empresa|Venta Física Equipo|Venta Fuera del Equipo|Cobertura del Equipo','Orden de KPI físicos de Empresa');
      const dialog=$('kpiDetail');
      for(const [kind,label] of [['fuera','Sin usuario GICOTEX'],['cumplen','Vendedora Químicos'],['noCumplen','Falta para meta']]){
        const trigger=document.querySelector(`button[data-kpi-detail="${kind}"]`);
        trigger.focus();
        trigger.click();
        assert(dialog.open&&dialog.getAttribute('aria-labelledby')==='kpiDetailTitle'&&$('kpiDetailTable').textContent.includes(label),'Tabla de '+kind+' accesible');
        if(kind==='fuera') assert($('kpiDetailTable').textContent.includes('Venta Softland')
          && !dialog.textContent.includes('Efecto de atribuciones comerciales')
          && $('kpiDetailOutside').textContent==='$515' && $('kpiDetailTable').querySelector('tfoot td').textContent==='$515',
          'Detalle muestra exclusivamente el total físico externo');
        if(kind==='cumplen'||kind==='noCumplen') {
          const amounts=[...$('kpiDetailTable').querySelectorAll('tbody td')].map(cell=>cell.textContent).filter(value=>value.startsWith('$'));
          assert(amounts.join('|')===(kind==='cumplen'?'$370|$220':'$60|$100|$40'),'CLP entero en venta, meta y falta para meta');
        }
        assert(dialog.getBoundingClientRect().width<=innerWidth&&document.documentElement.scrollWidth<=innerWidth,'Modal contenido en pantalla');
        assert(document.activeElement===dialog.querySelector('button'),'Foco inicial en Cerrar para '+kind);
        if(typeof dialog.requestClose==='function') dialog.requestClose();
        else dialog.querySelector('button').click();
        await wait(()=>!dialog.open&&document.activeElement===trigger);
        assert(!dialog.open&&document.activeElement===trigger,'Cerrar devuelve el foco a '+kind);
      }
      assert(getComputedStyle(cards[0].querySelector('.kpi-label')).textTransform==='uppercase','Estilo de etiqueta KPI');
      const filters=[...$('periodForm').elements];
      const filterBounds=$('periodForm').getBoundingClientRect();
      assert(getComputedStyle($('periodForm')).flexWrap==='wrap'&&filters.every(control=>{
        const box=control.getBoundingClientRect();
        return box.height===40&&box.left>=filterBounds.left&&box.right<=filterBounds.right;
      }),'Filtros envuelven y mantienen altura corporativa');
      const {canvas,config}=charts[0];
      assert(canvas===$('monthlyChart')&&canvas.tagName==='CANVAS'&&canvas.parentElement.clientHeight>=240&&config.type==='line','Canvas de línea con altura legible');
      assert(config.data.labels.every(label=>label.endsWith('· parcial'))&&JSON.stringify(config.data.datasets.map(dataset=>dataset.data))==='[[320,200],[120,null]]','Mes parcial y datos directos sin convertir meta nula');
      assert(config.options.responsive&&!config.options.maintainAspectRatio&&config.options.elements.line.tension===.35
        &&config.options.plugins.legend.position==='bottom'&&config.options.interaction.mode==='index'&&!config.options.interaction.intersect,'Opciones de presentación del gráfico');
      assert(config.options.plugins.tooltip.callbacks.label({dataset:{label:'Venta'},parsed:{y:320}})==='Venta: $320'
        &&config.options.scales.y.ticks.callback(535000000).includes('535'),'Tooltip CLP y eje Y compacto');
      $('periodForm').elements.desde.value='2026-01-20';
      $('periodForm').elements.hasta.value='2026-02-03';
      $('periodForm').requestSubmit();
      await wait(()=>dashboardRequests.length===2);
      assert($('jcClassified').hidden&&!$('classifiedDetail').textContent,'Actualizar limpia el drill-down del período previo');
      assert(loading()&&exportButton.disabled&&dashboardRequests[1].desde==='2026-01-20'&&dashboardRequests[1].hasta==='2026-02-03'
        &&dashboardRequests[1].mensual==='0','Actualizar usa el rango exacto y bloquea exportar mientras carga');
      releaseReport();
      await wait(()=>charts.length===2);
      assert(charts[0].destroyed&&!charts[1].destroyed&&ready(),'Actualizar reemplaza el gráfico anterior y oculta el loader');
      assert($('companyMetrics').querySelector('.kpi-valor').textContent==='$900','Actualizar refresca los indicadores de Empresa');
      await wait(()=>$('clientMetrics').querySelector('.kpi-valor'));
      assert($('clientMetrics').querySelector('.kpi-valor').textContent==='3','El rango actualizado refresca los indicadores de clientes');
      assert(sortDirection('ventaAtribuida')==='descending'&&drillOrder(3,'$10.000','$2.500','$900')&&!$('classifiedBreadcrumb').textContent,
        'El período nuevo restablece el orden inicial y elimina el recorrido previo');
      failReport=true;
      const analyticsBeforeFailure=analyticsRequests.length;
      $('periodForm').requestSubmit();
      await wait(()=>dashboardRequests.length===3);
      releaseReport();
      await wait(()=>$('jcStatus').hasAttribute('data-error'));
      assert(ready()&&$('jcStatus').textContent==='Error de reporte simulado.','Error de reporte oculta el loader y habilita los filtros');
      assert(analyticsRequests.length===analyticsBeforeFailure,'Error principal no inicia la analítica');
      const setRange=(desde,hasta)=>{
        $('periodForm').elements.desde.value=desde;
        $('periodForm').elements.hasta.value=hasta;
        $('periodForm').dispatchEvent(new Event('input'));
      };
      for (const [desde,hasta,allowed] of [
        ['2026-01-01','2027-01-01',false],
        ['2026-11-01','2026-11-30',false],
        ['2026-01-01','2026-06-30',true],
        ['2026-01-02','2026-12-06',true],
        ['2026-01-31','2026-02-28',true],
        ['2026-12-31','2027-01-01',true],
        ['2024-01-31','2024-02-29',true],
        ['2026-03-01','2027-02-15',true],
        ['2026-06-01','2027-05-01',true],
        ['2023-03-01','2024-02-28',true],
        ['2023-03-01','2024-02-29',true],
        ['2026-01-01','2026-12-31',true],
        ['2026-01-01','2026-12-10',true]
      ]) {
        setRange(desde,hasta);
        assert(toggle.disabled===!allowed&&$('monthlyHelp').hidden===allowed,'Valida meses calendario '+desde+' a '+hasta);
        if(!allowed) {
          toggle.click();
          if(hasta==='2027-01-01'&&desde==='2026-01-01') {
            $('periodForm').requestSubmit();
            assert($('periodForm').elements.hasta.max==='2026-12-31'&&$('jcStatus').textContent==='El período seleccionado no puede superar un año.'
              &&exportButton.disabled,'El límite anual valida el campo, detiene solicitudes y deshabilita exportar');
          }
        }
      }
      const buttonRect=toggle.getBoundingClientRect();
      assert(buttonRect.width>0&&buttonRect.left>=0&&buttonRect.right<=document.documentElement.clientWidth&&getComputedStyle(toggle).visibility==='visible',
        'Ver por meses permanece visible dentro de la pantalla en el rango parcial');
      assert(dashboardRequests.length===3,'Los rangos inválidos nunca solicitan meses');
      toggle.click();
      await wait(()=>dashboardRequests.length===4);
      assert(loading()&&toggle.disabled&&toggle.getAttribute('aria-busy')==='true'&&toggle.textContent==='Cargando...'
        &&dashboardRequests[3].mensual==='1'&&dashboardRequests[3].hasta==='2026-12-10','Activar meses inicia una solicitud sobre el rango anual parcial seleccionado');
      toggle.click();
      assert(dashboardRequests.length===4,'El botón ocupado impide una segunda petición');
      releaseReport();
      await wait(()=>ready()&&toggle.getAttribute('aria-busy')==='false');
      assert(toggle.textContent==='Ver por meses'&&toggle.getAttribute('aria-pressed')==='false'
        &&currentTable().tHead.rows.length===1&&$('jcStatus').hasAttribute('data-error'),'Error activando restaura tabla normal y botón');
      failReport=false;
      toggle.click();
      await wait(()=>dashboardRequests.length===5);
      releaseReport();
      await wait(()=>ready()&&currentTable().tHead.rows.length===2);
      assert(toggle.textContent==='Ocultar meses'&&!toggle.disabled&&toggle.getAttribute('aria-pressed')==='true'
        &&toggle.getAttribute('aria-busy')==='false','Éxito habilita Ocultar meses');
      assert(charts.at(-1).config.type==='line'&&charts.at(-1).config.data.labels.length===12,'Rango anual dibuja una línea con doce puntos mensuales');
      const groups=[...currentTable().tHead.querySelectorAll('th[scope="colgroup"]')];
      assert(groups.length===13&&groups[0].textContent==='Período'&&groups[1].textContent==='ene 2026'
        &&groups.at(-1).textContent==='dic 2026 · parcial'
        &&groups.every(group=>group.colSpan===3&&!group.querySelector('button')),'Agrupadores del período y meses parciales');
      assert(currentTable().tHead.rows[1].cells.length===39&&numericHeadersAligned(),'Encabezados numéricos alineados también en cada mes');
      assert(currentTable().tFoot.rows[0].cells.length===41
        &&currentTable().tFoot.rows[0].cells[6].textContent==='$320'
        &&currentTable().tFoot.rows[0].cells[8].textContent===''&&currentTable().tFoot.rows[0].cells[9].textContent==='$200'
        &&currentTable().tBodies[0].rows[2].cells[8].textContent==='','Totales al final y metas mensuales nulas en blanco');
      assert([...currentTable().tFoot.rows[0].cells].slice(-3).map(c=>c.textContent).join('|')==='$100|$60|60 %',
        'Diciembre parcial muestra meta completa, venta parcial y su cumplimiento');
      let scrollEvents=0;
      const monthlyViewport=currentTable().parentElement;
      topScroll.addEventListener('scroll',()=>scrollEvents++);
      monthlyViewport.addEventListener('scroll',()=>scrollEvents++);
      assert(!topScroll.hidden&&topScroll.scrollWidth===monthlyViewport.scrollWidth
        &&document.documentElement.scrollWidth===document.documentElement.clientWidth,'Vista de doce meses tiene scroll superior interno con ancho real');
      topScroll.scrollLeft=180;
      topScroll.dispatchEvent(new Event('scroll'));
      await wait(()=>monthlyViewport.scrollLeft===180);
      assert(monthlyViewport.scrollLeft===180,'Scroll superior mueve la tabla');
      monthlyViewport.scrollLeft=260;
      monthlyViewport.dispatchEvent(new Event('scroll'));
      await wait(()=>topScroll.scrollLeft===260);
      await new Promise(resolve=>setTimeout(resolve,60));
      assert(topScroll.scrollLeft===260&&scrollEvents<12,'Scroll inferior actualiza la barra superior sin bucle');
      monthlyViewport.scrollLeft=0;
      assert(stickyVendor(),'Desglose mantiene Vendedor fijo con fondo sólido');
      sortButton('venta:2026-02').click();
      assert(names().at(-1)==='Vendedora Químicos','Venta mensual ordenable en ascendente');
      sortButton('venta:2026-02').click();
      assert(names()[0]==='Vendedora Químicos'&&sortButton('venta:2026-02').parentElement.getAttribute('aria-sort')==='descending','Venta mensual ordenable en descendente');
      assert(!topScroll.hidden&&topScroll.scrollWidth===monthlyViewport.scrollWidth,'Ordenar mantiene el ancho sincronizado en el desglose');
      exportButton.click();
      await wait(()=>downloads.length===2&&exportIdle());
      const monthlyFile=await readWorkbook(downloads[1]);
      const headers=rowTexts(monthlyFile.rows[0]);
      const exportedTotal=monthlyFile.rows.at(-1);
      assert(downloads[1].filename==='Jefatura_Comercial_Cumplimiento_Mensual_2026-01-01_2026-12-10.xlsx'
        &&monthlyFile.sheet==='Cumplimiento vendedores'&&headers.length===41&&headers[2]==='Meta período'
        &&headers[5]==='Meta ene 2026'&&headers.at(-1)==='Cumplimiento dic 2026 (parcial)','XLSX mensual exporta el período y las 36 columnas de los meses');
      assert(monthlyFile.rows.slice(1,-1).map(row=>rowTexts(row)[0]).join('|')===names().join('|')
        &&rowTexts(exportedTotal)[0]==='TOTAL EQUIPO'&&cell(exportedTotal,'G5').querySelector('v').textContent==='320'
        &&!cell(exportedTotal,'I5')&&Number(cell(exportedTotal,'AO5').querySelector('v').textContent)===0.6
        &&dashboardRequests.length===5,'Excel conserva orden, totales del backend y nulos sin consultar nuevamente');
      failReport=true;
      toggle.click();
      await wait(()=>dashboardRequests.length===6);
      assert(loading()&&toggle.disabled&&toggle.getAttribute('aria-busy')==='true'&&toggle.textContent==='Cargando...'
        &&dashboardRequests[5].mensual==='0','Ocultar meses solicita el reporte sin desglose');
      releaseReport();
      await wait(()=>ready()&&toggle.getAttribute('aria-busy')==='false');
      assert(toggle.textContent==='Ocultar meses'&&toggle.getAttribute('aria-pressed')==='true'
        &&currentTable().tHead.rows.length===2&&$('jcStatus').hasAttribute('data-error'),'Error ocultando conserva tabla mensual y botón');
      failReport=false;
      toggle.click();
      await wait(()=>dashboardRequests.length===7);
      releaseReport();
      await wait(()=>ready()&&currentTable().tHead.rows.length===1);
      assert(currentTable().tHead.rows[0].cells.length===5&&toggle.textContent==='Ver por meses'
        &&toggle.getAttribute('aria-pressed')==='false'&&topScroll.hidden===(innerWidth>600),'Ocultar meses restaura cinco columnas, botón y scroll');
      toggle.click();
      await wait(()=>dashboardRequests.length===8);
      releaseReport();
      await wait(()=>ready()&&currentTable().tHead.rows.length===2);
      setRange('2026-11-01','2026-11-30');
      assert(toggle.disabled&&toggle.getAttribute('aria-pressed')==='false'&&currentTable().tHead.rows.length===1,
        'Una edición de fechas inválida quita inmediatamente las columnas mensuales');
      $('periodForm').requestSubmit();
      await wait(()=>dashboardRequests.length===9);
      assert(dashboardRequests[8].mensual==='0'&&dashboardRequests[8].hasta==='2026-11-30','Aplicar el período inválido para meses solicita mensual=0');
      releaseReport();
      await wait(()=>ready());
      assert(toggle.disabled&&toggle.textContent==='Ver por meses'&&currentTable().tHead.rows[0].cells.length===5,'Se conserva el resumen tras aplicar el nuevo período');
      await wait(()=>$('jcAnalytics').getAttribute('aria-busy')==='false');
      assert($('topClients').textContent==='Sin datos en el período.'&&$('topProducts').textContent==='Sin datos en el período.',
        'Rankings vacíos se actualizan con el nuevo período');

      const updatePeriod=async (desde,hasta) => {
        const next=dashboardRequests.length+1;
        setRange(desde,hasta);
        $('periodForm').requestSubmit();
        await wait(()=>dashboardRequests.length===next);
        releaseReport();
        await wait(ready);
      };
      await updatePeriod('2026-11-01','2026-11-30');
      assert(charts.at(-1).config.type==='bar'&&charts.at(-1).config.data.labels.length===1
        &&charts.at(-1).config.data.datasets.map(series=>series.data[0]).join('|')==='551275076|664698047.750001',
        'Noviembre compara venta y meta con dos barras');
      await wait(()=>$('jcAnalytics').getAttribute('aria-busy')==='false');
      assert(classifiedCharts.at(-1).config.type==='bar'&&classifiedCharts.at(-1).config.data.labels.length===1
        &&toggle.disabled&&$('monthlyHelp').textContent.includes('2 o más meses'),'Un mes compara ambas series de clientes en barras y deshabilita el desglose');
      assert([...$('companyMetrics').querySelectorAll('.kpi-valor')].map(node=>node.textContent).join('|')===
        '$550.967.632|$542.937.460|$8.030.172|98,5 %','Noviembre redondea montos físicos sin residuos decimales');
      assert([...$('teamMetrics').querySelectorAll('.kpi-valor')].map(node=>node.textContent).join('|')===
        '$551.275.076|$664.698.048|82,9 %|37|34|3|13|21','Noviembre muestra las métricas comerciales en Mi Equipo');
      assert([...document.querySelectorAll('#companyMetrics .kpi-card, #teamMetrics .kpi-card')].every(card=>{
        const node=card.querySelector('.kpi-valor'), range=document.createRange();
        range.selectNodeContents(node);
        const text=range.getBoundingClientRect(), box=card.getBoundingClientRect(), icon=card.querySelector('.kpi-icono').getBoundingClientRect();
        return getComputedStyle(node).whiteSpace==='nowrap'&&range.getClientRects().length===1
          &&text.left>=box.left&&text.right<=box.right&&text.top>=box.top&&text.bottom<=box.bottom
          &&(text.left>=icon.right||text.top>=icon.bottom);
      })&&document.documentElement.scrollWidth<=innerWidth,'Valores de noviembre en una línea, dentro de su tarjeta y sin superponerse con el icono');
      const outsideTrigger=document.querySelector('button[data-kpi-detail="fuera"]');
      assert(outsideTrigger.title.includes('Venta física')&&$('teamMetrics').textContent.includes('Venta reconocida comercialmente')
        &&$('companyMetrics').textContent.includes('Venta física registrada en Softland'),'Ayudas explican el origen de cada KPI');
      outsideTrigger.click();
      const amounts=[...$('kpiDetailTable').querySelectorAll('tbody tr td:nth-child(3)')].map(cell=>Number(cell.textContent.replace(/[^0-9]/g,'')));
      assert(amounts.reduce((sum,amount)=>sum+amount,0)===8030172 && $('kpiDetailSummary').textContent==='3 códigos · 01-11-2026 a 30-11-2026'
        && $('kpiDetailOutside').textContent===outsideTrigger.querySelector('.kpi-valor').textContent
        && $('kpiDetailTable').querySelector('tfoot td').textContent==='$8.030.172','Tarjeta, modal, total de la tabla y suma de sus tres códigos coinciden');
      dialog.querySelector('button').click();
      await updatePeriod('2026-10-01','2026-11-30');
      await wait(()=>$('jcAnalytics').getAttribute('aria-busy')==='false');
      assert(!toggle.disabled&&charts.at(-1).config.type==='line'&&classifiedCharts.at(-1).config.type==='line'
        &&charts.at(-1).config.data.labels.length===2&&classifiedCharts.at(-1).config.data.labels.length===2,
        'Octubre y noviembre tienen dos puntos en ambas líneas y permiten desglose');
      const pendingMonths=dashboardRequests.length+1;
      toggle.click();
      await wait(()=>dashboardRequests.length===pendingMonths);
      releaseReport();
      await wait(()=>ready()&&monthlyEnabledForTest());
      function monthlyEnabledForTest(){return toggle.getAttribute('aria-pressed')==='true';}
      const downloadCount=downloads.length;
      exportButton.click();
      await wait(()=>downloads.length===downloadCount+1&&exportIdle());
      const twoMonths=await readWorkbook(downloads.at(-1));
      const labels=rowTexts(twoMonths.rows[0]);
      const totalRow=twoMonths.rows.at(-1);
      assert(labels.length===11&&labels[5]==='Meta oct 2026'&&labels[8]==='Meta nov 2026'
        && downloads.at(-1).filename==='Jefatura_Comercial_Cumplimiento_Mensual_2026-10-01_2026-11-30.xlsx',
        'Excel de dos meses incluye los dos grupos y su rango exacto');
      assert(['G5','J5'].reduce((sum,address)=>sum+Number(cell(totalRow,address).querySelector('v').textContent),0)
        ===Number(cell(totalRow,'D5').querySelector('v').textContent),'Las ventas de ambos meses suman el acumulado del Excel');
      await updatePeriod('2026-10-01','2026-12-10');
      await wait(()=>$('jcAnalytics').getAttribute('aria-busy')==='false');
      assert(charts.at(-1).config.data.labels.length===3&&charts.at(-1).config.data.labels.at(-1).endsWith('· parcial')
        &&classifiedCharts.at(-1).config.data.labels.at(-1).endsWith('· parcial'),'Ambos gráficos conservan diciembre parcial en el rango octubre-diciembre');
      await updatePeriod('2026-08-01','2026-08-31');
      const creditsTrigger=document.querySelector('button[data-kpi-detail="fuera"]');
      creditsTrigger.click();
      const creditValue=creditsTrigger.querySelector('.kpi-valor').textContent;
      const creditDetail=$('kpiDetailTable').querySelector('tbody tr td:nth-child(3)').textContent;
      assert(creditValue==='Sin venta neta'&&$('kpiDetailOutside').textContent===creditValue
        && !$('kpiDetailCreditNote').hidden && creditDetail.replace(/[^0-9-]/g,'')==='-50',
        'Un neto externo acreedor mantiene el detalle sin venta negativa '+JSON.stringify([creditValue,$('kpiDetailOutside').textContent,creditDetail]));
      dialog.querySelector('button').click();
      holdAnalytics=true;
      await updatePeriod('2026-01-15','2026-02-10');
      const stale=analyticsRequests.at(-1);
      await updatePeriod('2026-02-01','2026-03-01');
      const latest=analyticsRequests.at(-1);
      assert(stale.signal.aborted&&latest.selected.desde==='2026-02-01'&&latest!==stale,'Cambiar rango cancela y reemplaza la analítica anterior');
      const steadyTable=currentTable(), steadyChart=charts.at(-1);
      latest.release();
      await wait(()=>$('clientMetrics').querySelector('.kpi-valor'));
      stale.release();
      await new Promise(resolve=>setTimeout(resolve,20));
      assert($('clientMetrics').querySelector('.kpi-valor').textContent==='3'&&currentTable()===steadyTable
        &&charts.at(-1)===steadyChart,'Respuesta obsoleta no sobreescribe el rango nuevo');
      await updatePeriod('2026-02-01','2026-03-01');
      const errorTable=currentTable();
      analyticsRequests.at(-1).release(new Response('<br /><b>Fatal error</b>',{status:500,headers:{'Content-Type':'text/html'}}));
      await wait(()=>$('topClients').querySelector('[data-error]'));
      assert(ready()&&currentTable()===errorTable&&$('jcAnalytics').getAttribute('aria-busy')==='false'
        &&$('clientMetrics').textContent.includes('respuesta inválida')&&!$('jcAnalytics').textContent.includes('<b>')
        &&!$('jcAnalytics').textContent.includes('Unexpected token'),'HTML de analítica conserva la etapa principal y muestra solo error controlado');
      assert(!document.querySelector('#jcAnalytics').getAttribute('aria-busy').includes('true')&&!exportButton.disabled,
        'La analítica fallida permite reintentar o exportar');
      holdAnalytics=false;
      await updatePeriod('2026-02-01','2026-03-01');
      await wait(()=>$('topClients').querySelector('table'));
      assert(!$('topClients').querySelector('[data-error]'),'Actualizar vuelve a solicitar y recupera la analítica');
      const countBeforeHtml=analyticsRequests.length;
      failReport='html';
      await updatePeriod('2026-02-03','2026-03-04');
      assert(analyticsRequests.length===countBeforeHtml&&$('jcStatus').textContent.includes('respuesta inválida')
        &&!$('jcStatus').textContent.includes('<b>'),'HTML en etapa principal se controla y no ejecuta etapa secundaria');

      const request=()=>window.TexproJefaturaApi.request('/test-response');
      const respond=(body,status=200,type='application/json')=>apiSmokeResponses.push(new Response(body,{status,headers:{'Content-Type':type}}));
      respond('{"ok":true,"valor":1}');
      assert((await request()).valor===1,'Helper acepta JSON válido 200');
      for(const code of [400,403,500]){
        respond('{"ok":false,"error":"Error controlado"}',code);
        const error=await request().catch(reason=>reason);
        assert(error.status===code&&error.message==='Error controlado','Helper conserva error JSON '+code);
      }
      for(const [body,type] of [['<html>error</html>','text/html'],['<br /><b>Warning</b>','application/json'],['','application/json'],['{','application/json']]){
        respond(body,500,type);
        const error=await request().catch(reason=>reason);
        assert(error.status===500&&error.message.includes('respuesta inválida')&&!error.message.includes('Unexpected token'),
          'Helper descarta HTML, cuerpo vacío y JSON defectuoso');
      }
      const previousSession=window.TexproSession;
      let unauthorized=0;
      window.TexproSession={handleUnauthorized(){unauthorized++;return 'sesión expirada';}};
      respond('<html>sesión</html>',401,'text/html');
      assert(await request()==='sesión expirada'&&unauthorized===1,'401 utiliza TexproSession antes de interpretar el cuerpo');
      window.TexproSession=previousSession;

      failReport=false;
      holdAnalytics=true;
      await updatePeriod('2026-01-01','2026-12-10');
      const holdingAnalytics=analyticsRequests.at(-1);
      toggle.click();
      const holdingMain=dashboardRequests.at(-1);
      assert(loading()&&!holdingAnalytics.signal.aborted,'Una carga mensual puede coexistir con analítica del mismo rango');
      $('periodForm').requestSubmit();
      const replacement=dashboardRequests.at(-1);
      assert(replacement!==holdingMain&&holdingMain.signal.aborted&&holdingAnalytics.signal.aborted&&!leaveDialog.open,
        'Actualizar reemplaza el reporte y la analítica anteriores sin advertencia de salida');
      holdingMain.reject(new DOMException('Filtro actualizado','AbortError'));
      releaseReport();
      await wait(()=>ready()&&analyticsRequests.at(-1)!==holdingAnalytics);
      const pendingAnalytics=analyticsRequests.at(-1);
      toggle.click();
      const pendingMain=dashboardRequests.at(-1);
      const originalTarget=menuLink.href;
      menuLink.dispatchEvent(new MouseEvent('click',{bubbles:true,cancelable:true,ctrlKey:true}));
      assert(!leaveDialog.open&&ordinaryClicks.at(-1)===true,'Un clic modificado conserva la navegación del navegador');
      menuLink.click();
      assert(leaveDialog.open&&!pendingMain.signal.aborted&&!pendingAnalytics.signal.aborted,'El aviso conserva ambas cargas hasta confirmar');
      menuLink.href='file:///src/modulo/otro/index.html';
      exitButton.click();
      assert(!leaveDialog.open&&dashboardExits[0]===originalTarget&&dashboardExits.length===1
        &&pendingMain.signal.aborted&&pendingAnalytics.signal.aborted,'Salir cancela las dos cargas y usa el destino original');
      const view=()=>[$('companyMetrics').innerHTML,currentTable(),charts.at(-1),$('jcStatus').textContent,
        $('jcAnalytics').innerHTML,$('mainWrapper').getAttribute('aria-busy'),leaveDialog.open];
      const duringExit=view();
      pendingMain.reject(new DOMException('Aborto voluntario','AbortError'));
      pendingAnalytics.release(new Response(JSON.stringify({ok:true,periodo:pendingAnalytics.selected}),{status:200,headers:{'Content-Type':'application/json'}}));
      holdingAnalytics.release();
      await new Promise(resolve=>setTimeout(resolve,20));
      assert(view().every((value,index)=>value===duringExit[index])&&!$('jcStatus').hasAttribute('data-error')
        && !unexpectedErrors.length,'AbortError y respuesta tardía al salir dejan intactos DOM y consola');
    }
  }
  assert(document.documentElement.scrollWidth===document.documentElement.clientWidth,'Sin desborde horizontal de página');
  result='OK '+n;
 }catch(e){result='ERROR '+e.message;}
 const out=document.createElement('output');out.id='result';out.textContent=result;document.body.append(out);
})();
JS;

$css=file_get_contents($root.'/src/assets/styles/tokens.css').file_get_contents($root.'/src/modulo/ventas/dashboard/dashboard.css').file_get_contents($root.'/src/modulo/jefatura-comercial/jefatura.css');
$total=0;
foreach (['dashboard','ventas-vendedor','historial','historial-ventas','admin'] as $scenario) {
    if ($scenario==='admin') {
        $admin=file_get_contents($root.'/src/modulo/admin/admin/index.html');
        preg_match('~<section class="admin-panel" data-panel="supervision" hidden>.*?</section>~s',$admin,$panel);
        if(!$panel)throw new RuntimeException('Panel Supervisión ausente.');
        $html='<!doctype html><html><head><meta charset="utf-8"></head><body><main>'.str_replace(' hidden>','>',$panel[0]).'</main></body></html>';
        $app=file_get_contents($root.'/src/modulo/admin/admin/supervision.js');
        $styles=$css.file_get_contents($root.'/src/modulo/admin/admin/admin.css');
    } else {
        $html=file_get_contents($scenario==='historial-ventas'
            ? $root.'/src/modulo/ventas/historial-cliente/index.html'
            : $root.'/src/modulo/jefatura-comercial/'.$scenario.'/index.html');
        $sidebar=file_get_contents($root.'/src/assets/js/app-sidebar.js').';'
            .file_get_contents($root.'/src/modulo/jefatura-comercial/api.js').';';
        if ($scenario==='dashboard') {
            // Registra el destino sin abandonar el fixture antes de comprobar las respuestas tardías.
            $sidebar.='const guard=window.TexproJefaturaApi.guardSidebarNavigation;window.TexproJefaturaApi.guardSidebarNavigation=(tasks,dialog)=>guard(tasks,dialog,href=>dashboardExits.push(href));';
        }
        $app=$sidebar.file_get_contents($root.'/src/modulo/jefatura-comercial/clientes-clasificados.js').';'
            .file_get_contents($root.'/src/assets/js/xlsx-archive.js').';'
            .file_get_contents($root.'/src/modulo/jefatura-comercial/jefatura.js');
        $styles=$css;
        if ($scenario==='ventas-vendedor') {
            $gerencia=$root.'/src/modulo/gerencia/comercial/';
            $app=$sidebar.file_get_contents($gerencia.'guias-pendientes.js').';'
                .file_get_contents($gerencia.'ventas-vendedor/ventas-vendedor.js');
            $styles=file_get_contents($root.'/src/assets/styles/tokens.css').file_get_contents($root.'/src/modulo/ventas/dashboard/dashboard.css')
                .file_get_contents($gerencia.'guias-pendientes.css').file_get_contents($gerencia.'ventas-vendedor/ventas-vendedor.css')
                .file_get_contents($root.'/src/modulo/jefatura-comercial/jefatura.css');
        } elseif ($scenario==='historial'||$scenario==='historial-ventas') {
            $hist=$root.'/src/modulo/ventas/historial-cliente/';
            $app=$sidebar.file_get_contents($hist.'historial.js');
            $styles=file_get_contents($root.'/src/assets/styles/tokens.css').file_get_contents($root.'/src/modulo/ventas/dashboard/dashboard.css')
                .file_get_contents($hist.'historial.css');
        }
    }
    $html=preg_replace('~<script\b[^>]*>.*?</script>|<link\b[^>]*>~s','',$html);
    $inline='<style>'.$styles.'</style><script>const SCENARIO='.json_encode($scenario).';'.$mock.'</script><script>'.$app.'</script><script>'.$checks.'</script>';
    $path=$dir.'/'.$scenario.'.html';
    file_put_contents($path,str_replace('</body>',$inline.'</body>',$html));
    foreach ([1440,900,500] as $width) {
        $process=proc_open([$chrome,'--headless','--disable-gpu','--disable-background-networking','--no-first-run','--window-size='.$width.',900',
            '--virtual-time-budget=25000','--dump-dom','--user-data-dir='.$dir.'/profile-'.$scenario.'-'.$width,'file:///'.str_replace('\\','/',$path)],
            [0=>['pipe','r'],1=>['pipe','w'],2=>['file',$dir.'/browser.log','a']],$pipes);
        if (!is_resource($process)) throw new RuntimeException('No se pudo iniciar el navegador.');
        fclose($pipes[0]);$dom=stream_get_contents($pipes[1]);fclose($pipes[1]);proc_close($process);
        if(!preg_match('~<output id="result">OK (\d+)</output>~',$dom,$match)) {
            file_put_contents($dir.'/dom-'.$scenario.'-'.$width.'.html',$dom);
            preg_match('~<output id="result">([^<]+)</output>~',$dom,$failure);
            preg_match('~data-last-ui-check="([^"]+)"~',$dom,$last);
            throw new RuntimeException("$scenario a $width px: ".($failure[1]??('Sin resultado después de '.($last[1]??'iniciar'))).". Logs: $dir");
        }
        echo "$scenario a $width px: {$match[1]} verificaciones.\n";
        $total+=(int)$match[1];
    }
}
echo "OK $total verificaciones UI.\n";
