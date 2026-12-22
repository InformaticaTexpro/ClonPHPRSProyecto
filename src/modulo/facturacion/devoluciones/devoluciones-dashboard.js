export const columnasProducto = ['Código','Producto','Total devoluciones','Producto en mal estado','Con ingreso a PNC','PNC definitivo'];
export const valoresProducto = producto => [
  producto.codigo,producto.producto,producto.total,producto.mal_estado,producto.ingreso_pnc,producto.pnc_definitivo,
];
export const columnasProductoMotivo = ['Código de producto','Descripción del producto','Motivo de devolución','Cantidad de devoluciones','Con ingreso a PNC','PNC definitivo'];
export const valoresProductoMotivo = producto => [
  producto.codigo,producto.producto,producto.motivo,producto.total,producto.ingreso_pnc,producto.pnc_definitivo,
];

const indicadores = [
  ['total','Total devoluciones','Expedientes ingresados en el período','azul','M6 3h12v18H6z M9 8h6 M9 12h6'],
  ['mal_estado','Producto en mal estado','Devoluciones por deterioro o mal estado','rojo','M12 3l9 17H3z M12 9v5 M12 17h.01'],
  ['ingreso_pnc','Con ingreso a PNC','Expedientes con ingreso administrativo a PNC','naranja','M3 5h18v15H3z M8 9v6h8'],
  ['pnc_definitivo','PNC definitivo','Expedientes con clasificación técnica definitiva PNC','rechazo','M6 6l12 12M18 6L6 18'],
];

function iconoIndicador(trazo) {
  const ns='http://www.w3.org/2000/svg';
  const svg=document.createElementNS(ns,'svg');
  svg.setAttribute('viewBox','0 0 24 24');
  svg.setAttribute('aria-hidden','true');
  const path=document.createElementNS(ns,'path');
  path.setAttribute('d',trazo);
  svg.append(path);
  return svg;
}

