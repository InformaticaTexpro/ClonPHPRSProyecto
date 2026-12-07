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
    if ($method === 'GET' && $path === '/') {
        // Cartera alimenta los indicadores del Dashboard Ventas.
        json_response($analyticsService->cartera(VentasPropiasAccess::autorizar(require_current_user(false), [VentasPropiasAccess::DASHBOARD]), $query));
    }
    return false;
};
