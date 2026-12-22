const base = '/api/devoluciones';
const root = document.querySelector('#devoluciones-flujo');
const panel = root.querySelector('#dev-expediente');
const bandeja = root.querySelector('#dev-bandeja');
const listado = root.querySelector('#dev-listado');
const aviso = root.querySelector('#dev-aviso');
const indicadores = root.querySelector('#dev-indicadores');
const roles = new Set();
let contexto;
let seleccionado;
let detalleVigente;
let invalidarDashboard;
let solicitud = 0;
let consulta = 0;
let expedientes = [];
let paginas = null;
let ambito = 'todos';
let posicion = 0;

function nodo(tag, contenido, atributos = {}) {
  const elemento = document.createElement(tag);
  if (contenido != null) elemento.textContent = contenido;
  for (const [clave, valor] of Object.entries(atributos)) elemento.setAttribute(clave, valor);
  return elemento;
}

const etiquetas = {
  NO_RECIBIDO:'Pendiente de recepción', RECEPCION_PARCIAL:'Recepción parcial', RECIBIDO:'Recibido', DERIVADO:'Derivado',
  CERRADO:'Cerrado', CERRADA:'Cerrada', BORRADOR:'Pendiente de regularización', PENDIENTE_RESPALDO:'Validación solicitada',
  EN_REVISION:'En revisión', AUTORIZADA:'Autorizada', RESUELTA:'Regularizada', ANULADA:'Anulada', ANULADO:'Anulado',
  RECHAZADA:'Rechazada', PENDIENTE:'Pendiente de verificación', OBSERVADO:'Observado', SIMULADO:'Simulado',
  VERIFICADO:'Verificado', NO_APLICA:'No aplica', REGISTRADO:'Registrado', ACTIVA:'Activa',
  BOD102:'Bodega 102', BOD101:'Bodega 101', PNC:'PNC', SELLADO_APTO:'Sellado y apto', ABIERTO:'Abierto',
  DANADO:'Envase dañado', EN_DUDA:'Condición dudosa', FACTURA:'Factura', GUIA:'Guía de Despacho',
  NOTA_CREDITO:'Nota de Crédito', INGRESO:'Guía de Entrada', TRASLADO:'Traslado entre bodegas', CONSUMO_INTERNO:'Guía de Salida por consumo',
  SIN_MODIFICACION:'Regularización sin Nota de Crédito', CREAR:'Creación de devolución', MOVIMIENTO:'Asociación de documento',
  FIN_RECEPCION:'Recepción finalizada', RECIBIR:'Recepción registrada', EVALUAR:'Evaluación técnica registrada',
  CERRAR_FISICO:'Gestión física finalizada', CERRAR_COMERCIAL:'Gestión comercial finalizada',
  INFORMAR_DIFERENCIA:'Diferencia física informada', RESOLVER_DIFERENCIA:'Diferencia física resuelta',
};

const etiquetasHistorial = {
  INGRESAR:'Devolución ingresada', APROBAR:'Devolución aprobada',
  REGULARIZAR:'Regularización comercial registrada', RECTIFICAR_NC:'Rectificación de regularización comercial',
  GUARDAR_DOCUMENTOS:'Documentos de inventario registrados', CONFIRMAR_DESTINOS:'Destinos físicos confirmados',
  CONFIRMAR:'Destino físico confirmado', CERRAR_AMBAS:'Devolución finalizada',
  VERIFICAR_NC:'Revisión de Nota de Crédito', VERIFICAR_MOVIMIENTO:'Revisión de documento de inventario',
  RECTIFICAR_EVALUACION:'Rectificación de evaluación técnica', RECTIFICAR_MOVIMIENTO:'Rectificación de documento de inventario',
  AGREGAR_ITEM:'Producto agregado', ORIGEN:'Documento de origen asociado', DIRECCIONAR:'Destino inicial asignado',
  DERIVAR_PNC:'Derivación a PNC', SOLICITAR:'Validación del vendedor solicitada',
  RESPONDER:'Respuesta del vendedor registrada', ACEPTAR:'Validación del vendedor aceptada',
  ACLARAR:'Aclaración solicitada al vendedor', RETIRAR_VALIDACION:'Solicitud de validación retirada',
  REABRIR:'Gestión reabierta',
};

const confirmaciones = {
  ingresar:'Devolución ingresada correctamente.',
  aprobar:'Devolución aprobada y derivada correctamente.',
  regularizar:'Regularización comercial registrada correctamente.',
  'verificar-nc':'Asociación de Nota de Crédito actualizada.',
  'rectificar-nc':'Regularización rectificada correctamente.',
  evaluar:'Evaluación técnica registrada correctamente.',
  'rectificar-evaluacion':'Evaluación técnica rectificada correctamente.',
  confirmar:'Destino físico confirmado correctamente.',
  'confirmar-destinos':'Destinos físicos confirmados correctamente.',
  'cerrar-fisico':'Gestión física finalizada correctamente.',
  'cerrar-comercial':'Gestión comercial finalizada correctamente.',
  'cerrar-ambas':'Devolución finalizada correctamente.',
  recibir:'Recepción registrada correctamente.',
  'fin-recepcion':'Recepción finalizada correctamente.',
  direccionar:'Destino inicial registrado correctamente.',
  'derivar-pnc':'Derivación a PNC registrada correctamente.',
  movimiento:'Documento de inventario registrado correctamente.',
  'guardar-documentos':'Documentos de inventario registrados correctamente.',
  'verificar-movimiento':'Asociación de documento de inventario actualizada.',
  'rectificar-movimiento':'Documento de inventario rectificado correctamente.',
  'informar-diferencia':'Diferencia física informada correctamente.',
  'resolver-diferencia':'Diferencia física resuelta correctamente.',
  origen:'Documento de origen asociado correctamente.',
  'agregar-item':'Producto agregado correctamente.',
  solicitar:'Solicitud de validación registrada correctamente.',
  responder:'Respuesta del vendedor registrada correctamente.',
  aceptar:'Validación del vendedor aceptada correctamente.',
  aclarar:'Solicitud de aclaración registrada correctamente.',
  'retirar-validacion':'Solicitud de validación retirada correctamente.',
  reabrir:'Gestión reabierta correctamente.',
};

function mensajeOperacion(accion,datos,antes,despues) {
  const pendiente=d=>['PENDIENTE','OBSERVADO'].includes(d.estado_verificacion);
  if (accion==='regularizar' && datos.tipo==='SIN_MODIFICACION') {
    return 'Regularización sin Nota de Crédito registrada correctamente.';
  }
  if (['regularizar','verificar-nc'].includes(accion)) {
    const previas=new Set(antes?.resoluciones.map(r=>String(r.id)));
    const notas=despues.resoluciones.filter(r=>r.tipo==='NOTA_CREDITO' && r.estado==='ACTIVA' &&
      (datos.resolucion_id?String(r.id)===String(datos.resolucion_id):!previas.has(String(r.id)) && r.documento_folio===datos.folio));
    if (notas.some(pendiente)) return 'Referencia de Nota de Crédito guardada. Pendiente de verificación.';
  }
  if (['aprobar','movimiento','verificar-movimiento','guardar-documentos','direccionar','derivar-pnc'].includes(accion)) {
    const previos=new Set(antes?.movimientos.map(m=>String(m.id)));
    const solicitados=new Set(Object.keys(datos.documentos || {}));
    if (datos.movimiento_id) solicitados.add(String(datos.movimiento_id));
    const movimientos=despues.movimientos.filter(m=>m.estado==='REGISTRADO' &&
      (solicitados.size?solicitados.has(String(m.id)):!previos.has(String(m.id))));
    if (movimientos.some(pendiente)) {
      if (accion==='aprobar') return 'Devolución aprobada. Hay Guías de Entrada pendientes de verificación.';
      if (accion==='guardar-documentos') return 'Documentos registrados. Hay referencias pendientes de verificación.';
      return 'Gestión registrada. El documento de inventario queda pendiente de verificación.';
    }
  }
  if (accion.startsWith('cerrar-') && despues.cabecera.cerrado_en) return confirmaciones['cerrar-ambas'];
  return confirmaciones[accion] || 'Operación registrada correctamente.';
}

function rotulo(codigo) {
  if (!codigo) return '—';
  return etiquetas[codigo] || (codigo.toLowerCase().replaceAll('_',' ').replace(/^./,s=>s.toUpperCase()));
}

const nombreTarea = accion => accion==='Confirmar destino físico'?'Confirmar destinos físicos':accion;

function estampa(valor) {
  if (!valor) return '—';
  const [dia,hora] = valor.split(/[ T]/);
  return dia.split('-').reverse().join('/') + (hora ? ' ' + hora.slice(0,5) : '');
}

const mostrarCantidad = new Intl.NumberFormat('es-CL',{ maximumFractionDigits:4 });
const valorCantidad = v => v == null ? '' : String(v).replace(/(\.\d*?)0+$/,'$1').replace(/\.$/,'');
const medida = v => v == null ? '—' : mostrarCantidad.format(valorCantidad(v));
const cantidadEscalada = v => Math.round(Number(v || 0)*10000);
const decimalValido = input => !input.validity.badInput && /^\d{1,11}(?:\.\d{1,4})?$/.test(input.value);

function estadoVisual(valor) {
  const tono = ['CERRADO','CERRADA','VERIFICADO','RESUELTA'].includes(valor) ? 'ok' :
    ['ANULADA','ANULADO','RECHAZADA','OBSERVADO'].includes(valor) ? 'error' :
      ['NO_RECIBIDO','BORRADOR','PENDIENTE','PENDIENTE_RESPALDO'].includes(valor) ? 'pendiente' : 'proceso';
  return nodo('span',rotulo(valor),{ class:'dev-badge dev-badge--'+tono });
}

function botonUi(texto,{primario=false,tipo='button'}={}) {
  return nodo('button',texto,{type:tipo,class:'btn-buscar'+(primario?'':' btn-buscar--ghost')});
}

