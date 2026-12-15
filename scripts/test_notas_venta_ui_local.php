<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$chrome = 'C:/Program Files/Google/Chrome/Application/chrome.exe';
$dir = sys_get_temp_dir().'/notas-venta-ui-'.bin2hex(random_bytes(6));
mkdir($dir);
$styles = '';
foreach (['/src/assets/styles/tokens.css','/src/modulo/ventas/dashboard/dashboard.css',
    '/src/modulo/ventas/cotizaciones/cotizaciones.css','/src/modulo/ventas/notas-venta/notas-venta.css'] as $file) {
    $styles .= file_get_contents($root.$file);
}
$syntaxFiles = ['src/modulo/ventas/dashboard/dashboard.js','src/modulo/ventas/cotizaciones/cotizaciones.js',
    'src/modulo/ventas/historial-cliente/historial.js','src/assets/js/concurso-detalle-modal.js'];
$syntax = array_map(static fn(string $path): string => file_get_contents($root.'/'.$path), $syntaxFiles);
$app = file_get_contents($root.'/src/modulo/ventas/notas-venta/notas-venta.js');
$sidebar = file_get_contents($root.'/src/assets/js/app-sidebar.js');
$guard = str_replace('location.assign(href);','window.testDestination = href;',
    file_get_contents($root.'/src/modulo/ventas/ventas-request-guard.js'));
$markup = file_get_contents($root.'/src/modulo/ventas/notas-venta/index.html');
$markup = preg_replace('~<script\b[^>]*>.*?</script>|<link\b[^>]*>~s','',$markup);
$mock = <<<'JS'
const $=id=>document.getElementById(id);
const pending=[];
const number=308698;
const note={NVNumero:number,fecha:'2026-12-10',CodAux:'89996200',cliente:'ENVASES DEL PACIFICO S.A.',VenCod:'09',
  vendedor:'Vendedor Químicos',estado:'P',neto:373800.000001,total:444821.999999,
  CotNum:7,NumOC:'OC9',fechaEntrega:'2026-12-22',CodBode:'B1',nvNetoExento:0,nvNetoAfecto:373800};
const responses={
  '/api/notas-venta':{ok:true,total:21,limit:20,page:1,notas:[note,{...note,NVNumero:308699,neto:0,total:0,estado:'A'}]},
  '/api/notas-venta/filtros':{ok:true,vendedores:[{codigo:'09',nombre:'Vendedor Químicos'}],estados:{A:'Aprobada',C:'Concluida',N:'Nula',P:'Pendiente'}},
  '/api/notas-venta/resumen':{ok:true,cantidadPeriodo:21,netoPeriodo:373800.000001,cantidad:201},
  '/api/notas-venta/clientes':{ok:true,clientes:[{codigo:'89996200',nombre:'ENVASES DEL PACIFICO S.A.'}]},
  ['/api/notas-venta/detalle/'+number]:{ok:true,nota:note,guias:[{folio:123456},{folio:123480}],facturas:[{folio:382105},{folio:382106}],detalle:[
    {nvLinea:1,CodProd:'PQ03090020',producto:'WILL (ENV. 20 KGS)',CodUMed:'KG',nvCant:60,nvPrecio:7789,
      nvSubTotal:467340,nvTotDesc:93540,nvTotLinea:373800},
    {nvLinea:2,producto:'Producto del catálogo',nvCant:23.9995999999999,nvTotLinea:2.91e-11},
    {nvLinea:3,producto:'Cantidad decimal',nvCant:1.125,nvTotLinea:-1.16e-10}]}
};
const menus=Array.from({length:18},(_,i)=>({id:i+1,codigo:'fixture_'+i,grupo:'Prueba '+i,nombre:'Módulo '+i,
  url:'/src/modulo/demo'+i+'/index.html'}));
const supervised=document.body.hasAttribute('data-notas-venta-jefatura');
const jefaturaMenu={id:20,codigo:'jefatura_comercial_notas_venta',grupo:'Jefatura Comercial',nombre:'Notas de Ventas',
  url:'/src/modulo/jefatura-comercial/notas-venta/index.php'};
