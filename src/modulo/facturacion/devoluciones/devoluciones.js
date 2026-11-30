const BASE = '/api/devoluciones';
const LOGIN = '/src/modulo/varios/login/index.php';
const SIN_ACCESO = '/src/modulo/varios/sin-acceso/index.html';
const porId = id => document.getElementById(id);
const filtros = porId('filtros');
const busqueda = porId('buscar-documento');
const formulario = porId('formulario');
const dialogo = porId('modal-accion');
const formAccion = porId('form-accion');
const vistas = ['bandeja', 'nueva-devolucion', 'detalle'];
const formatoCantidad = new Intl.NumberFormat('es-CL', { maximumFractionDigits: 4 });
const fechaLocal = new Intl.DateTimeFormat('sv-SE', { timeZone: 'America/Santiago' });
const scope = document.body.dataset.devolucionesContexto;
const areaEntrada = { facturacion: 'Facturación', ventas: 'Ventas', bodega: 'Bodega', laboratorio: 'Laboratorio' }[scope];
const tabInicial = { ventas: 'respaldo', bodega: 'recepciones', laboratorio: 'calidad' }[scope] ?? 'resumen';
const relaciones = { CLIENTE: 'Cliente', VENDEDOR_TEXPRO: 'Vendedor TEXPRO', TRANSPORTE: 'Transporte', OTRO: 'Otro' };

const comerciales = {
  BORRADOR: 'Borrador', PENDIENTE_RESPALDO: 'Pendiente respaldo', EN_REVISION: 'En revisión',
  AUTORIZADA: 'Autorizada', RECHAZADA: 'Rechazada', RESUELTA: 'Resuelta', CERRADA: 'Cerrada', ANULADA: 'Anulada',
};
const fisicos = {
  NO_RECIBIDO: 'No recibido', RECEPCION_PARCIAL: 'Recepción parcial', RECIBIDO: 'Recibido',
  DERIVADO: 'Derivado', CERRADO: 'Cerrado',
};
const estados = {
  ...comerciales, ...fisicos, PENDIENTE: 'Pendiente', VALIDADO: 'Validado', RECHAZADO: 'Rechazado',
  CANCELADO: 'Cancelado', PARCIAL: 'Parcial', COMPLETA: 'Completa', REGISTRADO: 'Registrado',
  ACTIVA: 'Activa', ANULADO: 'Anulado', ITEMS: 'Por ítem', DOCUMENTO_COMPLETO: 'Documento completo',
  FACTURA: 'Factura', GUIA: 'Guía', GUIA_ENTRADA: 'Guía de Entrada', NOTA_CREDITO: 'Nota de Crédito',
  MANUAL: 'Registro manual', SOFTLAND: 'Softland',
};
const areas = { FACTURACION: 'Facturación', VENTAS: 'Ventas', BODEGA: 'Bodega', LABORATORIO: 'Laboratorio', CALIDAD: 'Control de Calidad', GERENCIA: 'Gerencia', ADMINISTRACION: 'Administración' };
const etapasProceso = {
  RESPALDO_VENTAS: 'Respaldo Ventas', AUTORIZACION: 'Autorización', RECEPCION: 'Recepción Bodega',
  MOVIMIENTO_FISICO: 'Movimiento físico', RESOLUCION_COMERCIAL: 'Resolución comercial',
  CONTROL_CALIDAD: 'Control de Calidad', CIERRE: 'Cierre final',
};
const estadosProceso = {
  COMPLETADA: ['Completado','verde'], EN_ESPERA: ['En espera','gris'], PENDIENTE: ['Pendiente','naranja'],
  PARCIAL: ['Parcial','naranja'], NO_REQUERIDA: ['No requerido','gris'],
  RECHAZADA: ['Rechazada','rojo'], ANULADA: ['Anulada','rojo'],
};
const estadosCalidad = { NO_REQUERIDO:'NO_REQUERIDA', PENDIENTE:'PENDIENTE', PARCIAL:'PARCIAL', COMPLETADO:'COMPLETADA' };
const acciones = {
  editar_borrador: 'Editar borrador', solicitar_respaldo: 'Solicitar respaldo', revisar: 'Enviar a revisión',
  autorizar: 'Autorizar', rechazar: 'Rechazar', asignar_ejecutivo: 'Asignar ejecutivo',
  registrar_recepcion: 'Registrar recepción', registrar_movimiento: 'Registrar movimiento',
  registrar_calidad: 'Registrar Control de Calidad',
  registrar_resolucion: 'Registrar resolución', anular: 'Anular devolución', cerrar: 'Cerrar devolución',
  responder: 'Responder respaldo', validar: 'Validar respaldo', cancelar: 'Cancelar solicitud',
  rechazar_respaldo: 'Rechazar respaldo', adjuntar_respaldo: 'Adjuntar evidencia', adjuntar: 'Agregar adjunto',
};
const eventos = {
  DEV_CREADO: 'Devolución creada', DEV_ACTUALIZADO: 'Borrador actualizado', DEV_EN_REVISION: 'Enviada a revisión',
  EJECUTIVO_ASIGNADO: 'Ejecutivo asignado', RESPALDO_SOLICITADO: 'Respaldo solicitado',
  RESPALDO_RESPONDIDO: 'Respaldo respondido', RESPALDO_CANCELADO: 'Solicitud de respaldo cancelada',
  RESPALDO_VALIDADO: 'Respaldo validado', RESPALDO_RECHAZADO: 'Respaldo rechazado', AUTORIZADO: 'Autorización comercial',
  RECHAZADO: 'Rechazo comercial', DEV_ANULADO: 'Devolución anulada', DEV_CERRADO: 'Devolución cerrada',
  RECEPCION_PARCIAL: 'Recepción parcial', RECEPCION_COMPLETA: 'Recepción completa',
  DERIVADO_102: 'Derivación a Bodega 102', DERIVADO_PNC: 'Derivación a PNC', MOVIMIENTO_BODEGA: 'Movimiento de Bodega',
  CALIDAD_REQUERIDA: 'Seguimiento de Calidad requerido', RESOLUCION_REGISTRADA: 'Resolución registrada',
  MEDICION_REQUERIDA: 'Medición solicitada en recepción',
  CALIDAD_EVALUADA: 'Evaluación de Calidad registrada', CALIDAD_COMPLETADA: 'Control de Calidad completado',
  NOTA_CREDITO_REGISTRADA: 'Nota de Crédito registrada', GUIA_ANULADA: 'Guía anulada',
  SIN_MODIFICACION_REGISTRADA: 'Resolución sin modificación registrada', REENVIO_REGISTRADO: 'Reenvío registrado',
  ADJUNTO_REGISTRADO: 'Adjunto registrado',
};
const pestañas = {
  resumen: 'Resumen', productos: 'Productos', respaldo: 'Respaldo', recepciones: 'Recepciones',
  movimientos: 'Movimientos', resoluciones: 'Resoluciones', calidad: 'Calidad', adjuntos: 'Adjuntos', historial: 'Historial',
};
const indicadores = [
  ['facturacion', 'Pendientes Facturación', 'azul', 'M6 3h12v18H6z M9 8h6 M9 12h6'],
  ['respaldo', 'Pendientes respaldo Ventas', 'naranja', 'M3 5h18v14H3z M3 6l9 7 9-7'],
  ['recepcion', 'Pendientes recepción', 'verde', 'M3 5h18v15H3z M8 9v6h8'],
  ['movimiento', 'Pendientes movimiento Bodega', 'azul', 'M3 12h18m-5-5 5 5-5 5'],
  ['resolucion', 'Pendientes resolución', 'naranja', 'M20 12a8 8 0 1 1-8-8 M9 11l3 3 8-8'],
  ['respondidos', 'Respaldos respondidos', 'verde', 'M5 12l4 4L19 6'],
  ['recepcion_parcial', 'Recepción parcial', 'naranja', 'M3 5h18v15H3z M8 12h8'],
  ['calidad', 'DEV pendientes de Calidad', 'naranja', 'M12 3l9 17H3z M12 9v5'],
  ['productos_calidad_pendientes', 'Productos pendientes de Calidad', 'azul', 'M3 5h18v15H3z M8 9h8'],
];
const kpisPorArea = {
  facturacion: ['facturacion', 'respaldo', 'recepcion', 'movimiento', 'resolucion'],
  ventas: ['respaldo', 'respondidos'],
  bodega: ['recepcion', 'recepcion_parcial', 'movimiento'],
  laboratorio: ['calidad', 'productos_calidad_pendientes'],
};
const alcanceAdjunto = { DEV: 'General', ITEM: 'Ítem', RESPALDO: 'Respaldo', RECEPCION: 'Recepción' };
const PAGE_SIZE = 25;
let catalogos;
let contexto;
let vista = '';
let documento = null;
let detalle = null;
let editando = null;
let pestaña = 'resumen';
let cursors = [null];
let nextCursor = null;
const criteriosIniciales = scope === 'laboratorio' ? { estado_calidad: 'PENDIENTES' } : {};
let criterios = criteriosIniciales;
let versionBandeja = 0;
let versionVista = 0;
let accion = null;
let procesandoAccion = false;

