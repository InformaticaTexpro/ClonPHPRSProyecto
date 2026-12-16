'use strict';

(() => {
  const sheetNS = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
  const packageRel = 'http://schemas.openxmlformats.org/package/2006/relationships';
  const officeRel = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
  const columnas = ['Vendedor', 'Código vendedor', 'Categoría', 'Folios', 'Valor de Muestras',
    'Venta Potencial PRODIN', 'Diferencia', '% Diferencia'];
  const columnasProducto = ['Vendedor', 'Código vendedor', 'Categoría', 'Código producto', 'Producto', 'Cantidad', 'Folios',
    'Valor de Muestras', 'Venta Potencial PRODIN', 'Diferencia', '% Diferencia'];
  const xmlText = value => value.replace(/[\u0000-\u0008\u000b\u000c\u000e-\u001f\ufffe\uffff]/g, '')
    .replace(/[&<>]/g, char => ({'&': '&amp;', '<': '&lt;', '>': '&gt;'}[char]));

  function valores(m) {
    return [m.folios, m.valorMuestras, m.ventaPotencial, m.diferencia, m.porcentajeDiferencia / 100];
  }

  function celda(value, columna, fila, destacado, porcentaje, ventas = []) {
    const ref = String.fromCharCode(65 + columna) + fila;
    if (typeof value === 'number') {
      const style = (columna === porcentaje ? 4 : (columna >= porcentaje - 3 && columna < porcentaje) || ventas.includes(columna) ? 2 : 0) + Number(destacado);
      return `<c r="${ref}" s="${style}"><v>${value}</v></c>`;
    }
    return `<c r="${ref}" s="${Number(destacado)}" t="inlineStr"><is><t xml:space="preserve">${xmlText(value)}</t></is></c>`;
  }

  function fila(values, numero, destacado, porcentaje, ventas) {
    return `<row r="${numero}">${values.map((value, col) => celda(value, col, numero, destacado, porcentaje, ventas)).join('')}</row>`;
  }

  function hoja(rows, anchos, filtro) {
    const widths = anchos.map((width, index) =>
      `<col min="${index + 1}" max="${index + 1}" width="${width}" customWidth="1"/>`).join('');
    return `<worksheet xmlns="${sheetNS}"><sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>
        <cols>${widths}</cols><sheetData>${rows.join('')}</sheetData><autoFilter ref="${filtro}"/></worksheet>`;
  }

  function generar({ vendedores, resumen, capacidades }) {
    const comercial = capacidades?.detalleComercial === true;
    const rows = [];
    const detalle = [fila(columnasProducto, 1, true, 10)];
    function agregar(values, destacado = false) {
      rows.push(fila(values, rows.length + 1, destacado, 7, comercial ? [8,10,12] : []));
    }
    agregar(comercial ? [...columnas, 'Venta', 'Clientes Nuevos', 'Venta Clientes Nuevos', 'Clientes Recuperados', 'Venta Clientes Recuperados'] : columnas, true);
    for (const vendedor of vendedores) {
      for (const categoria of vendedor.lineas) {
        agregar([vendedor.vendedor, String(vendedor.codigoPrincipal), categoria.linea, ...valores(categoria)]);
      }
      const metricas = comercial ? [
        vendedor.venta, vendedor.clientesNuevos, vendedor.ventaClientesNuevos, vendedor.clientesRecuperados, vendedor.ventaClientesRecuperados
      ] : [];
      agregar(['TOTAL ' + vendedor.vendedor.toLocaleUpperCase('es-CL'), String(vendedor.codigoPrincipal), '', ...valores(vendedor), ...metricas], true);
      for (const producto of vendedor.productos) {
        detalle.push(fila([vendedor.vendedor, String(vendedor.codigoPrincipal), producto.linea, String(producto.codigoProducto),
          producto.producto, producto.cantidad, ...valores(producto)], detalle.length + 1, false, 10));
      }
    }
    agregar(['TOTAL GENERAL', '', '', ...valores(resumen)], true);

    const styles = [0, 0, 164, 164, 165, 165].map((format, i) =>
      `<xf numFmtId="${format}" fontId="${i % 2}" fillId="${i % 2 ? 2 : 0}" borderId="0" xfId="0"${format ? ' applyNumberFormat="1"' : ''}${i % 2 ? ' applyFont="1" applyFill="1"' : ''}/>`).join('');

    return window.TexproXlsx.archive({
      '[Content_Types].xml': '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/xl/worksheets/sheet2.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/></Types>',
      '_rels/.rels': `<Relationships xmlns="${packageRel}"><Relationship Id="rId1" Type="${officeRel}/officeDocument" Target="xl/workbook.xml"/></Relationships>`,
      'xl/workbook.xml': `<workbook xmlns="${sheetNS}" xmlns:r="${officeRel}"><bookViews><workbookView/></bookViews><sheets><sheet name="Detalle por Vendedor" sheetId="1" r:id="rId1"/><sheet name="Detalle por Producto" sheetId="2" r:id="rId3"/></sheets></workbook>`,
      'xl/_rels/workbook.xml.rels': `<Relationships xmlns="${packageRel}"><Relationship Id="rId1" Type="${officeRel}/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="${officeRel}/styles" Target="styles.xml"/><Relationship Id="rId3" Type="${officeRel}/worksheet" Target="worksheets/sheet2.xml"/></Relationships>`,
      'xl/styles.xml': `<styleSheet xmlns="${sheetNS}"><numFmts count="2"><numFmt numFmtId="164" formatCode="&quot;$&quot;#,##0"/><numFmt numFmtId="165" formatCode="0.0%"/></numFmts>
        <fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts>
        <fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FFEAF4F2"/><bgColor indexed="64"/></patternFill></fill></fills>
        <borders count="1"><border/></borders><cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>
        <cellXfs count="6">${styles}</cellXfs><cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>`,
      'xl/worksheets/sheet1.xml': hoja(rows, [36, 18, 27, 12, 23, 26, 19, 17, ...(comercial ? [23, 20, 25, 24, 29] : [])],
        (comercial ? 'A1:M' : 'A1:H') + (rows.length - 1)),
      'xl/worksheets/sheet2.xml': hoja(detalle, [36, 18, 27, 18, 42, 14, 12, 23, 26, 19, 17], 'A1:K' + detalle.length),
    });
  }

  window.ControlMuestrasExcel = { generar };
})();
