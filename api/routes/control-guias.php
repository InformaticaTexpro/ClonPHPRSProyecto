<?php
declare(strict_types=1);

return static function (string $method, string $path, array $query, array $body, array $services): bool {
    $actor = require_current_user(false);
    try {
        $data = $services['control_guias']->route($actor, $method, $path, $query, $_POST, $_FILES);
        json_response(['ok'=>true] + $data, $method === 'POST' ? 201 : 200);
    } catch (ControlGuiasSoftlandUnavailable $error) {
        json_response(['ok'=>false, 'error'=>$error->getMessage()], 503);
    } catch (PDOException) {
        throw new RuntimeException('No se pudo completar la consulta o el registro de Control de Guías.', 503);
    }
};
