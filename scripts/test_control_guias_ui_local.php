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
$xlsx = file_get_contents("$root/src/assets/js/xlsx-archive.js");
$app = file_get_contents("$page/control-guias.js");
require_once "$root/api/src/ControlGuiasService.php";
$real = ['fecha'=>'2026-12-01','estado'=>'V'];
$sii = ['fecha'=>'2026-12-01','anulada'=>0];
$cruce = json_encode(ControlGuiasService::comparar([
    $real + ['folio'=>42707,'monto'=>1], $real + ['folio'=>42708,'monto'=>100000.25],
    $real + ['folio'=>42709,'monto'=>1], $real + ['folio'=>42710,'monto'=>99994], $real + ['folio'=>42711,'monto'=>null],
], [
    $sii + ['folio'=>42707,'monto'=>0], $sii + ['folio'=>42708,'monto'=>99996],
    array_replace($sii, ['folio'=>42709,'fecha'=>'2026-12-02','monto'=>0]),
    $sii + ['folio'=>42710,'monto'=>100000], $sii + ['folio'=>42711,'monto'=>0],
], ['2026-12'=>'2026-12-15']), JSON_THROW_ON_ERROR);
$mock = <<<'JS'
const rol = new URLSearchParams(location.search).get('rol');
const menu = {id:1,codigo:'facturacion_control_guias',nombre:'Control de Guías',grupo:'Facturación',orden:3,
  url:'/src/modulo/facturacion/control-guias/index.html'};
const cargas = [{id:1,anio:2026,mes:12,fecha_captura:'2026-12-15',nombre_archivo:'Diciembre.xlsx',usuario:'Ana',
  cantidad_registros:2,vigente:1,created_at:'2026-12-15 10:25:00'}];
const vigente = {fecha:'2026-12-01',monto:1000000,estado:'Vigente'};
const guia = (folio, softland, sii, resultado) => {
  const validaciones = ['folio','fecha','estado','monto'].map(campo => {
    const valor = fuente => fuente ? campo==='folio' ? folio : fuente[campo] : null;
    const a = valor(softland), b = valor(sii);
    const coincide = softland && sii && resultado!=='pendiente_sii' ? a===b : null;
    return {campo,softland:a,sii:b,coincide,...(campo==='monto'&&coincide===false?{diferencia:a-b}:{})};
  });
  return {tipo:'guia',folio,softland,sii,resultado,corte:'2026-12-15',
    validaciones,diferencias:validaciones.filter(item=>item.coincide===false),
    anulada:[softland?.estado,sii?.estado].includes('Anulada')};
};
const filas = [
  guia(42510,vigente,vigente,'conforme'),
  {tipo:'salto',folio:42511,hasta:42512},
  guia(42513,vigente,{fecha:'2026-12-02',estado:'Anulada',monto:973000},'diferencias'),
  guia(42514,null,vigente,'solo_sii'),
  guia(42515,vigente,null,'solo_softland'),
  guia(42516,{...vigente,fecha:'2026-12-18'},null,'pendiente_sii'),
];
const previa = {cargas:[],filas:filas.filter(row=>row.tipo==='salto'||row.softland).map(row =>
  row.tipo==='salto' ? row : {...guia(row.folio,row.softland,null,'pendiente_sii'),corte:null}),
  kpi:{softland:4,sii:null,conformes:null,diferencias:null,faltantes:2,anuladas:0}};
