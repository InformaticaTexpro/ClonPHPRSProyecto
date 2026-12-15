<?php
declare(strict_types=1);

return static function (string $method, string $path, array $query, array $body, array $services): bool {
    $service = $services['devoluciones'];
    try {
        $actor = require_current_user(false);
        if (!DevolucionesAccess::habilitada()) {
            throw new RuntimeException('Sin permiso para acceder a Devoluciones.', 403);
        }
        $scope = $service->validarScope($actor, $query['scope'] ?? null);
        if ($method === 'GET' && $path === '/contexto') json_response(['ok' => true, 'datos' => $service->contexto($actor, $scope)]);
        if ($method === 'GET' && $path === '/catalogos') json_response(['ok' => true, 'datos' => $service->catalogos($actor)]);
        if ($method === 'GET' && $path === '/documentos') json_response(['ok' => true, 'datos' => $service->buscar($actor, $query)]);
        if ($path === '/') {
            if ($method === 'GET') {
                $datos = $service->listar($actor, $query);
                json_response(['ok' => true, 'datos' => $datos, 'resumen' => $service->resumen($actor, $query)]);
            }
            if ($method === 'POST') json_response(['ok' => true, 'datos' => $service->guardar($actor, $body)], 201);
            return false;
        }
        if (!preg_match('#^/([1-9][0-9]*)(/.*)?$#D', $path, $partes)) return false;
        $id = filter_var($partes[1], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) throw new RuntimeException('Identificador de devolución inválido.', 422);
        $subpath = $partes[2] ?? '';
        if (in_array($method, ['PUT', 'PATCH'], true) && $subpath === '') {
            json_response(['ok' => true, 'datos' => $service->guardar($actor, $body, $id)]);
        }
        if ($method === 'GET') {
            if ($subpath === '' || in_array($subpath, ['/historial','/recepciones','/movimientos','/resoluciones','/adjuntos'], true)) {
                json_response(['ok' => true, 'datos' => $service->consultar($actor, $id, $subpath === '' ? 'detalle' : substr($subpath, 1), $scope)]);
            }
            if (preg_match('#^/adjuntos/([1-9][0-9]*)$#D', $subpath, $adjunto)) {
                $adjuntoId = filter_var($adjunto[1], FILTER_VALIDATE_INT);
                if ($adjuntoId === false) throw new RuntimeException('Identificador de adjunto inválido.', 422);
                $file = $service->descargar($actor, $id, $adjuntoId, $scope);
                header('Content-Type: application/octet-stream');
                header('X-Content-Type-Options: nosniff');
                header('Cache-Control: private, no-store');
                header('Content-Length: ' . $file['tamano']);
                header("Content-Disposition: attachment; filename=adjunto; filename*=UTF-8''" . rawurlencode($file['nombre']));
                readfile($file['ruta']);
                return true;
            }
        }
        if ($method !== 'POST') return false;
        if (preg_match('#^/respaldos/([1-9][0-9]*)/(responder|validar|rechazar|cancelar)$#D', $subpath, $respaldo)) {
            $respaldoId = filter_var($respaldo[1], FILTER_VALIDATE_INT);
            if ($respaldoId === false) throw new RuntimeException('Identificador de respaldo inválido.', 422);
            json_response(['ok' => true, 'datos' => $service->gestionarRespaldo($actor, $id, $respaldoId, $respaldo[2], $body)]);
        }
        $datos = match ($subpath) {
            '/asignar' => $service->asignar($actor, $id, $body),
            '/respaldos' => $service->solicitarRespaldo($actor, $id, $body),
            '/revisar', '/autorizar', '/rechazar', '/anular' => $service->comercial($actor, $id, substr($subpath, 1), $body),
            '/recepciones' => $service->recibir($actor, $id, $body),
            '/movimientos' => $service->mover($actor, $id, $body),
            '/calidad' => $service->evaluarCalidad($actor, $id, $body, $scope),
            '/resolucion' => $service->resolver($actor, $id, $body),
            '/cerrar' => $service->cerrar($actor, $id),
            '/adjuntos' => $service->adjuntar($actor, $id, $_POST, $_FILES['archivo'] ?? []),
            default => null,
        };
        if ($datos === null) return false;
        $status = in_array($subpath, ['/respaldos','/recepciones','/movimientos','/adjuntos','/calidad'], true) ? 201 : 200;
        json_response(['ok' => true, 'datos' => $datos], $status);
    } catch (PDOException) {
        throw new RuntimeException('No se pudo completar la operación de Devoluciones.', 500);
    }
};