export function configurarDashboard({panel,boton,nodo,api,tabla,medida,estampa,rotulo}) {
  const form = panel.querySelector('form');
  const consultar = form.querySelector('[type="submit"]');
  const exportar = panel.querySelector('[data-exportar]');
  const estado = panel.querySelector('[data-estado]');
  const resultados = panel.querySelector('[data-resultados]');
  let consulta;
  let ultimo;
  let vigente = false;
  let exportando = false;
  let archivo;
  let motivoSeleccionado = '';
  const formatoPorcentaje = new Intl.NumberFormat('es-CL',{style:'percent',maximumFractionDigits:1});

  const fecha = new Date();
  const hoy = [fecha.getFullYear(),fecha.getMonth()+1,fecha.getDate()].map(n=>String(n).padStart(2,'0')).join('-');
  form.elements.desde.value = hoy.slice(0,7)+'-01';
  form.elements.hasta.value = hoy;

  function periodo() {
    return {desde:form.elements.desde.value,hasta:form.elements.hasta.value};
  }

  function coincide(a,b) {
    return Boolean(a && a.desde===b.desde && a.hasta===b.hasta);
  }

  function actualizarControles() {
    const seleccionado = periodo();
    consultar.disabled = coincide(consulta?.periodo,seleccionado);
    exportar.disabled = exportando || Boolean(consulta) || !vigente || !coincide(ultimo?.periodo,seleccionado);
  }

  function graficar(titulo, grupos, seleccionar = null) {
    const caja = nodo('section',null,{class:'dev-distribucion'});
    caja.append(nodo('h3',titulo));
    if (!grupos.length) caja.append(nodo('p','Sin antecedentes en este período.'));
    for (const g of grupos) {
      const fila = nodo(seleccionar?'button':'div',null,{class:'dev-barra-estadistica'});
      if (seleccionar) {
        fila.type='button';
        fila.dataset.motivo='motivo:'+g.codigo;
        fila.setAttribute('aria-controls','dev-productos-motivo');
        fila.addEventListener('click',()=>seleccionar(fila.dataset.motivo));
      }
      if (g.codigo==='DEV06') fila.classList.add('dev-barra-mal-estado');
      const porcentaje = formatoPorcentaje.format(g.porcentaje/100);
      fila.append(nodo('span',g.nombre),nodo('strong',medida(g.total)+' · '+porcentaje),
        nodo('progress',null,{max:'100',value:String(g.porcentaje),'aria-hidden':'true'}));
      caja.append(fila);
    }
    return caja;
  }

  function listarProductos(contenedor,columnas,valores) {
    const listado=nodo('div');
    const alternar=nodo('button','Ver todos los productos',{type:'button',class:'btn-buscar btn-buscar--ghost'});
    let todos=false;
    const mostrar=()=>{
      const filas=todos?valores:valores.slice(0,10);
      listado.replaceChildren();
      if (filas.length) tabla(listado,columnas,filas).classList.add('dev-tabla-adaptable');
      else listado.append(nodo('p','No hay productos para esta selección.'));
      alternar.textContent=todos?'Mostrar 10 principales':'Ver todos los productos';
      alternar.setAttribute('aria-expanded',String(todos));
    };
    alternar.addEventListener('click',()=>{todos=!todos;mostrar();});
    mostrar();
    contenedor.replaceChildren(listado);
    if (valores.length>10) contenedor.append(alternar);
  }

  function dibujar({periodo,resumen}) {
    const kpis = nodo('div',null,{class:'dev-estadisticas-kpis'});
    for (const [clave,nombre,descripcion,color,trazo] of indicadores) {
      const kpi = nodo('article',null,{class:'kpi-card dev-estadistica-kpi dev-estadistica-kpi--'+color});
      const icono = nodo('div',null,{class:'kpi-icono'});
      icono.append(iconoIndicador(trazo));
      const contenido = nodo('div',null,{class:'kpi-info'});
      contenido.append(nodo('strong',medida(resumen[clave]),{class:'kpi-valor'}),nodo('span',nombre,{class:'kpi-label'}),
        nodo('small',descripcion,{class:'dev-muted'}));
      kpi.append(icono,contenido);
      kpis.append(kpi);
    }
    const encabezado = nodo('div',null,{class:'dev-actions dev-periodo-estadistico'});
    encabezado.append(nodo('strong','Período consultado: '+estampa(periodo.desde)+' al '+estampa(periodo.hasta)));
    if (resumen.contiene_simulados) encabezado.append(nodo('span','Incluye expedientes simulados',{class:'dev-badge dev-badge--pendiente'}));
    resultados.replaceChildren(encabezado,kpis);
    if (!resumen.total) {
      resultados.append(nodo('p','No se registraron devoluciones durante este período.'));
      return;
    }

    const productosMotivo = nodo('section',null,{class:'dev-productos-estadisticos dev-productos-motivo',id:'dev-productos-motivo'});
    const controles = nodo('div',null,{class:'dev-filtro-motivo'});
    const etiqueta = nodo('label','Motivo de devolución');
    const filtro = nodo('select',null,{name:'motivo_dashboard'});
    filtro.append(nodo('option','Todos los motivos',{value:''}));
    for (const motivo of resumen.catalogo_motivos) {
      filtro.append(nodo('option',motivo.nombre,{value:'motivo:'+motivo.codigo}));
    }
    etiqueta.append(filtro);
    const limpiar=nodo('button','Restablecer motivo',{type:'button',class:'btn-buscar btn-buscar--ghost'});
    controles.append(etiqueta,limpiar);
    const aplicado=nodo('p',null,{class:'dev-muted',role:'status'});
    const tablaMotivos=nodo('div');
    productosMotivo.append(nodo('h3','Productos por motivo de devolución'),controles,aplicado,tablaMotivos);
    const seleccionar=valor=>{
      filtro.value=valor;
      motivoSeleccionado=filtro.value;
      limpiar.disabled=!motivoSeleccionado;
      motivos.querySelectorAll('[data-motivo]').forEach(b=>b.setAttribute('aria-pressed',String(b.dataset.motivo===motivoSeleccionado)));
      const filas=resumen.productos_por_motivo.filter(p=>!motivoSeleccionado || motivoSeleccionado==='motivo:'+p.motivo_codigo);
      aplicado.textContent=motivoSeleccionado==='motivo:'?
        'Incluye ítems sin motivo aunque otros productos del expediente tengan uno registrado.':
        medida(filas.length)+(filas.length===1?' combinación de producto y motivo':' combinaciones de producto y motivo');
      listarProductos(tablaMotivos,columnasProductoMotivo,filas.map(valoresProductoMotivo));
    };
    filtro.addEventListener('change',()=>seleccionar(filtro.value));
    limpiar.addEventListener('click',()=>{seleccionar('');filtro.focus();});
    const motivos = graficar('Motivos de devolución',resumen.motivos,seleccionar);
    motivos.classList.add('dev-analisis-motivos');
    motivos.append(nodo('small','Un expediente puede tener varios motivos. Los porcentajes se calculan sobre el total y pueden sumar más de 100 %.'));
    if (resumen.motivos.some(m=>m.codigo==='')) {
      motivos.append(nodo('small','Sin antecedentes de motivo cuenta solo expedientes sin ningún motivo identificable.'));
    }
    seleccionar([...filtro.options].some(o=>o.value===motivoSeleccionado)?motivoSeleccionado:'');
    const destinos = graficar('Destinos autorizados',resumen.destinos);
    destinos.append(nodo('small','Un expediente puede tener varios destinos. Su confirmación física puede estar pendiente.'));
    const productos = nodo('section',null,{class:'dev-productos-estadisticos'});
    const tablaGeneral=nodo('div');
    productos.append(nodo('h3','Productos con mayor frecuencia de devolución'),tablaGeneral);
    listarProductos(tablaGeneral,columnasProducto,resumen.productos.map(valoresProducto));
    resultados.append(motivos,productosMotivo,destinos,productos);
  }

  async function cargar() {
    if (!form.reportValidity()) return;
    const seleccionado = periodo();
    if (vigente && coincide(ultimo?.periodo,seleccionado)) return;
    if (coincide(consulta?.periodo,seleccionado)) return;
    consulta?.control.abort();
    const actual = {periodo:seleccionado,control:new AbortController()};
    consulta = actual;
    actualizarControles();
    estado.textContent = 'Consultando devoluciones…';
    panel.setAttribute('aria-busy','true');
    try {
      const datos = await api('/estadisticas?'+new URLSearchParams(seleccionado),{signal:actual.control.signal});
      if (consulta!==actual) return;
      ultimo = datos;
      vigente = true;
      dibujar(datos);
      estado.textContent = coincide(periodo(),datos.periodo)?'':'Consulte las fechas seleccionadas para actualizar el período mostrado.';
    } catch (error) {
      if (consulta===actual) estado.textContent=error.message;
    } finally {
      if (consulta===actual) {
        consulta=null;
        panel.removeAttribute('aria-busy');
        actualizarControles();
      }
    }
  }

  function invalidar() {
    if (!ultimo && !consulta) return;
    vigente=false;
    consulta?.control.abort();
    consulta=null;
    panel.removeAttribute('aria-busy');
    estado.textContent='Hubo cambios en las devoluciones. Consulte para actualizar los resultados.';
    actualizarControles();
  }

  form.addEventListener('input',()=>{
    const p=periodo();
    form.elements.hasta.setCustomValidity(p.desde && p.hasta && p.desde>p.hasta?'La fecha hasta debe ser igual o posterior a la fecha desde.':'');
    if (ultimo && vigente && !consulta) {
      estado.textContent=coincide(ultimo.periodo,p)?'':'Consulte las fechas seleccionadas para actualizar el período mostrado.';
    }
    actualizarControles();
  });
  form.addEventListener('submit',evento=>{evento.preventDefault();cargar();});
  boton.addEventListener('click',()=>{
    panel.hidden=!panel.hidden;
    boton.setAttribute('aria-expanded',String(!panel.hidden));
    boton.querySelector('span').textContent=panel.hidden?'Dashboard':'Ocultar Dashboard';
    if (!panel.hidden && (!ultimo || !vigente)) cargar();
  });
  exportar.addEventListener('click',async()=>{
    if (exportar.disabled) return;
    const mostrado=ultimo;
    exportando=true;
    actualizarControles();
    estado.textContent='Preparando Excel…';
    try {
      const datos=await api('/estadisticas/exportacion?'+new URLSearchParams({...mostrado.periodo,revision:mostrado.revision}));
      archivo ??= import('./devoluciones-excel.js?v=20.0.0').catch(error=>{archivo=null;throw error;});
      const {generarExcel,descargarExcel}=await archivo;
      if (ultimo!==mostrado || !vigente || !coincide(periodo(),mostrado.periodo)) {
        estado.textContent='El período mostrado cambió durante la exportación.';
        return;
      }
      descargarExcel(generarExcel(datos,rotulo),datos.periodo);
      estado.textContent='Archivo Excel generado.';
    } catch (error) {
      if (error.status===409) invalidar();
      estado.textContent=error.message || 'No se pudo generar el archivo Excel.';
    } finally {
      exportando=false;
      actualizarControles();
    }
  });
  actualizarControles();
  return invalidar;
}
