<?php
declare(strict_types=1);

$inicioPhp = hrtime(true);
$path = (string)parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$perfilSolicitado = PHP_SAPI === 'cli-server' && getenv('GICOTEX_PERFIL_SQL_LOCAL', true) === '1';
$perfilEntornoProceso = [];
if ($perfilSolicitado) {
    // bootstrap carga .env. Conservar también los valores explícitos del proceso.
    foreach (['APP_ENV', 'DB_HOST', 'FRONTEND_URL'] as $clave) {
        $valor = getenv($clave, true);
        if ($valor !== false) $perfilEntornoProceso[$clave] = $valor;
    }
}
$jefatura = preg_match('#^(?:/api)?/+jefatura-comercial(?:/|$)#', preg_replace('#/+#','/',$path) ?? $path) === 1;
if ($jefatura) {
    ini_set('display_errors', '0');
    ini_set('log_errors', '1');
    set_error_handler(static function (int $level, string $message, string $file, int $line): bool {
        if (!(error_reporting() & $level)) return false;
        error_log(sprintf('Jefatura Comercial: %s en %s:%d', $message, basename($file), $line));
        throw new ErrorException($message, 0, $level, $file, $line);
    }, E_WARNING | E_NOTICE | E_USER_WARNING | E_USER_NOTICE);
    register_shutdown_function(static function (): void {
        $error = error_get_last();
        if ($error === null || !in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) return;
        if (!headers_sent()) {
            http_response_code(500);
            header('Content-Type: application/json; charset=utf-8');
            echo '{"ok":false,"error":"Error interno del servidor"}';
        }
    });
}

require_once __DIR__ . '/bootstrap.php';

if ($perfilSolicitado && env('GICOTEX_PERFIL_SQL_LOCAL') === '1') {
    require_once __DIR__ . '/src/DashboardPerfilSqlLocal.php';
    DashboardPerfilSqlLocal::iniciarSolicitudLocal($path, $inicioPhp, $perfilEntornoProceso);
}

(new ApiApplication())->run();