function escapar(valor) {
  return String(valor ?? '—').replace(/[&<>"']/g, caracter => ({
    '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;',
  })[caracter]);
}

function etiqueta(codigo) {
  return estados[codigo] ?? codigo ?? '—';
}

function badge(codigo) {
  const color = ['RESUELTA','CERRADA','CERRADO','RECIBIDO','COMPLETA','DERIVADO','VALIDADO','ACTIVA'].includes(codigo) ? 'verde'
    : ['RECHAZADA','ANULADA','RECHAZADO','ANULADO'].includes(codigo) ? 'rojo'
      : ['PENDIENTE_RESPALDO','RECEPCION_PARCIAL','PENDIENTE','PARCIAL'].includes(codigo) ? 'naranja'
        : ['AUTORIZADA','EN_REVISION','REGISTRADO'].includes(codigo) ? 'azul' : 'gris';
  return `<span class="badge badge--${color}">${escapar(etiqueta(codigo))}</span>`;
}

function badgesGestion(accionesActuales) {
  const areasActivas = new Set(accionesActuales.map(accion => accion.area));
  return areasActivas.size
    ? `<div class="dev-areas-activas">${[...areasActivas].map(area => `<span class="badge badge--azul">${escapar(areas[area])}</span>`).join('')}</div>`
    : '<span class="dev-muted">Ninguna</span>';
}

function fecha(valor) {
  if (!valor) return '—';
  const [dia, hora] = valor.split(/[ T]/);
  return dia.split('-').reverse().join('-') + (hora ? ` ${hora.slice(0,5)}` : '');
}

function cantidad(valor) {
  return valor == null ? '—' : formatoCantidad.format(Number(valor));
}

function aviso(id, texto = '') {
  const destino = porId(id);
  destino.textContent = texto;
  destino.hidden = !texto;
}

function acceso(texto, href = '', rotulo = '') {
  for (const id of vistas) porId(id).hidden = true;
  vista = '';
  versionVista++;
  if (dialogo.open) dialogo.close();
  porId('puerta').hidden = false;
  aviso('estado-acceso', texto);
  const enlace = porId('enlace-acceso');
  enlace.hidden = !href;
  enlace.href = href || '#';
  enlace.textContent = rotulo;
  porId('reintentar-acceso').hidden = Boolean(href);
}

function accesoDenegado(status) {
  const retorno = encodeURIComponent(location.pathname + location.search + location.hash);
  if (status === 401) acceso('Debes iniciar sesión para continuar.', `${LOGIN}?returnUrl=${retorno}`, 'Iniciar sesión');
  else acceso('Tu cuenta no tiene acceso a Devoluciones.',
    `${SIN_ACCESO}?${consulta({ modulo: 'Devoluciones', from: location.pathname })}`, 'Ver acceso al módulo');
}

function consulta(datos) {
  const campos = Object.entries(datos).filter(([, valor]) => valor != null && valor !== '');
  return new URLSearchParams(campos).toString();
}

async function api(ruta = '', { method = 'GET', body, binario = false } = {}) {
  const token = localStorage.getItem('token');
  const headers = {};
  if (token) headers.Authorization = `Bearer ${token}`;
  if (body && !(body instanceof FormData)) {
    headers['Content-Type'] = 'application/json';
    body = JSON.stringify(body);
  }
  let respuesta;
  try {
    const separador = ruta.includes('?') ? '&' : '?';
    respuesta = await fetch(BASE + ruta + separador + consulta({ scope }), { method, headers, body, cache: 'no-store' });
  } catch {
    throw new Error('No se pudo conectar con Devoluciones. Reintenta.');
  }
  if (respuesta.ok && binario) return respuesta.blob();
  const resultado = await respuesta.json().catch(() => ({}));
  if (!respuesta.ok || resultado.ok !== true) {
    if (respuesta.status === 401) accesoDenegado(401);
    const dominio = [400,404,409,413,415,422].includes(respuesta.status) ? resultado.error : null;
    const texto = respuesta.status === 403 ? 'No tienes permiso para realizar esta acción.'
      : respuesta.status === 503 && ruta.startsWith('/documentos') ? 'Softland no está disponible. Reintenta la búsqueda más tarde.'
        : dominio || 'No se pudo completar la operación.';
    throw Object.assign(new Error(texto), { status: respuesta.status });
  }
  return resultado;
}

function verVista(id, titulo) {
  vista = id;
  versionVista++;
  porId('puerta').hidden = true;
  for (const panel of vistas) porId(panel).hidden = panel !== id;
  if (titulo) porId(titulo).focus({ preventScroll: true });
  window.scrollTo(0, 0);
  return versionVista;
}

function campos(form) {
  return Object.fromEntries([...new FormData(form)].map(([nombre, valor]) => [nombre, typeof valor === 'string' ? valor.trim() : valor]));
}

function opciones(lista, actual, vacio = 'Seleccionar') {
  const items = lista.map(item => `<option value="${escapar(item.id)}"${String(item.id) === String(actual) ? ' selected' : ''}>${escapar(item.nombre)}</option>`).join('');
  return vacio === null ? items : `<option value="">${escapar(vacio)}</option>${items}`;
}

function datos(celdas, clase = 'dev-form-grid') {
  return `<dl class="${clase}">${celdas.filter(([, valor]) => valor !== null && valor !== undefined && valor !== '').map(([nombre, valor]) =>
    `<div><dt>${escapar(nombre)}</dt><dd class="dev-texto">${escapar(valor)}</dd></div>`).join('')}</dl>`;
}

function tarjeta(titulo, html, clase = '') {
  return `<section class="tabla-card ${clase}"><div class="tabla-header"><h3 class="tabla-titulo">${escapar(titulo)}</h3></div>${html}</section>`;
}

function tabla(titulo, cabeceras, filas, vacio, clase = '') {
  return `<div class="tabla-wrapper" role="region" aria-label="${escapar(titulo)}" tabindex="0">
    <table class="dash-tabla ${clase}"><thead><tr>${cabeceras.map(c => `<th scope="col">${escapar(c)}</th>`).join('')}</tr></thead>
    <tbody>${filas.length ? filas.map(fila => `<tr>${fila.map(c => `<td>${c}</td>`).join('')}</tr>`).join('')
      : `<tr class="tabla-empty"><td colspan="${cabeceras.length}">${escapar(vacio)}</td></tr>`}</tbody></table></div>`;
}

function catalogo(tipo, id) {
  return catalogos[tipo].find(item => String(item.id) === String(id));
}

async function cargarBandeja() {
  const version = ++versionBandeja;
  porId('bandeja').setAttribute('aria-busy', 'true');
  porId('anterior').disabled = porId('siguiente').disabled = true;
  aviso('estado-listado', 'Cargando devoluciones…');
  try {
    const query = consulta({ ...criterios, limite: PAGE_SIZE + 1, ...cursors.at(-1) });
    const { datos: filas, resumen } = await api(`?${query}`);
    if (version !== versionBandeja) return;
    const pagina = filas.slice(0, PAGE_SIZE);
    const ultima = pagina.at(-1);
    nextCursor = filas.length > PAGE_SIZE ? {
      antes_de: ultima.id,
      prioridad_anterior: scope === 'bodega' ? Number(ultima.areas_pendientes.includes('BODEGA')) : null,
    } : null;
    porId('indicadores').innerHTML = indicadores.filter(([clave]) => kpisPorArea[scope].includes(clave))
      .map(([clave, texto, color, trazo]) => `<div class="kpi-card">
      <span class="kpi-icono kpi-icono--${color}" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="${trazo}"/></svg></span>
      <div class="kpi-info"><span class="kpi-label">${texto}</span><strong class="kpi-valor">${cantidad(resumen[clave])}</strong></div></div>`).join('');
    porId('devoluciones').innerHTML = pagina.map(dev => `<tr>
      <td><strong class="fac-codigo">${escapar(dev.numero)}</strong></td><td>${escapar(fecha(dev.fecha))}</td>
      <td>${escapar(etiqueta(dev.tipo_documento_origen))} ${escapar(dev.folio_origen)}</td><td>${escapar(dev.cliente_nombre)}</td>
      <td>${escapar(dev.vendedor_nombre)}</td><td>${badge(dev.estado_comercial)}</td><td>${badge(dev.estado_fisico)}</td>
      <td>${badgesGestion(dev.acciones_actuales)}</td>
      <td><button type="button" class="btn-buscar btn-buscar--ghost" data-dev="${escapar(dev.id)}" aria-label="Abrir ${escapar(dev.numero)}">Ver detalle</button></td></tr>`).join('')
      || '<tr class="tabla-empty"><td colspan="9">No hay devoluciones para estos filtros.</td></tr>';
    porId('resultados').textContent = `Página ${cursors.length} · ${resumen.total} devoluciones`;
    porId('anterior').disabled = cursors.length === 1;
    porId('siguiente').disabled = !nextCursor;
    aviso('estado-listado');
  } catch (error) {
    if (version === versionBandeja) aviso('estado-listado', error.message);
  } finally {
    if (version === versionBandeja) porId('bandeja').setAttribute('aria-busy', 'false');
  }
}

