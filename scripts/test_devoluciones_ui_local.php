<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }

$raiz = dirname(__DIR__);
$dir = $raiz . '/src/modulo/facturacion/devoluciones';
$html = file_get_contents($dir . '/index.html');
$css = file_get_contents($dir . '/devoluciones.css');
$js = file_get_contents($dir . '/devoluciones.js');
$fuentes = $html . $css . $js;
$comprobaciones = 0;

function comprobarUi(bool $valor, string $nombre): void
{
    global $comprobaciones;
    if (!$valor) throw new RuntimeException("Fallo UI: $nombre");
    $comprobaciones++;
}

$esperado = [
    'existe HTML' => is_file($dir . '/index.html'),
    'existe CSS' => is_file($dir . '/devoluciones.css'),
    'existe JS' => is_file($dir . '/devoluciones.js'),
    'sin dependencia de la maqueta' => !str_contains($js, './demo/'),
    'sin fixture Softland' => !str_contains($fuentes, 'facturas-softland.local.js'),
    'sin datos ficticios de DEV' => !preg_match('/DEV-DEMO|facturaEjemplo|const ejemplos/i', $js),
    'sin persistencia comercial local' => !preg_match('/(?:localStorage|sessionStorage)\.(?:setItem|removeItem|clear)|indexedDB/', $js),
    'API de Devoluciones' => str_contains($js, "'/api/devoluciones'"),
    'búsqueda Factura y Guía' => str_contains($html, 'Buscar en Softland') && str_contains($html, 'value="FACTURA"') && str_contains($html, 'value="GUIA"'),
    'selector de tipo' => str_contains($html, '<select name="tipo">'),
    'folio' => str_contains($html, 'name="folio"'),
    'bodega opcional' => str_contains($html, 'Bodega (opcional)'),
    'estados separados' => str_contains($js, "flujo('Estado comercial'") && str_contains($js, "flujo('Estado físico'"),
    'tabla de productos' => str_contains($html, 'id="productos"'),
    'catálogo de motivos' => str_contains($js, 'catalogos.motivos'),
    'catálogo de responsabilidades' => str_contains($js, 'catalogos.responsabilidades'),
    'sin campo de envase' => !str_contains($fuentes, 'Envase'),
    'recepción fuera de creación' => !str_contains($html, 'persona_entrega') && str_contains($js, 'name="persona_entrega"'),
    'registrar recepción' => str_contains($js, 'Registrar recepción'),
    'movimientos' => str_contains($js, "movimientos: 'Movimientos'"),
    'guía de entrada' => str_contains($js, 'Guía de Entrada Softland'),
    'resoluciones' => str_contains($js, "resoluciones: 'Resoluciones'"),
    'NC por ítem' => str_contains($js, 'disponible_resolucion') && str_contains($js, 'devolucion_item_id: input.dataset.item'),
    'anulación completa' => str_contains($js, 'ANULAR_GUIA') && str_contains($js, 'DOCUMENTO_COMPLETO'),
    'Calidad informativa' => str_contains($js, 'La evaluación estructurada de Control de Calidad') && !preg_match('/Bajo parámetros|Fuera de parámetros|Cuarentena/', $fuentes),
    'adjuntos reales' => str_contains($js, 'new FormData()') && str_contains($js, 'Descargar'),
    'historial real' => str_contains($js, "'/historial'"),
    'sin etiqueta de maqueta' => !str_contains($fuentes, 'MAQUETA LOCAL'),
    'sin etiqueta de demostración' => !str_contains($fuentes, 'DEMO'),
    'sin simulador' => !str_contains($fuentes, 'Simular respaldo'),
    'sin reinicio de datos' => !str_contains($fuentes, 'Reiniciar datos'),
    'UTF-8 sin mojibake' => mb_check_encoding($fuentes, 'UTF-8') && !preg_match('/Ã|Â|â€”/', $fuentes),
    'sidebar central' => str_contains($html, 'app-sidebar.js'),
    'sin catálogo paralelo' => !preg_match('/const (?:MENUS|CATALOGO_MODULOS)|sidebarNav.*innerHTML/i', $js),
    'escritorio, tablet y móvil' => str_contains($css, 'repeat(3, minmax(0, 1fr))') && str_contains($css, 'max-width: 1200px')
        && str_contains($css, 'max-width: 560px') && str_contains($css, 'minmax(0, 1fr)'),
];
foreach ($esperado as $nombre => $valor) comprobarUi($valor, $nombre);
echo "$comprobaciones comprobaciones de archivos correctas.\n";

