'use strict';

const apiVentasDiferidas = '/api/rrhh/ventas-diferidas';
const buscar = document.getElementById('buscar');
const registrar = document.getElementById('registrar');
const estadoMensaje = document.getElementById('estado');
const estadoListado = document.getElementById('estado-listado');
const contenedorVentas = document.getElementById('contenedor-ventas');
const ventas = document.getElementById('ventas');
const anteriorPagina = document.getElementById('anterior');
const siguientePagina = document.getElementById('siguiente');
const moneda = new Intl.NumberFormat('es-CL', {style:'currency',currency:'CLP'});
const periodoComercial = new Intl.DateTimeFormat('es-CL', {month:'long',year:'numeric',timeZone:'UTC'});
const clasificaciones = {nuevos:'Nuevo',recuperados:'Recuperado',ninguno:'Ninguno'};
const estadosVenta = {PENDIENTE:'Pendientes',ACTIVADA:'Activadas',CANCELADA_NC:'Canceladas por NC'};
const etiquetasEstado = {PENDIENTE:'Pendiente',ACTIVADA:'Activada',CANCELADA_NC:'Cancelada por NC'};
let facturas = [], filtro = 'PENDIENTE', pagina = 1, secuencia = 0;

async function solicitar(url, options = {}, token = localStorage.getItem('token')) {
  const headers = {Accept:'application/json'};
  if (token) headers.Authorization = `Bearer ${token}`;
  if (options.body) headers['Content-Type'] = 'application/json';
  let response;
  try {
    response = await fetch(url, {...options, headers, credentials:'same-origin'});
  } catch {
    throw new Error('No se pudo conectar. Revisa tu conexión e inténtalo nuevamente.');
  }
  if (response.status === 401) throw Object.assign(new Error('Inicia sesión para acceder a Ventas Diferidas.'), {status:401});
  if (response.status === 403) throw Object.assign(new Error('Tu usuario no tiene acceso a Ventas Diferidas.'), {status:403});
  if (response.status >= 500) throw new Error('El servicio no pudo completar la operación. Inténtalo nuevamente.');
  const data = await response.json().catch(() => null);
  if (!response.ok || !data?.ok) throw new Error(data?.error || 'No se pudo completar la operación.');
  return data;
}

function pedir(path, options) {
  return solicitar(apiVentasDiferidas + path, options);
}

function cargarScript(ruta) {
  return new Promise((resolve, reject) => {
    const script = document.createElement('script');
    script.src = ruta;
    script.onload = resolve;
    script.onerror = () => reject(new Error('No se pudo cargar Ventas Diferidas. Recarga la página.'));
    document.head.append(script);
  });
}

async function abrirModulo() {
  const url = apiVentasDiferidas + '?estado=PENDIENTE&pagina=1';
  const tokenInicial = localStorage.getItem('token');
  try {
    let data;
    if (tokenInicial) {
      try {
        data = await solicitar(url, {}, tokenInicial);
      } catch (error) {
        if (error.status !== 401) throw error;
      }
    }
    if (!data) {
      // La comprobación y el refresh usan solo la cookie. Un Bearer vencido tendría prioridad.
      await solicitar(url, {}, null);
      const sesion = await solicitar('/api/auth/refresh', {method:'POST'}, null);
      if (localStorage.getItem('token') === tokenInicial) {
        localStorage.setItem('token', sesion.token);
        const usuario = JSON.stringify(sesion.user);
        localStorage.setItem('user', usuario);
        localStorage.setItem('usuario', usuario);
        sessionStorage.setItem('texpro_user', usuario);
      }
      data = await solicitar(url);
    }
    await cargarScript('/src/assets/js/inactividad.js?v=3.0.0');
    await cargarScript('/src/assets/js/app-sidebar.js?v=1.1.1');
    document.getElementById('acceso-ventas').hidden = true;
    document.getElementById('contenido-ventas').hidden = false;
    renderizarVentas(data);
  } catch (error) {
    document.getElementById('estado-acceso').textContent = error.message;
    document.getElementById('ingresar-ventas').hidden = error.status !== 401;
  }
}

function mensaje(elemento, texto, tipo = 'info') {
  elemento.textContent = texto;
  elemento.dataset.tipo = tipo;
}

function ocupado(formulario, activo, etiqueta) {
  const boton = formulario.querySelector('button');
  boton.disabled = activo;
  boton.textContent = etiqueta;
  formulario.setAttribute('aria-busy', String(activo));
  for (const campo of formulario.querySelectorAll('input, select, textarea')) campo.disabled = activo;
}

