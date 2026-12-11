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
    // El Dashboard usa solo el resumen y el detalle de su tarjeta de cotizaciones.
    $desdeDashboard = $method === 'GET' && ($path === '/dashboard/resumen' || preg_match('#^/dashboard/detalle/\d+$#D', $path));
    $permisos = $desdeDashboard ? [VentasPropiasAccess::DASHBOARD] : [VentasPropiasAccess::COTIZACIONES];
    $payload = VentasPropiasAccess::autorizar(require_current_user(false), $permisos);
    if ($desdeDashboard && $path !== '/dashboard/resumen') $path = substr($path, strlen('/dashboard'));

    json_response($cotizacionesService->route($payload, $method, $path, $query, $body));
};
