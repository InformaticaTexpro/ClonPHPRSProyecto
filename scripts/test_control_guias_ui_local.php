<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit(2);
$root = dirname(__DIR__);
$chrome = 'C:/Program Files/Google/Chrome/Application/chrome.exe';
$dir = sys_get_temp_dir().'/control-guias-ui-'.bin2hex(random_bytes(5));
mkdir($dir,0700);
$page = "$root/src/modulo/facturacion/control-guias";
$html = preg_replace('~<script\b[^>]*>.*?</script>|<link\b[^>]*>~s','',file_get_contents("$page/index.html"));
$styles = file_get_contents("$root/src/assets/styles/tokens.css")
    .file_get_contents("$root/src/modulo/ventas/dashboard/dashboard.css").file_get_contents("$page/control-guias.css");
$sidebar = file_get_contents("$root/src/assets/js/app-sidebar.js");
$app = file_get_contents("$page/control-guias.js");
$mock = <<<'JS'
const rol = new URLSearchParams(location.search).get('rol');
const menu = {id:1,codigo:'facturacion_control_guias',nombre:'Control de Guías',grupo:'Facturación',orden:3,
  url:'/src/modulo/facturacion/control-guias/index.html'};
const cargas = [{id:1,anio:2026,mes:12,fecha_captura:'2026-12-15',nombre_archivo:'Diciembre.xlsx',usuario:'Ana',
  cantidad_registros:2,vigente:1,created_at:'2026-12-15 10:25:00'}];
