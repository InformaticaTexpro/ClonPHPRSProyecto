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
    'Calidad separa cantidades' => str_contains($js, 'i.calidad.cantidad_documental_para_calidad') && str_contains($js, 'Cantidad física medida'),
    'marca de medición por fila' => str_contains($js, 'type="checkbox" data-medicion') && str_contains($js, 'requiere_control_calidad: medicion.checked'),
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
    'progreso y acciones desde API' => str_contains($js, 'estadoProceso(detalle.proceso, detalle.calidad)')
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
    'evaluación auditada de Calidad' => str_contains($js, 'Registrar Control de Calidad') && str_contains($js, 'CALIDAD_EVALUADA')
        && str_contains($js, 'Evaluaciones de Calidad'),
    'filtro operativo de Calidad' => str_contains($html, 'name="estado_calidad"') && str_contains($js, "estado_calidad: 'PENDIENTES'"),
    'resultados de Calidad desde API' => str_contains($js, 'contexto.resultados_calidad'),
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
const menuDev = {id:1,codigo:'facturacion_devoluciones',nombre:'Devoluciones',url:'/src/modulo/facturacion/devoluciones/index.html',grupo:'Facturación',orden:1};
const menuGeneral = {id:2,codigo:'general',nombre:'General',url:'/src/modulo/general/general/index.html',grupo:'General',orden:0};
if (ACCESO) localStorage.setItem('token','devoluciones-test');
const autorizar = {codigo:'AUTORIZACION',area:'FACTURACION',descripcion:'Facturación debe revisar y autorizar el expediente.'};
const recibir = {codigo:'RECEPCION',area:'BODEGA',descripcion:'Bodega debe registrar la recepción.'};
const mover = {codigo:'MOVIMIENTO_FISICO',area:'BODEGA',descripcion:'Bodega puede registrar el destino de las cantidades recibidas.'};
const resolver = {codigo:'RESOLUCION_COMERCIAL',area:'FACTURACION',descripcion:'Facturación debe registrar la resolución comercial.'};
const cerrar = {codigo:'CIERRE',area:'FACTURACION',descripcion:'Facturación realizará el cierre final de la devolución.'};
const calidad = cantidad => ({codigo:'CONTROL_CALIDAD',area:'LABORATORIO',descripcion:'Laboratorio debe medir las partidas pendientes ('+cantidad+' documentales).'});
function procesoFixture(acciones, siguiente_accion, {documental=0, controlada=0, areaUsuario='FACTURACION', terminadas=[], impedimento_cierre=null}={}) {
  const acciones_actuales = [].concat(acciones).map(accion => ({...accion, corresponde_al_usuario:accion.area===areaUsuario}));
  const etapas = ['RESPALDO_VENTAS','AUTORIZACION','RECEPCION','MOVIMIENTO_FISICO','RESOLUCION_COMERCIAL','CONTROL_CALIDAD','CIERRE'].map(codigo => ({
    codigo, estado: codigo==='CONTROL_CALIDAD' && controlada>0 ? (controlada===documental?'COMPLETADA':'PARCIAL')
      : terminadas.includes(codigo) ? 'COMPLETADA' : acciones_actuales.some(accion=>accion.codigo===codigo) ? 'PENDIENTE'
      : codigo==='RESPALDO_VENTAS' || (codigo==='CONTROL_CALIDAD' && documental===0) ? 'NO_REQUERIDA' : 'EN_ESPERA',
  }));
  return {etapas, acciones_actuales, siguiente_accion, impedimento_cierre};
}
const previas = ['AUTORIZACION','RECEPCION','MOVIMIENTO_FISICO','RESOLUCION_COMERCIAL'];
const procesoMedicion = cantidad => procesoFixture(calidad(cantidad), mover, {
  documental:cantidad, terminadas:['AUTORIZACION','RECEPCION','RESOLUCION_COMERCIAL'],
  impedimento_cierre:'El cierre está en espera de las partidas pendientes de Control de Calidad.',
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
  motivo_id:1, origen_responsabilidad_id:1, documentalCalidad:0, estado:'PENDIENTE'};
const cat = {motivos:[{id:1,nombre:'Motivo de prueba'}], responsabilidades:[{id:1,nombre:'No determinado',codigo:'NO_DETERMINADO'}],
  destinos:[{id:1,codigo:'BOD102',nombre:'Bodega 102'},{id:2,codigo:'PNC',nombre:'Producto No Conforme'}],
  resoluciones:[{id:1,codigo:'NOTA_CREDITO',nombre:'Nota de crédito',aplica_factura:1,requiere_documento:1},
    {id:2,codigo:'REENVIO',nombre:'Reenvío',aplica_factura:1,aplica_guia:1,requiere_documento:1},
    {id:3,codigo:'ANULAR_GUIA',nombre:'Anulación de guía',aplica_guia:1,requiere_documento:0}]};
let respuestaAcceso = ACCESO?.status ?? 200, cabecera = null, movimientos = [], recepciones = [], resoluciones = [], ultima = null, lecturasDetalle = 0, lecturasBandeja = 0;
const evaluaciones = [];
const saldoFixture = (documental, controlada=0, efectiva=0) => ({
  estado:documental===0?'NO_REQUERIDO':controlada===0?'PENDIENTE':controlada===documental?'COMPLETADO':'PARCIAL',
  cantidad_documental_para_calidad:documental, cantidad_documental_controlada:controlada,
  cantidad_documental_pendiente:documental-controlada, cantidad_efectiva:efectiva,
});
let filtroSolicitado;
window.fetch = async (url, options) => {
  const solicitudUrl = new URL(url, 'http://localhost');
  if (solicitudUrl.pathname === '/api/auth/me' && ACCESO) {
    const menus = ACCESO.status===200 ? [menuDev,menuGeneral] : [menuGeneral];
    return new Response(JSON.stringify({ok:true,user:{nombre:'Usuario TEST',menus},allMenus:menus}),{headers:{'Content-Type':'application/json'}});
  }
  const ruta = solicitudUrl.pathname.replace('/api/devoluciones','');
  const scopeSolicitado = solicitudUrl.searchParams.get('scope');
  if (scopeSolicitado !== document.body.dataset.devolucionesContexto) throw new Error('Scope incorrecto');
  const esLab = scopeSolicitado === 'laboratorio';
  const controlada = evaluaciones.reduce((acumulado, e) => acumulado + Number(e.cantidad_documental_controlada), 0);
  const efectiva = evaluaciones.reduce((acumulado, e) => acumulado + Number(e.cantidad_efectiva), 0);
  const saldoLab = saldoFixture(20, controlada, efectiva);
  const pendienteLab = saldoLab.cantidad_documental_pendiente;
  const procesoArea = esLab
    ? procesoFixture(pendienteLab>0?[resolver,calidad(pendienteLab)]:[mover,resolver], pendienteLab>0?mover:cerrar,
      {documental:20,controlada,areaUsuario:'LABORATORIO',terminadas:['AUTORIZACION','RECEPCION']})
    : procesoFixture([mover,resolver], cerrar, {areaUsuario:scopeSolicitado.toUpperCase(),terminadas:['AUTORIZACION','RECEPCION']});
  const payload = options.body ? JSON.parse(options.body) : null;
  let datos, resumen;
  if (ruta === '/contexto') {
    if (respuestaAcceso !== 200) return new Response(JSON.stringify({ok:false}),{status:respuestaAcceso});
    datos = {catalogos:cat, puede_crear:scopeSolicitado==='facturacion', ejecutivos:[],
      resultados_calidad:{CONFORME:'Conforme',NO_CONFORME:'No conforme',OBSERVADO:'Observado'}};
  } else if (ruta === '/documentos') datos = origen;
  else if (!ruta && options.method === 'GET') {
    lecturasBandeja++;
    filtroSolicitado = solicitudUrl.searchParams.get('estado_calidad');
    datos = cabecera ? [{...cabecera,acciones_actuales:cabecera.proceso.acciones_actuales}]
      : scopeSolicitado === 'facturacion' ? [] : [{...solicitud,acciones_actuales:procesoArea.acciones_actuales}];
    if (esLab && filtroSolicitado==='PENDIENTES' && !pendienteLab) datos = [];
    resumen = {total:datos.length,facturacion:datos.length,respaldo:0,recepcion:0,movimiento:0,resolucion:0,
      respondidos:0,recepcion_parcial:0,calidad:Number(pendienteLab>0),productos_calidad_pendientes:Number(pendienteLab>0)};
  } else if (!ruta && options.method === 'POST') {
    ultima = payload;
    cabecera = solicitud;
    datos = solicitud;
  } else if (ruta === '/9') {
    lecturasDetalle++;
    const saldo = esLab ? saldoLab : saldoFixture(item.documentalCalidad, controlada, efectiva);
    const productos = [{...item, cantidad_solicitada:esLab?30:item.cantidad_solicitada,calidad:saldo}];
    if (esLab) productos.push({...item,id:14,codigo_producto:'C',calidad:saldoFixture(0)});
    const partidas = esLab ? [{id:101,devolucion_item_id:13,recepcion:2,lote:'L-A',...saldo}] : [];
    const comun = {items:productos, respaldos:[], resoluciones, calidad:{...saldo,partidas,evaluaciones,puede_ver_dictamenes:scopeSolicitado!=='ventas'}};
    datos = scopeSolicitado === 'facturacion' ? {...cabecera,...comun}
      : {...solicitud,...comun, estado_comercial:'AUTORIZADA', estado_fisico:'RECIBIDO',
        acciones_permitidas:esLab && pendienteLab>0?['registrar_calidad']:scopeSolicitado==='bodega'?['registrar_movimiento']:[],
        proceso:procesoArea};
  } else if (ruta === '/9/calidad' && options.method === 'POST' && esLab) {
    ultima = payload;
    datos = {...payload,id:evaluaciones.length+1,devolucion_item_id:13,usuario_nombre:'Usuario Laboratorio'};
    evaluaciones.push(datos);
  } else if (ruta === '/9/recepciones' && options.method === 'POST') {
    ultima = payload;
    const ahora = Number(item.cantidad_recibida) + payload.items[0].cantidad;
    const solicitada = Number(item.cantidad_solicitada);
    if (payload.items[0].requiere_control_calidad) item.documentalCalidad += payload.items[0].cantidad;
    item.cantidad_recibida = String(ahora);
    item.pendiente_recepcion = String(solicitada-ahora);
    item.disponible_movimiento = String(ahora-item.documentalCalidad);
    item.disponible_resolucion = item.cantidad_recibida;
    cabecera.estado_fisico = ahora === solicitada ? 'RECIBIDO' : 'RECEPCION_PARCIAL';
    if (ahora === solicitada) cabecera.proceso=procesoFixture(item.documentalCalidad?[resolver,calidad(item.documentalCalidad)]:[mover,resolver],
      item.documentalCalidad?mover:cerrar, {documental:item.documentalCalidad,terminadas:['AUTORIZACION','RECEPCION']});
    recepciones.push({secuencia:recepciones.length+1,items:payload.items,estado:ahora===solicitada?'COMPLETA':'PARCIAL'});
    datos = cabecera;
  } else if (ruta === '/9/movimientos' && options.method === 'POST') {
    ultima = payload;
    item.cantidad_movida = String(Number(item.cantidad_movida) + payload.items[0].cantidad);
    item.disponible_movimiento = String(Number(item.cantidad_recibida) - Number(item.cantidad_movida));
    if (Number(item.disponible_movimiento)===0) {
      cabecera.estado_fisico='DERIVADO';
      cabecera.proceso=procesoFixture(resolver, cerrar, {terminadas:previas.slice(0,3)});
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
      cabecera.acciones_permitidas=['cerrar'];
      cabecera.proceso=procesoFixture(cerrar, null, {terminadas:previas});
    }
    datos = cabecera;
  } else if (ruta === '/9/recepciones') datos = recepciones;
  else if (ruta === '/9/movimientos') datos = movimientos;
  else if (ruta === '/9/historial') datos = evaluaciones.map(e => ({
    accion:'CALIDAD_EVALUADA',usuario_nombre:e.usuario_nombre,comentario:e.dictamen,creado_en:e.fecha_evaluacion,detalle_json:JSON.stringify(e),
  }));
  else if (ruta === '/9/adjuntos') datos = [];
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
    if (ACCESO) {
      await esperar(()=>q('#sidebarNav a[href="'+menuGeneral.url+'"]'),'menú general disponible');
      const enlace = q('#sidebarNav a[title="Devoluciones"]');
      if (ACCESO.status === 403) {
        await esperar(()=>el('estado-acceso').textContent.includes('no tiene acceso'),'403 desde URL directa');
        verificar(!enlace,'sidebar sin Devoluciones para Ventas');
        verificar(!el('puerta').hidden && el('bandeja').hidden && el('detalle').hidden,'403 oculta todos los datos del módulo');
        verificar(lecturasBandeja===0,'403 evita consultar la bandeja');
      } else {
        await esperar(()=>!el('bandeja').hidden && lecturasBandeja===1,'bandeja de Administración');
        verificar(enlace?.getAttribute('href')===menuDev.url,'sidebar permite Devoluciones para Administración');
        verificar(el('puerta').hidden && !el('bandeja').hidden,'Administración ve la bandeja');
      }
    } else {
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
        verificar(q('#panel-detalle tbody tr').cells[1].textContent==='20 UN','Calidad muestra la partida documental de 20 de 30 solicitadas');
        verificar(el('panel-detalle').textContent.includes('Por determinar') && !el('panel-detalle').textContent.includes('Cantidad PNC'),'saldo documental previo a la medición');
        verificar(q('.dev-accion-propia strong').textContent==='Laboratorio' && q('.dev-accion-propia').textContent.includes('20 documentales'),
          'Calidad es la acción actual de Laboratorio');
        verificar(!q('.dev-proceso-ahora').textContent.includes('No requiere') && q('[data-accion=registrar_calidad]'),'Laboratorio tiene botón operativo');
        verificar(filtroSolicitado==='PENDIENTES' && el('indicadores').textContent.includes('Productos pendientes de Calidad'),'filtro inicial y KPI de Laboratorio');
        for (const [pendiente, cantidad, efectiva, resultado] of [['20','5','3.5','OBSERVADO'],['15','15','9.9','CONFORME']]) {
          abrir('registrar_calidad');
          verificar(q('[name=recepcion_item_id]').options.length===1 && q('[name=recepcion_item_id]').value==='101'
            && q('[name=recepcion_item_id]').textContent.includes('Recepción 2'),'modal identifica producto y partida marcada');
          verificar(el('calidad-pendiente').readOnly && el('calidad-pendiente').value===pendiente+' UN'
            && q('[name=cantidad_documental_controlada]').max===pendiente && q('[name=cantidad_documental_controlada]').value===pendiente,
            'modal precarga el saldo documental de la partida');
          verificar(q('[name=cantidad_efectiva]').value==='' && q('[name=cantidad_efectiva]').min==='0'
            && q('[name=cantidad_efectiva]').required,'la cantidad efectiva se ingresa por separado y admite cero');
          verificar(q('[name=dictamen]').required && q('[name=fecha_evaluacion]').required && q('[name=fecha_evaluacion]').value,
            'fecha y dictamen obligatorios');
          q('[name=cantidad_documental_controlada]').value=cantidad;q('[name=cantidad_efectiva]').value=efectiva;
          q('[name=resultado]').value=resultado;q('[name=dictamen]').value='Dictamen <b>'+cantidad;
          enviar();
          await esperar(()=>!el('detalle-contenido').hidden && el('panel-detalle').textContent.includes('Dictamen <b>'+cantidad),'dictamen '+cantidad);
          verificar(ultima.cantidad_documental_controlada===cantidad && ultima.cantidad_efectiva===efectiva
            && ultima.recepcion_item_id==='101' && !('usuario_id' in ultima),'registro separa ambas cantidades y envía la partida');
          verificar(!el('panel-detalle').querySelector('b'),'dictamen se presenta como texto');
          if (cantidad==='5') verificar(el('flujos').textContent.includes('5 de 20 controladas')
            && q('#panel-detalle tbody tr').cells[3].textContent==='15 UN','primera evaluación parcial actualiza proceso y saldo');
        }
        verificar(el('flujos').textContent.includes('20 de 20 controladas') && !q('[data-accion=registrar_calidad]')
          && el('panel-detalle').textContent.includes('Observado') && el('panel-detalle').textContent.includes('Conforme'),'Calidad completa conserva dictámenes y oculta el botón');
        verificar(q('#panel-detalle tbody tr').cells[4].textContent==='13,4 UN','efectivo acumulado difiere de lo documental');
        el('tab-historial').click();
        verificar(el('panel-detalle').textContent.includes('Evaluación de Calidad registrada'),'auditoría de Calidad aparece en Historial');
        q('#detalle [data-bandeja]').click();
        await esperar(()=>!q('[data-dev]'),'sale de la bandeja pendiente');
        q('[name=estado_calidad]').value='TODOS';el('filtros').requestSubmit();
        await esperar(()=>q('[data-dev]'),'historial de Laboratorio');
        verificar(filtroSolicitado==='TODOS','el filtro permite volver a expedientes completados');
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
      const paso = async (accion, valor, pestaña, medir=false) => {
        const lecturas=lecturasDetalle;abrir(accion);q('#form-accion [data-item]').value=valor;
        const relacion = q('select[name=relacion_entrega]');
        verificar([...relacion.options].map(o=>o.value).join(',')===',CLIENTE,VENDEDOR_TEXPRO,TRANSPORTE,OTRO','selector de relación');
        verificar(!q('[data-medicion]').checked,'medición se marca por partida y es opcional');
        q('[data-medicion]').checked=medir;
        relacion.value='TRANSPORTE';enviar();
        await esperar(()=>lecturasDetalle>lecturas && !el('detalle-contenido').hidden,'recarga '+pestaña);
        verificar(ultima.relacion_entrega==='TRANSPORTE','código de relación enviado');
        verificar(ultima.items[0].requiere_control_calidad===medir,'marca de medición viaja con el producto recibido');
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
      el('tab-calidad').click();
      verificar(el('panel-detalle').textContent.includes('Control de Calidad no requerido') && !q('[data-accion=registrar_calidad]'),
        'un movimiento PNC de cantidad conocida no activa Calidad');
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
      verificar(q('.dev-proceso [data-activa]').textContent.includes('Cierre final') && !el('proceso-despues'),'expediente listo muestra cierre como acción actual');
      abrir('cerrar');
      verificar(el('campos-modal').textContent.includes('Control de Calidad') && el('campos-modal').textContent.includes('No requerido'),
        'modal de cierre informa Calidad no requerida');
      el('cancelar-accion').click();
      Object.assign(item,{cantidad_solicitada:'4',cantidad_recibida:'0',pendiente_recepcion:'4',cantidad_movida:'0',disponible_movimiento:'0'});
      Object.assign(cabecera,{estado_comercial:'AUTORIZADA',estado_fisico:'NO_RECIBIDO',acciones_permitidas:['registrar_recepcion'],
        proceso:procesoFixture(recibir,mover,{terminadas:['AUTORIZACION']})});
      q('#detalle [data-bandeja]').click();await esperar(()=>q('[data-dev]'),'fixture de partida marcada');await abrirFila();
      await paso('registrar_recepcion','4','recepciones',true);
      verificar(el('panel-detalle').textContent.includes('Requiere medición') && el('panel-detalle').textContent.includes('Sí'),'recepción conserva la marca');
      Object.assign(cabecera,{estado_comercial:'RESUELTA',acciones_permitidas:[],proceso:procesoMedicion(4)});
      q('#detalle [data-bandeja]').click();await esperar(()=>el('devoluciones').rows[0]?.cells[7]?.textContent==='Laboratorio','retorno con medición pendiente');await abrirFila();
      verificar(q('.dev-proceso-ahora strong').textContent==='Laboratorio' && q('.dev-proceso-ahora').textContent.includes('No requiere una acción de su área'),
        'Facturación reconoce que la acción actual pertenece a Laboratorio');
      verificar(q('.dev-proceso [data-activa]').textContent.includes('Pendiente · 0 de 4 controladas')
        && q('.dev-proceso-etapas li:last-child').textContent.includes('En espera'),'medición en curso y cierre en espera');
      verificar(q('.dev-proceso-despues').textContent.includes('Bodega') && !q('[data-accion=cerrar]') && !q('[data-accion=registrar_movimiento]'),
        'el movimiento físico es posterior a la medición y el cierre sigue bloqueado');
      q('#detalle [data-bandeja]').click();
      await esperar(()=>el('devoluciones').rows[0]?.cells[7]?.textContent==='Laboratorio','bandeja tras resolución');
      verificar(el('devoluciones').rows[0].cells[7].textContent==='Laboratorio','bandeja tras resolver muestra solo Laboratorio');
      evaluaciones.push({id:1,recepcion_item_id:55,devolucion_item_id:13,cantidad_documental_controlada:4,cantidad_efectiva:3.4,
        fecha_evaluacion:'2026-11-30',usuario_nombre:'Usuario Laboratorio',resultado:'NO_CONFORME',dictamen:'Medición de prueba'});
      item.disponible_movimiento='3.4000';
      cabecera.proceso=procesoFixture(mover, cerrar, {documental:4,controlada:4,terminadas:['AUTORIZACION','RECEPCION','RESOLUCION_COMERCIAL']});
      cabecera.acciones_permitidas=['registrar_movimiento'];
      await abrirFila();
      abrir('registrar_movimiento');
      verificar(q('#form-accion [data-item]').max==='3.4000' && el('campos-modal').textContent.includes('Determinado por Calidad'),
        'modal de movimiento usa el límite físico de 3,4');
      el('cancelar-accion').click();
      q('#detalle [data-bandeja]').click();await esperar(()=>q('[data-dev]'),'fixture con movimiento completo');
      cabecera.proceso=procesoFixture(cerrar, null, {documental:4,controlada:4,terminadas:previas});
      cabecera.acciones_permitidas=['cerrar'];
      cabecera.estado_fisico='DERIVADO';
      await abrirFila();
      verificar(q('.dev-proceso [data-activa]').textContent.includes('Cierre final')
        && q('[data-accion=cerrar]') && q('.dev-proceso-etapas li:nth-child(6)').textContent.includes('4 de 4 controladas')
        && !el('proceso-despues'),'expediente listo con Calidad y movimiento completos');
      abrir('cerrar');
      verificar(el('campos-modal').textContent.includes('Completado · 4 de 4 controladas'),'modal de cierre explica la calidad completa');
      el('cancelar-accion').click();
      const w=innerWidth;
      verificar(w>1200 || document.documentElement.scrollWidth===document.documentElement.clientWidth,'sin overflow global en móvil');
      for (const status of [403,401]) {
        respuestaAcceso=status;
        el('reintentar-acceso').click();
        await esperar(()=>!el('puerta').hidden && el('enlace-acceso').getAttribute('href').includes(status===401?'login':'sin-acceso'),'error de acceso '+status);
        verificar(el('bandeja').hidden && el('detalle').hidden,'contenido protegido permanece oculto');
      }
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
$sidebar = file_get_contents($raiz . '/src/assets/js/app-sidebar.js');
$escenarios = [['facturacion', 1440], ['facturacion', 900], ['facturacion', 500],
    ['ventas', 1440], ['ventas', 500], ['bodega', 900], ['bodega', 500], ['laboratorio', 1440], ['laboratorio', 500],
    ['facturacion', 1440, ['perfil'=>'administracion','status'=>200]], ['ventas', 1440, ['perfil'=>'ventas','status'=>403]]];
foreach ($escenarios as $escenario) {
    [$area, $ancho] = $escenario;
    $acceso = $escenario[2] ?? null;
    $nombre = "$area-$ancho" . ($acceso ? '-' . $acceso['perfil'] : '');
    $insercion = "<style>$tokens$dashboard$fact$css</style><script>const ACCESO=" . json_encode($acceso) . ";$prueba</script>";
    if ($acceso) $insercion .= "<script>$sidebar</script>";
    $insercion .= '<script type="module">' . $js . '</script><script type="module">' . $asserts . '</script>';
    $pagina = str_replace('</body>', $insercion . '</body>', $html);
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
    echo "$nombre: {$match[1]}\n";
    if (!str_starts_with($match[1], 'OK ')) exit(1);
    $comprobaciones += (int)substr($match[1], 3);
}
echo "$comprobaciones comprobaciones UI correctas.\n";
