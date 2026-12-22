<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/api/bootstrap.php';

if (PHP_SAPI !== 'cli' || !in_array(env('DB_HOST'), ['localhost', '127.0.0.1', '::1'], true)) {
    exit("Esta prueba requiere PHP CLI y MariaDB local.\n");
}

if (($argv[1] ?? '') === '--softland') {
    try {
        $lector = new DevolucionesSoftlandService(new Database());
        $tipo = $argv[2] ?? 'FACTURA';
        $folio = $argv[3] ?? '';
        if (!in_array($tipo, ['FACTURA','GUIA'], true) || !ctype_digit($folio)) {
            throw new RuntimeException('Uso: php scripts/test_devoluciones.php --softland FACTURA|GUIA folio [bodega]', 422);
        }
        $doc = $lector->documento($tipo, $folio, $argv[4] ?? null);
        if (!$doc['nroint_origen'] || !$doc['lineas']) throw new RuntimeException('Documento sin identidad o líneas.', 422);
        echo "Softland READ ONLY: 1 comprobación correcta.\n";
        exit(0);
    } catch (Throwable $error) {
        echo 'Softland READ ONLY: ', $error->getMessage(), PHP_EOL;
        exit(1);
    }
}

$admin = (new Database())->mysql();
$schema = 'test_devoluciones_' . bin2hex(random_bytes(8));
$original = $_ENV['DB_NAME'] ?? null;
$creado = false;
$comprobaciones = 0;
$salida = 0;

function comprobar(bool $ok, string $caso): void
{
    global $comprobaciones;
    if (!$ok) throw new RuntimeException("Falló: $caso");
    $comprobaciones++;
}

function rechaza(int $codigo, callable $operacion, string $caso): void
{
    try {
        $operacion();
    } catch (RuntimeException $error) {
        comprobar($error->getCode() === $codigo, "$caso (HTTP {$error->getCode()})");
        return;
    }
    throw new RuntimeException("Falló: $caso aceptado indebidamente.");
}

function items(int $linea, mixed $cantidad, int $motivo): array
{
    return ['linea_origen' => $linea, 'cantidad_solicitada' => $cantidad, 'motivo_id' => $motivo];
}

function fisico(int $item, mixed $cantidad, bool $medir = false): array
{
    return ['items' => [['devolucion_item_id' => $item, 'cantidad' => $cantidad]
        + ($medir ? ['requiere_control_calidad'=>true] : [])]];
}

function dictamen(int $partida, mixed $documental, mixed $efectiva = null): array
{
    return ['recepcion_item_id'=>$partida, 'cantidad_documental_controlada'=>$documental, 'cantidad_efectiva'=>$efectiva ?? $documental, 'resultado'=>'CONFORME',
        'fecha_evaluacion'=>'2026-11-29', 'dictamen'=>'Dictamen de prueba local.'];
}

function fixtureDocumento(string $tipo, string $folio, ?string $bodega, ?int $nroInt = null): array
{
    $coincidencias = match ("$tipo:$folio") {
        'FACTURA:100' => [[101, '01'], [102, '02']],
        'FACTURA:101' => [[103, '01']],
        'FACTURA:110', 'FACTURA:111', 'FACTURA:112', 'FACTURA:113', 'FACTURA:114', 'FACTURA:115',
        'FACTURA:116', 'FACTURA:117', 'FACTURA:118', 'FACTURA:119', 'FACTURA:120', 'FACTURA:121', 'FACTURA:122',
        'FACTURA:123', 'FACTURA:124' => [[(int)$folio + 100, '01']],
        'GUIA:200', 'GUIA:201', 'GUIA:202', 'GUIA:203', 'GUIA:204', 'GUIA:205', 'GUIA:206' => [[(int)$folio + 500, '01']],
        'NOTA_CREDITO:500' => [[501, '01']],
        'GUIA_ENTRADA:701' => [[601, '102']],
        default => [],
    };
    $cantidadesGuia = match ($folio) {
        '200', '201' => ['195.0000'],
        '202', '203', '206' => ['10.0000', '5.0000'],
        default => ['10.0000'],
    };
    foreach ($coincidencias as [$identidad, $almacen]) {
        if (($bodega !== null && $bodega !== $almacen) || ($nroInt !== null && $nroInt !== $identidad)) continue;
        return [
            'tipo_documento_origen' => $tipo, 'tipo_softland' => ['FACTURA'=>'F','GUIA'=>'S','NOTA_CREDITO'=>'N','GUIA_ENTRADA'=>'E'][$tipo],
            'folio_origen' => $folio, 'nroint_origen' => $identidad, 'fecha_documento_origen' => '2026-11-24',
            'bodega_origen' => $almacen, 'rut_cliente' => '11.111.111-1', 'codaux_cliente' => '11111111',
            'cliente_nombre' => 'Cliente de prueba', 'codigo_vendedor' => $folio === '117' ? '99' : '09', 'vendedor_nombre' => 'Ventas prueba',
            'lineas' => $tipo === 'GUIA' ? array_map(
                static fn(int $n, string $cantidad): array => ['linea_origen'=>$n + 1, 'codigo_producto'=>'GUIA' . $n,
                    'descripcion_producto'=>'Producto de guía', 'unidad'=>'KG', 'cantidad_documento'=>$cantidad],
                array_keys($cantidadesGuia), $cantidadesGuia
            ) : [
                ['linea_origen'=>1,'codigo_producto'=>'DEMO1','descripcion_producto'=>'Producto 1',
                    'unidad'=>in_array($folio, ['120','123','124'], true) ? 'LT' : 'KG',
                    'cantidad_documento'=>match ($folio) { '116'=>'30.0000', '119','123'=>'40.0000', '120','124'=>'20.0000', default=>'10.0000' }],
                ['linea_origen'=>2,'codigo_producto'=>'DEMO1','descripcion_producto'=>'Producto repetido en otra línea','unidad'=>'KG','cantidad_documento'=>'25.0000'],
                ['linea_origen'=>3,'codigo_producto'=>'DEMO3','descripcion_producto'=>'Tercer producto','unidad'=>'KG','cantidad_documento'=>'8.0000'],
            ],
        ];
    }
    throw new RuntimeException('Documento no encontrado.', 404);
}

if (($argv[1] ?? '') === '--worker') {
    $nombre = $argv[2] ?? '';
    $folio = $argv[3] ?? '';
    $evaluar = preg_match('/^calidad:([1-9][0-9]*):([1-9][0-9]*):([78])$/D', $folio, $datos);
    if (!preg_match('/^test_devoluciones_[0-9a-f]{16}$/D', $nombre) || (!$evaluar && !in_array($folio, ['110','111','112'], true))) exit(2);
    $_ENV['DB_NAME'] = $nombre;
    $svc = new DevolucionesService(new Database(), 'fixtureDocumento');
    while (microtime(true) < (float)$argv[4]) usleep(5000);
    try {
        if ($evaluar) {
            $svc->evaluarCalidad(['id'=>(int)$datos[3],'area'=>'laboratorio'], (int)$datos[1], dictamen((int)$datos[2], 10));
            echo json_encode(['status'=>201]);
        } else {
            $fila = $svc->guardar(['id'=>1,'area'=>'facturacion','menus'=>[['codigo'=>'facturacion_devoluciones']]], [
                'documento'=>['tipo'=>'FACTURA','folio'=>$folio], 'items'=>[items(1, 6, 1)],
            ]);
            echo json_encode(['status'=>201,'numero'=>$fila['numero']]);
        }
    } catch (Throwable $error) {
        echo json_encode(['status'=>(int)$error->getCode()]);
    }
    exit;
}

function paralelos(string $schema, string ...$folios): array
{
    $inicio = (string)(microtime(true) + 0.6);
    $procesos = [];
    try {
        foreach ($folios as $folio) {
            $proc = proc_open([PHP_BINARY, __FILE__, '--worker', $schema, $folio, $inicio],
                [0=>['pipe','r'], 1=>['pipe','w'], 2=>['pipe','w']], $canales);
            if (!is_resource($proc)) throw new RuntimeException('No se pudo iniciar el trabajador de prueba.');
            fclose($canales[0]);
            $procesos[] = [$proc, $canales[1], $canales[2]];
        }
        $respuestas = [];
        foreach ($procesos as [$proc, $stdout, $stderr]) {
            $respuestas[] = json_decode(stream_get_contents($stdout), true, 512, JSON_THROW_ON_ERROR);
        }
        return $respuestas;
    } finally {
        foreach ($procesos as [$proc, $stdout, $stderr]) {
            fclose($stdout);
            fclose($stderr);
            proc_close($proc);
        }
    }
}

function peticion(string $base, string $ruta, ?string $token = null, array|string|null $envio = null, ?string $metodo = null): array
{
    $curl = curl_init($base . $ruta);
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER=>true, CURLOPT_CONNECTTIMEOUT_MS=>250, CURLOPT_TIMEOUT=>4, CURLOPT_PROXY=>'']);
    $cabeceras = $token !== null ? ['Authorization: Bearer ' . $token] : [];
    if (is_string($envio)) $cabeceras[] = 'Content-Type: application/json';
    if ($cabeceras) curl_setopt($curl, CURLOPT_HTTPHEADER, $cabeceras);
    if ($envio !== null) curl_setopt($curl, CURLOPT_POSTFIELDS, $envio);
    if ($metodo !== null) curl_setopt($curl, CURLOPT_CUSTOMREQUEST, $metodo);
    $body = curl_exec($curl);
    $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    curl_close($curl);
    return [$status, $body];
}

