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
    if ($method === 'GET' && in_array($path, ['/', '/indicadores'], true)) {
        $payload = VentasPropiasAccess::autorizar(require_current_user(false), [VentasPropiasAccess::DASHBOARD]);
        json_response($path === '/indicadores'
            ? $analyticsService->carteraIndicadores($payload, $query)
            : $analyticsService->cartera($payload, $query));
    }
    return false;
};
