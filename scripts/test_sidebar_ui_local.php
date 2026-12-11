<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }

$root = dirname(__DIR__);
$chrome = 'C:/Program Files/Google/Chrome/Application/chrome.exe';
if (!is_file($chrome)) $chrome = 'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe';
if (!is_file($chrome)) throw new RuntimeException('Navegador local no disponible.');
$dir = sys_get_temp_dir() . '/gicotex-sidebar-' . bin2hex(random_bytes(6));
mkdir($dir, 0700);

$setup = <<<'JS'
const el = id => document.getElementById(id);
const lab = '/src/modulo/laboratorio/devoluciones/index.html';
const original = location.pathname;
localStorage.setItem('token','sidebar-test');
localStorage.setItem('texproSidebarCollapsed','true');
localStorage.setItem('user',JSON.stringify({nombre:'Usuario anterior',area:'Perfil anterior'}));
let authReads=0, navUpdates=0, nameUpdates=0, liberarSesion;
const rutaVentasDirecta='/src/modulo/ventas/otra-pagina/index.html';
const rutaDashboardVentas='/src/modulo/ventas/dashboard/index.html';
const rutaCPVentas='/src/modulo/ventas/clientes-prospectos/index.html';
const rutaCPCobranza='/src/modulo/cobranza/clientes-prospectos/index.html';
const params=new URLSearchParams(location.search);
let isAdmin=Number(params.has('admin'));
const ventasNormal=params.has('cp-normal');
const casosVentas={
  'sin-p':{codigos:[],permiso:true},
  'solo-c':{codigos:[{tipo:'C',cod_vendedor:'10002'}],permiso:true},
  'sin-permiso':{codigos:[{tipo:'P',cod_vendedor:'10001'}],permiso:false},
  'principal':{codigos:[{tipo:'P',cod_vendedor:'10001'}],permiso:true},
  'principal-solo-cp':{codigos:[{tipo:'P',cod_vendedor:'10001'}],permiso:'ventas_clientes_prospectos'},
  'principal-parcial':{codigos:[{tipo:'P',cod_vendedor:'10001'}],permiso:'ventas_dashboard'},
  'principal-y-asociados':{codigos:[{tipo:'P',cod_vendedor:'10001'},{tipo:'C',cod_vendedor:'10002'},{tipo:'C',cod_vendedor:'10003'}],permiso:true}
};
const caso=casosVentas[params.get('caso')];
let isJefatura=Boolean(caso), vendedores=caso?.codigos||[], permisoVentas=caso?.permiso??false;
const pendiente = new Promise(resolve=>{liberarSesion=resolve;});
const menu = (id,codigo,nombre,grupo,url) => ({id,codigo,nombre,grupo,url,icono:'receipt',orden:id});
const menus = [menu(5,'general','General','General','/src/modulo/general/general/index.html'),
  menu(1,'bodega_devoluciones','Recepciones de devoluciones de clientes','Bodega','/src/modulo/bodega/devoluciones/index.html'),
  menu(2,'facturacion_devoluciones','Devoluciones','Facturación','/src/modulo/facturacion/devoluciones/index.html'),
  menu(3,'laboratorio_devoluciones','Devoluciones','Laboratorio',lab)];
