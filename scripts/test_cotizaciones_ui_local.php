<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$chrome = 'C:/Program Files/Google/Chrome/Application/chrome.exe';
$dir = sys_get_temp_dir().'/cotizaciones-ui-'.bin2hex(random_bytes(6));
mkdir($dir);
$read = static fn(string $path): string => file_get_contents($root.'/'.$path);
$module = 'src/modulo/ventas/cotizaciones/';
$markup = preg_replace('~<script\b[^>]*>.*?</script>|<link\b[^>]*>~s', '', $read($module.'index.html'));
$styles = $read('src/assets/styles/tokens.css').$read('src/modulo/ventas/dashboard/dashboard.css').$read($module.'cotizaciones.css');
$sidebar = $read('src/assets/js/app-sidebar.js');
$guard = str_replace('location.assign(href);', 'window.testDestination = href;', $read('src/modulo/ventas/ventas-request-guard.js'));
$mock = <<<'JS'
const el=id=>document.getElementById(id);
const pending=[];
const errors=[];
addEventListener('unhandledrejection',event=>errors.push(event.reason));
const menus=Array.from({length:18},(_,i)=>({id:i+1,codigo:'fixture_'+i,grupo:'Prueba '+i,nombre:'Módulo '+i,url:'/src/modulo/demo'+i+'/index.html'}));
sessionStorage.setItem('texpro_sidebar_scroll','72');
localStorage.setItem('token','fixture-cotizaciones');
const quote={CotNum:101,fecha_formato:'2026-12-10',CodAux:'92730000',Cliente:'Firma A',Contacto:'Contacto',VenCod:'09',
  CtEstado:'A',CtSubTotal:110,CtTotalDesc:10,CtMonto:119,TotalNeto:100};
