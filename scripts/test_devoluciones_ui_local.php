<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }

$raiz = dirname(__DIR__);
$dir = $raiz . '/src/modulo/facturacion/devoluciones';
$html = file_get_contents($dir . '/index.html');
$css = file_get_contents($dir . '/devoluciones.css');
$js = file_get_contents($dir . '/devoluciones.js');
$entrada = file_get_contents($dir . '/entrada.js');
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
    'entrada de Facturación' => str_contains($html, 'data-devoluciones-contexto="facturacion"')
        && str_contains($html, 'devoluciones.js') && str_contains($html, 'devoluciones.css'),
    'carga central de estructura y JS' => str_contains($entrada, "new URL('index.html', import.meta.url)")
        && str_contains($entrada, "import('./devoluciones.js')") && str_contains($entrada, 'app-sidebar.js'),
    'columna Gestión pendiente' => str_contains($html, '>Gestión pendiente</th>') && !str_contains($fuentes, 'Responsable actual'),
    'sin NroInt visible' => !preg_match('/nro_?int/i', $fuentes),
    'relación como selector' => str_contains($js, '<select name="relacion_entrega">'),
    'Calidad muestra cantidad PNC' => str_contains($js, 'cantidad(i.cantidad_pnc)') && str_contains($js, 'Cantidad PNC'),
    'sin dependencia de la maqueta' => !str_contains($js, './demo/'),
    'sin fixture Softland' => !str_contains($fuentes, 'facturas-softland.local.js'),
    'sin datos ficticios de DEV' => !preg_match('/DEV-DEMO|facturaEjemplo|const ejemplos/i', $js),
    'sin persistencia comercial local' => !preg_match('/(?:localStorage|sessionStorage)\.(?:setItem|removeItem|clear)|indexedDB/', $js),
    'API de Devoluciones' => str_contains($js, "'/api/devoluciones'"),
    'búsqueda Factura y Guía' => str_contains($html, 'Buscar en Softland') && str_contains($html, 'value="FACTURA"') && str_contains($html, 'value="GUIA"'),
    'selector de tipo' => str_contains($html, '<select name="tipo">'),
    'folio' => str_contains($html, 'name="folio"'),
    'bodega opcional' => str_contains($html, 'Bodega (opcional)'),
    'estados separados' => str_contains($js, 'Estado comercial') && str_contains($js, 'Estado físico'),
    'progreso y acciones desde API' => str_contains($js, 'estadoProceso(detalle.proceso)')
        && str_contains($js, 'acciones_actuales: actuales') && str_contains($js, 'siguiente_accion: siguiente'),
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
foreach (['ventas', 'bodega', 'laboratorio'] as $area) {
    $shell = file_get_contents("$raiz/src/modulo/$area/devoluciones/index.html");
    comprobarUi(str_contains($shell, "data-devoluciones-contexto=\"$area\""), "entrada de $area");
    comprobarUi(str_contains($shell, '/facturacion/devoluciones/devoluciones.css')
        && str_contains($shell, '/facturacion/devoluciones/entrada.js') && !preg_match('/DEMO|<form\b|<table\b/i', $shell), "frontend compartido de $area");
}
echo "$comprobaciones comprobaciones de archivos correctas.\n";

$navegador = 'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe';
if (!is_file($navegador)) $navegador = 'C:/Program Files/Google/Chrome/Application/chrome.exe';
if (!is_file($navegador)) throw new RuntimeException('No hay navegador local disponible.');

