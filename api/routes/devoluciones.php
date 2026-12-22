<?php
declare(strict_types=1);

return static function (string $method,string $path,array $query,array $body,array $services): bool {
    $service = $services['devoluciones'];
    try {
        $actor = require_current_user(false);
        if (!DevolucionesAccess::habilitada()) throw new RuntimeException('Sin permiso para acceder a Devoluciones.',403);
        if ($method === 'GET' && $path === '/contexto') json_response(['ok'=>true,'datos'=>$service->contextoFlujo($actor)]);
        if ($method === 'GET' && in_array($path,['/estadisticas','/estadisticas/exportacion'],true)) {
            header('Cache-Control: private, no-store');
            json_response(['ok'=>true,'datos'=>$service->estadisticasFlujo($actor,$query,$path==='/estadisticas/exportacion')]);
        }
        if ($method === 'GET' && $path === '/documentos') json_response(['ok'=>true,'datos'=>$service->buscarFlujo($actor,$query)]);
        if ($method === 'GET' && $path === '/catalogo-recepcion') json_response(['ok'=>true,'datos'=>$service->catalogoRecepcionFlujo($actor,$query)]);
        if ($method === 'GET' && $path === '/recepciones-previas') json_response(['ok'=>true,'datos'=>$service->recepcionesPreviasFlujo($actor,$query)]);
        if ($method === 'GET' && $path === '/permiso-reapertura') json_response(['ok'=>true,'datos'=>$service->usuariosReaperturaFlujo($actor)]);
        if ($method === 'POST' && $path === '/permiso-reapertura') json_response(['ok'=>true,'datos'=>$service->permisoFlujo($actor,$body)]);
        if ($method === 'GET' && $path === '/') {
            $paginacion = null;
            $datos = $service->listaFlujo($actor,$query,$paginacion);
            json_response(['ok'=>true,'datos'=>$datos,'paginacion'=>$paginacion]);
        }
        if ($method === 'POST' && $path === '/') json_response(['ok'=>true,'datos'=>$service->operarFlujo($actor,null,'ingresar',$body)],201);
        if (!preg_match('#^/([1-9][0-9]*)(/.*)?$#D',$path,$partes)) return false;
        $id = filter_var($partes[1],FILTER_VALIDATE_INT);
        if ($id === false) throw new RuntimeException('Identificador inválido.',422);
        $ruta = $partes[2] ?? '';
        if ($method === 'GET' && $ruta === '') json_response(['ok'=>true,'datos'=>$service->detalleFlujo($actor,$id)]);
        if ($method === 'GET' && preg_match('#^/adjuntos/([1-9][0-9]*)$#D',$ruta,$m)) {
            $file = $service->descargarFlujo($actor,$id,(int)$m[1]);
            header('Content-Type: application/octet-stream');
            header('X-Content-Type-Options: nosniff');
            header('Cache-Control: private, no-store');
            header('Content-Length: ' . $file['tamano']);
            header("Content-Disposition: attachment; filename=adjunto; filename*=UTF-8''" . rawurlencode($file['nombre']));
            readfile($file['ruta']);
            return true;
        }
        if ($method === 'POST' && $ruta === '/adjuntos') json_response(['ok'=>true,'datos'=>$service->adjuntarFlujo($actor,$id,$_POST,$_FILES['archivo'] ?? [])],201);
        if ($method === 'POST' && preg_match('#^/acciones/([a-z-]+)$#D',$ruta,$m)) {
            json_response(['ok'=>true,'datos'=>$service->operarFlujo($actor,$id,$m[1],$body)]);
        }
        return false;
    } catch (PDOException $e) {
        error_log('Devoluciones: error de base de datos ' . ($e->errorInfo[1] ?? $e->getCode()));
        throw new RuntimeException('No se pudo completar la operación de Devoluciones.',500);
    }
};
