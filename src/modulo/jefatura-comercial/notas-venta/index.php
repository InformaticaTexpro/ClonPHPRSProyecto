<?php
declare(strict_types=1);

$plantilla = file_get_contents(__DIR__ . '/../../ventas/notas-venta/index.html');
if ($plantilla === false) {
    http_response_code(500);
    exit;
}

echo str_replace(
    ['<head>', '<body '],
    ['<head><base href="/src/modulo/ventas/notas-venta/">', '<body data-notas-venta-jefatura '],
    $plantilla
);
