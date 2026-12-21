<?php
declare(strict_types=1);

return static function (
    string $method,
    string $path,
    array $query,
    array $body,
    array $services
): bool {
    /** @var CotizacionesService $cotizacionesService */
    $cotizacionesService = $services['cotizaciones'];
    $detalleDashboard = $method === 'GET' && preg_match('#^/dashboard/detalle/\d+$#D', $path);
    $desdeDashboard = $detalleDashboard || ($method === 'GET' && in_array($path,
        ['/dashboard/resumen', '/dashboard/indicadores', '/dashboard/vista'], true));
    $permisos = $desdeDashboard ? [VentasPropiasAccess::DASHBOARD] : [VentasPropiasAccess::COTIZACIONES];
    $payload = VentasPropiasAccess::autorizar(require_current_user(false), $permisos);
    if ($detalleDashboard) $path = substr($path, strlen('/dashboard'));

    json_response($cotizacionesService->route($payload, $method, $path, $query, $body));
};