$prueba = <<<'JS'
const el = id => document.getElementById(id);
const autorizar = {codigo:'AUTORIZACION',area:'FACTURACION',descripcion:'Facturación debe revisar y autorizar el expediente.'};
const recibir = {codigo:'RECEPCION',area:'BODEGA',descripcion:'Bodega debe registrar la recepción.'};
const mover = {codigo:'MOVIMIENTO_FISICO',area:'BODEGA',descripcion:'Bodega puede registrar el destino de las cantidades recibidas.'};
const resolver = {codigo:'RESOLUCION_COMERCIAL',area:'FACTURACION',descripcion:'Facturación debe registrar la resolución comercial.'};
const cerrar = {codigo:'CIERRE',area:'FACTURACION',descripcion:'Facturación realizará el cierre final de la devolución.'};
const calidad = cantidad => ({codigo:'CONTROL_CALIDAD',area:'LABORATORIO',descripcion:'Control de Calidad debe evaluar las '+cantidad+' unidades enviadas a PNC.'});
function procesoFixture(acciones, siguiente_accion, {cantidad_pnc=0, areaUsuario='FACTURACION', terminadas=[], impedimento_cierre=null}={}) {
  const acciones_actuales = [].concat(acciones).map(accion => ({...accion, corresponde_al_usuario:accion.area===areaUsuario}));
  const etapas = ['RESPALDO_VENTAS','AUTORIZACION','RECEPCION','MOVIMIENTO_FISICO','RESOLUCION_COMERCIAL','CONTROL_CALIDAD','CIERRE'].map(codigo => ({
    codigo, estado: terminadas.includes(codigo) ? 'COMPLETADA' : acciones_actuales.some(accion=>accion.codigo===codigo) ? 'PENDIENTE'
      : codigo==='RESPALDO_VENTAS' || (codigo==='CONTROL_CALIDAD' && cantidad_pnc===0) ? 'NO_REQUERIDA' : 'EN_ESPERA',
  }));
  return {etapas, acciones_actuales, siguiente_accion, cantidad_pnc, impedimento_cierre};
}
const previas = ['AUTORIZACION','RECEPCION','MOVIMIENTO_FISICO','RESOLUCION_COMERCIAL'];
const procesoPnc = cantidad => procesoFixture(calidad(cantidad), cerrar, {
  cantidad_pnc:cantidad, terminadas:previas,
  impedimento_cierre:'El cierre está en espera del Control de Calidad de las unidades PNC.',
});
const solicitud = {id: 9, numero:'DEV-TEST-1', fecha:'2026-11-26', tipo_documento_origen:'FACTURA', folio_origen:'100',
  cliente_nombre:'Empresa <script>', vendedor_nombre:'Vendedora prueba', responsable_nombre:'Usuario prueba', estado_comercial:'BORRADOR',
  estado_fisico:'NO_RECIBIDO', creado_por_nombre:'Usuario prueba', ejecutivo_nombre:'Usuario prueba',
  proceso:procesoFixture(autorizar, recibir), puede_anular_guia:false,
  areas_pendientes:['FACTURACION','LABORATORIO'], acciones_permitidas:['editar_borrador','solicitar_respaldo','revisar']};
const linea = {linea_origen:2, codigo_producto:'B', descripcion_producto:'Producto B', unidad:'UN', cantidad_documento:'10.0000', cantidad_disponible:'10.0000'};
const origen = {tipo_documento_origen:'FACTURA', folio_origen:'100', bodega_origen:'01', ...solicitud, lineas:[
  {...linea,linea_origen:1,codigo_producto:'A'}, linea, {...linea,linea_origen:3,codigo_producto:'C'},
]};
const item = {id:13, ...linea, cantidad_solicitada:'10.0000', cantidad_recibida:'0.0000', pendiente_recepcion:'10.0000',
  cantidad_movida:'0.0000', disponible_movimiento:'0.0000', cantidad_resuelta:'0.0000', disponible_resolucion:'0.0000',
  motivo_id:1, origen_responsabilidad_id:1, requiere_calidad:0, cantidad_pnc:'0.0000', estado:'PENDIENTE'};
const cat = {motivos:[{id:1,nombre:'Motivo de prueba'}], responsabilidades:[{id:1,nombre:'No determinado',codigo:'NO_DETERMINADO'}],
  destinos:[{id:1,codigo:'BOD102',nombre:'Bodega 102'},{id:2,codigo:'PNC',nombre:'Producto No Conforme'}],
  resoluciones:[{id:1,codigo:'NOTA_CREDITO',nombre:'Nota de crédito',aplica_factura:1,requiere_documento:1},
    {id:2,codigo:'REENVIO',nombre:'Reenvío',aplica_factura:1,aplica_guia:1,requiere_documento:1},
    {id:3,codigo:'ANULAR_GUIA',nombre:'Anulación de guía',aplica_guia:1,requiere_documento:0}]};
