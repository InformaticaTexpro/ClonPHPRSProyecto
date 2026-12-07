<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }

$root = dirname(__DIR__);
$chrome = 'C:/Program Files/Google/Chrome/Application/chrome.exe';
if (!is_file($chrome)) $chrome = 'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe';
if (!is_file($chrome)) throw new RuntimeException('Navegador local no disponible.');
$dir = sys_get_temp_dir() . '/gicotex-venta-diferida-ui-' . bin2hex(random_bytes(6));
mkdir($dir, 0700);
$module = $root . '/src/modulo/rrhh/ventas-diferidas/';
$page = file_get_contents($module . 'index.php');
$html = substr($page, strpos($page, '<!doctype html>'));
$html = preg_replace('~<script\b[^>]*>.*?</script>|<link\b[^>]*>~s', '', $html);
$styles = file_get_contents($root . '/src/assets/styles/tokens.css')
    . file_get_contents($root . '/src/modulo/ventas/dashboard/dashboard.css')
    . file_get_contents($module . 'ventas-diferidas.css');

$setup = <<<'JS'
const q = selector => document.querySelector(selector);
const requests = [];
let statusNext = 0, registro = null, finishSearch;
let confirmacion = '';
window.confirm = texto => {confirmacion = texto; return true;};
const factura = {folio:123,nroint:456,fecha_original:'2026-09-01',cliente:'Cliente fixture',vendedor_nombre:'Ventas fixture',vendedor_codigo:'629',monto:5000};
const path = '/src/modulo/rrhh/ventas-diferidas/index.php';
const menu = {id:91,codigo:'rrhh_ventas_diferidas',nombre:'Ventas Diferidas',grupo:'RRHH',url:path,icono:'receipt',orden:8};
const escenario = new URLSearchParams(location.search).get('caso') || 'A';
const tieneCookie = ['A','B','C'].includes(escenario);
const usuario = {nombre:'Admin fixture',area:'Bodega',is_admin:true,menus:[menu]};
const semilla = {A:'sesion-local',C:'sesion-expirada',D:'sesion-local',F:'sesion-sin-permiso'}[escenario];
if (semilla) localStorage.setItem('token',semilla);
const json = (data,status = 200) => new Response(JSON.stringify(data), {status,headers:{'Content-Type':'application/json'}});
window.fetch = async (url,options) => {
  if (url === '/api/auth/me') return json({ok:true,user:usuario,allMenus:[menu]});
  if (url === '/api/auth/refresh') {
    requests.push({url,...options});
    return tieneCookie && !options.headers.Authorization
      ? json({ok:true,token:'sesion-restaurada',user:usuario}) : json({ok:false},401);
  }
  if (!url.startsWith('/api/rrhh/ventas-diferidas')) return json({ok:true});
  requests.push({url,...options});
  const bearer = options.headers.Authorization;
  if (bearer === 'Bearer sesion-sin-permiso') return json({ok:false},403);
  if (bearer ? !['Bearer sesion-local','Bearer sesion-restaurada'].includes(bearer) : !tieneCookie) return json({ok:false},401);
  if (url.includes('/facturas?')) {
    await new Promise(resolve => {finishSearch = resolve;});
    return json({ok:true,facturas:[factura]});
  }
  if (options.method === 'POST') {
    if (statusNext) return json({ok:false,error:statusNext===422?'Motivo inválido.':'detalle interno'},statusNext);
    registro = {...factura,id:88,estado:'PENDIENTE',creado_por:201,creado_en:'2026-11-20',motivo:JSON.parse(options.body).motivo};
    return json({ok:true,venta:registro});
  }
  if (options.method === 'PATCH') {
    const periodo = JSON.parse(options.body).periodo_reconocimiento;
    registro = {...registro,estado:'ACTIVADA',activado_en:'2026-12-07 16:15:00',activado_por_nombre:'Admin fixture',periodo_reconocimiento:periodo+'-01'};
    return json({ok:true,venta:registro});
  }
  const estado = new URL(url,location.origin).searchParams.get('estado');
  const filas = registro?.estado === estado ? [registro] : [];
  return json({ok:true,ventas:filas,total:filas.length,mes_actual:'2026-12'});
};
JS;
$checks = <<<'JS'
(async () => {
  let count = 0;
  const test = (value, label) => { if (!value) throw Error(label); count++; };
  const wait = async (condition) => {
    for (let i = 0; i < 100; i++) {
      if (condition()) return;
      await new Promise(resolve => setTimeout(resolve, 20));
    }
    throw Error('Tiempo de espera agotado');
  };
  const mostrar = text => document.body.append(Object.assign(document.createElement('output'),{id:'vd-result',textContent:text}));
  try {
    test(q('#contenido-ventas').hidden,'Formulario oculto antes de validar la sesión');
    if (escenario==='E' || escenario==='F') {
      await wait(() => q('#estado-acceso').textContent !== 'Verificando acceso…');
      test(q('#contenido-ventas').hidden && q('#ingresar-ventas').hidden === (escenario==='F'),'Acceso denegado sin exponer formularios');
      test(requests.length===1 && !requests.some(item => item.url.includes('/refresh')),'Sin renovación en acceso denegado');
      mostrar('OK '+count);
      return;
    }
    await wait(() => q('#ventas td') && q('#sidebarNav a[href="'+path+'"]'));
    if (escenario!=='A') {
      const renewals = requests.filter(item => item.url==='/api/auth/refresh');
      test(!q('#contenido-ventas').hidden,'Módulo abierto');
      test(renewals.length===(escenario==='D'?0:1),'Recuperación solo con cookie válida');
      test(renewals.every(item => !item.headers.Authorization && item.credentials==='same-origin'),'Refresh sin Bearer expirado');
      test(requests.at(-1).headers.Authorization === (escenario==='D'?'Bearer sesion-local':'Bearer sesion-restaurada'),'Acceso comprobado con Bearer vigente');
      mostrar('OK '+count);
      return;
    }
    test(!q('#sidebarNav a[href="'+path+'"]').classList.contains('is-locked'),'Menú de admin efectivo en sidebar');
    test(document.documentElement.scrollWidth === window.innerWidth,'Documento sin desborde horizontal');
    test(q('#contenedor-ventas').clientWidth <= q('.vd .tabla-card:last-child').clientWidth,'Tabla contenida en su panel');
    const header = q('.main-header .header-title');
    const headerStyle = getComputedStyle(header);
    test(q('.main-header').querySelectorAll('h1').length===1 && header.textContent==='Ventas Diferidas'
      && document.title==='Ventas Diferidas | TEXPRO' && headerStyle.fontSize==='16.8px'
      && headerStyle.fontWeight==='700' && headerStyle.lineHeight==='21px','Un solo título con tipografía del header global');
    test(q('#contenido-ventas .tabla-card .tabla-header .tabla-titulo') && q('#contenedor-ventas .dash-tabla')
      && q('#buscar .filtro-select') && q('#buscar .btn-buscar--ghost'),'Componentes compartidos del dashboard');
    test(matchMedia('(max-width: 600px)').matches === (q('#buscar button').offsetTop > q('#buscar input').offsetTop + q('#buscar input').offsetHeight - 1),'Búsqueda apilada solo en móvil');
    test(requests[0].headers.Authorization === 'Bearer sesion-local' && requests[0].credentials === 'same-origin','Bearer y cookie del mismo origen');
    q('#buscar input').value = '123';
    q('#buscar').requestSubmit();
    await wait(() => finishSearch);
    test(q('#buscar button').disabled && q('#buscar').getAttribute('aria-busy')==='true','Búsqueda ocupada');
    finishSearch();
    await wait(() => !q('#registrar').hidden);
    test(q('#documento').textContent.includes('Cliente fixture'),'Factura visible y seleccionada');
    const motivo = q('#registrar textarea');
    const estado = q('#estado');
    motivo.value = '  Demostración local  ';
    for (const [status, message] of [[422,'Motivo inválido'],[403,'no tiene acceso'],[500,'servicio no pudo'],[401,'Inicia sesión']]) {
      statusNext = status;
      q('#registrar').requestSubmit();
      await wait(() => !q('#registrar button').disabled);
      test(estado.dataset.tipo==='error' && estado.textContent.includes(message) && !q('#registrar').hidden,'Error manejado '+status);
    }
    statusNext = 0;
    q('#registrar').requestSubmit();
    await wait(() => q('#ventas .vd-badge') && estado.dataset.tipo==='exito');
    const body = JSON.parse(requests.filter(item => item.method==='POST').at(-1).body);
    test(body.nroint===456 && body.folio===123 && body.motivo==='Demostración local' && !('creado_por' in body),'POST de la factura seleccionada');
    test(q('#registrar').hidden && q('#ventas .vd-badge').textContent==='Pendiente' && q('#ventas').textContent.includes('Demostración local'),'Registro confirmado y bandeja actualizada');
    const tableWrap = q('#contenedor-ventas');
    test(getComputedStyle(tableWrap).overflowX==='auto' && (window.innerWidth>600 || tableWrap.scrollWidth>tableWrap.clientWidth)
      && document.documentElement.scrollWidth===window.innerWidth,'Desplazamiento horizontal limitado a la tabla');
    q('#ventas button').click();
    const selector = q('#ventas input[type="month"]');
    test(selector && selector.value==='2026-12' && selector.min==='2026-09' && selector.max==='2026-12'
      && !requests.some(item => item.method==='PATCH'),'Abrir selector sin activar');
    selector.value = '2026-11';
    selector.form.requestSubmit();
    await wait(() => q('#estado-listado').dataset.tipo==='exito');
    const patch = requests.find(item => item.method==='PATCH');
    test(patch.url.endsWith('/88/activar') && JSON.parse(patch.body).periodo_reconocimiento==='2026-11'
      && /factura 123 en noviembre.*2026/.test(confirmacion),'Confirmación y PATCH usan noviembre');
    q('.vd-filtros button[data-estado="ACTIVADA"]').click();
    await wait(() => q('#ventas .vd-badge')?.textContent==='Activada');
    const detalle = q('#ventas tr td:last-child').textContent;
    test(detalle.includes('Activada el: 07-12-2026') && /Período reconocido: noviembre.*2026/.test(detalle)
      && detalle.includes('Activada por: Admin fixture'),'Bandeja separa período, fecha real y actor');
    mostrar('OK '+count);
  } catch (error) { mostrar('ERROR '+error.message); }
})();
JS;