let sidebarUser={nombre:'Jefatura',perfiles:[{codigo:'jefe_comercial'}],menus:[jefaturaMenu]};
sessionStorage.setItem('texpro_sidebar_scroll','72');
localStorage.setItem('token','fixture-notas');
window.fetch=(url,{signal}={})=>new Promise((resolve,reject)=>{
  const parsed=new URL(url,'https://fixture.local');
  if (parsed.pathname==='/api/auth/me') {
    resolve(new Response(JSON.stringify(supervised
      ? {ok:true,user:sidebarUser,allMenus:[...menus,jefaturaMenu]}
      : {ok:true,user:{nombre:'Ventas',menus},allMenus:menus})));
    return;
  }
  const path=parsed.pathname.replace('/api/jefatura-comercial/notas-venta','/api/notas-venta');
  if (!path.startsWith('/api/notas-venta')) {
    resolve(new Response(JSON.stringify({ok:true})));
    return;
  }
  pending.push({parsed,signal,reject,resolve:(data=responses[path])=>resolve(new Response(JSON.stringify(data)))});
});
const link=document.createElement('a');
link.textContent='Otro módulo';
link.href='file:///src/modulo/demo/index.html?desde=ventas#destino';
$('sidebarNav').style.maxHeight='220px';
link.style.cssText='position:absolute;top:5rem;left:1.5rem;z-index:999;visibility:visible';
let ordinary=0;
link.addEventListener('click',event=>{if(!event.defaultPrevented)ordinary++;event.preventDefault();});
const errors=[];
window.addEventListener('unhandledrejection',event=>errors.push(event.reason));
async function verifyStateChecks(check, wait, resolveDefaults) {
  const details=$('filtroEstado'), summary=details.querySelector('summary'), master=$('nvTodosEstados');
  const option=code=>$('nvEstadosOpciones').querySelector('input[value="'+code+'"]');
  const title=()=>$('filtroEstadoTexto').textContent;
  const rows=[
    {...note,estado:'A',neto:1}, {...note,NVNumero:number+1,estado:'C',neto:10},
    {...note,NVNumero:number+2,estado:'N',neto:100}, {...note,NVNumero:number+3,estado:'P',neto:1000}
  ];
  const apply=async codes=>{
    $('btnActualizar').click();
    const [list,kpis,filters]=pending.splice(0);
    check(list.parsed.searchParams.get('estados')===codes&&kpis.parsed.searchParams.get('estados')===codes,
      'Listado y KPI usan la misma selección explícita: '+codes);
    if(supervised) check(list.parsed.searchParams.get('vendedorId')===$('filtroVendedor').value
      &&kpis.parsed.searchParams.get('vendedorId')===$('filtroVendedor').value,'Estados conservan alcance supervisado');
    const filtered=rows.filter(row=>codes.split(',').includes(row.estado));
    const neto=filtered.reduce((total,row)=>total+row.neto,0);
    list.resolve({ok:true,total:filtered.length,limit:20,page:1,notas:filtered});
    kpis.resolve({ok:true,cantidadPeriodo:filtered.length,cantidad:filtered.length*2,netoPeriodo:neto});
    filters.resolve();
    await wait(()=>$('mainWrapper').getAttribute('aria-busy')==='false');
    check($('kpiPeriodoCount').textContent===String(filtered.length)
      &&$('kpiTotalCount').textContent===String(filtered.length*2)
      &&$('kpiNetoPeriodo').textContent===new Intl.NumberFormat('es-CL',{style:'currency',currency:'CLP'}).format(neto)
      &&[...$('tbodyNotasVenta').querySelectorAll('.nv-estado')].map(n=>n.textContent).join('|')
        ===filtered.map(row=>responses['/api/notas-venta/filtros'].estados[row.estado]).join('|'),
      'Vista y los tres KPI concilian para '+codes);
  };
  check(title()==='3 estados seleccionados'&&['A','C','P'].every(code=>option(code).checked)
    &&!option('N').checked&&!master.checked&&!$('tbodyNotasVenta').querySelector('.nv-estado--N'),'Predeterminado A/C/P excluye Nulas');
  summary.click();
  const box=option('N').getBoundingClientRect();
  check(details.open&&option('N').contains(document.elementFromPoint(box.left+box.width/2,box.top+box.height/2)),
    'El desplegable se puede usar por encima del resto de filtros');
  option('N').focus();
  option('N').dispatchEvent(new KeyboardEvent('keydown',{key:'Escape',bubbles:true}));
  check(!details.open&&document.activeElement===summary,'Escape cierra y devuelve el foco');
  summary.click();
  $('filtroHasta').click();
  check(!details.open,'Un clic fuera cierra el desplegable');
  summary.click();
  option('N').click();
  check(master.checked&&title()==='Todos los estados'&&pending.length===0,'Marcar Nula activa Todos y espera Actualizar');
  await apply('A,C,N,P');
  summary.click();
  master.click();
  check(!master.checked&&title()==='Sin estados seleccionados','Desmarcar Todos desmarca todas las opciones');
  await apply('');
  summary.click();
  option('N').click();
  check(title()==='Nula','Un solo estado muestra el nombre');
  await apply('N');
  summary.click();
  option('N').click();
  option('A').click();
  option('P').click();
  check(!master.checked&&title()==='2 estados seleccionados','Dos estados muestran el contador');
  await apply('A,P');
  summary.click();
  master.click();
  check(title()==='Todos los estados'&&['A','C','N','P'].every(code=>option(code).checked),'El maestro marca las cuatro opciones');
  if(supervised) $('filtroVendedor').value='4';
  $('btnLimpiarFiltros').click();
  check(!master.checked&&!option('N').checked&&title()==='3 estados seleccionados'
    &&pending[0].parsed.searchParams.get('estados')==='A,C,P'
    &&$('filtroVendedor').value===(supervised?'todos':'')
    &&(!supervised||pending[0].parsed.searchParams.get('vendedorId')==='todos'),'Limpiar vuelve a los filtros iniciales');
  resolveDefaults();
  await wait(()=>$('mainWrapper').getAttribute('aria-busy')==='false');
}
JS;
$checks = <<<'JS'
(async()=>{
  const out=document.createElement('output');
  out.id='result';
  let count=0;
  const check=(value,label)=>{if(!value)throw new Error(label);count++;};
  const wait=async predicate=>{
    for(let attempts=0;attempts<80;attempts++){if(predicate())return;await new Promise(resolve=>setTimeout(resolve,20));}
    throw new Error('Tiempo agotado tras '+count+' verificaciones');
  };
  try {
    __SYNTAX__.forEach(source=>{new Function(source);count++;});
    await wait(()=>pending.length===3);
    const dateParts=Object.fromEntries(new Intl.DateTimeFormat('es-CL',{timeZone:'America/Santiago',year:'numeric',month:'2-digit',day:'2-digit'})
      .formatToParts(new Date()).map(part=>[part.type,part.value]));
    const start=dateParts.year+'-'+dateParts.month+'-01', end=dateParts.year+'-'+dateParts.month+'-'+dateParts.day;
    check(pending.every(({parsed})=>parsed.searchParams.get('desde')===start && parsed.searchParams.get('hasta')===end
      &&!['mes','anio','scope'].some(key=>parsed.searchParams.has(key))),'Período inicial y API solo Desde/Hasta');
    check(pending.slice(0,2).every(({parsed})=>parsed.searchParams.get('estados')==='A,C,P'),'Listado y resumen excluyen Nulas de inicio');
    check(!['filtroMes','filtroAnio','filtroScope'].some(id=>$(id))&&$('filtroDesde').type==='date'&&$('filtroHasta').type==='date','Filtros de fecha sin alcance mensual/histórico');
    await window.appSidebarReady;
    const nav=$('sidebarNav'), sidebar=$('sidebar');
    check(nav.scrollTop===72,'El sidebar conserva la posición de la página anterior');
    sidebar.style.setProperty('transition','none','important');
    if(location.hash.includes('colapsado')) {
      $('sidebarToggle').click();
      check(sidebar.classList.contains('sidebar--collapsed'),'Sidebar colapsado durante carga');
    }
    const overlay=$('notasVentaLoading');
    const bounds=overlay.getBoundingClientRect(), main=overlay.parentElement.getBoundingClientRect();
    const header=document.querySelector('.main-header').getBoundingClientRect();
    check(overlay.parentElement.matches('main')&&getComputedStyle(overlay).position==='absolute'
      &&bounds.top>=header.bottom&&['top','right','bottom','left'].every(edge=>Math.abs(bounds[edge]-main[edge])<1)
      &&(innerWidth<=768||bounds.left>=sidebar.getBoundingClientRect().right-1),'El overlay queda limitado al contenido central');
    const centralHit=document.elementFromPoint(Math.min(innerWidth,bounds.right)-20,bounds.top+20);
    check(overlay.contains(centralHit)&&getComputedStyle(overlay).backdropFilter.includes('blur'), 'El overlay bloquea y difumina el contenido central');
    if(innerWidth<=768) $('headerMenuBtn').click();
    nav.append(link);
    await wait(()=>{
      const rect=link.getBoundingClientRect();
      return link.contains(document.elementFromPoint(rect.left+5,rect.top+5));
    });
    const scroll=nav.scrollTop, sidebarBox=sidebar.getBoundingClientRect();
    const clickable=link.getBoundingClientRect();
    check(link.contains(document.elementFromPoint(clickable.left+5,clickable.top+5)),'El enlace del sidebar recibe clics durante carga');
    const navBox=nav.getBoundingClientRect();
    const scrollHit=document.elementFromPoint(navBox.left+navBox.width/2,navBox.top+navBox.height/2);
    nav.scrollTop=scroll+20;
    check(nav.contains(scrollHit)&&nav.scrollTop>scroll&&getComputedStyle(nav).overflowY==='auto','El sidebar puede desplazarse durante la carga');
    nav.scrollTop=scroll;
    link.click();
    const dialog=document.querySelector('.ventas-leave-dialog');
    check(dialog.open&&dialog.textContent.includes('Procesamiento en curso'),'Advertencia mientras cargan filtros, lista y resumen');
    dialog.querySelector('[autofocus]').click();
    check(!dialog.open&&pending.every(request=>!request.signal.aborted),'Seguir esperando conserva las tres solicitudes');
    if(location.hash.includes('cancelar')) {
      link.click();
      dialog.querySelector('.ventas-leave-action').click();
      check(window.testDestination===link.href&&pending.length===3&&pending.every(request=>request.signal.aborted),
        'Cancelar y salir durante la carga inicial aborta las tres peticiones y navega');
      out.textContent='OK '+count;
      document.body.append(out);
      return;
    }
    pending.splice(0).forEach(request=>request.resolve());
    await wait(()=>!!document.querySelector('[data-nv]'));
    const afterSidebar=sidebar.getBoundingClientRect();
    check(nav.scrollTop===scroll&&afterSidebar.top===sidebarBox.top&&afterSidebar.left===sidebarBox.left,'Carga y guard dejan posición lateral y vertical intactas');
    check($('tbodyNotasVenta').textContent.includes('Pendiente')&&$('tbodyNotasVenta').textContent.includes('Aprobada')
      &&$('tbodyNotasVenta').textContent.includes('$0'),'Estados traducidos y nota de monto cero');
    check(document.querySelectorAll('.cotizaciones-kpis .kpi-card').length===3&&$('kpiNetoPeriodo').textContent==='$373.800'
      &&$('kpiPeriodoCount').textContent==='21'&&$('kpiTotalCount').textContent==='201','Tres KPI y neto sin decimales');
    check($('tbodyNotasVenta').closest('table').tHead.rows[0].cells.length===8
      &&!$('tbodyNotasVenta').closest('table').tHead.textContent.includes('Total')
      &&!$('tbodyNotasVenta').textContent.includes('$444.822'),'Tabla principal exclusivamente neta');
    check($('nvEstadosOpciones').querySelectorAll('input').length===4&&$('filtroVendedor').options[1].value==='09','Filtros de estados y vendedor');
    const filterGrid=document.querySelector('.nv-filtros');
    const left=id=>Math.round($(id).getBoundingClientRect().left);
    check(getComputedStyle(filterGrid).textAlign==='left'&&left('filtroDesde')===left('filtroCliente')
      &&left('filtroHasta')===left('filtroNumero'),'Filtros alineados a la izquierda');
    link.click();
    check(ordinary===1&&!dialog.open,'Sin peticiones activas navega normalmente');
    if(innerWidth<=768 && document.body.classList.contains('sidebar-drawer-open')) $('headerMenuBtn').click();
    await verifyStateChecks(check, wait, ()=>pending.splice(0).forEach(request=>request.resolve()));
    const sortButtons=[...document.querySelectorAll('thead [data-orden]')];
    const sort=key=>sortButtons.find(button=>button.dataset.orden===key);
    check(sortButtons.length===7&&!sortButtons[0].closest('tr').lastElementChild.querySelector('button')
      &&sort('fecha').closest('th').getAttribute('aria-sort')==='descending','Siete columnas ordenables, Acción excluida y Fecha DESC inicial');
    $('nvNext').click();
    check(pending.length===1&&pending[0].parsed.searchParams.get('page')==='2','La paginación solo consulta el listado');
    pending.shift().resolve();
    await wait(()=>$('mainWrapper').getAttribute('aria-busy')==='false');
    for (const direction of ['asc','desc']) {
      sort('neto').click();
      const order=pending[0]?.parsed.searchParams;
      check(pending.length===1&&order.get('orden')==='neto'&&order.get('direccion')===direction&&order.get('page')==='1'
        &&sort('neto').closest('th').getAttribute('aria-sort')===(direction==='asc'?'ascending':'descending')
        &&sort('neto').querySelector('span').textContent===(direction==='asc'?'↑':'↓')
        &&document.querySelectorAll('[aria-sort]').length===1,'Orden enviado al servidor '+direction+' con indicador único');
      pending.shift().resolve();
      await wait(()=>$('mainWrapper').getAttribute('aria-busy')==='false');
    }
    $('nvNext').click();
    check(pending[0].parsed.searchParams.get('page')==='2'&&pending[0].parsed.searchParams.get('orden')==='neto'
      &&pending[0].parsed.searchParams.get('direccion')==='desc','Paginación conserva orden');
    pending.shift().resolve();
    await wait(()=>$('mainWrapper').getAttribute('aria-busy')==='false');
    const client=$('filtroCliente');
    client.focus();
    client.value='ENVASES';
    client.dispatchEvent(new Event('input'));
    await wait(()=>pending.length===1);
    check(pending[0].parsed.pathname==='/api/notas-venta/clientes'&&pending[0].parsed.searchParams.get('q')==='ENVASES','Consulta diferida por texto');
    pending.shift().resolve();
    await wait(()=>!$('nvClientes').hidden);
    const clientCaption='89996200 · ENVASES DEL PACIFICO S.A.';
    const item=$('nvClientes').firstElementChild;
    const itemRect=item.getBoundingClientRect();
    check(item.textContent===clientCaption&&item.contains(document.elementFromPoint(itemRect.left+8,itemRect.top+8)),
      'Autocomplete desplegable y visible');
    client.dispatchEvent(new KeyboardEvent('keydown',{key:'ArrowDown',bubbles:true}));
    client.dispatchEvent(new KeyboardEvent('keydown',{key:'Enter',bubbles:true}));
    check(client.value===clientCaption&&$('nvClientes').hidden&&pending.length===3
      &&pending[0].parsed.searchParams.get('clienteCod')==='89996200'&&!pending[0].parsed.searchParams.has('cliente')
      &&pending[0].parsed.searchParams.get('orden')==='neto','Selección por teclado filtra código exacto sin perder orden');
    pending.splice(0).forEach(request=>request.resolve());
    await wait(()=>$('mainWrapper').getAttribute('aria-busy')==='false');
    $('btnLimpiarFiltros').click();
    check(client.value===''&&pending.length===3&&!pending[0].parsed.searchParams.has('clienteCod')
      &&pending[0].parsed.searchParams.get('orden')==='fecha'&&pending[0].parsed.searchParams.get('direccion')==='desc',
      'Limpiar restablece cliente y orden');
    pending.splice(0).forEach(request=>request.resolve());
    await wait(()=>$('mainWrapper').getAttribute('aria-busy')==='false');
    document.querySelector('[data-nv]').click();
    await wait(()=>pending.length===1);
    pending.shift().resolve();
    await wait(()=>$('modalTotalNeto').textContent==='$373.800');
    const rows=[...$('tbodyDetalleCotizacion').rows].map(row=>[...row.cells].map(cell=>cell.textContent));
    check(rows[0][7]==='$93.540'&&rows[0][8]==='$373.800','Detalle muestra descuento real de la línea');
    check(rows[1][4]==='24'&&rows[2][4]==='1,125'&&rows[1][8]==='$0'&&rows[2][8]==='$0','Cantidades y residuos de coma flotante');
    const detail=$('modalCotizacion');
    check($('modalOrigen').textContent==='7'&&!/Bodega|Fecha entrega|Total NV|444\.822/.test(detail.textContent),'Cabecera compacta con campos requeridos');
    check([...detail.querySelectorAll('section h4')].map(title=>title.textContent).join('|')==='Detalle de productos|Total neto|Observaciones'
      &&$('tbodyDetalleCotizacion').closest('table').tHead.textContent.includes('Neto línea')
      &&!$('modalAfecto')&&!$('modalExento')
      &&$('modalObservacion').textContent==='Sin observaciones','Productos, Total Neto único y observaciones separados y ordenados');
    check([...$('modalGuias').children].map(node=>node.textContent).join(',')==='123456,123480'
      &&[...$('modalFacturas').children].map(node=>node.textContent).join(',')==='382105,382106'
      &&$('modalGuias').closest('dl').nextElementSibling.contains($('nvProductos')),'Múltiples guías y facturas antes de productos');
    check(detail.querySelector('[role=dialog]').getBoundingClientRect().right<=innerWidth,'Modal contenido en la pantalla');
    if (innerWidth===500) check(getComputedStyle(detail.querySelector('.cotizaciones-modal__summary')).gridTemplateColumns.split(' ').length===2,
      'Encabezado del modal compacto en dos columnas a 500 px');
    document.querySelector('#modalCotizacion button[data-close]').click();
    $('filtroCliente').value='ENVASES';$('filtroNumero').value='308698';
    $('filtroDesde').value='2026-12-11';$('filtroHasta').value='2026-12-10';
    $('btnActualizar').click();
    check(!pending.length&&$('dashboardStatus').textContent.includes('rango válido'),'Rango invertido bloqueado antes de consultar');
    $('filtroDesde').value='2026-12-09';
    $('btnActualizar').click();
    check(pending[0].parsed.searchParams.get('cliente')==='ENVASES'&&pending[0].parsed.searchParams.get('numero')==='308698'
      &&pending[0].parsed.searchParams.get('desde')==='2026-12-09'&&pending[0].parsed.searchParams.get('hasta')==='2026-12-10','Fechas y filtros enviados al listado');
    document.querySelector('[data-nv]').click();
    await wait(()=>pending.length===4);
    link.click();
    const destination=link.href;
    dialog.querySelector('.ventas-leave-action').click();
    check(window.testDestination===destination&&pending.every(request=>request.signal.aborted),'Salir cancela listado, resumen, filtros y detalle');
    const before=[$('tbodyNotasVenta').innerHTML,$('tbodyDetalleCotizacion').innerHTML,$('dashboardStatus').textContent];
    pending.shift().reject(new DOMException('Aborto voluntario','AbortError'));
    pending.splice(0).forEach(request=>request.resolve());
    await new Promise(resolve=>setTimeout(resolve,30));
    check(!errors.length&&before.join('|')===[$('tbodyNotasVenta').innerHTML,$('tbodyDetalleCotizacion').innerHTML,$('dashboardStatus').textContent].join('|'),
      'AbortError y respuestas tardías no modifican la vista');
    check(document.documentElement.scrollWidth<=innerWidth,'Sin desborde horizontal global');
    out.textContent='OK '+count;
  } catch(error){out.textContent='ERROR '+error.message;}
  document.body.append(out);
})();
JS;
$checks = str_replace('__SYNTAX__',json_encode($syntax,JSON_THROW_ON_ERROR|JSON_HEX_TAG),$checks);
$fixture = $dir.'/index.html';
file_put_contents($fixture,str_replace('</body>','<style>'.$styles.'</style><script>'.$mock.'</script><script>'.$sidebar.';</script><script>'.$guard
    .'</script><script>'.$app.'</script><script>'.$checks.'</script></body>',$markup));
