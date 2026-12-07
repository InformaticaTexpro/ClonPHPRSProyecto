<?php
declare(strict_types=1);

// Autenticación aislada: fakes de MySQL, sin conexiones ni escrituras reales.
$sessionEnvironment = ['JWT_SECRET' => 'clave-exclusiva-para-pruebas-locales', 'APP_ENV' => 'production'];
function env(string $key, mixed $default = null): mixed { global $sessionEnvironment; return $sessionEnvironment[$key] ?? $default; }
require_once dirname(__DIR__) . '/api/src/Security.php';
require_once dirname(__DIR__) . '/api/src/Services.php';
require_once dirname(__DIR__) . '/api/src/SharedServiceHelpers.php';
require_once dirname(__DIR__) . '/api/src/ClienteProspectosAccess.php';
require_once dirname(__DIR__) . '/api/src/DevolucionesService.php';

final class Database
{
    public array $profiles = [], $writes = [], $vendorCodes = [], $directMenus = [], $profileMenus = [], $catalog = [];
    public int $reads = 0;
    public ?array $user;
    public function __construct()
    {
        $this->user = ['id' => 7, 'email' => 'test@example.invalid', 'nombre' => 'Prueba', 'area' => 'GERENCIA',
            'is_admin' => 1, 'is_active' => 1, 'password' => Security::hash_password_django('local-test')];
    }
    public function fetchOne(string $sql, array $params = []): ?array { $this->reads++; return str_contains($sql, 'FROM usuario u') ? $this->user : null; }
    public function fetchAll(string $sql, array $params = []): array
    {
        $this->reads++;
        return match (true) {
            str_contains($sql, 'p.id, p.codigo, p.nombre, p.descripcion, p.activo') => $this->profiles,
            str_contains($sql, 'FROM usuario_vendedor') => $this->vendorCodes,
            str_contains($sql, 'FROM usuario_menu um') => $this->directMenus,
            str_contains($sql, ') accesos ON') => $this->profileMenus,
            str_contains($sql, 'FROM menu m') => $this->catalog,
            default => [],
        };
    }
    public function execute(string $sql, array $params = []): int { $this->writes[] = $sql; return 1; }
}

$checks = 0;
function check(bool $ok, string $label): void { global $checks; if (!$ok) throw new RuntimeException('FALLO: ' . $label); $checks++; }
function rejects(callable $call): void
{
    try { $call(); } catch (RuntimeException $error) { check($error->getCode() === 401, 'rechazo 401'); return; }
    throw new RuntimeException('Se esperaba rechazo de autenticación.');
}
function claims(string $token): array { return Security::jwt_decode($token, env('JWT_SECRET')); }

