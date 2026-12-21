<?php
declare(strict_types=1);

return static function (
    string $method,
    string $path,
    array $query,
    array $body,
    array $services
): bool {
    /** @var VentasService $ventasService */
    $ventasService = $services['ventas'];
    /** @var SalesService $salesService */
    $salesService = $services['sales'];

    $permisos = match (true) {
        $method === 'GET' && in_array($path, ['/clientes','/cliente-info','/historial-cliente'], true) => [VentasPropiasAccess::HISTORIAL],
        // Ambas pantallas abren el mismo detalle, sujeto a los códigos comerciales del actor.
        $method === 'GET' && preg_match('#^/detalle/[^/]+$#D', $path) => [VentasPropiasAccess::DASHBOARD,VentasPropiasAccess::ASIGNADAS],
        ($method === 'POST' && in_array($path, ['/confirmar','/compartidas/confirmar'], true)),
        $method === 'GET' && ($path === '/compartidas/confirmacion' || preg_match('#^/confirmacion/\d+/pdf$#D', $path))
            => [VentasPropiasAccess::ASIGNADAS],
        $method === 'GET' && in_array($path, ['/','/kpis','/total','/resumen','/resumen-vendedores','/evolucion','/meta','/descuentos'], true)
            => [VentasPropiasAccess::DASHBOARD],
        $method === 'GET' && preg_match('#^/muestras/(resumen|mes|historico|productos)$#D', $path)
            => [VentasPropiasAccess::DASHBOARD],
        default => [],
    };
    $payload = VentasPropiasAccess::autorizar(require_current_user(false), $permisos);

    if ($method === 'POST' && $path === '/confirmar') {
        json_response($salesService->confirmar($payload, $body));
    }
    if ($method === 'GET' && preg_match('#^/confirmacion/(\d+)/pdf$#', $path, $matches)) {
        $pdf = $salesService->getPdf((int)($payload['sub'] ?? $payload['id'] ?? 0), (int)$matches[1], VentasPropiasAccess::esJefatura($payload));
        header('Content-Type: application/pdf');
        header('Content-Disposition: inline; filename="' . $pdf['filename'] . '"');
        echo $pdf['bytes'];
        exit;
    }
    if ($method === 'GET' && $path === '/compartidas/confirmacion') {
        json_response($salesService->sharedConfirmationState($payload, $query));
    }
    if ($method === 'POST' && $path === '/compartidas/confirmar') {
        json_response($salesService->confirmShared($payload, $body));
    }

    json_response($ventasService->route($payload, $method, $path, $query, $body));
};