let liberarConciliacion;
const esperaSii = new Promise(resolve=>{liberarConciliacion=resolve;});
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
  if (path.endsWith('/contexto')) return ok({hoy:'2026-12-15',toleranciaMonetaria:5});
  if (path.endsWith('/softland')) return rol==='fallo' ? new Response(JSON.stringify({
    error:'No fue posible consultar Softland. El control no puede ejecutarse porque falta una de las fuentes.'
  }),{status:503}) : ok(previa);
  if (path.endsWith('/control')) {
    if (rol==='tolerancia') return ok({...cruceTolerancia,cargas});
    await esperaSii;
    return ok(rol==='sin-carga' ? previa : {cargas,filas,kpi:{softland:4,sii:3,conformes:1,diferencias:3,faltantes:2,anuladas:1}});
  }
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
    el('cgHasta').value='2026-12-20';
    el('cgConsultar').click();
    if(rol==='tolerancia'){
      await wait(()=>!el('cgExportar').disabled);
      assert(!el('cgTolerancia').hidden && el('cgTolerancia').textContent==='Tolerancia de conciliación monetaria: ± $5 CLP por guía','Nota de tolerancia');
      assert([...el('cgKpi').querySelectorAll('strong')].map(n=>n.textContent).join('|')==='5|5|2|3|0|0','Indicadores del cruce real');
      const fila=folio=>[...el('cgFilas').rows].find(row=>row.cells[0].textContent===String(folio));
      const filtrar=valor=>{el('cgFiltro').value=valor;el('cgFiltro').dispatchEvent(new Event('change'));};
      filtrar('conformes');
      assert(el('cgFilas').rows.length===2&&!fila(42707).querySelector('button')
        &&fila(42707).cells[5].textContent==='$1'&&fila(42707).cells[6].textContent==='$0'
        &&fila(42708).cells[5].textContent==='$100.000,25','Conformes conservan importes originales');
      let capturado, descarga;
      URL.createObjectURL=blob=>{capturado=blob;return 'blob:fixture';};
      HTMLAnchorElement.prototype.click=function(){descarga=this.download;};
      const exportar=async()=>{
        el('cgExportar').click();
        assert(descarga.endsWith('.xlsx')&&capturado.type.endsWith('spreadsheetml.sheet'),'Descarga un Excel');
        const bytes=await capturado.arrayBuffer(), view=new DataView(bytes), decoder=new TextDecoder();
        for(let offset=0;view.getUint32(offset,true)===0x04034b50;){
          const size=view.getUint32(offset+18,true), length=view.getUint16(offset+26,true);
          const path=decoder.decode(new Uint8Array(bytes,offset+30,length));
          const start=offset+30+length+view.getUint16(offset+28,true);
          if(path==='xl/worksheets/sheet1.xml') return new DOMParser().parseFromString(decoder.decode(new Uint8Array(bytes,start,size)),'text/xml');
          offset=start+size;
        }
        throw Error('Hoja de conciliación ausente');
      };
      const leer=(hoja,ref)=>hoja.querySelector(`c[r="${ref}"]`)?.textContent;
      const conformes=await exportar();
      assert(conformes.querySelectorAll('row').length===3&&leer(conformes,'F2')==='1'&&leer(conformes,'G2')==='0'
        &&leer(conformes,'F3')==='100000.25'&&leer(conformes,'G3')==='99996'&&leer(conformes,'H3')==='Conforme','Excel respeta filtro y conserva montos numéricos');
      filtrar('diferencias');
      assert(el('cgFilas').rows.length===3&&fila(42711).cells[5].textContent==='—','Monto ausente se distingue del cero');
      const abrir=folio=>fila(folio).querySelector('button').click();
      const cerrar=()=>el('cgDetalle').querySelector('[data-cerrar]').click();
      abrir(42709);
      assert(el('cgDetalleFilas').rows[3].lastElementChild.textContent==='Coincide'
        &&el('cgDetalleExplicacion').querySelectorAll('li').length===1,'Modal conserva solo la diferencia de fecha');
      cerrar();
      abrir(42710);
      const delta = new Intl.NumberFormat('es-CL',{style:'currency',currency:'CLP'}).format(-6);
      assert(el('cgDetalleExplicacion').textContent.includes(delta),'Modal conserva el delta firmado fuera de tolerancia');
      cerrar();
      abrir(42711);
      assert(el('cgDetalleExplicacion').textContent.includes('No hay monto neto informado en Softland'),'Modal explica dato ausente');
      cerrar();
      const diferencias=await exportar();
      assert(diferencias.querySelectorAll('row').length===4&&leer(diferencias,'F4')===undefined
        &&leer(diferencias,'G4')==='0'&&leer(diferencias,'H4')==='Con diferencias','Excel conserva diferencia, celda vacía y cero real');
      result.textContent='OK '+checks;
      document.body.append(result);
      return;
    }
    if(rol==='fallo'){
      await wait(()=>el('cgEstado').hasAttribute('data-error'));
      assert(el('cgEstado').textContent.includes('No fue posible consultar Softland')
        &&el('cgKpi').children.length===0&&el('cgFilas').rows.length===0
        &&!peticiones.some(item=>item.path.endsWith('/control'))&&localStorage.getItem('token')==='fixture-guias','Fallo sin KPI, cruce inverso ni logout');
      el('cgAbrirHistorial').click();
      await wait(()=>el('cgHistorialFilas').rows.length===1);
      assert(el('cgHistorialFilas').textContent.includes('Diciembre.xlsx'),'La carga sigue disponible');
      result.textContent='OK '+checks;
      document.body.append(result);
      return;
    }
    await wait(()=>el('cgFilas').textContent.includes('42513'));
    assert(el('cgFilas').rows.length===5&&el('cgFilas').rows[1].textContent.includes('42511'),'Correlativo visible antes de SII');
    assert(el('cgFilas').textContent.includes('$1.000.000'),'Montos CLP completos');
    assert(el('cgEstado').textContent.includes('Consultando cargas SII')&&el('cgFilas').textContent.includes('Pendiente SII')
      &&peticiones.findIndex(item=>item.path.endsWith('/softland'))<peticiones.findIndex(item=>item.path.endsWith('/control')),
      'Softland se muestra antes de recibir conciliación SII');
    const detalle = el('cgDetalle');
    const cerrar = () => detalle.querySelector('[data-cerrar]').click();
    const abrir = folio => el('cgFilas').querySelector('button[aria-label^="Folio '+folio+':"]').click();
    liberarConciliacion();
    if(rol==='sin-carga'){
      await wait(()=>el('cgEstado').textContent.includes('No existe una carga SII'));
      assert(!el('cgEstado').hasAttribute('data-error')&&el('cgFilas').rows.length===5,'Sin carga SII mantiene guías y correlativos');
      assert([...el('cgKpi').querySelectorAll('strong')].map(node=>node.textContent).join('|')==='4|-|-|-|2|0',
        'Sin SII solo se calculan indicadores Softland');
      abrir(42516);
      assert(detalle.open&&detalle.textContent.includes('No existe una carga SII vigente para el mes'),'Detalle pendiente sin carga');
      cerrar();
      result.textContent='OK '+checks;
      document.body.append(result);
      return;
    }
    await wait(()=>el('cgFilas').rows.length===6);
    assert(el('cgVigentes').textContent.includes('Diciembre.xlsx')&&el('cgKpi').children.length===6,'Versión vigente e indicadores');
    const page=document.querySelector('.cg-page'), scroll=document.querySelector('.cg-scroll');
    assert(document.documentElement.scrollWidth<=innerWidth&&scroll.getBoundingClientRect().right<=innerWidth,
      'La tabla no genera un desborde global');
    assert(innerWidth>600||getComputedStyle(page.querySelector('form')).flexDirection==='column','Filtros adaptables');
    assert(innerWidth>600||scroll.scrollWidth>scroll.clientWidth,'Scroll horizontal contenido en móvil');
    assert(!el('cgFilas').rows[0].querySelector('button'),'El resultado conforme no requiere detalle');
    abrir(42513);
    assert(detalle.open&&detalle.querySelectorAll('li').length===3&&el('cgDetalleFilas').rows.length===4,
      'Detalle de diferencias múltiples y cuatro validaciones');
    const explicacion=el('cgDetalleExplicacion');
    assert(explicacion.textContent.includes('Vigente')&&explicacion.textContent.includes('Anulada'),'Detalle de estado');
    assert(explicacion.textContent.includes('$1.000.000')&&explicacion.textContent.includes('$973.000')
      &&explicacion.textContent.includes('$27.000'),'Detalle de montos con diferencia al peso');
    assert(explicacion.textContent.includes('01-12-2026')&&explicacion.textContent.includes('02-12-2026'),'Detalle de fechas');
    const rect=detalle.getBoundingClientRect();
    assert(innerWidth===Number(new URLSearchParams(location.search).get('ancho'))&&rect.width<=560
      &&rect.left>0&&rect.right<innerWidth&&rect.bottom<innerHeight&&Math.abs(rect.left+rect.right-innerWidth)<=2,
      'Modal compacto dentro de la ventana '+JSON.stringify({innerWidth,innerHeight,rect}));
    assert(detalle.querySelector('.cg-scroll').scrollWidth===detalle.querySelector('.cg-scroll').clientWidth,
      'Tabla de detalle cabe con montos completos');
    cerrar();
    assert(!detalle.open,'El botón Cerrar cierra el modal');
    abrir(42514);
    assert(detalle.open&&explicacion.textContent.includes('dentro del rango consultado'),'Detalle inverso SII a Softland');
    detalle.dispatchEvent(new MouseEvent('click',{clientX:1,clientY:1}));
    assert(!detalle.open,'Clic sobre el fondo cierra el modal');
    abrir(42515);
    assert(detalle.open&&explicacion.textContent.includes('cubre hasta el 15-12-2026'),'Detalle de folio ausente dentro del corte');
    cerrar();
    abrir(42516);
    assert(detalle.open&&explicacion.textContent.includes('18-12-2026')&&explicacion.textContent.includes('15-12-2026')
      &&el('cgDetalleFilas').textContent.includes('Sin verificar'),'Detalle de pendiente posterior al corte');
    cerrar();
    for(const [filtro,cantidad] of [['conformes',1],['diferencias',3],['faltantes',3],['anuladas',1],['pendiente_sii',1],['todas',6]]){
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
file_put_contents("$dir/page.html",str_replace('</body>',"<style>$styles</style><script>const cruceTolerancia=$cruce;$mock</script><script>$sidebar</script><script>$xlsx</script><script>$app</script><script>$checks</script></body>",$html));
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
        [1440,'denegado'],[1440,'expirado'],[1440,'renovar'],[1440,'fallo'],[1440,'sin-carga'],[1440,'tolerancia']] as [$width,$rol]) {
        $url="http://$host/src/modulo/facturacion/control-guias/index.html?rol=$rol&ancho=$width";
        $anchoVentana = $width + 16; // Chrome en Windows descuenta el marco del ancho de la ventana.
        $proc=proc_open([$chrome,'--headless','--disable-gpu','--disable-background-networking','--no-first-run',
            "--window-size=$anchoVentana,900",'--virtual-time-budget=8000','--dump-dom',"--user-data-dir=$dir/profile-$width-$rol",$url],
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
