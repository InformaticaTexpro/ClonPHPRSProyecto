<?php
declare(strict_types=1);
require_once __DIR__ . '/../src/ClienteProspectosAccess.php';

return static function (string $method, string $path, array $query, array $body, array $services): bool {
    $actor = require_current_user();
    ClienteProspectosAccess::exigirModuloDisponible($actor);
    json_response($services['cliente_solicitudes']->route($actor,$method,$path,$query,$body));
};