$navegador = 'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe';
if (!is_file($navegador)) $navegador = 'C:/Program Files/Google/Chrome/Application/chrome.exe';
if (!is_file($navegador)) throw new RuntimeException('No hay navegador local disponible.');

$prueba = <<<'JS'
const el = id => document.getElementById(id);
const solicitud = {id: 9, numero:'DEV-TEST-1', fecha:'2026-11-26', tipo_documento_origen:'FACTURA', folio_origen:'100',
  cliente_nombre:'Empresa <script>', vendedor_nombre:'Vendedora prueba', responsable_nombre:'Usuario prueba', estado_comercial:'BORRADOR',
  estado_fisico:'NO_RECIBIDO', creado_por_nombre:'Usuario prueba', ejecutivo_nombre:'Usuario prueba', acciones_permitidas:['editar_borrador','solicitar_respaldo','revisar']};
const linea = {linea_origen:2, codigo_producto:'B', descripcion_producto:'Producto B', unidad:'UN', cantidad_documento:'10.0000', cantidad_disponible:'10.0000'};
const origen = {tipo_documento_origen:'FACTURA', folio_origen:'100', bodega_origen:'01', ...solicitud, lineas:[
  {...linea,linea_origen:1,codigo_producto:'A'}, linea, {...linea,linea_origen:3,codigo_producto:'C'},
]};
const item = {id:13, ...linea, cantidad_solicitada:'10.0000', cantidad_recibida:'0.0000', pendiente_recepcion:'10.0000',
  cantidad_movida:'0.0000', disponible_movimiento:'0.0000', cantidad_resuelta:'0.0000', disponible_resolucion:'0.0000',
  motivo_id:1, origen_responsabilidad_id:1, requiere_calidad:0, estado:'PENDIENTE'};
const cat = {motivos:[{id:1,nombre:'Motivo de prueba'}], responsabilidades:[{id:1,nombre:'No determinado',codigo:'NO_DETERMINADO'}],
  destinos:[{id:1,codigo:'BOD102',nombre:'Bodega 102'},{id:2,codigo:'PNC',nombre:'Producto No Conforme'}],
  resoluciones:[{id:1,codigo:'NOTA_CREDITO',nombre:'Nota de crédito',aplica_factura:1,requiere_documento:1},
    {id:2,codigo:'REENVIO',nombre:'Reenvío',aplica_factura:1,requiere_documento:1},
    {id:3,codigo:'ANULAR_GUIA',nombre:'Anulación de guía',aplica_guia:1,requiere_documento:0}]};
let respuestaAcceso = 200, cabecera = null, movimientos = [], recepciones = [], resoluciones = [], ultima = null, lecturasDetalle = 0;
window.fetch = async (url, options) => {
  const ruta = new URL(url, 'http://localhost').pathname.replace('/api/devoluciones','');
  const payload = options.body ? JSON.parse(options.body) : null;
  let datos, resumen;
  if (ruta === '/contexto') {
    if (respuestaAcceso !== 200) return new Response(JSON.stringify({ok:false}),{status:respuestaAcceso});
    datos = {catalogos:cat, puede_crear:true, ejecutivos:[]};
  } else if (ruta === '/documentos') datos = origen;
  else if (!ruta && options.method === 'GET') {
    datos = cabecera ? [cabecera] : [];
    resumen = {total:datos.length,facturacion:datos.length,respaldo:0,recepcion:0,movimiento:0,resolucion:0};
  } else if (!ruta && options.method === 'POST') {
    ultima = payload;
    cabecera = solicitud;
    datos = solicitud;
  } else if (ruta === '/9') {
    lecturasDetalle++;
    datos = {...cabecera, items:[item], respaldos:[], resoluciones};
  } else if (ruta === '/9/recepciones' && options.method === 'POST') {
    ultima = payload;
    const ahora = Number(item.cantidad_recibida) + payload.items[0].cantidad;
    item.cantidad_recibida = String(ahora);
    item.pendiente_recepcion = String(10-ahora);
    item.disponible_movimiento = item.cantidad_recibida;
    item.disponible_resolucion = item.cantidad_recibida;
    cabecera.estado_fisico = ahora === 10 ? 'RECIBIDO' : 'RECEPCION_PARCIAL';
    recepciones.push({secuencia:recepciones.length+1,items:payload.items,estado:ahora===10?'COMPLETA':'PARCIAL'});
    datos = cabecera;
  } else if (ruta === '/9/movimientos' && options.method === 'POST') {
    ultima = payload;
    item.cantidad_movida = String(Number(item.cantidad_movida) + payload.items[0].cantidad);
    item.disponible_movimiento = String(Number(item.cantidad_recibida) - Number(item.cantidad_movida));
    if (String(payload.destino_fisico_id)==='2') item.requiere_calidad=1;
    movimientos.push({...payload, secuencia:movimientos.length+1, estado:'REGISTRADO',documento_tipo:'GUIA_ENTRADA'});
    datos = cabecera;
  } else if (ruta === '/9/resolucion') {
    ultima = payload;
    resoluciones.push({...payload, items:payload.items, documento_folio:payload.resolucion_documento_folio, estado:'ACTIVA'});
    item.cantidad_resuelta = String(Number(item.cantidad_resuelta) + payload.items[0].cantidad);
    item.disponible_resolucion = String(Number(item.cantidad_recibida) - Number(item.cantidad_resuelta));
    if (Number(item.disponible_resolucion)===0) cabecera.estado_comercial='RESUELTA';
    datos = cabecera;
  } else if (ruta === '/9/recepciones') datos = recepciones;
  else if (ruta === '/9/movimientos') datos = movimientos;
  else if (['/9/adjuntos','/9/historial'].includes(ruta)) datos = [];
  else throw new Error('Ruta inesperada: '+ruta);
  return new Response(JSON.stringify({ok:true,datos,resumen}),{status:200,headers:{'Content-Type':'application/json'}});
};
JS;