function reiniciarBandeja() {
  cursors = [null];
  cargarBandeja();
}

function volverBandeja() {
  verVista('bandeja', 'titulo-bandeja');
  reiniciarBandeja();
}

function renderDocumento(doc, borrador) {
  const resumen = porId('documento-encontrado');
  resumen.innerHTML = datos([
    ['Documento', `${etiqueta(doc.tipo_documento_origen)} ${doc.folio_origen}`],
    ['Fecha', fecha(doc.fecha_documento_origen)], ['Bodega', doc.bodega_origen], ['Cliente', doc.cliente_nombre],
    ['RUT', doc.rut_cliente], ['CodAux', doc.codaux_cliente], ['Vendedor', doc.vendedor_nombre], ['Código vendedor', doc.codigo_vendedor],
  ]);
  resumen.hidden = false;
  porId('productos').innerHTML = doc.lineas.map(linea => {
    const previa = borrador?.items.find(item => String(item.linea_origen) === String(linea.linea_origen));
    const nombre = escapar(linea.codigo_producto);
    const max = linea.cantidad_disponible === null ? '' : ` max="${escapar(linea.cantidad_disponible)}"`;
    const cantidadPrev = previa?.cantidad_solicitada ?? '';
    const origen = previa?.origen_responsabilidad_id ?? catalogos.responsabilidades.find(x => x.codigo === 'NO_DETERMINADO')?.id;
    const agotada = Number(linea.cantidad_disponible) === 0 && linea.cantidad_disponible !== null && !previa;
    return `<tr data-linea="${escapar(linea.linea_origen)}">
      <td><strong class="fac-codigo">${nombre}</strong></td><td>${escapar(linea.descripcion_producto)}</td>
      <td>${escapar(linea.unidad)}</td><td>${cantidad(linea.cantidad_documento)}</td><td>${cantidad(linea.cantidad_disponible)}</td>
      <td><input type="number" data-cantidad min="0" step="0.0001"${max} value="${escapar(cantidadPrev)}" aria-label="Cantidad a devolver de ${nombre}"${agotada ? ' disabled' : ''}></td>
      <td><select data-motivo aria-label="Motivo de ${nombre}">${opciones(catalogos.motivos, previa?.motivo_id)}</select></td>
      <td><select data-origen aria-label="Responsabilidad de ${nombre}">${opciones(catalogos.responsabilidades, origen, 'Sin atribuir')}</select></td>
      <td><input data-observacion maxlength="4000" value="${escapar(previa?.observaciones ?? '')}" aria-label="Observación de ${nombre}"></td></tr>`;
  }).join('') || '<tr class="tabla-empty"><td colspan="9">El documento no contiene líneas elegibles.</td></tr>';
  formulario.hidden = !doc.lineas.length;
}

function cambiarRespaldo() {
  const si = formulario.elements.respaldo.value === 'si';
  porId('solicitud-respaldo').hidden = !si;
  formulario.elements.motivo_solicitud.required = si;
}

function empezarFormulario(borrador = null) {
  editando = borrador;
  documento = null;
  formulario.reset();
  busqueda.reset();
  cambiarRespaldo();
  porId('documento-encontrado').hidden = true;
  formulario.hidden = true;
  aviso('estado-busqueda');
  aviso('estado-guardado');
  porId('titulo-nueva').textContent = borrador ? `Editar ${borrador.numero}` : 'Nueva devolución';
  for (const control of busqueda.elements) control.disabled = Boolean(borrador);
  if (borrador) {
    busqueda.elements.tipo.value = borrador.tipo_documento_origen;
    busqueda.elements.folio.value = borrador.folio_origen;
    busqueda.elements.bodega.value = borrador.bodega_origen ?? '';
    formulario.elements.observaciones.value = borrador.observaciones ?? '';
  }
  const version = verVista('nueva-devolucion', 'titulo-nueva');
  if (borrador) buscarDocumento(version, borrador);
}

async function buscarDocumento(version, borrador = null) {
  documento = null;
  formulario.hidden = porId('documento-encontrado').hidden = true;
  const previo = campos(busqueda);
  const boton = busqueda.querySelector('button');
  boton.disabled = true;
  aviso('estado-busqueda', 'Consultando documento…');
  try {
    const query = consulta(borrador ? { devolucion_id: borrador.id } : previo);
    const { datos: encontrado } = await api(`/documentos?${query}`);
    if (version !== versionVista) return;
    if (!borrador && consulta(previo) !== consulta(campos(busqueda))) {
      aviso('estado-busqueda', 'Vuelve a buscar con los datos actualizados.');
      return;
    }
    documento = encontrado;
    renderDocumento(encontrado, borrador);
    aviso('estado-busqueda', 'Documento encontrado.');
  } catch (error) {
    if (version === versionVista) aviso('estado-busqueda', error.message);
  } finally {
    if (version === versionVista) boton.disabled = Boolean(borrador);
  }
}

async function guardarFormulario(evento) {
  evento.preventDefault();
  if (!documento || formulario.dataset.ocupado) return;
  const seleccion = [...porId('productos').querySelectorAll('[data-linea]')];
  for (const fila of seleccion) {
    const input = fila.querySelector('[data-cantidad]');
    const motivo = fila.querySelector('[data-motivo]');
    motivo.required = Number(input.value) > 0;
    if (!input.reportValidity() || !motivo.reportValidity()) return;
  }
  const items = seleccion.filter(fila => Number(fila.querySelector('[data-cantidad]').value) > 0).map(fila => ({
    linea_origen: fila.dataset.linea, cantidad_solicitada: Number(fila.querySelector('[data-cantidad]').value),
    motivo_id: fila.querySelector('[data-motivo]').value,
    origen_responsabilidad_id: fila.querySelector('[data-origen]').value || null,
    observaciones: fila.querySelector('[data-observacion]').value.trim(),
  }));
  if (!items.length) {
    aviso('estado-guardado', 'Selecciona al menos un producto e indica su cantidad.');
    return;
  }
  const valores = campos(formulario);
  const continuar = evento.submitter?.value !== 'borrador';
  if (continuar && valores.respaldo === 'si' && !valores.motivo_solicitud) {
    aviso('estado-guardado', 'Indica el motivo de la solicitud de respaldo.');
    formulario.elements.motivo_solicitud.focus();
    return;
  }
  formulario.dataset.ocupado = '1';
  bloqueoFormulario(formulario, true);
  aviso('estado-guardado', 'Guardando devolución…');
  try {
    const body = { items, observaciones: valores.observaciones };
    if (!editando) body.documento = { tipo: documento.tipo_documento_origen, folio: documento.folio_origen, bodega: documento.bodega_origen };
    const { datos: guardada } = await api(editando ? `/${editando.id}` : '', { method: editando ? 'PUT' : 'POST', body });
    let mensaje = `${guardada.numero} guardada como borrador.`;
    if (continuar) {
      const respaldo = valores.respaldo === 'si';
      try {
        await api(`/${guardada.id}/${respaldo ? 'respaldos' : 'revisar'}`, {
          method: 'POST', body: respaldo ? { motivo_solicitud: valores.motivo_solicitud, fecha_limite: valores.fecha_limite } : {},
        });
        mensaje = respaldo ? `${guardada.numero} guardada. Solicitud de respaldo registrada.` : `${guardada.numero} enviada a revisión.`;
      } catch (error) {
        mensaje = `${guardada.numero} se guardó. No se pudo completar el paso siguiente: ${error.message}`;
      }
    }
    if (vista) await abrirDetalle(guardada.id, continuar && valores.respaldo === 'si' ? 'respaldo' : 'resumen', mensaje);
  } catch (error) {
    aviso('estado-guardado', error.message);
  } finally {
    delete formulario.dataset.ocupado;
    bloqueoFormulario(formulario, false);
  }
}

function bloqueoFormulario(form, bloqueado) {
  for (const boton of form.querySelectorAll('button')) boton.disabled = bloqueado;
}