function probarEntornos(string $base, string $tokenSecret, string $config, PDO $pdo, int $id, string $adjunto): void
{
    global $comprobaciones;
    $pdo->exec("INSERT INTO usuario (id,nombre,email,area,is_admin) VALUES
        (9,'Gerencia prueba','gerencia@example.invalid','gerencia',0), (10,'Admin prueba','perfiladmin@example.invalid','admin',0),
        (11,'Admin sistema','sistema@example.invalid','otro',1), (12,'Área sin perfil','legacy@example.invalid','otro',0),
        (13,'Aerosoles prueba','aerosoles@example.invalid','aerosoles',0),
        (14,'Jefatura prueba','jefatura@example.invalid','jefatura_comercial',0);
        INSERT INTO usuario_vendedor VALUES (14,'09','C');
        INSERT INTO perfil (id,codigo,activo,nombre,descripcion) VALUES (2,'facturacion',1,'Facturación',''), (3,'ventas',1,'Ventas',''), (4,'administracion',1,'Administración',''),
        (5,'laboratorio',1,'Laboratorio',''), (6,'gerencia',1,'Gerencia',''), (7,'admin',1,'Admin','');
        INSERT INTO usuario_perfil VALUES (1,2,1),(2,3,1),(4,4,1),(7,5,1),(9,6,1),(10,7,1),(12,4,0);");

    $migracion = file_get_contents(dirname(__DIR__) . '/database/migrations/007_devoluciones_calidad_accesos_aditivos.sql');
    $pdo->exec($migracion);
    $pdo->exec("UPDATE menu SET nombre='Devoluciones personalizada' WHERE codigo='bodega_devoluciones';
        INSERT INTO perfil_menu SELECT 3,id,0 FROM menu WHERE codigo='facturacion_devoluciones';");
    $menusAntes = $pdo->query('SELECT * FROM menu ORDER BY id')->fetchAll();
    $permisosAntes = $pdo->query('SELECT * FROM perfil_menu ORDER BY perfil_id,menu_id')->fetchAll();
    $tablasOperativas = ['devolucion','devolucion_historial','devolucion_calidad_evaluacion','devolucion_correlativo'];
    $consultas = array_map(static fn(string $tabla): string => "SELECT * FROM $tabla ORDER BY 1", $tablasOperativas);
    $operacion = static fn(): array => array_map(static fn(string $sql): array => $pdo->query($sql)->fetchAll(), $consultas);
    $operacionAntes = $operacion();
    $pdo->exec(file_get_contents(dirname(__DIR__) . '/database/migrations/002_devoluciones_nucleo.sql'));
    $pdo->exec($migracion);
    comprobar($menusAntes === $pdo->query('SELECT * FROM menu ORDER BY id')->fetchAll(), 'migración respeta menús personalizados');
    comprobar($permisosAntes === $pdo->query('SELECT * FROM perfil_menu ORDER BY perfil_id,menu_id')->fetchAll(), 'migración conserva permisos previos incluso inactivos');
    comprobar($operacionAntes === $operacion(), 'reaplicar migraciones conserva expedientes, historiales, Calidad y correlativos');
    comprobar((int)$pdo->query("SELECT COUNT(*) FROM menu WHERE codigo LIKE '%_devoluciones'")->fetchColumn() === 4, 'cuatro entradas sin duplicados');

    $actores = [1=>'facturacion',2=>'ventas',3=>'bodega',4=>'administracion',7=>'laboratorio',9=>'gerencia',10=>'admin',11=>'is_admin',12=>'area_sin_perfil',13=>'aerosoles',14=>'jefatura_comercial'];
    $tokens = [];
    foreach ($actores as $usuario=>$perfil) {
        $tokens[$usuario] = Security::jwt_encode_session(['sub'=>$usuario], $tokenSecret);
    }
    $auth = str_replace('/api/devoluciones', '/api/auth', $base);
    $modo = $comprobaciones;
    $asignaciones = static function () use ($pdo): array {
        $filtro = "JOIN menu m ON m.id = acceso.menu_id WHERE m.codigo LIKE '%_devoluciones'";
        return [
            $pdo->query("SELECT acceso.* FROM perfil_menu acceso $filtro ORDER BY perfil_id, menu_id")->fetchAll(),
            $pdo->query("SELECT acceso.* FROM usuario_menu acceso $filtro ORDER BY usuario_id, menu_id")->fetchAll(),
        ];
    };
    $asignacionesAntes = $asignaciones();
    foreach (['local', 'production'] as $nombre) {
        file_put_contents($config, $nombre);
        $local = $nombre === 'local';
        foreach ($actores as $usuario=>$perfil) {
            $scope = in_array($perfil,['ventas','bodega','laboratorio'],true) ? $perfil : 'facturacion';
            $admitido = $local && !in_array($usuario,[10,12,13],true);
            comprobar(peticion($base, '/contexto?scope=' . $scope, $tokens[$usuario])[0] === ($admitido ? 200 : 403), "$nombre contexto $perfil");
            foreach (['facturacion','ventas','bodega','laboratorio'] as $entrada) {
                comprobar(peticion($base, '/?scope=' . $entrada, $tokens[$usuario])[0] === ($admitido ? 200 : 403),
                    "$nombre bandeja $entrada para $perfil");
            }
            [$status, $body] = peticion($auth, '/me', $tokens[$usuario]);
            $respuesta = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
            $filtrar = static fn(array $menus): array => array_filter($menus, [DevolucionesAccess::class,'esMenu']);
            $catalogoDevoluciones = array_column($filtrar($respuesta['allMenus']), 'codigo');
            sort($catalogoDevoluciones);
            $efectivos = array_column($filtrar($respuesta['user']['menus']), 'codigo');
            sort($efectivos);
            comprobar($status === 200 && $respuesta['user']['devoluciones_habilitada'] === $local
                && ($local || $efectivos === [])
                && $catalogoDevoluciones === ['bodega_devoluciones', 'facturacion_devoluciones', 'laboratorio_devoluciones', 'ventas_devoluciones']
                && (bool)$filtrar($respuesta['user']['menus_directos']) === ($local && $usuario === 1), "$nombre menús $perfil (HTTP $status)");
            comprobar(in_array('general', array_column($respuesta['allMenus'], 'codigo'), true), "$nombre conserva menú ajeno para $perfil");
        }
        if ($local) {
            foreach ([2, 7, 9, 12] as $usuario) {
                comprobar(peticion($base, '/?scope=facturacion', $tokens[$usuario], '{}')[0] === 403,
                    "local conserva la autorización de creación para {$actores[$usuario]}");
            }
            comprobar(peticion($base,'/',$tokens[3],'{}')[0] === 422,
                'Bodega puede iniciar la creación, con validación de datos obligatorios');
            foreach ([1, 2, 3, 12] as $usuario) {
                comprobar(peticion($base, "/$id/acciones/evaluar?scope=laboratorio", $tokens[$usuario], '{}')[0] === 403,
                    "local conserva la autorización de Calidad para {$actores[$usuario]}");
            }
            comprobar(peticion($base, '/contexto?scope=invalido', $tokens[1])[0] === 200,
                'El ámbito efectivo se calcula a partir de la sesión autenticada');
            foreach (['', '?scope=ventas', '?scope=facturacion', '?scope=bodega', '?scope=laboratorio'] as $seleccion) {
                [$status, $body] = peticion($base, '/' . $seleccion, $tokens[14]);
                $bandeja = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
                comprobar($status === 200 && in_array($id,array_column($bandeja['datos'],'id')),
                    "Jefatura tiene consulta comercial sin ampliar su perfil por URL ($seleccion)");
                comprobar(peticion($base,$adjunto.$seleccion,$tokens[14])[0] === 404,
                    "La consulta comercial de Jefatura preserva la reserva de archivos ($seleccion)");
                comprobar(peticion($base, "/$id/acciones/regularizar".$seleccion,$tokens[14],'{}')[0]===403,
                    "Jefatura no puede regularizar expedientes ($seleccion)");
            }
        }
        foreach ($local ? [] : [1, 11, 14] as $usuario) {
            foreach ([
                '/estadisticas',
                '/estadisticas/exportacion',
                '/catalogo-recepcion',
                '/recepciones-previas',
                '/permiso-reapertura'
            ] as $rutaNueva) {
                comprobar(
                    peticion($base, $rutaNueva, $tokens[$usuario])[0] === 403,
                    "$nombre deniega nueva ruta GET $rutaNueva a {$actores[$usuario]}"
                );
            }
            foreach ([
                '/permiso-reapertura',
                "/$id/acciones/reabrir",
                "/$id/acciones/regularizar"
            ] as $rutaNueva) {
                comprobar(
                    peticion($base, $rutaNueva, $tokens[$usuario], '{}')[0] === 403,
                    "$nombre deniega nueva ruta POST $rutaNueva a {$actores[$usuario]}"
                );
            }
            foreach (['/','/catalogos','/documentos',"/$id","/$id/historial","/$id/recepciones","/$id/movimientos",
                "/$id/resoluciones","/$id/adjuntos",$adjunto,'/?scope=ventas','/?scope=bodega','/?scope=laboratorio','/?scope=facturacion',
                '/contexto?scope=invalido'] as $ruta) {
                comprobar(peticion($base, $ruta, $tokens[$usuario])[0] === 403, "$nombre deniega GET $ruta a {$actores[$usuario]}");
            }
            foreach (['asignar','respaldos','respaldos/1/responder','revisar','autorizar','rechazar','anular','recepciones',
                'movimientos','resolucion','cerrar','adjuntos','calidad'] as $accion) {
                comprobar(peticion($base, "/$id/$accion", $tokens[$usuario], '{}')[0] === 403, "$nombre deniega POST $accion a {$actores[$usuario]}");
            }
            comprobar(peticion($base, '/', $tokens[$usuario], '{}')[0] === 403, "$nombre deniega POST de creación a {$actores[$usuario]}");
            foreach (['PUT','PATCH'] as $metodo) {
                comprobar(peticion($base, "/$id", $tokens[$usuario], '{}', $metodo)[0] === 403, "$nombre deniega $metodo a {$actores[$usuario]}");
            }
        }
        echo $nombre, ': ', $comprobaciones - $modo, " comprobaciones de acceso correctas.\n";
        $modo = $comprobaciones;
    }
    $soloDevoluciones = static fn(array $menus): array => array_values(array_filter($menus, [DevolucionesAccess::class,'esMenu']));
    comprobar($soloDevoluciones($menusAntes) === $soloDevoluciones($pdo->query('SELECT * FROM menu ORDER BY id')->fetchAll()),
        'el bloqueo conserva las entradas de Devoluciones en el catálogo almacenado');
    comprobar($asignacionesAntes === $asignaciones(),
        'el bloqueo conserva las asignaciones de perfil y los permisos directos');
    comprobar($operacionAntes === $operacion(), 'las solicitudes rechazadas no modifican expedientes');
}

function probarHttp(string $schema, PDO $pdo, int $id, int $itemId): void
{
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    if (!$socket) throw new RuntimeException('No se pudo reservar un puerto local para la prueba HTTP.');
    $host = stream_socket_get_name($socket, false);
    fclose($socket);
    $base = 'http://' . $host . '/api/devoluciones';
    $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . $schema;
    if (!mkdir($dir, 0700)) throw new RuntimeException('No se pudo crear la carpeta temporal de prueba.');
    $router = $dir . DIRECTORY_SEPARATOR . 'router.php';
    $storage = $dir . DIRECTORY_SEPARATOR . 'adjuntos';
    $config = $dir . DIRECTORY_SEPARATOR . 'entorno.txt';
    $bootstrap = var_export(dirname(__DIR__) . '/api/bootstrap.php', true);
    $servidor = null;
    try {
        file_put_contents($router, "<?php require $bootstrap; " . <<<'PHP'
            $_ENV['DB_NAME'] = (string)getenv('DEV_TEST_SCHEMA');
            $_ENV['JWT_SECRET'] = (string)getenv('DEV_TEST_JWT');
            $_ENV['DEVOLUCIONES_STORAGE_DIR'] = (string)getenv('DEV_TEST_STORAGE');
            $_ENV['SOFTLAND_DB_HOST'] = '';
            $entorno = (string)getenv('DEV_TEST_ENV_FILE');
            $_ENV['APP_ENV'] = is_file($entorno) ? file_get_contents($entorno) : '';
            $_ENV['NODE_ENV'] = 'development';
            $_ENV['FRONTEND_URL'] = 'http://localhost:8000';
            $_ENV['DEVOLUCIONES_ALLOWED_PROFILES'] = 'administracion,admin,facturacion';
            (new ApiApplication())->run();
            PHP);
        $secret = bin2hex(random_bytes(32));
        $env = array_replace(getenv(), ['DEV_TEST_SCHEMA'=>$schema, 'DEV_TEST_JWT'=>$secret, 'DEV_TEST_STORAGE'=>$storage, 'DEV_TEST_ENV_FILE'=>$config]);
        $servidor = proc_open([PHP_BINARY, '-d', 'upload_tmp_dir=' . $dir, '-d', 'display_errors=0', '-S', $host, $router], [
            0=>['pipe','r'], 1=>['file', $dir . '/http.out', 'w'], 2=>['file', $dir . '/http.err', 'w'],
        ], $canales, null, $env);
        if (!is_resource($servidor)) throw new RuntimeException('No se pudo iniciar el servidor HTTP local de prueba.');
        fclose($canales[0]);
        $status = 0;
        for ($i = 0; $i < 40 && !$status; $i++) {
            [$status] = peticion($base, '/catalogos');
            if (!$status) usleep(50000);
        }
        comprobar($status === 401, 'ruta API exige autenticación');
        $token = Security::jwt_encode_session(['sub'=>1], $secret);
        $pdo->exec(file_get_contents(dirname(__DIR__) . '/database/migrations/crear_menu_facturacion_control_muestras.sql'));
        comprobar(peticion($base, '/contexto?scope=facturacion', $token)[0] === 403, 'API bloquea un entorno sin APP_ENV explícito');
        file_put_contents($config, 'local');
        comprobar(peticion($base, '/contexto?scope=facturacion', $token)[0] === 200, 'API local habilita Facturación sin permiso específico');
        file_put_contents($config, 'production');
        $pdo->exec("INSERT INTO usuario_menu SELECT 1,id,1 FROM menu WHERE codigo='facturacion_devoluciones'");
        $png = dirname(__DIR__) . '/src/assets/images/Isotipo-TEXPRO_fondo_blanco.png';
        [$status] = peticion($base, "/$id/adjuntos", $token, [
            'contexto'=>'ITEM','devolucion_item_id'=>(string)$itemId, 'archivo'=>new CURLFile($png, 'image/png', 'respaldo.png'),
        ]);
        comprobar($status === 403 && !is_dir($storage), 'el bloqueo rechaza el multipart sin guardar archivos');
        probarEntornos($base, $secret, $config, $pdo, $id, "/$id/adjuntos/1");
    } finally {
        if (is_resource($servidor)) {
            proc_terminate($servidor);
            proc_close($servidor);
        }
        foreach (glob($storage . DIRECTORY_SEPARATOR . '*.bin') ?: [] as $archivo) unlink($archivo);
        if (is_dir($storage)) rmdir($storage);
        foreach ([$router, $config, $dir . '/http.out', $dir . '/http.err'] as $archivo) if (is_file($archivo)) unlink($archivo);
        rmdir($dir);
    }
}

try {
    $admin->exec("CREATE DATABASE `$schema` CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci");
    $creado = true;
    $_ENV['DB_NAME'] = $schema;
    $db = new Database();
    $pdo = $db->mysql();
    $pdo->exec("CREATE TABLE usuario (
        id BIGINT PRIMARY KEY, nombre VARCHAR(150), email VARCHAR(254), area VARCHAR(40),
        is_active TINYINT NOT NULL DEFAULT 1, is_admin TINYINT NOT NULL DEFAULT 0
    ) ENGINE=InnoDB;
    CREATE TABLE perfil (id INT AUTO_INCREMENT PRIMARY KEY, codigo VARCHAR(40) UNIQUE, activo TINYINT, nombre VARCHAR(100),
        descripcion VARCHAR(150), area VARCHAR(40), es_base TINYINT NOT NULL DEFAULT 0);
    CREATE TABLE usuario_perfil (usuario_id BIGINT, perfil_id INT, activo TINYINT);
    CREATE TABLE usuario_vendedor (usuario_id BIGINT, cod_vendedor VARCHAR(30), tipo CHAR(1));
    CREATE TABLE menu (id INT AUTO_INCREMENT PRIMARY KEY, codigo VARCHAR(60) UNIQUE, nombre VARCHAR(100), url VARCHAR(255), icono VARCHAR(100),
        grupo VARCHAR(50), orden INT, activo TINYINT);
    CREATE TABLE usuario_menu (usuario_id BIGINT, menu_id INT, activo TINYINT);
    CREATE TABLE perfil_menu (perfil_id INT, menu_id INT, activo TINYINT, PRIMARY KEY (perfil_id,menu_id));
    INSERT INTO usuario (id,nombre,email,area) VALUES
        (1,'Facturación prueba','facturacion@example.invalid','facturacion'),
        (2,'Ventas prueba','ventas@example.invalid','ventas'),
        (3,'Bodega prueba','bodega@example.invalid',''),
        (4,'Administración prueba','admin@example.invalid','administracion'),
        (5,'Ventas ajeno','ajeno@example.invalid','ventas'),
        (6,'Ejecutivo prueba','ejecutivo@example.invalid','facturacion'),
        (7,'Laboratorio prueba','laboratorio@example.invalid','laboratorio'),
        (8,'Laboratorio alterno','laboratorio2@example.invalid','laboratorio');
    INSERT INTO perfil (id,codigo,activo,nombre,descripcion) VALUES (1,'bodega',1,'Bodega','Perfil de prueba');
    INSERT INTO usuario_perfil VALUES (3,1,1);
    INSERT INTO usuario_vendedor VALUES (2,'09','P'), (5,'99','P');");
    $migrations = dirname(__DIR__) . '/database/migrations/';
    $catalogos = file_get_contents($migrations . '001_devoluciones_catalogos.sql');
    $catalogosAditivos = file_get_contents($migrations . '006_devoluciones_catalogos_aditivos.sql');
    $pdo->exec($catalogosAditivos);
    comprobar((int)$pdo->query("SELECT COUNT(*) FROM devolucion_motivo")->fetchColumn() === 6, 'migración aditiva crea los catálogos en esquema nuevo');
    $pdo->exec($catalogos);
    $pdo->exec(file_get_contents($migrations . '002_devoluciones_nucleo.sql'));
    $pdo->exec($catalogos);
    $tablas = $pdo->query("SHOW TABLES LIKE 'devolucion%'")->fetchAll(PDO::FETCH_COLUMN);
    comprobar(count($tablas) === 17, '17 tablas en MariaDB y seeds reaplicables');
    // Columnas que necesita el contrato HTTP sobre el fixture legado de la suite.
    $pdo->exec("CREATE TABLE usuario_permiso (id BIGINT PRIMARY KEY AUTO_INCREMENT, usuario_id BIGINT, permiso VARCHAR(100));
        ALTER TABLE devolucion ADD recepcion_finalizada_en DATETIME NULL;
        ALTER TABLE devolucion_recepcion_item ADD destino_inicial_id INT UNSIGNED NULL;
        ALTER TABLE devolucion_movimiento ADD tipo_operacion VARCHAR(30) NULL, ADD confirmado_en DATETIME NULL,
            ADD estado_verificacion VARCHAR(15) NOT NULL DEFAULT 'PENDIENTE';
        ALTER TABLE devolucion_resolucion ADD estado_verificacion VARCHAR(15) NOT NULL DEFAULT 'PENDIENTE';
        CREATE TABLE devolucion_documento_imputacion (id BIGINT PRIMARY KEY, devolucion_item_id BIGINT, cantidad_operacion DECIMAL(15,4));
        CREATE TABLE devolucion_clasificacion (id BIGINT PRIMARY KEY, recepcion_item_id BIGINT, destino_fisico_id INT, estado VARCHAR(15));
        ALTER TABLE devolucion_adjunto ADD categoria_acceso VARCHAR(30) NULL;");
    $pdo->exec("UPDATE devolucion_motivo SET nombre='Etiqueta personalizada', activo=0 WHERE codigo='DEV01';");
    $motivosAntes = $pdo->query('SELECT * FROM devolucion_motivo ORDER BY id')->fetchAll();
    $pdo->exec($catalogosAditivos);
    $pdo->exec($catalogosAditivos);
    comprobar($motivosAntes === $pdo->query('SELECT * FROM devolucion_motivo ORDER BY id')->fetchAll(), 'catálogos aditivos conservan registros personalizados');
    $pdo->exec($catalogos);
    $pdo->exec("UPDATE devolucion_motivo SET activo=1 WHERE codigo='DEV01';");
    $pdo->exec(file_get_contents($migrations . '007_devoluciones_calidad_accesos_aditivos.sql'));
    $migracionCalidad = file_get_contents($migrations . '005_devoluciones_control_calidad.sql');
    $pdo->exec($migracionCalidad);
    $pdo->exec($migracionCalidad);
    comprobar(count($pdo->query("SHOW TABLES LIKE 'devolucion_calidad_evaluacion'")->fetchAll()) === 1, 'migración de Calidad reaplicable');

    $service = new DevolucionesService($db, 'fixtureDocumento', static function (string $evento) use ($pdo): void {
        if ($pdo->inTransaction()) throw new Error('Notificación dentro de transacción.');
        if ($evento === 'RESPALDO_SOLICITADO') throw new RuntimeException('Falla de notificación simulada.');
    });
    $fact = ['id'=>1,'nombre'=>'Facturación prueba','area'=>'facturacion','menus'=>[['codigo'=>'facturacion_devoluciones']]];
    foreach (['facturacion', 'Facturación'] as $areaFacturacion) {
        $sinMenu = ['id'=>1,'area'=>$areaFacturacion];
        comprobar($service->validarScope($sinMenu, 'facturacion') === 'facturacion', 'Facturación local entra sin menú específico');
        comprobar($service->validarScope($sinMenu, null) === null, 'El scope es opcional en local');
        comprobar($service->validarScope($sinMenu + ['menus'=>$fact['menus']], 'facturacion') === 'facturacion',
            'Facturación con permiso explícito puede entrar');
    }
    $ventas = ['id'=>2,'nombre'=>'Ventas prueba','area'=>'ventas','vendedores'=>[['cod_vendedor'=>'09']]];
    $ajeno = ['id'=>5,'nombre'=>'Ventas ajeno','area'=>'ventas','vendedores'=>[['cod_vendedor'=>'99']]];
    $bodega = ['id'=>3,'nombre'=>'Bodega prueba','perfiles'=>[['codigo'=>'bodega']]];
    $lab = ['id'=>7,'nombre'=>'Laboratorio prueba','area'=>'laboratorio'];
    $administracion = ['id'=>4,'nombre'=>'Administración prueba','area'=>'administracion'];
    $catalogos = $service->catalogos($fact);
    $motivos = array_column($catalogos['motivos'], null, 'codigo');
    $destinos = array_column($catalogos['destinos'], null, 'codigo');
    $resoluciones = array_column($catalogos['resoluciones'], null, 'codigo');
    comprobar(count($motivos) === 6 && count($catalogos['responsabilidades']) === 4, 'catálogos de motivos y responsabilidades');
    comprobar((int)$motivos['DEV06']['requiere_calidad_default'] === 1 && !(int)$motivos['DEV01']['requiere_calidad_default'], 'DEV06 activa Calidad');
    comprobar((int)$destinos['PNC']['bloquea_venta'] === 1 && (int)$destinos['PNC']['requiere_calidad'] === 1 && isset($destinos['DISPOSICION']), 'catálogo PNC y Disposición');
    comprobar(!$resoluciones['ANULAR_GUIA']['requiere_documento'] && !$resoluciones['ANULAR_GUIA']['aplica_factura']
        && $resoluciones['REENVIO']['aplica_factura'] && $resoluciones['REENVIO']['aplica_guia'], 'contrato de resoluciones');
    $m1 = (int)$motivos['DEV01']['id'];
    $m6 = (int)$motivos['DEV06']['id'];

    $factura = ['tipo'=>'FACTURA','folio'=>'100'];
    $guia = ['tipo'=>'GUIA','folio'=>'200'];
    comprobar($service->buscar($fact, $factura)['nroint_origen'] === 101, 'factura por primera coincidencia');
    comprobar($service->buscar($fact, $factura + ['bodega'=>'02'])['nroint_origen'] === 102, 'factura refinada por bodega');
    comprobar($service->buscar($fact, $guia)['tipo_softland'] === 'S', 'guía');
    rechaza(404, fn() => $service->buscar($fact, ['tipo'=>'GUIA','folio'=>'999']), 'folio inexistente');
    rechaza(401, fn() => $service->catalogos([]), 'autenticación');
    rechaza(403, fn() => $service->guardar($ventas, []), 'Ventas no crea expediente');
    rechaza(422, fn() => $service->guardar($fact, ['documento'=>$factura,'items'=>[items(1, 0, $m1)]]), 'cantidad cero');
    $a = $service->guardar($fact, [
        'documento'=>$factura, 'items'=>[items(1, 10, $m1),items(2, '2.5000', $m6)],
        'estado_comercial'=>'CERRADA', 'creado_por_usuario_id'=>5,
    ]);
    $id = (int)$a['id'];
    comprobar($a['numero'] === 'DEV-' . date('Y') . '-000001', 'primer correlativo y rollback previo');
    comprobar($a['estado_comercial'] === 'BORRADOR' && (int)$a['creado_por_usuario_id'] === 1, 'estado y autor vienen del servidor');
    comprobar((int)$a['nroint_origen'] === 101 && $a['cliente_nombre'] === 'Cliente de prueba', 'snapshot persistido');
    comprobar(count($a['items']) === 2 && $a['items'][1]['cantidad_solicitada'] === '2.5000'
        && (int)$a['items'][1]['requiere_calidad'] === 1, 'múltiples líneas, motivos distintos y devolución parcial');
    comprobar($service->buscar($fact, $factura)['lineas'][0]['cantidad_disponible'] === '0.0000', 'búsqueda muestra saldo consumido');
    comprobar($service->buscar($fact, ['devolucion_id'=>$id])['lineas'][0]['cantidad_disponible'] === '10.0000', 'edición no resta su propia reserva');
    comprobar($service->contexto($fact)['puede_crear'] && !$service->contexto($ventas)['puede_crear']
        && count($service->contexto($administracion)['ejecutivos']) === 2, 'contexto expone creación y ejecutivos autorizados');
    comprobar(in_array('editar_borrador', $service->consultar($fact, $id)['acciones_permitidas'], true), 'borrador editable en Facturación');
    rechaza(409, fn() => $service->guardar($fact, ['documento'=>$factura,'items'=>[items(1, 1, $m1)]]), 'sobredevolución histórica');
    rechaza(409, fn() => $service->guardar($fact, ['documento'=>$factura,'items'=>[items(2, 23, $m1)]]), 'saldo de una línea parcial');
    $otro = $service->guardar($fact, ['documento'=>$factura+['bodega'=>'02'],'items'=>[items(1, 1, $m1)]]);
    comprobar($otro['numero'] === 'DEV-' . date('Y') . '-000002', 'segundo correlativo sin consumir números por errores');
    $otroId = (int)$otro['id'];
    $otroItem = (int)$otro['items'][0]['id'];
    rechaza(409, fn() => $service->comercial($fact, $id, 'autorizar', []), 'transición inválida');
    rechaza(422, fn() => $service->comercial($fact, $otroId, 'rechazar', []), 'rechazo exige motivo');
    comprobar($service->comercial($fact, $otroId, 'rechazar', ['motivo'=>'Documento incorrecto'])['motivo_rechazo'] === 'Documento incorrecto', 'rechazo auditable');
    $rechazado = $service->consultar($fact, $otroId)['proceso'];
    comprobar($rechazado['acciones_actuales'] === [] && array_column($rechazado['etapas'], 'estado', 'codigo')['AUTORIZACION'] === 'RECHAZADA',
        'rechazo queda como etapa terminal');
    $reutilizado = $service->guardar($fact, ['documento'=>$factura+['bodega'=>'02'],'items'=>[items(1, 10, $m1)]]);
    comprobar($reutilizado['estado_comercial'] === 'BORRADOR', 'rechazado no consume saldo');
    $service->comercial($fact, (int)$reutilizado['id'], 'anular', ['motivo'=>'Prueba']);
    $cancelado = $service->consultar($fact, (int)$reutilizado['id'])['proceso'];
    comprobar($cancelado['siguiente_accion'] === null && array_column($cancelado['etapas'], 'estado', 'codigo')['AUTORIZACION'] === 'ANULADA',
        'anulación del DEV termina el proceso');
    $reutilizado = $service->guardar($fact, ['documento'=>$factura+['bodega'=>'02'],'items'=>[items(1, 10, $m1)]]);
    comprobar($reutilizado['estado_comercial'] === 'BORRADOR', 'anulado tampoco consume saldo');
    $editado = $service->guardar($fact, ['items'=>[items(1, 10, $m1),items(2, '2.5000', $m6)],'observaciones'=>'Revisado'], $id);
    comprobar($editado['numero'] === $a['numero'] && $editado['observaciones'] === 'Revisado' && $editado['items'][0]['id'] === $a['items'][0]['id'], 'edición conserva identidad');
    comprobar((int)$service->asignar($administracion, $id, ['ejecutivo_usuario_id'=>6])['ejecutivo_usuario_id'] === 6, 'asignación por Administración');

    $r = $service->solicitarRespaldo($fact, $id, ['motivo_solicitud'=>'Confirmar datos','fecha_limite'=>'2026-12-30']);
    $rid = (int)$r['respaldo_id'];
    comprobar($r['estado_comercial'] === 'PENDIENTE_RESPALDO' && (int)$r['responsable_usuario_id'] === 2, 'respaldo solicitado al vendedor relacionado');
    comprobar($pdo->query("SELECT estado FROM devolucion_email_log WHERE evento='RESPALDO_SOLICITADO' AND devolucion_id=$id")->fetchColumn() === 'ERROR', 'falla de notificación posterior al commit');
    comprobar($service->consultar($fact, $id)['estado_comercial'] === 'PENDIENTE_RESPALDO', 'falla conserva negocio');
    rechaza(403, fn() => $service->gestionarRespaldo($ajeno, $id, $rid, 'responder', ['respuesta'=>'No']), 'otro vendedor no responde');
    $pendientesVentas = ['scope'=>'ventas','estado_comercial'=>'PENDIENTE_RESPALDO'];
    comprobar(count($service->listar($ventas, $pendientesVentas)) === 1 && !$service->listar($ajeno, $pendientesVentas), 'listado de respaldos limitado al vendedor');
    comprobar($service->consultar($ventas, $id, 'detalle', 'ventas')['areas_pendientes'] === ['VENTAS'], 'respaldo solicitado deja gestión en Ventas');
    comprobar($service->resumen($ventas, ['cliente_nombre'=>'prueba','vendedor_nombre'=>'Ventas'])['respaldo'] === 1
        && $service->resumen($ajeno, [])['total'] === 0, 'resumen aplica filtros y acceso de vendedores');
    $vistaVendedor = $service->consultar($ventas, $id);
    comprobar($vistaVendedor['respaldos'][0]['acciones_permitidas'] === ['responder','adjuntar']
        && !in_array('autorizar', $vistaVendedor['acciones_permitidas'], true), 'vendedor puede responder y adjuntar sin autorización comercial');
    comprobar($vistaVendedor['proceso']['acciones_actuales'][0]['codigo'] === 'RESPALDO_VENTAS'
        && $vistaVendedor['proceso']['acciones_actuales'][0]['area'] === 'VENTAS'
        && $vistaVendedor['proceso']['siguiente_accion']['codigo'] === 'AUTORIZACION'
        && $vistaVendedor['proceso']['acciones_actuales'][0]['corresponde_al_usuario'], 'respaldo activo en Ventas y autorización como próximo paso');
    $respuesta = $service->gestionarRespaldo($ventas, $id, $rid, 'responder', ['respuesta'=>'Confirmado']);
    comprobar($respuesta['estado_comercial'] === 'EN_REVISION' && (int)$respuesta['responsable_usuario_id'] === 6, 'respaldo vuelve al ejecutivo');
    $proceso = $service->consultar($fact, $id)['proceso'];
    comprobar(array_column($proceso['etapas'], 'estado', 'codigo')['RESPALDO_VENTAS'] === 'COMPLETADA'
        && $proceso['acciones_actuales'][0]['codigo'] === 'AUTORIZACION', 'respuesta de Ventas completa respaldo y habilita autorización');
    $service->gestionarRespaldo($fact, $id, $rid, 'validar', []);
    comprobar($service->resumen($ventas, ['scope'=>'ventas'])['respondidos'] === 1, 'Ventas conserva trazabilidad del respaldo respondido');
    comprobar($service->consultar($fact, $id)['respaldos'][0]['estado'] === 'VALIDADO', 'respaldo validado');
    $autorizado = $service->comercial($fact, $id, 'autorizar', []);
    comprobar($autorizado['estado_fisico'] === 'NO_RECIBIDO' && $autorizado['estado_comercial'] === 'AUTORIZADA', 'autorización independiente del físico');
    comprobar($service->consultar($bodega, $id, 'detalle', 'bodega')['areas_pendientes'] === ['BODEGA'], 'autorizada sin recibir deja gestión en Bodega');
    comprobar($service->consultar($bodega, $id)['proceso']['acciones_actuales'][0]['codigo'] === 'RECEPCION', 'recepción es el paso activo tras autorizar');
    rechaza(403, fn() => $service->consultar($lab, $id, 'detalle', 'laboratorio'), 'motivo de Calidad sin movimiento PNC no da visibilidad a Laboratorio');

    $nc = ['resolucion_tipo_id'=>$resoluciones['NOTA_CREDITO']['id'],'resolucion_documento_folio'=>'500','resolucion_fuente'=>'SOFTLAND'];
    $i1 = (int)$a['items'][0]['id'];
    $i2 = (int)$a['items'][1]['id'];
    rechaza(409, fn() => $service->resolver($fact, $id, $nc + fisico($i1, 1)), 'NC antes de recepción');
    rechaza(403, fn() => $service->recibir($fact, $id, fisico($i1, 1)), 'Facturación no realiza recepción física');
    rechaza(422, fn() => $service->recibir($bodega, $id, fisico($otroItem, 1)), 'ítem ajeno');
    rechaza(422, fn() => $service->recibir($bodega, $id, fisico($i1, 4) + ['relacion_entrega'=>'da']), 'recepción rechaza relación de texto libre');
    $parcial = $service->recibir($bodega, $id, fisico($i1, 4));
    comprobar($parcial['estado_fisico'] === 'RECEPCION_PARCIAL', 'recepción 4 de 10');
    $vistaParcial = $service->consultar($bodega, $id);
    comprobar($vistaParcial['proceso']['acciones_actuales'][0]['codigo'] === 'RECEPCION'
        && array_column($vistaParcial['proceso']['etapas'], 'estado', 'codigo')['RECEPCION'] === 'PARCIAL', 'recepción parcial mantiene el paso actual en Bodega');
    comprobar($vistaParcial['items'][0]['pendiente_recepcion'] === '6.0000' && $vistaParcial['items'][0]['disponible_movimiento'] === '4.0000'
        && in_array('registrar_movimiento', $vistaParcial['acciones_permitidas'], true), 'saldos de Bodega derivados desde el expediente');
    rechaza(409, fn() => $service->resolver($fact, $id, $nc + fisico($i1, 5)), 'NC por más de las 4 unidades recibidas');
    $ncParcial = $service->resolver($fact, $id, $nc + fisico($i1, 4));
    comprobar($ncParcial['resolucion']['documento_nroint'] == 501 && $ncParcial['estado_comercial'] === 'AUTORIZADA'
        && $ncParcial['resolucion']['items'][0]['cantidad'] === '4.0000', 'NC parcial por 4 con resto pendiente');
    comprobar($service->consultar($fact, $id)['items'][0]['disponible_resolucion'] === '0.0000', 'detalle descuenta cantidades resueltas');
    $ncManual = array_replace($nc, ['resolucion_documento_folio'=>'501','resolucion_fuente'=>'MANUAL']);
    rechaza(409, fn() => $service->resolver($fact, $id, $ncManual + fisico($i1, 1)), 'no se puede resolver una unidad adicional sin recepción');
    $completo = $service->recibir($bodega, $id, ['items'=>[
        ['devolucion_item_id'=>$i1,'cantidad'=>6], ['devolucion_item_id'=>$i2,'cantidad'=>'2.5000','lote'=>'LOTE-1'],
    ]]);
    comprobar($completo['estado_fisico'] === 'RECIBIDO' && count($service->consultar($bodega, $id, 'recepciones')) === 2, 'segunda recepción y totales');
    rechaza(409, fn() => $service->recibir($bodega, $id, fisico($i1, 1)), 'no admite recibir 11 de 10');
    $solucionCompleta = $service->resolver($fact, $id, $ncManual + ['items'=>[
        ['devolucion_item_id'=>$i1,'cantidad'=>6], ['devolucion_item_id'=>$i2,'cantidad'=>'2.5000'],
    ]]);
    comprobar($solucionCompleta['estado_comercial'] === 'RESUELTA' && count($solucionCompleta['resolucion']['items']) === 2,
        'NC cubre dos ítems bajo el mismo documento, sin esperar Calidad');
    rechaza(409, fn() => $service->cerrar($fact, $id), 'cierre sin movimientos');

    $bod102 = ['destino_fisico_id'=>$destinos['BOD102']['id']];
    $pnc = ['destino_fisico_id'=>$destinos['PNC']['id']];
    rechaza(422, fn() => $service->mover($bodega, $id, $bod102 + fisico($i1, 4)), 'BOD102 exige guía de entrada');
    rechaza(422, fn() => $service->mover($bodega, $id, $pnc + fisico($i1, 6)), 'PNC exige guía de entrada');
    rechaza(422, fn() => $service->mover($bodega, $id, $pnc + ['documento_folio'=>'702'] + fisico($i1, 6)), 'PNC exige bodega de destino explícita');
    $service->mover($bodega, $id, $bod102 + ['documento_folio'=>'701','fuente_documento'=>'SOFTLAND'] + fisico($i1, 4));
    rechaza(409, fn() => $service->mover($bodega, $id, $pnc + ['documento_folio'=>'702','bodega_destino'=>'99'] + fisico($i1, 7)), 'cantidad movida no supera recibida');
    $derivado = $service->mover($bodega, $id, $pnc + ['documento_folio'=>'702','bodega_destino'=>'99','items'=>[
        ['devolucion_item_id'=>$i1,'cantidad'=>6], ['devolucion_item_id'=>$i2,'cantidad'=>'2.5000'],
    ]]);
    $movimientos = $service->consultar($fact, $id, 'movimientos');
    comprobar($derivado['estado_fisico'] === 'DERIVADO' && array_column($movimientos,'documento_folio') === ['701','702'], 'dos destinos y dos guías en un solo DEV');
    comprobar($movimientos[0]['fuente_documento'] === 'SOFTLAND' && $movimientos[1]['fuente_documento'] === 'MANUAL', 'fuentes documentales trazadas');
    comprobar($service->consultar($fact, $id)['calidad']['estado'] === 'NO_REQUERIDO', 'PNC con cantidad conocida y sin marca no activa medición');
    rechaza(403, fn() => $service->consultar($lab, $id, 'detalle', 'laboratorio'), 'PNC nuevo sin marca no ingresa a Laboratorio');
    $historial = array_column($service->consultar($fact, $id, 'historial'), null, 'accion');
    comprobar(isset($historial['DERIVADO_102'],$historial['DERIVADO_PNC'],$historial['RESPALDO_RESPONDIDO'],$historial['RECEPCION_PARCIAL'])
        && !isset($historial['DEV_CERRADO']), 'historial conserva movimientos y transiciones sin cierre automático');
    comprobar(!isset($historial['CALIDAD_REQUERIDA']) && !isset($historial['MEDICION_REQUERIDA']), 'mover a PNC no agrega una solicitud de medición');
    comprobar($historial['AUTORIZADO']['area'] === 'FACTURACION' && (int)$historial['AUTORIZADO']['usuario_id'] === 1
        && $historial['AUTORIZADO']['estado_comercial_anterior'] === 'EN_REVISION' && $historial['AUTORIZADO']['creado_en'] !== '', 'auditoría de actor, área, fecha y estado');

    $g = $service->guardar($fact, ['documento'=>$guia,'items'=>[items(1, 195, $m1)]]);
    $gid = (int)$g['id'];
    $service->comercial($fact, $gid, 'revisar', []);
    $service->comercial($fact, $gid, 'autorizar', []);
    $anular = ['resolucion_tipo_id'=>$resoluciones['ANULAR_GUIA']['id']];
    rechaza(422, fn() => $service->resolver($fact, $gid, $anular), 'anular guía exige estado final');
    rechaza(422, fn() => $service->resolver($fact, $gid, $nc), 'NC no aplica a guía');
    comprobar($service->consultar($fact, $gid)['puede_anular_guia'], 'guía de 195 unidades completas ofrece anulación antes de la recepción');
    $offline = new DevolucionesService($db, static fn() => throw new LogicException('La anulación intentó consultar Softland.'));
    $anulada = $offline->resolver($fact, $gid, $anular + ['estado_guia_final'=>'ANULADA']);
    comprobar($anulada['estado_comercial'] === 'RESUELTA' && $anulada['resolucion']['documento_folio'] === null
        && $anulada['resolucion']['documento_nroint'] === null && $anulada['estado_fisico'] === 'NO_RECIBIDO', 'anulación completa sin documento nuevo e independiente de recepción');
    comprobar($anulada['resolucion']['alcance'] === 'DOCUMENTO_COMPLETO' && $anulada['resolucion']['items'] === [], 'ANULAR_GUIA carece de asignaciones parciales');
    rechaza(422, fn() => $service->resolver($fact, $gid, $anular + ['estado_guia_final'=>'ANULADA','alcance'=>'ITEMS']), 'no existe anulación por línea');
    rechaza(422, fn() => $service->resolver($fact, $gid, $anular + ['estado_guia_final'=>'ANULADA'] + fisico((int)$g['items'][0]['id'], 1)), 'anulación completa rechaza ítems enviados');
    comprobar(in_array('GUIA_ANULADA', array_column($service->consultar($fact, $gid, 'historial'), 'accion'), true), 'historial de anulación de guía');
    $pdo->exec("UPDATE devolucion_historial SET detalle_json='[]' WHERE devolucion_id=$gid AND accion='DEV_CREADO'");
    comprobar($service->consultar($fact, $gid)['resoluciones'][0]['alcance'] === 'DOCUMENTO_COMPLETO',
        'una anulación histórica se visualiza incluso si falta la captura de sus líneas');
    foreach (['201'=>10, '202'=>10, '204'=>9, '205'=>10] as $folioGuia => $cantidadGuia) {
        $parcialGuia = $service->guardar($fact, ['documento'=>['tipo'=>'GUIA','folio'=>(string)$folioGuia],'items'=>[items(1, $cantidadGuia, $m1)]]);
        $pid = (int)$parcialGuia['id'];
        if ($folioGuia === 201) $idGuiaParcial = $pid;
        if ($folioGuia === 205) $pdo->exec("UPDATE devolucion_historial SET detalle_json='[]' WHERE devolucion_id=$pid AND accion='DEV_CREADO'");
        $service->comercial($fact, $pid, 'revisar', []);
        $service->comercial($fact, $pid, 'autorizar', []);
        $vistaParcialGuia = $service->consultar($fact, $pid);
        comprobar(!$vistaParcialGuia['puede_anular_guia']
            && array_column($vistaParcialGuia['proceso']['acciones_actuales'], 'codigo') === ['RECEPCION'], "guía $folioGuia parcial o sin captura no habilita anulación");
        rechaza(409, fn() => $offline->resolver($fact, $pid, $anular + ['estado_guia_final'=>'ANULADA']), "bloqueo manual de guía $folioGuia");
        comprobar(!$service->consultar($fact, $pid, 'resoluciones'), "guía $folioGuia no registra una resolución inválida");
    }
    $multi = $service->guardar($fact, ['documento'=>['tipo'=>'GUIA','folio'=>'203'],'items'=>[items(1, 10, $m1)]]);
    $multiId = (int)$multi['id'];
    $service->guardar($fact, ['items'=>[items(1, 10, $m1),items(2, 5, $m1)]], $multiId);
    $service->comercial($fact, $multiId, 'revisar', []);
    $service->comercial($fact, $multiId, 'autorizar', []);
    comprobar($service->consultar($fact, $multiId)['puede_anular_guia'], 'guía multilínea con 10 y 5 unidades queda completa al editar el borrador');
    comprobar($offline->resolver($fact, $multiId, $anular + ['estado_guia_final'=>'ANULADA'])['resolucion']['alcance'] === 'DOCUMENTO_COMPLETO',
        'guía multilínea completa admite anulación sin Softland');
    $original = $service->guardar($fact, ['documento'=>['tipo'=>'GUIA','folio'=>'206'],'items'=>[items(1, 10, $m1)]]);
    $originalId = (int)$original['id'];
    $lectorModificado = new DevolucionesService($db, static function (...$args): array {
        $doc = fixtureDocumento(...$args);
        $doc['lineas'] = array_slice($doc['lineas'], 0, 1);
        return $doc;
    });
    $lectorModificado->guardar($fact, ['items'=>[items(1, 10, $m1)]], $originalId);
    $service->comercial($fact, $originalId, 'revisar', []);
    $service->comercial($fact, $originalId, 'autorizar', []);
    comprobar(!$service->consultar($fact, $originalId)['puede_anular_guia'], 'un cambio posterior del ERP no elimina líneas de la captura original');
    rechaza(409, fn() => $offline->resolver($fact, $originalId, $anular + ['estado_guia_final'=>'ANULADA']), 'la captura original sigue protegiendo el documento');
    $f = $service->guardar($fact, ['documento'=>['tipo'=>'FACTURA','folio'=>'101'],'items'=>[items(2, 2, $m1)]]);
    $fid = (int)$f['id'];
    $service->comercial($fact, $fid, 'revisar', []);
    $service->comercial($fact, $fid, 'autorizar', []);
    rechaza(422, fn() => $service->resolver($fact, $fid, $anular + ['estado_guia_final'=>'ANULADA']), 'anular guía no aplica a factura');
    rechaza(422, fn() => $service->adjuntar($fact, $fid, ['contexto'=>'DEV'], []), 'adjunto exige carga HTTP');
    rechaza(404, fn() => $service->descargar($fact, $fid, 1), 'adjunto ausente');

    comprobar(count($service->buscar($fact, ['tipo'=>'FACTURA','folio'=>'101'])['lineas']) === 3, 'factura de tres productos');
    $productoB = (int)$f['items'][0]['id'];
    $service->recibir($bodega, $fid, fisico($productoB, 2));
    $soloB = $service->resolver($fact, $fid, $nc + fisico($productoB, 2));
    comprobar($soloB['estado_comercial'] === 'RESUELTA' && $soloB['resolucion']['items'] === [
        ['devolucion_item_id'=>$productoB,'cantidad'=>'2.0000'],
    ], 'NC de dos unidades del único producto devuelto');

    $crearAutorizada = static function (string $folio, array $lineas) use ($service, $fact): array {
        $dev = $service->guardar($fact, ['documento'=>['tipo'=>'FACTURA','folio'=>$folio], 'items'=>$lineas]);
        $id = (int)$dev['id'];
        $service->comercial($fact, $id, 'revisar', []);
        $service->comercial($fact, $id, 'autorizar', []);
        return $dev;
    };
    $separado = $crearAutorizada('116', [items(1, 30, $m1)]);
    $pncId = (int)$separado['id'];
    $pncItem = (int)$separado['items'][0]['id'];
    $service->recibir($bodega, $pncId, fisico($pncItem, 10) + ['relacion_entrega'=>'TRANSPORTE']);
    comprobar($service->consultar($bodega, $pncId, 'recepciones', 'bodega')[0]['relacion_entrega'] === 'TRANSPORTE', 'recepción conserva el código de relación');
    comprobar($service->resumen($bodega, ['scope'=>'bodega','numero'=>$separado['numero']])['recepcion_parcial'] === 1, 'Bodega cuenta las recepciones parciales');
    $parcial30 = $service->consultar($bodega, $pncId, 'detalle', 'bodega');
    comprobar(array_column($parcial30['proceso']['acciones_actuales'], 'codigo') === ['RECEPCION','MOVIMIENTO_FISICO','RESOLUCION_COMERCIAL']
        && in_array('registrar_movimiento', $parcial30['acciones_permitidas'], true)
        && !in_array('registrar_resolucion', $parcial30['acciones_permitidas'], true), '10 de 30 recibidas permiten tres gestiones y los botones respetan el rol');
    $service->recibir($bodega, $pncId, fisico($pncItem, 20, true));
    $partidaPnc = (int)$service->consultar($lab, $pncId)['calidad']['partidas'][0]['id'];
    $antesDeMover = $service->consultar($fact, $pncId);
    comprobar(in_array('RESOLUCION_COMERCIAL', array_column($antesDeMover['proceso']['acciones_actuales'], 'codigo'), true)
        && in_array('registrar_resolucion', $antesDeMover['acciones_permitidas'], true), 'recibido completo habilita resolución sin esperar movimiento');
    $service->mover($bodega, $pncId, $bod102 + ['documento_folio'=>'703'] + fisico($pncItem, 10));
    comprobar($service->consultar($fact, $pncId)['items'][0]['cantidad_pnc'] === '0.0000', 'Bodega 102 aporta cero a cantidad PNC');
    rechaza(409, fn() => $service->mover($bodega, $pncId, $pnc + ['documento_folio'=>'704','bodega_destino'=>'PNC'] + fisico($pncItem, 20)),
        'agotado el saldo sin medición, PNC no puede consumir la partida marcada');
    $detallePnc = $service->consultar($lab, $pncId, 'detalle', 'laboratorio');
    comprobar($detallePnc['items'][0]['cantidad_solicitada'] === '30.0000' && $detallePnc['items'][0]['cantidad_pnc'] === '0.0000'
        && $detallePnc['calidad']['cantidad_documental_pendiente'] === '20.0000', 'Laboratorio ve la partida de 20 antes de PNC');
    comprobar($detallePnc['areas_pendientes'] === ['FACTURACION','LABORATORIO'] && $detallePnc['acciones_permitidas'] === ['registrar_calidad'],
        'Facturación y Laboratorio pueden quedar pendientes en paralelo, con registro de Calidad autorizado');
    comprobar(array_column($detallePnc['proceso']['acciones_actuales'], 'codigo') === ['RESOLUCION_COMERCIAL','CONTROL_CALIDAD']
        && array_column($detallePnc['proceso']['acciones_actuales'], 'corresponde_al_usuario') === [false,true]
        && $detallePnc['proceso']['siguiente_accion']['codigo'] === 'MOVIMIENTO_FISICO', 'Facturación y Laboratorio actúan en paralelo antes de disponer de movimiento');
    $resultadoNc = $service->resolver($fact, $pncId, $nc + fisico($pncItem, 30));
    comprobar($resultadoNc['estado_comercial'] === 'RESUELTA' && $resultadoNc['estado_fisico'] === 'RECIBIDO'
        && $resultadoNc['resolucion']['items'][0]['cantidad'] === '30.0000', 'NC de 30 se registra con la partida de 20 pendiente de medir');
    $vistaPnc = $service->consultar($fact, $pncId, 'detalle', 'facturacion');
    $proceso = $vistaPnc['proceso'];
    $etapas = array_column($proceso['etapas'], 'estado', 'codigo');
    comprobar($etapas === ['RESPALDO_VENTAS'=>'NO_REQUERIDA', 'AUTORIZACION'=>'COMPLETADA', 'RECEPCION'=>'COMPLETADA',
        'MOVIMIENTO_FISICO'=>'EN_ESPERA', 'RESOLUCION_COMERCIAL'=>'COMPLETADA', 'CONTROL_CALIDAD'=>'PENDIENTE', 'CIERRE'=>'EN_ESPERA'],
        'progreso completo del expediente de 30 unidades y Calidad pendiente');
    comprobar($vistaPnc['calidad']['cantidad_documental_pendiente'] === '20.0000' && $proceso['acciones_actuales'][0]['area'] === 'LABORATORIO'
        && $proceso['acciones_actuales'][0]['codigo'] === 'CONTROL_CALIDAD' && !$proceso['acciones_actuales'][0]['corresponde_al_usuario']
        && $proceso['siguiente_accion']['area'] === 'BODEGA' && $proceso['siguiente_accion']['codigo'] === 'MOVIMIENTO_FISICO',
        'Calidad de 20 es la acción actual y luego Bodega registra el movimiento');
    comprobar(!in_array('cerrar', $vistaPnc['acciones_permitidas'], true) && str_contains($proceso['impedimento_cierre'], 'Control de Calidad'),
        'detalle explica por qué no ofrece cerrar');
    comprobar($service->consultar($lab, $pncId, 'detalle', 'laboratorio')['proceso']['acciones_actuales'][0]['corresponde_al_usuario'], 'Laboratorio reconoce su acción informativa actual');
    $filaPnc = $service->listar($fact, ['scope'=>'facturacion','numero'=>$separado['numero']])[0];
    comprobar($filaPnc['acciones_actuales'][0]['area'] === 'LABORATORIO' && $filaPnc['areas_pendientes'] === ['LABORATORIO'],
        'bandeja muestra Laboratorio y el cierre futuro no se cuenta como gestión actual');
    rechaza(409, fn() => $service->cerrar($fact, $pncId), 'petición directa no cierra el DEV con 20 PNC');
    comprobar($service->consultar($fact, $pncId)['estado_comercial'] === 'RESUELTA', 'cierre bloqueado preserva el estado real');
    $ids = static fn(array $filas): array => array_map('intval', array_column($filas, 'id'));
    $devAjeno = $service->guardar($fact, ['documento'=>['tipo'=>'FACTURA','folio'=>'117'],'items'=>[items(1, 1, $m1)]]);
    $idAjeno = (int)$devAjeno['id'];
    $listaVentas = $ids($service->listar($ventas, ['scope'=>'ventas']));
    comprobar(in_array($id, $listaVentas, true) && in_array($pncId, $listaVentas, true) && !in_array($idAjeno, $listaVentas, true),
        'Ventas incluye respaldo histórico y DEV propio sin respaldo, excluye DEV de otro vendedor');
    comprobar($ids($service->listar($ajeno, ['scope'=>'ventas'])) === [$idAjeno], 'el otro vendedor ve exclusivamente sus DEV');
    rechaza(403, fn() => $service->consultar($ventas, $idAjeno, 'historial', 'ventas'), 'Ventas no abre un DEV ajeno directamente');
    $jefatura = array_replace($ventas, ['perfiles'=>[['codigo'=>'jefe_comercial']],
        'vendedores'=>[['cod_vendedor'=>'09','tipo'=>'P']], 'menus'=>[['codigo'=>VentasPropiasAccess::DEVOLUCIONES]]]);
    foreach ([null, 'ventas'] as $scope) {
        $filtro = ['scope'=>$scope, 'numero'=>$devAjeno['numero']];
        comprobar($service->listar($jefatura, $filtro) === [] && $service->resumen($jefatura, $filtro)['total'] === 0,
            'Jefatura con Ventas propias excluye expedientes ajenos de la bandeja y el resumen');
        comprobar((int)$service->consultar($jefatura, $id, 'detalle', $scope)['id'] === $id,
            'Jefatura con Ventas propias conserva el detalle de su cartera');
        rechaza(403, fn() => $service->consultar($jefatura, $idAjeno, 'detalle', $scope), 'Jefatura no abre directamente un expediente ajeno');
    }
    foreach (['facturacion', 'bodega', 'laboratorio'] as $scope) {
        comprobar($service->listar($jefatura, ['scope'=>$scope]) === [] && $service->resumen($jefatura, ['scope'=>$scope])['total'] === 0,
            "Jefatura con Ventas propias carece de visibilidad en $scope");
        rechaza(403, fn() => $service->consultar($jefatura, $pncId, 'detalle', $scope), "Jefatura no obtiene detalle de $scope sin ese rol");
    }
    $jefaturaBodega = array_replace($jefatura, ['perfiles'=>[...$jefatura['perfiles'], ['codigo'=>'bodega']]]);
    comprobar(in_array($pncId, $ids($service->listar($jefaturaBodega, ['scope'=>'bodega'])), true),
        'Un rol de Bodega independiente conserva su bandeja para Jefatura');
    rechaza(403, fn() => $service->guardar($jefatura, []), 'Ventas propias no autoriza crear');
    rechaza(403, fn() => $service->guardar($jefatura, [], $id), 'Ventas propias no autoriza editar');
    rechaza(403, fn() => $service->evaluarCalidad($jefatura, $pncId, [], 'laboratorio'), 'Ventas propias no autoriza evaluar Calidad');
    $jefaturaSinPermiso = array_replace($jefatura, ['menus'=>[]]);
    rechaza(403, fn() => $service->gestionarRespaldo($jefaturaSinPermiso, $id, $rid, 'responder', ['respuesta'=>'Prueba']),
        'La cartera propia sin permiso de Devoluciones no autoriza responder respaldos');
    $listaBodega = $ids($service->listar($bodega, ['scope'=>'bodega']));
    comprobar(in_array($pncId, $listaBodega, true) && in_array($id, $listaBodega, true) && !in_array($idAjeno, $listaBodega, true),
        'Bodega ve expedientes físicos e historial pertinente y excluye borradores');
    $prioritarias = $service->listar($bodega, ['scope'=>'bodega','limite'=>1]);
    comprobar(in_array('BODEGA', $prioritarias[0]['areas_pendientes'], true) && (int)$prioritarias[0]['id'] < $pncId,
        'Bodega prioriza gestiones pendientes por encima de expedientes físicos más recientes');
    comprobar($ids($service->listar($bodega, ['scope'=>'bodega','antes_de'=>$prioritarias[0]['id'],'prioridad_anterior'=>'1']))
        === array_slice($listaBodega, 1), 'paginación de Bodega incluye historial con ID mayor sin duplicar expedientes');
    $listaLab = $ids($service->listar($lab, ['scope'=>'laboratorio']));
    comprobar(in_array($pncId, $listaLab, true) && !in_array($fid, $listaLab, true) && !in_array($idAjeno, $listaLab, true),
        'Laboratorio queda limitado a partidas marcadas e históricos');
    comprobar($service->resumen($lab, ['scope'=>'laboratorio','numero'=>$separado['numero']])['productos_calidad_pendientes'] === 1, 'KPI Laboratorio cuenta productos pendientes antes de PNC');
    $sinPnc = $crearAutorizada('118', [items(1, 10, $m1)]);
    $sinPncId = (int)$sinPnc['id'];
    $sinPncItem = (int)$sinPnc['items'][0]['id'];
    $service->recibir($bodega, $sinPncId, fisico($sinPncItem, 10));
    $service->resolver($fact, $sinPncId, $nc + fisico($sinPncItem, 10));
    $service->mover($bodega, $sinPncId, $bod102 + ['documento_folio'=>'705'] + fisico($sinPncItem, 10));
    $listo = $service->consultar($fact, $sinPncId);
    comprobar(array_column($listo['proceso']['etapas'], 'estado', 'codigo')['CONTROL_CALIDAD'] === 'NO_REQUERIDA'
        && $listo['proceso']['acciones_actuales'][0]['codigo'] === 'CIERRE' && $listo['proceso']['acciones_actuales'][0]['area'] === 'FACTURACION'
        && $listo['proceso']['siguiente_accion'] === null && in_array('cerrar', $listo['acciones_permitidas'], true),
        'expediente con 10 a Bodega 102 y NC de 10 queda listo para cerrar');
    comprobar($listo['calidad']['estado'] === 'NO_REQUERIDO' && !$listo['calidad']['evaluaciones'], 'Bodega 102 no crea registros de Calidad');
    $partidaSinMedir = (int)$service->consultar($fact, $sinPncId, 'recepciones')[0]['items'][0]['id'];
    rechaza(422, fn() => $service->evaluarCalidad($lab, $sinPncId, dictamen($partidaSinMedir, 1)), 'recepción sin marca no puede evaluarse');
    $cerrado = $service->cerrar($fact, $sinPncId);
    comprobar($cerrado['estado_comercial'] === 'CERRADA' && $cerrado['estado_fisico'] === 'CERRADO' && (int)$cerrado['cerrado_por_usuario_id'] === 1, 'cierre integral sin PNC');
    $procesoCerrado = $service->consultar($fact, $sinPncId)['proceso'];
    comprobar($procesoCerrado['acciones_actuales'] === [] && array_column($procesoCerrado['etapas'],'estado','codigo')['CIERRE'] === 'COMPLETADA'
        && in_array('DEV_CERRADO', array_column($service->consultar($fact, $sinPncId, 'historial'), 'accion'), true),
        'cierre final completo y auditado');
    $dev40 = $crearAutorizada('119', [items(1, 40, $m1)]);
    $id40 = (int)$dev40['id'];
    $item40 = (int)$dev40['items'][0]['id'];
    $service->recibir($bodega, $id40, fisico($item40, 40));
    $vista40 = $service->consultar($fact, $id40, 'detalle', 'facturacion');
    $actuales40 = $vista40['proceso']['acciones_actuales'];
    comprobar(array_column($actuales40, 'codigo') === ['MOVIMIENTO_FISICO','RESOLUCION_COMERCIAL']
        && array_column($actuales40, 'corresponde_al_usuario') === [false,true]
        && $vista40['proceso']['siguiente_accion']['codigo'] === 'CIERRE', '40 recibidas con acciones simultáneas y cierre futuro');
    $filtro40 = ['numero'=>$dev40['numero']];
    comprobar($service->resumen($bodega, $filtro40 + ['scope'=>'bodega'])['movimiento'] === 1
        && $service->resumen($fact, $filtro40 + ['scope'=>'facturacion'])['resolucion'] === 1
        && array_column($service->listar($fact, $filtro40)[0]['acciones_actuales'], 'area') === ['BODEGA','FACTURACION'],
        'los KPI por área y la bandeja cuentan ambas acciones ejecutables');
    $service->resolver($fact, $id40, $nc + fisico($item40, 40));
    comprobar(array_column($service->consultar($bodega, $id40)['proceso']['acciones_actuales'], 'codigo') === ['MOVIMIENTO_FISICO'],
        'NC de 40 se registra antes del movimiento y Bodega todavía puede actuar');
    foreach ([$ventas, $bodega, $lab] as $restringido) {
        comprobar(in_array($idAjeno, $ids($service->listar($restringido, ['scope'=>'facturacion'])), true),
            'scope de Facturación disponible a todos los usuarios en local');
    }
    rechaza(422, fn() => $service->listar($fact, ['scope'=>['facturacion']]), 'formato de scope inválido');
    comprobar(in_array($idAjeno, $ids($service->listar($fact, ['scope'=>'facturacion'])), true), 'Facturación conserva la bandeja global');
    $adminPerfil = ['id'=>4,'perfiles'=>[['codigo'=>'admin']]];
    comprobar(!$service->contexto($adminPerfil, 'facturacion')['puede_crear']
        && $service->resumen($adminPerfil, ['scope'=>'facturacion'])['total'] === $service->resumen($fact, ['scope'=>'facturacion'])['total'],
        'el perfil opcional admin puede consultar la bandeja de su menú con sus permisos comerciales existentes');
    $dosItems = $crearAutorizada('115', [items(1, 10, $m1), items(2, 5, $m1)]);
    $dosId = (int)$dosItems['id'];
    [$dosA, $dosB] = array_map('intval', array_column($dosItems['items'], 'id'));
    $service->recibir($bodega, $dosId, fisico($dosA, 10));
    $ncDeA = $service->resolver($fact, $dosId, $nc + fisico($dosA, 10));
    comprobar($ncDeA['estado_comercial'] === 'AUTORIZADA' && $ncDeA['resolucion']['items'][0]['cantidad'] === '10.0000'
        && $service->consultar($fact, $dosId)['items'][1]['cantidad_recibida'] === '0.0000', 'una NC cubre A antes de recibir B');
    $proceso = $service->consultar($fact, $dosId)['proceso'];
    comprobar($proceso['acciones_actuales'][0]['codigo'] === 'RECEPCION'
        && array_column($proceso['etapas'], 'estado', 'codigo')['RESOLUCION_COMERCIAL'] === 'PARCIAL',
        'la resolución parcial se registra aunque la recepción siga siendo el paso principal');
    rechaza(409, fn() => $service->resolver($fact, $dosId, $ncManual + fisico($dosB, 1)), 'NC para B aún no recibido');

    $mixto = $crearAutorizada('113', [items(1, 10, $m1), items(2, 5, $m1), items(3, 8, $m1)]);
    $mixtoId = (int)$mixto['id'];
    [$ma, $mb, $mc] = array_map('intval', array_column($mixto['items'], 'id'));
    $service->recibir($bodega, $mixtoId, fisico($ma, 10));
    $parte = $service->resolver($fact, $mixtoId, $nc + fisico($ma, 10));
    comprobar($parte['estado_comercial'] === 'AUTORIZADA' && $parte['estado_fisico'] === 'RECEPCION_PARCIAL',
        'NC completa de A con B y C sin recibir');
    rechaza(409, fn() => $service->cerrar($fact, $mixtoId), 'cierre con cantidades comerciales pendientes');
    rechaza(422, fn() => $service->resolver($fact, $mixtoId, $ncManual + fisico($productoB, 1)), 'resolución no admite ítem ajeno');
    $reenvio = ['resolucion_tipo_id'=>$resoluciones['REENVIO']['id'],'resolucion_documento_folio'=>'900'];
    $sinModificacion = ['resolucion_tipo_id'=>$resoluciones['SIN_MODIFICACION']['id']];
    $service->recibir($bodega, $mixtoId, fisico($mb, 5));
    $reenviado = $service->resolver($fact, $mixtoId, $reenvio + fisico($mb, 5));
    comprobar($reenviado['estado_comercial'] === 'AUTORIZADA' && $reenviado['resolucion']['documento_folio'] === '900',
        'reenvío de B coexiste con NC de A y deja C pendiente');
    $service->recibir($bodega, $mixtoId, fisico($mc, 8));
    $terminado = $service->resolver($fact, $mixtoId, $sinModificacion + fisico($mc, 8));
    comprobar($terminado['estado_comercial'] === 'RESUELTA' && $terminado['resolucion']['documento_folio'] === null,
        'C sin modificación completa la cobertura comercial');
    $detalles = $service->consultar($fact, $mixtoId, 'resoluciones');
    comprobar(array_map('intval', array_column($detalles, 'secuencia')) === [1,2,3]
        && count($service->consultar($fact, $mixtoId)['resoluciones']) === 3, 'resoluciones enumeradas y visibles en detalle');
    $historiaMixta = array_column($service->consultar($fact, $mixtoId, 'historial'), null, 'accion');
    $detalleNc = json_decode($historiaMixta['NOTA_CREDITO_REGISTRADA']['detalle_json'], true, 512, JSON_THROW_ON_ERROR)['resolucion'];
    comprobar($detalleNc['tipo_codigo'] === 'NOTA_CREDITO' && $detalleNc['documento_folio'] === '500'
        && $detalleNc['items'][0]['cantidad'] === '10.0000' && (int)$historiaMixta['NOTA_CREDITO_REGISTRADA']['usuario_id'] === 1,
        'historial audita resolución, tipo, folio, ítem, cantidad y usuario');
    comprobar(isset($historiaMixta['REENVIO_REGISTRADO'],$historiaMixta['SIN_MODIFICACION_REGISTRADA'])
        && $pdo->query("SELECT estado FROM devolucion_email_log WHERE devolucion_id=$mixtoId AND evento='SIN_MODIFICACION_REGISTRADA'")->fetchColumn() === 'PENDIENTE',
        'eventos por tipo y bitácora posterior al commit');

    $doble = $crearAutorizada('114', [items(1, 10, $m1), items(2, 5, $m1)]);
    $dobleId = (int)$doble['id'];
    [$da, $dbItem] = array_map('intval', array_column($doble['items'], 'id'));
    $service->recibir($bodega, $dobleId, fisico($da, 10));
    rechaza(409, fn() => $service->resolver($fact, $dobleId, $nc + ['items'=>[
        ['devolucion_item_id'=>$da,'cantidad'=>4], ['devolucion_item_id'=>$dbItem,'cantidad'=>1],
    ]]), 'resolución multítem se rechaza íntegra si una línea no tiene recepción');
    comprobar(!$service->consultar($fact, $dobleId, 'resoluciones'), 'resolución inválida no deja cabecera');
    $primeraNc = $service->resolver($fact, $dobleId, $nc + fisico($da, 4));
    $segundaNc = $service->resolver($fact, $dobleId, $ncManual + fisico($da, 6));
    comprobar($primeraNc['resolucion']['items'][0]['cantidad'] === '4.0000' && $segundaNc['resolucion']['items'][0]['cantidad'] === '6.0000',
        'dos NC de 4 y 6 consumen las 10 unidades recibidas');
    rechaza(409, fn() => $service->resolver($fact, $dobleId, $ncManual + fisico($da, 1)), 'tercera NC de una unidad supera el saldo');
    $competencia = array_column(paralelos($schema, '110', '110'), 'status');
    sort($competencia);
    comprobar($competencia === [201,409], 'dos conexiones no sobredevuelven la misma línea');
    $simultaneos = paralelos($schema, '111', '112');
    comprobar(array_column($simultaneos, 'status') === [201,201] && $simultaneos[0]['numero'] !== $simultaneos[1]['numero'],
        'dos documentos concurrentes reciben correlativos distintos');
    $movimientosAntes = $service->consultar($fact, $pncId, 'movimientos');
    $resolucionesAntes = $service->consultar($fact, $pncId, 'resoluciones');
    $emailsAntes = $pdo->query("SELECT COUNT(*) FROM devolucion_email_log WHERE devolucion_id=$pncId")->fetchColumn();
    probarHttp($schema, $pdo, $fid, (int)$f['items'][0]['id']);
    $evaluacion = $service->evaluarCalidad($lab, $pncId, dictamen($partidaPnc, 5, '3.5000'), 'laboratorio');
    comprobar($evaluacion['cantidad_documental_controlada'] === '5.0000'
        && $evaluacion['cantidad_efectiva'] === '3.5000' && $evaluacion['registrado_por_usuario_id'] === 7,
        'Laboratorio registra internamente la primera evaluación parcial con el usuario responsable');
    $parcial = $service->consultar($lab, $pncId, 'detalle', 'laboratorio');
    comprobar($parcial['items'][0]['calidad'] === ['estado'=>'PARCIAL','cantidad_documental_para_calidad'=>'20.0000',
        'cantidad_documental_controlada'=>'5.0000','cantidad_documental_pendiente'=>'15.0000','cantidad_efectiva'=>'3.5000']
        && $parcial['calidad']['estado'] === 'PARCIAL' && in_array('registrar_calidad', $parcial['acciones_permitidas'], true),
        'evaluar 5 de 20 actualiza el saldo del ítem y mantiene la acción de Laboratorio');
    comprobar(array_column($parcial['proceso']['etapas'], 'estado', 'codigo')['CONTROL_CALIDAD'] === 'PARCIAL'
        && array_column($parcial['proceso']['etapas'], 'estado', 'codigo')['CIERRE'] === 'EN_ESPERA', 'progreso muestra Calidad parcial y cierre en espera');
    rechaza(409, fn() => $service->cerrar($fact, $pncId), 'cierre todavía bloqueado tras la primera evaluación');
    rechaza(422, fn() => $service->evaluarCalidad($lab, $pncId, dictamen($partidaSinMedir, 1)), 'partida de otro DEV no puede evaluarse');
    rechaza(422, fn() => $service->evaluarCalidad($lab, $pncId, dictamen($partidaPnc, 0)), 'cantidad documental debe ser positiva');
    foreach (['resultado'=>'EN_PROCESO', 'dictamen'=>'  ', 'fecha_evaluacion'=>'2026-11-31','cantidad_efectiva'=>'-0.0001'] as $campo => $valor) {
        rechaza(422, fn() => $service->evaluarCalidad($lab, $pncId, array_replace(dictamen($partidaPnc, 1), [$campo=>$valor])), "validación de $campo");
    }
    $service->evaluarCalidad($lab, $pncId, array_replace(dictamen($partidaPnc, 15, '9.9000'), ['resultado'=>'NO_CONFORME']));
    $completo = $service->consultar($fact, $pncId);
    comprobar(array_column($completo['calidad']['evaluaciones'], 'cantidad_documental_controlada') === ['5.0000','15.0000']
        && array_column($completo['calidad']['evaluaciones'], 'resultado') === ['CONFORME','NO_CONFORME']
        && $completo['calidad']['estado'] === 'COMPLETADO' && $completo['calidad']['cantidad_documental_pendiente'] === '0.0000',
        'segunda evaluación de 15 deja comprobantes independientes y saldo cero visibles para Facturación');
    comprobar($completo['estado_comercial'] === 'RESUELTA' && $completo['estado_fisico'] === 'RECIBIDO'
        && $service->consultar($fact, $pncId, 'movimientos') === $movimientosAntes
        && $service->consultar($fact, $pncId, 'resoluciones') === $resolucionesAntes, 'Calidad conserva movimientos, resoluciones y estados del DEV');
    comprobar($pdo->query("SELECT COUNT(*) FROM devolucion_email_log WHERE devolucion_id=$pncId")->fetchColumn() === $emailsAntes,
        'las evaluaciones no generan notificaciones');
    $eventosCalidad = array_values(array_filter($service->consultar($fact, $pncId, 'historial'), static fn(array $e): bool =>
        in_array($e['accion'], ['CALIDAD_EVALUADA','CALIDAD_COMPLETADA'], true)));
    comprobar(array_column($eventosCalidad, 'accion') === ['CALIDAD_EVALUADA','CALIDAD_EVALUADA','CALIDAD_COMPLETADA']
        && (int)$eventosCalidad[0]['devolucion_item_id'] === $pncItem && $eventosCalidad[0]['area'] === 'LABORATORIO',
        'historial registra ambas evaluaciones y la finalización con actor e ítem');
    $calidadVentas = $service->consultar($ventas, $pncId, 'detalle', 'ventas')['calidad'];
    $historialVentas = array_column($service->consultar($ventas, $pncId, 'historial', 'ventas'), null, 'accion');
    comprobar($calidadVentas['estado'] === 'COMPLETADO' && !$calidadVentas['puede_ver_dictamenes'] && !$calidadVentas['evaluaciones']
        && $historialVentas['CALIDAD_EVALUADA']['comentario'] === null && $historialVentas['CALIDAD_EVALUADA']['detalle_json'] === null,
        'Ventas consulta el estado general del DEV, con el dictamen reservado para las áreas autorizadas');
    comprobar(count($service->consultar($bodega, $pncId, 'detalle', 'bodega')['calidad']['evaluaciones']) === 2,
        'Bodega puede consultar los dictámenes del expediente');
    comprobar(array_column($completo['proceso']['acciones_actuales'], 'codigo') === ['MOVIMIENTO_FISICO']
        && $completo['items'][0]['disponible_movimiento'] === '13.4000', 'finalizar Calidad habilita solo la cantidad física determinada');
    $pncManual = $pnc + ['bodega_destino'=>'PNC'];
    rechaza(409, fn() => $service->mover($bodega, $pncId, $pncManual + ['documento_folio'=>'704'] + fisico($pncItem, 20)), 'movimiento de 20 excede la existencia efectiva');
    $service->mover($bodega, $pncId, $pncManual + ['documento_folio'=>'704'] + fisico($pncItem, '13.4000'));
    $filtroPnc = ['scope'=>'laboratorio','numero'=>$separado['numero']];
    comprobar(!$service->listar($lab, $filtroPnc + ['estado_calidad'=>'PENDIENTES'])
        && count($service->listar($lab, $filtroPnc + ['estado_calidad'=>'TODOS'])) === 1
        && $service->resumen($lab, $filtroPnc)['productos_calidad_pendientes'] === 0, 'PNC no vuelve a abrir Calidad y el historial sigue visible');
    comprobar($service->cerrar($fact, $pncId)['estado_comercial'] === 'CERRADA', 'cierre permitido con movimiento físico completo');
    rechaza(409, fn() => $service->evaluarCalidad($lab, $pncId, dictamen($partidaPnc, 1)), 'expediente cerrado no admite evaluaciones');

    $porEtapas = $crearAutorizada('120', [items(1, 20, $m1)]);
    $idEtapas = (int)$porEtapas['id'];
    $itemEtapas = (int)$porEtapas['items'][0]['id'];
    $service->recibir($bodega, $idEtapas, fisico($itemEtapas, 20, true));
    $principal = $service->consultar($fact, $idEtapas);
    $partidaPrincipal = (int)$service->consultar($lab, $idEtapas)['calidad']['partidas'][0]['id'];
    comprobar($principal['calidad']['estado'] === 'PENDIENTE' && $principal['items'][0]['cantidad_recibida'] === '20.0000'
        && $principal['items'][0]['disponible_movimiento'] === '0.0000' && $principal['items'][0]['disponible_resolucion'] === '20.0000',
        'caso principal: recibido documental 20, disponible físico 0, disponible comercial 20');
    rechaza(409, fn() => $service->mover($bodega, $idEtapas, $pncManual + ['documento_folio'=>'800'] + fisico($itemEtapas, 1)),
        'PNC prematuro bloqueado para partida marcada');
    comprobar($service->resolver($fact, $idEtapas, $nc + fisico($itemEtapas, 20))['resolucion']['items'][0]['cantidad'] === '20.0000',
        'NC documental de 20 válida antes de medir');
    $service->evaluarCalidad($lab, $idEtapas, array_replace(dictamen($partidaPrincipal, 20, '13.4000'), ['resultado'=>'NO_CONFORME']));
    $medido = $service->consultar($fact, $idEtapas);
    comprobar($medido['calidad']['estado'] === 'COMPLETADO' && $medido['calidad']['cantidad_efectiva'] === '13.4000'
        && $medido['items'][0]['disponible_movimiento'] === '13.4000', 'medición de 13,4 habilita ese saldo físico');
    rechaza(409, fn() => $service->mover($bodega, $idEtapas, $pncManual + ['documento_folio'=>'800'] + fisico($itemEtapas, 20)),
        '20 nominales no caben en los 13,4 efectivos');
    $service->mover($bodega, $idEtapas, $pncManual + ['documento_folio'=>'800'] + fisico($itemEtapas, '13.4000'));
    $cierrePrincipal = $service->consultar($fact, $idEtapas);
    comprobar($cierrePrincipal['estado_fisico'] === 'DERIVADO' && $cierrePrincipal['items'][0]['cantidad_pnc'] === '13.4000'
        && $cierrePrincipal['items'][0]['cantidad_resuelta'] === '20.0000'
        && array_column($cierrePrincipal['proceso']['acciones_actuales'], 'codigo') === ['CIERRE'],
        'NC 20, PNC 13,4, Calidad completa y único paso restante cierre');
    comprobar($service->cerrar($fact, $idEtapas)['estado_comercial'] === 'CERRADA', 'el cierre no espera 6,6 inexistentes');

    $baldes = $crearAutorizada('123', [items(1, 40, $m1)]);
    $idBaldes = (int)$baldes['id'];
    $itemBaldes = (int)$baldes['items'][0]['id'];
    $service->recibir($bodega, $idBaldes, fisico($itemBaldes, 20, true));
    $service->recibir($bodega, $idBaldes, fisico($itemBaldes, 20, true));
    $partidas = $service->consultar($lab, $idBaldes)['calidad']['partidas'];
    [$balde1,$balde2] = array_map('intval', array_column($partidas, 'id'));
    comprobar(array_map('intval', array_column($partidas, 'recepcion')) === [1,2], 'dos partidas del mismo producto conservan su recepción');
    $service->evaluarCalidad($lab, $idBaldes, dictamen($balde1, 20, '16.8000'));
    $medio = $service->consultar($lab, $idBaldes);
    comprobar($medio['calidad']['estado'] === 'PARCIAL' && $medio['calidad']['cantidad_documental_pendiente'] === '20.0000'
        && $medio['items'][0]['disponible_movimiento'] === '16.8000'
        && array_column($medio['proceso']['acciones_actuales'], 'codigo') === ['MOVIMIENTO_FISICO','RESOLUCION_COMERCIAL','CONTROL_CALIDAD'],
        'primera partida habilita 16,8 físicos y la segunda conserva su saldo documental');
    rechaza(409, fn() => $service->evaluarCalidad($lab, $idBaldes, dictamen($balde1, 1, 0)), 'una partida completa no consume saldo de otra');
    $service->mover($bodega, $idBaldes, $pncManual + ['documento_folio'=>'801'] + fisico($itemBaldes, '16.8000'));
    $service->evaluarCalidad($lab, $idBaldes, dictamen($balde2, 20, '14.2000'));
    $baldesListos = $service->consultar($fact, $idBaldes);
    comprobar($baldesListos['calidad']['estado'] === 'COMPLETADO' && $baldesListos['calidad']['cantidad_efectiva'] === '31.0000'
        && $baldesListos['items'][0]['disponible_movimiento'] === '14.2000' && $baldesListos['items'][0]['disponible_resolucion'] === '40.0000',
        '40 documentales controladas suman 31 efectivos sin reducir saldo de NC');
    comprobar($service->resolver($fact, $idBaldes, $nc + fisico($itemBaldes, 40))['resolucion']['items'][0]['cantidad'] === '40.0000',
        'NC de 40 sigue válida después de determinar 31 efectivos');

    $vacio = $crearAutorizada('124', [items(1, 20, $m1)]);
    $idVacio = (int)$vacio['id'];
    $itemVacio = (int)$vacio['items'][0]['id'];
    $service->recibir($bodega, $idVacio, fisico($itemVacio, 20, true));
    $partidaVacia = (int)$service->consultar($lab, $idVacio)['calidad']['partidas'][0]['id'];
    $service->evaluarCalidad($lab, $idVacio, dictamen($partidaVacia, 20, 0));
    $vacioMedido = $service->consultar($fact, $idVacio);
    comprobar($vacioMedido['calidad']['estado'] === 'COMPLETADO' && $vacioMedido['calidad']['cantidad_efectiva'] === '0.0000'
        && $vacioMedido['estado_fisico'] === 'DERIVADO' && !$service->consultar($fact, $idVacio, 'movimientos')
        && !in_array('MOVIMIENTO_FISICO', array_column($vacioMedido['proceso']['acciones_actuales'], 'codigo'), true),
        'medición cero completa lo físico sin inventar movimiento ni reducir NC');
    $service->resolver($fact, $idVacio, $nc + fisico($itemVacio, 20));
    comprobar($service->cerrar($fact, $idVacio)['estado_comercial'] === 'CERRADA', 'el DEV medido en cero puede cerrarse con NC documental');

    $varios = $crearAutorizada('121', [items(1, 10, $m1),items(2, 5, $m1)]);
    $idVarios = (int)$varios['id'];
    [$va,$vb] = array_map('intval', array_column($varios['items'], 'id'));
    $lineasVarios = ['items'=>[...fisico($va,10,true)['items'], ...fisico($vb,5,true)['items']]];
    $service->recibir($bodega, $idVarios, $lineasVarios);
    $partidaVarios = (int)$service->consultar($lab, $idVarios)['calidad']['partidas'][0]['id'];
    $service->evaluarCalidad($lab, $idVarios, dictamen($partidaVarios, 10));
    $vistaVarios = $service->consultar($lab, $idVarios);
    comprobar(array_column(array_column($vistaVarios['items'], 'calidad'), 'estado') === ['COMPLETADO','PENDIENTE']
        && $vistaVarios['calidad']['estado'] === 'PARCIAL', 'el saldo de cada producto se evalúa por separado');
    comprobar($service->resumen($lab, ['scope'=>'laboratorio','numero'=>$varios['numero']])['productos_calidad_pendientes'] === 1,
        'KPI de Laboratorio cuenta solo el producto pendiente');

    $competido = $crearAutorizada('122', [items(1, 10, $m1)]);
    $idCompetido = (int)$competido['id'];
    $itemCompetido = (int)$competido['items'][0]['id'];
    $service->recibir($bodega, $idCompetido, fisico($itemCompetido, 10, true));
    $partidaCompetida = (int)$service->consultar($lab, $idCompetido)['calidad']['partidas'][0]['id'];
    $dosLab = array_column(paralelos($schema, "calidad:{$idCompetido}:{$partidaCompetida}:7", "calidad:{$idCompetido}:{$partidaCompetida}:8"), 'status');
    sort($dosLab);
    $resultadoCompetido = $service->consultar($lab, $idCompetido)['calidad'];
    comprobar($dosLab === [201,409] && count($resultadoCompetido['evaluaciones']) === 1 && $resultadoCompetido['cantidad_documental_controlada'] === '10.0000',
        'dos usuarios concurrentes no superan el saldo documental de la partida');
    $pdo->exec("UPDATE devolucion SET estado_comercial='CERRADA', estado_fisico='CERRADO' WHERE id=$id");
    $pdo->exec("INSERT INTO devolucion_historial (devolucion_id,area,accion) VALUES ($id,'CALIDAD','CALIDAD_REQUERIDA')");
    $historico = $service->consultar($lab, $id, 'detalle', 'laboratorio');
    comprobar($historico['calidad']['historico'] && !$historico['calidad']['evaluaciones']
        && !$historico['proceso']['acciones_actuales'] && $historico['estado_comercial'] === 'CERRADA',
        'un cierre histórico con PNC conserva sus datos sin gestión ni evaluaciones ficticias');
    echo "$comprobaciones comprobaciones correctas.\n";
} catch (Throwable $error) {
    $mensaje = $error instanceof PDOException ? 'Error PDO en la base de pruebas (SQLSTATE ' . $error->getCode() . ').' : $error->getMessage();
    fwrite(STDERR, $mensaje . ' Línea ' . $error->getLine() . ' del script/servicio.' . PHP_EOL);
    $salida = 1;
} finally {
    unset($service, $db, $pdo);
    if ($original !== null) $_ENV['DB_NAME'] = $original;
    else unset($_ENV['DB_NAME']);
    if ($creado && preg_match('/^test_devoluciones_[0-9a-f]{16}$/D', $schema)) {
        $admin->exec("DROP DATABASE `$schema`");
    }
}
exit($salida);
