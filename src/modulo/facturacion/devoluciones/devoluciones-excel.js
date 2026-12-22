import '../../../assets/js/xlsx-archive.js';
import {columnasProducto,valoresProducto,columnasProductoMotivo,valoresProductoMotivo} from './devoluciones-dashboard.js?v=20.0.0';

const ns = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
const relPaquete = 'http://schemas.openxmlformats.org/package/2006/relationships';
const relOffice = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
const xml = texto => String(texto ?? '').replace(/[\u0000-\u0008\u000b\u000c\u000e-\u001f\ufffe\uffff]/g,'')
  .replace(/[&<>]/g, caracter=>({'&':'&amp;','<':'&lt;','>':'&gt;'}[caracter]));
const encabezados = [
  'Número de devolución','Fecha de ingreso','RUT cliente','Cliente','Código de producto','Descripción del producto',
  'Tipo de documento original','Folio del documento original','Motivo de devolución','Cantidad devuelta registrada',
  'Unidad de medida','Destino de ingreso administrativo','Cantidad efectiva evaluada','Resultado de evaluación técnica',
  'Cantidad destinada a Bodega 102','Cantidad destinada a Bodega 101','Cantidad clasificada como PNC definitivo',
  'Cantidad correspondiente a pérdida o consumo previo','Destino final o distribución autorizada',
  'Estado de confirmación física','Estado de verificación documental','Estado físico','Estado comercial','Estado general',
];

function fechaExcel(fecha, conHora=false) {
  const texto = fecha.replace(' ','T')+(conHora?'Z':'T00:00:00Z');
  const dias = Date.parse(texto)/86400000+25569;
  return Number.isFinite(dias) && dias>0 ? {numero:dias-(dias<61?1:0),estilo:conHora?3:2} : fecha;
}

function fila(valores, numero, encabezado=false) {
  const celdas = valores.map((v,i)=>{
    const ref=String.fromCharCode(65+i)+numero;
    if (v && typeof v==='object') return `<c r="${ref}" s="${v.estilo}"><v>${v.numero}</v></c>`;
    if (typeof v==='number' && Number.isFinite(v)) return `<c r="${ref}"><v>${v}</v></c>`;
    return `<c r="${ref}"${encabezado?' s="1"':''} t="inlineStr"><is><t xml:space="preserve">${xml(v)}</t></is></c>`;
  });
  return `<row r="${numero}">${celdas.join('')}</row>`;
}

function hoja(filas, anchos, filtro=null) {
  const columnas=anchos.map((a,i)=>`<col min="${i+1}" max="${i+1}" width="${a}" customWidth="1"/>`).join('');
  const congelada=filtro?'<sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>':'';
  return `<worksheet xmlns="${ns}">${congelada}<cols>${columnas}</cols><sheetData>${filas.join('')}</sheetData>${filtro?`<autoFilter ref="${filtro}"/>`:''}</worksheet>`;
}

