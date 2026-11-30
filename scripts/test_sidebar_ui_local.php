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
const pendiente = new Promise(resolve=>{liberarSesion=resolve;});
const menu = (id,codigo,nombre,grupo,url) => ({id,codigo,nombre,grupo,url,icono:'receipt',orden:id});
const menus = [menu(5,'general','General','General',original),
  menu(1,'bodega_devoluciones','Recepciones de devoluciones de clientes','Bodega','/src/modulo/bodega/devoluciones/index.html'),
  menu(2,'facturacion_devoluciones','Devoluciones','Facturación','/src/modulo/facturacion/devoluciones/index.html'),
  menu(3,'laboratorio_devoluciones','Devoluciones','Laboratorio',lab)];
const bloqueado = menu(4,'cobranza_clientes_prospectos','Solicitudes C&P','Cobranza','/src/modulo/cobranza/clientes-prospectos/index.html');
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
    const data = {ok:true,user:{nombre:'Ana Prueba',area:'Laboratorio',menus},allMenus:[...menus,bloqueado]};
    return new Response(JSON.stringify(data),{headers:{'Content-Type':'application/json'}});
  }
  return new Response('{}',{headers:{'Content-Type':'application/json'}});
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
  let count=0,result;
  try {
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
    result='OK '+count;
  } catch(error){result='ERROR '+error.message+' ('+original+')';}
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
file_put_contents($dir . '/router.php', <<<'PHP'
<?php
if ($_SERVER['REQUEST_URI'] === '/src/modulo/general/general/index.html') {
    header('Content-Type: text/html; charset=utf-8');
    readfile(__DIR__ . '/fixture.html');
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