async function abrirDetalle(id, tab = tabInicial, mensaje = '', refrescar = false) {
  const version = refrescar ? ++versionVista : verVista('detalle', 'titulo-detalle');
  if (!refrescar) porId('titulo-detalle').textContent = 'Detalle de devolución';
  detalle = null;
  pestaña = tab;
  porId('detalle-contenido').hidden = true;
  aviso('estado-detalle', 'Cargando expediente…');
  aviso('aviso', mensaje);
  try {
    const rutas = ['', '/recepciones', '/movimientos', '/adjuntos', '/historial'];
    const [principal, recepciones, movimientos, adjuntos, historial] = await Promise.all(rutas.map(ruta => api(`/${id}${ruta}`)));
    if (version !== versionVista) return;
    detalle = { ...principal.datos, recepciones: recepciones.datos, movimientos: movimientos.datos,
      adjuntos: adjuntos.datos, historial: historial.datos };
    porId('titulo-detalle').textContent = detalle.numero;
    renderDetalle();
    porId('detalle-contenido').hidden = false;
    aviso('estado-detalle');
  } catch (error) {
    if (version !== versionVista) return;
    aviso('estado-detalle', error.message);
    const reintentar = document.createElement('button');
    reintentar.className = 'btn-buscar btn-buscar--ghost';
    reintentar.type = 'button';
    reintentar.textContent = 'Reintentar detalle';
    reintentar.addEventListener('click', () => abrirDetalle(id, tab, mensaje, true));
    porId('estado-detalle').append(reintentar);
  }
}

function estadoProceso(proceso, calidad) {
  const { etapas, acciones_actuales: actuales, siguiente_accion: siguiente } = proceso;
  const activas = new Set(actuales.map(accion => accion.codigo));
  const tieneGestionPropia = actuales.some(accion => accion.corresponde_al_usuario);
  const pasos = etapas.map(({codigo, estado}) => {
    const [texto, color] = estadosProceso[estado];
    const esActual = activas.has(codigo);
    let unidades = '';
    if (codigo === 'CONTROL_CALIDAD' && ['PENDIENTE','PARCIAL','COMPLETADA'].includes(estado)) {
      unidades = ` · ${cantidad(calidad.cantidad_documental_controlada)} de ${cantidad(calidad.cantidad_documental_para_calidad)} controladas`;
    }
    return `<li${esActual ? ' data-activa' : ''}>
      <span>${etapasProceso[codigo]}</span>
      <span class="badge badge--${color}">${texto}${unidades}</span>
    </li>`;
  }).join('');
  return `<div class="dev-proceso">
    <div class="dev-proceso-agenda">
      <section class="dev-proceso-ahora" aria-labelledby="proceso-ahora">
        <h3 id="proceso-ahora">${actuales.length > 1 ? 'Acciones disponibles ahora' : 'Acción requerida ahora'}</h3>
        ${actuales.length ? `<ul class="dev-acciones-actuales">${actuales.map(accion =>
          `<li${accion.corresponde_al_usuario ? ' class="dev-accion-propia"' : ''}>
            <strong>${escapar(areas[accion.area])}</strong><p>${escapar(accion.descripcion)}</p>
          </li>`).join('')}</ul><p class="dev-muted">${tieneGestionPropia
            ? 'Tiene una gestión disponible para su área.' : 'No requiere una acción de su área en este momento.'}</p>`
          : '<p>No hay una acción operativa pendiente.</p>'}
        ${proceso.impedimento_cierre ? `<p class="dev-muted">${escapar(proceso.impedimento_cierre)}</p>` : ''}
      </section>
      ${siguiente ? `<section class="dev-proceso-despues" aria-labelledby="proceso-despues">
        <h3 id="proceso-despues">Próximo paso</h3><p>${escapar(siguiente.descripcion)}</p>
      </section>` : ''}
    </div>
    <section class="dev-proceso-etapas" aria-labelledby="proceso-etapas">
      <h3 id="proceso-etapas">Estado del proceso</h3><ol>${pasos}</ol>
    </section>
  </div>`;
}

function botonAccion(clave, id = '') {
  return `<button class="btn-buscar btn-buscar--ghost" type="button" data-accion="${clave}" data-entidad="${escapar(id)}">${acciones[clave]}</button>`;
}

function renderDetalle() {
  porId('flujos').innerHTML = `<div class="dev-expediente-estados">
    <span><strong>Ejecutivo</strong> ${escapar(detalle.ejecutivo_nombre ?? 'Sin asignar')}</span>
    <span>Estado comercial ${badge(detalle.estado_comercial)}</span>
    <span>Estado físico ${badge(detalle.estado_fisico)}</span>
    </div>${estadoProceso(detalle.proceso, detalle.calidad)}`;
  porId('acciones-detalle').innerHTML = detalle.acciones_permitidas.filter(clave => acciones[clave]).map(clave => botonAccion(clave)).join('');
  porId('acciones-detalle').hidden = !porId('acciones-detalle').childElementCount;
  seleccionarPestaña(pestaña);
}

function seleccionarPestaña(clave, focus = false) {
  pestaña = clave;
  for (const tab of porId('tabs-detalle').querySelectorAll('[role="tab"]')) {
    const activa = tab.dataset.tab === clave;
    tab.setAttribute('aria-selected', activa);
    tab.tabIndex = activa ? 0 : -1;
    tab.classList.toggle('fac-submenu-btn--active', activa);
    if (activa && focus) tab.focus();
  }
  porId('panel-detalle').setAttribute('aria-labelledby', `tab-${clave}`);
  porId('panel-detalle').innerHTML = paneles[clave]();
}

function etiquetaItem(id) {
  const item = detalle.items.find(i => String(i.id) === String(id));
  return item ? `${item.codigo_producto} · ${item.descripcion_producto}` : 'Producto del expediente';
}

function resumenPanel() {
  return tarjeta('Resumen de la devolución', `<div class="dev-body">${datos([
    ['Documento de origen', `${etiqueta(detalle.tipo_documento_origen)} ${detalle.folio_origen}`],
    ['Fecha del documento', fecha(detalle.fecha_documento_origen)], ['Bodega de origen', detalle.bodega_origen],
    ['Cliente', detalle.cliente_nombre], ['RUT', detalle.rut_cliente], ['CodAux', detalle.codaux_cliente],
    ['Vendedor', detalle.vendedor_nombre], ['Código vendedor', detalle.codigo_vendedor],
    ['Creado por', detalle.creado_por_nombre], ['Ejecutivo', detalle.ejecutivo_nombre],
    ['Fecha de creación', fecha(detalle.creado_en)], ['Última actualización', fecha(detalle.actualizado_en)],
    ['Autorización', detalle.autorizado_en && `${fecha(detalle.autorizado_en)} · ${detalle.autorizado_por_nombre ?? '—'}`],
    ['Rechazo', detalle.rechazado_en && `${fecha(detalle.rechazado_en)} · ${detalle.rechazado_por_nombre ?? '—'}`],
    ['Motivo de rechazo', detalle.motivo_rechazo],
    ['Cierre', detalle.cerrado_en && `${fecha(detalle.cerrado_en)} · ${detalle.cerrado_por_nombre ?? '—'}`],
    ['Observaciones', detalle.observaciones],
  ])}</div>`);
}

function destinosItem(item) {
  const destinos = detalle.movimientos.filter(m => m.estado === 'REGISTRADO'
    && m.items.some(linea => String(linea.devolucion_item_id) === String(item.id)))
    .map(m => catalogo('destinos', m.destino_fisico_id)?.nombre).filter(Boolean);
  return [...new Set(destinos)].join(' / ') || catalogo('destinos', item.destino_fisico_id)?.nombre;
}

function productosPanel() {
  return tarjeta('Productos del DEV', tabla('Productos del DEV',
    ['Producto','Solicitado','Recibido documental','Efectiva medida','Movido físico','Resuelto comercial','Motivo','Responsabilidad','Destino','Calidad'],
    detalle.items.map(i => [
      escapar(etiquetaItem(i.id)), cantidad(i.cantidad_solicitada),
      `${cantidad(i.cantidad_recibida)} / ${cantidad(i.cantidad_solicitada)}`,
      Number(i.calidad.cantidad_documental_controlada) ? medida(i.calidad.cantidad_efectiva, i.unidad)
        : Number(i.calidad.cantidad_documental_pendiente) ? 'Por determinar' : '—',
      cantidad(i.cantidad_movida),
      `${cantidad(i.cantidad_resuelta)} / ${cantidad(i.cantidad_solicitada)}`,
      escapar(catalogo('motivos', i.motivo_id)?.nombre), escapar(catalogo('responsabilidades', i.origen_responsabilidad_id)?.nombre),
      escapar(destinosItem(i)), rotuloCalidad(i.calidad.estado),
    ]), 'No hay productos registrados.', 'dev-detail-table'));
}

