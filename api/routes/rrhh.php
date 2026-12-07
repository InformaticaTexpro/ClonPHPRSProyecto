<?php
declare(strict_types=1);

return static function (
    string $method,
    string $path,
    array $query,
    array $body,
    array $services
): bool {
    /** @var RrhhService $rrhhService */
    $rrhhService = $services['rrhh'];
    if ($path === '/ventas-diferidas' || str_starts_with($path, '/ventas-diferidas/')) {
        try {
            $actor = require_current_user(false);
            json_response($services['ventas_diferidas']->route($actor, $method, $path, $query, $body));
        } catch (Throwable $error) {
            $status = (int)$error->getCode();
            if ($status >= 400 && $status < 500) throw $error;
            error_log('[Ventas Diferidas] ' . $error->getMessage());
            json_response(['ok' => false, 'error' => 'No se pudo completar la operación.'], 500);
        }
    }
    $payload = require_current_user();
    $result = $rrhhService->route($payload, $method, $path, $query, $body);

    if ($method === 'GET' && preg_match('#^/confirmaciones/(\d+)/pdf$#', $path, $matches)) {
        header('Content-Type: application/pdf');
        header('Content-Disposition: inline; filename="' . $result['filename'] . '"');
        echo $result['bytes'];
        exit;
    }

    json_response($result);
};
