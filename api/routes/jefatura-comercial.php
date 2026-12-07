<?php
declare(strict_types=1);

return static function (string $method,string $path,array $query,array $body,array $services): bool {
    $actor = require_current_user(false);
    if ($method === 'GET' && $path === '/dashboard/analitica') {
        // Presupuesto acotado para los informes históricos, fuera de la ruta principal.
        set_time_limit(120);
    }
    json_response($services['jefatura_comercial']->route($actor,$method,$path,$query));
};
