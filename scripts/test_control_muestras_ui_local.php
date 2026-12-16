<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$page = "$root/src/modulo/gerencia/comercial/control-muestras";
$dir = sys_get_temp_dir().'/control-muestras-ui-'.bin2hex(random_bytes(5));
mkdir($dir, 0700);
$html = file_get_contents("$page/index.html");
$styles = '';
preg_match_all('~<link[^>]+href="([^"?]+)(?:\?[^"]*)?"[^>]*>~', $html, $links);
foreach ($links[1] as $link) {
    if (str_ends_with($link, '.css') && is_file("$page/$link")) $styles .= file_get_contents("$page/$link");
}
$html = preg_replace('~<script\b[^>]*>.*?</script>|<link\b[^>]*>~s', '', $html);
$mock = <<<'JS'
const scenario = new URLSearchParams(location.search).get('rol');
const ancho = Number(new URLSearchParams(location.search).get('ancho'));
const comercial = ['gerencia','admin','directo'].includes(scenario);
const contexto = {admin:'facturacion',directo:''}[scenario] ?? scenario;
const base = {folios:4,valorMuestras:120000,ventaPotencial:500000,diferencia:380000,porcentajeDiferencia:76};
const vendedor = {...base,usuarioId:1,codigoPrincipal:'10',vendedor:'Ana Demo',lineas:[{...base,linea:'Químicos',monto:120000,participacion:100}],productos:[]};
const nuevos = [
  {codigo:'0001',cliente:'Empresa A',venta:2500000},
  {codigo:'0002',cliente:'Empresa B',venta:500000},
  {codigo:'0003',cliente:'Empresa C',venta:400000}
];
const recuperados = [
  {codigo:'0004',cliente:'Empresa D',ultimaCompra:'2025-04-01',venta:430500},
  {codigo:'0005',cliente:'Empresa E',ultimaCompra:'2025-04-02',venta:280000}
];
const sellers = comercial ? [
  {...vendedor,venta:12643243,clientesNuevos:3,ventaClientesNuevos:3400000,clientesRecuperados:2,ventaClientesRecuperados:710500},
  {...vendedor,usuarioId:2,vendedor:'Luis Demo',venta:15643243,clientesNuevos:1,ventaClientesNuevos:5900000,
    clientesRecuperados:1,ventaClientesRecuperados:3700000},
] : [vendedor];
const pedidos = [];
let excel;
window.appSidebarReady = Promise.resolve().then(() => {
  if (!contexto) return;
  document.getElementById('sidebarNav').innerHTML = '<a data-menu-muestras="'+contexto+'_control_muestras" aria-current="page"></a>';
});
window.Chart = class { constructor(canvas,options) { canvas.dataset.grafico = options.type; } destroy() {} };
window.TexproXlsx = {archive: data => { excel = data; return new Blob(['Excel']); }};
const clickOriginal = HTMLAnchorElement.prototype.click;
HTMLAnchorElement.prototype.click = function() { if(!this.download) clickOriginal.call(this); };
window.fetch = async url => {
  const req = new URL(url,location.origin);
  pedidos.push(req);
  const recurso = req.pathname.split('/').at(-1);
  const params = req.searchParams;
  const ok = data => new Response(JSON.stringify({ok:true,...data}));
  if (recurso==='vendedores') return ok({vendedores:[{...vendedor,nombre:vendedor.vendedor}]});
  if (recurso==='vendedor-detalle') return ok({resumen:base,items:[]});
  if (recurso==='clientes') return ok({clientes:params.get('tipo')==='nuevos'?nuevos:recuperados});
  if (recurso==='productos') return ok({productos:[{codigo:'SILITEX',producto:'Silitex',cantidad:20,venta:2500000}],desgloseDisponible:true});
  return ok({vendedores:sellers,resumen:base,filtros:{desde:params.get('desde'),hasta:params.get('hasta')},
    lineas:vendedor.lineas,evolucion:[{...base,fecha:params.get('desde')}],
    evolucionMensual:{anio:2026,meses:[{montoMuestras:120000,ventaPotencial:500000}]},
    capacidades:{vistaBase:true,detalleComercial:comercial}});
};
JS;
$checks = <<<'JS'
(async()=>{
  let checks=0;
  const el=id=>document.getElementById(id);
  const test=(ok,mensaje)=>{if(!ok)throw new Error(mensaje);checks++;};
  const wait=async predicate=>{
    for(let n=0;n<80;n++){if(predicate())return;await new Promise(resolve=>setTimeout(resolve,20));}
    throw new Error('Tiempo agotado tras '+checks+' comprobaciones');
  };
  const out=document.createElement('output');
  out.id='muestras-test';
  try{
    await wait(()=>!el('exportarMuestrasVendedores').disabled);
    const tabla=document.querySelector('.control-vendedores'), scroll=tabla.parentElement;
    test(tabla.tHead.rows[0].cells.length===(comercial?10:7)&&tabla.tBodies[0].rows[0].cells.length===(comercial?10:7),
      'Columnas según capacidad');
    test(el('kpiMuestras').textContent.includes('$120.000')&&el('chartLineas').dataset.grafico==='doughnut'
      &&el('chartEvolucion').dataset.grafico==='line'&&el('chartEvolucionMensual').dataset.grafico==='bar','KPI y gráficos de muestras');
    test(innerWidth===ancho&&scroll.getBoundingClientRect().right<=innerWidth&&document.documentElement.scrollWidth<=innerWidth,
      'La tabla conserva el scroll local al ancho solicitado');
    test(ancho>500||scroll.scrollWidth>scroll.clientWidth,'Scroll horizontal móvil');
    const contextoEsperado=contexto ? contexto+'_control_muestras' : null;
    test(pedidos[0].searchParams.get('contexto')===contextoEsperado,'Contexto del alias activo');
    el('exportarMuestrasVendedores').click();
    await wait(()=>excel);
    const xml=excel['xl/worksheets/sheet1.xml'];
    test(xml.includes('Valor de Muestras')&&xml.includes('TOTAL GENERAL')
      &&xml.includes('Clientes Recuperados')===comercial&&xml.includes('12643243')===comercial,'Exportación según capacidad');
    test(comercial
      ? xml.includes('Venta Clientes Nuevos')&&xml.includes('Venta Clientes Recuperados')
        &&xml.includes('<c r="K3" s="3"><v>3400000</v>')&&xml.includes('<c r="M3" s="3"><v>710500</v>')
      : xml.includes('autoFilter ref="A1:H')&&!xml.includes('Venta Clientes Nuevos')&&!xml.includes('Venta Clientes Recuperados'),
      'Montos comerciales en Excel con formato CLP y estándar intacto');
    if(comercial) {
      test(tabla.textContent.includes('$12.643.243'),'Venta CLP completa');
      tabla.querySelector('[data-sort="venta"]').click();
      test(tabla.querySelector('[data-sort="venta"]').closest('th').getAttribute('aria-sort')==='ascending','Ordenamiento comercial');
      for(const [key,label] of [['clientesNuevos','Nuevos'],['clientesRecuperados','Recuperados']]) {
        const sort=tabla.querySelector('[data-sort="'+key+'"]');
        test(sort.firstChild.textContent.trim()===label&&getComputedStyle(sort.closest('th')).textAlign==='center',
          'Encabezado corto y centrado para '+label);
        sort.click();
        test(tabla.tBodies[0].rows[0].dataset.vendedor==='2','Orden ascendente por cantidad de '+label);
        sort.click();
        test(tabla.tBodies[0].rows[0].dataset.vendedor==='1','Orden descendente por cantidad de '+label);
      }
      const botonNuevos=tabla.querySelector('[data-vendedor="1"] [data-clientes="nuevos"]');
      const botonRecuperados=tabla.querySelector('[data-vendedor="1"] [data-clientes="recuperados"]');
      for(const [boton,cantidad,monto] of [[botonNuevos,'3','$3.400.000'],[botonRecuperados,'2','$710.500']]) {
        const [a,b]=boton.children;
        const rectA=a.getBoundingClientRect(), rectB=b.getBoundingClientRect();
        const rectBoton=boton.getBoundingClientRect();
        const rectCelda=boton.closest('td').getBoundingClientRect();
        const centro=rect=>rect.left+rect.width/2;
        test(a.textContent===cantidad&&b.textContent===monto&&rectA.bottom<rectB.top
          &&Math.abs(centro(rectA)-centro(rectB))<1&&Math.abs(centro(rectA)-centro(rectCelda))<1
          &&rectBoton.width>rectCelda.width/2&&rectCelda.width<200,'Cantidad y monto apilados y centrados dentro del control compacto');
      }
      const concilia = (dialogo,boton) => {
        const filas=[...dialogo.querySelectorAll('tbody tr')];
        const monto=filas.reduce((total,fila)=>total+Number(fila.querySelector('.numero').textContent.replace(/[^0-9]/g,'')),0);
        return filas.length===Number(boton.children[0].textContent)
          &&monto===Number(boton.children[1].textContent.replace(/[^0-9]/g,''));
      };
      botonNuevos.focus();
      botonNuevos.click();
      const clientes=el('muestrasClientesComerciales');
      await wait(()=>clientes?.querySelector('tbody button'));
      test(clientes.open&&clientes.textContent.includes('Clientes Nuevos')&&clientes.textContent.includes('Ana Demo')
        &&clientes.textContent.includes('$2.500.000')&&!clientes.textContent.includes('Última compra previa'),'Modal de nuevos');
      test(concilia(clientes,botonNuevos),'Nuevos abre desde su celda y concilia cantidad y monto');
      const params=pedidos.find(r=>r.pathname.endsWith('/clientes')).searchParams;
      test(params.get('desde')===el('desdeFilter').value&&params.get('hasta')===el('hastaFilter').value
        &&params.get('vendedorId')==='1'&&params.get('tipo')==='nuevos','Rango y vendedor en detalle');
      const botonProducto=clientes.querySelector('tbody button');
      botonProducto.focus();
      botonProducto.click();
      const productos=el('muestrasProductosComerciales');
      await wait(()=>productos?.textContent.includes('SILITEX'));
      const rect=productos.getBoundingClientRect();
      test(productos.open&&clientes.open&&productos.textContent.includes('Empresa A')&&productos.textContent.includes('$2.500.000'),
        'Desglose en segundo modal');
      test(rect.left>0&&rect.right<innerWidth&&rect.bottom<innerHeight,'Modal dentro de la ventana');
      productos.querySelector('.modal-cerrar').click();
      test(!productos.open&&clientes.open&&document.activeElement===botonProducto,'Cerrar productos devuelve el foco al cliente');
      clientes.querySelector('.modal-cerrar').click();
      test(!clientes.open&&document.activeElement===botonNuevos,'Cerrar clientes devuelve el foco a la tabla');
      botonRecuperados.children[1].click();
      await wait(()=>clientes.textContent.includes('01/04/2025'));
      test(clientes.open&&clientes.textContent.includes('Clientes Recuperados'),'Recuperados con última compra previa');
      test(concilia(clientes,botonRecuperados),'Recuperados abre desde el monto y concilia cantidad y monto');
      clientes.querySelector('.modal-cerrar').click();
    } else {
      test(!document.querySelector('[data-comercial], .control-comercial-dialogo')&&!tabla.textContent.includes('$12.643.243')
        &&!tabla.textContent.includes('Nuevos')&&!tabla.textContent.includes('Recuperados'),
        'Vista estándar sin columnas, modales ni montos comerciales');
    }
    tabla.querySelector('[data-detail]').click();
    await wait(()=>pedidos.some(r=>r.pathname.endsWith('/vendedor-detalle')));
    test(!el('detalleLayer').hidden,'El detalle original sigue disponible');
    el('detalleCerrar').click();
    out.textContent='OK '+checks;
  }catch(error){out.textContent='ERROR '+error.message;}
  document.body.append(out);
})();
JS;
$js = $mock.';'.file_get_contents("$page/control-muestras-excel.js").';'.file_get_contents("$page/control-muestras.js").';'.$checks;
file_put_contents("$dir/page.html",str_replace('</body>',"<style>$styles</style><script>$js</script></body>",$html));
$socket = stream_socket_server('tcp://127.0.0.1:0');
if (!$socket) throw new RuntimeException('No se pudo reservar un puerto local.');
$host = stream_socket_get_name($socket, false);
fclose($socket);
$server = proc_open([PHP_BINARY,'-S',$host,'-t',$dir],
    [1=>['file',"$dir/server.log",'w'],2=>['file',"$dir/server.log",'a']],$pipes);