foreach ([
    [[], 'general', 9 * 3600],
    [[['codigo' => 'ventas', 'nombre' => 'Ventas', 'activo' => true]], 'general', 9 * 3600],
    [[['codigo' => ' GERENCIA ', 'activo' => true]], 'gerencia', 30 * 86400],
    [[['codigo' => 'Geréncia', 'activo' => true]], 'gerencia', 30 * 86400],
    [[['nombre' => 'Gerencia', 'activo' => true]], 'gerencia', 30 * 86400],
    [[['codigo' => 'ventas', 'nombre' => 'Gerencia', 'activo' => true]], 'general', 9 * 3600],
    [[['codigo' => 'gerencia', 'activo' => false]], 'general', 9 * 3600],
] as [$profiles, $name, $duration]) {
    $token = Security::jwt_encode_session(['sub' => 7, 'perfiles' => $profiles], env('JWT_SECRET'));
    $data = claims($token);
    check($data['session_policy'] === $name, 'política por perfiles activos: ' . $name);
    check($data['session_warning_at'] - $data['iat'] === $duration, 'duración absoluta');
    check($data['exp'] - $data['session_warning_at'] === 60 && $data['session_warning_seconds'] === 60, 'ventana de 60 segundos');
}
$db = new Database(); $auth = new AuthService($db);
$login = $auth->login('prueba', 'local-test');
check(claims($login['token'])['session_policy'] === 'general', 'área/admin no eligen política');
$db->profiles = [['id' => 1, 'codigo' => 'gerencia', 'nombre' => 'Gerencia', 'activo' => 1]];
$management = $auth->refresh($login['token']);
check(claims($management['token'])['session_warning_at'] - claims($management['token'])['iat'] === 30 * 86400, 'refresh vuelve a cargar perfiles');
check($management['token'] !== $login['token'] && $auth->refresh($management['token'])['token'] !== $management['token'], 'JWT nuevo incluso dentro del mismo segundo');
$db->profiles = [];
$normal = $auth->refresh($management['token']);
check(claims($normal['token'])['session_policy'] === 'general' && claims($normal['token'])['exp'] - claims($normal['token'])['iat'] === 9 * 3600 + 60, 'retirar Gerencia aplica 9h en la renovación');
$warning = Security::jwt_encode(['sub' => 7], env('JWT_SECRET'), 60, time() - 30);
check($auth->refresh($warning)['ok'], 'renovación durante ventana válida');
$expired = Security::jwt_encode(['sub' => 7], env('JWT_SECRET'), 60, time() - 61);
$before = $db->reads; rejects(fn() => $auth->refresh($expired));
check($db->reads === $before, 'expirado se rechaza antes de consultar MySQL');
$boundary = Security::jwt_encode(['sub' => 7], env('JWT_SECRET'), 60, time() - 60);
rejects(fn() => $auth->refresh($boundary));
$parts = explode('.', $normal['token']); $parts[2][0] = $parts[2][0] === 'A' ? 'B' : 'A';
rejects(fn() => $auth->refresh(implode('.', $parts)));
$db->user['is_active'] = 0; rejects(fn() => $auth->refresh($normal['token']));
$db->user = null; rejects(fn() => $auth->refresh($normal['token']));
$sessionEnvironment['SESSION_TEST_ACTIVE_SECONDS'] = '5';
check(Security::sessionPolicyForProfiles([])['activeSeconds'] === 9 * 3600, 'producción ignora tiempos de prueba');
$sessionEnvironment['APP_ENV'] = 'local';
check(Security::sessionPolicyForProfiles([])['activeSeconds'] === 5 && Security::sessionPolicyForProfiles([])['warningSeconds'] === 60, 'tiempo reducido solo mediante configuración local explícita');
unset($sessionEnvironment['SESSION_TEST_ACTIVE_SECONDS']);
check(Security::sessionPolicyForProfiles([])['activeSeconds'] === 9 * 3600, 'local sin override conserva defaults');

// Prueba de rutas sin emitir cookies reales: captura los efectos del adaptador HTTP.
function require_bearer_token(): string { global $routeToken; if (!$routeToken) throw new RuntimeException('Token requerido', 401); return $routeToken; }
function clear_auth_cookie(): void { global $clears; $clears++; }
function set_auth_cookie(string $token): void { global $cookieToken; $cookieToken = $token; }
class SessionRouteResponse extends RuntimeException { public function __construct(public array $response) { parent::__construct(); } }
function json_response(array $response): never { throw new SessionRouteResponse($response); }
$route = require dirname(__DIR__) . '/api/routes/auth.php';
$db = new Database(); $services = ['auth' => new AuthService($db), 'recovery' => new RecoveryService($db)];
$clears = 0; $routeToken = '';
foreach (['', $expired, 'token-invalido'] as $routeToken) {
    try { $route('POST', '/logout', [], [], $services); } catch (SessionRouteResponse $result) { check($result->response['ok'], 'logout sin token válido'); }
}
check($clears === 3, 'logout idempotente limpia cookie siempre');
$routeToken = $normal['token']; $cookieToken = '';
try { $route('POST', '/refresh', [], [], $services); } catch (SessionRouteResponse $result) {
    check($cookieToken === $result->response['token'] && $cookieToken !== $routeToken, 'refresh sincroniza JWT y cookie');
}