function mostrarFactura() {
  const row = facturas[registrar.elements.documento.value];
  document.getElementById('documento').textContent = row
    ? [row.fecha_original,row.cliente,row.rut_cliente,row.codaux,row.vendedor_nombre,row.vendedor_codigo,moneda.format(row.monto)].filter(Boolean).join(' · ')
    : '';
}

function nombrePeriodo(mes) {
  return periodoComercial.format(new Date(`${mes}-01T00:00:00Z`));
}

function accionActivar(celda, row, mesActual) {
  const boton = Object.assign(document.createElement('button'), {type:'button',className:'btn-buscar btn-buscar--ghost',textContent:'Activar'});
  boton.addEventListener('click', () => {
    const form = document.createElement('form');
    form.className = 'vd-activacion';
    const label = document.createElement('label');
    label.textContent = 'Mes de reconocimiento';
    const mes = Object.assign(document.createElement('input'), {
      type:'month', className:'filtro-select', name:'periodo_reconocimiento', required:true, pattern:'[0-9]{4}-(0[1-9]|1[0-2])',
      min:row.fecha_original.slice(0,7), max:mesActual, value:mesActual
    });
    label.append(mes);
    const confirmar = Object.assign(document.createElement('button'), {type:'submit',className:'btn-buscar',textContent:'Confirmar activación'});
    const cancelar = Object.assign(document.createElement('button'), {type:'button',className:'btn-buscar btn-buscar--ghost',textContent:'Cancelar'});
    cancelar.addEventListener('click', () => {
      celda.replaceChildren(boton);
      boton.focus();
    });
    form.append(label, confirmar, cancelar);
    celda.replaceChildren(form);
    mes.focus();
    form.addEventListener('submit', async event => {
      event.preventDefault();
      const periodo = mes.value;
      if (!confirm(`¿Reconocer la factura ${row.folio} en ${nombrePeriodo(periodo)}?`)) return;
      mes.disabled = confirmar.disabled = cancelar.disabled = true;
      confirmar.textContent = 'Activando…';
      try {
        const result = await pedir(`/${row.id}/activar`, {
          method:'PATCH',body:JSON.stringify({periodo_reconocimiento:periodo})
        });
        const reconocido = nombrePeriodo(result.venta.periodo_reconocimiento.slice(0,7));
        await cargar(`Factura ${row.folio} reconocida en ${reconocido}.`, 'exito');
      } catch (error) {
        await cargar(error.message, 'error');
      }
    });
  });
  celda.append(boton);
}

async function cargar(aviso = '', tipo = 'info') {
  const version = ++secuencia;
  contenedorVentas.setAttribute('aria-busy', 'true');
  anteriorPagina.disabled = siguientePagina.disabled = true;
  document.getElementById('nota').hidden = filtro !== 'ACTIVADA';
  document.getElementById('pagina').textContent = '';
  ventas.replaceChildren();
  mensaje(estadoListado, 'Cargando ventas…');
  try {
    const data = await pedir('?' + new URLSearchParams({estado:filtro,pagina}));
    if (version === secuencia) {
      renderizarVentas(data);
      mensaje(estadoListado, aviso, tipo);
    }
  } catch (error) {
    if (version === secuencia) mensaje(estadoListado, error.message, 'error');
  } finally {
    if (version === secuencia) contenedorVentas.setAttribute('aria-busy', 'false');
  }
}