if (!is_resource($server)) throw new RuntimeException('No se pudo iniciar el servidor local.');
$chrome = 'C:/Program Files/Google/Chrome/Application/chrome.exe';
$total = 0;
try {
    foreach ([[1440,'gerencia'],[900,'gerencia'],[500,'gerencia'],[1440,'facturacion'],[900,'aerosoles'],[500,'laboratorio'],
        [900,'admin'],[1440,'directo']] as [$width,$rol]) {
        $anchoVentana = $width + 16;
        $proc = proc_open([$chrome,'--headless','--disable-gpu','--disable-background-networking','--no-first-run',
            "--window-size=$anchoVentana,900",'--virtual-time-budget=8000','--dump-dom',"--user-data-dir=$dir/profile-$width-$rol",
            "http://$host/page.html?rol=$rol&ancho=$width"],[1=>['pipe','w'],2=>['file',"$dir/chrome.log",'a']],$browser);
        $dom = stream_get_contents($browser[1]);
        fclose($browser[1]);
        proc_close($proc);
        if (!preg_match('~<output id="muestras-test">OK (\d+)</output>~',$dom,$match)) {
            file_put_contents("$dir/error-$width-$rol.html",$dom);
            preg_match('~<output id="muestras-test">([^<]*)</output>~',$dom,$error);
            throw new RuntimeException(($error[1] ?? 'Sin resultado')." ($width, $rol) en $dir");
        }
        $total += (int)$match[1];
        echo "$width px / $rol: $match[1] comprobaciones.\n";
    }
} finally {
    proc_terminate($server);
    proc_close($server);
}
echo "OK $total comprobaciones UI de Control de Muestras.\n";