$asserts = <<<'JS'
(async () => {
  let n=0;
  const q = s => document.querySelector(s);
  const verificar = (v,m) => {if(!v) throw Error(m);n++;};
  const esperar = async (f,m) => {for(let i=0;i<80;i++){if(f())return;await new Promise(r=>setTimeout(r,20));}throw Error(m);};
  const cambiar = (s,v) => {const e=q(s);e.value=v;e.dispatchEvent(new Event('change',{bubbles:true}));};
  const abrir = accion => q('[data-accion="'+accion+'"]').click();
  const enviar = () => el('form-accion').requestSubmit();
  const abrirFila = async () => {q('[data-dev]').click();await esperar(()=>!el('detalle-contenido').hidden,'detalle');};
  let salida;
  try {
    await esperar(()=>!el('bandeja').hidden && el('resultados').textContent,'bandeja');
    verificar(!el('nueva').hidden && el('indicadores').children.length===5,'contexto y KPI');
    el('nueva').click();q('[name=folio]').value='100';el('buscar-documento').requestSubmit();
    await esperar(()=>!el('formulario').hidden,'resultado Softland');
    verificar(el('productos').rows.length===3 && el('documento-encontrado').textContent.includes('01'),'bodega y tres líneas');
    verificar(!el('documento-encontrado').querySelector('script'),'texto de API escapado');
    q('[data-linea="2"] [data-cantidad]').value='10';q('[data-linea="2"] [data-motivo]').value='1';
    q('[value=borrador]').click();await esperar(()=>el('titulo-detalle').textContent===solicitud.numero,'guardar');
    verificar(ultima.items.length===1 && ultima.items[0].linea_origen==='2' && ultima.items[0].cantidad_solicitada===10,'solo B en payload');
    verificar(el('flujos').querySelectorAll('[aria-current]').length===2,'dos estados independientes');
    verificar(!q('[data-accion=autorizar]'),'permiso de backend para acciones');
    el('tab-productos').click();el('tab-productos').dispatchEvent(new KeyboardEvent('keydown',{key:'ArrowRight',bubbles:true}));
    verificar(el('tab-respaldo').getAttribute('aria-selected')==='true','tabs por teclado');
    cabecera.estado_comercial='AUTORIZADA';cabecera.acciones_permitidas=['registrar_recepcion','registrar_movimiento','registrar_resolucion'];
    q('#detalle [data-bandeja]').click();await esperar(()=>q('[data-dev]'),'retorno');await abrirFila();
    const paso = async (accion, valor, pestaña) => {
      const lecturas=lecturasDetalle;abrir(accion);q('#form-accion [data-item]').value=valor;enviar();
      await esperar(()=>lecturasDetalle>lecturas && !el('detalle-contenido').hidden,'recarga '+pestaña);
      verificar(el('tab-'+pestaña).getAttribute('aria-selected')==='true','pestaña '+pestaña);
    };
    await paso('registrar_recepcion','4','recepciones');
    verificar(el('flujos').textContent.includes('Recepción parcial'),'recepción parcial');
    el('tab-productos').click();verificar(el('panel-detalle').textContent.includes('4 / 10'),'recibido / solicitado');
    await paso('registrar_recepcion','6','recepciones');
    verificar(el('panel-detalle').textContent.includes('Recepción 2'),'dos recepciones independientes');
    for(const [destino, guia, cantidad] of [['1','1001','6'],['2','1002','4']]){
      abrir('registrar_movimiento');cambiar('[name=destino_fisico_id]',destino);
      verificar(q('[name=documento_folio]').required,'guía obligatoria '+destino);
      if(destino==='2') {q('[name=bodega_destino]').value='99';verificar(!el('aviso-pnc').hidden,'aviso PNC visible');}
      q('[name=documento_folio]').value=guia;q('#form-accion [data-item]').value=cantidad;enviar();
      await esperar(()=>!el('modal-accion').open && !el('detalle-contenido').hidden && el('panel-detalle').textContent.includes(guia),'movimiento '+guia);
    }
    verificar(el('panel-detalle').textContent.includes('1001')&&el('panel-detalle').textContent.includes('1002'),'guías separadas');
    el('tab-calidad').click();verificar(el('panel-detalle').textContent.includes('Producto B')&&!el('panel-detalle').querySelector('input'),'Calidad informativa');
    for(const [tipo, cantidad, folio] of [['1','4','5001'],['2','6','5002']]){
      abrir('registrar_resolucion');cambiar('[name=resolucion_tipo_id]',tipo);
      q('[name=resolucion_documento_folio]').value=folio;q('#form-accion [data-item]').value=cantidad;enviar();
      await esperar(()=>!el('detalle-contenido').hidden && el('panel-detalle').textContent.includes(folio),'resolución '+folio);
      verificar(ultima.items.length===1 && ultima.items[0].cantidad===Number(cantidad),'resolución por cantidad');
    }
    verificar(el('panel-detalle').textContent.includes('Reenvío')&&el('panel-detalle').textContent.includes('Nota de crédito'),'resoluciones independientes');
    verificar(el('flujos').textContent.includes('Resuelta'),'estado vuelve de API');
    const w=innerWidth;
    verificar(w>1200 || document.documentElement.scrollWidth===document.documentElement.clientWidth,'sin overflow global en móvil');
    for (const status of [403,401]) {
      respuestaAcceso=status;
      el('reintentar-acceso').click();
      await esperar(()=>!el('puerta').hidden && el('enlace-acceso').getAttribute('href').includes(status===401?'login':'sin-acceso'),'error de acceso '+status);
      verificar(el('bandeja').hidden && el('detalle').hidden,'contenido protegido permanece oculto');
    }
    salida='OK '+n;
  } catch(e) { salida='ERROR '+e.message; }
  const prueba = document.createElement('output');prueba.id='resultado-prueba';prueba.textContent=salida;document.body.append(prueba);
})();
JS;