function listaVacia(texto) {
  return `<div class="tabla-card dev-body"><p class="dev-muted">${escapar(texto)}</p></div>`;
}

function enlaceAdjunto(adjunto) {
  return `<button type="button" class="btn-buscar btn-buscar--ghost" data-descargar="${escapar(adjunto.id)}">Descargar</button>`;
}

function respaldoPanel() {
  return detalle.respaldos.map(r => {
    const evidencia = detalle.adjuntos.filter(a => String(a.respaldo_id) === String(r.id));
    const controles = r.acciones_permitidas.map(clave => botonAccion(({ rechazar:'rechazar_respaldo', adjuntar:'adjuntar_respaldo' })[clave] ?? clave, r.id)).join('');
    const adjuntos = evidencia.map(a => `<li><span class="dev-texto">${escapar(a.nombre_original)}</span> ${enlaceAdjunto(a)}</li>`).join('');
    return tarjeta('Solicitud de respaldo', `<div class="dev-body dev-stack">${badge(r.estado)}${datos([
      ['Vendedor', detalle.vendedor_nombre ?? r.codigo_vendedor], ['Solicitante', r.solicitante_nombre],
      ['Fecha solicitud', fecha(r.solicitado_en)], ['Fecha límite', r.fecha_limite && fecha(r.fecha_limite)],
      ['Motivo', r.motivo_solicitud], ['Respondedor', r.respondedor_nombre],
      ['Fecha respuesta', r.respondido_en && fecha(r.respondido_en)], ['Respuesta', r.respuesta], ['Observaciones', r.observaciones],
    ])}${adjuntos ? `<ul class="dev-evidencia">${adjuntos}</ul>` : ''}
    ${controles ? `<div class="dev-actions">${controles}</div>` : ''}</div>`);
  }).join('') || listaVacia('Este expediente aún no tiene solicitudes de respaldo.');
}

function tablaRegistro(registro, tipo) {
  const recepcion = tipo === 'recepciones';
  const lote = recepcion || tipo === 'movimientos';
  return registro.items.length ? tabla('Productos y cantidades',
    ['Producto', recepcion ? 'Cantidad documental' : 'Cantidad', ...(lote ? ['Lote','Observaciones'] : []),
      ...(recepcion ? ['Requiere medición'] : [])],
    registro.items.map(i => [escapar(etiquetaItem(i.devolucion_item_id)), cantidad(i.cantidad),
      ...(lote ? [escapar(i.lote), escapar(i.observaciones)] : []),
      ...(recepcion ? [Number(i.requiere_control_calidad) ? 'Sí' : '—'] : [])]), '') : '';
}

function registroPanel(tipo) {
  return detalle[tipo].map(r => {
    const esRecepcion = tipo === 'recepciones';
    const esMovimiento = tipo === 'movimientos';
    const destino = catalogo('destinos', r.destino_fisico_id)?.nombre;
    const nombreResolucion = catalogo('resoluciones', r.resolucion_tipo_id)?.nombre ?? 'Resolución';
    const titulo = esRecepcion ? `Recepción ${r.secuencia}` : esMovimiento ? `Movimiento ${r.secuencia} · ${destino ?? 'Destino registrado'}`
      : `${nombreResolucion}${r.documento_folio ? ` ${r.documento_folio}` : ''}`;
    const camposRegistro = esRecepcion ? [
      ['Fecha', fecha(r.fecha_recepcion)], ['Usuario', r.usuario_nombre], ['Persona que entrega', r.persona_entrega],
      ['Relación', relaciones[r.relacion_entrega] ?? r.relacion_entrega], ['Observaciones', r.observaciones],
    ] : [
      ['Usuario', r.usuario_nombre], ['Registrado', fecha(r.registrado_en ?? r.creado_en)],
      ['Destino', destino], ['Bodega destino', r.bodega_destino],
      ['Documento', r.documento_tipo && `${etiqueta(r.documento_tipo)} ${r.documento_folio ?? ''}`],
      ['Fecha documento', r.fecha_documento && fecha(r.fecha_documento)], ['Fuente', etiqueta(r.fuente_documento)],
      ['Alcance', r.alcance && etiqueta(r.alcance)], ['Estado final de la guía', r.estado_guia_final],
      ['Observaciones', r.observacion ?? r.observaciones],
    ];
    return tarjeta(titulo, `<div class="dev-body dev-stack">${badge(r.estado)}${datos(camposRegistro)}</div>${tablaRegistro(r, tipo)}`);
  }).join('') || listaVacia(`No hay ${pestañas[tipo].toLowerCase()} registradas.`);
}

function rotuloCalidad(estado) {
  return estadosProceso[estadosCalidad[estado]][0];
}

function medida(valor, unidad) {
  return unidad ? `${cantidad(valor)} ${escapar(unidad)}` : cantidad(valor);
}

function calidadPanel() {
  const items = detalle.items.filter(i => Number(i.calidad.cantidad_documental_para_calidad) > 0);
  const { evaluaciones, historico, puede_ver_dictamenes: puedeVerDictamenes } = detalle.calidad;
  if (!items.length && !historico) return listaVacia('Control de Calidad no requerido.');
  const saldos = tarjeta('Control de Calidad', `${historico ? '<p class="dev-body dev-muted">Este expediente conserva el historial del flujo anterior de PNC.</p>' : ''}
    ${items.length ? tabla('Productos que requieren medición', ['Producto','Documental para Calidad','Controlado','Pendiente','Cantidad física medida','Estado de Calidad'],
      items.map(i => [escapar(etiquetaItem(i.id)), medida(i.calidad.cantidad_documental_para_calidad, i.unidad),
        medida(i.calidad.cantidad_documental_controlada, i.unidad), medida(i.calidad.cantidad_documental_pendiente, i.unidad),
        Number(i.calidad.cantidad_documental_controlada) ? medida(i.calidad.cantidad_efectiva, i.unidad) : 'Por determinar',
        rotuloCalidad(i.calidad.estado)]), '') : ''}`);
  if (!puedeVerDictamenes) return saldos;
  return saldos + tarjeta('Evaluaciones de Calidad', tabla('Evaluaciones de Calidad',
    ['Fecha de evaluación','Usuario','Producto','Documental controlado','Cantidad efectiva','Resultado','Dictamen'],
      evaluaciones.map(e => {
        const unidad = detalle.items.find(i => String(i.id) === String(e.devolucion_item_id))?.unidad;
        return [escapar(fecha(e.fecha_evaluacion)), escapar(e.usuario_nombre), escapar(etiquetaItem(e.devolucion_item_id)),
          medida(e.cantidad_documental_controlada, unidad),
          e.recepcion_item_id == null ? '—' : medida(e.cantidad_efectiva, unidad),
          escapar(contexto.resultados_calidad[e.resultado]), `<span class="dev-texto">${escapar(e.dictamen)}</span>`];
      }),
      'Todavía no hay evaluaciones registradas.'));
}

function adjuntosPanel() {
  const permitido = seleccionRolAdjunto().length > 0;
  return tarjeta('Adjuntos', `${permitido ? `<div class="dev-body dev-actions">${botonAccion('adjuntar')}</div>` : ''}
    ${tabla('Adjuntos', ['Archivo','Contexto','Usuario','Fecha','Tamaño','Acción'],
      detalle.adjuntos.map(a => [escapar(a.nombre_original), escapar(alcanceAdjunto[a.contexto] ?? a.contexto),
        escapar(a.usuario_nombre), escapar(fecha(a.creado_en)), `${cantidad(Math.round(a.tamano_bytes / 1024 * 10) / 10)} KB`, enlaceAdjunto(a)]),
      'Todavía no hay adjuntos.')}`);
}

function historialPanel() {
  const lista = detalle.historial.map(e => {
    const cambios = [['Comercial', e.estado_comercial_anterior, e.estado_comercial_nuevo], ['Físico', e.estado_fisico_anterior, e.estado_fisico_nuevo]]
      .filter(([, antes, después]) => antes !== después && después)
      .map(([campo, antes, después]) => `${campo}: ${antes ? etiqueta(antes) + ' → ' : ''}${etiqueta(después)}`);
    const registro = (typeof e.detalle_json === 'string' ? JSON.parse(e.detalle_json) : e.detalle_json) ?? {};
    if (registro.cantidad_documental_controlada != null) {
      cambios.push(`Documental controlado: ${cantidad(registro.cantidad_documental_controlada)} · Efectiva: ${cantidad(registro.cantidad_efectiva)} · ${contexto.resultados_calidad[registro.resultado]}`);
    }
    if (e.accion === 'MEDICION_REQUERIDA' && registro.cantidad_documental != null) {
      cambios.push(`Cantidad documental: ${cantidad(registro.cantidad_documental)}`);
    }
    if (e.accion.startsWith('DERIVADO_') && registro.items) {
      for (const i of registro.items) cambios.push(`${etiquetaItem(i.devolucion_item_id)} · ${cantidad(i.cantidad)}`);
    }
    return `<li><time datetime="${escapar(e.creado_en)}">${escapar(fecha(e.creado_en))}</time><strong>${escapar(areas[e.area] ?? e.area)}</strong>
      <div><strong>${escapar(eventos[e.accion] ?? e.accion)}</strong><p class="dev-muted">${escapar(e.usuario_nombre)}</p>
      ${cambios.map(c => `<p>${escapar(c)}</p>`).join('')}${e.comentario ? `<p class="dev-texto">${escapar(e.comentario)}</p>` : ''}</div></li>`;
  }).join('');
  return tarjeta('Historial', lista ? `<ol class="dev-body dev-timeline">${lista}</ol>` : '<p class="dev-body">No hay eventos registrados.</p>');
}

