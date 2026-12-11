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
sessionStorage.setItem('texpro_sidebar_scroll','72');
localStorage.setItem('token','fixture-notas');
window.fetch=(url,{signal}={})=>new Promise((resolve,reject)=>{
  const parsed=new URL(url,'https://fixture.local');
  if (parsed.pathname==='/api/auth/me') {
    resolve(new Response(JSON.stringify({ok:true,user:{nombre:'Ventas',menus},allMenus:menus})));
    return;
  }
  if (!parsed.pathname.startsWith('/api/notas-venta')) {
    resolve(new Response(JSON.stringify({ok:true})));
    return;
  }
  pending.push({parsed,signal,reject,resolve:()=>resolve(new Response(JSON.stringify(responses[parsed.pathname])))});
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
    check($('filtroEstado').options.length===5&&$('filtroVendedor').options[1].value==='09','Filtros de estados y vendedor');
    const filterGrid=document.querySelector('.nv-filtros');
    const left=id=>Math.round($(id).getBoundingClientRect().left);
    check(getComputedStyle(filterGrid).textAlign==='left'&&left('filtroDesde')===left('filtroCliente')
      &&left('filtroHasta')===left('filtroNumero'),'Filtros alineados a la izquierda');
    link.click();
    check(ordinary===1&&!dialog.open,'Sin peticiones activas navega normalmente');
    if(innerWidth<=768 && document.body.classList.contains('sidebar-drawer-open')) $('headerMenuBtn').click();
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
$total=0;
foreach ([[1440,'expandido'],[900,'expandido'],[500,'móvil'],[1440,'colapsado-cancelar'],[900,'colapsado-cancelar'],[500,'móvil-cancelar']] as [$width,$mode]) {
    $browser = proc_open([$chrome,'--headless','--disable-gpu','--disable-background-networking',
        '--window-size='.$width.',900','--virtual-time-budget=6000','--dump-dom','--user-data-dir='.$dir.'/profile-'.$width.'-'.rawurlencode($mode),
        'file:///'.str_replace('\\','/',$fixture).'#'.rawurlencode($mode)], [1=>['pipe','w'],2=>['file',$dir.'/chrome.log','a']],$pipes);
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