const bloqueado = menu(4,'cobranza_clientes_prospectos','Solicitudes C&P','Cobranza',rutaCPCobranza);
const jefatura = [
  menu(6,'jefatura_comercial','Dashboard Comercial','Jefatura Comercial','/src/modulo/jefatura-comercial/dashboard/index.html'),
  menu(7,'jefatura_comercial_ventas_vendedor','Ventas por Vendedor','Jefatura Comercial','/src/modulo/jefatura-comercial/ventas-vendedor/index.html'),
  menu(8,'jefatura_comercial_historial','Historial Cliente','Jefatura Comercial','/src/modulo/jefatura-comercial/historial/index.html')
];
const menusVentas = [
  menu(9,'ventas_dashboard','Dashboard','Ventas',rutaDashboardVentas),
  menu(10,'ventas_asignadas','Ventas Asignadas','Ventas','/src/modulo/ventas/ventas/index.html'),
  menu(11,'historial_cliente','Historial Cliente','Ventas','/src/modulo/ventas/historial-cliente/index.html'),
  menu(12,'ventas_clientes_prospectos','Solicitudes C&P','Ventas',rutaCPVentas),
  menu(13,'ventas_cotizaciones','Cotizaciones','Ventas','/src/modulo/ventas/cotizaciones/index.html'),
  menu(14,'ventas_devoluciones','Devoluciones','Ventas','/src/modulo/ventas/devoluciones/index.html')
];
const auditor = new MutationObserver(registros=>{
  navUpdates += registros.filter(r=>r.target===el('sidebarNav')).length;
  nameUpdates += registros.filter(r=>r.target===el('userName')).length;
});
auditor.observe(el('sidebarNav'),{childList:true});
auditor.observe(el('userName'),{childList:true});
window.fetch = async (url) => {
  if (url==='/api/auth/me') {
    authReads++;
    await pendiente;
    const ventasPermitidas=menusVentas.filter(menu=>permisoVentas===true||permisoVentas===menu.codigo);
    const data = {ok:true,user:{nombre:'Ana Prueba',area:isJefatura?'jefatura_comercial':'Laboratorio',is_admin:isAdmin,
      perfiles:isJefatura?[{codigo:'jefe_comercial'},{codigo:'ventas'}]:[], vendedores,
      menus:isJefatura?[...menus,...jefatura,...ventasPermitidas]:ventasNormal?[...menus,menusVentas[3]]:menus},
      allMenus:[...menus,bloqueado,...jefatura,...(params.has('sin-catalogo')?[]:menusVentas)]};
    return new Response(JSON.stringify(data),{headers:{'Content-Type':'application/json'}});
  }
  const data=String(url).startsWith('/api/dashboard/resumen?')
    ? {ok:true,totalVentas:72000,meta:80000,progreso:90} : {ok:true};
  return new Response(JSON.stringify(data),{headers:{'Content-Type':'application/json'}});
};
JS;
$checks = <<<'JS'
(async()=>{
  const q = selector => document.querySelector(selector);
  const desktop = !matchMedia('(max-width: 768px)').matches;
  const abiertos = () => [...document.querySelectorAll('#sidebarNav .nav-module.is-open')];
  const boton = nombre => q('.nav-module-btn[title="'+nombre+'"]');
  const verificar = (condicion,mensaje) => {if(!condicion)throw Error(mensaje);count++;};
  const esperar = async predicado => {
    for(let i=0;i<100;i++){if(predicado())return;await new Promise(resolve=>setTimeout(resolve,20));}
    throw Error('Tiempo agotado');
  };
  const mostrar = () => document.body.append(Object.assign(document.createElement('output'),{id:'sidebar-result',textContent:result}));
  let count=0,result,fase='inicio';
  try {
    if(caso||ventasNormal){
      liberarSesion();
      await window.appSidebarReady;
      if(params.has('submenu')){
        boton('Ventas').click();
        const enlace=[...document.querySelectorAll('.nav-module--ventas a.nav-subitem.is-locked')]
          .find(item=>item.title===params.get('submenu'));
        if(!enlace)throw Error('Falta submenú bloqueado');
        enlace.click();
      }
      if(original===rutaDashboardVentas){
        await esperar(()=>el('kpiProgresoPct')?.textContent==='90%');
        parent.postMessage(q('.nav-module--ventas button.nav-module-btn')?.title,location.origin);
      }
      if(ventasNormal){
        await esperar(()=>q('.nav-module--ventas .nav-subitem[aria-current="page"]')?.getAttribute('href')===rutaCPVentas);
        parent.postMessage('permitido '+location.pathname,location.origin);
      }
      return;
    }
    await esperar(()=>authReads>0);
    verificar(authReads===1,'Una lectura auth/me para el sidebar y General');
    verificar(el('sidebarNav').getAttribute('aria-busy')==='true' && navUpdates===0 && !q('.nav-module-btn'),'Navegación aún sin poblar');
    verificar(getComputedStyle(q('.sidebar-user')).visibility==='hidden' && getComputedStyle(q('.header-user-chip')).visibility==='hidden','Identidad oculta mientras se confirma sesión');
    verificar(el('sidebar').classList.contains('sidebar--collapsed')===desktop,'Estado inicial aplicado antes de la respuesta');
    const margen = getComputedStyle(q('.main-wrapper')).marginLeft;
    liberarSesion();
    await window.appSidebarReady;
    verificar(navUpdates===1 && nameUpdates===1 && el('userName').textContent==='Ana Prueba' && el('chipName').textContent==='Ana','Un solo render inicial');
    verificar(getComputedStyle(q('.main-wrapper')).marginLeft===margen && getComputedStyle(q('.sidebar-user')).visibility==='visible','Geometría e identidad estables');
    // Chrome con reloj virtual puede pausar las transiciones antes de medir el panel.
    el('sidebar').style.setProperty('transition','none','important');
    q('.main-wrapper').style.setProperty('transition','none','important');
    if(desktop)el('sidebarToggle').click();
    else el('headerMenuBtn').click();
    verificar(desktop?!el('sidebar').classList.contains('sidebar--collapsed'):document.body.classList.contains('sidebar-drawer-open'),'Colapso de escritorio o apertura móvil');
    verificar(boton('Bodega').tagName==='BUTTON' && boton('Bodega').tabIndex===0,'Control enfocable con teclado');
    boton('Bodega').click();
    verificar(abiertos().length===1 && boton('Bodega').getAttribute('aria-expanded')==='true','Bodega abre sola');
    verificar(q('.nav-module--general.is-current .nav-subitem[aria-current="page"]'),'La ruta activa se conserva al contraer su sección');
    const etiqueta=q('.nav-module--bodega .nav-subitem .nav-label');
    verificar(getComputedStyle(etiqueta).whiteSpace==='normal' && etiqueta.scrollWidth<=etiqueta.clientWidth,'Etiqueta larga admite varias líneas');
    boton('Facturación').click();
    verificar(abiertos().length===1 && boton('Bodega').getAttribute('aria-expanded')==='false','Facturación cierra Bodega');
    verificar(boton('Facturación').getAttribute('aria-expanded')==='true' && getComputedStyle(el(boton('Facturación').getAttribute('aria-controls'))).display==='flex','Panel vinculado y visible');
    const facturacion=boton('Facturación');
    window.dispatchEvent(new Event('texpro:auth-updated'));
    await esperar(()=>authReads===2);
    await new Promise(resolve=>setTimeout(resolve,20));
    verificar(boton('Facturación')===facturacion && abiertos().length===1 && nameUpdates===1,'Respuesta idéntica no reconstruye menú ni perfil');
    facturacion.click();
    verificar(abiertos().length===0,'Sección abierta se contrae al volver a pulsarla');
    facturacion.click();
    const enlaceLab=q('.nav-module--laboratorio .nav-subitem');
    verificar(enlaceLab.getAttribute('href')===lab,'Ruta autorizada de Laboratorio se conserva');
    // Refleja la ruta de destino sobre la misma página para comprobar el cierre del grupo anterior.
    history.pushState(null,'',lab);
    window.dispatchEvent(new Event('texpro:auth-updated'));
    await esperar(()=>q('.nav-module--laboratorio .nav-subitem.active'));
    verificar(abiertos().length===1 && boton('Laboratorio').getAttribute('aria-expanded')==='true' && boton('Facturación').getAttribute('aria-expanded')==='false','La navegación abre solo el módulo activo');
    verificar(getComputedStyle(boton('Laboratorio')).fontSize==='14px' && getComputedStyle(q('.nav-module--laboratorio .nav-subitem')).fontSize==='13px','Tipografía de navegación');
    verificar(getComputedStyle(el('userName')).fontSize==='14px' && getComputedStyle(el('userArea')).fontSize==='12px','Tipografía del pie');
    verificar(document.documentElement.scrollWidth===document.documentElement.clientWidth && el('sidebarNav').getBoundingClientRect().bottom<=q('.sidebar-footer').getBoundingClientRect().top+1,'Sin desborde ni superposición del pie');
    verificar(q('.nav-module--cobranza .nav-subitem').classList.contains('is-locked'),'Permisos del catálogo conservados');
    if(!desktop){
      document.dispatchEvent(new KeyboardEvent('keydown',{key:'Escape'}));
      verificar(!document.body.classList.contains('sidebar-drawer-open'),'Escape cierra el panel móvil');
    }
    verificar(!boton('Jefatura Comercial'),'Jefatura oculta para usuario sin permiso');
    isAdmin=1;
    window.dispatchEvent(new Event('texpro:auth-updated'));
    await esperar(()=>boton('Jefatura Comercial'));
    const grupoJefatura=boton('Jefatura Comercial').closest('.nav-module');
    verificar(grupoJefatura.querySelectorAll('.nav-subitem:not(.is-locked)').length===3,'Admin ve los tres enlaces de Jefatura sin menus explicitos');
    for (const {url} of jefatura) {
      history.pushState(null,'',url);
      window.dispatchEvent(new Event('texpro:auth-updated'));
      await esperar(()=>q('.nav-subitem[aria-current="page"]')?.getAttribute('href')===url);
      verificar(location.pathname===url,'Admin puede acceder directamente a '+url);
    }
    isAdmin=0;
    isJefatura=true;
    if(desktop)el('sidebarToggle').click();
    else el('headerMenuBtn').click();
    for(const [nombre,{codigos,permiso}] of Object.entries(casosVentas)){
      fase=nombre;
      vendedores=codigos;
      permisoVentas=permiso;
      const habilitado=menu=>menu.codigo!=='ventas_clientes_prospectos'&&codigos.some(row=>row.tipo==='P')&&(permiso===true||permiso===menu.codigo);
      const lectura=authReads;
      window.dispatchEvent(new Event('texpro:auth-updated'));
      const enlaces=()=>[...document.querySelectorAll('.nav-module--ventas a.nav-subitem')];
      await esperar(()=>authReads>lectura&&enlaces().length===menusVentas.length&&
        enlaces().every((a,i)=>a.classList.contains('is-locked')===!habilitado(menusVentas[i])));
      const control=boton('Ventas');
      verificar(control.tagName==='BUTTON'&&control.tabIndex===0&&!control.matches('.is-locked')&&!control.querySelector('.nav-module-lock'),
        'Encabezado de Ventas normal y enfocable para '+nombre);
      if(nombre==='sin-p'&&desktop){
        verificar(el('sidebar').classList.contains('sidebar--collapsed')&&getComputedStyle(control.querySelector('.nav-module-icon')).display!=='none',
          'El sidebar colapsado conserva el icono del grupo Ventas');
      }
      verificar(control.getAttribute('aria-expanded')==='false','Grupo Ventas empieza cerrado para '+nombre);
      control.click();
      const panel=el(control.getAttribute('aria-controls'));
      verificar(control.getAttribute('aria-expanded')==='true'&&getComputedStyle(panel).display==='flex'&&
        (desktop?!el('sidebar').classList.contains('sidebar--collapsed'):document.body.classList.contains('sidebar-drawer-open')),
        'El botón abre el grupo y mantiene el sidebar visible para '+nombre);
      verificar(enlaces().map(a=>a.title).join('|')===menusVentas.map(m=>m.nombre).join('|'),'Los seis submenús conservan sus nombres');
      enlaces().forEach((enlace,indice)=>{
        const candado=enlace.querySelector('.nav-module-lock');
        const destino=new URL(enlace.href);
        verificar(habilitado(menusVentas[indice])?!candado&&destino.pathname===menusVentas[indice].url
          :candado?.title==='Sin acceso'&&getComputedStyle(candado).display!=='none'&&destino.pathname==='/src/modulo/varios/sin-acceso/index.html'&&
            destino.searchParams.get('modulo')===menusVentas[indice].nombre,
          'Permiso y destino de '+enlace.title+' para '+nombre);
      });
      const restringido=enlaces().find(a=>a.classList.contains('is-locked'));
      if(restringido) verificar(getComputedStyle(restringido).color!==getComputedStyle(control).color,
        'El contraste del estado bloqueado se aplica al submenú');
      control.click();
      verificar(control.getAttribute('aria-expanded')==='false'&&getComputedStyle(panel).display==='none','Ventas vuelve a contraerse');
      verificar(boton('Jefatura Comercial').closest('.nav-module').querySelectorAll('.nav-subitem:not(.is-locked)').length===3,
        'Jefatura conserva sus tres accesos para '+nombre);
    }
    const navegar=async (url, esperado)=>{
      fase=url;
      const frame=document.createElement('iframe');
      let mensaje=null;
      const recibir=event=>{
        if(event.origin===location.origin&&event.source===frame.contentWindow) mensaje=event.data;
      };
      window.addEventListener('message',recibir);
      frame.hidden=true;
      frame.src=url;
      document.body.append(frame);
      try {
        await esperar(()=>mensaje!==null);
        verificar(mensaje===esperado,'Navegación de '+url);
      } finally {
        window.removeEventListener('message',recibir);
        frame.remove();
      }
    };
    await navegar(original+'?caso=sin-p&submenu=Historial+Cliente',original);
    await navegar(original+'?caso=sin-p&submenu=Dashboard&sin-catalogo',original);
    await navegar(original+'?caso=principal-y-asociados&submenu=Solicitudes+C%26P',original);
    await navegar(original+'?caso=principal-y-asociados&submenu=Solicitudes+C%26P&sin-catalogo',original);
    for(const nombre of ['sin-p','solo-c','sin-permiso']) await navegar(rutaVentasDirecta+'?caso='+nombre,rutaVentasDirecta);
    await navegar(rutaCPVentas+'?caso=principal-y-asociados',rutaCPVentas);
    await navegar(rutaCPVentas+'?caso=principal-y-asociados&admin',rutaCPVentas);
    await navegar(rutaCPCobranza+'?caso=principal-y-asociados&admin',rutaCPCobranza);
    await navegar(rutaCPVentas+'?cp-normal','permitido '+rutaCPVentas);
    await navegar(rutaDashboardVentas+'?caso=principal-y-asociados','Ventas');
    result='OK '+count;
  } catch(error){
    if(caso||ventasNormal){parent.postMessage('ERROR '+error.message,location.origin);return;}
    result='ERROR '+error.message+' ('+fase+')';
  }
  mostrar();
})();
JS;