const paneles = {
  resumen: resumenPanel, productos: productosPanel, respaldo: respaldoPanel, recepciones: () => registroPanel('recepciones'),
  movimientos: () => registroPanel('movimientos'), resoluciones: () => registroPanel('resoluciones'),
  calidad: calidadPanel, adjuntos: adjuntosPanel, historial: historialPanel,
};

const upload = '<label>Archivo <input type="file" name="archivo" accept="application/pdf,image/png,image/jpeg,image/webp"></label><p class="dev-muted">PDF, PNG, JPG o WEBP.</p>';
const textarea = (rotulo, name, requerido = false) =>
  `<label>${rotulo}<textarea name="${name}" rows="3" maxlength="4000"${requerido ? ' required' : ''}></textarea></label>`;
const adjuntoId = { ITEM: 'devolucion_item_id', RESPALDO: 'respaldo_id', RECEPCION: 'recepcion_id' };

function seleccionRolAdjunto() {
  const disponibles = [];
  if (detalle.acciones_permitidas.includes('adjuntar_dev')) {
    disponibles.push('DEV');
    if (detalle.items.length) disponibles.push('ITEM');
  }
  if (detalle.respaldos.some(r => r.acciones_permitidas.includes('adjuntar'))) disponibles.push('RESPALDO');
  if (detalle.recepciones.length && detalle.acciones_permitidas.includes('adjuntar_recepcion')) disponibles.push('RECEPCION');
  return disponibles.map(id => ({ id, nombre: alcanceAdjunto[id] }));
}

function actualizarCamposAdjunto() {
  const contexto = formAccion.elements.contexto.value;
  const seccion = porId('asociacion-adjunto');
  const modelos = {
    ITEM: detalle.items.map(i => ({ id: i.id, nombre: etiquetaItem(i.id) })),
    RESPALDO: detalle.respaldos.filter(r => r.acciones_permitidas.includes('adjuntar'))
      .map(r => ({ id: r.id, nombre: `Solicitud del ${fecha(r.solicitado_en)} · ${etiqueta(r.estado)}` })),
    RECEPCION: detalle.recepciones.map(r => ({ id: r.id, nombre: `Recepción ${r.secuencia} · ${fecha(r.fecha_recepcion)}` })),
  };
  seccion.innerHTML = modelos[contexto] ? `<label>${alcanceAdjunto[contexto]}<select name="asociacion" required>${opciones(modelos[contexto])}</select></label>` : '';
}

function tablaCantidades(tipo) {
  const configuracion = {
    recepcion: ['Recibir ahora', 'pendiente_recepcion', 'Solicitado', 'Recibido documental', 'cantidad_solicitada', 'cantidad_recibida', 'Pendiente'],
    movimiento: ['Mover ahora', 'disponible_movimiento', 'Recibido documental', 'Ya movido', 'cantidad_recibida', 'cantidad_movida', 'Disponible físico'],
    resolucion: ['Resolver ahora', 'disponible_resolucion', 'Recibido documental', 'Ya resuelto', 'cantidad_recibida', 'cantidad_resuelta', 'Disponible comercial'],
  };
  const [rotulo, max, col1, col2, campo1, campo2, colMax] = configuracion[tipo];
  const usaLote = tipo !== 'resolucion';
  return tabla(rotulo, ['Producto',col1,...(tipo === 'movimiento' ? ['Determinado por Calidad'] : []),col2,colMax,rotulo,
    ...(usaLote ? ['Lote (opcional)'] : []), ...(tipo === 'recepcion' ? ['Requiere Control de Calidad / medición'] : [])], detalle.items.map(i => {
    const nombre = etiquetaItem(i.id);
    const disabled = Number(i[max]) <= 0 ? ' disabled' : '';
    const medicion = Number(i.calidad.cantidad_documental_controlada) ? cantidad(i.calidad.cantidad_efectiva)
      : Number(i.calidad.cantidad_documental_pendiente) ? 'Por determinar' : '—';
    return [escapar(nombre), cantidad(i[campo1]), ...(tipo === 'movimiento' ? [medicion] : []), cantidad(i[campo2]), cantidad(i[max]),
      `<input type="number" min="0" step="0.0001" max="${escapar(i[max])}" data-item="${escapar(i.id)}" aria-label="${rotulo}: ${escapar(nombre)}"${disabled}>`,
      ...(usaLote ? [`<input data-lote maxlength="80" aria-label="Lote de ${escapar(nombre)}"${disabled}>`] : []),
      ...(tipo === 'recepcion' ? [`<input type="checkbox" data-medicion aria-label="Requiere Control de Calidad / medición: ${escapar(nombre)}"${disabled}>`] : [])];
  }), 'No hay productos elegibles.', 'dev-quantity-table');
}

function mostrarCampo(control, visible, requerido = false) {
  control.closest('label').hidden = !visible;
  control.disabled = !visible;
  control.required = visible && requerido;
}

function actualizarMovimiento() {
  const campos = formAccion.elements;
  const destino = catalogo('destinos', campos.destino_fisico_id.value)?.codigo;
  const guia = ['BOD102','PNC'].includes(destino);
  if (destino === 'BOD102') campos.bodega_destino.value = '102';
  else if (campos.bodega_destino.readOnly) campos.bodega_destino.value = '';
  if (destino === 'PNC') campos.bodega_destino.value = 'PNC';
  if (!guia && campos.bodega_destino.value === 'PNC') campos.bodega_destino.value = '';
  campos.bodega_destino.readOnly = destino === 'BOD102';
  campos.bodega_destino.required = destino === 'PNC';
  campos.documento_folio.required = guia;
  porId('rotulo-guia').textContent = guia ? 'Folio de Guía de Entrada Softland' : 'Folio del documento (opcional)';
  porId('rotulo-fecha-documento').textContent = guia ? 'Fecha de la Guía de Entrada (opcional)' : 'Fecha del documento (opcional)';
  if (!guia) campos.fuente_documento.value = 'MANUAL';
  campos.fuente_documento.disabled = !guia;
  aviso('aviso-pnc', destino === 'PNC' ? 'Registra en PNC la cantidad física disponible.' : '');
}

function actualizarResolucion() {
  const campos = formAccion.elements;
  const tipo = catalogo('resoluciones', campos.resolucion_tipo_id.value);
  const anular = tipo?.codigo === 'ANULAR_GUIA';
  const sinDocumento = anular || tipo?.codigo === 'SIN_MODIFICACION';
  const puedeVerificar = ['NOTA_CREDITO','REENVIO'].includes(tipo?.codigo);
  const items = porId('cantidades-resolucion');
  items.hidden = !tipo || anular;
  for (const input of items.querySelectorAll('[data-item]')) input.disabled = items.hidden || Number(input.max) <= 0;
  aviso('aviso-anular-guia', anular
    ? `Esta resolución registra en TEXPRO la anulación completa de la Guía ${detalle.folio_origen}. La anulación en Softland se gestiona por separado.` : '');
  mostrarCampo(campos.estado_guia_final, anular, true);
  mostrarCampo(campos.resolucion_documento_tipo, tipo?.codigo === 'OTRA');
  mostrarCampo(campos.resolucion_documento_folio, Boolean(tipo) && !sinDocumento, Boolean(Number(tipo?.requiere_documento)));
  mostrarCampo(campos.resolucion_fuente, puedeVerificar);
  mostrarCampo(campos.bodega_documento, puedeVerificar && campos.resolucion_fuente.value === 'SOFTLAND');
  campos.resolucion_observacion.required = tipo?.codigo === 'OTRA';
}

function actualizarCalidad() {
  const campos = formAccion.elements;
  const partida = detalle.calidad.partidas.find(p => String(p.id) === campos.recepcion_item_id.value);
  const item = detalle.items.find(i => String(i.id) === String(partida.devolucion_item_id));
  for (const clave of ['para_calidad','controlada','pendiente']) {
    porId(`calidad-${clave}`).value = [cantidad(partida[`cantidad_documental_${clave}`]), item.unidad].filter(Boolean).join(' ');
  }
  campos.cantidad_documental_controlada.max = partida.cantidad_documental_pendiente;
  campos.cantidad_documental_controlada.value = partida.cantidad_documental_pendiente;
  campos.cantidad_efectiva.value = '';
}