$db->user['area'] = 'jefatura_comercial';
$db->user['is_admin'] = 0;
$db->profiles = [
    ['id'=>1,'codigo'=>'jefe_comercial','activo'=>1],
    ['id'=>2,'codigo'=>'ventas','activo'=>1],
];
$ventasMenu = ['id'=>11,'codigo'=>VentasPropiasAccess::DASHBOARD,'nombre'=>'Dashboard Ventas','grupo'=>'Ventas','url'=>'/src/modulo/ventas/dashboard/index.html'];
$jefaturaMenu = ['id'=>12,'codigo'=>'jefatura_comercial','nombre'=>'Dashboard Comercial','grupo'=>'Jefatura Comercial','url'=>'/src/modulo/jefatura-comercial/dashboard/index.html'];
$db->catalog = [$ventasMenu,$jefaturaMenu];
$p = ['cod_vendedor'=>'10001','tipo'=>'P'];
$c = ['cod_vendedor'=>'10002','tipo'=>'C'];
$c2 = ['cod_vendedor'=>'10003','tipo'=>'C'];
$auth = $services['auth'];
$previousToken = $normal['token'];
$dashboardRoute = require dirname(__DIR__) . '/api/routes/dashboard.php';
function require_current_user(bool $inicializarMenus = true): array
{
    global $auth;
    return $auth->current_user_payload(require_bearer_token(), $inicializarMenus);
}
$analytics = new class($db) {
    use SharedServiceHelpers;
    public function __construct(private Database $db) {}
    public function resumen(array $actor, array $query): array { return $this->vendorCodes($actor); }
};
$dashboardServices = ['analytics'=>$analytics,'dashboard'=>null,'concurso_ventas'=>null,'gerencia'=>null];
foreach ([
    [[], [$ventasMenu], [], false],
    [[$c], [], [$ventasMenu], false],
    [[$p], [], [], false],
    [[$p], [$ventasMenu], [], true],
    [[$p,$c,$c2], [], [$ventasMenu], true],
    [[$c], [$ventasMenu], [], false],
] as [$codes,$profileMenus,$directMenus,$allowed]) {
    $db->vendorCodes = $codes;
    $db->profileMenus = [$jefaturaMenu,...$profileMenus];
    $db->directMenus = $directMenus;
    $login = $auth->login('prueba','local-test');
    $refreshed = $auth->refresh($previousToken);
    $routeToken = $previousToken = $refreshed['token'];
    $me = $auth->me($routeToken);
    foreach ([$login,$refreshed,$me] as $context) {
        check(in_array(VentasPropiasAccess::DASHBOARD,array_column($context['allMenus'],'codigo'),true),'El catálogo de sesión conserva Ventas');
        check(VentasPropiasAccess::tienePermisoVentas($context['user']) === $allowed,'Permiso consistente en login, refresh y /me');
    }
    foreach ([claims($login['token']),claims($routeToken),require_current_user(false)] as $actor) {
        check(VentasPropiasAccess::ventasHabilitadas($actor) === $allowed,'Claims y current user conservan la regla P + permiso');
        check($actor['vendedores'] === $codes,'Sesión conserva los códigos comerciales propios');
    }
    try {
        $dashboardRoute('GET','/resumen',[],[],$dashboardServices);
        throw new LogicException('Sin respuesta de Dashboard Ventas');
    } catch (SessionRouteResponse $result) {
        check($allowed && $result->response === array_column($codes,'cod_vendedor'),'Dashboard recibe exactamente el scope P+C');
    } catch (RuntimeException $error) {
        check(!$allowed && $error->getCode() === 403 && $error->getMessage() === 'Sin acceso a Ventas propias.','Dashboard rechaza sin P o sin permiso');
    }
}

