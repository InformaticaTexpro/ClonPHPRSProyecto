<?php
declare(strict_types=1);

return static function (
    string $method,
    string $path,
    array $query,
    array $body,
    array $services
): bool {
    /** @var AnalyticsService $analyticsService */
    $analyticsService = $services['analytics'];
    /** @var DashboardService $dashboardService */
    $dashboardService = $services['dashboard'];
    /** @var ConcursoVentasService $concursoVentasService */
    $concursoVentasService = $services['concurso_ventas'];
    /** @var GerenciaService $gerenciaService */
    $gerenciaService = $services['gerencia'];
    // Dashboard y Ventas Asignadas comparten las lecturas de ventas del mes y recibidas.
    $permisos = match (true) {
        $method === 'GET' && in_array($path, ['/ventas-mes','/compartidos'], true) => [VentasPropiasAccess::DASHBOARD,VentasPropiasAccess::ASIGNADAS],
        $method === 'GET' && in_array($path, ['/vendedores-todos','/asignados','/compartir/lista'], true),
        $method === 'POST' && $path === '/compartir',
        in_array($method, ['PUT','DELETE'], true) && preg_match('#^/compartir/\d+$#D', $path) => [VentasPropiasAccess::ASIGNADAS],
        $method === 'GET' && (in_array($path, ['/resumen','/evolucion','/vendedores','/ventas-compartidas-resumen',
            '/ventas-compartidas-entregadas-resumen','/guias-despacho','/categorias-vendedor','/clientes-resumen',
            '/concurso-puntaje','/concurso-ranking','/concurso-detalle','/concurso-detalle/mi-base/detalle',
            '/concurso-detalle/clientes','/concurso-detalle/productos'], true) || preg_match('#^/guias-despacho/detalle/\d+$#D', $path))
            => [VentasPropiasAccess::DASHBOARD],
        default => [],
    };
    $payload = VentasPropiasAccess::autorizar(require_current_user(false), $permisos);

    if ($method === 'GET' && $path === '/resumen') {
        json_response($analyticsService->resumen($payload, $query));
    }
    if ($method === 'GET' && $path === '/evolucion') {
        json_response($analyticsService->evolucion($payload, $query));
    }
    if ($method === 'GET' && $path === '/vendedores') {
        json_response($analyticsService->vendedores($payload, $query));
    }
    if ($method === 'GET' && $path === '/ventas-compartidas-resumen') {
        json_response($analyticsService->ventasCompartidasRecibidasResumen($payload, $query));
    }
    if ($method === 'GET' && $path === '/ventas-compartidas-entregadas-resumen') {
        json_response($analyticsService->ventasCompartidasEntregadasResumen($payload, $query));
    }
    if ($method === 'GET' && $path === '/ventas-mes') {
        json_response($analyticsService->ventasMes($payload, $query));
    }
    if ($method === 'GET' && $path === '/guias-despacho') {
        json_response($analyticsService->guiasDespacho($payload, $query));
    }
    if ($method === 'GET' && preg_match('#^/guias-despacho/detalle/(\d+)$#', $path, $matches)) {
        json_response($analyticsService->guiasDespachoDetalle($payload, $query, (int)$matches[1]));
    }
    if ($method === 'GET' && $path === '/vendedores-todos') {
        json_response($analyticsService->vendedoresTodos($payload));
    }
    if ($method === 'GET' && $path === '/compartidos') {
        json_response($analyticsService->compartidos($payload, $query));
    }
    if ($method === 'GET' && $path === '/asignados') {
        json_response($analyticsService->asignados($payload, $query));
    }
    if ($method === 'GET' && $path === '/compartir/lista') {
        json_response($analyticsService->compartirLista($payload, $query));
    }
    if ($method === 'GET' && $path === '/categorias-vendedor') {
        $result = $analyticsService->categoriasVendedor($payload, $query);
        json_response(['ok' => true, 'vendedores' => $result['vendedores'], 'todasLasCategorias' => $result['todasLasCategorias']]);
    }
    if ($method === 'GET' && $path === '/clientes-resumen') {
        json_response(['ok' => true, 'clientes' => $analyticsService->clientesResumen($payload, $query)]);
    }
    if ($method === 'GET' && $path === '/concurso-puntaje') {
        json_response($concursoVentasService->puntaje($payload, $query));
    }
    if ($method === 'GET' && $path === '/concurso-ranking') {
        json_response($concursoVentasService->ranking($payload, $query));
    }
    if ($method === 'GET' && $path === '/concurso-detalle') {
        json_response($gerenciaService->concursoDetalleUsuario($payload, $query));
    }
    if ($method === 'GET' && $path === '/concurso-detalle/mi-base/detalle') {
        json_response($gerenciaService->concursoMiBaseDetalle($payload));
    }
    if ($method === 'GET' && $path === '/concurso-detalle/clientes') {
        json_response($gerenciaService->concursoClientesUsuario($payload, $query));
    }
    if ($method === 'GET' && $path === '/concurso-detalle/productos') {
        json_response($gerenciaService->concursoProductosUsuario($payload, $query));
    }
    if ($method === 'POST' && $path === '/compartir') {
        json_response($dashboardService->route($payload, $method, $path, $query, $body));
    }
    if ($method === 'PUT' && preg_match('#^/compartir/(\d+)$#', $path, $matches)) {
        json_response($dashboardService->route($payload, $method, $path, $query, $body));
    }
    if ($method === 'DELETE' && preg_match('#^/compartir/(\d+)$#', $path, $matches)) {
        json_response($dashboardService->route($payload, $method, $path, $query, $body));
    }

    return false;
};