$general = $root . '/src/modulo/general/general/';
$html = preg_replace('~<script\b[^>]*>.*?</script>|<link\b[^>]*>~s', '', file_get_contents($general . 'index.html'));
$styles = file_get_contents($root . '/src/assets/styles/tokens.css') . file_get_contents($root . '/src/modulo/ventas/dashboard/dashboard.css') . file_get_contents($general . 'general.css');
$inline = '<style>' . $styles . '</style><script>' . $setup . '</script><script>'
    . file_get_contents($root . '/src/assets/js/app-sidebar.js') . '</script><script>'
    . file_get_contents($general . 'general.js') . '</script><script>' . $checks . '</script>';
file_put_contents($dir . '/fixture.html', str_replace('</body>', $inline . '</body>', $html));
$dashboard = $root . '/src/modulo/ventas/dashboard/';
$htmlDashboard = preg_replace('~<script\b[^>]*>.*?</script>|<link\b[^>]*>~s', '', file_get_contents($dashboard . 'index.html'));
$dashboardInline = str_replace(file_get_contents($general . 'general.js'),
    file_get_contents($dashboard . '../ventas-request-guard.js') . ';' . file_get_contents($dashboard . 'dashboard.js'),$inline);
file_put_contents($dir . '/dashboard.html', str_replace('</body>', $dashboardInline . '</body>', $htmlDashboard));
file_put_contents($dir . '/router.php', <<<'PHP'
<?php
$path=parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (in_array($path,['/src/modulo/general/general/index.html','/src/modulo/ventas/otra-pagina/index.html',
    '/src/modulo/ventas/clientes-prospectos/index.html','/src/modulo/cobranza/clientes-prospectos/index.html'],true)) {
    header('Content-Type: text/html; charset=utf-8');
    readfile(__DIR__ . '/fixture.html');
} elseif ($path === '/src/modulo/ventas/dashboard/index.html') {
    header('Content-Type: text/html; charset=utf-8');
    readfile(__DIR__ . '/dashboard.html');
} elseif ($path === '/src/modulo/varios/sin-acceso/index.html') {
    echo '<!doctype html><script>parent.postMessage(new URLSearchParams(location.search).get("from"),location.origin);</script>';
} else http_response_code(404);
PHP);
$socket = stream_socket_server('tcp://127.0.0.1:0');
if (!$socket) throw new RuntimeException('No se pudo reservar un puerto loopback.');
$host = stream_socket_get_name($socket, false);
fclose($socket);
$server = proc_open([PHP_BINARY,'-S',$host,$dir . '/router.php'],
    [0=>['pipe','r'],1=>['file',$dir . '/server.log','w'],2=>['file',$dir . '/server.err','w']],$pipes);