const vigente = {fecha:'2026-12-01',monto:1000000,estado:'Vigente'};
const filas = [
  {tipo:'guia',folio:42510,softland:vigente,sii:vigente,diferencias:[],anulada:false},
  {tipo:'salto',folio:42511,hasta:42512},
  {tipo:'guia',folio:42513,softland:vigente,sii:{...vigente,estado:'Anulada',monto:0},
    diferencias:['Estado diferente','Monto diferente'],anulada:true},
  {tipo:'guia',folio:42514,softland:null,sii:vigente,diferencias:['Existe en SII pero no en Softland'],anulada:false},
];
const peticiones=[];
localStorage.setItem('token','fixture-guias');
window.fetch = async (url, options={}) => {
  const path = new URL(url,location.origin).pathname;
  const ok = data => new Response(JSON.stringify({ok:true,...data}));
  if (path==='/api/auth/me') return ok({user:{nombre:'Ana',is_admin:Number(['admin','renovar'].includes(rol)),
    menus:['sin','admin','renovar'].includes(rol)?[]:[menu]},allMenus:[menu]});
  if (path==='/api/auth/refresh') {
    if (options.headers?.Authorization) throw new Error('La recuperación debe usar la cookie');
    return rol==='renovar' ? ok({token:'fixture-renovado'}) : new Response('{}',{status:401});
  }
  if (path==='/api/auth/logout') throw new Error('Logout inesperado');
  if (!path.startsWith('/api/control-guias/')) return ok({});
  peticiones.push({path,options});
  if (['sin','denegado'].includes(rol)) return new Response('{}',{status:403});
  if (rol==='expirado'||(rol==='renovar'&&localStorage.getItem('token')!=='fixture-renovado')) return new Response('{}',{status:401});
  if (path.endsWith('/contexto')) return ok({hoy:'2026-12-15'});
  if (path.endsWith('/control')) return rol==='fallo' ? new Response(JSON.stringify({
    error:'No fue posible consultar Softland. El control no puede ejecutarse porque falta una de las fuentes.'
  }),{status:503}) : ok({cargas,filas,kpi:{softland:2,sii:3,conformes:1,diferencias:2,faltantes:2,anuladas:1}});
  if (options.method==='POST') {
    if (options.body.get('archivo')?.name!=='SII.xlsx' || options.body.get('fechaCaptura')!=='2026-12-15') {
      return new Response(JSON.stringify({error:'Multipart incorrecto'}),{status:422});
    }
    return ok({carga:{...cargas[0],id:2}});
  }
  return ok({cargas});
};
JS;
$checks = <<<'JS'
(async()=>{
  const el=id=>document.getElementById(id);
  const result=document.createElement('output');
  result.id='cg-test';
  let checks=0;
  const assert=(ok,label)=>{if(!ok)throw new Error(label);checks++;};
  const wait=async(fn)=>{
    for(let i=0;i<80;i++){if(fn())return;await new Promise(resolve=>setTimeout(resolve,20));}
    throw new Error('Tiempo agotado tras '+checks);
  };
  try{
    if(['sin','denegado','expirado'].includes(rol)) return;
    await wait(()=>!el('cgConsultar').disabled);
    assert(el('sidebarNav').querySelector('a[href="'+menu.url+'"]'),'Menú Facturación habilitado');
    assert(el('cgDesde').value==='2026-12-01'&&el('cgHasta').value==='2026-12-15','Período inicial');
    el('cgConsultar').click();
    if(rol==='fallo'){
      await wait(()=>el('cgEstado').hasAttribute('data-error'));
      assert(el('cgEstado').textContent.includes('No fue posible consultar Softland')
        &&el('cgKpi').children.length===0&&localStorage.getItem('token')==='fixture-guias','Fallo sin KPI ni logout');
      el('cgAbrirHistorial').click();
      await wait(()=>el('cgHistorialFilas').rows.length===1);
      assert(el('cgHistorialFilas').textContent.includes('Diciembre.xlsx'),'La carga sigue disponible');
      result.textContent='OK '+checks;
      document.body.append(result);
      return;
    }
    await wait(()=>el('cgFilas').textContent.includes('42513'));
    assert(el('cgFilas').rows.length===4&&el('cgFilas').rows[1].textContent.includes('42511'),'Correlativo entre las guías');
    assert(el('cgFilas').textContent.includes('$1.000.000'),'Montos CLP completos');
    assert(el('cgVigentes').textContent.includes('Diciembre.xlsx')&&el('cgKpi').children.length===6,'Versión vigente e indicadores');
    const page=document.querySelector('.cg-page'), scroll=document.querySelector('.cg-scroll');
    assert(document.documentElement.scrollWidth<=innerWidth&&scroll.getBoundingClientRect().right<=innerWidth,
      'La tabla no genera un desborde global');
    assert(innerWidth>600||getComputedStyle(page.querySelector('form')).flexDirection==='column','Filtros adaptables');
    assert(innerWidth>600||scroll.scrollWidth>scroll.clientWidth,'Scroll horizontal contenido en móvil');
    const detalle=el('cgFilas').querySelector('details');
    detalle.querySelector('summary').click();
    assert(detalle.open&&detalle.querySelectorAll('li').length===2,'Detalle de diferencias múltiples');
    for(const [filtro,cantidad] of [['conformes',1],['diferencias',2],['faltantes',2],['anuladas',1],['todas',4]]){
      el('cgFiltro').value=filtro;
      el('cgFiltro').dispatchEvent(new Event('change'));
      assert(el('cgFilas').rows.length===cantidad,'Filtro '+filtro);
    }
    el('cgAbrirHistorial').click();
    await wait(()=>el('cgHistorialFilas').rows.length===1);
    assert(el('cgHistorial').open&&el('cgHistorialFilas').textContent.includes('Vigente'),'Historial de solo lectura');
    el('cgHistorial').querySelector('button').click();
    el('cgAbrirCarga').click();
    const archivo=new DataTransfer();
    archivo.items.add(new File(['fixture'],'SII.xlsx'));
    el('cgFormularioCarga').elements.archivo.files=archivo.files;
    el('cgGuardar').click();
    await wait(()=>!el('cgCarga').open&&!el('cgGuardar').disabled);
    assert(peticiones.some(item=>item.options.method==='POST'&&item.options.body instanceof FormData)
      &&peticiones.filter(item=>item.path.endsWith('/control')).length===2,'Carga multipart vuelve a consultar el período');
    assert(localStorage.getItem('token')===(rol==='renovar'?'fixture-renovado':'fixture-guias'),'La sesión sigue activa');
    result.textContent='OK '+checks;
  } catch(error){ result.textContent='ERROR '+error.message; }
  document.body.append(result);
})();
JS;
file_put_contents("$dir/page.html",str_replace('</body>',"<style>$styles</style><script>$mock</script><script>$sidebar</script><script>$app</script><script>$checks</script></body>",$html));
file_put_contents("$dir/router.php", <<<'PHP'
<?php
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
header('Content-Type: text/html; charset=utf-8');
if ($path === '/src/modulo/facturacion/control-guias/index.html') readfile(__DIR__.'/page.html');
elseif ($path === '/src/modulo/varios/sin-acceso/index.html') {
    $from = $_GET['from'] ?? '';
    if ($from === '/src/modulo/facturacion/control-guias/index.html') {
        echo "<output id='cg-test'></output><script>document.getElementById('cg-test').textContent="
            . "localStorage.getItem('token')==='fixture-guias'?'OK 1':'ERROR token eliminado';</script>";
    }
} elseif ($path === '/src/modulo/varios/login/index.php') {
    echo '<output id="cg-test">'.(($_GET['session'] ?? '') === 'expired' ? 'OK 1' : 'ERROR autenticación').'</output>';
} else http_response_code(404);
PHP);
$socket = stream_socket_server('tcp://127.0.0.1:0');
if (!$socket) throw new RuntimeException('No se pudo iniciar el servidor local.');
$host = stream_socket_get_name($socket,false);
fclose($socket);
$server = proc_open([PHP_BINARY,'-S',$host,"$dir/router.php"], [0=>['pipe','r'],1=>['file',"$dir/server.log",'w'],2=>['file',"$dir/server.log",'a']],$pipes);
if (!is_resource($server)) throw new RuntimeException('No se pudo iniciar el servidor local.');
fclose($pipes[0]);
$total = 0;
try {
    foreach ([[1440,'admin'],[900,'permiso'],[500,'permiso'],[1440,'sin'],
        [1440,'denegado'],[1440,'expirado'],[1440,'renovar'],[1440,'fallo']] as [$width,$rol]) {
        $url="http://$host/src/modulo/facturacion/control-guias/index.html?rol=$rol";
        $proc=proc_open([$chrome,'--headless','--disable-gpu','--disable-background-networking','--no-first-run',
            "--window-size=$width,900",'--virtual-time-budget=8000','--dump-dom',"--user-data-dir=$dir/profile-$width-$rol",$url],
            [1=>['pipe','w'],2=>['file',"$dir/chrome.log",'a']],$browser);
        $dom=stream_get_contents($browser[1]);
        fclose($browser[1]);
        proc_close($proc);
        if (!preg_match('~<output id="cg-test">OK (\d+)</output>~',$dom,$match)) {
            file_put_contents("$dir/error-$width-$rol.html",$dom);
            preg_match('~<output id="cg-test">([^<]*)</output>~',$dom,$error);
            throw new RuntimeException(($error[1]??'Sin resultado')." ($width, $rol) en $dir");
        }
        $total+=(int)$match[1];
        echo "$width px / $rol: $match[1] comprobaciones.\n";
    }
} finally {
    proc_terminate($server);
    proc_close($server);
}
echo "OK $total comprobaciones UI de Control de Guías.\n";
