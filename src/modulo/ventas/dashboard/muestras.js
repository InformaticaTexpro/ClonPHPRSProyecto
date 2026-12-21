'use strict';

(() => {
  const $ = id => document.getElementById(id);
  const guard = window.VentasRequestGuard;
  const modal = $('muestrasModal');
  const fechas = $('muestrasFechas');
  const mesButton = $('muestrasAbrirMes');
  const historicoButton = $('muestrasAbrirHistorico');
  const productosButton = $('muestrasProductosToggle');
  const productosPanel = $('muestrasProductosPanel');
  const comparativo = $('muestrasComparativoFilas');
  const monto = new Intl.NumberFormat('es-CL', {style: 'currency', currency: 'CLP', maximumFractionDigits: 2});
  const pesos = new Intl.NumberFormat('es-CL', {style: 'currency', currency: 'CLP', maximumFractionDigits: 0});
  const cantidad = new Intl.NumberFormat('es-CL', {maximumFractionDigits: 6});
  const porcentaje = new Intl.NumberFormat('es-CL', {style: 'percent', maximumFractionDigits: 1});
  const nombreMes = new Intl.DateTimeFormat('es-CL', {month: 'long', timeZone: 'UTC'});
  let periodo, historico, resumenController, detalleController, productosController, productosCache;

  const fechaVisible = iso => iso.split('-').reverse().join('-');
  function periodoVisible({mes,anio}) {
    const nombre = nombreMes.format(new Date(Date.UTC(anio, mes - 1, 1)));
    return nombre[0].toUpperCase() + nombre.slice(1) + ' ' + anio;
  }

  async function consulta(vista, filtros, signal, prioridad) {
    const {response, data} = await guard.json('/api/ventas/muestras/' + vista + '?' + new URLSearchParams(filtros), {
      signal, headers: {Authorization: 'Bearer ' + localStorage.getItem('token')},
    }, prioridad);
    if (!response.ok || !data.ok) throw new Error(data.error || 'No fue posible consultar las muestras.');
    return data;
  }

  function tabla(id, filas, columnas, vacio = 'Sin muestras para el período.') {
    const body = $(id);
    body.replaceChildren();
    if (!filas.length) {
      const cell = body.insertRow().insertCell();
      cell.colSpan = columnas;
      cell.textContent = vacio;
      return;
    }
    for (const valores of filas) {
      const row = body.insertRow();
      for (const valor of valores) row.insertCell().textContent = valor;
    }
  }

  function renderProductos(data) {
    const productos = data.productosMes;
    tabla('muestrasProductosMes', productos.map(row => [
      row.codigoProducto === row.producto ? row.codigoProducto : row.codigoProducto + ' · ' + row.producto,
      row.categoria, cantidad.format(row.cantidad), monto.format(row.valorMuestras),
      monto.format(row.ventaPotencial), monto.format(row.diferencia),
      porcentaje.format(row.porcentajeDiferencia / 100), porcentaje.format(row.participacion / 100),
    ]), 8, 'Sin muestras en el período seleccionado.');

    const pie = $('muestrasProductosTotal');
    pie.replaceChildren();
    if (!productos.length) return;
    const fila = pie.insertRow();
    const total = document.createElement('th');
    total.scope = 'row';
    total.colSpan = 2;
    total.textContent = 'TOTAL';
    fila.append(total);
    [cantidad.format(data.cantidadMes), monto.format(data.mes.valorMuestras), monto.format(data.mes.ventaPotencial),
      monto.format(data.mes.diferencia), '', ''].forEach(valor => fila.insertCell().textContent = valor);
  }

  function tarjeta(prefijo, datos) {
    $('muestras' + prefijo + 'Monto').textContent = datos
      ? (prefijo === 'Mes' ? pesos : monto).format(datos.valorMuestras) : '—';
    $('muestras' + prefijo + 'Folios').textContent = datos
      ? cantidad.format(datos.folios) + (datos.folios === 1 ? ' folio' : ' folios') : '';
    $('muestras' + prefijo + 'Potencial').textContent = datos ? monto.format(datos.ventaPotencial) : '—';
  }

  function renderComparativo(filas) {
    comparativo.replaceChildren();
    for (const {anio, meses, total} of filas) {
      const fila = comparativo.insertRow();
      const encabezado = document.createElement('th');
      encabezado.scope = 'row';
      encabezado.textContent = anio;
      fila.append(encabezado);
      [...meses, total].forEach((valor, indice) => {
        const celda = fila.insertCell();
        if (valor === null) {
          celda.classList.add('muestras-mes-fuera');
          celda.setAttribute('aria-label', 'Fuera del período seleccionado');
        } else {
          celda.textContent = pesos.format(valor);
        }
        if (anio === periodo.anio && indice + 1 === periodo.mes) celda.classList.add('muestras-mes-seleccionado');
      });
    }
    comparativo.closest('section').hidden = false;
  }

  function mostrarProductos(visible, periodoBoton = periodo) {
    productosPanel.hidden = !visible;
    productosButton.setAttribute('aria-expanded', String(visible));
    const accion = visible ? 'Ocultar muestras solicitadas' : 'Ver muestras solicitadas';
    productosButton.textContent = periodoBoton ? accion + ' — ' + periodoVisible(periodoBoton) : accion;
  }

  async function alternarProductos() {
    if (!periodo || productosController || guard.isLeaving()) return;
    if (!productosPanel.hidden) return mostrarProductos(false);
    const token = localStorage.getItem('token');
    if (productosCache?.token === token) return mostrarProductos(true);
    const controller = productosController = new AbortController();
    const {signal} = controller;
    const estado = $('muestrasProductosEstado');
    productosButton.disabled = true;
    productosButton.setAttribute('aria-busy', 'true');
    estado.textContent = '';
    try {
      const data = await consulta('productos', periodo, signal);
      if (signal.aborted || guard.isLeaving() || token !== localStorage.getItem('token')) return;
      renderProductos(data);
      productosCache = {token};
      mostrarProductos(true);
    } catch (error) {
      if (!signal.aborted && !guard.isLeaving()) estado.textContent = error.message + ' Vuelva a pulsar el botón para reintentar.';
    } finally {
      if (productosController === controller) {
        productosController = null;
        productosButton.disabled = false;
        productosButton.removeAttribute('aria-busy');
      }
    }
  }

  async function cargar(filtros = {}, signalExterna, prioridad) {
    if (guard.isLeaving()) return;
    resumenController?.abort();
    resumenController = new AbortController();
    const signal = signalExterna ? AbortSignal.any([resumenController.signal, signalExterna]) : resumenController.signal;
    productosController?.abort();
    productosController = productosCache = null;
    productosButton.removeAttribute('aria-busy');
    periodo = historico = null;
    detalleController?.abort();
    if (modal.open) modal.close();
    mostrarProductos(false, filtros.mes && filtros.anio ? filtros : null);
    mesButton.disabled = historicoButton.disabled = productosButton.disabled = true;
    tarjeta('Mes', null);
    tarjeta('Historico', null);
    $('muestrasHistoricoPeriodo').textContent = '';
    $('muestrasProductosEstado').textContent = '';
    comparativo.closest('section').hidden = true;
    comparativo.replaceChildren();
    $('muestrasProductosMes').replaceChildren();
    $('muestrasProductosTotal').replaceChildren();
    $('muestrasEstado').textContent = '';
    try {
      const data = await consulta('resumen', filtros, signal, prioridad);
      if (signal.aborted || guard.isLeaving()) return;
      periodo = data.periodoMes;
      historico = data.historico;
      tarjeta('Mes', data.mes);
      tarjeta('Historico', historico);
      $('muestrasHistoricoPeriodo').textContent = 'Período: ' + fechaVisible(historico.desde) + ' al ' + fechaVisible(historico.hasta);
      mostrarProductos(false);
      renderComparativo(data.comparativo);
      $('muestrasEstado').textContent = '';
      mesButton.disabled = historicoButton.disabled = productosButton.disabled = false;
      return data;
    } catch (error) {
      if (signalExterna) {
        if (!signal.aborted && !guard.isLeaving()) $('muestrasEstado').textContent = '';
        throw error;
      }
      if (!signal.aborted && !guard.isLeaving() && error.name !== 'AbortError') $('muestrasEstado').textContent = error.message;
    }
  }

  async function detalle(esHistorico) {
    detalleController?.abort();
    const {signal} = detalleController = new AbortController();
    const estado = $('muestrasDetalleEstado');
    modal.removeAttribute('aria-busy');
    estado.textContent = '';
    $('muestrasDetalleCategorias').replaceChildren();
    const ids = ['muestrasDetalleMonto', 'muestrasDetalleComercial', 'muestrasDetalleDiferencia'];
    ids.forEach(id => $(id).textContent = '—');
    const filtros = esHistorico ? {desde: $('muestrasDesde').value, hasta: $('muestrasHasta').value} : periodo;
    if (esHistorico && (!filtros.desde || !filtros.hasta || filtros.desde > filtros.hasta)) {
      estado.textContent = 'Desde debe ser anterior o igual a Hasta.';
      return;
    }
    modal.setAttribute('aria-busy', 'true');
    try {
      const data = await consulta(esHistorico ? 'historico' : 'mes', filtros, signal);
      if (signal.aborted || guard.isLeaving() || !modal.open) return;
      tabla('muestrasDetalleCategorias', data.categorias.map(row => [
        row.linea, monto.format(row.monto), monto.format(row.ventaPotencial),
        monto.format(row.diferencia), porcentaje.format(row.participacion / 100),
      ]), 5);
      [data.resumen.valorMuestras, data.resumen.ventaPotencial, data.resumen.diferencia]
        .forEach((valor, index) => $(ids[index]).textContent = monto.format(valor));
      estado.textContent = '';
    } catch (error) {
      if (!signal.aborted && !guard.isLeaving() && error.name !== 'AbortError') estado.textContent = error.message;
    } finally {
      if (detalleController?.signal === signal) modal.removeAttribute('aria-busy');
    }
  }

  function abrir(esHistorico) {
    fechas.hidden = !esHistorico;
    if (esHistorico) {
      $('muestrasModalTitulo').textContent = 'Muestras históricas';
      $('muestrasDesde').value = historico.hasta.slice(0, 4) + '-01-01';
      $('muestrasHasta').value = historico.hasta;
    } else {
      $('muestrasModalTitulo').textContent = 'Muestras del mes — ' + periodoVisible(periodo);
    }
    modal.showModal();
    void detalle(esHistorico);
  }

  mesButton.disabled = historicoButton.disabled = true;
  mesButton.addEventListener('click', () => abrir(false));
  historicoButton.addEventListener('click', () => abrir(true));
  productosButton.addEventListener('click', alternarProductos);
  $('muestrasCerrar').addEventListener('click', () => modal.close());
  fechas.addEventListener('submit', event => { event.preventDefault(); void detalle(true); });
  modal.addEventListener('close', () => { if (!modal.open) detalleController?.abort(); });
  window.VentasMuestras = {cargar};
})();