let respuestaAcceso = 200, cabecera = null, movimientos = [], recepciones = [], resoluciones = [], ultima = null, lecturasDetalle = 0;
window.fetch = async (url, options) => {
  const solicitudUrl = new URL(url, 'http://localhost');
  const ruta = solicitudUrl.pathname.replace('/api/devoluciones','');
  const scopeSolicitado = solicitudUrl.searchParams.get('scope');
  if (scopeSolicitado !== document.body.dataset.devolucionesContexto) throw new Error('Scope incorrecto');
  const procesoArea = scopeSolicitado === 'laboratorio'
    ? procesoFixture([resolver,calidad(20)], cerrar, {cantidad_pnc:20,areaUsuario:'LABORATORIO',terminadas:previas.slice(0,3)})
    : procesoFixture([mover,resolver], cerrar, {areaUsuario:scopeSolicitado.toUpperCase(),terminadas:['AUTORIZACION','RECEPCION']});
  const payload = options.body ? JSON.parse(options.body) : null;
  let datos, resumen;
  if (ruta === '/contexto') {
    if (respuestaAcceso !== 200) return new Response(JSON.stringify({ok:false}),{status:respuestaAcceso});
    datos = {catalogos:cat, puede_crear:scopeSolicitado==='facturacion', ejecutivos:[]};
  } else if (ruta === '/documentos') datos = origen;
  else if (!ruta && options.method === 'GET') {
    datos = cabecera ? [{...cabecera,acciones_actuales:cabecera.proceso.acciones_actuales}]
      : scopeSolicitado === 'facturacion' ? [] : [{...solicitud,acciones_actuales:procesoArea.acciones_actuales}];
    resumen = {total:datos.length,facturacion:datos.length,respaldo:0,recepcion:0,movimiento:0,resolucion:0,
      respondidos:0,recepcion_parcial:0,calidad:1,productos_pnc:1};
  } else if (!ruta && options.method === 'POST') {
    ultima = payload;
    cabecera = solicitud;
    datos = solicitud;
  } else if (ruta === '/9') {
    lecturasDetalle++;
    datos = scopeSolicitado === 'facturacion' ? {...cabecera, items:[item], respaldos:[], resoluciones}
      : {...solicitud, estado_comercial:'AUTORIZADA', estado_fisico:scopeSolicitado==='laboratorio'?'DERIVADO':'RECIBIDO',
        acciones_permitidas:scopeSolicitado==='bodega'?['registrar_movimiento']:[],
        proceso:procesoArea, items:[{...item,cantidad_solicitada:30,cantidad_pnc:procesoArea.cantidad_pnc}], respaldos:[], resoluciones};
  } else if (ruta === '/9/recepciones' && options.method === 'POST') {
    ultima = payload;
    const ahora = Number(item.cantidad_recibida) + payload.items[0].cantidad;
    item.cantidad_recibida = String(ahora);
    item.pendiente_recepcion = String(10-ahora);
    item.disponible_movimiento = item.cantidad_recibida;
    item.disponible_resolucion = item.cantidad_recibida;
    cabecera.estado_fisico = ahora === 10 ? 'RECIBIDO' : 'RECEPCION_PARCIAL';
    if (ahora === 10) cabecera.proceso=procesoFixture([mover,resolver], cerrar, {terminadas:['AUTORIZACION','RECEPCION']});
    recepciones.push({secuencia:recepciones.length+1,items:payload.items,estado:ahora===10?'COMPLETA':'PARCIAL'});
    datos = cabecera;
  } else if (ruta === '/9/movimientos' && options.method === 'POST') {
    ultima = payload;
    item.cantidad_movida = String(Number(item.cantidad_movida) + payload.items[0].cantidad);
    item.disponible_movimiento = String(Number(item.cantidad_recibida) - Number(item.cantidad_movida));
    if (String(payload.destino_fisico_id)==='2') {
      item.requiere_calidad=1;
      item.cantidad_pnc=String(payload.items[0].cantidad);
    }
    if (Number(item.disponible_movimiento)===0) {
      cabecera.estado_fisico='DERIVADO';
      cabecera.proceso=procesoFixture([resolver,calidad(Number(item.cantidad_pnc))], cerrar,
        {cantidad_pnc:Number(item.cantidad_pnc),terminadas:previas.slice(0,3)});
    }
    movimientos.push({...payload, secuencia:movimientos.length+1, estado:'REGISTRADO',documento_tipo:'GUIA_ENTRADA'});
    datos = cabecera;
  } else if (ruta === '/9/resolucion') {
    ultima = payload;
    resoluciones.push({...payload, items:payload.items, documento_folio:payload.resolucion_documento_folio, estado:'ACTIVA'});
    item.cantidad_resuelta = String(Number(item.cantidad_resuelta) + payload.items[0].cantidad);
    item.disponible_resolucion = String(Number(item.cantidad_recibida) - Number(item.cantidad_resuelta));
    if (Number(item.disponible_resolucion)===0) {
      cabecera.estado_comercial='RESUELTA';
      cabecera.acciones_permitidas=[];
      cabecera.proceso=procesoPnc(Number(item.cantidad_pnc));
    }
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
    const contextoActual = document.body.dataset.devolucionesContexto;
    const [rotulo, kpi, tab] = {
      facturacion:['FACTURACIÓN',5,'resumen'], ventas:['VENTAS',2,'respaldo'],
      bodega:['BODEGA',3,'recepciones'], laboratorio:['LABORATORIO',2,'calidad'],
    }[contextoActual];
    verificar(q('.dev-breadcrumb').textContent===rotulo+' · DEVOLUCIONES','breadcrumb por contexto');
    verificar(el('indicadores').children.length===kpi,'KPI por contexto');
    if (contextoActual !== 'facturacion') {
      verificar(el('nueva').hidden,'contexto respeta las capacidades del backend');
      const areasActivas = [...el('devoluciones').rows[0].cells[7].querySelectorAll('.badge')].map(b=>b.textContent);
      verificar(areasActivas.join(',')===(contextoActual==='laboratorio'?'Facturación,Laboratorio':'Bodega,Facturación'),'bandeja muestra las áreas activas');
      await abrirFila();
      verificar(el('tab-'+tab).getAttribute('aria-selected')==='true','pestaña inicial por área');
      verificar(document.documentElement.scrollWidth===document.documentElement.clientWidth,'entrada de área sin desborde');
      verificar(el('proceso-ahora').textContent==='Acciones disponibles ahora' && document.querySelectorAll('[data-activa]').length===2,
        'dos gestiones y dos etapas activas');
      verificar(!q('[data-accion=registrar_resolucion]'),'los botones de Facturación respetan el área');
      if (contextoActual === 'laboratorio') {
        verificar(q('#panel-detalle tbody tr').cells[1].textContent==='20','Calidad muestra 20 PNC de 30 solicitadas');
        verificar(el('panel-detalle').textContent.includes('Derivado a PNC') && !el('panel-detalle').textContent.includes('Bodega 102'),'estado y destino propios de PNC');
        verificar(q('.dev-accion-propia strong').textContent==='Laboratorio' && q('.dev-accion-propia').textContent.includes('20 unidades'),
          'Calidad es la acción actual de Laboratorio');
        verificar(!q('.dev-proceso-ahora').textContent.includes('No requiere') && el('acciones-detalle').hidden,'Calidad informativa sin botones operativos');
      }
      if (contextoActual === 'bodega') verificar(q('.dev-accion-propia strong').textContent==='Bodega' && q('[data-accion=registrar_movimiento]'),
        'Bodega ve su movimiento y su tarjeta se destaca');
      if (contextoActual === 'ventas') verificar(!q('.dev-accion-propia') && el('acciones-detalle').hidden
        && q('.dev-proceso-ahora').textContent.includes('No requiere una acción de su área'), 'Ventas consulta sin botones de otras áreas');
    } else {
      verificar(!el('nueva').hidden && el('indicadores').children.length===5,'contexto y KPI');
      el('nueva').click();q('[name=folio]').value='100';el('buscar-documento').requestSubmit();
      await esperar(()=>!el('formulario').hidden,'resultado Softland');
      verificar(el('productos').rows.length===3 && el('documento-encontrado').textContent.includes('01'),'bodega y tres líneas');
      verificar(!el('documento-encontrado').querySelector('script'),'texto de API escapado');
      q('[data-linea="2"] [data-cantidad]').value='10';q('[data-linea="2"] [data-motivo]').value='1';
      q('[value=borrador]').click();await esperar(()=>el('titulo-detalle').textContent===solicitud.numero,'guardar');
      verificar(ultima.items.length===1 && ultima.items[0].linea_origen==='2' && ultima.items[0].cantidad_solicitada===10,'solo B en payload');
      verificar(q('.dev-expediente-estados').textContent.includes('Estado comercial') && q('.dev-expediente-estados').textContent.includes('Estado físico'),'dos estados independientes');
      verificar(el('proceso-etapas').textContent==='Estado del proceso' && el('proceso-ahora').textContent==='Acción requerida ahora'
        && el('proceso-despues').textContent==='Próximo paso','bloques de progreso, acción y próximo paso');
      verificar(q('.dev-proceso [data-activa]').textContent.includes('Autorización'),'etapa actual marcada');
      verificar(!q('[data-accion=autorizar]'),'permiso de backend para acciones');
      el('tab-productos').click();el('tab-productos').dispatchEvent(new KeyboardEvent('keydown',{key:'ArrowRight',bubbles:true}));
      verificar(el('tab-respaldo').getAttribute('aria-selected')==='true','tabs por teclado');
      cabecera.estado_comercial='AUTORIZADA';cabecera.acciones_permitidas=['registrar_recepcion','registrar_movimiento','registrar_resolucion'];
      cabecera.proceso=procesoFixture(recibir, mover, {terminadas:['AUTORIZACION']});
      q('#detalle [data-bandeja]').click();await esperar(()=>q('[data-dev]'),'retorno');await abrirFila();
      const paso = async (accion, valor, pestaña) => {
        const lecturas=lecturasDetalle;abrir(accion);q('#form-accion [data-item]').value=valor;
        const relacion = q('select[name=relacion_entrega]');
        verificar([...relacion.options].map(o=>o.value).join(',')===',CLIENTE,VENDEDOR_TEXPRO,TRANSPORTE,OTRO','selector de relación');
        relacion.value='TRANSPORTE';enviar();
        await esperar(()=>lecturasDetalle>lecturas && !el('detalle-contenido').hidden,'recarga '+pestaña);
        verificar(ultima.relacion_entrega==='TRANSPORTE','código de relación enviado');
        verificar(el('tab-'+pestaña).getAttribute('aria-selected')==='true','pestaña '+pestaña);
      };
      await paso('registrar_recepcion','4','recepciones');
      verificar(el('flujos').textContent.includes('Recepción parcial'),'recepción parcial');
      el('tab-productos').click();verificar(el('panel-detalle').textContent.includes('4 / 10'),'recibido / solicitado');
      await paso('registrar_recepcion','6','recepciones');
      verificar(el('panel-detalle').textContent.includes('Recepción 2'),'dos recepciones independientes');
      verificar(el('proceso-ahora').textContent==='Acciones disponibles ahora' && q('.dev-accion-propia strong').textContent==='Facturación',
        'Facturación destaca su gestión entre las dos disponibles');
      verificar(document.querySelectorAll('[data-activa]').length===2 && q('.dev-proceso-despues').textContent.includes('cierre final'),
        'ambas etapas están activas y el movimiento no se muestra como próximo');
      for(const [destino, guia, cantidad] of [['1','1001','6'],['2','1002','4']]){
        abrir('registrar_movimiento');cambiar('[name=destino_fisico_id]',destino);
        verificar(q('[name=documento_folio]').required,'guía obligatoria '+destino);
        verificar(!q('[name=documento_nroint]') && !el('campos-modal').textContent.includes('NroInt'),'NroInt oculto');
        verificar(el('rotulo-fecha-documento').textContent==='Fecha de la Guía de Entrada (opcional)' && !q('[name=fecha_documento]').required,'fecha de guía opcional');
        verificar(q('[name=bodega_destino]').value===(destino==='1'?'102':'PNC'),'bodega sugerida por destino');
        if(destino==='2') verificar(!el('aviso-pnc').hidden,'aviso PNC visible');
        q('[name=documento_folio]').value=guia;q('#form-accion [data-item]').value=cantidad;enviar();
        await esperar(()=>!el('modal-accion').open && !el('detalle-contenido').hidden && el('panel-detalle').textContent.includes(guia),'movimiento '+guia);
      }
      verificar(el('panel-detalle').textContent.includes('1001')&&el('panel-detalle').textContent.includes('1002'),'guías separadas');
      el('tab-calidad').click();verificar(el('panel-detalle').textContent.includes('Producto B')&&!el('panel-detalle').querySelector('input'),'Calidad informativa');
      verificar(q('#panel-detalle tbody tr').cells[1].textContent==='4','Calidad excluye seis unidades movidas a Bodega 102');
      abrir('registrar_resolucion');
      verificar(!q('[name=resolucion_tipo_id] option[value="3"]'),'Factura no ofrece ANULAR_GUIA');
      el('cancelar-accion').click();
      cabecera.tipo_documento_origen='GUIA';
      q('#detalle [data-bandeja]').click();await esperar(()=>q('[data-dev]'),'retorno para guía parcial');await abrirFila();
      abrir('registrar_resolucion');
      verificar(!q('[name=resolucion_tipo_id] option[value="3"]') && q('[name=resolucion_tipo_id] option[value="2"]'),
        'Guía parcial oculta ANULAR_GUIA y conserva Reenvío');
      el('cancelar-accion').click();
      cabecera.puede_anular_guia=true;
      q('#detalle [data-bandeja]').click();await esperar(()=>q('[data-dev]'),'retorno para guía completa');await abrirFila();
      abrir('registrar_resolucion');cambiar('[name=resolucion_tipo_id]','3');
      verificar(q('[name=resolucion_tipo_id] option[value="3"]') && q('[name=estado_guia_final]').required
        && el('cantidades-resolucion').hidden,'Guía ofrece ANULAR_GUIA para el documento completo');
      verificar(el('aviso-anular-guia').textContent.includes('TEXPRO') && el('aviso-anular-guia').textContent.includes('Guía 100')
        && el('aviso-anular-guia').textContent.includes('Softland'),'aviso incluye folio y alcance en TEXPRO');
      el('cancelar-accion').click();
      cabecera.tipo_documento_origen='FACTURA';
      cabecera.puede_anular_guia=false;
      q('#detalle [data-bandeja]').click();await esperar(()=>q('[data-dev]'),'retorno para factura');await abrirFila();
      for(const [tipo, cantidad, folio] of [['1','4','5001'],['2','6','5002']]){
        abrir('registrar_resolucion');cambiar('[name=resolucion_tipo_id]',tipo);
        q('[name=resolucion_documento_folio]').value=folio;q('#form-accion [data-item]').value=cantidad;enviar();
        await esperar(()=>!el('detalle-contenido').hidden && el('panel-detalle').textContent.includes(folio),'resolución '+folio);
        verificar(ultima.items.length===1 && ultima.items[0].cantidad===Number(cantidad),'resolución por cantidad');
      }
      verificar(el('panel-detalle').textContent.includes('Reenvío')&&el('panel-detalle').textContent.includes('Nota de crédito'),'resoluciones independientes');
      verificar(el('flujos').textContent.includes('Resuelta'),'estado vuelve de API');
      verificar(q('.dev-proceso-ahora strong').textContent==='Laboratorio' && q('.dev-proceso-ahora').textContent.includes('No requiere una acción de su área'),
        'Facturación reconoce que la acción actual pertenece a Laboratorio');
      verificar(q('.dev-proceso [data-activa]').textContent.includes('Pendiente · 4 unidades PNC')
        && q('.dev-proceso-etapas li:last-child').textContent.includes('En espera'),'PNC en curso y cierre en espera');
      verificar(q('.dev-proceso-despues').textContent.includes('Facturación realizará el cierre final') && !q('[data-accion=cerrar]'),
        'cierre futuro sin botón mientras espera Calidad');
      q('#detalle [data-bandeja]').click();
      await esperar(()=>el('devoluciones').rows[0]?.cells[7]?.textContent==='Laboratorio','bandeja tras resolución');
      verificar(el('devoluciones').rows[0].cells[7].textContent==='Laboratorio','bandeja tras resolver muestra solo Laboratorio');
      cabecera.proceso=procesoFixture(cerrar, null, {terminadas:previas});
      cabecera.acciones_permitidas=['cerrar'];
      item.cantidad_pnc=0;
      await abrirFila();
      verificar(q('.dev-proceso [data-activa]').textContent.includes('Cierre final')
        && q('[data-accion=cerrar]') && q('.dev-proceso-etapas li:nth-child(6)').textContent.includes('No requerido')
        && !el('proceso-despues'),'expediente listo sin PNC muestra Cerrar y no tiene próximo paso');
      const w=innerWidth;
      verificar(w>1200 || document.documentElement.scrollWidth===document.documentElement.clientWidth,'sin overflow global en móvil');
      for (const status of [403,401]) {
        respuestaAcceso=status;
        el('reintentar-acceso').click();
        await esperar(()=>!el('puerta').hidden && el('enlace-acceso').getAttribute('href').includes(status===401?'login':'sin-acceso'),'error de acceso '+status);
        verificar(el('bandeja').hidden && el('detalle').hidden,'contenido protegido permanece oculto');
      }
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
$pagina = str_replace('</body>', $insercion . '</body>', $html);
$escenarios = [['facturacion', 1440], ['facturacion', 900], ['facturacion', 500],
    ['ventas', 1440], ['ventas', 500], ['bodega', 900], ['bodega', 500], ['laboratorio', 1440], ['laboratorio', 500]];
foreach ($escenarios as [$area, $ancho]) {
    $nombre = "$area-$ancho";
    $path = "$temp/$nombre.html";
    file_put_contents($path, str_replace('data-devoluciones-contexto="facturacion"', "data-devoluciones-contexto=\"$area\"", $pagina));
    $args = [$navegador,'--headless','--window-size=' . $ancho . ',900','--disable-gpu','--disable-background-networking',
        '--disable-extensions','--no-first-run','--dump-dom','--virtual-time-budget=8000','--user-data-dir=' . $temp . '/perfil-' . $nombre,
        'file:///' . str_replace('\\','/',$path)];
    $proc = proc_open($args, [0=>['pipe','r'],1=>['pipe','w'],2=>['file',$temp . '/navegador-' . $nombre . '.log','w']], $canales);
    if (!is_resource($proc)) throw new RuntimeException('No se pudo abrir el navegador local.');
    fclose($canales[0]);
    $salida = stream_get_contents($canales[1]);
    fclose($canales[1]);
    proc_close($proc);
    if (!preg_match('~<output id="resultado-prueba">([^<]+)~', $salida, $match)) {
        throw new RuntimeException("El navegador no devolvió resultado. Registro en $temp");
    }
    echo "$area a $ancho px: {$match[1]}\n";
    if (!str_starts_with($match[1], 'OK ')) exit(1);
    $comprobaciones += (int)substr($match[1], 3);
}
echo "$comprobaciones comprobaciones UI correctas.\n";