function fuente(name) {
  return `<label>Fuente del documento<select name="${name}"><option value="MANUAL">Registro manual</option><option value="SOFTLAND">Verificar en Softland</option></select></label>`;
}

function camposPara(clave, respaldoId) {
  const confirmaciones = {
    revisar: 'Enviar el borrador a revisión de Facturación.',
    autorizar: 'Confirmar la autorización comercial de la devolución.',
    validar: 'Confirmar que el respaldo recibido es válido.',
    cancelar: 'Cancelar esta solicitud de respaldo.',
  };
  if (confirmaciones[clave]) return `<p>${confirmaciones[clave]}</p>`;
  switch (clave) {
    case 'solicitar_respaldo':
      return textarea('Motivo de la solicitud', 'motivo_solicitud', true) + '<label>Fecha límite (opcional)<input type="date" name="fecha_limite"></label>';
    case 'responder':
      return textarea('Respuesta', 'respuesta', true) + textarea('Observación (opcional)', 'observaciones') + upload;
    case 'rechazar_respaldo':
      return textarea('Observación del rechazo', 'observaciones', true);
    case 'anular':
      return '<p>Cancela el expediente de devolución dentro de TEXPRO.</p>' + textarea('Motivo', 'motivo', true);
    case 'rechazar':
      return textarea('Motivo', 'motivo', true);
    case 'asignar_ejecutivo':
      return `<label>Ejecutivo de Facturación<select name="ejecutivo_usuario_id" required>${opciones(contexto.ejecutivos, detalle.ejecutivo_usuario_id)}</select></label>`;
    case 'registrar_calidad': {
      const partidas = detalle.calidad.partidas.filter(p => Number(p.cantidad_documental_pendiente) > 0)
        .map(p => ({id:p.id, nombre:`${etiquetaItem(p.devolucion_item_id)} · Recepción ${p.recepcion}${p.lote ? ' · Lote ' + p.lote : ''}`}));
      const resultados = Object.entries(contexto.resultados_calidad).map(([id, nombre]) => ({id, nombre}));
      return `<label>Producto y partida<select name="recepcion_item_id" required>${opciones(partidas, partidas[0].id, null)}</select></label>
        <div class="dev-form-grid">
          <label>Recibido documental en la partida<input id="calidad-para_calidad" readonly></label>
          <label>Documental ya controlado<input id="calidad-controlada" readonly></label>
          <label>Documental pendiente<input id="calidad-pendiente" readonly></label>
          <label>Controlar ahora<input name="cantidad_documental_controlada" type="number" min="0.0001" step="0.0001" required></label>
          <label>Cantidad física efectiva<input name="cantidad_efectiva" type="number" min="0" step="0.0001" required></label>
          <label>Resultado<select name="resultado" required>${opciones(resultados)}</select></label>
          <label>Fecha de evaluación<input name="fecha_evaluacion" type="date" value="${fechaLocal.format(new Date())}" required></label>
        </div>${textarea('Dictamen', 'dictamen', true)}`;
    }
    case 'registrar_recepcion':
      return `<div class="dev-form-grid">
        <label>Fecha de registro<input type="date" value="${fechaLocal.format(new Date())}" readonly></label>
        <label>Persona que entrega<input name="persona_entrega" maxlength="150"></label>
        <label>Relación<select name="relacion_entrega">${opciones(Object.entries(relaciones).map(([id, nombre]) => ({ id, nombre })))}</select></label>
        </div>${textarea('Observaciones', 'observaciones')}
        <p class="dev-muted">Marque la partida si Laboratorio debe determinar la cantidad física efectiva antes del movimiento.</p>${tablaCantidades('recepcion')}`;
    case 'registrar_movimiento':
      return `<div class="dev-form-grid">
        <label>Destino<select name="destino_fisico_id" required>${opciones(catalogos.destinos)}</select></label>
        <label>Bodega destino<input name="bodega_destino" maxlength="30"></label>
        <label><span id="rotulo-guia"></span><input name="documento_folio" maxlength="50"></label>
        <label><span id="rotulo-fecha-documento"></span><input type="date" name="fecha_documento"></label>
        ${fuente('fuente_documento')}</div>
        <p class="dev-notice" id="aviso-pnc" role="status" hidden></p>
        ${textarea('Observaciones', 'observaciones')}${tablaCantidades('movimiento')}`;
    case 'registrar_resolucion': {
      const aplica = detalle.tipo_documento_origen === 'FACTURA' ? 'aplica_factura' : 'aplica_guia';
      const tipos = catalogos.resoluciones.filter(r => Number(r[aplica])
        && (r.codigo !== 'ANULAR_GUIA' || detalle.puede_anular_guia));
      return `<div class="dev-form-grid">
        <label>Tipo de resolución<select name="resolucion_tipo_id" required>${opciones(tipos)}</select></label>
        <label>Estado final de la guía<input name="estado_guia_final" maxlength="40"></label>
        <label>Tipo de documento (opcional)<input name="resolucion_documento_tipo" maxlength="30"></label>
        <label>Folio del documento<input name="resolucion_documento_folio" maxlength="50"></label>
        ${fuente('resolucion_fuente')}
        <label>Bodega del documento (opcional)<input name="bodega_documento" maxlength="30"></label></div>
        <p class="dev-notice" id="aviso-anular-guia" role="status" hidden></p>
        ${textarea('Observación', 'resolucion_observacion')}
        <div id="cantidades-resolucion" hidden>${tablaCantidades('resolucion')}</div>`;
    }
    case 'cerrar':
      return `<p>Confirmar el cierre del expediente ${escapar(detalle.numero)}.</p>${datos([
        ['Estado comercial', etiqueta(detalle.estado_comercial)], ['Estado físico', etiqueta(detalle.estado_fisico)],
        ['Control de Calidad', detalle.calidad.estado === 'NO_REQUERIDO' ? 'No requerido'
          : `${rotuloCalidad(detalle.calidad.estado)} · ${cantidad(detalle.calidad.cantidad_documental_controlada)} de ${cantidad(detalle.calidad.cantidad_documental_para_calidad)} controladas`],
        ['Productos', detalle.items.length], ['Recepciones', detalle.recepciones.length],
        ['Movimientos', detalle.movimientos.length], ['Resoluciones', detalle.resoluciones.length],
      ], 'dev-form-grid dev-two')}`;
    case 'adjuntar_respaldo':
      return `<p>Agregar evidencia a la solicitud del ${escapar(fecha(detalle.respaldos.find(r => String(r.id) === respaldoId)?.solicitado_en))}.</p>${upload}`;
    case 'adjuntar':
      return `<label>Contexto<select name="contexto" required>${opciones(seleccionRolAdjunto())}</select></label><div id="asociacion-adjunto"></div>${upload}`;
    default:
      return '';
  }
}

function iniciarAccion(clave, entidad, origen) {
  if (clave === 'editar_borrador') {
    empezarFormulario(detalle);
    return;
  }
  accion = { clave, entidad, origen };
  porId('titulo-modal').textContent = acciones[clave];
  porId('campos-modal').innerHTML = camposPara(clave, entidad);
  const archivo = formAccion.elements.archivo;
  if (archivo) archivo.required = clave !== 'responder';
  if (clave === 'registrar_movimiento') actualizarMovimiento();
  if (clave === 'registrar_resolucion') actualizarResolucion();
  if (clave === 'registrar_calidad') actualizarCalidad();
  if (clave === 'adjuntar') actualizarCamposAdjunto();
  aviso('estado-accion');
  dialogo.showModal();
}

function itemsAccion() {
  return [...formAccion.querySelectorAll('[data-item]')].filter(input => !input.disabled && Number(input.value) > 0).map(input => {
    const fila = input.closest('tr');
    const lote = fila.querySelector('[data-lote]')?.value.trim();
    const medicion = fila.querySelector('[data-medicion]');
    return { devolucion_item_id: input.dataset.item, cantidad: Number(input.value), ...(lote ? { lote } : {}),
      ...(medicion ? { requiere_control_calidad: medicion.checked } : {}) };
  });
}

function rutaAccion(clave, entidad) {
  const ruta = {
    solicitar_respaldo: 'respaldos', asignar_ejecutivo: 'asignar', registrar_recepcion: 'recepciones',
    registrar_movimiento: 'movimientos', registrar_resolucion: 'resolucion', registrar_calidad: 'calidad', adjuntar: 'adjuntos', adjuntar_respaldo: 'adjuntos',
  }[clave] ?? clave;
  if (['responder','validar','rechazar_respaldo','cancelar'].includes(clave)) {
    return `/${detalle.id}/respaldos/${entidad}/${clave === 'rechazar_respaldo' ? 'rechazar' : clave}`;
  }
  return `/${detalle.id}/${ruta}`;
}

