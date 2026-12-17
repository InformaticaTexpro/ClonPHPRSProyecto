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
const lab = '/src/modulo/laboratorio/ingreso-muestras/index.html';
const original = location.pathname;
localStorage.setItem('token','sidebar-test');
localStorage.setItem('texproSidebarCollapsed','true');
localStorage.setItem('user',JSON.stringify({nombre:'Usuario anterior',area:'Perfil anterior'}));
let authReads=0, navUpdates=0, nameUpdates=0, liberarSesion;
let filtrosExportados;
const rutaVentasDirecta='/src/modulo/ventas/otra-pagina/index.html';
const rutaDashboardVentas='/src/modulo/ventas/dashboard/index.html';
const rutaCPVentas='/src/modulo/ventas/clientes-prospectos/index.html';
const rutaCPCobranza='/src/modulo/cobranza/clientes-prospectos/index.html';
const params=new URLSearchParams(location.search);
const rutaMuestras='/src/modulo/gerencia/comercial/control-muestras/index.html';
const rutaFactAnterior='/src/modulo/facturacion/facturacion/index.html';
const rutaFactDevoluciones='/src/modulo/facturacion/devoluciones/index.html';
const rolMuestras=params.get('muestras');
const permisosGerencia=params.get('permisos-gerencia');
const devolucionesLocal=params.has('local');
const esFactura=['facturacion','fact-con','ambos'].includes(rolMuestras);
const veFactura=esFactura||rolMuestras==='admin';
const veAerosoles=['aerosoles','gerencia-aerosoles','admin'].includes(rolMuestras);
const veGerencia=['gerencia','gerencia-aerosoles','ambos','admin'].includes(rolMuestras);
let permisoAerosolesAdicional=false;
const muestraDashboard=params.has('muestras-dashboard');
let sinProductosDashboard=false;
let consultaResumenMuestras;
let isAdmin=Number(params.has('admin')||rolMuestras==='admin');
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
const menusMuestras=[{...menu(31,'gerencia_control_muestras','Control de Muestras','Gerencia',rutaMuestras),orden:5},
  {...menu(32,'facturacion_control_muestras','Control de Muestras','Facturación',rutaMuestras),orden:1},
  {...menu(33,'aerosoles_control_muestras','Control de Muestras','Aerosoles',rutaMuestras),orden:1}];
const menuGerencia=menu(35,'gerencia','Dashboard Comercial','Gerencia','/src/modulo/gerencia/dashboard-comercial/index.html');
const menuVentasVendedor=menu(36,'gerencia_ventas_vendedor','Ventas por Vendedor','Gerencia',
  '/src/modulo/gerencia/comercial/ventas-vendedor/index.html');
const ordenGrupos=['General','Administración','Adquisiciones','Aerosoles','Bodega','Cobranza','Contabilidad','Facturación',
  'Gerencia','Jefatura Comercial','Laboratorio','Producción','RRHH','Servicio Técnico','Soporte TI','Ventas'];
const gruposOrdenDos=['Jefatura Comercial','Producción','RRHH','Servicio Técnico','Ventas'];
const ordenCatalogo=['Administración','Adquisiciones','Contabilidad','Gerencia','Soporte TI','Producción','RRHH','Servicio Técnico']
  .map((grupo,index)=>({...menu(50+index,'orden_'+index,grupo,grupo,'/orden-'+index),orden:gruposOrdenDos.includes(grupo)?2:1}));