$scripts = implode('</script><script>', [$setup, file_get_contents($module . 'ventas-diferidas.js'), $checks]);
file_put_contents($dir . '/fixture.html', str_replace(['</head>', '</body>'],
    ['<style>' . $styles . '</style></head>', '<script>' . $scripts . '</script></body>'], $html));
copy($root . '/src/assets/js/app-sidebar.js', $dir . '/app-sidebar.js');
file_put_contents($dir . '/router.php', <<<'PHP'
<?php
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path === '/src/assets/js/inactividad.js' || $path === '/src/assets/js/app-sidebar.js') {
    header('Content-Type: application/javascript; charset=utf-8');
    // La política global se prueba aparte. Se conserva el sidebar real para validar el arranque.
    if ($path === '/src/assets/js/app-sidebar.js') readfile(__DIR__ . '/app-sidebar.js');
    return;
}
if ($path !== '/src/modulo/rrhh/ventas-diferidas/index.php') { http_response_code(404); return; }
header('Content-Type: text/html; charset=utf-8');
readfile(__DIR__ . '/fixture.html');
PHP);

$socket = stream_socket_server('tcp://127.0.0.1:0');
if (!$socket) throw new RuntimeException('No se pudo reservar un puerto local.');
$host = stream_socket_get_name($socket, false);
fclose($socket);
$server = proc_open([PHP_BINARY,'-S',$host,$dir . '/router.php'],
    [0=>['pipe','r'],1=>['file',$dir . '/server.log','w'],2=>['file',$dir . '/server.err','w']],$pipes);
