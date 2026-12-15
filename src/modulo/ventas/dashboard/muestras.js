'use strict';

(() => {
  const $ = id => document.getElementById(id);
  const guard = window.VentasRequestGuard;
  const modal = $('muestrasModal');
  const fechas = $('muestrasFechas');
  const mesButton = $('muestrasAbrirMes');
  const historicoButton = $('muestrasAbrirHistorico');
  const monto = new Intl.NumberFormat('es-CL', {style: 'currency', currency: 'CLP', maximumFractionDigits: 2});
  const cantidad = new Intl.NumberFormat('es-CL', {maximumFractionDigits: 6});
  const porcentaje = new Intl.NumberFormat('es-CL', {style: 'percent', maximumFractionDigits: 1});
  const nombreMes = new Intl.DateTimeFormat('es-CL', {month: 'long', timeZone: 'UTC'});
  let periodo, historico, resumenController, detalleController;

  async function consulta(vista, filtros, signal) {
    const {response, data} = await guard.json('/api/ventas/muestras/' + vista + '?' + new URLSearchParams(filtros), {
      signal, headers: {Authorization: 'Bearer ' + localStorage.getItem('token')},
    });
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
    ]), 8, 'Sin muestras en el mes actual.');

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
    $('muestras' + prefijo + 'Monto').textContent = datos ? monto.format(datos.valorMuestras) : '—';
    $('muestras' + prefijo + 'Folios').textContent = datos
      ? cantidad.format(datos.folios) + (datos.folios === 1 ? ' folio' : ' folios') : '';
    $('muestras' + prefijo + 'Potencial').textContent = datos ? monto.format(datos.ventaPotencial) : '—';
  }

  async function cargar() {
    if (guard.isLeaving()) return;
    resumenController?.abort();
    const {signal} = resumenController = new AbortController();
    mesButton.disabled = historicoButton.disabled = true;
    tarjeta('Mes', null);
    tarjeta('Historico', null);
    $('muestrasProductosMes').replaceChildren();
    $('muestrasProductosTotal').replaceChildren();
    $('muestrasEstado').textContent = 'Cargando muestras…';
    try {
      const data = await consulta('resumen', {}, signal);
      if (signal.aborted || guard.isLeaving()) return;
      periodo = data.periodoMes;
      historico = data.historico;
      tarjeta('Mes', data.mes);
      tarjeta('Historico', historico);
      renderProductos(data);
      $('muestrasEstado').textContent = '';
      mesButton.disabled = historicoButton.disabled = false;
    } catch (error) {
      if (!signal.aborted && !guard.isLeaving() && error.name !== 'AbortError') $('muestrasEstado').textContent = error.message;
    }
  }

  async function detalle(esHistorico) {
    detalleController?.abort();
    const {signal} = detalleController = new AbortController();
    const estado = $('muestrasDetalleEstado');
    estado.textContent = 'Cargando…';
    $('muestrasDetalleCategorias').replaceChildren();
    const ids = ['muestrasDetalleMonto', 'muestrasDetalleComercial', 'muestrasDetalleDiferencia'];
    ids.forEach(id => $(id).textContent = '—');
    const filtros = esHistorico ? {desde: $('muestrasDesde').value, hasta: $('muestrasHasta').value} : periodo;
    if (esHistorico && (!filtros.desde || !filtros.hasta || filtros.desde > filtros.hasta)) {
      estado.textContent = 'Desde debe ser anterior o igual a Hasta.';
      return;
    }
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
    }
  }

  function abrir(esHistorico) {
    fechas.hidden = !esHistorico;
    if (esHistorico) {
      $('muestrasModalTitulo').textContent = 'Muestras históricas';
      $('muestrasDesde').value = historico.hasta.slice(0, 4) + '-01-01';
      $('muestrasHasta').value = historico.hasta;
    } else {
      const mes = nombreMes.format(new Date(Date.UTC(periodo.anio, periodo.mes - 1, 1)));
      $('muestrasModalTitulo').textContent = 'Muestras del mes — ' + mes[0].toUpperCase() + mes.slice(1) + ' ' + periodo.anio;
    }
    modal.showModal();
    void detalle(esHistorico);
  }

  mesButton.disabled = historicoButton.disabled = true;
  mesButton.addEventListener('click', () => abrir(false));
  historicoButton.addEventListener('click', () => abrir(true));
  $('muestrasCerrar').addEventListener('click', () => modal.close());
  fechas.addEventListener('submit', event => { event.preventDefault(); void detalle(true); });
  modal.addEventListener('close', () => { if (!modal.open) detalleController?.abort(); });
  window.VentasMuestras = {cargar};
})();