$supervisedChecks = <<<'JS'
(async()=>{
  const out=document.createElement('output');
  out.id='result';
  let count=0;
  const check=(value,label)=>{if(!value)throw new Error(label);count++;};
  const wait=async predicate=>{
    for(let i=0;i<100;i++){if(predicate())return;await new Promise(resolve=>setTimeout(resolve,20));}
    throw new Error('Tiempo agotado tras '+count+' verificaciones');
  };
  const prefix='/api/jefatura-comercial/notas-venta';
  const requests=(id,paths)=>{
    check(pending.map(item=>item.parsed.pathname).join('|')===paths.map(path=>prefix+path).join('|'),
      'Usa la API de Jefatura para todas las operaciones');
    check(pending.every(item=>item.parsed.searchParams.get('vendedorId')===id&&!item.parsed.searchParams.has('vendedor')),
      'Cada operación envía la selección supervisada');
  };
  const resolveTeam=()=>{
    pending.shift().resolve({ok:true,total:24,limit:20,page:1,notas:[note,{...note,NVNumero:308706,VenCod:'42'}]});
    pending.shift().resolve({ok:true,cantidadPeriodo:24,netoPeriodo:374000,cantidad:205});
    pending.shift().resolve();
  };
  try{
    await wait(()=>pending.length===1);
    check(pending[0].parsed.pathname===prefix+'/contexto'&&$('filtroVendedor').disabled,
      'El selector espera al equipo antes de consultar');
    pending.shift().resolve({ok:true,vendedores:[
      {usuarioId:1,nombre:'Ana',codigoPrincipal:'09'}, {usuarioId:4,nombre:'Beatriz',codigoPrincipal:'40'}
    ]});
    await wait(()=>pending.length===3);
    check([...$('filtroVendedor').options].map(option=>option.textContent).join('|')==='Todos mis vendedores|Ana (09)|Beatriz (40)'
      &&$('filtroVendedor').value==='todos','Todos seleccionado de inicio y solo una opción por vendedor');
    requests('todos',['','/resumen','/filtros']);
    check(pending.slice(0,2).every(({parsed})=>parsed.searchParams.get('estados')==='A,C,P'),'Jefatura excluye Nulas de inicio');
    check(pending.every(({parsed})=>parsed.searchParams.get('desde')===$('filtroDesde').value
      &&parsed.searchParams.get('hasta')===$('filtroHasta').value),'Todos conserva las fechas iniciales');
    resolveTeam();
    await wait(()=>$('kpiNetoPeriodo').textContent.includes('374.000'));
    check($('kpiPeriodoCount').textContent==='24'&&document.querySelector('[data-nv="308706"]').closest('tr').cells[4].textContent==='42',
      'Indicadores de equipo y código real asociado de la nota');
    await window.appSidebarReady;
    check(document.querySelector('#sidebarNav a[title="Notas de Ventas"]').getAttribute('href')===jefaturaMenu.url,'Menú autorizado de Jefatura');
    $('filtroCliente').value='env';
    $('filtroCliente').dispatchEvent(new Event('input'));
    await wait(()=>pending.length===1);
    requests('todos',['/clientes']);
    pending.shift().resolve();
    await wait(()=>!$('nvClientes').hidden);
    $('filtroVendedor').value='4';
    $('filtroVendedor').dispatchEvent(new Event('change'));
    await wait(()=>pending.length===3);
    check($('nvClientes').hidden&&$('filtroCliente').value==='','Cambiar vendedor reinicia la selección de cliente');
    requests('4',['','/resumen','/filtros']);
    check(pending.slice(0,2).every(({parsed})=>parsed.searchParams.get('estados')==='A,C,P'),
      'La selección individual conserva los estados seleccionados');
    pending.shift().resolve({ok:true,total:21,limit:20,page:1,notas:[{...note,VenCod:'41'}]});
    pending.splice(0).forEach(request=>request.resolve());
    await wait(()=>document.querySelector('[data-nv]').closest('tr').cells[4].textContent==='41');
    document.querySelector('[data-nv]').click();
    await wait(()=>pending.length===1);
    requests('4',['/detalle/'+number]);
    pending.shift().resolve({...responses['/api/notas-venta/detalle/'+number],nota:{...note,VenCod:'41'}});
    await wait(()=>$('modalGuias').textContent.includes('123456'));
    check($('modalVendedor').textContent.startsWith('41')&&$('modalFacturas').textContent.includes('382105'),
      'El modal conserva código asociado y documentos');
    $('modalCotizacion').querySelector('button[data-close]').click();
    document.querySelector('[data-orden="neto"]').click();
    await wait(()=>pending.length===1);
    requests('4',['']);
    check(pending[0].parsed.searchParams.get('orden')==='neto','Ordenamiento compartido');
    pending.shift().resolve();
    await wait(()=>!$('nvNext').disabled);
    $('nvNext').click();
    await wait(()=>pending.length===1);
    check(pending[0].parsed.searchParams.get('page')==='2'&&pending[0].parsed.searchParams.get('vendedorId')==='4',
      'Paginación compartida dentro del vendedor');
    pending.shift().resolve();
    $('filtroVendedor').value='todos';
    $('filtroVendedor').dispatchEvent(new Event('change'));
    await wait(()=>pending.length===3);
    requests('todos',['','/resumen','/filtros']);
    check(pending[0].parsed.searchParams.get('page')==='1'&&pending[0].parsed.searchParams.get('orden')==='neto',
      'Volver a Todos conserva el orden y reinicia la paginación');
    resolveTeam();
    await wait(()=>$('kpiPeriodoCount').textContent==='24');
    check($('contadorNotasVenta').textContent==='24 registros','Volver a Todos recupera el total del equipo');
    await verifyStateChecks(check, wait, resolveTeam);
    check(document.documentElement.scrollWidth<=innerWidth,'Vista adaptable al ancho');
    const menuNotas=()=>document.querySelector('#sidebarNav a[title="Notas de Ventas"]');
    sidebarUser={nombre:'Ventas',area:'ventas',menus:[jefaturaMenu]};
    window.dispatchEvent(new Event('texpro:auth-updated'));
    await wait(()=>menuNotas().classList.contains('is-locked'));
    check(menuNotas().getAttribute('href').includes('sin-acceso'),'Ventas no entra por un permiso directo sin perfil de Jefatura');
    sidebarUser={nombre:'Admin',is_admin:1,menus:[]};
    window.dispatchEvent(new Event('texpro:auth-updated'));
    await wait(()=>!menuNotas().classList.contains('is-locked'));
    check(menuNotas().getAttribute('href')===jefaturaMenu.url,'Admin mantiene el bypass de menú de Jefatura');
    out.textContent='OK '+count;
  }catch(error){out.textContent='ERROR '+error.message;}
  document.body.append(out);
})();
JS;
ob_start();
require $root.'/src/modulo/jefatura-comercial/notas-venta/index.php';
$supervisedMarkup = ob_get_clean();
$supervisedMarkup = preg_replace('~<script\b[^>]*>.*?</script>|<link\b[^>]*>~s','',$supervisedMarkup);
$supervisedFixture = $dir.'/jefatura.html';
file_put_contents($supervisedFixture,str_replace('</body>','<style>'.$styles.'</style><script>'.$mock.'</script><script>'.$sidebar
    .';</script><script>'.$guard.'</script><script>'.$app.'</script><script>'.$supervisedChecks.'</script></body>',$supervisedMarkup));