// Las rutas reales despachan a dobles de lectura, excepto Devoluciones, que usa el contexto real.
$routes = [];
foreach (['dashboard','cartera','ventas','cotizaciones','clientes-prospectos','devoluciones'] as $name) {
    $routes[$name] = require dirname(__DIR__) . "/api/routes/$name.php";
}
$commercial = new class($db) {
    use SharedServiceHelpers;
    public function __construct(private Database $db) {}
    public function route(array $actor, string $method, string $path, array $query, array $body): array
    {
        return ['route'=>$path,'codes'=>$this->vendorCodes($actor)];
    }
    public function __call(string $method, array $arguments): array
    {
        return ['route'=>$method,'codes'=>$this->vendorCodes($arguments[0])];
    }
};
$cp = new class {
    public function route(array $actor, string $method, string $path, array $query, array $body): array
    {
        ClienteProspectosAccess::authorize($actor, ($query['ambito'] ?? '') === 'gestion' ? 'gestion' : 'ventas');
        return ['method'=>$method,'path'=>$path,'query'=>$query,'body'=>$body];
    }
};
$routeServices = ['analytics'=>$commercial,'dashboard'=>$commercial,'concurso_ventas'=>$commercial,'gerencia'=>$commercial,
    'ventas'=>$commercial,'sales'=>$commercial,'cotizaciones'=>$commercial,'cliente_solicitudes'=>$cp,'devoluciones'=>new DevolucionesService($db)];