function renderizarVentas(data) {
  const activadas = filtro === 'ACTIVADA';
  const canceladas = filtro === 'CANCELADA_NC';
  document.getElementById('columna-final').textContent = activadas ? 'Reconocimiento' : canceladas ? 'Cancelación' : 'Acción';
  anteriorPagina.disabled = pagina <= 1;
  siguientePagina.disabled = pagina * 50 >= data.total;
  document.getElementById('pagina').textContent = `Página ${pagina} · ${data.total} facturas`;
  for (const row of data.ventas) {
    const tr = ventas.insertRow();
    const clases = row.clasificaciones?.map(item => `${item.vendedor}: ${clasificaciones[item.cartera]}`) ?? [];
    for (const value of [
      `${row.folio}\n${row.fecha_original}`, [row.cliente,row.rut_cliente,row.codaux].filter(Boolean).join('\n'),
      `${row.vendedor_nombre}\n${row.vendedor_codigo}`, moneda.format(row.saldo ?? row.monto)
    ]) tr.insertCell().textContent = value;
    const estado = tr.insertCell();
    const distintivo = document.createElement('span');
    distintivo.className = 'tabla-badge vd-badge';
    distintivo.dataset.estado = row.estado;
    distintivo.textContent = etiquetasEstado[row.estado] || row.estado;
    estado.append(distintivo);
    if (clases.length) estado.append(Object.assign(document.createElement('div'), {className:'tabla-subtitulo', textContent:clases.join('\n')}));
    tr.insertCell().textContent = `${row.creado_en}\n${row.registrado_por_nombre || row.creado_por}\n${row.motivo}`;
    const action = tr.insertCell();
    if (activadas) {
      const mes = row.periodo_reconocimiento.slice(0,7);
      const [dia,hora] = row.activado_en.split(' ');
      const fechaAccion = dia.split('-').reverse().join('-');
      const anterior = row.fecha_original.slice(0,7) < mes ? '\nFactura de período anterior' : '';
      const ajuste = Number(row.sin_desglose) > 0 ? `\nAjuste NC sin desglose ${moneda.format(row.sin_desglose)}` : '';
      action.textContent = `Activada el: ${fechaAccion} ${hora}\nPeríodo reconocido: ${nombrePeriodo(mes)}\nActivada por: ${row.activado_por_nombre || row.activado_por}${anterior}${ajuste}`;
    } else if (canceladas) {
      action.textContent = [row.decidido_en, row.decidido_por, 'Saldo comercial cero'].filter(Boolean).join('\n');
    } else {
      accionActivar(action,row,data.mes_actual);
    }
  }
  if (!data.ventas.length) {
    const row = ventas.insertRow();
    row.className = 'tabla-empty';
    const empty = row.insertCell();
    empty.colSpan = 7;
    empty.textContent = `Sin ventas ${estadosVenta[filtro].toLowerCase()}.`;
  }
}

buscar.addEventListener('submit', async event => {
  event.preventDefault();
  const consulta = new URLSearchParams(new FormData(buscar));
  ocupado(buscar, true, 'Buscando…');
  facturas = [];
  registrar.hidden = true;
  mensaje(estadoMensaje, '');
  try {
    const data = await pedir('/facturas?' + consulta);
    facturas = data.facturas;
    registrar.elements.documento.replaceChildren(...facturas.map((row,i) => new Option(`Folio ${row.folio} · ${row.fecha_original} · ${row.vendedor_codigo} · Interno ${row.nroint}`,i)));
    registrar.hidden = !facturas.length;
    if (facturas.length) {
      mostrarFactura();
      registrar.elements.documento.focus();
    } else mensaje(estadoMensaje, 'No se encontró una factura vigente.');
  } catch (error) { mensaje(estadoMensaje, error.message, 'error'); }
  finally { ocupado(buscar, false, 'Buscar factura'); }
});
registrar.elements.documento.addEventListener('change', mostrarFactura);
registrar.addEventListener('submit', async event => {
  event.preventDefault();
  const row = facturas[registrar.elements.documento.value];
  const motivo = registrar.elements.motivo.value.trim();
  if (!row || !motivo) {
    mensaje(estadoMensaje, 'Selecciona una factura e indica el motivo.', 'error');
    return;
  }
  mensaje(estadoMensaje, '');
  ocupado(registrar, true, 'Registrando…');
  ocupado(buscar, true, 'Buscar factura');
  try {
    await pedir('',{method:'POST',body:JSON.stringify({folio:row.folio,nroint:row.nroint,motivo})});
    registrar.reset();
    registrar.hidden = true;
    mensaje(estadoMensaje, `Factura ${row.folio} registrada como pendiente.`, 'exito');
    cambiarFiltro('PENDIENTE');
  } catch (error) { mensaje(estadoMensaje, error.message, 'error'); }
  finally {
    ocupado(registrar, false, 'Registrar pendiente');
    ocupado(buscar, false, 'Buscar factura');
    if (registrar.hidden) buscar.elements.folio.focus();
  }
});

function cambiarFiltro(value) {
  filtro = value;
  pagina = 1;
  for (const button of document.querySelectorAll('[data-estado]')) button.setAttribute('aria-pressed',String(button.dataset.estado === value));
  cargar();
}
for (const button of document.querySelectorAll('[data-estado]')) button.addEventListener('click',() => cambiarFiltro(button.dataset.estado));
anteriorPagina.addEventListener('click',() => { pagina--; cargar(); });
siguientePagina.addEventListener('click',() => { pagina++; cargar(); });
abrirModulo();