$total=0;
foreach ([[1440,'expandido'],[900,'expandido'],[500,'móvil'],[1440,'colapsado-cancelar'],[900,'colapsado-cancelar'],[500,'móvil-cancelar'],
    [1440,'jefatura'],[900,'jefatura'],[500,'jefatura']] as [$width,$mode]) {
    $page = $mode === 'jefatura' ? $supervisedFixture : $fixture;
    $browser = proc_open([$chrome,'--headless','--disable-gpu','--disable-background-networking',
        '--window-size='.$width.',900','--virtual-time-budget=6000','--dump-dom','--user-data-dir='.$dir.'/profile-'.$width.'-'.rawurlencode($mode),
        'file:///'.str_replace('\\','/',$page).'#'.rawurlencode($mode)], [1=>['pipe','w'],2=>['file',$dir.'/chrome.log','a']],$pipes);
    $dom = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    proc_close($browser);
    if (!preg_match('~<output id="result">OK (\d+)</output>~',$dom,$result)) {
        preg_match('~<output id="result">([^<]+)~',$dom,$failure);
        throw new RuntimeException(($failure[1]??'Chrome no devolvió resultado')." a $width px ($mode). Logs: $dir");
    }
    printf("%d px (%s): %s comprobaciones.\n",$width,$mode,$result[1]);
    $total += (int)$result[1];
}
echo "OK $total comprobaciones UI de Notas de Venta.\n";