$screenPaths = [
    VentasPropiasAccess::DASHBOARD=>'/src/modulo/ventas/dashboard/index.html',
    VentasPropiasAccess::ASIGNADAS=>'/src/modulo/ventas/ventas/index.html',
    VentasPropiasAccess::HISTORIAL=>'/src/modulo/ventas/historial-cliente/index.html',
    VentasPropiasAccess::SOLICITUDES=>'/src/modulo/ventas/clientes-prospectos/index.html',
    VentasPropiasAccess::COTIZACIONES=>'/src/modulo/ventas/cotizaciones/index.html',
    VentasPropiasAccess::DEVOLUCIONES=>'/src/modulo/ventas/devoluciones/index.html',
];
$screens=[];
foreach($screenPaths as $code=>$url) $screens[$code]=['id'=>20+count($screens),'codigo'=>$code,'nombre'=>$code,'grupo'=>'Ventas','url'=>$url];
$all = array_keys($screens);
$dashboard = [VentasPropiasAccess::DASHBOARD];
$asignadas = [VentasPropiasAccess::ASIGNADAS];
$shared = [...$dashboard,...$asignadas];
$operations = [
    ['dashboard','GET','/resumen',$dashboard,'resumen'],
    ['dashboard','GET','/ventas-mes',$shared,'ventasMes'],
    ['dashboard','GET','/compartidos',$shared,'compartidos'],
    ['dashboard','GET','/asignados',$asignadas,'asignados'],
    ['dashboard','POST','/compartir',$asignadas,'/compartir'],
    ['cartera','GET','/',$dashboard,'cartera'],
    ['ventas','GET','/detalle/1',$shared,'/detalle/1'],
    ['ventas','GET','/historial-cliente',[VentasPropiasAccess::HISTORIAL],'/historial-cliente'],
    ['cotizaciones','GET','/',[VentasPropiasAccess::COTIZACIONES],'/'],
    ['cotizaciones','GET','/resumen',[VentasPropiasAccess::COTIZACIONES],'/resumen'],
    ['cotizaciones','GET','/detalle/1',[VentasPropiasAccess::COTIZACIONES],'/detalle/1'],
    ['cotizaciones','GET','/dashboard/resumen',$dashboard,'/resumen'],
    ['cotizaciones','GET','/dashboard/detalle/1',$dashboard,'/detalle/1'],
    ['devoluciones','GET','/contexto',[VentasPropiasAccess::DEVOLUCIONES],null],
    ['devoluciones','GET','/catalogos',[VentasPropiasAccess::DEVOLUCIONES],null],
    ['ventas','GET','/folio/1',[],null],
];
$other = ['cod_vendedor'=>'99','tipo'=>'T'];
$matrix = [[[],$all],[[$c],$all],[[$p],[]]];
foreach ($all as $menu) $matrix[] = [[$p],[$menu]];
$matrix[] = [[$p,$c,$c2,$other],$all];
$db->profiles = [ ['id'=>1,'codigo'=>'jefe_comercial','activo'=>1] ];
foreach ($matrix as $case=>[$relations,$permissions]) {
    $db->vendorCodes=$relations;
    $db->profileMenus=[$jefaturaMenu];
    $db->directMenus=array_map(static fn($code)=>$screens[$code],$permissions);
    $expectedCodes=array_column(array_filter($relations,static fn($row)=>in_array($row['tipo'],['P','C'],true)),'cod_vendedor');
    foreach ($operations as [$name,$method,$path,$required,$target]) {
        $allowed=in_array($p,$relations,true) && (bool)array_intersect($permissions,$required);
        $label="$case $name $method $path";
        $query=$name==='devoluciones'?['scope'=>'ventas']:[];
        try {
            $routes[$name]($method,$path,$query,[],$routeServices);
            throw new LogicException('Sin respuesta: '.$label);
        } catch (SessionRouteResponse $result) {
            check($allowed,'Solo la pantalla autorizada despacha: '.$label);
            if ($target!==null) check($result->response===['route'=>$target,'codes'=>$expectedCodes],'Operación acotada y códigos propios: '.$label);
        } catch (RuntimeException $error) {
            check(!$allowed && $error->getCode()===403,'Menú concreto requerido: '.$label);
        }
    }
}
$cpOperations = [
    ['GET','/contexto'],['GET','/mis-solicitudes'],['GET','/resumen'],['GET','/prospectos/1'],
    ['POST','/prospectos'],['PATCH','/prospectos/1'],['POST','/prospectos/1/enviar'],
    ['GET','/fichas/1'],['POST','/fichas'],['PUT','/fichas/1'],['POST','/fichas/1/enviar'],
    ['GET','/1/historial'],['GET','/validar-rut'],['GET','/ciclos'],['GET','/ciclos/1'],
];
$cpMenu = $screens[VentasPropiasAccess::SOLICITUDES];
$db->user['area']='ventas';
foreach ([
    [[],[$cpMenu],0], [[$c],[$cpMenu],0], [[$p],[],0], [[$p],[$cpMenu],0],
    [[$p,$c],[$cpMenu],0], [[$p,$c],[$cpMenu],1],
] as [$relations,$menus,$adminFlag]) {
    $db->vendorCodes=$relations;
    $db->directMenus=$menus;
    $db->user['is_admin']=$adminFlag;
    // La última variante se identifica solo por área y mantiene su condición de administrador.
    if ($adminFlag) {
        $db->profiles=[];
        $db->user['area']='jefatura_comercial';
    }
    foreach ([...$cpOperations,['GET','/gestion'],['POST','/ciclos/1/liberar']] as [$method,$path]) {
        foreach ([[],['ambito'=>'gestion']] as $query) {
            try {
                $routes['clientes-prospectos']($method,$path,$query,[],[]);
                throw new LogicException('C&P despachó una ruta para Jefatura: '.$path);
            } catch (RuntimeException $error) {
                check($error->getCode()===403,'C&P bloquea Jefatura antes del servicio: '.$method.' '.$path);
            }
        }
    }
}
$db->profiles = [['id'=>2,'codigo'=>'ventas','activo'=>1]];
$db->user['id']=8;
$db->user['area']='ventas';
$db->user['is_admin']=0;
$routeToken=Security::jwt_encode_session(['sub'=>8],env('JWT_SECRET'));
$db->vendorCodes=[$c];
$db->directMenus=[$cpMenu];
foreach ($cpOperations as [$method,$path]) {
    $body=['codigo_vendedor'=>$c['cod_vendedor']];
    try {
        $routes['clientes-prospectos']($method,$path,[],$body,$routeServices);
        throw new LogicException('Sin respuesta C&P para vendedor normal: '.$path);
    } catch (SessionRouteResponse $result) {
        check($result->response===['method'=>$method,'path'=>$path,'query'=>[],'body'=>$body],'C&P conserva despacho normal: '.$path);
    }
}
foreach ($operations as [$name,$method,$path,,$target]) {
    try {
        $routes[$name]($method,$path,$name==='devoluciones'?['scope'=>'ventas']:[],[],$routeServices);
        throw new LogicException('Sin respuesta para vendedor normal');
    } catch (SessionRouteResponse $result) {
        check($target===null || $result->response===['route'=>$target,'codes'=>[$c['cod_vendedor']]],'Ruta histórica para vendedor normal: '.$path);
    }
}
echo "OK: $checks comprobaciones de sesión/autenticación con fakes, sin conexiones ni escrituras reales.\n";