if (!is_resource($server)) throw new RuntimeException('No se pudo iniciar el servidor de prueba.');
fclose($pipes[0]);
$total = 0;
try {
    foreach ([[1440,'A'],[900,'A'],[500,'A'],[900,'B'],[900,'C'],[900,'D'],[900,'E'],[900,'F']] as [$width,$caso]) {
        $run = $width . '-' . $caso;
        $cmd = [$chrome,'--headless','--disable-gpu','--disable-background-networking','--no-first-run',
            '--window-size='.$width.',900','--virtual-time-budget=6000','--dump-dom','--user-data-dir='.$dir.'/perfil-'.$run,
            'http://'.$host.'/src/modulo/rrhh/ventas-diferidas/index.php?caso='.$caso];
        $browser = proc_open($cmd,[0=>['pipe','r'],1=>['pipe','w'],2=>['file',$dir.'/chrome-'.$run.'.log','w']],$pipes);
        if (!is_resource($browser)) throw new RuntimeException('No se pudo ejecutar el navegador.');
        fclose($pipes[0]);
        $dom = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        proc_close($browser);
        if (!preg_match('~<output id="vd-result">OK (\d+)</output>~',$dom,$match)) {
            file_put_contents($dir.'/dom-'.$run.'.html',$dom);
            preg_match('~<output id="vd-result">([^<]+)</output>~',$dom,$error);
            throw new RuntimeException(($error[1] ?? 'Sin resultado UI')." a $width px, caso $caso. Logs en $dir");
        }
        echo "$width px, caso $caso, $match[1] comprobaciones correctas.\n";
        $total += (int)$match[1];
    }
} finally {
    proc_terminate($server);
    proc_close($server);
}
echo "$total comprobaciones de UI de Ventas Diferidas correctas.\n";
