<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit(2);

// Esquema desechable en loopback. No carga .env ni usa datos de Softland.
$root = dirname(__DIR__);
foreach (['Env', 'Database', 'Security', 'Services', 'AdminService', 'SharedServiceHelpers', 'AnalyticsService', 'GerenciaService'] as $clase) {
    require_once "$root/api/src/$clase.php";
}

$port = (int)env('TEST_CLIENTES_MYSQL_PORT', 3306);
$user = (string)env('TEST_CLIENTES_MYSQL_USER', 'root');
$password = (string)env('TEST_CLIENTES_MYSQL_PASSWORD', '');
$servidor = new PDO("mysql:host=127.0.0.1;port=$port;charset=utf8mb4", $user, $password, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$schema = 'test_accesos_gerencia_' . bin2hex(random_bytes(6));
$servidor->exec("CREATE DATABASE `$schema` CHARACTER SET utf8mb4");

try {
    $secret = bin2hex(random_bytes(32));
    $_ENV = array_replace($_ENV, ['DB_HOST'=>'127.0.0.1', 'DB_PORT'=>(string)$port, 'DB_NAME'=>$schema,
        'DB_USER'=>$user, 'DB_PASSWORD'=>$password, 'JWT_SECRET'=>$secret, 'APP_ENV'=>'production']);
    $db = new Database();
    $pdo = $db->mysql();
    $pdo->exec("CREATE TABLE usuario (id BIGINT PRIMARY KEY, nombre VARCHAR(80), email VARCHAR(100), codigo VARCHAR(30),
        area VARCHAR(40), is_admin INT DEFAULT 0, is_active INT DEFAULT 1, last_login DATETIME, fecha_creacion DATETIME);
        CREATE TABLE usuario_vendedor (usuario_id BIGINT, cod_vendedor VARCHAR(30), tipo CHAR(1));
        INSERT INTO usuario (id,nombre,email,area,is_admin,is_active) VALUES
        (71,'Gerencia prueba','gerencia@example.invalid','gerencia',0,1),
        (72,'Administración prueba','admin@example.invalid','administracion',0,1),
        (73,'Soporte administrador','soporte@example.invalid','otra',1,1),
        (74,'Acceso directo prueba','directo@example.invalid','otra',0,1),
        (75,'Acceso heredado prueba','heredado@example.invalid','otra',0,1),
        (76,'Contabilidad prueba','contabilidad@example.invalid','contabilidad',0,1),
        (78,'Aerosoles prueba','aerosoles@example.invalid','aerosoles',0,1),
        (79,'Cuenta inactiva','inactivo@example.invalid','otra',0,0),
        (82,'Sin acceso','sin-acceso@example.invalid','otra',0,1)");
    $ddlAdmin = explode('INSERT INTO `menu`', strstr(file_get_contents("$root/database/migrations/crear_tablas_admin.sql"), 'CREATE TABLE'), 2)[0];
    $pdo->exec($ddlAdmin);
    $muestrasUrl = '/src/modulo/gerencia/comercial/control-muestras/index.html';
    $pdo->exec("INSERT INTO menu (id,codigo,nombre,grupo,url) VALUES
        (101,'gerencia','Dashboard Comercial','Gerencia','/src/modulo/gerencia/dashboard-comercial/index.html'),
        (103,'facturacion_control_muestras','Control de Muestras','Facturación','$muestrasUrl'),
        (104,'aerosoles_control_muestras','Control de Muestras','Aerosoles','$muestrasUrl'),
        (105,'cobranza_control_notas_venta','Control de Notas de Venta','Cobranza','/src/modulo/cobranza/control-notas-venta/index.html'),
        (106,'cobranza_control_clientes','Control de Clientes','Cobranza','/src/modulo/cobranza/control-clientes/index.html'),
        (107,'cobranza_clientes_prospectos','Solicitudes C&P','Cobranza','/src/modulo/cobranza/clientes-prospectos/index.html'),
        (109,'gerencia_concurso_ventas','Concurso','Gerencia','/src/modulo/gerencia/comercial/concurso-ventas/2026/index.html'),
        (110,'administracion_concurso_ventas','Concurso','Administración','/src/modulo/admin/concurso-ventas/2026/index.html');
        INSERT INTO perfil (id,codigo,nombre,activo) VALUES (17,'gerencia','Gerencia',1),(22,'administracion','Administración',1),
        (39,'contabilidad','Contabilidad',1),(43,'aerosoles','Aerosoles',1),(51,'inactivo','Inactivo',0);
        INSERT INTO perfil_menu VALUES (17,101,1),(22,101,1),(39,105,0),(43,104,1),(51,101,1),(17,109,1),(22,110,1);
        INSERT INTO usuario_perfil VALUES (71,17,1),(72,22,1),(75,17,1),(76,39,1),(78,43,1);
        INSERT INTO usuario_menu VALUES (73,101,1),(74,101,1),(76,103,1),(76,105,1),(76,106,1),(76,107,1),(79,101,1),(82,101,0)");

    $checks = 0;
    $check = static function (bool $ok, string $caso) use (&$checks): void {
        if (!$ok) throw new RuntimeException($caso);
        $checks++;
    };
    $rechaza = static function (int $codigo, callable $operacion) use ($check): void {
        try { $operacion(); } catch (RuntimeException $error) {
            $check($error->getCode() === $codigo, "Se esperaba HTTP $codigo. " . $error->getMessage());
            return;
        }
        throw new RuntimeException("Faltó el rechazo HTTP $codigo");
    };
    $instantanea = static fn(): array => array_map(static fn($tabla) => $pdo->query("SELECT * FROM $tabla ORDER BY 1,2")->fetchAll(),
        ['menu','perfil_menu','usuario_menu','perfil','usuario_perfil']);
    $auth = new AuthService($db);
    $token = static fn(int $id): string => Security::jwt_encode_session(['sub'=>$id], $secret);
    $actor = static fn(int $id): array => $auth->current_user_payload($token($id), false);
    $navegacion = static fn(int $id): array => array_column($auth->me($token($id))['user']['menus'], 'codigo');
    $admin = new AdminService($db);
    $gerencia = new GerenciaService($db, new AnalyticsService($db));
    $control = 'gerencia_control_muestras';
    $ventas = 'gerencia_ventas_vendedor';
    $estadoVentas = static function (int $id) use ($gerencia, $actor): int {
        try {
            $gerencia->route($actor($id), 'GET', '/comercial/ventas-vendedor', [], []);
        } catch (RuntimeException $error) {
            if ($error->getCode() === 400 && $error->getMessage() !== 'Debe seleccionar un vendedor valido.') {
                throw $error;
            }
            return $error->getCode();
        }
        throw new RuntimeException('Ventas por Vendedor aceptó una consulta sin vendedorId');
    };
    $estadosEsperados = [71=>400,72=>400,73=>400,74=>403,75=>403,76=>403,78=>403,82=>403];
    $estadosAntes = array_map($estadoVentas, array_keys($estadosEsperados));
    $check($estadosAntes === array_values($estadosEsperados), 'La API de Ventas parte con los accesos esperados');
    $capacidades = static fn(int $id, ?string $contexto = null): array => ControlMuestrasAccess::resolver($db, $actor($id), $contexto);
    $check($capacidades(74)['detalleComercial'], 'El permiso individual general daba acceso derivado');
    $check($capacidades(75)['detalleComercial'], 'El permiso general heredado daba acceso derivado');
    $check(!$capacidades(76)['detalleComercial'] && !$capacidades(78)['detalleComercial'], 'Facturación y Aerosoles parten con la vista base');
    $menuAdmin = static fn(): array => array_column($admin->route($actor(73), 'GET', '/usuarios/76/menus', [], [])['data']['menus'], null, 'codigo');
    $catalogoAntes = $menuAdmin();
    $check(!isset($catalogoAntes[$control]) && !isset($catalogoAntes[$ventas]), 'Los menús derivados faltan en el catálogo administrativo');
    $check($catalogoAntes['cobranza_control_notas_venta']['activo'] && $catalogoAntes['cobranza_control_notas_venta']['directo'],
        'Control de Notas de Venta figura como activo y directo en Administración');

    $antes = $instantanea();
    $sql = file_get_contents("$root/database/migrations/registrar_accesos_comerciales_gerencia.sql");
    $pdo->exec($sql);
    $estadosDespues = array_map($estadoVentas, array_keys($estadosEsperados));
    foreach (array_keys($estadosEsperados) as $indice => $id) {
        echo "Ventas por Vendedor, usuario $id: HTTP {$estadosAntes[$indice]} antes, HTTP {$estadosDespues[$indice]} después.\n";
    }
    $check($estadosDespues === $estadosAntes, 'La migración conserva la autorización previa de Ventas por Vendedor');
    $catalogo = $menuAdmin();
    $idMuestras = $catalogo[$control]['id'];
    $idVentas = $catalogo[$ventas]['id'];
    $check($idMuestras !== $idVentas && !$catalogo[$control]['permitido'] && !$catalogo[$ventas]['permitido'],
        'Administración registra dos accesos independientes y Contabilidad no los hereda');
    $compartidos = array_filter($catalogo, static fn($menu) => $menu['url'] === $muestrasUrl);
    $check(count($compartidos) === 3 && count(array_unique(array_column($compartidos, 'id'))) === 3, 'Los tres menús mantienen IDs separados para la URL compartida');
    $despues = $instantanea();
    foreach (['id','menu_id','menu_id'] as $indice => $campo) {
        $despues[$indice] = array_values(array_filter($despues[$indice], static fn($fila) => !in_array((int)$fila[$campo], [$idMuestras,$idVentas], true)));
    }
    $check($despues === $antes, 'La migración preserva todo dato ajeno a sus dos menús');

    foreach ([71,72,73,74,75] as $id) {
        $codigos = array_column($actor($id)['menus'], 'codigo');
        $check(in_array($control, $codigos, true) && !in_array($ventas, $codigos, true) && $capacidades($id,$control)['detalleComercial'],
            "Se preserva Muestras y no se materializa Ventas por Vendedor para $id");
        $check(in_array($ventas, $navegacion($id), true) === ($estadosEsperados[$id] === 400),
            "La navegación de $id respeta la autorización original de Ventas por Vendedor");
    }
    $check($pdo->query("SELECT perfil_id FROM perfil_menu WHERE menu_id = $idMuestras ORDER BY perfil_id")->fetchAll(PDO::FETCH_COLUMN) === [17,22]
        && $pdo->query("SELECT usuario_id FROM usuario_menu WHERE menu_id = $idMuestras ORDER BY usuario_id")->fetchAll(PDO::FETCH_COLUMN) === [73,74]
        && !$pdo->query("SELECT menu_id FROM perfil_menu WHERE menu_id = $idVentas UNION ALL SELECT menu_id FROM usuario_menu WHERE menu_id = $idVentas")->fetch(),
        'Solo se copian permisos de Muestras; Ventas no recibe concesiones persistentes');
    $check(array_column($actor(74)['menus_directos'],'codigo') === ['gerencia',$control], 'Auth incorpora Muestras como permiso directo de una cuenta de otra área');
    $sesion = $auth->refresh($token(73));
    $check(in_array($ventas, array_column($sesion['user']['menus'], 'codigo'), true)
        && !in_array($ventas, array_column(Security::jwt_decode($sesion['token'], $secret)['menus'], 'codigo'), true),
        'Renovar la sesión muestra Ventas en la navegación sin incorporar el menú derivado al token');
    $pdo->exec('UPDATE usuario SET is_admin=0 WHERE id=73');
    $check($estadoVentas(73) === 403 && !in_array($ventas, $navegacion(73), true), 'Quitar administración retira Ventas aunque quede el permiso general');
    $pdo->exec('UPDATE usuario SET is_admin=1 WHERE id=73');
    $pdo->exec("UPDATE usuario SET area='otra' WHERE id=71");
    $check($estadoVentas(71) === 403 && !in_array($ventas, $navegacion(71), true), 'Cambiar de área retira Ventas aunque quede el perfil');
    $pdo->exec("UPDATE usuario SET area='gerencia' WHERE id=71");

    $admin->route($actor(73), 'POST', "/usuarios/74/menus/$idVentas", [], []);
    $check($estadoVentas(74) === 400, 'Una concesión explícita de Ventas sigue autorizando su ruta');
    $admin->route($actor(73), 'DELETE', "/usuarios/74/menus/$idVentas", [], []);
    $check($estadoVentas(74) === 403, 'Retirar la concesión explícita devuelve HTTP 403');
    $rechaza(403, fn() => $capacidades(82));
    $rechaza(403, fn() => $capacidades(78, $control));
    $rechaza(403, fn() => $capacidades(76, $control));

    $admin->route($actor(73), 'POST', "/usuarios/76/menus/$idMuestras", [], []);
    $check($menuAdmin()[$control]['directo'] && in_array($control, array_column($actor(76)['menus_directos'],'codigo'), true)
        && !in_array('gerencia', $navegacion(76), true) && !in_array($ventas, $navegacion(76), true), 'Contabilidad recibe solo Muestras de Gerencia');
    $check($capacidades(76,$control)['detalleComercial'] && !$capacidades(76,'facturacion_control_muestras')['detalleComercial'],
        'Dos accesos simultáneos mantienen sus respectivos contextos');
    foreach (['/comercial/resumen','/comercial/ventas-vendedor','/comercial/concurso-ventas/resumen'] as $ruta) {
        $rechaza(403, fn() => $gerencia->route($actor(76), 'GET', $ruta, [], []));
    }
    $admin->route($actor(73), 'DELETE', "/usuarios/76/menus/$idMuestras", [], []);
    $check(!$menuAdmin()[$control]['permitido'] && !$capacidades(76,'facturacion_control_muestras')['detalleComercial'],
        'Revocar Gerencia conserva Facturación y su vista base');
    $rechaza(403, fn() => $capacidades(76, $control));

    $admin->route($actor(73), 'DELETE', "/usuarios/74/menus/$idMuestras", [], []);
    $pdo->exec("UPDATE perfil_menu SET activo=0 WHERE perfil_id=17 AND menu_id=$idMuestras");
    $antesDeRepetir = $instantanea();
    $pdo->exec($sql);
    $check($instantanea() === $antesDeRepetir, 'Reaplicar conserva revocaciones de usuario y perfil con menús activos');
    $rechaza(403, fn() => $capacidades(74, $control));
    $pdo->exec("UPDATE menu SET activo=0 WHERE id=$idVentas");
    $antesDeRepetir = $instantanea();
    $pdo->exec($sql);
    $check($instantanea() === $antesDeRepetir, 'Reaplicar conserva también un menú desactivado');
    echo "OK $checks comprobaciones de migración y permisos de Gerencia en MariaDB temporal.\n";
} finally {
    $servidor->exec("DROP DATABASE `$schema`");
}