const grupoNuevo=params.has('grupo-nuevo')?[
  {...menu(60,'operaciones_beta','Beta','Operaciones','/operaciones/beta'),orden:4},
  {...menu(61,'operaciones_alfa','Alfa','Operaciones','/operaciones/alfa'),orden:4},
  {...menu(62,'operaciones_zeta','Zeta','Operaciones','/operaciones/zeta'),orden:1}
]:[];
const graficos={};
if (rolMuestras||muestraDashboard) window.Chart=class {
  constructor(canvas,config){graficos[(canvas.canvas||canvas).id]=config;}
  destroy(){}
};
const menus = [menu(5,'general','General','General','/src/modulo/general/general/index.html'),
  menu(1,'bodega_devoluciones','Recepciones de devoluciones de clientes','Bodega','/src/modulo/bodega/devoluciones/index.html'),
  menu(2,'facturacion_devoluciones','Devoluciones','Facturación',rutaFactDevoluciones),
  menu(3,'laboratorio_devoluciones','Devoluciones','Laboratorio','/src/modulo/laboratorio/devoluciones/index.html'),
  menu(34,'laboratorio_ingreso_muestras','Ingreso de Muestras','Laboratorio',lab)];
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
const entradasDevoluciones=[...menus,...menusVentas].filter(menu=>menu.codigo.endsWith('_devoluciones'));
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
    const ventasPermitidas=menusVentas.filter(menu=>!menu.codigo.endsWith('_devoluciones')
      && (permisoVentas===true||permisoVentas===menu.codigo));
    const autorizadosMuestras=menusMuestras.filter((_,index)=>[veGerencia&&!isAdmin,veFactura,veAerosoles||permisoAerosolesAdicional][index]);
    const antiguo={...menu(30,'facturacion','Facturación','Facturación',rutaFactAnterior),orden:1};
    const habituales=isJefatura?[...menus,...jefatura,...ventasPermitidas]:ventasNormal?[...menus,menusVentas[3]]:[...menus,antiguo,...autorizadosMuestras];
    if(permisosGerencia==='revocado') habituales.push(menuGerencia);
    const area=permisosGerencia?'Contabilidad':isJefatura?'jefatura_comercial':esFactura||!rolMuestras?'Facturación':
      rolMuestras.startsWith?.('aerosoles')?'Aerosoles':rolMuestras.startsWith?.('gerencia')?'Gerencia':
        ({ventas:'Ventas',bodega:'Bodega',laboratorio:'Laboratorio'})[rolMuestras]||'Otra área';
    const data = {ok:true,user:{id:rolMuestras||100,nombre:'Ana Prueba',area,is_admin:isAdmin,
      devoluciones_habilitada:rolMuestras==='otra'&&!devolucionesLocal?undefined:devolucionesLocal,
      perfiles:isJefatura?[{codigo:'jefe_comercial'},{codigo:'ventas'}]:[], vendedores,
      menus:rolMuestras?[...habituales.filter(menu=>!entradasDevoluciones.includes(menu)),
        ...(['admin','fact-con'].includes(rolMuestras)?entradasDevoluciones:[])]
        :isJefatura?habituales.filter(menu=>!entradasDevoluciones.includes(menu)):habituales},
      allMenus:[...menus,antiguo,bloqueado,...jefatura,...(rolMuestras?[...menusMuestras,...ordenCatalogo]:[]),...(params.has('sin-catalogo')?[]:menusVentas)]
        .map(item=>rolMuestras&&item.grupo!=='Facturación'&&item.grupo!=='Aerosoles'&&item.grupo!=='Gerencia'
          ? {...item,orden:['General','Administración'].includes(item.grupo)?99:gruposOrdenDos.includes(item.grupo)?2:1}:item)
        .concat(grupoNuevo,permisosGerencia?[menuGerencia,menuVentasVendedor]:[])};
    return new Response(JSON.stringify(data),{headers:{'Content-Type':'application/json'}});
  }
  const apiUrl=new URL(url,location.origin);
  const path=apiUrl.pathname;
  const metricas={folios:2,valorMuestras:100,ventaPotencial:180,diferencia:80,porcentajeDiferencia:44};
  const m=(folios,valorMuestras,ventaPotencial)=>({folios,valorMuestras,ventaPotencial,diferencia:ventaPotencial-valorMuestras,
    porcentajeDiferencia:(ventaPotencial-valorMuestras)/ventaPotencial*100});
  const vendor={usuarioId:42,vendedor:'Vendedor de prueba',codigoPrincipal:'0042',...m(1,70,110),
    lineas:[{linea:'QUIMICOS',monto:50,...m(1,50,80)},{linea:'AEROSOLES',monto:20,...m(1,20,30)}]};
  const tercero={usuarioId:43,vendedor:'Segundo vendedor',codigoPrincipal:'43',...m(1,30,70),
    lineas:[{linea:'ACCESORIOS',monto:30,...m(1,30,70)}]};
  const seleccionado=apiUrl.searchParams.has('vendedorId');
  if (path==='/api/gerencia/comercial/control-muestras' && apiUrl.searchParams.get('exportar')==='1') {
    filtrosExportados=Object.fromEntries(apiUrl.searchParams);
    vendor.productos=[
      {linea:'AEROSOLES',codigoProducto:'AE01',producto:'Aerosol',cantidad:1,...m(1,20,30)},
      {linea:'QUIMICOS',codigoProducto:'PQ01',producto:'Producto químico A',cantidad:1.5,...m(1,35,50)},
      {linea:'QUIMICOS',codigoProducto:'PQ02',producto:'Producto químico B',cantidad:2,...m(1,15,30)},
    ];
    tercero.productos=[{linea:'ACCESORIOS',codigoProducto:'GS01',producto:'Accesorio',cantidad:2,...m(1,30,70)}];
  }
  const historicoFiltrado=apiUrl.searchParams.get('desde')==='2022-01-01';
  const historicoResumen=historicoFiltrado?m(1,25,50):m(2,130,290);
  const categoriasMes=[{linea:'QUIMICOS',monto:60,participacion:60,...m(1,60,100)},
    {linea:'AEROSOLES',monto:40,participacion:40,...m(1,40,80)}];
  const productosMes=[{codigoProducto:'PQ03',producto:'Fosfaclean',categoria:'QUIMICOS',cantidad:2,participacion:60,...m(1,60,100)},
    {codigoProducto:'AE01',producto:'Aerosol de prueba',categoria:'AEROSOLES',cantidad:1,participacion:40,...m(1,40,80)}];
  if (path==='/api/ventas/muestras/resumen') consultaResumenMuestras=apiUrl.searchParams;
  const muestrasResponses={
    '/api/gerencia/comercial/control-muestras/vendedores':{vendedores:[{usuarioId:42,nombre:'Vendedor de prueba',codigoPrincipal:'42'}]},
    '/api/gerencia/comercial/control-muestras':{resumen:seleccionado?m(1,70,110):metricas,filtros:Object.fromEntries(apiUrl.searchParams),
      evolucion:[],lineas:[],vendedores:seleccionado?[vendor]:[vendor,tercero],advertencias:[],evolucionMensual:{anio:2032,
        meses:Array.from({length:12},(_,i)=>({mes:i+1,montoMuestras:i===0?(apiUrl.searchParams.has('vendedorId')?40:100):0,
          ventaPotencial:i===0?(apiUrl.searchParams.has('vendedorId')?60:180):0}))}},
    '/api/ventas/muestras/resumen':{mes:sinProductosDashboard?{folios:0,valorMuestras:0,ventaPotencial:0,diferencia:0}:metricas,
      historico:{...m(4,220,360),desde:'2022-01-01',hasta:'2026-12-13'},periodoMes:{mes:12,anio:2026},
      productosMes:sinProductosDashboard?[]:productosMes,cantidadMes:sinProductosDashboard?0:3},
    '/api/ventas/muestras/mes':{resumen:metricas,categorias:categoriasMes},
    '/api/ventas/muestras/historico':{resumen:historicoResumen,filtros:Object.fromEntries(apiUrl.searchParams),
      categorias:[{linea:historicoFiltrado?'OTRO':'AEROSOLES',monto:historicoResumen.valorMuestras,participacion:100,...historicoResumen}]},
  };
  const data=muestrasResponses[path]?{ok:true,...muestrasResponses[path]}:String(url).startsWith('/api/dashboard/resumen?')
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
    for(let i=0;i<160;i++){if(predicado())return;await new Promise(resolve=>setTimeout(resolve,20));}
    throw Error('Tiempo agotado');
  };
  const mostrar = () => document.body.append(Object.assign(document.createElement('output'),{id:'sidebar-result',textContent:result}));
  let count=0,result,fase='inicio';
  try {
    if(rolMuestras){
      liberarSesion();
      await window.appSidebarReady;
      const grupos=[...document.querySelectorAll('#sidebarNav .nav-module-btn')].map(item=>item.title);
      verificar(grupos.filter(grupo=>!grupoNuevo.length||grupo!=='Operaciones').join('|')===ordenGrupos.join('|'),
        'El catálogo completo conserva el orden de grupos');
      verificar(!q('.nav-module-btn.is-locked, .nav-module-btn .nav-module-lock'),'Encabezados principales sin candado');
      if(grupoNuevo.length){
        const pos=grupos.indexOf('Operaciones');
        verificar(grupos.slice(pos-1,pos+2).join('|')==='Laboratorio|Operaciones|Producción',
          'Un grupo nuevo se integra por nombre');
        const panel=el(boton('Operaciones').getAttribute('aria-controls'));
        verificar([...panel.querySelectorAll('.nav-subitem')].map(item=>item.title).join('|')==='Zeta|Alfa|Beta',
          'Los ítems se ordenan por menu.orden y, en empate, por nombre');
      }
      verificar(!q('a[href="'+rutaFactAnterior+'"]'),'Entrada antigua oculta incluso con permiso efectivo');
      const enlace=(grupo,nombre)=>boton(grupo)?.closest('.nav-module')
        ?.querySelector('a.nav-subitem[title="'+nombre+'"]');
      const permitido=grupo=>enlace(grupo,'Control de Muestras')?.getAttribute('href')===rutaMuestras;
      for(const [grupo,conPermiso] of [['Facturación',veFactura],['Aerosoles',veAerosoles],['Gerencia',veGerencia]]){
        const item=enlace(grupo,'Control de Muestras');
        verificar(permitido(grupo)===conPermiso && item.classList.contains('is-locked')===!conPermiso
          && Boolean(item.querySelector('.nav-module-lock'))===!conPermiso,
          grupo+' conserva su enlace y su candado independiente');
      }
      if(permisosGerencia==='individual'){
        const panel=el(boton('Gerencia').getAttribute('aria-controls'));
        verificar([...panel.querySelectorAll('a.nav-subitem')].map(item=>item.title).join('|')==='Control de Muestras'
          &&panel.querySelector('.nav-subgroup-parent').textContent.includes('Comercial'),
          'Contabilidad con permiso directo solo ve Control de Muestras en Gerencia → Comercial');
      }
      for(const entrada of entradasDevoluciones){
        const item=enlace(entrada.grupo,entrada.nombre);
        verificar(item.classList.contains('is-locked')===!devolucionesLocal
          && Boolean(item.querySelector('.nav-module-lock'))===!devolucionesLocal
          && new URL(item.href).pathname===(devolucionesLocal?entrada.url:'/src/modulo/varios/sin-acceso/index.html'),
          'Devoluciones respeta la disponibilidad del servidor en '+entrada.grupo);
      }
      if(entradasDevoluciones.some(menu=>menu.url===original)){
        if(devolucionesLocal){
          verificar(q('a[aria-current="page"]')?.getAttribute('href')===original,'URL directa de Devoluciones disponible en local');
          parent.postMessage('devoluciones '+rolMuestras,location.origin);
        }
        return;
      }
      if(original===menus[0].url){
        parent.postMessage('muestras '+rolMuestras,location.origin);
        return;
      }
      await esperar(()=>el('kpiMuestras')?.textContent==='$100');
      if(rolMuestras==='facturacion'&&params.has('permiso-adicional')){
        for(const concedido of [true,false]){
          permisoAerosolesAdicional=concedido;
          window.dispatchEvent(new Event('texpro:auth-updated'));
          await esperar(()=>permitido('Aerosoles')===concedido);
          verificar(Boolean(enlace('Aerosoles','Control de Muestras').querySelector('.nav-module-lock'))===!concedido
            && permitido('Facturación') && !permitido('Gerencia'),
            'Asignar o retirar Aerosoles cambia solo su permiso en Facturación');
        }
      }
      if(veAerosoles){
        const panel=el(boton('Aerosoles').getAttribute('aria-controls'));
        verificar(panel?.querySelectorAll('a.nav-subitem').length===1&&panel.querySelector('a').title==='Control de Muestras',
          'Control de Muestras es el único acceso de Aerosoles');
      }
      if(veFactura){
        const panel=el(boton('Facturación').getAttribute('aria-controls'));
        const enlaces=[...panel.querySelectorAll('a.nav-subitem')];
        verificar(enlaces.map(a=>a.title).join('|')==='Control de Muestras|Devoluciones','Orden definitivo de Facturación');
        if(params.has('probar-candado')){
          enlaces[1].click();
          return;
        }
      }
      const grupoInicial=veFactura?'Facturación':veGerencia?'Gerencia':'Aerosoles';
      verificar(enlace(grupoInicial,'Control de Muestras').getAttribute('aria-current')==='page'
        &&q('#sidebarNav .nav-subitem[aria-current="page"]').getAttribute('href')===rutaMuestras,'El destino compartido tiene un acceso activo autorizado');
      if(rolMuestras==='admin'){
        for(const grupo of ['Aerosoles','Gerencia','Facturación']){
          const item=enlace(grupo,'Control de Muestras');
          item.addEventListener('click',event=>event.preventDefault(),{once:true});
          item.click();
          window.dispatchEvent(new Event('texpro:auth-updated'));
          await esperar(()=>enlace(grupo,'Control de Muestras')?.getAttribute('aria-current')==='page');
          verificar(boton(grupo).closest('.nav-module').classList.contains('is-current')
            &&document.querySelectorAll('#sidebarNav a[aria-current="page"]').length===1,'La URL compartida marca solo el grupo escogido: '+grupo);
        }
      }
      verificar(document.querySelector('h1').textContent==='Control de Muestras','Se ejecuta el frontend original');
      if(rolMuestras==='gerencia'){
        const chart=()=>graficos.chartEvolucionMensual;
        const tabla=el('vendedoresBody').closest('section');
        const seccion=el('controlEvolucionMensual');
        verificar(tabla.nextElementSibling===seccion&&seccion.closest('main')&&!seccion.closest('[role="dialog"]'),
          'Evolución mensual inmediatamente después de la tabla de vendedores');
        verificar(el('evolucionMensualTitulo').textContent==='Evolución mensual — 2032'
          &&chart().type==='bar'&&chart().options.scales.x.stacked===false&&chart().options.scales.y.stacked===false
          &&chart().data.labels.join(',')==='Ene,Feb,Mar,Abr,May,Jun,Jul,Ago,Sep,Oct,Nov,Dic',
          'Año del servidor y doce meses con barras agrupadas');
        verificar(chart().data.datasets.map(serie=>serie.data[0]).join(',')==='100,180'
          &&chart().data.datasets.every(serie=>serie.data.slice(1).every(value=>value===0))
          &&chart().options.scales.y.ticks.callback(180)==='$180'
          &&chart().options.plugins.tooltip.callbacks.label({dataset:{label:'Venta Potencial'},parsed:{y:180}})==='Venta Potencial: $180',
          'Totales, meses sin datos y formato CLP');
        const bounds=el('chartEvolucionMensual').parentElement.getBoundingClientRect();
        verificar(bounds.width>0&&bounds.right<=innerWidth&&document.documentElement.scrollWidth<=innerWidth,
          'El contenedor del gráfico no desborda en el viewport');
        const exportar=el('exportarMuestrasVendedores');
        verificar(tabla.querySelectorAll('button#exportarMuestrasVendedores').length===1
          &&tabla.querySelector('.tabla-header').contains(exportar)&&!tabla.querySelector('tbody').contains(exportar),
          'Un botón de exportación en la cabecera del Detalle por Vendedor');
        async function exportarYLeer() {
          const crear=URL.createObjectURL, clic=HTMLAnchorElement.prototype.click;
          let blob, filename;
          URL.createObjectURL=value=>{blob=value; return crear.call(URL,value);};
          HTMLAnchorElement.prototype.click=function(){filename=this.download;};
          try {
            exportar.click();
            await esperar(()=>Boolean(blob&&filename));
          } finally { URL.createObjectURL=crear; HTMLAnchorElement.prototype.click=clic; }
          verificar(filename==='control_muestras_vendedores_'+el('hastaFilter').value+'.xlsx'
            &&blob.type==='application/vnd.openxmlformats-officedocument.spreadsheetml.sheet','Descarga un XLSX con la fecha aplicada');
          const buffer=await blob.arrayBuffer();
          const zip=new DataView(buffer), decoder=new TextDecoder(), files={};
          for(let offset=0;zip.getUint32(offset,true)===0x04034b50;){
            const length=zip.getUint32(offset+18,true), nameLength=zip.getUint16(offset+26,true);
            const name=decoder.decode(new Uint8Array(buffer,offset+30,nameLength));
            const start=offset+30+nameLength+zip.getUint16(offset+28,true);
            files[name]=new DOMParser().parseFromString(decoder.decode(new Uint8Array(buffer,start,length)),'application/xml');
            offset=start+length;
          }
          verificar(zip.getUint32(buffer.byteLength-22,true)===0x06054b50&&Object.keys(files).length===7
            &&Object.values(files).every(xml=>!xml.querySelector('parsererror')),'Paquete ZIP y documentos OpenXML válidos');
          verificar([...files['xl/workbook.xml'].querySelectorAll('sheet')].map(node=>node.getAttribute('name')).join('|')
            ==='Detalle por Vendedor|Detalle por Producto'
            &&Boolean(files['xl/_rels/workbook.xml.rels'].querySelector('[Target="worksheets/sheet2.xml"]')),
            'El mismo XLSX contiene dos hojas correctamente registradas');
          return [files['xl/worksheets/sheet1.xml'],files['xl/styles.xml'],files['xl/worksheets/sheet2.xml']];
        }
        const [sheet,styles,hojaProductos]=await exportarYLeer();
        const cell=ref=>sheet.querySelector('c[r="'+ref+'"]');
        verificar(cell('B2').textContent==='0042'&&cell('B2').getAttribute('t')==='inlineStr'
          &&cell('E2').querySelector('v').textContent==='50'&&!cell('E2').hasAttribute('t')
          &&Number(cell('H2').querySelector('v').textContent)===.375,'Código conserva ceros; importe y porcentaje son números');
        verificar(cell('D2').textContent==='1'&&cell('D3').textContent==='1'&&cell('D4').textContent==='1'
          &&cell('A4').textContent==='TOTAL VENDEDOR DE PRUEBA'&&cell('E4').textContent==='70'
          &&cell('A6').textContent==='TOTAL SEGUNDO VENDEDOR'&&cell('A7').textContent==='TOTAL GENERAL'
          &&cell('D7').textContent==='2'&&cell('E7').textContent==='100'&&cell('F7').textContent==='180',
          'Categorías, subtotales distintos por folio y total general');
        verificar(sheet.querySelector('pane').getAttribute('state')==='frozen'
          &&sheet.querySelector('autoFilter').getAttribute('ref')==='A1:H6'
          &&styles.querySelector('numFmt[formatCode="0.0%"]')
          &&[...styles.querySelectorAll('numFmt')].some(format=>format.getAttribute('formatCode')==='"$"#,##0'),
          'Encabezado congelado, filtro y formatos numéricos');
        const celdaProducto=ref=>hojaProductos.querySelector('c[r="'+ref+'"]');
        verificar([...hojaProductos.querySelectorAll('row[r="1"] c')].map(c=>c.textContent).join('|')
          ==='Vendedor|Código vendedor|Categoría|Código producto|Producto|Cantidad|Folios|Valor de Muestras|Venta Potencial PRODIN|Diferencia|% Diferencia'
          &&hojaProductos.querySelector('pane').getAttribute('state')==='frozen'
          &&hojaProductos.querySelector('autoFilter').getAttribute('ref')==='A1:K5','Columnas y controles de la hoja de productos');
        verificar(['A3','B3','C3','D3','E3'].map(ref=>celdaProducto(ref).textContent).join('|')
          ==='Vendedor de prueba|0042|QUIMICOS|PQ01|Producto químico A'
          &&['F3','G3','H3','I3','J3','K3'].every(ref=>celdaProducto(ref).querySelector('v')&&!celdaProducto(ref).hasAttribute('t'))
          &&['F3','G3','H3','I3','J3','K3'].map(ref=>Number(celdaProducto(ref).textContent)).join('|')==='1.5|1|35|50|15|0.3',
          'Datos por producto y seis métricas como números');
        for (const [enHojaProducto,enResumen] of [['H','E'],['I','F'],['J','G']]) {
          const suma=rows=>rows.reduce((total,r)=>total+Number(celdaProducto(enHojaProducto+r).textContent),0);
          verificar(suma([3,4])===Number(cell(enResumen+'2').textContent)&&suma([2,3,4])===Number(cell(enResumen+'4').textContent)
            &&suma([2,3,4,5])===Number(cell(enResumen+'7').textContent),'Conciliación de categoría, vendedor y total de las dos hojas');
        }
        verificar(!filtrosExportados.vendedorId&&filtrosExportados.desde===el('desdeFilter').value
          &&filtrosExportados.hasta===el('hastaFilter').value,'Exportación Todos usa el intervalo aplicado');
        const all=chart();
        el('vendedorFilter').value='42';
        el('vendedorFilter').dispatchEvent(new Event('change'));
        verificar(exportar.disabled,'Los filtros pendientes deshabilitan la exportación anterior');
        el('controlFiltros').requestSubmit();
        await esperar(()=>chart()!==all);
        verificar(chart().data.datasets.map(serie=>serie.data[0]).join(',')==='40,60','El vendedor existente filtra ambas series');
        const selected=chart();
        el('desdeFilter').value='2025-01-01';
        el('hastaFilter').value='2025-01-31';
        el('hastaFilter').dispatchEvent(new Event('change'));
        el('controlFiltros').requestSubmit();
        await esperar(()=>chart()!==selected);
        verificar(JSON.stringify(chart().data)===JSON.stringify(selected.data),'Las fechas generales no cambian la evolución anual');
        const [hojaVendedor,,productosVendedor]=await exportarYLeer();
        verificar(!hojaVendedor.documentElement.textContent.includes('Segundo vendedor')&&hojaVendedor.querySelector('c[r="E5"]').textContent==='70'
          &&!productosVendedor.documentElement.textContent.includes('Segundo vendedor')
          &&filtrosExportados.vendedorId==='42'&&filtrosExportados.desde==='2025-01-01'&&filtrosExportados.hasta==='2025-01-31',
          'Ambas hojas usan el vendedor y rango aplicados');
      }
      parent.postMessage('muestras '+rolMuestras,location.origin);
      return;
    }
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
        if(muestraDashboard){
          verificar(!el('controlEvolucionMensual'),'La sección es exclusiva de Control de Muestras');
          await esperar(()=>el('muestrasMesMonto').textContent==='$100');
          const seccion=el('seccionMuestrasVentas');
          const tablaProductos=el('muestrasProductosMes').closest('table');
          const contenedorTabla=tablaProductos.closest('.tabla-wrapper');
          verificar(el('muestrasHistoricoMonto').textContent==='$220'&&!el('muestrasCategorias')&&!seccion.querySelector('canvas')
            &&el('muestrasProductosTitulo').textContent==='Productos solicitados del mes'&&tablaProductos.tHead.rows[0].cells.length===8,
            'Productos reemplaza la tabla de categorías debajo de las tarjetas');
          const filasProductos=[...tablaProductos.tBodies[0].rows];
          verificar(filasProductos.length===2&&[...filasProductos[0].cells].map(c=>c.textContent).join('|').replace(/\s/g,'')
            ==='PQ03·Fosfaclean|QUIMICOS|2|$60|$100|$40|40%|60%',
            'Una fila por producto con cantidad, importes, diferencia y participación');
          const totalesProductos=[...tablaProductos.tFoot.rows[0].cells].map(c=>c.textContent);
          verificar(totalesProductos[0]==='TOTAL'&&totalesProductos[1]==='3'&&totalesProductos[2]===el('muestrasMesMonto').textContent
            &&totalesProductos[3]===el('muestrasMesPotencial').textContent&&totalesProductos[4]==='$80','Totales concilian con tarjeta');
          verificar(consultaResumenMuestras.size===0,'El resumen usa el mes en curso del servidor, sin códigos de vendedor');
          verificar(contenedorTabla.getBoundingClientRect().right<=innerWidth&&getComputedStyle(contenedorTabla).overflowX==='auto'
            &&(innerWidth>768||contenedorTabla.scrollWidth>contenedorTabla.clientWidth),'Tabla de productos con scroll horizontal en móvil');
          for (const [tipo,valor,folios] of [['Mes','$180','2 folios'],['Historico','$360','4 folios']]) {
            const potencial=el('muestras'+tipo+'Potencial');
            verificar(potencial.textContent===valor&&Number(getComputedStyle(potencial).fontWeight)>=700
              &&el('muestras'+tipo+'Folios').textContent===folios&&potencial.closest('button'),
              'Potencial resaltado, folios y tarjeta clickeable '+tipo);
          }
          verificar(q('.cartera-card')&&el('graficoClientesDistribucion')&&el('tbodyVendedores')
            &&q('#seccionCotizacionesDashboard')&&q('#seccionGuiasDespachoDashboard')&&q('#kpiProgresoPct')
            &&document.getElementById('kpiConcursoCard'),'Secciones previas del Dashboard');
          el('muestrasAbrirMes').click();
          await esperar(()=>el('muestrasDetalleComercial').textContent==='$180');
          const modal=el('muestrasModal');
          const filas=()=>[...el('muestrasDetalleCategorias').rows].map(row=>[...row.cells].map(cell=>cell.textContent.replace(/\s/g,'')));
          verificar(modal.open&&el('muestrasFechas').hidden&&!modal.querySelector('canvas')
            &&/^Muestras del mes — .+ \d{4}$/.test(el('muestrasModalTitulo').textContent)
            &&filas().map(row=>row.join('|')).join(';')==='QUIMICOS|$60|$100|$40|60%;AEROSOLES|$40|$80|$40|40%'
            &&el('muestrasDetalleMonto').textContent===el('muestrasMesMonto').textContent
            &&el('muestrasDetalleComercial').textContent===el('muestrasMesPotencial').textContent
            &&el('muestrasDetalleDiferencia').textContent==='$80','Modal mensual por categoría con totales de la tarjeta');
          const rect=el('muestrasModal').getBoundingClientRect();
          verificar(rect.width>0&&rect.right<=innerWidth&&rect.bottom<=innerHeight,'Modal dentro del viewport');
          el('muestrasCerrar').click();
          await new Promise(resolve=>setTimeout(resolve,30));
          el('muestrasAbrirHistorico').click();
          await esperar(()=>el('muestrasDetalleMonto').textContent==='$130');
          verificar(el('muestrasDesde').value==='2026-01-01'&&el('muestrasHasta').value==='2026-12-13'
            &&!el('muestrasFechas').hidden&&!modal.querySelector('canvas')
            &&filas()[0].join('|')==='AEROSOLES|$130|$290|$160|100%',
            'Histórico abre en el año actual con categorías y sin gráfico');
          verificar(el('muestrasModal').querySelector('.modal-header')&&el('muestrasModal').querySelector('.modal-footer')
            &&getComputedStyle(el('muestrasModal').querySelector('.modal-tabla-wrapper')).overflowX==='auto',
            'El histórico reutiliza marco, cabecera, pie y scroll de tabla');
          el('muestrasDesde').value='2022-01-01';
          el('muestrasHasta').value='2022-01-15';
          el('muestrasFechas').requestSubmit();
          await esperar(()=>el('muestrasDetalleMonto').textContent==='$25');
          verificar(filas()[0].join('|')==='OTRO|$25|$50|$25|100%'&&el('muestrasDetalleComercial').textContent==='$50'
            &&el('muestrasDetalleDiferencia').textContent==='$25'&&el('muestrasHistoricoMonto').textContent==='$220',
            'Actualizar recarga categorías y totales sin cambiar la tarjeta acumulada');
          el('muestrasCerrar').click();
          sinProductosDashboard=true;
          await window.VentasMuestras.cargar();
          verificar(tablaProductos.tBodies[0].textContent==='Sin muestras en el mes actual.'&&tablaProductos.tFoot.rows.length===0,
            'El mes vacío muestra solo el mensaje');
        }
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
    const enlaceLab=q('.nav-module--laboratorio .nav-subitem[href="'+lab+'"]');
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
    verificar(boton('Jefatura Comercial').closest('.nav-module').querySelectorAll('.nav-subitem.is-locked').length===3,
      'Jefatura visible con los accesos interiores bloqueados para usuario sin permiso');
    isAdmin=1;
    window.dispatchEvent(new Event('texpro:auth-updated'));
    await esperar(()=>boton('Jefatura Comercial').closest('.nav-module').querySelectorAll('.nav-subitem:not(.is-locked)').length===3);
    verificar(!boton('Jefatura Comercial').querySelector('.nav-module-lock'),'Admin ve los tres enlaces de Jefatura sin menus explicitos');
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
      const habilitado=menu=>!['ventas_clientes_prospectos','ventas_devoluciones'].includes(menu.codigo)
        &&codigos.some(row=>row.tipo==='P')&&(permiso===true||permiso===menu.codigo);
      const lectura=authReads;
      window.dispatchEvent(new Event('texpro:auth-updated'));
      const enlaces=()=>[...document.querySelectorAll('.nav-module--ventas a.nav-subitem')];
      await esperar(()=>authReads>lectura&&enlaces().length===menusVentas.length&&
        enlaces().every((a,i)=>a.classList.contains('is-locked')===!habilitado(menusVentas[i])));
      const control=boton('Ventas');
      verificar(control.tagName==='BUTTON'&&control.tabIndex===0&&!control.matches('.is-locked')
        &&!control.querySelector('.nav-module-lock'),'El encabezado de Ventas permanece enfocable y sin candado para '+nombre);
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
      frame.hidden=!url.includes('muestras-dashboard')&&!url.includes('muestras=gerencia');
      if(!frame.hidden) frame.style.cssText='position:fixed;inset:0;width:100vw;height:850px;border:0;opacity:0;pointer-events:none';
      frame.src=url;
      document.body.append(frame);
      try {
        await esperar(()=>mensaje!==null);
        verificar(mensaje===esperado,'Navegación de '+url+' devolvió '+mensaje);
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
    await navegar(rutaDashboardVentas+'?caso=principal-y-asociados&muestras-dashboard','Ventas');
    for(const rol of ['gerencia','facturacion','fact-con','ambos','admin','aerosoles','gerencia-aerosoles']) await navegar(rutaMuestras+'?muestras='+rol,'muestras '+rol);
    await navegar(original+'?muestras=otra&permisos-gerencia=revocado','muestras otra');
    await navegar(rutaMuestras+'?muestras=gerencia&permisos-gerencia=individual','muestras gerencia');
    await navegar('/src/modulo/admin/admin/index.html','Accesos individuales de Administración');
    await navegar(original+'?muestras=otra','muestras otra');
    await navegar(original+'?muestras=ventas','muestras ventas');
    for(const rol of ['bodega','laboratorio']) await navegar(original+'?muestras='+rol,'muestras '+rol);
    await navegar(original+'?muestras=ventas&grupo-nuevo','muestras ventas');
    await navegar(rutaMuestras+'?muestras=facturacion&permiso-adicional','muestras facturacion');
    await navegar(rutaMuestras+'?muestras=facturacion&probar-candado',rutaMuestras);
    for(const {url,grupo} of entradasDevoluciones){
      const area={Facturación:'facturacion',Ventas:'ventas',Bodega:'bodega',Laboratorio:'laboratorio'}[grupo];
      for(const rol of ['otra','admin','fact-con',area]) await navegar(url+'?muestras='+rol,url);
      await navegar(url+'?muestras=otra&local','devoluciones otra');
    }
    for(const rol of ['admin','facturacion','ventas','bodega','laboratorio','aerosoles','gerencia','otra']){
      await navegar(original+'?muestras='+rol+'&local','muestras '+rol);
    }
    await navegar(menusVentas.at(-1).url+'?muestras=ventas&caso=sin-p',menusVentas.at(-1).url);
    await navegar(rutaMuestras+'?muestras=sin-permiso',rutaMuestras);
    await navegar(rutaMuestras+'?muestras=aerosoles-sin-permiso',rutaMuestras);
    result='OK '+count;
  } catch(error){
    if(caso||ventasNormal||rolMuestras){parent.postMessage('ERROR '+error.message,location.origin);return;}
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
    file_get_contents($dashboard . '../ventas-request-guard.js') . ';' . file_get_contents($dashboard . 'muestras.js')
    . ';' . file_get_contents($dashboard . 'dashboard.js'),$inline);
file_put_contents($dir . '/dashboard.html', str_replace('</body>', $dashboardInline . '</body>', $htmlDashboard));
$control = $root . '/src/modulo/gerencia/comercial/control-muestras/';
$htmlControl = preg_replace('~<script\b[^>]*>.*?</script>|<link\b[^>]*>~s', '', file_get_contents($control . 'index.html'));
$controlInline = str_replace(file_get_contents($general . 'general.js'),
    file_get_contents($root . '/src/assets/js/xlsx-archive.js') . ';' . file_get_contents($control . 'control-muestras-excel.js')
    . ';' . file_get_contents($control . 'control-muestras.js'), $inline);
file_put_contents($dir . '/control-muestras.html', str_replace('</body>',
    '<style>'.file_get_contents($control . 'control-muestras.css').'</style>'.$controlInline . '</body>', $htmlControl));
$admin = $root . '/src/modulo/admin/admin/';
$htmlAdmin = preg_replace('~<script\b[^>]*>.*?</script>|<link\b[^>]*>~s', '', file_get_contents($admin . 'index.html'));
$adminSetup = <<<'JS'
localStorage.setItem('token','admin-permisos-fixture');
window.confirm = () => true;
const usuario = {id:76,nombre:'Contabilidad prueba',area:'contabilidad',is_active:true,menus:[],perfiles:[]};
const ruta = '/src/modulo/gerencia/comercial/control-muestras/index.html';
const catalogo = [
  [81,'gerencia_control_muestras','Control de Muestras','Gerencia',ruta,false],
  [82,'gerencia_ventas_vendedor','Ventas por Vendedor','Gerencia','/src/modulo/gerencia/comercial/ventas-vendedor/index.html',false],
  [83,'facturacion_control_muestras','Control de Muestras','Facturación',ruta,true],
  [84,'aerosoles_control_muestras','Control de Muestras','Aerosoles',ruta,false],
  [85,'cobranza_control_notas_venta','Control de Notas de Venta','Cobranza','/src/modulo/cobranza/control-notas-venta/index.html',true]
].map(([id,codigo,nombre,grupo,url,directo]) => ({id,codigo,nombre,grupo,url,directo,permitido:directo,activo:true,orden:id,perfiles:[]}));
const cambios = [];
window.fetch = async (url, opts={}) => {
  const path = new URL(url,location.origin).pathname;
  let data = [];
  if(path==='/api/auth/me') return Response.json({ok:true,user:{id:72,is_admin:true,menus:[]}});
  if(path==='/api/admin/usuarios') data = [usuario];
  if(path==='/api/admin/menus') data = catalogo;
  if(path==='/api/admin/usuarios/76/menus') data = {usuario,menus:catalogo};
  if(path==='/api/admin/usuarios/76/menus/81') {
    cambios.push(opts.method);
    catalogo[0].permitido = catalogo[0].directo = opts.method==='POST';
  }
  return Response.json({ok:true,data});
};
JS;
$adminChecks = <<<'JS'
(async () => {
  const boton = id => document.querySelector(`#permSpecificAccess button[data-menu-id="${id}"]`);
  const esperar = async (fn) => {
    for (let i=0;i<60;i++) { if(fn()) return; await new Promise(resolve=>setTimeout(resolve,20)); }
    throw Error('No se actualizó el panel de accesos');
  };
  try {
    await esperar(()=>boton(81)&&boton(85)?.dataset.specificAccessAction==='revoke');
    document.querySelector('.admin-tab[data-tab="permisos"]').click();
    await esperar(()=>boton(81)&&boton(85)?.dataset.specificAccessAction==='revoke');
    if([81,82,83,84,85].some(id=>!boton(id))) throw Error('Falta una fila independiente de permisos');
    boton(81).click();
    await esperar(()=>boton(81)?.dataset.specificAccessAction==='revoke'&&!boton(81).disabled);
    boton(81).click();
    await esperar(()=>boton(81)?.dataset.specificAccessAction==='grant'&&!boton(81).disabled);
    if(cambios.join(',')!=='POST,DELETE'||[83,85].some(id=>boton(id)?.dataset.specificAccessAction!=='revoke')
       ||[82,84].some(id=>boton(id)?.dataset.specificAccessAction!=='grant')) throw Error('Se alteró otro permiso');
    parent.postMessage('Accesos individuales de Administración',location.origin);
  } catch(error) { parent.postMessage('ERROR '+error.message,location.origin); }
})();
JS;
file_put_contents($dir . '/admin.html', str_replace('</body>', '<script>' . $adminSetup . '</script><script>'
    . file_get_contents($admin . 'admin.js') . '</script><script>' . $adminChecks . '</script></body>', $htmlAdmin));
file_put_contents($dir . '/router.php', <<<'PHP'
<?php
$path=parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (in_array($path,['/src/modulo/general/general/index.html','/src/modulo/ventas/otra-pagina/index.html',
    '/src/modulo/ventas/clientes-prospectos/index.html','/src/modulo/cobranza/clientes-prospectos/index.html',
    '/src/modulo/facturacion/devoluciones/index.html','/src/modulo/ventas/devoluciones/index.html',
    '/src/modulo/laboratorio/devoluciones/index.html','/src/modulo/bodega/devoluciones/index.html'],true)) {
    header('Content-Type: text/html; charset=utf-8');
    readfile(__DIR__ . '/fixture.html');
} elseif ($path === '/src/modulo/ventas/dashboard/index.html') {
    header('Content-Type: text/html; charset=utf-8');
    readfile(__DIR__ . '/dashboard.html');
} elseif ($path === '/src/modulo/gerencia/comercial/control-muestras/index.html') {
    header('Content-Type: text/html; charset=utf-8');
    readfile(__DIR__ . '/control-muestras.html');
} elseif ($path === '/src/modulo/admin/admin/index.html') {
    header('Content-Type: text/html; charset=utf-8');
    readfile(__DIR__ . '/admin.html');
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
            '--window-size=' . $width . ',900','--virtual-time-budget=12000','--dump-dom','--user-data-dir=' . $dir . '/perfil-' . $width,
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
