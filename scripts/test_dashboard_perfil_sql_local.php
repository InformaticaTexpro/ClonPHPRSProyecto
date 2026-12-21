<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

if (($argv[1] ?? '') === '--sqlite') {
    require __DIR__ . '/../api/src/DashboardPerfilSqlLocal.php';
    $_SERVER['REQUEST_METHOD'] = 'GET';
    DashboardPerfilSqlLocal::iniciar('/api/cotizaciones/detalle/987654321', hrtime(true));
    $pdo = new DashboardPerfilPDO(DashboardPerfilSqlLocal::actual(), 'softland', 'sqlite::memory:', '', '',
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $stmt = $pdo->prepare('SELECT ? AS dato /* texto_sql_privado */ UNION ALL SELECT ?');
    $stmt->bindValue(1, 'valor_privado');
    $stmt->bindValue(2, 'otro_valor_privado');
    $stmt->execute();
    if ($stmt->fetchColumn() !== 'valor_privado' || $stmt->fetch(PDO::FETCH_ASSOC) !== ['dato' => 'otro_valor_privado']
        || $stmt->fetch() !== false) exit(2);
    $stmt->closeCursor();
    $stmt->execute(['uno', 'dos']);
    if ($stmt->fetchAll(PDO::FETCH_COLUMN) !== ['uno', 'dos']) exit(3);
    if ($pdo->query("SELECT 'literal_privado'")->fetchColumn() !== 'literal_privado') exit(4);
    try {
        $pdo->query('SELECT sin_columna');
    } catch (PDOException) {
        http_response_code(500);
        exit(7);
    }
    exit(5);
}

function comprobar(bool $ok, string $mensaje): void
{
    if (!$ok) throw new RuntimeException($mensaje);
}

$leerPerfil = static function (string $salida): array {
    preg_match('/\[dashboard-sql-local\] (\{[^\r\n]+\})/', $salida, $m);
    comprobar(isset($m[1]), 'Falta el registro de diagnóstico.');
    return json_decode($m[1], true, flags: JSON_THROW_ON_ERROR);
};

$process = proc_open([PHP_BINARY, '-d', 'display_errors=0', __FILE__, '--sqlite'],
    [0 => ['pipe','r'], 1 => ['pipe','w'], 2 => ['pipe','w']], $pipes);
comprobar(is_resource($process), 'No se pudo iniciar el fixture SQLite.');
fclose($pipes[0]);
stream_get_contents($pipes[1]);
$log = stream_get_contents($pipes[2]);
fclose($pipes[1]);
fclose($pipes[2]);
// La última consulta falla a propósito para comprobar que el registro también se emite al salir por error.
comprobar(proc_close($process) === 7, 'El fixture debía terminar con un error controlado.');
$perfil = $leerPerfil($log);
comprobar($perfil['ruta'] === '/api/cotizaciones/detalle/{id}', 'Los identificadores deben anonimizarse.');
comprobar($perfil['motores']['softland']['consultas'] === 4 && $perfil['motores']['softland']['filas'] === 5, 'Conteo de consultas y filas.');
comprobar($perfil['consultas'][0]['ejecuciones'] === 2 && $perfil['consultas'][0]['filas'] === 4, 'Agrupación de consultas repetidas.');
comprobar(!preg_match('/privado|987654321|SELECT/i', json_encode($perfil)), 'El perfil contiene SQL, parámetros o identificadores.');
comprobar($perfil['total_php_ms'] >= $perfil['php_y_otras_esperas_ms'] && $perfil['motores']['softland']['intentos_conexion'] === 1,
    'Desglose del tiempo y conexión.');

// Usar la entrada real de API en una carpeta temporal sin el .env del repositorio.
$root = dirname(__DIR__);
$fixture = sys_get_temp_dir() . '/gicotex-perfil-' . bin2hex(random_bytes(8));
$dirs = [$fixture, "$fixture/api", "$fixture/api/src", "$fixture/api/routes"];
foreach ($dirs as $dir) comprobar(mkdir($dir), 'No se pudo crear la carpeta temporal.');
$archivos = [];
try {
    foreach (['api/index.php', 'api/bootstrap.php', ...array_map(
        static fn($archivo) => substr($archivo, strlen($root) + 1),
        [...glob("$root/api/src/*.php"), ...glob("$root/api/routes/*.php")]
    )] as $archivo) {
        $archivos[] = "$fixture/$archivo";
        comprobar(copy("$root/$archivo", "$fixture/$archivo"), 'No se pudo copiar el código de prueba.');
    }
    $router = "$fixture/router.php";
    $archivos[] = $router;
    file_put_contents($router, <<<'PHP'
<?php
if (getenv('PERFIL_FIXTURE_PEER') === 'remoto') $_SERVER['REMOTE_ADDR'] = '192.0.2.10';
if (getenv('PERFIL_FIXTURE_ENV') === 'local') $_ENV['APP_ENV'] = 'local';
require __DIR__ . '/api/index.php';
PHP);
    $casos = [
        'Local autorizado' => [[], '', '/api/dashboard/resumen', true],
        'Producción explícita' => [['APP_ENV'=>'production']],
        'Producción en proceso con configuración efectiva local' => [['APP_ENV'=>'production','PERFIL_FIXTURE_ENV'=>'local']],
        'APP_ENV ausente' => [['APP_ENV'=>null]],
        'APP_ENV distinto de local' => [['APP_ENV'=>'staging']],
        'DB_HOST remoto' => [['DB_HOST'=>'192.0.2.20']],
        'DB_HOST ausente' => [['DB_HOST'=>null]],
        'FRONTEND_URL remoto' => [['FRONTEND_URL'=>'https://example.invalid']],
        'FRONTEND_URL ausente' => [['FRONTEND_URL'=>null]],
        'FRONTEND_URL ambigua' => [['FRONTEND_URL'=>'http://example.invalid@127.0.0.1']],
        'Forwarded' => [[], "Forwarded: for=127.0.0.1\r\n"],
        'X-Forwarded-Proto' => [[], "X-Forwarded-Proto: https\r\n"],
        'X-Forwarded-For' => [[], "X-Forwarded-For: 127.0.0.1\r\n"],
        'X-Real-IP' => [[], "X-Real-IP: 127.0.0.1\r\n"],
        'Peer remoto simulado en el router de prueba' => [['PERFIL_FIXTURE_PEER'=>'remoto']],
        'Host no loopback' => [[], "Host: example.invalid\r\n"],
        'Origin no loopback' => [[], "Origin: https://example.invalid\r\n"],
        'Bandera ausente' => [['GICOTEX_PERFIL_SQL_LOCAL'=>null]],
        'Bandera desactivada' => [['GICOTEX_PERFIL_SQL_LOCAL'=>'0']],
        'Ruta fuera de lista' => [[], '', '/api/auth/me'],
    ];
    $entorno = array_replace(getenv(), [
        'APP_ENV'=>'local', 'DB_HOST'=>'127.0.0.1', 'FRONTEND_URL'=>'http://127.0.0.1:8080',
        'GICOTEX_PERFIL_SQL_LOCAL'=>'1', 'PERFIL_FIXTURE_PEER'=>'', 'PERFIL_FIXTURE_ENV'=>'',
    ]);
    unset($entorno['PHP_CLI_SERVER_WORKERS']);
    $respuestaLocal = null;
    foreach ($casos as $caso => $parametros) {
        [$ajustes, $headers, $ruta, $activar] = $parametros + [[], '', '/api/dashboard/resumen', false];
        $env = array_filter(array_replace($entorno, $ajustes), static fn($v) => $v !== null);
        $resultado = solicitudPerfilHttp($fixture, $env, $headers, $ruta);
        comprobar(str_contains($resultado['respuesta'], 'Token requerido'), "$caso: respuesta pública inesperada.");
        if ($ruta === '/api/dashboard/resumen') {
            $respuestaLocal ??= $resultado['respuesta'];
            comprobar($resultado['respuesta'] === $respuestaLocal, "$caso: el JSON público cambió.");
        }
        comprobar(substr_count($resultado['log'], '[dashboard-sql-local]') === (int)$activar, "$caso: estado incorrecto del perfilador.");
        if ($activar) {
            $registro = $leerPerfil($resultado['log']);
            comprobar($registro['ruta'] === $ruta && $registro['estado'] === 401
                && !str_contains(json_encode($registro), 'parametro_no_perfilable'), 'El registro local excluye los parámetros de la URL.');
        }
        echo "OK $caso: " . ($activar ? 'activo' : 'apagado') . "\n";
    }

    $cgi = dirname(PHP_BINARY) . '/php-cgi' . (PHP_OS_FAMILY === 'Windows' ? '.exe' : '');
    $entrada = "$fixture/api/index.php";
    $servidor = $entorno + [
        'REQUEST_METHOD'=>'GET', 'SCRIPT_FILENAME'=>$entrada, 'SCRIPT_NAME'=>'/api/index.php',
        'REQUEST_URI'=>'/api/dashboard/resumen', 'REMOTE_ADDR'=>'127.0.0.1', 'HTTP_HOST'=>'127.0.0.1',
        'REDIRECT_STATUS'=>'1',
    ];
    $comandos = ['CLI' => [PHP_BINARY, '-r', '$_SERVER += getenv(); require $argv[1];', $entrada]];
    if (is_file($cgi)) $comandos['CGI'] = [$cgi, '-d', 'cgi.force_redirect=0'];
    else echo "OMITIDO CGI: binario php-cgi no disponible.\n";
    foreach ($comandos as $sapi => $comando) {
        $process = proc_open($comando, [0=>['pipe','r'], 1=>['pipe','w'], 2=>['pipe','w']], $pipes, $fixture, $servidor);
        comprobar(is_resource($process), "No se pudo iniciar $sapi.");
        fclose($pipes[0]);
        $salida = stream_get_contents($pipes[1]);
        $errores = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        comprobar(proc_close($process) === 0 && str_contains($salida, $respuestaLocal)
            && !str_contains($salida . $errores, '[dashboard-sql-local]'), "$sapi: perfil o JSON inesperado.");
        echo "OK $sapi: apagado\n";
    }
} finally {
    foreach ($archivos as $archivo) if (is_file($archivo)) unlink($archivo);
    foreach (array_reverse($dirs) as $dir) rmdir($dir);
}

function solicitudPerfilHttp(string $root, array $env, string $headers, string $ruta): array
{
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    comprobar(is_resource($socket), 'No se pudo reservar un puerto localhost.');
    $host = stream_socket_get_name($socket, false);
    fclose($socket);
    $logFile = tempnam(sys_get_temp_dir(), 'gicotex-perfil-');
    $server = proc_open([PHP_BINARY, '-S', $host, 'router.php'],
        [0 => ['pipe','r'], 1 => ['file', $logFile, 'a'], 2 => ['file', $logFile, 'a']], $pipes, $root, $env);
    comprobar(is_resource($server), 'No se pudo iniciar la API local.');
    fclose($pipes[0]);
    $get = static function (string $url, string $headers = ''): string {
        $context = stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 2, 'header' => $headers]]);
        for ($intento = 0; $intento < 20; $intento++) {
            $body = @file_get_contents($url, false, $context);
            if ($body !== false) return $body;
            usleep(25000);
        }
        throw new RuntimeException('La API local no respondió.');
    };
    try {
        $respuesta = $get("http://$host$ruta?dato=parametro_no_perfilable", $headers);
    } finally {
        proc_terminate($server);
        proc_close($server);
        $log = file_get_contents($logFile);
        unlink($logFile);
    }
    return ['respuesta'=>$respuesta, 'log'=>$log];
}
echo "OK perfil local PDO y API, con SQLite y solicitudes sin autenticación.\n";