if (!is_resource($server)) throw new RuntimeException('No se pudo iniciar el servidor de prueba.');
fclose($pipes[0]);
$total = 0;
try {
    foreach ([1440, 900, 500] as $width) {
        $cmd = [$chrome,'--headless','--disable-gpu','--disable-background-networking','--no-first-run',
            '--window-size=' . $width . ',900','--virtual-time-budget=6000','--dump-dom','--user-data-dir=' . $dir . '/perfil-' . $width,
            'http://' . $host . '/src/modulo/general/general/index.html'];
        $browser = proc_open($cmd,[0=>['pipe','r'],1=>['pipe','w'],2=>['file',$dir . '/chrome-' . $width . '.log','w']],$pipes);
        if (!is_resource($browser)) throw new RuntimeException('No se pudo ejecutar el navegador.');
        fclose($pipes[0]);
        $dom = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        proc_close($browser);
        if (!preg_match('~<output id="sidebar-result">OK (\d+)</output>~',$dom,$match)) {
            file_put_contents($dir . '/dom-' . $width . '.html', $dom);
            preg_match('~<output id="sidebar-result">([^<]+)</output>~',$dom,$error);
            throw new RuntimeException(($error[1] ?? 'Sin resultado UI') . " a $width px. Logs en $dir");
        }
        echo $width . ' px, ' . $match[1] . " comprobaciones correctas.\n";
        $total += (int)$match[1];
    }
} finally {
    proc_terminate($server);
    proc_close($server);
}
echo "$total comprobaciones de sidebar correctas.\n";
