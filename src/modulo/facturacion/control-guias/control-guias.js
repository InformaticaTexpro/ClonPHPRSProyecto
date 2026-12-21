'use strict';

(async () => {
  const $ = id => document.getElementById(id);
  const pesos = new Intl.NumberFormat('es-CL', { style:'currency', currency:'CLP', maximumFractionDigits:6 });
  const numeros = new Intl.NumberFormat('es-CL');
  const fecha = iso => iso ? iso.slice(0,10).split('-').reverse().join('-') : '—';
  const momento = iso => fecha(iso) + ' ' + iso.slice(11,16);
  const periodo = carga => carga.anio + '-' + String(carga.mes).padStart(2,'0');
  const sinSii = 'No existe una carga SII disponible para este período. Cargue el archivo descargado desde el SII para realizar la conciliación.';
  const resultados = {
    conforme:['Conforme','cg-conforme'],
    diferencias:['Con diferencias','cg-diferencia'],
    solo_softland:['No encontrada en SII','cg-falta'],
    solo_sii:['Existe en SII pero no en Softland','cg-falta'],
    pendiente_sii:['Pendiente SII','cg-pendiente']
  };
  const texto = (tag, value, clase) => {
    const node = document.createElement(tag);
    node.textContent = value;
    if (clase) node.className = clase;
    return node;
  };
  const estado = (id, mensaje, error=false) => {
    const node = $(id);
    node.textContent = mensaje;
    node.toggleAttribute('data-error', error);
  };
  let resultado;
  let consulta;
  let renovacion;

  function recuperarSesion() {
    renovacion ??= (async () => {
      // Sin Bearer, el servidor puede renovar la sesión desde la cookie.
      const response = await fetch('/api/auth/refresh', {method:'POST', credentials:'same-origin'});
      if (response.status === 401) return false;
      const data = await response.json().catch(() => ({}));
      if (!response.ok || !data.ok || !data.token) throw new Error('No fue posible verificar la sesión.');
      localStorage.setItem('token', data.token);
      window.dispatchEvent(new Event('texpro:auth-updated'));
      return true;
    })().finally(() => { renovacion = null; });
    return renovacion;
  }

  async function api(path, options = {}) {
    const enviar = () => fetch('/api/control-guias' + path, {
      ...options, headers:{Authorization:'Bearer ' + (localStorage.getItem('token') || ''), Accept:'application/json'}
    });
    let response = await enviar();
    if (response.status === 401 && await recuperarSesion()) response = await enviar();
    if (response.status === 403) {
      const query = new URLSearchParams({modulo:'Control de Guías', from:location.pathname});
      location.href = '/src/modulo/varios/sin-acceso/index.html?' + query;
      throw new Error('Sin permiso para acceder a Control de Guías.');
    }
    if (response.status === 401) {
      if (window.TexproSession) window.TexproSession.handleUnauthorized();
      else location.href = '/src/modulo/varios/login/index.php?session=expired&logout=1';
      throw new Error('La sesión no es válida.');
    }
    const data = await response.json().catch(() => ({}));
    if (!response.ok || !data.ok) throw new Error(data.error || 'No fue posible consultar Control de Guías.');
    return data;
  }

  function abrirDetalle(row) {
    const nombres = {folio:'Folio', fecha:'Fecha', estado:'Estado', monto:'Monto neto'};
    const formatear = (campo, valor) => {
      if (valor === null) return '—';
      if (campo === 'monto') return pesos.format(valor);
      if (campo === 'fecha') return fecha(valor);
      return valor;
    };
    const explicaciones = {
      estado: ({softland,sii}) => 'Softland registra la guía como ' + softland + ', mientras que SII la informa como ' + sii + '.',
      monto: ({softland,sii,diferencia}) => diferencia === undefined
        ? 'No hay monto neto informado en ' + (softland === null && sii === null ? 'Softland ni en SII' : softland === null ? 'Softland' : 'SII') + '.'
        : 'Softland registra ' + pesos.format(softland) + ' y SII registra ' + pesos.format(sii)
          + '. Diferencia (Softland menos SII): ' + pesos.format(diferencia) + '.',
      fecha: ({softland,sii}) => 'Softland registra la fecha ' + fecha(softland) + ' y SII registra ' + fecha(sii) + '.'
    };
    $('cgTituloDetalle').textContent = 'Folio ' + row.folio + ' — ' + resultados[row.resultado][0];
    $('cgDetalleFilas').replaceChildren(...row.validaciones.map(({campo,softland,sii,coincide}) => {
      const tr = document.createElement('tr');
      const nombre = texto('th',nombres[campo]);
      nombre.scope = 'row';
      tr.append(nombre, texto('td',formatear(campo,softland)), texto('td',formatear(campo,sii)),
        texto('td',coincide === null ? 'Sin verificar' : coincide ? 'Coincide' : 'Difiere'));
      return tr;
    }));
    const contenido = $('cgDetalleExplicacion');
    contenido.replaceChildren();
    const fechaSoftland = fecha(row.softland?.fecha);
    const corte = fecha(row.corte);
    const casos = {
      solo_softland: 'La guía existe en Softland con fecha ' + fechaSoftland
        + ', pero no fue encontrada en la carga SII vigente que cubre hasta el ' + corte + '.',
      solo_sii: 'La carga SII contiene este folio, pero no existe una Guía de Despacho Electrónica equivalente en Softland dentro del rango consultado.',
      pendiente_sii: 'La guía tiene fecha ' + fechaSoftland + '. ' + (row.corte
        ? 'La carga SII vigente tiene corte al ' + corte + ', por lo que la guía queda pendiente de una próxima carga.'
        : 'No existe una carga SII vigente para el mes de esta guía.')
    };
    if (row.diferencias.length) {
      const lista = document.createElement('ul');
      lista.append(...row.diferencias.map(diferencia => texto('li',explicaciones[diferencia.campo](diferencia))));
      contenido.append(lista);
    } else {
      contenido.append(texto('p',casos[row.resultado]));
    }
    $('cgDetalle').showModal();
  }

  function filasVisibles() {
    const filtro = $('cgFiltro').value;
    return resultado.filas.filter(row => {
      if (filtro === 'todas') return true;
      const falta = row.resultado === 'solo_softland' || row.resultado === 'solo_sii';
      if (filtro === 'faltantes') return row.tipo === 'salto' || falta;
      if (row.tipo === 'salto') return false;
      if (filtro === 'anuladas') return row.anulada;
      if (filtro === 'pendiente_sii') return row.resultado === filtro;
      return filtro === 'conformes' ? row.resultado === 'conforme' : falta || row.resultado === 'diferencias';
    });
  }

  const salto = row => row.folio === row.hasta ? 'Falta folio ' + row.folio : 'Faltan folios ' + row.folio + '–' + row.hasta;

  function exportarExcel() {
    const visibles = filasVisibles();
    const encabezados = ['Folio','Fecha Softland','Fecha SII','Estado Softland','Estado SII','Neto Softland','Neto SII','Resultado'];
    const filas = [encabezados, ...visibles.map(row => row.tipo === 'salto'
      ? [row.folio,null,null,null,null,null,null,salto(row)]
      : [row.folio,row.softland?.fecha,row.sii?.fecha,row.softland?.estado,row.sii?.estado,
        row.softland?.monto,row.sii?.monto,resultados[row.resultado][0]])];
    const datos = filas.map((valores, index) => `<row r="${index+1}">${valores.map((valor, columna) => {
      if (valor == null) return '';
      const ref = String.fromCharCode(65+columna) + (index+1);
      if (typeof valor === 'number') return `<c r="${ref}"><v>${valor}</v></c>`;
      const xml = valor.replaceAll('&','&amp;').replaceAll('<','&lt;').replaceAll('>','&gt;');
      return `<c r="${ref}" t="inlineStr"><is><t>${xml}</t></is></c>`;
    }).join('')}</row>`).join('');
    const hoja = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
    const paquete = 'http://schemas.openxmlformats.org/package/2006/relationships';
    const relaciones = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    const archivo = window.TexproXlsx.archive({
      '[Content_Types].xml':'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/></Types>',
      '_rels/.rels':`<Relationships xmlns="${paquete}"><Relationship Id="rId1" Type="${relaciones}/officeDocument" Target="xl/workbook.xml"/></Relationships>`,
      'xl/workbook.xml':`<workbook xmlns="${hoja}" xmlns:r="${relaciones}"><sheets><sheet name="Control de Guías" sheetId="1" r:id="rId1"/></sheets></workbook>`,
      'xl/_rels/workbook.xml.rels':`<Relationships xmlns="${paquete}"><Relationship Id="rId1" Type="${relaciones}/worksheet" Target="worksheets/sheet1.xml"/></Relationships>`,
      'xl/worksheets/sheet1.xml':`<worksheet xmlns="${hoja}"><sheetData>${datos}</sheetData><autoFilter ref="A1:H${filas.length}"/></worksheet>`,
    });
    const url = URL.createObjectURL(archivo);
    const enlace = document.createElement('a');
    enlace.href = url;
    enlace.download = 'control-de-guias.xlsx';
    enlace.click();
    setTimeout(() => URL.revokeObjectURL(url), 1000);
  }

  function renderFilas() {
    if (!resultado) return;
    const visibles = filasVisibles();
    $('cgExportar').disabled = !resultado.conciliado || !visibles.length;
    const fragmento = document.createDocumentFragment();
    for (const row of visibles) {
      const tr = document.createElement('tr');
      if (row.tipo === 'salto') {
        tr.className = 'cg-salto';
        const td = texto('td', salto(row));
        td.colSpan = 8;
        tr.append(td);
      } else {
        const {softland, sii} = row;
        const monto = origen => origen?.monto == null ? '—' : pesos.format(origen.monto);
        tr.append(texto('th', row.folio), ...[
          fecha(softland?.fecha), fecha(sii?.fecha), softland?.estado ?? '—', sii?.estado ?? '—'
        ].map(value => texto('td',value)), texto('td',monto(softland),'cg-monto'), texto('td',monto(sii),'cg-monto'));
        tr.firstChild.scope = 'row';
        const td = document.createElement('td');
        const [etiqueta, clase] = resultados[row.resultado];
        const interactivo = resultado.conciliado && row.resultado !== 'conforme';
        const indicador = texto(interactivo ? 'button' : 'span',etiqueta,'cg-pildora ' + clase);
        if (interactivo) {
          indicador.type = 'button';
          indicador.setAttribute('aria-label','Folio ' + row.folio + ': ' + etiqueta);
          indicador.addEventListener('click', () => abrirDetalle(row));
        }
        td.append(indicador);
        tr.append(td);
      }
      fragmento.append(tr);
    }
    if (!visibles.length) {
      const td = texto('td','Sin resultados para el filtro seleccionado.');
      td.colSpan = 8;
      const tr = document.createElement('tr');
      tr.append(td);
      fragmento.append(tr);
    }
    $('cgFilas').replaceChildren(fragmento);
  }

  function render(data, conciliado) {
    resultado = {...data, conciliado};
    const cargas = data.cargas.map(carga => texto('li', [
      periodo(carga), carga.nombre_archivo, 'Captura ' + fecha(carga.fecha_captura), carga.usuario,
      numeros.format(carga.cantidad_registros) + ' guías'
    ].join(' · ')));
    $('cgVigentes').replaceChildren(...(cargas.length ? cargas : [texto('li',conciliado
      ? 'Sin carga SII vigente en el rango.' : 'Versiones SII por verificar.')]));
    $('cgKpi').replaceChildren(...Object.entries({
      softland:'Guías Softland', sii:'Guías SII', conformes:'Conformes', diferencias:'Con diferencias',
      faltantes:'Folios faltantes', anuladas:'Anuladas'
    }).map(([key,label]) => {
      const card = texto('article','','kpi-card');
      const valor = data.kpi[key];
      card.append(texto('span',label,'kpi-label'),texto('strong',valor === null ? '—' : numeros.format(valor),'kpi-valor'));
      return card;
    }));
    renderFilas();
  }

  async function consultar() {
    consulta?.abort();
    const {signal} = consulta = new AbortController();
    const desde = $('cgDesde').value, hasta = $('cgHasta').value;
    const rango = new URLSearchParams({desde,hasta});
    resultado = null;
    $('cgExportar').disabled = true;
    $('cgKpi').replaceChildren();
    $('cgVigentes').replaceChildren(texto('li','Versiones SII por verificar.'));
    $('cgFilas').replaceChildren();
    estado('cgEstado','Consultando Softland…');
    try {
      const softland = await api('/softland?' + rango, {signal});
      if (signal.aborted) return;
      render(softland, false);
      estado('cgEstado','Guías Softland disponibles. Consultando cargas SII…');
      const data = await api('/control?' + rango, {signal});
      if (signal.aborted) return;
      render(data, true);
      estado('cgEstado',data.cargas.length ? 'Período consultado: ' + fecha(desde) + ' a ' + fecha(hasta) + '.' : sinSii);
    } catch (error) {
      if (!signal.aborted) {
        $('cgVigentes').replaceChildren(texto('li','Sin versiones consultadas.'));
        estado('cgEstado',error.message,true);
      }
    }
  }

  $('cgPeriodo').addEventListener('submit', event => { event.preventDefault(); void consultar(); });
  $('cgFiltro').addEventListener('change',renderFilas);
  $('cgExportar').addEventListener('click',exportarExcel);
  $('cgAbrirCarga').addEventListener('click', () => {
    estado('cgEstadoCarga','');
    $('cgCarga').showModal();
  });
  document.querySelectorAll('[data-cerrar]').forEach(button =>
    button.addEventListener('click', () => $(button.dataset.cerrar).close()));
  $('cgDetalle').addEventListener('click', event => {
    const dialogo = event.currentTarget;
    const rect = dialogo.getBoundingClientRect();
    if (event.target === dialogo && (event.clientX < rect.left || event.clientX > rect.right
      || event.clientY < rect.top || event.clientY > rect.bottom)) dialogo.close();
  });
  $('cgFormularioCarga').addEventListener('submit', async event => {
    event.preventDefault();
    $('cgGuardar').disabled = true;
    estado('cgEstadoCarga','Validando y registrando el Excel…');
    try {
      const {carga} = await api('/cargas', {method:'POST', body:new FormData(event.currentTarget)});
      event.target.elements.archivo.value = '';
      $('cgCarga').close();
      $('cgDesde').value = periodo(carga) + '-01';
      $('cgHasta').value = carga.fecha_captura;
      $('cgFiltro').value = 'todas';
      await consultar();
    } catch (error) {
      estado('cgEstadoCarga',error.message,true);
    } finally {
      $('cgGuardar').disabled = false;
    }
  });
  $('cgAbrirHistorial').addEventListener('click', async () => {
    $('cgHistorialFilas').replaceChildren();
    estado('cgEstadoHistorial','Consultando historial…');
    $('cgHistorial').showModal();
    try {
      const {cargas} = await api('/cargas');
      estado('cgEstadoHistorial', cargas.length ? '' : 'Aún no hay cargas.');
      $('cgHistorialFilas').replaceChildren(...cargas.map(carga => {
        const row = document.createElement('tr');
        row.append(...[momento(carga.created_at), periodo(carga), carga.nombre_archivo, carga.usuario,
          numeros.format(carga.cantidad_registros), Number(carga.vigente) ? 'Vigente' : 'Anterior'].map(value => texto('td',value)));
        return row;
      }));
    } catch (error) {
      estado('cgEstadoHistorial',error.message,true);
    }
  });
  try {
    await window.appSidebarReady;
    const {hoy,toleranciaMonetaria} = await api('/contexto');
    if (Number.isFinite(toleranciaMonetaria)) {
      $('cgTolerancia').textContent = 'Tolerancia de conciliación monetaria: ± ' + pesos.format(toleranciaMonetaria) + ' CLP por guía';
      $('cgTolerancia').hidden = false;
    }
    $('cgHasta').value = $('cgCaptura').value = hoy;
    $('cgDesde').value = hoy.slice(0,7) + '-01';
    ['cgConsultar','cgAbrirCarga','cgAbrirHistorial'].forEach(id => { $(id).disabled = false; });
  } catch (error) {
    estado('cgEstado',error.message,true);
  }
})();
