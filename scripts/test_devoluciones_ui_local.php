<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
$base = dirname(__DIR__) . '/src/modulo/';
$dir = $base . 'facturacion/devoluciones/';
$html = file_get_contents($dir . 'index.html');
$js = file_get_contents($dir . 'devoluciones-flujo.js');
$entrada = file_get_contents($dir . 'entrada.js');
$css = file_get_contents($dir . 'devoluciones.css');
$dashboard = file_get_contents($dir . 'devoluciones-dashboard.js');
$excel = file_get_contents($dir . 'devoluciones-excel.js');
$tests = [
    'Formulario único'=>str_contains($html,'id="devoluciones-flujo"') && str_contains($entrada,"'.main-wrapper'"),
    'Módulo JS compartido y versionado'=>str_contains($html,'devoluciones-flujo.js?v=20.0.0')
        && str_contains($entrada,'devoluciones-flujo.js?v=20.0.0'),
    'Estilos del expediente'=>str_contains($html,'devoluciones.css?v=20.0.0') && str_contains($css,'.dev-flujo-seccion'),
    'Bandeja, estados y responsables'=>str_contains($html,'id="dev-bandeja"') &&
        str_contains($js,'c.estado_fisico') && str_contains($js,'c.estado_comercial') && str_contains($js,'row.areas_pendientes') &&
        str_contains($js,'Pendientes de mi área') && str_contains($js,'En otras áreas'),
    'Sesión, API y alcance'=>str_contains($js,"'/api/devoluciones'") && str_contains($js,"api('/contexto')") &&
        str_contains($js,'Authorization') && str_contains($js,"roles.has('laboratorio')"),
    'Datos comerciales fuera del almacenamiento local'=>!preg_match('/(?:localStorage|sessionStorage)\.(?:setItem|removeItem|clear)|indexedDB/',$js),
    'Contenido de API tratado como texto'=>str_contains($js,'textContent') && !str_contains($js,'innerHTML'),
    'Identificadores ERP reservados'=>!preg_match('/nro_?int/i',$html . $js),
    'Alta anticipada y recepción'=>str_contains($js,'Nueva devolución') && str_contains($js,'Sin documento conocido'),
    'Consulta y selección explícita'=>str_contains($js,'Buscar en Softland') && str_contains($js,'Seleccione el documento'),
    'Direccionamiento y calidad'=>str_contains($js,'Direccionar y asociar Guía de Entrada') && str_contains($js,'Cantidad efectiva') &&
        str_contains($js,'PNC definitivo') && str_contains($js,'Materia prima recuperable'),
    'Confirmación directa y agrupada'=>str_contains($js,'Confirmar ingreso a Bodega 102') && str_contains($js,'confirmar-destinos') && str_contains($js,'Informar diferencia'),
    'Cierres independientes'=>str_contains($js,"cierreManual(cierre,id,'fisico'") && str_contains($js,"cierreManual(cierre,id,'comercial'"),
    'Validación de vendedor'=>str_contains($js,'Solicitar validación') && str_contains($js,'Responder validación') && str_contains($js,'Aceptar validación'),
    'Reapertura individual'=>str_contains($js,'contexto.puede_reabrir') &&
        str_contains(file_get_contents($base.'admin/admin/devoluciones-reapertura.js'),"'permiso-reapertura'"),
    'Clave estable al reintentar'=>str_contains($js,'JSON.stringify(datos) !== anterior') && str_contains($js,'clave_operacion: clave'),
    'Selección vigente de expediente'=>str_contains($js,'actual !== solicitud'),
    'Vista exclusiva y retorno'=>str_contains($js,'listado.hidden=true') && str_contains($js,'Volver al listado') &&
        str_contains($js,'window.scrollTo(0,posicion)'),
    'Seguimiento horizontal'=>str_contains($js,'dev-pasos') && str_contains($js,'aria-current') &&
        str_contains($css,'grid-template-columns:repeat(4,minmax(0,1fr))') && !str_contains($css,'dev-circuito'),
    'Aprobación e ingreso'=>str_contains($js,'Aprobar y derivar devolución') && str_contains($js,'Aprobar con guía pendiente') &&
        str_contains($js,'Cantidad a devolver') && str_contains($js,'Motivo de devolución'),
    'Guía y NC reverificables'=>str_contains($js,'guardar-documentos') && str_contains($js,'verificar-nc') &&
        str_contains($js,'Guardar destino con documento pendiente'),
    'Gestión principal visible'=>!str_contains($js,'Ir a la gestión') && str_contains($js,'Finalizar evaluación técnica'),
    'Documentos compactos con resultados por fila'=>str_contains($js,'dev-documento-resultado') &&
        str_contains($js,"['Producto','Operación','Origen → destino','Cantidad','Folio','Fecha','Consulta','Estado']") &&
        !str_contains($js,'Guardar como pendiente'),
    'Acción pendiente y antecedentes agrupados'=>str_contains($js,'contenedor.open=esPrincipal') &&
        str_contains($css,'.dev-gestion-activa') && str_contains($js,'Antecedentes e historial'),
    'Saldo comercial y cierre visible'=>str_contains($js,'i.saldo_comercial') &&
        str_contains($js,"unidad=>'0'") && str_contains($js,"estado.cerrado?'Finalizada'"),
    'Límites de distribución y justificación condicional'=>str_contains($js,'campo.max=valorCantidad(limite/10000)') &&
        str_contains($js,'activarJustificacion(justificacion,consumo.checked)') && str_contains($js,'dev-error-validacion'),
    'Rectificaciones, confirmación y conciliación distinguibles'=>str_contains($js,'opcionesRectificacion(activas)') &&
        str_contains($js,'Confirmación física registrada') && str_contains($js,'dev-conciliado'),
    'Cantidades editables sin ceros finales'=>str_contains($js,'cantidadDoc.value=valorCantidad(prevista)') &&
        str_contains($js,'el.cantidad.value=valorCantidad(p?.cantidad_efectiva'),
    'Gestiones sin numeración secundaria'=>!str_contains($js,'dev-numero-gestion') &&
        str_contains($js,'Otras gestiones pendientes') && str_contains($js,'Cierre de la devolución'),
    'Mensajes e historial de regularización'=>str_contains($js,'Regularización sin Nota de Crédito registrada correctamente.') &&
        str_contains($js,'etiquetasHistorial[h.accion]') && str_contains($js,'RECTIFICAR_NC:'),
    'Dashboard de Facturación oculto y antes de los filtros'=>str_contains($html,'aria-labelledby="dev-dashboard-titulo" hidden') &&
        strpos($html,'id="dev-indicadores"') < strpos($html,'id="dev-dashboard"') &&
        strpos($html,'id="dev-dashboard"') < strpos($html,'id="dev-buscar"') &&
        str_contains($entrada,"querySelector('#dev-dashboard')?.remove()"),
    'Filtro de motivos local y exportación completa'=>str_contains($dashboard,'resumen.productos_por_motivo.filter') &&
        str_contains($dashboard,'Restablecer motivo') && str_contains($excel,'resumen.productos_por_motivo') &&
        str_contains($excel,'valores[columna]=rotulo(valores[columna])'),
];
foreach (['bodega','laboratorio','ventas'] as $area) {
    $doc = file_get_contents($base . $area . '/devoluciones/index.html');
    $tests['Entrada de ' . $area] = str_contains($doc,'data-devoluciones-contexto="' . $area . '"')
        && str_contains($doc,'entrada.js?v=20.0.0') && str_contains($doc,'devoluciones.css?v=20.0.0');
}
foreach ($tests as $nombre=>$ok) {
    if (!$ok) {
        fwrite(STDERR,"Fallo UI: $nombre\n");
        exit(1);
    }
}
echo count($tests) . " verificaciones estáticas de Devoluciones UI aprobadas.\n";