const responses={
  '/api/cotizaciones/filtros':{vendedores:[{codigo:'09',nombre:'Ventas'}],estados:['A']},
  '/api/cotizaciones/resumen':{mes:{totalCotizaciones:1,montoCotizado:119},total:{totalCotizaciones:2,montoCotizado:357}},
  '/api/cotizaciones':{total:1,cotizaciones:[quote]},
  '/api/cotizaciones/clientes':{clientes:[{codigo:'92730000',nombre:'Firma A'},{codigo:'92730000-2',nombre:'Firma B'}]},
  '/api/cotizaciones/detalle/101':{cotizacion:{...quote,detalle:[{CtLinea:1,CodProd:'PROD',DetProd:'Producto',
    CtCant:2,CtPrecio:55,CtSubTotal:110,CtTotDesc:10,CtTotLinea:100}]}},
};
window.fetch=(url,{signal}={})=>{
  const parsed=new URL(url,'https://fixture.local');
  const response=data=>new Response(JSON.stringify({ok:true,...data}));
  if (parsed.pathname==='/api/auth/me') return Promise.resolve(response({user:{nombre:'Ventas',menus},allMenus:menus}));
  if (!parsed.pathname.startsWith('/api/cotizaciones')) return Promise.resolve(response({}));
  return new Promise((resolve,reject)=>{
    signal.addEventListener('abort',()=>reject(new DOMException('Abortada','AbortError')),{once:true});
    pending.push({parsed,signal,resolve:()=>resolve(response(responses[parsed.pathname]))});
  });
};
JS;
$checks = <<<'JS'
(async()=>{
  const result=document.createElement('output');
  result.id='result';
  let count=0;
  const check=(condition,label)=>{if(!condition)throw new Error(label);count++;};
  const wait=async predicate=>{
    for(let attempt=0;attempt<90;attempt++){
      if(predicate())return;
      await new Promise(resolve=>setTimeout(resolve,20));
    }
    throw new Error('Tiempo agotado tras '+count+' verificaciones');
  };
  const finish=()=>pending.splice(0).forEach(request=>request.resolve());
  const loaded=()=>el('cotizacionesMain').getAttribute('aria-busy')==='false';
  const listRequest=()=>pending.find(({parsed})=>parsed.pathname==='/api/cotizaciones')?.parsed.searchParams;
  try {
    await wait(()=>pending.length===3);
    const {year,month,day}=Object.fromEntries(new Intl.DateTimeFormat('es-CL',{timeZone:'America/Santiago',year:'numeric',month:'2-digit',day:'2-digit'})
      .formatToParts(new Date()).map(({type,value})=>[type,value]));
    const from=year+'-'+month+'-01', until=year+'-'+month+'-'+day;
    check(pending.every(({parsed})=>parsed.searchParams.get('desde')===from&&parsed.searchParams.get('hasta')===until
      &&!['mes','anio','scope'].some(key=>parsed.searchParams.has(key))),'Rango inicial enviado a los tres endpoints');
    check(!['filtroMes','filtroAnio','filtroScope'].some(el)&&el('filtroDesde').type==='date'&&el('filtroHasta').type==='date','Solo selectores Desde/Hasta');
    const left=id=>Math.round(el(id).getBoundingClientRect().left);
    check(left('filtroDesde')===left('filtroCliente')&&left('filtroHasta')===left('filtroNumero')
      &&getComputedStyle(document.querySelector('.cotizaciones-filtros')).textAlign==='left','Filtros alineados a la izquierda');
    await window.appSidebarReady;
    const nav=el('sidebarNav'), sidebar=el('sidebar');
    nav.style.maxHeight='220px';
    check(nav.scrollTop===72,'El sidebar conserva scrollTop de la página anterior');
    sidebar.style.setProperty('transition','none','important');
    const overlay=el('cotizacionesLoading');
    const main=el('cotizacionesMain').getBoundingClientRect(), bounds=overlay.getBoundingClientRect();
    check(overlay.parentElement===el('cotizacionesMain')&&getComputedStyle(overlay).position==='absolute'
      &&Math.abs(bounds.left-main.left)<1&&Math.abs(bounds.right-main.right)<1
      &&bounds.top>=document.querySelector('.main-header').getBoundingClientRect().bottom,'Overlay acotado al contenido, fuera del encabezado');
    const centralHit=document.elementFromPoint(Math.min(bounds.right,document.documentElement.clientWidth)-25,bounds.top+25);
    check(overlay.contains(centralHit), 'El overlay recibe los clics del área central');
    const panel=overlay.firstElementChild.getBoundingClientRect();
    check(panel.top>bounds.top&&panel.bottom<innerHeight&&Math.abs((panel.left+panel.right)-(bounds.left+bounds.right))<2,'Spinner centrado en el contenido y visible');
    if(innerWidth<=768) el('headerMenuBtn').click();
    const other=document.createElement('a');
    other.href='file:///src/modulo/demo/index.html';
    other.textContent='Otro módulo';
    other.style.cssText='position:absolute;top:5rem;left:1.5rem';
    nav.append(other);
    const rect=other.getBoundingClientRect();
    check(other.contains(document.elementFromPoint(rect.left+5,rect.top+5)),'El enlace del sidebar recibe el clic durante la carga');
    other.click();
    const dialog=document.querySelector('.ventas-leave-dialog');
    check(dialog?.open&&dialog.textContent.includes('Procesamiento en curso'),'Guard activo durante la carga inicial');
    dialog.querySelector('[autofocus]').click();
    check(!dialog.open&&pending.every(request=>!request.signal.aborted),'Continuar conserva las peticiones');
    finish();
    await wait(loaded);
    check(nav.scrollTop===72&&!overlay.classList.contains('is-open'),'La carga completa conserva el scroll lateral');
    if(innerWidth<=768) el('headerMenuBtn').click();
    check(document.querySelectorAll('.cotizaciones-kpis .kpi-card').length===4&&el('kpiMesCount').textContent==='1'
      &&el('kpiTotalCount').textContent==='2'&&el('kpiMontoMes').textContent==='$119'&&el('kpiMontoTotal').textContent==='$357','Cuatro KPI y montos conservados');
    check(el('tbodyCotizaciones').closest('table').tHead.rows[0].cells.length===10
      &&el('tbodyCotizaciones').rows[0].textContent.includes('$119'),'Tabla y montos originales conservados');
    const input=el('filtroCliente');
    input.focus();
    input.value='firma';
    input.dispatchEvent(new Event('input'));
    await wait(()=>pending.length===1);
    check(pending[0].parsed.pathname.endsWith('/clientes')&&pending[0].parsed.searchParams.get('q')==='firma','Búsqueda diferida por cliente');
    finish();
    const options=el('cotizacionesClientes');
    await wait(()=>!options.hidden);
    const option=options.firstElementChild, optionBox=option.getBoundingClientRect();
    check(option.textContent==='92730000 · Firma A'&&option.contains(document.elementFromPoint(optionBox.left+5,optionBox.top+5)),
      'Sugerencias visibles y por encima de los controles');
    input.dispatchEvent(new KeyboardEvent('keydown',{key:'ArrowDown',bubbles:true}));
    input.dispatchEvent(new KeyboardEvent('keydown',{key:'Enter',bubbles:true}));
    check(options.hidden&&input.value==='92730000 · Firma A'&&listRequest()?.get('clienteCod')==='92730000'
      &&!listRequest().has('cliente')&&listRequest().get('page')==='1'&&listRequest().get('limit')==='0','Código exacto y paginación conservada');
    finish();
    await wait(loaded);
    el('filtroDesde').value='2026-12-11';
    el('filtroHasta').value='2026-12-10';
    el('btnActualizar').click();
    check(pending.length===0&&el('dashboardStatus').textContent.includes('rango válido'),'Rango invertido rechazado antes del request');
    el('btnLimpiarFiltros').click();
    check(!input.value&&!listRequest()?.has('clienteCod')&&listRequest()?.get('desde')===from&&listRequest()?.get('hasta')===until,
      'Limpiar restablece el rango y el cliente');
    finish();
    await wait(loaded);
    document.querySelector('[data-ver]').click();
    check(pending[0]?.parsed.pathname.endsWith('/detalle/101'),'Detalle bajo demanda');
    finish();
    await wait(()=>el('modalTotal').textContent==='$119');
    const modal=el('modalCotizacion');
    check(modal.classList.contains('is-open')&&el('modalTotalNeto').textContent==='$100'
      &&el('tbodyDetalleCotizacion').rows[0].cells.length===8,'Modal conserva productos, total y neto');
    modal.querySelector('button[data-close]').click();
    el('btnActualizar').click();
    other.click();
    dialog.querySelector('.ventas-leave-action').click();
    await new Promise(resolve=>setTimeout(resolve,25));
    check(window.testDestination===other.href&&pending.length===3&&pending.every(request=>request.signal.aborted)
      &&el('dashboardStatus').hidden&&!errors.length,'Cancelar aborta y navega sin mostrar AbortError');
    result.textContent='OK '+count;
  } catch(error) {result.textContent='ERROR '+error.message;}
  document.body.append(result);
})();
JS;
$fixture = $dir.'/index.html';
$markup = str_replace('</head>', '<style>'.$styles.'</style></head>', $markup);
file_put_contents($fixture, str_replace('</body>', '<script>'.$mock.'</script><script>'.$sidebar.'</script><script>'.$guard
    .'</script><script>'.$read($module.'cotizaciones.js').'</script><script>'.$checks.'</script></body>', $markup));
$total = 0;
foreach ([1440,900,500] as $width) {
    $process = proc_open([$chrome,'--headless','--disable-gpu','--disable-background-networking','--window-size='.$width.',900',
        '--virtual-time-budget=6000','--dump-dom','--user-data-dir='.$dir.'/profile-'.$width,'file:///'.str_replace('\\','/',$fixture)],
        [1=>['pipe','w'],2=>['file',$dir.'/chrome.log','a']], $pipes);
    $dom = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    proc_close($process);
    if (!preg_match('~<output id="result">OK (\d+)</output>~', $dom, $match)) {
        preg_match('~<output id="result">([^<]+)~', $dom, $failure);
        throw new RuntimeException(($failure[1]??'Chrome no devolvió resultado')." a $width px. Logs: $dir");
    }
    printf("%d px: %s comprobaciones.\n", $width, $match[1]);
    $total += (int)$match[1];
}
echo "OK $total comprobaciones UI de Cotizaciones.\n";