export function generarExcel({periodo,resumen,detalle,generado_en},rotulo = codigo=>codigo) {
  const filasDetalle=[fila(encabezados,1,true)];
  for (const registro of detalle) {
    const valores=[...registro];
    valores[1]=fechaExcel(valores[1]);
    for (const columna of [19,20,21,22,23]) {
      if (/^[A-Z]+(?:_[A-Z]+)*$/.test(valores[columna] || '')) valores[columna]=rotulo(valores[columna]);
    }
    filasDetalle.push(fila(valores,filasDetalle.length+1));
  }

  const filasResumen=[];
  const agregar=(valores,encabezado=false)=>filasResumen.push(fila(valores,filasResumen.length+1,encabezado));
  agregar(['Resumen de devoluciones'],true);
  agregar(['Fecha desde',fechaExcel(periodo.desde)]);
  agregar(['Fecha hasta',fechaExcel(periodo.hasta)]);
  agregar(['Fecha y hora de generación',fechaExcel(generado_en,true)]);
  if (resumen.contiene_simulados) agregar(['Incluye expedientes y verificaciones simulados en el entorno local.']);
  agregar([]);
  agregar(['A. Indicadores generales','Expedientes'],true);
  agregar(['Total devoluciones',resumen.total]);
  agregar(['Producto en mal estado',resumen.mal_estado]);
  agregar(['Con ingreso a PNC',resumen.ingreso_pnc]);
  agregar(['PNC definitivo',resumen.pnc_definitivo]);
  const distribuir=(titulo,grupo,etiqueta)=>{
    agregar([]);
    agregar([titulo],true);
    agregar([etiqueta,'Expedientes distintos','% del total'],true);
    for (const g of grupo) agregar([g.nombre,g.total,{numero:g.porcentaje/100,estilo:4}]);
  };
  distribuir('B. Distribución por motivo de devolución',resumen.motivos,'Motivo');
  agregar([]);
  agregar(['C. Productos por motivo de devolución'],true);
  agregar(columnasProductoMotivo,true);
  for (const producto of resumen.productos_por_motivo) agregar(valoresProductoMotivo(producto));
  distribuir('D. Distribución por destino autorizado',resumen.destinos,'Destino');
  agregar(['Las categorías pueden superponerse. Los destinos autorizados pueden estar pendientes de confirmación física.']);
  agregar([]);
  agregar(['E. Frecuencia general por producto'],true);
  agregar(columnasProducto,true);
  for (const producto of resumen.productos) agregar(valoresProducto(producto));

  return window.TexproXlsx.archive({
    '[Content_Types].xml': '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/xl/worksheets/sheet2.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/></Types>',
    '_rels/.rels': `<Relationships xmlns="${relPaquete}"><Relationship Id="rId1" Type="${relOffice}/officeDocument" Target="xl/workbook.xml"/></Relationships>`,
    'xl/workbook.xml': `<workbook xmlns="${ns}" xmlns:r="${relOffice}"><bookViews><workbookView/></bookViews><sheets><sheet name="Detalle devoluciones" sheetId="1" r:id="rId1"/><sheet name="Resumen" sheetId="2" r:id="rId2"/></sheets></workbook>`,
    'xl/_rels/workbook.xml.rels': `<Relationships xmlns="${relPaquete}"><Relationship Id="rId1" Type="${relOffice}/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="${relOffice}/worksheet" Target="worksheets/sheet2.xml"/><Relationship Id="rId3" Type="${relOffice}/styles" Target="styles.xml"/></Relationships>`,
    'xl/styles.xml': `<styleSheet xmlns="${ns}"><numFmts count="2"><numFmt numFmtId="164" formatCode="dd/mm/yyyy"/><numFmt numFmtId="165" formatCode="dd/mm/yyyy hh:mm:ss"/></numFmts>
      <fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font></fonts>
      <fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FF00684E"/><bgColor indexed="64"/></patternFill></fill></fills>
      <borders count="1"><border/></borders><cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>
      <cellXfs count="5"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1"/><xf numFmtId="164" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/><xf numFmtId="165" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/><xf numFmtId="10" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/></cellXfs>
      <cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>`,
    'xl/worksheets/sheet1.xml': hoja(filasDetalle,[23,19,18,35,20,35,29,28,27,29,18,32,28,35,31,31,40,52,38,32,33,25,25,31],'A1:X'+filasDetalle.length),
    'xl/worksheets/sheet2.xml': hoja(filasResumen,[46,43,31,25,25,24]),
  });
}

export function descargarExcel(blob,{desde,hasta}) {
  const url=URL.createObjectURL(blob);
  const enlace=document.createElement('a');
  enlace.href=url;
  enlace.download=`Devoluciones_${desde}_al_${hasta}.xlsx`;
  enlace.click();
  setTimeout(()=>URL.revokeObjectURL(url),1000);
}