async function api(ruta, { method = 'GET', datos, respuestaCompleta = false, signal } = {}) {
  const headers = new Headers({ Accept: 'application/json' });
  const token = localStorage.getItem('token');
  if (token) headers.set('Authorization', 'Bearer ' + token);
  if (datos && !(datos instanceof FormData)) headers.set('Content-Type', 'application/json');
  let r,respuesta;
  try {
    r = await fetch(base + ruta, {
      method, headers, cache: 'no-store', signal,
      body: datos instanceof FormData ? datos : datos ? JSON.stringify(datos) : undefined,
    });
    respuesta = await r.json();
  } catch {
    throw new Error('No se pudo comunicar con Devoluciones. Intente nuevamente.');
  }
  if (!r.ok || !respuesta.ok) {
    const error=new Error(respuesta.mensaje || respuesta.error || 'No se pudo completar la operación.');
    error.status=r.status;
    throw error;
  }
  if (method==='POST' && (ruta==='/' || /\/acciones\//.test(ruta))) invalidarDashboard?.();
  return respuestaCompleta ? respuesta : respuesta.datos;
}

async function guardarFoto(id,recepcion,archivo) {
  if (!archivo?.size) return '';
  try {
    const datos=new FormData();
    datos.set('contexto',recepcion?'RECEPCION':'DEV');
    if(recepcion) datos.set('recepcion_id',recepcion);
    datos.set('archivo',archivo);
    await api('/'+id+'/adjuntos',{method:'POST',datos});
    return ' Archivo adjunto.';
  } catch(err) {
    return ' No se pudo adjuntar el archivo. '+err.message;
  }
}

function seccion(titulo) {
  const caja = nodo('section', null, { class: 'grafico-card dev-flujo-seccion' });
  caja.append(nodo('h2', titulo,{class:'grafico-titulo'}));
  return caja;
}

function detalleTexto(titulo,texto) {
  const detalle=nodo('details');
  detalle.append(nodo('summary',titulo),nodo('p',texto));
  return detalle;
}

function tabla(caja, columnas, filas) {
  if (!filas.length) return;
  const wrapper = nodo('div',null,{class:'tabla-wrapper dev-table-scroll',tabindex:'0',role:'region','aria-label':columnas.join(', ')});
  const t = nodo('table', null, { class: 'dash-tabla dev-flujo-tabla' });
  const head = t.createTHead().insertRow();
  columnas.forEach(titulo => head.append(nodo('th', titulo, { scope: 'col' })));
  const body = t.createTBody();
  filas.forEach(fila => {
    const tr = body.insertRow();
    fila.forEach((valor,i) => {
      const td = tr.insertCell();
      td.dataset.campo = columnas[i];
      if (valor instanceof Node) td.append(valor);
      else td.textContent = valor ?? '—';
    });
  });
  wrapper.append(t);
  caja.append(wrapper);
  return wrapper;
}

function campo(nombre, label, tipo = 'text', opciones = {}) {
  return { nombre, label, tipo, ...opciones };
}

const cantidad = campo('cantidad', 'Cantidad', 'number', { min: '0.0001', step: '0.0001' });
const unidad = campo('unidad', 'Unidad');
const fecha = campo('fecha', 'Fecha', 'date', { opcional: true });
const motivo = campo('motivo', 'Justificación', 'textarea');
const folio = campo('folio', 'Folio');
const equivalencia = [
  campo('numerador', 'Cantidad equivalente en unidad de destino', 'number', { opcional: true, min: '0.0001', step: '0.0001' }),
  campo('denominador', 'Cantidad en unidad de origen', 'number', { opcional: true, min: '0.0001', step: '0.0001' }),
  campo('motivo_equivalencia', 'Justificación de equivalencia', 'textarea', { opcional: true }),
];
const condicion = campo('condicion', 'Condición física', 'select', { valores: [
  ['SELLADO_APTO', 'Sellado y apto'], ['ABIERTO', 'Abierto'], ['DANADO', 'Sellado con daño'], ['EN_DUDA', 'Sospecha de calidad'],
] });

function controles(form, campos) {
  for (const c of campos) {
    const etiqueta = nodo('label', c.label+(c.opcional?' · opcional':''));
    const input = nodo(c.tipo === 'select' || c.tipo === 'textarea' ? c.tipo : 'input');
    input.name = c.nombre;
    if (input.tagName === 'INPUT') input.type = c.tipo;
    if (c.tipo === 'select') {
      input.append(nodo('option', 'Seleccione', { value: '' }));
      for (const [valor, texto] of c.valores) input.append(nodo('option', texto, { value: valor }));
    }
    input.required = !c.opcional;
    if (c.min) input.min = c.min;
    if (c.step) input.step = c.step;
    if (c.valores?.length===1) input.value=c.valores[0][0];
    etiqueta.append(input);
    form.append(etiqueta);
  }
}

function formulario(caja, titulo, id, accion, campos, fijo = {}, preparar = null, directo = false) {
  const details = nodo(directo?'div':'details');
  if (!directo) details.append(nodo('summary', titulo));
  const form = nodo('form', null, { class: 'dev-flujo-form' });
  controles(form, campos.filter(c=>!equivalencia.includes(c)));
  const buscaDocumento=campos.some(c=>c.nombre==='folio');
  if (buscaDocumento) agregarBusqueda(form,fijo.tipo);
  if (campos.some(c=>equivalencia.includes(c))) {
    const conversion = nodo('fieldset',null,{class:'dev-conversion'});
    conversion.append(nodo('legend','Conversión entre unidades'));
    controles(conversion,equivalencia);
    form.append(conversion);
    conversion.disabled = conversion.hidden = true;
  }
  const boton = botonUi(titulo,{primario:true,tipo:'submit'});
  const estado = nodo('p', null, { role: 'status' });
  form.append(boton, estado);
  const pendiente = buscaDocumento && ['direccionar','movimiento','regularizar','verificar-movimiento','verificar-nc'].includes(accion)
    ? botonUi(accion==='direccionar'?'Guardar destino con documento pendiente':'Guardar referencia pendiente',{tipo:'submit'}) : null;
  if (pendiente) form.insertBefore(pendiente,estado);
  if (pendiente) pendiente.dataset.accionPendiente='true';
  if (preparar) preparar(form,boton);
  details.append(form);
  caja.append(details);
  let anterior;
  let clave;
  form.addEventListener('submit', async e => {
    e.preventDefault();
    if (boton.disabled || e.submitter?.disabled || !form.reportValidity()) return;
    const datos = { ...fijo, ...Object.fromEntries([...new FormData(form)].filter(([, valor]) => valor !== '')) };
    if (form.elements.consumo_previo) datos.consumo_previo = form.elements.consumo_previo.checked;
    if (e.submitter===pendiente) datos.guardar_pendiente=true;
    const asignaciones = ['BOD101', 'BOD102', 'PNC'].filter(key => key in datos);
    if (asignaciones.length || ['evaluar','rectificar-evaluacion'].includes(accion)) {
      datos.destinos = {};
      asignaciones.forEach(key => {
        datos.destinos[key] = datos[key];
        delete datos[key];
      });
      if (String(datos.partida_id).startsWith('pnc-')) {
        datos.ingreso_pnc_id=datos.partida_id.slice(4);
        delete datos.partida_id;
      }
    }
    if (JSON.stringify(datos) !== anterior) {
      anterior = JSON.stringify(datos);
      clave = crypto.randomUUID();
    }
    boton.disabled = true;
    if(pendiente) pendiente.disabled=true;
    estado.textContent = 'Guardando…';
    try {
      const antes=detalleVigente;
      const r = await api(id ? '/' + id + '/acciones/' + accion : '/', {
        method: 'POST', datos: { ...datos, clave_operacion: clave },
      });
      if (!id) details.open = false;
      if (!id) form.reset();
      const despues=await abrir(r.id);
      if(despues) aviso.textContent=mensajeOperacion(accion,datos,antes,despues);
    } catch (error) {
      estado.textContent = error.message;
    } finally {
      boton.disabled = false;
      if(pendiente) pendiente.disabled=false;
      if(form.matches('.dev-laboratorio, .dev-regularizacion')) form.dispatchEvent(new Event('input'));
    }
  });
  return details;
}

function agregarBusqueda(form,tipoFijo,recibirLineas=null,mostrarResultado=null,campoFolio=form.elements.folio) {
  const boton = botonUi('Consultar en Softland');
  const coincidencias = nodo('div', null, { class: 'dev-coincidencias' });
  const estado = nodo('p', null, { role: 'status' });
  const tipoActual=()=>{
    const tipo=form.elements.tipo?.value || tipoFijo || 'NOTA_CREDITO';
    return tipo==='NC_TOTAL'?'NOTA_CREDITO':tipo;
  };
  const marcarPendiente=pendiente=>{
    if(form.elements.guardar_pendiente) form.elements.guardar_pendiente.value=pendiente?'1':'0';
  };
  const informar=mensaje=>{
    estado.textContent=mensaje;
    mostrarResultado?.(Boolean(mensaje || coincidencias.childElementCount));
  };
  const limpiar = () => {
    coincidencias.replaceChildren();
    informar('');
    marcarPendiente(true);
    if (form.elements.fecha?.readOnly) {form.elements.fecha.readOnly=false;form.elements.fecha.value='';}
    recibirLineas?.([]);
  };
  campoFolio.addEventListener('input', limpiar);
  form.elements.tipo?.addEventListener('change', limpiar);
  boton.addEventListener('click', async () => {
    if(form.dataset.cantidadInvalida==='true' || boton.dataset.consultando==='true') return;
    limpiar();
    const tipo = tipoActual();
    const valor = campoFolio.value.trim();
    if (!valor) {informar('Ingrese un folio para consultar.');return;}
    boton.dataset.consultando='true';
    boton.disabled = true;
    try {
      const docs = await api('/documentos?' + new URLSearchParams({ tipo, folio: valor }));
      if (campoFolio.value.trim() !== valor || tipoActual() !== tipo) return;
      if (!docs.length) {
        informar(['TRASLADO','CONSUMO_INTERNO'].includes(tipo) && !valor.startsWith('SIM-')
          ? 'Tipo documental todavía no soportado en Softland. Puede guardar su referencia.'
          : 'Documento no encontrado. Revise el folio o guarde la referencia como pendiente.');
        return;
      }
      const label = nodo('label', 'Seleccione el documento');
      const select = nodo('select', null, { name: 'opcion' });
      select.append(nodo('option', 'Seleccione', { value: '' }));
      docs.forEach((doc,i) => select.append(nodo('option', [
        rotulo(doc.tipo),doc.folio,doc.discriminador || 'Opción '+(i+1),doc.fecha && estampa(doc.fecha),doc.bodega,doc.cliente,
        doc.cantidad!=null?medida(doc.cantidad):null,doc.unidad,rotulo(doc.estado),
      ].filter(Boolean).join(' · '),{value:doc.opcion})));
      label.append(select);
      coincidencias.append(label);
      const lineas=nodo('div',null,{class:'dev-resultados'});
      coincidencias.append(lineas);
      const actualizar=async()=>{
        lineas.replaceChildren();
        recibirLineas?.([]);
        const d=docs.find(doc=>doc.opcion===select.value);
        marcarPendiente(!d || d.estado!=='SIMULADO');
        const campoFecha=form.elements.fecha;
        if (campoFecha && (d?.fecha || campoFecha.readOnly)) {
          campoFecha.value=d?.fecha || '';campoFecha.readOnly=Boolean(d?.fecha);
        }
        if(!d || d.estado!=='PENDIENTE') { informar(d?.estado==='SIMULADO'?'Documento simulado listo para asociar.':'');return; }
        informar('Recuperando líneas en Softland…');
        try {
          const [detalle]=await api('/documentos?'+new URLSearchParams({tipo,folio:valor,opcion:d.opcion}));
          if(select.value!==d.opcion || !select.isConnected) return;
          const elegir=nodo('select',null,{name:'referencia','aria-label':'Línea de producto para verificar'});
          elegir.append(nodo('option','Seleccione la línea del producto',{value:''}));
          const disponibles=detalle.lineas || [];
          for (const l of disponibles) elegir.append(nodo('option',l.codigo+' · '+l.producto,{value:l.referencia}));
          if(disponibles.length===1) elegir.value=disponibles[0].referencia;
          const cambiar=()=>{
            const l=disponibles.find(x=>x.referencia===elegir.value);
            const u=form.elements.unidad?.value || form.dataset.unidadOperacion || '';
            convertirVisible(form,u,l?.unidad);
            marcarPendiente(!l);
          };
          elegir.addEventListener('change',cambiar);
          tabla(lineas,['Código','Producto','Cantidad','Unidad','Saldo'],disponibles.map(l=>[
            l.codigo,l.producto,medida(l.cantidad),l.unidad,medida(l.saldo),
          ]));
          if(recibirLineas) recibirLineas(disponibles);
          else if(disponibles.length) lineas.append(elegir);
          cambiar();
          informar(disponibles.length?'Documento encontrado. Seleccione la línea que respalda la cantidad.':
            'Softland no devolvió líneas verificables. El documento debe quedar pendiente.');
        } catch(error) { if(select.isConnected) informar(error.message); }
      };
      select.addEventListener('change',actualizar);
      if (docs.length===1) {select.value=docs[0].opcion;actualizar();}
      else informar('Se encontraron varias coincidencias. Seleccione el documento correcto.');
    } catch (error) {
      if(campoFolio.value.trim()===valor && tipoActual()===tipo) informar(error.message);
    } finally {
      delete boton.dataset.consultando;
      boton.disabled = form.dataset.cantidadInvalida==='true';
    }
  });
  const consulta=nodo('div',null,{class:'dev-consulta dev-wide'});
  consulta.append(boton,coincidencias,estado);
  form.append(consulta);
  return boton;
}

function convertirVisible(form,origen,destino) {
  const bloque=form.querySelector('.dev-conversion');
  if (!bloque) return;
  const mostrar=!!origen && !!destino && origen.toUpperCase()!==destino.toUpperCase();
  bloque.hidden=bloque.disabled=!mostrar;
  bloque.querySelector('legend').textContent=mostrar ? 'Conversión de '+origen+' a '+destino : 'Conversión entre unidades';
  bloque.querySelectorAll('input,textarea').forEach(input=>{input.required=mostrar;});
}

function ajustarCondicion(form) {
  const condicion=form.elements.condicion;
  const descripcion=form.elements.descripcion_condicion;
  if (!condicion || !descripcion) return;
  const actualizar=()=>{
    descripcion.required=['DANADO','EN_DUDA'].includes(condicion.value);
    descripcion.parentElement.hidden=!descripcion.required && !descripcion.value;
  };
  condicion.addEventListener('change',actualizar);
  actualizar();
}

function modal(titulo) {
  const dialogo=nodo('dialog',null,{class:'dev-dialog dev-dialog--ancho','aria-label':titulo});
  const cabecera=nodo('header',null,{class:'dev-view-heading'});
  const cerrar=botonUi('Cerrar');
  cerrar.addEventListener('click',()=>dialogo.close());
  cabecera.append(nodo('h2',titulo,{class:'grafico-titulo'}),cerrar);
  dialogo.append(cabecera);
  dialogo.addEventListener('close',()=>dialogo.remove(),{once:true});
  root.append(dialogo);
  dialogo.showModal();
  return dialogo;
}

const descripcionCondicion=campo('descripcion_condicion','Describa la condición','textarea',{opcional:true});
const observaciones=campo('observaciones','Observaciones','textarea',{opcional:true});
const tiposOrigen=campo('tipo','Tipo de documento','select',{valores:[['FACTURA','Factura'],['GUIA','Guía de Despacho']]});

function observadorClave() {
  let previo,clave;
  return datos => {
    const actual=JSON.stringify(datos);
    if (previo!==actual) { previo=actual; clave=crypto.randomUUID(); }
    return { ...datos,clave_operacion:clave };
  };
}

function vincularAlta(form,boton,estado,datos,dialogo,id=null) {
  const conClave=observadorClave();
  form.addEventListener('submit',async e=>{
    e.preventDefault();
    boton.disabled=true;
    estado.textContent='Guardando…';
    try {
      const body=datos();
      const guardado=await api(id ? '/'+id+'/acciones/origen' : '/', {method:'POST',datos:conClave(body)});
      const foto=await guardarFoto(guardado.id,guardado.recepcion_id,form.elements.foto?.files[0]);
      dialogo.close();
      await abrir(guardado.id);
      aviso.textContent=(id?confirmaciones.origen:confirmaciones.ingresar)+foto;
    } catch(err) {
      estado.textContent=err.message;
    } finally {
      boton.disabled=false;
    }
  });
}

function buscarOrigen(dialogo,contenido,onElegir) {
  const form=nodo('form',null,{class:'dev-flujo-form'});
  controles(form,[tiposOrigen,folio]);
  const boton=botonUi('Buscar en Softland',{primario:true,tipo:'submit'});
  const estado=nodo('p',null,{role:'status',class:'dev-feedback'});
  const coincidencias=nodo('div',null,{class:'dev-resultados'});
  const simulacion=nodo('input',null,{type:'checkbox'});
  if (contexto.simulacion) {
    const label=nodo('label','Usar simulación local',{class:'dev-checkbox'});
    label.prepend(simulacion);
    form.append(label);
    simulacion.addEventListener('change',()=>{
      boton.textContent=simulacion.checked?'Buscar documento simulado':'Buscar en Softland';
    });
  }
  form.append(boton,estado);
  dialogo.append(form,coincidencias,contenido);
  let seq=0;
  const reiniciar=()=>{++seq;boton.disabled=false;coincidencias.replaceChildren();contenido.replaceChildren();estado.textContent='';};
  form.addEventListener('input',reiniciar);
  form.addEventListener('submit',async e=>{
    e.preventDefault();
    reiniciar();
    const actual=seq;
    const tipo=form.elements.tipo.value;
    const folioBuscado=form.elements.folio.value.trim().toUpperCase();
    if (folioBuscado.startsWith('SIM-')!==simulacion.checked) {
      estado.textContent=simulacion.checked?'Ingrese un folio de simulación.':'Active la opción de simulación para este folio.';
      return;
    }
    boton.disabled=true;
    estado.textContent='Consultando documento…';
    const parametros={tipo,folio:folioBuscado};
    const cargar=async opcion=>{
      contenido.replaceChildren();
      estado.textContent='Cargando productos…';
      try {
        const [documento]=await api('/documentos?'+new URLSearchParams({...parametros,opcion}));
        if (actual===seq && dialogo.open) {estado.textContent='';onElegir(documento);}
      } catch(err) {
        if(actual===seq) estado.textContent=err.message;
      }
    };
    try {
      const docs=await api('/documentos?'+new URLSearchParams(parametros));
      if (actual!==seq || !dialogo.open) return;
      if (!docs.length) {estado.textContent='Documento inexistente. Revise el folio e intente nuevamente.';return;}
      if (docs.length===1) await cargar(docs[0].opcion);
      else {
        const selector=nodo('select',null,{'aria-label':'Coincidencia documental'});
        selector.append(nodo('option','Seleccione el documento',{value:''}));
        for (const [i,d] of docs.entries()) selector.append(nodo('option',[
          'Bodega '+(d.bodega || 'sin identificar'),d.fecha && estampa(d.fecha),d.cliente,d.rut,d.vendedor,'Referencia '+(d.discriminador || i+1),
        ].filter(Boolean).join(' · '),{value:d.opcion}));
        coincidencias.append(selector);
        estado.textContent='Se encontraron varias coincidencias. Seleccione el documento correcto.';
        selector.addEventListener('change',()=>{
          if(cargar.activo===selector.value)return;
          const siguiente=selector.value;
          cargar.activo=siguiente;
          if(!siguiente){contenido.replaceChildren();return;}
          selector.disabled=true;
          cargar(siguiente).finally(()=>{selector.disabled=false;});
        });
      }
    } catch(err) {
      if (actual===seq) estado.textContent=err.message;
    } finally {
      if (actual===seq) boton.disabled=false;
    }
  });
}

function altaDocumental(dialogo,modo,id=null,item=null) {
  const contenido=nodo('section');
  buscarOrigen(dialogo,contenido,documento=>{
    contenido.replaceChildren();
    contenido.append(nodo('h3',rotulo(documento.tipo)+' '+documento.folio+' · '+documento.cliente,{class:'grafico-titulo'}));
    contenido.append(nodo('p',[documento.rut,documento.fecha && estampa(documento.fecha),documento.bodega,documento.vendedor].filter(Boolean).join(' · ')));
    if (documento.estado==='SIMULADO') contenido.append(estadoVisual('SIMULADO'));
    const form=nodo('form',null,{class:'dev-flujo-form dev-documento'});
    if (!id && documento.previas.length) {
      const prev=nodo('div',null,{class:'dev-wide dev-feedback'});
      prev.append(nodo('strong','Devoluciones relacionadas disponibles'));
      for (const previa of documento.previas) {
        const abrirPrevio=botonUi(previa.numero);
        abrirPrevio.addEventListener('click',()=>{dialogo.close();abrir(previa.id).catch(err=>{aviso.textContent=err.message;});});
        prev.append(abrirPrevio);
      }
      const confirmar=nodo('input',null,{type:'checkbox',name:'nueva_parcial'});
      const label=nodo('label','Es una devolución parcial distinta',{class:'dev-checkbox'});
      label.prepend(confirmar);
      prev.append(label);
      form.append(prev);
    }
    const lineas=[],filas=[];
    for (const l of documento.lineas.filter(l=>!item?.codigo_producto || l.codigo===item.codigo_producto)) {
      const esc=nodo('input',null,{type:id?'radio':'checkbox',name:'seleccionar',value:l.referencia,'aria-label':'Seleccionar '+l.producto});
      esc.disabled=Number(l.saldo)<=0;
      const campos=nodo('div',null,{class:'dev-flujo-form'});
      const unidadOperacion=item?.unidad || l.unidad;
      const convierte=unidadOperacion.toUpperCase()!==l.unidad.toUpperCase();
      const cant=nodo('input',null,{type:'number',name:'cantidad',min:'0.0001',step:'0.0001',
        ...(convierte?{}:{max:valorCantidad(l.saldo)}),'aria-label':'Cantidad para '+l.producto});
      if (convierte) {
        const conversion=nodo('fieldset',null,{class:'dev-conversion'});
        conversion.append(nodo('legend','Conversión de '+unidadOperacion+' a '+l.unidad));
        controles(conversion,equivalencia.map(c=>({...c,opcional:false})));
        campos.append(conversion);
      }
      if (modo==='recepcion') {
        controles(campos,[condicion,descripcionCondicion]);
        ajustarCondicion({elements:Object.fromEntries([...campos.querySelectorAll('input,textarea,select')].map(e=>[e.name,e]))});
      }
      if (!id) controles(campos,[campo('motivo_id','Motivo para '+l.producto,'select',{
        valores:contexto.motivos.map(m=>[m.id,m.nombre]),
      })]);
      const inputs=[cant,...campos.querySelectorAll('input,select,textarea')];
      const activar=()=>{
        for(const control of inputs)control.disabled=!esc.checked;
        cant.required=esc.checked;
      };
      esc.addEventListener('change',()=>lineas.forEach(r=>r.activar()));
      filas.push([esc,l.codigo,l.producto,l.unidad,medida(l.original),medida(l.saldo),cant,campos]);
      lineas.push({l,esc,inputs,activar,unidadOperacion});
    }
    if (!lineas.length) { contenido.append(nodo('p','El documento no contiene el producto registrado en el expediente.'));return; }
    if (lineas.length===1 && !lineas[0].esc.disabled) lineas[0].esc.checked=true;
    lineas.forEach(r=>r.activar());
    tabla(form,['Selección','Código','Descripción','Unidad','Cantidad original','Saldo disponible',
      'Cantidad a devolver',id?'Conversión':'Motivo de devolución'],filas)
      .classList.add('dev-wide','dev-tabla-operativa');
    if (!id) controles(form,[observaciones]);
    if (!id) campoFoto(form);
    const guardar=botonUi(id?'Asociar al expediente':'Ingresar devolución',{primario:true,tipo:'submit'});
    const avisoAlta=nodo('p',null,{role:'status',class:'dev-feedback dev-wide'});
    form.append(guardar,avisoAlta);
    contenido.append(form);
    vincularAlta(form,guardar,avisoAlta,()=>{
      const seleccion={};
      for (const {l,inputs} of lineas.filter(r=>r.esc.checked)) {
        seleccion[l.referencia]=Object.fromEntries(inputs.map(e=>[e.name,e.value]));
      }
      if (!Object.keys(seleccion).length) throw new Error('Seleccione al menos un producto.');
      const campos={tipo:documento.tipo,folio:documento.folio,opcion:documento.opcion};
      if (id) {
        const [ref,entrada]=Object.entries(seleccion)[0];
        return {...campos,...entrada,item_id:item.id,referencia:ref,unidad:lineas.find(f=>f.l.referencia===ref).unidadOperacion};
      }
      return {...campos,seleccion,modo,observaciones:form.elements.observaciones?.value,
        nueva_parcial:Boolean(form.elements.nueva_parcial?.checked)};
    },dialogo,id);
  });
}

function buscarCatalogo(caja,tipo,entrada,onElegir) {
  const controlesBusqueda=nodo('div',null,{class:'dev-actions dev-wide'});
  const boton=botonUi(tipo==='clientes'?'Buscar cliente en Softland':'Buscar producto en Softland');
  const estado=nodo('span',null,{role:'status'});
  const lista=nodo('select',null,{'aria-label':'Resultados de búsqueda'});
  lista.hidden=true;
  boton.addEventListener('click',async ()=>{
    const buscar=entrada.value.trim();
    if (buscar.length<3) {estado.textContent='Ingrese al menos tres caracteres.';return;}
    boton.disabled=true;
    lista.hidden=true;
    estado.textContent='Consultando…';
    try {
      const datos=await api('/catalogo-recepcion?'+new URLSearchParams({tipo,buscar}));
      if (entrada.value.trim()!==buscar) {estado.textContent='';return;}
      lista.replaceChildren(nodo('option','Seleccione el resultado',{value:''}));
      datos.forEach((r,i)=>lista.append(nodo('option',[r.nombre,r.rut || r.codigo,r.unidad].filter(Boolean).join(' · '),{value:i})));
      estado.textContent=datos.length?'':'Sin resultados. Puede registrar lo que conoce.';
      lista.hidden=!datos.length;
      lista.onchange=()=>{if(lista.value!=='')onElegir(datos[Number(lista.value)]);};
    } catch(err) {
      estado.textContent=err.message+' Puede continuar con recepción provisional.';
    } finally {
      boton.disabled=false;
    }
  });
  controlesBusqueda.append(boton,lista,estado);
  caja.append(controlesBusqueda);
}

function altaProvisional(dialogo) {
  const form=nodo('form',null,{class:'dev-flujo-form'});
  controles(form,[campo('cliente','Cliente o antecedentes disponibles','text',{opcional:true}),campo('rut','RUT','text',{opcional:true})]);
  const previas=nodo('div',null,{class:'dev-wide'});
  let version=0;
  const clientesPrevios=async ()=>{
    const actual=++version;
    const cliente=form.elements.cliente.value.trim(),rut=form.elements.rut.value.trim();
    previas.replaceChildren();
    if (!cliente && !rut) return;
    try {
      const anteriores=await api('/recepciones-previas?'+new URLSearchParams({cliente,rut}));
      if (actual!==version || !dialogo.open || !anteriores.length) return;
      previas.append(nodo('p','Este cliente tiene expedientes abiertos.'));
      for (const d of anteriores) {
        const b=botonUi(d.numero);
        b.addEventListener('click',()=>{dialogo.close();abrir(d.id).catch(e=>{aviso.textContent=e.message;});});
        previas.append(b);
      }
      const otra=nodo('label','Esta recepción corresponde a otra devolución',{class:'dev-checkbox'});
      otra.prepend(nodo('input',null,{type:'checkbox',name:'nueva_parcial',required:''}));
      previas.append(otra);
    } catch(e) {
      if (actual===version) previas.append(nodo('p',e.message,{role:'status'}));
    }
  };
  for (const k of ['cliente','rut']) {
    form.elements[k].addEventListener('input',()=>{++version;previas.replaceChildren();});
    form.elements[k].addEventListener('change',clientesPrevios);
  }
  buscarCatalogo(form,'clientes',form.elements.cliente,r=>{form.elements.cliente.value=r.nombre;form.elements.rut.value=r.rut;clientesPrevios();});
  form.append(previas);
  const productos=nodo('div',null,{class:'dev-wide dev-stack'});
  const agregar=botonUi('Agregar otro producto');
  const agregarProducto=()=>{
    const caja=nodo('fieldset',null,{class:'dev-flujo-form dev-linea'});
    caja.append(nodo('legend','Producto recibido'));
    controles(caja,[campo('producto','Descripción del producto'),campo('codigo_producto','Código','text',{opcional:true}),cantidad,unidad,condicion,descripcionCondicion,
      campo('motivo_id','Motivo de devolución','select',{valores:contexto.motivos.map(m=>[m.id,m.nombre])})]);
    const inputs=Object.fromEntries([...caja.querySelectorAll('input,select,textarea')].map(e=>[e.name,e]));
    ajustarCondicion({elements:inputs});
    buscarCatalogo(caja,'productos',inputs.producto,r=>{
      inputs.producto.value=r.nombre;inputs.codigo_producto.value=r.codigo;if(r.unidad) inputs.unidad.value=r.unidad;
    });
    const quitar=botonUi('Quitar producto');
    quitar.addEventListener('click',()=>{if(productos.children.length>1)caja.remove();});
    caja.append(quitar);
    productos.append(caja);
  };
  agregar.addEventListener('click',agregarProducto);
  agregarProducto();
  form.append(productos,agregar);
  controles(form,[observaciones]);
  campoFoto(form);
  const guardar=botonUi('Ingresar devolución',{primario:true,tipo:'submit'});
  const estado=nodo('p',null,{role:'status',class:'dev-feedback dev-wide'});
  form.append(guardar,estado);
  dialogo.append(nodo('p','Facturación revisará el ingreso, asociará la Guía de Entrada y definirá el destino.'),form);
  vincularAlta(form,guardar,estado,()=>({
    modo:'recepcion',cliente:form.elements.cliente.value,rut:form.elements.rut.value,observaciones:form.elements.observaciones.value,
    nueva_parcial:Boolean(form.elements.nueva_parcial?.checked),
    productos:[...productos.children].map(caja=>Object.fromEntries([...caja.querySelectorAll('input,select,textarea')].map(e=>[e.name,e.value]))),
  }),dialogo);
}

function campoFoto(form) {
  controles(form,[campo('foto','Adjunto','file',{opcional:true})]);
  form.elements.foto.accept='application/pdf,image/png,image/jpeg,image/webp';
}

function configurarAlta() {
  if (!roles.has('facturacion') && !roles.has('bodega')) return;
  const boton=botonUi('Nueva devolución',{primario:true});
  boton.addEventListener('click',()=>{
    const dialogo=modal('Nueva devolución');
    if (!roles.has('bodega')) {altaDocumental(dialogo,'solicitud');return;}
    const opciones=nodo('div',null,{class:'dev-actions'});
    for(const [titulo,accion] of [
      ['Con factura o guía conocida',()=>altaDocumental(dialogo,'recepcion')],
      ['Sin documento conocido',()=>altaProvisional(dialogo)],
      ...(roles.has('facturacion')?[['Crear solicitud de Facturación',()=>altaDocumental(dialogo,'solicitud')]]:[]),
    ]) {
      const elegir=botonUi(titulo);
      elegir.addEventListener('click',()=>{opciones.remove();accion();});
      opciones.append(elegir);
    }
    dialogo.append(opciones);
  });
  root.querySelector('#dev-alta').append(boton);
}

function prepararDashboard() {
  const panel=root.querySelector('#dev-dashboard');
  if (!panel || !roles.has('facturacion')) return;
  const boton=botonUi(null);
  boton.setAttribute('aria-controls',panel.id);
  boton.setAttribute('aria-expanded','false');
  const icono=document.createElementNS('http://www.w3.org/2000/svg','svg');
  icono.setAttribute('viewBox','0 0 24 24');
  icono.setAttribute('aria-hidden','true');
  const barras=document.createElementNS(icono.namespaceURI,'path');
  barras.setAttribute('d','M4 19h16M6 16v-5m6 5V5m6 11V8');
  icono.append(barras);
  boton.append(icono,nodo('span','Dashboard'));
  root.querySelector('#dev-alta').append(boton);
  const cargarDashboard=async()=>{
    boton.disabled=true;
    try {
      const {configurarDashboard}=await import('./devoluciones-dashboard.js?v=20.0.0');
      invalidarDashboard=configurarDashboard({panel,boton,nodo,api,tabla,medida,estampa,rotulo});
      boton.removeEventListener('click',cargarDashboard);
      boton.disabled=false;
      boton.click();
    } catch (error) {
      aviso.textContent=error.message;
    } finally {
      boton.disabled=false;
    }
  };
  boton.addEventListener('click',cargarDashboard);
}

function recepcionMultiple(id,items) {
  const dialogo=modal('Registrar recepción de productos');
  const form=nodo('form',null,{class:'dev-flujo-form'});
  const filas=[],renglones=[];
  for(const i of items) {
    const check=nodo('input',null,{type:'checkbox','aria-label':'Recibí '+i.descripcion_producto});
    const campos=nodo('div',null,{class:'dev-flujo-form'});
    controles(campos,[cantidad,unidad,condicion,descripcionCondicion]);
    const equivalente=nodo('fieldset',null,{class:'dev-conversion'});
    equivalente.append(nodo('legend','Conversión entre unidades'));
    controles(equivalente,equivalencia);campos.append(equivalente);
    const inputs=Object.fromEntries([...campos.querySelectorAll('input,textarea,select')].map(e=>[e.name,e]));
    const pendiente=nodo('span',null,{'aria-live':'polite'});
    inputs.unidad.value=i.unidad || '';
    ajustarCondicion({elements:inputs});
    const cambiar=()=>{
      for(const entrada of Object.values(inputs)) entrada.disabled=!check.checked;
      convertirVisible(campos, check.checked ? inputs.unidad.value : '',i.unidad);
      const comparable=inputs.unidad.value.trim().toUpperCase()===i.unidad?.toUpperCase();
      const saldo=i.cantidad_solicitada==null?null:Number(i.cantidad_solicitada)-Number(i.cantidad_recibida || 0);
      if(saldo!==null && comparable) inputs.cantidad.max=valorCantidad(Math.max(0,cantidadEscalada(saldo))/10000);
      else inputs.cantidad.removeAttribute('max');
      const resto=saldo===null?null:saldo-(check.checked&&comparable?Number(inputs.cantidad.value):0);
      pendiente.textContent=resto===null?'Sin cantidad solicitada':(!comparable&&check.checked?'Requiere conversión':medida(resto));
    };
    check.addEventListener('change',cambiar);inputs.unidad.addEventListener('input',cambiar);
    inputs.cantidad.addEventListener('input',cambiar);
    check.checked=items.length===1;cambiar();
    inputs.cantidad.setAttribute('aria-label','Cantidad recibida de '+i.descripcion_producto);
    inputs.unidad.setAttribute('aria-label','Unidad de '+i.descripcion_producto);
    renglones.push([check,i.codigo_producto,i.descripcion_producto,inputs.unidad,medida(i.cantidad_solicitada),
      medida(i.cantidad_recibida),inputs.cantidad,pendiente,campos]);
    filas.push({id:i.id,check,inputs});
  }
  tabla(form,['Selección','Código','Descripción','Unidad','Solicitada','Recibida','Recibe ahora','Pendiente','Condición física'],renglones)
    ?.classList.add('dev-wide','dev-tabla-operativa');
  controles(form,[observaciones]);
  campoFoto(form);
  const guardar=botonUi('Guardar recepción',{primario:true,tipo:'submit'});
  const estado=nodo('p',null,{role:'status',class:'dev-feedback'});
  form.append(guardar,estado);dialogo.append(form);
  const conClave=observadorClave();
  form.addEventListener('submit',async e=>{
    e.preventDefault();
    const recepciones=Object.fromEntries(filas.filter(f=>f.check.checked).map(f=>[f.id,Object.fromEntries(
      Object.entries(f.inputs).filter(([,control])=>control.value && !control.matches(':disabled')).map(([k,control])=>[k,control.value])
    )]));
    if(!Object.keys(recepciones).length){estado.textContent='Seleccione los productos efectivamente recibidos.';return;}
    guardar.disabled=true;estado.textContent='Guardando…';
    try {
      const guardada=await api('/'+id+'/acciones/recibir',{method:'POST',datos:conClave({recepciones,observaciones:form.elements.observaciones.value})});
      const foto=await guardarFoto(id,guardada.recepcion_id,form.elements.foto.files[0]);
      dialogo.close();await abrir(id);
      aviso.textContent=confirmaciones.recibir+foto;
    } catch(err) {estado.textContent=err.message;}
    finally {guardar.disabled=false;}
  });
}

function encabezado(d) {
  const c = d.cabecera;
  const caja = nodo('header',null,{class:'grafico-card dev-cabecera'});
  const volver=botonUi('Volver al listado');
  volver.textContent='← Volver al listado';
  volver.addEventListener('click',volverListado);
  const barra=nodo('div',null,{class:'dev-barra-cabecera'});
  barra.append(volver);
  const identidad=nodo('div',null,{class:'dev-identidad'});
  identidad.append(nodo('h1',c.numero,{tabindex:'-1'}),nodo('p',c.cliente_nombre || 'Cliente pendiente',{class:'dev-cliente'}));
  const documento=c.folio_origen?rotulo(c.tipo_documento_origen)+' '+c.folio_origen:null;
  identidad.append(nodo('p',[documento,estampa(c.fecha),c.origen_registro==='LEGADO'?'Expediente histórico':null].filter(Boolean).join(' · '),
    {class:'dev-cabecera-meta'}));
  const estados=nodo('div',null,{class:'dev-actions dev-estados-cabecera'});
  for(const [nombre,valor] of [['General',estadoGeneral(c)],['Físico',estadoVisual(c.estado_fisico)],['Comercial',estadoVisual(c.estado_comercial)]]) {
    const estado=nodo('span',nombre);
    estado.append(valor);estados.append(estado);
  }
  barra.append(estados);
  caja.append(barra,identidad,seguimientoVisual(d.seguimiento));
  return caja;
}

function estadoGeneral(c) {
  if(c.cerrado_en) return estadoVisual('CERRADA');
  if(['ANULADA','RECHAZADA'].includes(c.estado_comercial)) return estadoVisual(c.estado_comercial);
  return nodo('span','En proceso',{class:'dev-badge dev-badge--proceso'});
}

function seguimientoVisual(etapas) {
  const lista=nodo('ol',null,{class:'dev-pasos','aria-label':'Seguimiento de la devolución'});
  etapas.forEach((etapa,i)=>{
    const nodoPaso=nodo('li',null,{class:'dev-paso dev-paso--'+etapa.estado});
    if(etapa.estado==='activo') nodoPaso.setAttribute('aria-current','step');
    nodoPaso.append(nodo('span',etapa.estado==='completo'?'✓':i+1,{class:'dev-paso-numero','aria-hidden':'true'}),
      nodo('strong',etapa.nombre),nodo('small',etapa.estado==='completo'?'Completado':etapa.estado==='activo'?etapa.area:'En espera'));
    lista.append(nodoPaso);
  });
  return lista;
}

function aprobarDevolucion(d,caja) {
  const form=nodo('form',null,{class:'dev-flujo-form'});
  controles(form,[{...folio,label:'Guía de Entrada en Softland',opcional:true},fecha,{...motivo,label:'Observaciones o justificación',opcional:true}]);
  const guias=[];
  const productos=d.items.map(i=>{
    const recibidas=d.partidas.filter(p=>p.devolucion_item_id===i.id);
    const requiere=recibidas.some(p=>['ABIERTO','DANADO','EN_DUDA'].includes(p.condicion_fisica));
    const destino=nodo('select',null,{required:'','aria-label':'Destino de '+i.descripcion_producto});
    destino.append(nodo('option','Seleccione',{value:''}),nodo('option','Bodega 102 · Sin evaluación',{value:'BOD102'}),
      nodo('option','PNC · Requiere evaluación',{value:'PNC'}));
    if(requiere) {destino.value='PNC';destino.options[1].disabled=true;}
    const prevista=i.cantidad_recibida && Number(i.cantidad_recibida)>0?i.cantidad_recibida:i.cantidad_solicitada;
    const cantidadDoc=nodo('input',null,{type:'number',required:'',min:'0.0001',step:'0.0001',
      'aria-label':'Cantidad de la guía para '+i.descripcion_producto});
    cantidadDoc.value=valorCantidad(prevista);
    const referencia=nodo('select',null,{'aria-label':'Línea de la guía para '+i.descripcion_producto});
    referencia.append(nodo('option','Sin línea seleccionada',{value:''}));
    guias.push({i,destino,cantidadDoc,referencia});
    return [i.codigo_producto,i.descripcion_producto,i.unidad,medida(prevista),i.motivo,destino,cantidadDoc,referencia];
  });
  agregarBusqueda(form,'INGRESO',lineas=>{
    for(const {i,referencia} of guias) {
      const compatibles=lineas.filter(l=>l.codigo && l.codigo.toUpperCase()===i.codigo_producto?.toUpperCase());
      referencia.replaceChildren(nodo('option','Sin línea seleccionada',{value:''}),...compatibles.map(l=>
        nodo('option',l.codigo+' · '+medida(l.cantidad)+' '+l.unidad+' · saldo '+medida(l.saldo),{value:l.referencia})));
      if(compatibles.length===1) referencia.value=compatibles[0].referencia;
    }
  });
  tabla(form,['Código','Producto','Unidad','Declarada o recibida','Motivo','Destino y evaluación','Cantidad en guía','Línea de la guía'],productos)
    .classList.add('dev-wide','dev-tabla-operativa');
  const guardar=botonUi('Aprobar y derivar devolución',{primario:true,tipo:'submit'});
  const pendiente=botonUi('Aprobar con guía pendiente',{tipo:'submit'});
  const estado=nodo('p',null,{role:'status',class:'dev-feedback'});
  form.append(guardar,pendiente,estado);
  caja.append(form);
  const conClave=observadorClave();
  form.addEventListener('submit',async e=>{
    e.preventDefault();
    guardar.disabled=pendiente.disabled=true;
    estado.textContent='Registrando aprobación…';
    const comun=Object.fromEntries([...new FormData(form)].filter(([,v])=>v!==''));
    const productos=Object.fromEntries(guias.map(({i,destino,cantidadDoc,referencia})=>[
      i.id,{destino:destino.value,cantidad:cantidadDoc.value,fecha:comun.fecha,opcion:comun.opcion,referencia:referencia.value},
    ]));
    try{
      await api('/'+d.cabecera.id+'/acciones/aprobar',{method:'POST',datos:conClave({...comun,productos,guardar_pendiente:e.submitter===pendiente})});
      const despues=await abrir(d.cabecera.id);
      if(despues) aviso.textContent=mensajeOperacion('aprobar',comun,d,despues);
    }catch(err){estado.textContent=err.message;}
    finally{guardar.disabled=pendiente.disabled=false;}
  });
}

function documentosInventario(caja,id,inventario,editable) {
  const filas = [];
  const columnas=['Producto','Operación','Origen → destino','Cantidad','Folio','Fecha','Consulta','Estado'];
  const envoltorio=tabla(caja,columnas,inventario.map((m,indice)=>{
    let campoFolio=m.documento_folio || 'Sin folio';
    let campoFecha=m.fecha_documento ? estampa(m.fecha_documento) : 'Sin fecha';
    if (editable && ['PENDIENTE','OBSERVADO'].includes(m.estado_verificacion)) {
      const form=nodo('form',null,{id:'doc-inventario-'+indice});
      campoFolio=nodo('input',null,{name:'folio',form:form.id,'aria-label':'Folio de '+m.producto+' · '+rotulo(m.tipo_operacion)});
      campoFecha=nodo('input',null,{name:'fecha',type:'date',form:form.id,'aria-label':'Fecha de '+m.producto+' · '+rotulo(m.tipo_operacion)});
      campoFolio.value=m.documento_folio || '';
      campoFecha.value=m.fecha_documento || '';
      form.dataset.unidadOperacion=m.unidad || '';
      const conversion=nodo('fieldset',null,{class:'dev-conversion',hidden:''});
      conversion.disabled=true;
      conversion.append(nodo('legend','Equivalencia entre unidades'));
      controles(conversion,equivalencia);
      form.append(conversion);
      form.append(nodo('input',null,{type:'hidden',name:'guardar_pendiente',value:'1'}));
      const expansion=nodo('tr',null,{id:form.id+'-resultado',class:'dev-documento-resultado',hidden:''});
      const celda=expansion.insertCell();
      celda.colSpan=columnas.length;
      celda.append(form);
      filas.push({m,indice,form,expansion,campoFolio});
    }
    const estado=nodo('div',null,{class:'dev-estado-inventario'});
    estado.append(estadoVisual(m.estado_verificacion));
    if(m.confirmado_en && !m.acredita_laboratorio && ['INGRESO','TRASLADO'].includes(m.tipo_operacion)) {
      estado.append(nodo('small','✓ Confirmación física registrada',{title:'Destino confirmado por Bodega'}));
    }
    return [m.producto,rotulo(m.tipo_operacion),[m.origen,m.destino].filter(Boolean).map(rotulo).join(' → ') || 'Sin bodega',
      medida(m.cantidad)+' '+m.unidad,campoFolio,campoFecha,'',estado];
  }));
  envoltorio.classList.add('dev-inventario','dev-tabla-adaptable');
  const principales=[...envoltorio.querySelectorAll('tbody tr')];
  for(const {m,indice,form,expansion,campoFolio} of filas) {
    principales[indice].after(expansion);
    form.addEventListener('submit',e=>e.preventDefault());
    const boton=agregarBusqueda(form,m.tipo_operacion,null,visible=>{
      expansion.hidden=!visible;
      boton.setAttribute('aria-expanded',String(visible));
    },campoFolio);
    boton.setAttribute('aria-expanded','false');
    boton.setAttribute('aria-controls',expansion.id);
    boton.textContent='Consultar';
    boton.setAttribute('aria-label','Consultar en Softland · '+m.producto+' · '+rotulo(m.tipo_operacion));
    principales[indice].cells[6].replaceChildren(boton);
    campoFolio.addEventListener('keydown',e=>{
      if(e.key==='Enter') {e.preventDefault();boton.click();}
    });
  }
  if (!filas.length) return;
  const guardar=botonUi('Guardar documentos',{primario:true});
  const feedback=nodo('p',null,{role:'status',class:'dev-feedback'});
  const conClave=observadorClave();
  guardar.addEventListener('click',async()=>{
    const documentos={};
    for (const {m,form} of filas) {
      const datos=Object.fromEntries(new FormData(form));
      const cambio=(datos.folio || '')!==(m.documento_folio || '') || (datos.fecha || '')!==(m.fecha_documento || '');
      if (!cambio && datos.guardar_pendiente==='1') continue;
      if (!form.reportValidity()) return;
      datos.guardar_pendiente=datos.guardar_pendiente==='1';
      documentos[m.id]=datos;
    }
    if (!Object.keys(documentos).length) {feedback.textContent='Complete un folio o una fecha para guardar la referencia.';return;}
    guardar.disabled=true;
    feedback.textContent='Guardando documentos…';
    try {
      const antes=detalleVigente;
      await api('/'+id+'/acciones/guardar-documentos',{method:'POST',datos:conClave({documentos})});
      const despues=await abrir(id);
      if(despues) aviso.textContent=mensajeOperacion('guardar-documentos',{documentos},antes,despues);
    } catch (error) {feedback.textContent=error.message;}
    finally {guardar.disabled=false;}
  });
  const acciones=nodo('div',null,{class:'dev-actions dev-documentos-acciones'});
  acciones.append(guardar,nodo('span','Las referencias sin verificación se guardan como pendientes.'),feedback);
  caja.append(acciones);
}

function confirmarDestinos(caja,id,movimientos,titulo) {
  if (!movimientos.length) return;
  const elegidos=[];
  const diferencias=nodo('div',null,{class:'dev-diferencias'});
  tabla(caja,['Producto','Cantidad','Destino','Documento','Conforme'],movimientos.map(m=>{
    const check=nodo('input',null,{type:'checkbox','aria-label':'Confirmar '+m.producto+' a '+rotulo(m.destino)});
    check.checked=true;
    elegidos.push({m,check});
    const diferencia=formulario(diferencias,'Informar diferencia · '+m.producto+' → '+rotulo(m.destino),id,'informar-diferencia',
      [{...cantidad,nombre:'cantidad_fisica',label:'Cantidad efectiva ('+m.unidad_fisica+')',min:'0'}, {...motivo,label:'Justificación'}],
      {movimiento_id:m.id,unidad_fisica:m.unidad_fisica});
    diferencia.hidden=true;
    check.addEventListener('change',()=>{
      diferencia.hidden=check.checked;
      diferencia.open=!check.checked;
    });
    return [m.producto,medida(m.cantidad_fisica)+' '+m.unidad_fisica,rotulo(m.destino),m.documento_folio || 'Folio pendiente',check];
  }));
  const boton=botonUi(titulo,{primario:true});
  const feedback=nodo('p',null,{role:'status',class:'dev-feedback'});
  const conClave=observadorClave();
  boton.addEventListener('click',async()=>{
    const seleccion=elegidos.filter(f=>f.check.checked).map(f=>f.m.id);
    if (!seleccion.length) {feedback.textContent='Marque los productos conformes.';return;}
    boton.disabled=true;
    try {
      await api('/'+id+'/acciones/confirmar-destinos',{method:'POST',datos:conClave({movimientos:seleccion})});
      if(await abrir(id)) aviso.textContent=confirmaciones['confirmar-destinos'];
    } catch (error) {feedback.textContent=error.message;}
    finally {boton.disabled=false;}
  });
  caja.append(boton,feedback,diferencias);
}

function opcionesRectificacion(resoluciones) {
  const agrupadas=new Map();
  for(const r of resoluciones) {
    if(!agrupadas.has(r.id)) agrupadas.set(r.id,{r,cantidades:new Map()});
    const cantidades=agrupadas.get(r.id).cantidades;
    cantidades.set(r.unidad,(cantidades.get(r.unidad) || 0)+cantidadEscalada(r.cantidad));
  }
  const etiquetas=[...agrupadas.values()].map(({r,cantidades})=>({
    r,
    texto:[r.tipo==='SIN_MODIFICACION'?'Sin Nota de Crédito':rotulo(r.tipo),
      r.documento_folio && 'Folio '+r.documento_folio,
      ...[...cantidades].map(([unidad,total])=>medida(total/10000)+(unidad?' '+unidad:'')),
      r.creado_en && estampa(r.creado_en.split(' ')[0])].filter(Boolean).join(' · '),
  }));
  return etiquetas.map(({r,texto})=>[r.id,etiquetas.filter(opcion=>opcion.texto===texto).length>1?
    texto+' · Registro '+r.secuencia:texto]);
}

function detalle(d) {
  const c = d.cabecera;
  const id = c.id;
  const fisico = c.estado_fisico !== 'CERRADO';
  const comercial = c.estado_comercial !== 'CERRADA';
  const fact = roles.has('facturacion');
  const bod = roles.has('bodega');
  const lab = roles.has('laboratorio');
  const aprobacion = seccion('Aprobación y derivación');
  const cierre = seccion('Cierre de la devolución');
  if(c.aprobacion_pendiente && fact) aprobarDevolucion(d,aprobacion);
  const item = campo('item_id','Producto','select',{ valores:d.items.map(i=>[i.id,i.descripcion_producto]) });
  const partidas = (filas) => campo('partida_id','Partida','select',{
    valores: filas.map(p=>[p.id,[p.producto,p.fecha_recepcion && estampa(p.fecha_recepcion),medida(p.cantidad)+' '+(p.unidad_recibida || '')]
      .filter(Boolean).join(' · ')]),
  });
  const recepcion = seccion('Recepción de productos');
  tabla(recepcion,['Producto','Fecha','Cantidad','Unidad','Condición','Destino'],
    d.partidas.map(p=>[p.producto,estampa(p.fecha_recepcion),medida(p.cantidad),p.unidad_recibida,
      rotulo(p.condicion_fisica)+(p.observaciones?' · '+p.observaciones:''),rotulo(p.destino)]));
  if (!c.flujo_aprobacion && (bod || fact) && fisico && comercial && !c.recepcion_finalizada_en) {
    formulario(recepcion,'Agregar producto',id,'agregar-item',[campo('producto','Producto'),
      campo('codigo_producto','Código de producto','text',{ opcional:true }),
      {...cantidad,nombre:'solicitada',label:'Cantidad solicitada',opcional:true},{...unidad,opcional:true}]);
  }
  if (!c.flujo_aprobacion && bod && fisico && !c.recepcion_finalizada_en) {
    recepcion.append(nodo('p','Facturación gestionará la Guía de Entrada y definirá el destino.'));
    const recibir=botonUi('Registrar recepción',{primario:true});
    recibir.addEventListener('click',()=>recepcionMultiple(id,d.items));
    recepcion.append(recibir);
    if (d.partidas.length) formulario(recepcion,'Finalizar recepción',id,'fin-recepcion',[{...motivo,opcional:true}]);
  }

  const gestion = seccion('Documentos de inventario');
  const faltaOrigen=d.items.filter(i=>!Number(i.origen_asociado));
  const origen=seccion('Documento original');
  if(c.folio_origen) {
    origen.append(nodo('p',rotulo(c.tipo_documento_origen)+' '+c.folio_origen));
    origen.append(estadoVisual(c.origen_simulado?'SIMULADO':c.origen_verificado?'VERIFICADO':'PENDIENTE'));
    const datos=[c.rut_cliente,c.bodega_origen && 'Bodega '+c.bodega_origen,
      c.fecha_documento_origen && estampa(c.fecha_documento_origen),c.vendedor_nombre].filter(Boolean);
    if(datos.length) origen.append(nodo('p',datos.join(' · ')));
  }
  if (fact && comercial && faltaOrigen.length) {
    const abrirOrigen=botonUi('Asociar documento original');
    abrirOrigen.addEventListener('click',()=>{
      const dialogo=modal('Asociar documento original');
      if(faltaOrigen.length===1){altaDocumental(dialogo,'solicitud',id,faltaOrigen[0]);return;}
      const form=nodo('form',null,{class:'dev-flujo-form'});
      controles(form,[{...item,valores:faltaOrigen.map(i=>[i.id,i.descripcion_producto])}]);
      form.append(botonUi('Continuar',{primario:true,tipo:'submit'}));
      form.addEventListener('submit',e=>{
        e.preventDefault();const elegido=faltaOrigen.find(i=>String(i.id)===form.elements.item_id.value);
        form.remove();altaDocumental(dialogo,'solicitud',id,elegido);
      });
      dialogo.append(form);
    });
    origen.append(abrirOrigen);
  }
  const sinDestino = d.partidas.filter(p=>!p.destino);
  if (!c.flujo_aprobacion && fact && fisico) for (const p of sinDestino) {
    const destino = p.condicion_fisica==='SELLADO_APTO'?'BOD102':'PNC';
    const fila=nodo('div',null,{class:'dev-linea'});
    fila.append(nodo('strong',p.producto+' · '+medida(p.cantidad)+' '+(p.unidad_recibida||'')+' → '+rotulo(destino)));
    formulario(fila,'Direccionar y asociar Guía de Entrada',id,'direccionar',[
      campo('destino','Destino autorizado','select',{valores:[[destino,rotulo(destino)]]}),
      {...folio,label:'Folio de Guía de Entrada',opcional:true},fecha,{...cantidad,label:'Cantidad documentada'},...equivalencia,
    ],{partida_id:p.id,vincular_entrada:true,tipo:'INGRESO'},form=>{
      form.elements.cantidad.value=valorCantidad(p.cantidad);
      form.dataset.unidadOperacion=p.unidad_recibida || '';
    });
    gestion.append(fila);
  }
  const inventario=d.movimientos.filter(m=>m.estado==='REGISTRADO');
  if (inventario.length && (fact || roles.has('gerencia') || roles.has('administracion'))) {
    documentosInventario(gestion,id,inventario,fact && fisico);
  }
  if (fact && fisico && !c.aprobacion_pendiente && d.partidas.some(p=>p.destino)) formulario(gestion,'Registrar movimiento excepcional',id,'movimiento',[item,
    campo('tipo','Operación','select',{ valores:[...(!c.flujo_aprobacion?[['INGRESO','Guía de Entrada']]:[]),['TRASLADO','Traslado'],['CONSUMO_INTERNO','Guía de Salida por consumo']] }),
    {...folio,opcional:true},fecha,cantidad,unidad,campo('destino','Destino','select',{ opcional:true,valores:[['BOD102','Bodega 102'],['BOD101','Bodega 101'],['PNC','PNC']] }),
    {...motivo,label:'Justificación del movimiento excepcional'},...equivalencia],{},form=>{
    const actualizar=()=>{
      const i=d.items.find(r=>String(r.id)===form.elements.item_id.value);
      if(i?.unidad && !form.elements.unidad.value) form.elements.unidad.value=i.unidad;
      convertirVisible(form,form.elements.unidad.value,form.elements.folio.value.startsWith('SIM-')?'L':null);
      form.elements.destino.parentElement.hidden=form.elements.tipo.value==='CONSUMO_INTERNO';
    };
    form.addEventListener('input',actualizar);actualizar();
  });
  if (fact && fisico && c.flujo_aprobacion) for (const i of d.items.filter(i=>i.destino==='BOD102')) {
    if (!d.movimientos.some(m=>m.item_id===i.id && m.destino==='BOD102' && m.tipo_operacion==='INGRESO' && m.confirmado_en) ||
        d.movimientos.some(m=>m.item_id===i.id && m.origen==='BOD102' && m.destino==='PNC' && m.estado==='REGISTRADO')) continue;
    formulario(gestion,'Derivar a PNC · '+i.descripcion_producto,id,'derivar-pnc',[{...folio,opcional:true},fecha,motivo],
      {item_id:i.id,tipo:'TRASLADO'});
  }
  if (fact || roles.has('gerencia') || roles.has('administracion')) {
    const pnc=new Map();
    for (const m of inventario.filter(m=>[m.origen,m.destino].includes('PNC'))) {
      const clave=[m.item_id,m.unidad].join('|');
      if(!pnc.has(clave))pnc.set(clave,{producto:m.producto,unidad:m.unidad,item:m.item_id,ingreso:0,traslado:0,consumo:0,saldo:0,
        pendientes:0,diferencia:false,simulado:false});
      const saldo=pnc.get(clave);
      const valor=cantidadEscalada(m.cantidad);
      if(m.destino==='PNC')saldo.ingreso+=valor;
      else if(m.tipo_operacion==='CONSUMO_INTERNO')saldo.consumo+=valor;
      else saldo.traslado+=valor;
      if(['VERIFICADO','SIMULADO'].includes(m.estado_verificacion)) saldo.saldo+=m.destino==='PNC'?valor:-valor;
      else saldo.pendientes++;
      saldo.diferencia ||= m.diferencia_pendiente;
      saldo.simulado ||= m.estado_verificacion==='SIMULADO';
    }
    if(pnc.size) {
      gestion.append(nodo('h3','Conciliación documental de PNC'));
      tabla(gestion,['Producto','Ingreso administrativo','Cantidad efectiva','Traslados requeridos','Consumo requerido','Documentos pendientes','Saldo confirmado','Saldo esperado'],
        [...pnc.values()].map(m=>{
          const evaluaciones=d.partidas.filter(p=>p.devolucion_item_id===m.item && Number(p.requiere_control_calidad));
          const completa=evaluaciones.length>0 && evaluaciones.every(p=>p.evaluacion_id && p.unidad_efectiva===m.unidad);
          const efectiva=evaluaciones.reduce((sum,p)=>sum+cantidadEscalada(p.cantidad_efectiva),0);
          const saldoEsperado=evaluaciones.flatMap(p=>p.clasificaciones)
            .filter(c=>c.destino==='PNC' && c.unidad===m.unidad).reduce((sum,c)=>sum+cantidadEscalada(c.cantidad),0);
          const cantidad=v=>medida(v/10000)+' '+m.unidad;
          const conciliado=completa && m.saldo===saldoEsperado && !m.pendientes && !m.diferencia;
          const alerta=m.pendientes || m.diferencia || (completa && m.saldo!==saldoEsperado);
          const confirmado=nodo('span',null,{class:'dev-saldo-confirmado'+(conciliado?' dev-conciliado':alerta?' dev-advertencia':'')});
          confirmado.append(nodo('strong',cantidad(m.saldo)));
          if(conciliado) confirmado.append(nodo('small',m.simulado?'✓ Conciliado (simulación)':'✓ Conciliado'));
          else if(alerta) confirmado.append(nodo('small',m.diferencia?'Diferencia pendiente':'Por conciliar'));
          return [m.producto,cantidad(m.ingreso),completa?cantidad(efectiva):'Según evaluación y unidad',
            cantidad(m.traslado),cantidad(m.consumo),m.pendientes,
            confirmado,
            completa?nodo('strong',cantidad(saldoEsperado),{class:'dev-saldo-esperado'}):'Según evaluación y unidad'];
        })).classList.add('dev-conciliacion','dev-tabla-adaptable');
      if([...pnc.values()].some(m=>m.pendientes)) gestion.append(nodo('p','La conciliación sigue pendiente mientras falten documentos por verificar.',
        {class:'dev-advertencia dev-aviso-conciliacion'}));
    }
  }

  const calidad = seccion('Evaluación técnica');
  const control = d.partidas.filter(p=>Number(p.requiere_control_calidad));
  const sinEvaluar = control.filter(p=>!p.evaluacion_id);
  const camposEvaluacion=[
    {...cantidad,label:'Cantidad efectiva',min:'0'},unidad,campo('resultado','Resultado','select',{
      valores:[['CONFORME','Producto conforme'],['OBSERVADO','Producto parcialmente recuperable'],['NO_CONFORME','Producto no conforme']],
    }),campo('dictamen','Observaciones técnicas','textarea'),campo('justificacion_diferencia','Justificación de la pérdida o consumo previo','textarea',{opcional:true}),
    campo('motivo_diferencia','Motivo de la diferencia sin clasificar','textarea',{opcional:true}),
    ...[['BOD102','Bodega 102 · Apto para venta'],['BOD101','Bodega 101 · Materia prima recuperable'],['PNC','PNC definitivo · No recuperable']].map(([nombre,label])=>({...cantidad,nombre,label,min:'0',opcional:true})),
    ...equivalencia];
  if (lab && fisico && sinEvaluar.length) formulario(calidad,'Finalizar evaluación técnica',id,'evaluar',[partidas(sinEvaluar),...camposEvaluacion],{},
    (form,btn)=>medicionLaboratorio(form,btn,sinEvaluar),true);
  const evaluadas = control.filter(p=>p.evaluacion_id);
  const evaluaciones=seccion('Evaluaciones completadas');
  tabla(evaluaciones,['Producto','Cantidad efectiva','Resultado','Clasificación','Dictamen'],evaluadas.map(p=>[
    p.producto,medida(p.cantidad_efectiva)+' '+p.unidad_efectiva,rotulo(p.resultado),
    p.clasificaciones.map(x=>rotulo(x.destino)+' · '+medida(x.cantidad)+' '+x.unidad).join(', '),
    p.dictamen ? detalleTexto('Ver dictamen',p.dictamen) : '—',
  ]));
  if (lab && fisico && evaluadas.length) formulario(evaluaciones,'Rectificar evaluación',id,'rectificar-evaluacion',[partidas(evaluadas),...camposEvaluacion,motivo],{},(form,btn)=>medicionLaboratorio(form,btn,evaluadas));

  const confirmacion = seccion('Confirmación física');
  const movimientosCompletados=seccion('Movimientos físicos completados');
  tabla(movimientosCompletados,['Producto','Cantidad','Unidad','Destino autorizado','Documento de respaldo','Confirmación física'],
    d.movimientos.filter(m=>m.estado==='REGISTRADO' && m.confirmado_en && !m.acredita_laboratorio).map(m=>[
      m.producto,medida(m.cantidad_fisica),m.unidad_fisica,rotulo(m.destino),m.documento_folio || 'Pendiente de folio',
      estampa(m.confirmado_en)]));
  const pendientes = d.movimientos.filter(m=>['INGRESO','TRASLADO'].includes(m.tipo_operacion) &&
    m.estado === 'REGISTRADO' && !m.confirmado_en && !m.acredita_laboratorio);
  if (bod && fisico) {
    const directos=m=>m.tipo_operacion==='INGRESO' && m.destino==='BOD102';
    const conformes=pendientes.filter(m=>!m.diferencia_pendiente);
    confirmarDestinos(confirmacion,id,conformes.filter(directos),'Confirmar ingreso a Bodega 102');
    confirmarDestinos(confirmacion,id,conformes.filter(m=>!directos(m)),'Confirmar destinos físicos');
  }
  if (fact && fisico) for (const m of d.movimientos.filter(m=>m.diferencia_pendiente && m.estado==='REGISTRADO')) {
    confirmacion.append(nodo('p',[m.producto,m.diferencia?.cantidad!=null ?
      'Cantidad informada '+medida(m.diferencia.cantidad)+' '+(m.diferencia.unidad || m.unidad) : null,m.diferencia?.comentario].filter(Boolean).join(' · ')));
    formulario(confirmacion,'Resolver diferencia · '+m.producto+' → '+rotulo(m.destino),id,'resolver-diferencia',[motivo],{movimiento_id:m.id},null,true);
  }
  const provisionales = d.movimientos.filter(m=>m.estado==='REGISTRADO' && m.estado_verificacion==='PENDIENTE' && !m.confirmado_en && !m.tarea_tecnica);
  if (fact && fisico && provisionales.length) formulario(confirmacion,'Rectificar documento pendiente',id,'rectificar-movimiento',[
    campo('movimiento_id','Documento pendiente','select',{ valores:provisionales.map(m=>[m.id,m.documento_folio]) }),motivo,
  ]);
  const cierreFisico=d.cierres.fisico || {cerrado:!fisico,espera:true};
  const documentosPendientes=inventario.filter(m=>['PENDIENTE','OBSERVADO'].includes(m.estado_verificacion)).length;
  cierreManual(cierre,id,'fisico',/^Existen documentos de inventario sin verificar/.test(cierreFisico.mensaje || '') && documentosPendientes
    ? {...cierreFisico,mensaje:documentosPendientes===1?'Falta verificar un documento de inventario.':
      'Faltan '+documentosPendientes+' documentos de inventario por verificar.'}
    : cierreFisico);

  const nc = seccion('Regularización comercial');
  if(!comercial && (fact || d.resoluciones.length)) nc.append(nodo('p','Gestión comercial finalizada',{class:'dev-badge dev-badge--ok'}));
  tabla(nc,['Tipo','Folio','Cantidad','Verificación','Estado'],
    d.resoluciones.map(r=>[rotulo(r.tipo),r.documento_folio,medida(r.cantidad),estadoVisual(r.estado_verificacion),rotulo(r.estado)]));
  if (fact && comercial) {
    for (const r of d.resoluciones.filter(r=>r.tipo==='NOTA_CREDITO' && r.estado==='ACTIVA' && ['PENDIENTE','OBSERVADO'].includes(r.estado_verificacion))) {
      const fila=nodo('div',null,{class:'dev-linea'});
      fila.append(nodo('p','NC '+r.documento_folio+' · '+medida(r.cantidad)));
      formulario(fila,'Verificar nota de crédito pendiente',id,'verificar-nc',[folio,
        ...(c.tipo_documento_origen==='GUIA'?[campo('factura_relacionada','Factura vinculada','text',{opcional:true})]:[]),...equivalencia],
      {tipo:'NOTA_CREDITO',resolucion_id:r.id},form=>{
        form.elements.folio.value=r.documento_folio || '';
        form.dataset.unidadOperacion=r.unidad || '';
      });
      nc.append(fila);
    }
    const disponibles=d.items.filter(i=>i.saldo_comercial==null || Number(i.saldo_comercial)>0);
    if(disponibles.length) formulario(nc,'Guardar regularización comercial',id,'regularizar',[
      {...item,valores:disponibles.map(i=>[i.id,i.descripcion_producto])},campo('tipo','Alternativa','select',{valores:[
      ['NC_TOTAL','Nota de Crédito por el saldo total'],['NOTA_CREDITO','Nota de Crédito parcial'],['SIN_MODIFICACION','No corresponde Nota de Crédito'],
    ]}),folio,cantidad,{...motivo,label:'Justificación'},
      ...(c.tipo_documento_origen==='GUIA'?[campo('factura_relacionada','Factura relacionada con la guía','text',{opcional:true})]:[]),
      ...equivalencia],{},(form,guardar)=>{
        const saldo=nodo('output',null,{class:'dev-saldo-comercial','aria-live':'polite'});
        const error=nodo('p',null,{class:'dev-error-validacion dev-mensaje-cantidad dev-wide',role:'status',hidden:''});
        const consulta=form.querySelector('.dev-consulta');
        const consultar=consulta.querySelector('button');
        const guardarPendiente=form.querySelector('[data-accion-pendiente]');
        form.classList.add('dev-regularizacion');
        form.prepend(saldo);
        form.insertBefore(error,guardar);
        let productoAnterior;
        let tipoAnterior;
        const actualizar=()=>{
          const el=form.elements;
          const sinNc=el.tipo.value==='SIN_MODIFICACION';
          const producto=disponibles.find(i=>String(i.id)===el.item_id.value);
          const pendiente=producto?.saldo_comercial;
          if(productoAnterior!==producto?.id || tipoAnterior!==el.tipo.value) {
            el.cantidad.value=valorCantidad(pendiente);
            productoAnterior=producto?.id;tipoAnterior=el.tipo.value;
          }
          saldo.textContent=pendiente==null ? (producto?'Saldo pendiente de identificar. Asocie el documento original.':'Seleccione un producto para ver el saldo comercial.')
            : (Number(producto.origen_asociado)?'Saldo comercial pendiente':'Saldo provisional')+' · '+medida(pendiente)+' '+(producto.unidad || '');
          if(pendiente!=null) el.cantidad.max=valorCantidad(pendiente);
          else el.cantidad.removeAttribute('max');
          const mostrar=(input,visible,requerido)=>{
            input.parentElement.hidden=!visible;input.disabled=!visible;input.required=visible && requerido;
          };
          const total=el.tipo.value==='NC_TOTAL';
          mostrar(el.cantidad,!total,true);
          mostrar(el.motivo,sinNc,true);
          mostrar(el.folio,!sinNc,true);
          if(el.factura_relacionada) mostrar(el.factura_relacionada,!sinNc,false);
          consulta.hidden=sinNc;
          guardarPendiente.hidden=sinNc;
          if(sinNc) for(const extra of ['opcion','referencia']) if(el[extra])el[extra].disabled=true;
          convertirVisible(form,d.items.find(i=>String(i.id)===el.item_id.value)?.unidad,
            !sinNc && el.folio.value.startsWith('SIM-')?'L':null);
          let mensaje='';
          const valor=cantidadEscalada(el.cantidad.value);
          if(producto && el.tipo.value) {
            if(total && (!Number(producto.origen_asociado) || !(valor>0))) mensaje='Asocie el documento original con saldo disponible.';
            else if (!total && (el.cantidad.validity.badInput || (el.cantidad.value!=='' && (!decimalValido(el.cantidad) || valor<=0)))) {
              mensaje='Ingrese una cantidad mayor a cero con hasta cuatro decimales.';
            } else if(pendiente!=null && valor>cantidadEscalada(pendiente)) {
              mensaje='La cantidad supera el saldo disponible de '+medida(pendiente)+' '+(producto.unidad || '')+'.';
            }
          }
          const invalida=!producto || !el.tipo.value || !valor || Boolean(mensaje);
          el.cantidad.setCustomValidity(mensaje);
          el.cantidad.setAttribute('aria-invalid',String(Boolean(mensaje)));
          error.textContent=mensaje;
          error.hidden=!mensaje;
          form.dataset.cantidadInvalida=String(invalida);
          guardar.disabled=invalida;
          guardarPendiente.disabled=invalida;
          consultar.disabled=invalida || consultar.dataset.consultando==='true';
        };
        form.addEventListener('input',actualizar);actualizar();
      },true);
    else nc.append(nodo('p','Saldo comercial pendiente · '+[...new Set(d.items.map(i=>i.unidad))]
      .map(unidad=>'0'+(unidad?' '+unidad:'')).join(' · '),{class:'dev-saldo-comercial'}));
    const activas = d.resoluciones.filter(r=>r.estado==='ACTIVA');
    if (activas.length) formulario(nc,'Rectificar regularización',id,'rectificar-nc',[
      campo('resolucion_id','Regularización activa','select',{ valores:opcionesRectificacion(activas) }),motivo,
    ]);
  }
  cierreManual(cierre,id,'comercial',d.cierres.comercial || {cerrado:!comercial,espera:true});
  if (fact && d.cierres.fisico?.habilitado && d.cierres.comercial?.habilitado) {
    formulario(cierre,'Finalizar devolución',id,'cerrar-ambas',[],{},null,true);
  }

  const validacion = seccion('Validación del vendedor');
  if(!d.validaciones.length && (fact || roles.has('gerencia') || roles.has('administracion'))) validacion.append(nodo('p','No solicitada.'));
  tabla(validacion,['Vendedor','Estado','Solicitud','Respuesta'],d.validaciones.map(v=>[
    v.vendedor,v.estado==='PENDIENTE'?'Pendiente de respuesta':rotulo(v.estado),v.motivo_solicitud,v.respuesta,
  ]));
  if (fact && comercial && d.vendedores.length && !d.validaciones.some(v=>['PENDIENTE','RECIBIDO'].includes(v.estado))) {
    formulario(validacion,'Solicitar validación',id,'solicitar',[
      campo('vendedor_usuario_id','Vendedor','select',{ valores:d.vendedores.map(v=>[v.id,v.nombre]) }),motivo,
    ]);
  }
  if (comercial) for (const v of d.validaciones) {
    if (roles.has('ventas') && v.estado==='PENDIENTE') formulario(validacion,'Responder validación',id,'responder',[
      campo('resultado','Resultado','select',{ valores:[['CONFIRMACION','Confirmación'],['DIFERENCIAS','Diferencias']] }),
      campo('respuesta','Respuesta','textarea'),
    ],{ validacion_id:v.id },null,true);
    if (fact && v.estado==='RECIBIDO') {
      formulario(validacion,'Aceptar validación',id,'aceptar',[{...motivo,opcional:v.resultado_respuesta!=='DIFERENCIAS'}],{ validacion_id:v.id });
      formulario(validacion,'Pedir aclaración',id,'aclarar',[{...motivo,label:'Indique qué debe aclarar el vendedor'}],{ validacion_id:v.id });
    }
    if (fact && ['PENDIENTE','RECIBIDO'].includes(v.estado)) {
      formulario(validacion,'Retirar solicitud',id,'retirar-validacion',[motivo],{validacion_id:v.id});
    }
  }

  const historia = seccion('Historial y adjuntos');
  if (fact && contexto.puede_reabrir && (!fisico || !comercial)) {
    const valores = [];
    if (!fisico) valores.push(['fisica','Física']);
    if (!comercial) valores.push(['comercial','Comercial']);
    if (!fisico && !comercial) valores.push(['ambas','Ambas']);
    formulario(historia,'Reabrir una dimensión',id,'reabrir',[campo('dimension','Dimensión','select',{ valores }),motivo]);
  }
  tabla(historia,['Fecha y hora','Usuario','Área','Acción','Comentario'],d.historial.map(h=>[
    estampa(h.creado_en),h.usuario_nombre,rotulo(h.area),etiquetasHistorial[h.accion] || rotulo(h.accion),h.comentario,
  ]));
  for (const adj of d.adjuntos) {
    const boton = botonUi(adj.nombre_original);
    boton.addEventListener('click',async () => {
      try {
        const headers = new Headers();
        const token = localStorage.getItem('token');
        if (token) headers.set('Authorization','Bearer '+token);
        const r = await fetch(base+'/'+id+'/adjuntos/'+adj.id,{headers});
        if (!r.ok) throw new Error('Adjunto no disponible.');
        const url = URL.createObjectURL(await r.blob());
        const a = nodo('a',null,{href:url,download:adj.nombre_original});
        a.click();
        setTimeout(()=>URL.revokeObjectURL(url),1000);
      } catch (error) { aviso.textContent=error.message; }
    });
    historia.append(boton);
  }
  const contextoArchivo = fact && comercial ? 'DEV' : bod && fisico && d.partidas.length ? 'RECEPCION' : null;
  if (contextoArchivo) adjuntar(historia,id,contextoArchivo,d.partidas);
  const resumen=seccion('Productos y cantidades');
  tabla(resumen,['Producto','Original o declarada','Recepción registrada','Ingreso administrativo','Efectiva evaluada','Diferencia','Motivo'],d.items.map(i=>{
    const partidas=d.partidas.filter(p=>p.devolucion_item_id===i.id);
    const evaluadas=partidas.filter(p=>p.evaluacion_id);
    const entradas=inventario.filter(m=>m.item_id===i.id && m.tipo_operacion==='INGRESO');
    const administrativo=entradas.length?entradas.map(m=>[m.cantidad,m.unidad]):
      partidas.length===1 && partidas[0].cantidad_administrativa!=null?
        [[partidas[0].cantidad_administrativa,partidas[0].unidad_recibida]]:[];
    const diferencias=evaluadas.filter(p=>p.cantidad_administrativa!=null && p.unidad_efectiva===p.unidad_recibida).map(p=>[
      (cantidadEscalada(p.cantidad_administrativa)-cantidadEscalada(p.cantidad_efectiva))/10000,p.unidad_efectiva,
    ]);
    const cantidades=(valores,cuandoVacio)=>{
      const unidades=new Map();
      for(const [valor,u] of valores) unidades.set(u,(unidades.get(u) || 0)+cantidadEscalada(valor));
      return [...unidades].map(([u,v])=>medida(v/10000)+' '+u).join(' · ') || cuandoVacio;
    };
    return [[i.codigo_producto,i.descripcion_producto].filter(Boolean).join(' · '),
      i.cantidad_documento==null && i.cantidad_solicitada==null?'Sin antecedente':medida(i.cantidad_documento ?? i.cantidad_solicitada)+' '+(i.unidad || ''),
      Number(i.cantidad_recibida)>0?medida(i.cantidad_recibida)+' '+(i.unidad || ''):'Sin recepción registrada',
      cantidades(administrativo,partidas.length>1?'Consultar partidas':'Sin ingreso registrado'),
      cantidades(evaluadas.map(p=>[p.cantidad_efectiva,p.unidad_efectiva]),'Sin evaluación técnica'),
      cantidades(diferencias,'Sin comparación')+(diferencias.some(([v])=>v!==0) && evaluadas.some(p=>p.consumo_previo)?' · Pérdida o consumo previo':''),
      i.motivo || 'Sin motivo registrado'];
  }))?.classList.add('dev-tabla-adaptable');
  const cerrada=!fisico && !comercial;
  const fisicoListo=Boolean(d.cierres.fisico?.habilitado);
  const comercialListo=Boolean(d.cierres.comercial?.habilitado);
  const seccionPorAccion=accion=>{
    if (/aprobar/i.test(accion)) return aprobacion;
    if (/evaluar/i.test(accion)) return calidad;
    if (/confirmar|diferencia/i.test(accion)) return confirmacion;
    if (/recepción/i.test(accion)) return recepcion;
    if (/direccionar|inventario|guía de entrada|traslados/i.test(accion)) return gestion;
    if (/vendedor|validación/i.test(accion)) return validacion;
    if (/^finalizar/i.test(accion) || (comercialListo && accion==='Regularizar y finalizar gestión comercial')) return cierre;
    if (/crédito|comercial/i.test(accion)) return nc;
    return null;
  };
  const tareaActiva=(!cerrada && fact && (fisicoListo || comercialListo)) ?
    {rol:'facturacion',area:'Facturación',accion:fisicoListo && comercialListo?'Finalizar devolución':
      fisicoListo?'Finalizar gestión física':'Finalizar gestión comercial'} :
    (!cerrada && c.tarea_propia ? c.accion_pendiente : null);
  const prioridadAccion=tareaActiva ? seccionPorAccion(tareaActiva.accion) : null;
  const prioritaria=prioridadAccion?.children.length>1 ? prioridadAccion : null;
  const trabajo=nodo('div',null,{class:'dev-stack dev-trabajo'});
  const completadas=new Map([
    [evaluaciones,evaluadas.length+' evaluadas'],
    [movimientosCompletados,inventario.filter(m=>m.confirmado_en && !m.acredita_laboratorio).length+' confirmados'],
  ]);
  if(cerrada) completadas.set(cierre,'Finalizada');
  if(!comercial) completadas.set(nc,'Finalizada');
  if(inventario.length && !inventario.some(m=>['PENDIENTE','OBSERVADO'].includes(m.estado_verificacion)) && !fisico) {
    completadas.set(gestion,inventario.some(m=>m.estado_verificacion==='SIMULADO')?'Incluye simulación':'Verificados');
  }
  const plegable=(caja,tarea=null,esPrincipal=false)=>{
    const contenedor=nodo('details',null,{class:'grafico-card dev-panel'+(esPrincipal?' dev-gestion-activa':'')});
    const cabecera=nodo('summary',null,{class:'dev-gestion-titulo'});
    cabecera.append(nodo('span',tarea?nombreTarea(tarea.accion):caja.firstElementChild.textContent));
    if(tarea) cabecera.append(nodo('span',tarea.area,{class:'dev-badge dev-badge--pendiente'}));
    else if(completadas.has(caja)) cabecera.append(nodo('span',completadas.get(caja),{class:'dev-badge dev-badge--ok'}));
    caja.firstElementChild.remove();
    caja.classList.remove('grafico-card');
    contenedor.open=esPrincipal;
    contenedor.append(cabecera,caja);
    return contenedor;
  };
  const ubicadas=new Set();
  if(prioritaria) {
    trabajo.append(plegable(prioritaria,tareaActiva,true));
    ubicadas.add(prioritaria);
  }
  if(!cerrada) {
    const grupo=nodo('details',null,{class:'grafico-card dev-panel dev-otras-gestiones'});
    grupo.append(nodo('summary','Otras gestiones pendientes',{class:'dev-gestion-titulo'}));
    for(const tarea of c.tareas) {
      const caja=seccionPorAccion(tarea.accion);
      if(prioritaria && caja===prioritaria && tarea.rol===tareaActiva.rol) continue;
      if(caja?.children.length>1 && roles.has(tarea.rol) && !ubicadas.has(caja)) {
        grupo.append(plegable(caja,tarea));
        ubicadas.add(caja);
      } else {
        grupo.append(nodo('p',tarea.area+' · '+nombreTarea(tarea.accion)));
      }
    }
    if(grupo.children.length>1) trabajo.append(grupo);
  }
  const consulta=cerrada?[gestion,nc,validacion,cierre]:[aprobacion,calidad,gestion,confirmacion,nc,validacion,cierre];
  for(const caja of consulta) {
    if(!ubicadas.has(caja) && caja.children.length>1) trabajo.append(plegable(caja));
  }
  const antecedentes=nodo('details',null,{class:'grafico-card dev-panel dev-antecedentes'});
  antecedentes.append(nodo('summary','Antecedentes e historial',{class:'dev-gestion-titulo'}));
  for(const caja of [origen,resumen,recepcion,evaluaciones,movimientosCompletados,historia]) {
    if(!ubicadas.has(caja) && caja.children.length>1) antecedentes.append(plegable(caja));
  }
  panel.replaceChildren(encabezado(d),trabajo,antecedentes);
}

function cierreManual(caja,id,dimension,estado) {
  if (!estado) return;
  const nombre=dimension==='fisico'?'física':'comercial';
  const bloque=nodo('div',null,{class:'dev-cierre-estado'});
  const situacion=estado.cerrado?'Finalizada':estado.habilitado?'Requisitos completos':estado.espera?'En espera':'Pendiente';
  bloque.append(nodo('strong','Gestión '+nombre),nodo('span',situacion,
    {class:'dev-badge dev-badge--'+(estado.cerrado?'ok':estado.habilitado || estado.espera?'espera':'pendiente')}));
  if (estado.habilitado) formulario(bloque,'Finalizar gestión '+nombre,id,'cerrar-'+dimension,[],{},null,true);
  else if (!estado.cerrado && estado.mensaje) bloque.append(nodo('p',estado.mensaje));
  caja.append(bloque);
}

function medicionLaboratorio(form,boton,partidas) {
  form.classList.add('dev-laboratorio');
  const el=form.elements;
  const contextoPartida=nodo('p',null,{class:'dev-texto-secundario dev-wide'});
  const diferenciaAdministrativa=nodo('p',null,{class:'dev-diferencia-administrativa dev-wide',role:'status'});
  const status=nodo('span');
  const resultados=nodo('div',null,{class:'dev-mediciones dev-wide',role:'status'});
  resultados.append(status);
  const perdida=nodo('label','La diferencia corresponde a pérdida o consumo previo',{class:'dev-checkbox dev-wide'});
  const consumo=nodo('input',null,{type:'checkbox',name:'consumo_previo'});
  perdida.prepend(consumo);
  const destinos=nodo('fieldset',null,{class:'dev-distribuir dev-wide'});
  destinos.append(nodo('legend','Distribución por destino'));
  const disponibles=new Map();
  for(const [codigo,nombre] of [['BOD102','Bodega 102'],['BOD101','Bodega 101'],['PNC','PNC definitivo']]) {
    const label=el[codigo].parentElement;
    el[codigo].setAttribute('aria-label',label.textContent.trim());
    label.firstChild.textContent=nombre;
    const disponible=nodo('small',null,{id:'max-'+form.elements.partida_id.options[1]?.value+'-'+codigo+'-'+(form.elements.motivo?'rectificar':'evaluar')});
    el[codigo].setAttribute('aria-describedby',disponible.id);
    label.append(disponible);
    disponibles.set(codigo,disponible);
    destinos.append(label);
  }
  el.dictamen.parentElement.classList.add('dev-wide');
  const justificacion=el.justificacion_diferencia;
  const otraJustificacion=el.motivo_diferencia;
  justificacion.parentElement.classList.add('dev-wide');
  otraJustificacion.parentElement.classList.add('dev-wide');
  justificacion.parentElement.firstChild.textContent='Justificación de la pérdida o consumo previo (obligatoria)';
  otraJustificacion.parentElement.firstChild.textContent='Motivo de la diferencia sin clasificar (obligatorio)';
  el.partida_id.parentElement.classList.add('dev-wide');
  if(partidas.length===1) el.partida_id.parentElement.hidden=true;
  form.insertBefore(contextoPartida,el.cantidad.parentElement);
  form.insertBefore(destinos,boton);
  form.insertBefore(resultados,boton);
  form.insertBefore(diferenciaAdministrativa,boton);
  form.insertBefore(perdida,boton);
  form.insertBefore(justificacion.parentElement,boton);
  form.insertBefore(otraJustificacion.parentElement,boton);
  const actual=()=>partidas.find(p=>String(p.id)===el.partida_id.value);
  const activarJustificacion=(campo,visible)=>{
    campo.parentElement.hidden=!visible;
    campo.required=visible;
    campo.disabled=!visible;
    if(!visible) campo.value='';
    campo.setCustomValidity(visible && !campo.value.trim()?'Justifique la diferencia.':'');
  };
  const actualizar=()=>{
    const p=actual();
    const unidad=el.unidad.value.trim();
    const validaEfectiva=decimalValido(el.cantidad);
    const efectiva=validaEfectiva?cantidadEscalada(el.cantidad.value):0;
    const cantidades=[...disponibles.keys()].map(k=>decimalValido(el[k])?cantidadEscalada(el[k].value):0);
    const total=cantidades.reduce((s,c)=>s+c,0);
    const diferencia=efectiva-total;
    let distribucionInvalida=false;
    [...disponibles].forEach(([k,etiqueta],indice)=>{
      const campo=el[k];
      const limite=Math.max(0,efectiva-(total-cantidades[indice]));
      campo.max=valorCantidad(limite/10000);
      const mensaje=campo.validity.badInput || (campo.value!=='' && !decimalValido(campo))?
        'Ingrese una cantidad no negativa con hasta cuatro decimales.':
        cantidades[indice]>limite?'La cantidad supera el máximo de '+medida(limite/10000)+' '+unidad+'.':'';
      campo.setCustomValidity(mensaje);
      campo.setAttribute('aria-invalid',String(Boolean(mensaje)));
      etiqueta.textContent='Máx. '+medida(limite/10000)+(unidad?' '+unidad:'');
      distribucionInvalida ||= Boolean(mensaje);
    });
    const efectivaInvalida=el.cantidad.validity.badInput || (el.cantidad.value!=='' && !validaEfectiva);
    el.cantidad.setCustomValidity(efectivaInvalida?'Ingrese una cantidad efectiva no negativa con hasta cuatro decimales.':'');
    el.cantidad.setAttribute('aria-invalid',String(efectivaInvalida));
    const distinta=Boolean(p && unidad.toUpperCase()!==p.unidad_recibida?.toUpperCase());
    convertirVisible(form,p?.unidad_recibida,unidad);
    const num=Number(el.numerador.value),den=Number(el.denominador.value);
    const comparar=valor=>valor==null || (distinta && !(num>0 && den>0))?null:
      Math.round(cantidadEscalada(valor)*(distinta?num/den:1));
    const comparable=comparar(p?.cantidad);
    const administrativa=comparar(p?.cantidad_administrativa);
    const deltaAdministrativo=validaEfectiva && administrativa!==null ? administrativa-efectiva : 0;
    const justifica=!!p && validaEfectiva && ((comparable!==null && comparable!==efectiva) || deltaAdministrativo!==0);
    perdida.hidden=deltaAdministrativo===0;
    consumo.disabled=perdida.hidden || deltaAdministrativo<0 || !p?.consumo_clasificable;
    if(consumo.disabled) consumo.checked=false;
    activarJustificacion(justificacion,consumo.checked);
    activarJustificacion(otraJustificacion,justifica && !consumo.checked);
    boton.disabled=!p || !validaEfectiva || distribucionInvalida || diferencia!==0 ||
      (consumo.checked && !justificacion.value.trim()) || (justifica && !consumo.checked && !otraJustificacion.value.trim());
    const error=efectivaInvalida || distribucionInvalida || diferencia<0;
    resultados.classList.toggle('dev-error-validacion',error);
    status.textContent=efectivaInvalida?'Ingrese una cantidad efectiva no negativa con hasta cuatro decimales.':
      diferencia<0?'Distribución inválida. Excede la cantidad efectiva en '+medida(-diferencia/10000)+' '+unidad+'.':
        distribucionInvalida?'Distribución inválida. Revise las cantidades y los máximos por destino.':
          !validaEfectiva?'Ingrese la cantidad efectiva.':'Efectiva '+medida(efectiva/10000)+' '+unidad+' · Distribuida '+
            medida(total/10000)+' '+unidad+' · Por distribuir '+medida(diferencia/10000)+' '+unidad;
    diferenciaAdministrativa.classList.toggle('dev-advertencia',deltaAdministrativo!==0);
    diferenciaAdministrativa.textContent=deltaAdministrativo!==0?
      '⚠ Advertencia: diferencia administrativa de '+medida(Math.abs(deltaAdministrativo)/10000)+' '+unidad+
        (deltaAdministrativo<0?' por sobre el ingreso.':'.'):
      administrativa!==null && validaEfectiva?'Ingreso administrativo conciliado: '+medida(administrativa/10000)+' '+unidad+'.':'';
  };
  const elegir=()=>{
    const p=actual();
    contextoPartida.textContent=p ? [p.codigo_producto,p.producto,p.cantidad_original==null?null:'Original '+medida(p.cantidad_original),
      (p.ingreso_pnc_id?'Declarado ':'Recibido ')+medida(p.cantidad)+' '+(p.unidad_recibida||''),
      p.condicion_fisica && rotulo(p.condicion_fisica),p.motivo,p.observaciones].filter(Boolean).join(' · ') : '';
    el.unidad.value=p?.unidad_recibida || '';
    el.unidad.readOnly=Boolean(p?.ingreso_pnc_id);
    el.cantidad.value=valorCantidad(p?.cantidad_efectiva ?? (p?.ingreso_pnc_id ? null : p?.cantidad));
    consumo.checked=Boolean(p?.consumo_previo);
    for(const k of ['BOD101','BOD102','PNC']) el[k].value=valorCantidad(p?.clasificaciones.find(c=>c.destino===k)?.cantidad);
    actualizar();
  };
  el.partida_id.addEventListener('change',elegir);
  form.addEventListener('input',actualizar);
  elegir();
}

function adjuntar(caja,id,contextoArchivo,partidas) {
  const form = nodo('form',null,{ class:'dev-flujo-form' });
  controles(form,[campo('archivo','Adjunto','file')]);
  form.elements.archivo.accept = 'application/pdf,image/png,image/jpeg,image/webp';
  if (contextoArchivo==='RECEPCION') controles(form,[campo('recepcion_id','Recepción','select',{ valores:
    [...new Set(partidas.map(p=>p.recepcion_id))].map(i=>[i,'Recepción '+i]),
  })]);
  const boton = botonUi('Adjuntar',{tipo:'submit'});
  form.append(boton);
  form.addEventListener('submit',async e=>{
    e.preventDefault();
    boton.disabled=true;
    try {
      const datos=new FormData(form);
      datos.set('contexto',contextoArchivo);
      await api('/'+id+'/adjuntos',{method:'POST',datos});
      await abrir(id);
    } catch (error) {
      aviso.textContent=error.message;
    } finally {
      boton.disabled=false;
    }
  });
  caja.append(form);
}

async function abrir(id) {
  const actual = ++solicitud;
  const data = await api('/'+id);
  if (actual !== solicitud) return;
  const entrada=listado.hidden===false;
  if(entrada) posicion=window.scrollY;
  seleccionado = id;
  detalleVigente = data;
  detalle(data);
  listado.hidden=true;
  panel.hidden=false;
  if (entrada) panel.querySelector('button')?.focus();
  return data;
}

async function volverListado() {
  ++solicitud;
  panel.hidden=true;
  listado.hidden=false;
  try { await listar(paginas?.pagina || 1); }
  catch(err) { aviso.textContent=err.message; }
  finally {
    bandeja.querySelector('[aria-pressed=true]')?.focus({preventScroll:true});
    window.scrollTo(0,posicion);
  }
}

async function listar(pagina=1) {
  const actual = ++consulta;
  bandeja.setAttribute('aria-busy','true');
  let resultado;
  try {
    const query=new URLSearchParams(new FormData(root.querySelector('#dev-buscar')));
    query.set('pagina',pagina);
    query.set('ambito',ambito);
    resultado=await api('/?'+query,{respuestaCompleta:true});
  }
  finally { if (actual===consulta) bandeja.setAttribute('aria-busy','false'); }
  if (actual !== consulta) return;
  expedientes=resultado.datos;
  paginas=resultado.paginacion;
  mostrarBandeja();
}

function mostrarBandeja() {
  const rows=expedientes;
  const {propias,otras,en_proceso,finalizadas,todos,total,tamano,pagina,paginas:totalPaginas}=paginas;
  indicadores.replaceChildren();
  for(const [clave,titulo,numero] of [
    ['propias','Pendientes de mi área',propias],['otras','En otras áreas',otras],
    ['en-proceso','En proceso',en_proceso],['finalizadas','Finalizadas',finalizadas],['todos','Todos los expedientes',todos],
  ]) {
    const card=nodo('button',null,{class:'kpi-card kpi-card--clickable',type:'button','aria-pressed':String(ambito===clave)});
    const info=nodo('div',null,{class:'kpi-info'});
    info.append(nodo('span',titulo,{class:'kpi-label'}),nodo('strong',numero,{class:'kpi-valor'}));
    card.append(info);indicadores.append(card);
    card.addEventListener('click',()=>{
      ambito=clave;
      root.querySelector('#dev-buscar [name=estado]').value='';
      listar().then(()=>indicadores.querySelector('[aria-pressed=true]')?.focus({preventScroll:true}))
        .catch(err=>{aviso.textContent=err.message;});
    });
  }
  bandeja.replaceChildren(nodo('h2','Bandeja de devoluciones',{class:'grafico-titulo'}));
  if (!rows.length) bandeja.append(nodo('p','No hay expedientes para esta búsqueda.'));
  tabla(bandeja,['Expediente','Fecha','Documento original','Cliente','Etapa actual','Acción pendiente','Área responsable','Estado general'],
    rows.map(row=>{
    const btn = botonUi(row.numero);
    btn.setAttribute('aria-pressed',String(seleccionado===row.id));
    btn.addEventListener('click',async ()=>{
      btn.disabled=true;
      try {
        await abrir(row.id);
        bandeja.querySelectorAll('[aria-pressed]').forEach(b=>b.setAttribute('aria-pressed',String(b===btn)));
      } catch (error) { aviso.textContent=error.message; } finally {btn.disabled=false;}
    });
    const tarea=nodo(row.tarea_propia?'strong':'span',nombreTarea(row.accion_pendiente?.accion) || '—');
    return [btn,estampa(row.fecha),row.folio_origen?rotulo(row.tipo_documento_origen)+' '+row.folio_origen:'—',row.cliente_nombre,
      row.etapa_actual,tarea,row.areas_pendientes.join(' · ') || '—',estadoGeneral(row)];
  }));
  if(totalPaginas>1) {
    const pie=nodo('div',null,{class:'tabla-footer dev-actions'});
    const anterior=botonUi('Anterior'),siguiente=botonUi('Siguiente');
    anterior.disabled=pagina===1;siguiente.disabled=pagina>=totalPaginas;
    const navegar = num=>listar(num).catch(error=>{aviso.textContent=error.message;});
    anterior.addEventListener('click',()=>navegar(pagina-1));
    siguiente.addEventListener('click',()=>navegar(pagina+1));
    pie.append(anterior,nodo('span',`${(pagina-1)*tamano+1}–${Math.min(pagina*tamano,total)} de ${total}`),siguiente);
    bandeja.append(pie);
  }
}

try {
  contexto = await api('/contexto');
  contexto.roles.forEach(rol=>roles.add(rol));
  configurarAlta();
  prepararDashboard();
  root.querySelector('#dev-buscar').addEventListener('submit',async e=>{
    e.preventDefault();
    try { await listar(); } catch (error) { aviso.textContent=error.message; }
  });
  root.querySelector('#dev-buscar select').addEventListener('change',()=>{
    ambito='todos';
    listar().catch(error=>{aviso.textContent=error.message;});
  });
  await listar();
} catch (error) {
  aviso.textContent = error.message;
}