$temp = sys_get_temp_dir() . '/gicotex-devoluciones-ui-' . bin2hex(random_bytes(6));
mkdir($temp, 0700);
$html = preg_replace('~<script\b[^>]*>.*?</script>|<link\b[^>]*>~s', '', $html);
$tokens = file_get_contents($raiz . '/src/assets/styles/tokens.css');
$dashboard = file_get_contents($raiz . '/src/modulo/ventas/dashboard/dashboard.css');
$fact = file_get_contents($raiz . '/src/modulo/facturacion/facturacion/facturacion.css');
$insercion = "<style>$tokens$dashboard$fact$css</style><script>$prueba</script><script type=\"module\">$js</script>";
$insercion .= '<script type="module">' . $asserts . '</script>';
$path = $temp . '/devoluciones.html';
file_put_contents($path, str_replace('</body>', $insercion . '</body>', $html));

foreach ([1440, 900, 500] as $ancho) {
    $args = [$navegador,'--headless','--window-size=' . $ancho . ',900','--disable-gpu','--disable-background-networking',
        '--disable-extensions','--no-first-run','--dump-dom','--virtual-time-budget=8000','--user-data-dir=' . $temp . '/perfil-' . $ancho,
        'file:///' . str_replace('\\','/',$path)];
    $proc = proc_open($args, [0=>['pipe','r'],1=>['pipe','w'],2=>['file',$temp . '/navegador-' . $ancho . '.log','w']], $canales);
    if (!is_resource($proc)) throw new RuntimeException('No se pudo abrir el navegador local.');
    fclose($canales[0]);
    $salida = stream_get_contents($canales[1]);
    fclose($canales[1]);
    proc_close($proc);
    if (!preg_match('~<output id="resultado-prueba">([^<]+)~', $salida, $match)) {
        throw new RuntimeException("El navegador no devolvió resultado. Registro en $temp");
    }
    echo "$ancho px: {$match[1]}\n";
    if (!str_starts_with($match[1], 'OK ')) exit(1);
    $comprobaciones += (int)substr($match[1], 3);
}
echo "$comprobaciones comprobaciones UI correctas.\n";