function formAdjunto(archivo, contexto, asociacion = '') {
  const datos = new FormData();
  datos.append('archivo', archivo);
  datos.append('contexto', contexto);
  if (adjuntoId[contexto]) datos.append(adjuntoId[contexto], asociacion);
  return datos;
}

async function enviarAccion(evento) {
  evento.preventDefault();
  if (!accion || procesandoAccion) return;
  const { clave, entidad } = accion;
  const valores = campos(formAccion);
  const { archivo, asociacion, contexto: alcance, ...body } = valores;
  for (const key of Object.keys(body)) if (body[key] === '') delete body[key];
  if (clave === 'registrar_recepcion' || clave === 'registrar_movimiento' || (clave === 'registrar_resolucion' && !body.estado_guia_final)) {
    body.items = itemsAccion();
    if (!body.items.length) {
      aviso('estado-accion', 'Indica una cantidad mayor que cero al menos para un producto.');
      return;
    }
  }
  if (clave === 'registrar_resolucion') body.alcance = body.estado_guia_final ? 'DOCUMENTO_COMPLETO' : 'ITEMS';
  const id = detalle.id;
  const ruta = rutaAccion(clave, entidad);
  const tab = {
    solicitar_respaldo:'respaldo', responder:'respaldo', cancelar:'respaldo', validar:'respaldo', rechazar_respaldo:'respaldo',
    registrar_recepcion:'recepciones', registrar_movimiento:'movimientos', registrar_resolucion:'resoluciones', registrar_calidad:'calidad',
    adjuntar:'adjuntos', adjuntar_respaldo:'respaldo',
  }[clave] ?? pestaña;
  let evidenciaSubida = false;
  procesandoAccion = true;
  bloqueoFormulario(formAccion, true);
  aviso('estado-accion', 'Guardando cambios…');
  try {
    if (clave === 'responder' && archivo?.size) {
      await api(`/${id}/adjuntos`, { method: 'POST', body: formAdjunto(archivo, 'RESPALDO', entidad) });
      evidenciaSubida = true;
      formAccion.elements.archivo.value = '';
    }
    const adjunto = clave === 'adjuntar' ? formAdjunto(archivo, alcance, asociacion)
      : clave === 'adjuntar_respaldo' ? formAdjunto(archivo, 'RESPALDO', entidad) : null;
    await api(ruta, { method: 'POST', body: adjunto ?? body });
    dialogo.close();
    if (vista === 'detalle') {
      await abrirDetalle(id, tab, 'Operación registrada.', true);
      if (!porId('detalle-contenido').hidden) porId(`tab-${tab}`).focus();
    }
  } catch (error) {
    const prefijo = evidenciaSubida ? 'La evidencia se guardó. ' : '';
    aviso('estado-accion', prefijo + error.message);
    if (evidenciaSubida && vista === 'detalle') await abrirDetalle(id, 'respaldo', prefijo.trim(), true);
  } finally {
    procesandoAccion = false;
    bloqueoFormulario(formAccion, false);
  }
}

async function descargar(boton) {
  const adjunto = detalle.adjuntos.find(a => String(a.id) === boton.dataset.descargar);
  if (!adjunto) return;
  boton.disabled = true;
  try {
    const archivo = await api(`/${detalle.id}/adjuntos/${adjunto.id}`, { binario: true });
    const url = URL.createObjectURL(archivo);
    const enlace = document.createElement('a');
    enlace.href = url;
    enlace.download = adjunto.nombre_original;
    enlace.click();
    setTimeout(() => URL.revokeObjectURL(url), 1000);
  } catch (error) {
    aviso('aviso', error.message);
  } finally {
    boton.disabled = false;
  }
}

async function iniciar() {
  porId('reintentar-acceso').hidden = true;
  aviso('estado-acceso', 'Validando sesión…');
  try {
    const { datos } = await api('/contexto');
    contexto = datos;
    catalogos = contexto.catalogos;
    porId('nueva').hidden = !contexto.puede_crear;
    verVista('bandeja');
    await cargarBandeja();
  } catch (error) {
    if ([401,403].includes(error.status)) accesoDenegado(error.status);
    else acceso(error.message);
  }
}

document.querySelector('.header-title').textContent = areaEntrada;
document.querySelector('.dev-breadcrumb').textContent = `${areaEntrada.toLocaleUpperCase('es-CL')} · DEVOLUCIONES`;
if (scope === 'laboratorio') {
  porId('filtro-calidad').hidden = false;
  filtros.elements.estado_calidad.disabled = false;
}
for (const [nombre, mapa] of [['estado_comercial', comerciales], ['estado_fisico', fisicos]]) {
  filtros.elements[nombre].innerHTML = opciones(Object.entries(mapa).map(([id,nombre]) => ({ id,nombre })), '', 'Todos');
}
porId('tabs-detalle').innerHTML = Object.entries(pestañas).map(([clave, rotulo]) =>
  `<button type="button" role="tab" id="tab-${clave}" class="fac-submenu-btn" data-tab="${clave}" aria-selected="false" aria-controls="panel-detalle" tabindex="-1">${rotulo}</button>`).join('');
porId('tabs-detalle').addEventListener('click', evento => {
  const tab = evento.target.closest('[data-tab]');
  if (tab) seleccionarPestaña(tab.dataset.tab);
});
porId('tabs-detalle').addEventListener('keydown', evento => {
  const tabs = Object.keys(pestañas);
  const anterior = tabs.indexOf(pestaña);
  const indice = { ArrowRight:(anterior + 1) % tabs.length, ArrowLeft:(anterior + tabs.length - 1) % tabs.length, Home:0, End:tabs.length - 1 }[evento.key];
  if (indice === undefined) return;
  evento.preventDefault();
  seleccionarPestaña(tabs[indice], true);
});
filtros.addEventListener('submit', evento => {
  evento.preventDefault();
  criterios = campos(filtros);
  reiniciarBandeja();
});
porId('limpiar').addEventListener('click', () => {
  filtros.reset();
  criterios = criteriosIniciales;
  reiniciarBandeja();
});
porId('anterior').addEventListener('click', () => {
  cursors.pop();
  cargarBandeja();
});
porId('siguiente').addEventListener('click', () => {
  if (!nextCursor) return;
  cursors.push(nextCursor);
  cargarBandeja();
});
porId('reintentar-acceso').addEventListener('click', iniciar);
porId('nueva').addEventListener('click', () => {
  aviso('aviso');
  empezarFormulario();
});
porId('devoluciones').addEventListener('click', evento => {
  const boton = evento.target.closest('[data-dev]');
  if (boton) abrirDetalle(boton.dataset.dev);
});
for (const boton of document.querySelectorAll('[data-bandeja]')) boton.addEventListener('click', volverBandeja);
document.querySelector('[data-cancelar-formulario]').addEventListener('click', () => {
  if (editando) abrirDetalle(editando.id);
  else volverBandeja();
});
busqueda.addEventListener('submit', evento => {
  evento.preventDefault();
  buscarDocumento(versionVista);
});
busqueda.addEventListener('input', () => {
  if (!documento) return;
  documento = null;
  formulario.hidden = porId('documento-encontrado').hidden = true;
  aviso('estado-busqueda', 'Vuelve a buscar con los datos actualizados.');
});
formulario.elements.respaldo.forEach(input => input.addEventListener('change', cambiarRespaldo));
formulario.addEventListener('submit', guardarFormulario);
porId('detalle').addEventListener('click', evento => {
  const boton = evento.target.closest('[data-accion]');
  if (boton) iniciarAccion(boton.dataset.accion, boton.dataset.entidad, boton);
  const descarga = evento.target.closest('[data-descargar]');
  if (descarga) descargar(descarga);
});
formAccion.addEventListener('change', evento => {
  if (evento.target.name === 'destino_fisico_id') actualizarMovimiento();
  if (['resolucion_tipo_id','resolucion_fuente'].includes(evento.target.name)) actualizarResolucion();
  if (evento.target.name === 'contexto') actualizarCamposAdjunto();
  if (evento.target.name === 'recepcion_item_id' && accion?.clave === 'registrar_calidad') actualizarCalidad();
});
formAccion.addEventListener('submit', enviarAccion);
porId('cancelar-accion').addEventListener('click', () => dialogo.close());
dialogo.addEventListener('cancel', evento => {
  if (procesandoAccion) evento.preventDefault();
});
dialogo.addEventListener('close', () => {
  if (!procesandoAccion) accion?.origen.focus();
});
iniciar();
