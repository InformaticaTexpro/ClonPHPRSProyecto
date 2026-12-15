<?php
declare(strict_types=1);

foreach (['Env','SharedServiceHelpers','Security','VentasPropiasAccess','NotasVentaService','AnalyticsService',
    'VentasService','GerenciaService','CobranzaService','ClienteClasificacionOverrideService','JefaturaComercialService'] as $class) {
    require_once __DIR__."/../api/src/$class.php";
}

final class NotasFixture extends PDO
{
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        if (!preg_match('/^SELECT\b/i', $query)) throw new LogicException('Softland debe ser de solo lectura');
        $query = str_replace('[PRODIN].[softland].', '', $query);
        $query = preg_replace('/CONVERT\(varchar\(10\),\s*([\w.]+),\s*23\)/i','DATE($1)',$query);
        $query = preg_replace('/CONVERT\(varchar\((?:250|max)\),\s*([\w.]+)\)/i','CAST($1 AS TEXT)',$query);
        if (str_starts_with($query, 'SELECT DISTINCT TOP (15) ')) {
            $query = str_replace('SELECT DISTINCT TOP (15) ', 'SELECT DISTINCT ', $query) . ' LIMIT 15';
        }
        return parent::prepare(str_replace('OFFSET ? ROWS FETCH NEXT ? ROWS ONLY','LIMIT ?,?',$query),$options);
    }
}

final class Database
{
    public function __construct(private PDO $db) {}
    public function softland(): PDO { return $this->db; }
    public function fetchAll(string $sql, array $params): array
    {
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}

$pdo = new NotasFixture('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$pdo->exec("CREATE TABLE usuario_vendedor(usuario_id INT,cod_vendedor TEXT,tipo TEXT);
    INSERT INTO usuario_vendedor VALUES (1,'09','P'),(1,'20','C'),(1,'88','T'),(2,'70','P');
    CREATE TABLE nw_nventa(NVNumero INT PRIMARY KEY,nvFem TEXT,nvEstado TEXT,nvNetoExento REAL,nvNetoAfecto REAL,nvMonto REAL,
        CodAux TEXT,VenCod TEXT,CotNum INT,NumOC TEXT,nvFeEnt TEXT,NomCon TEXT,CodBode TEXT,nvObser TEXT);
    INSERT INTO nw_nventa VALUES
        (308698,'2026-12-10 09:00:00','P',0,373800,444822,'89996200','09',7,'OC9','2026-12-22','Contacto','B1','Observación'),
        (308699,'2026-12-11','A',0,0,0,'CLI','20',NULL,NULL,NULL,NULL,NULL,NULL),
        (308700,'2026-12-05','C',100,0,100,'CLI2','09',NULL,NULL,NULL,NULL,NULL,NULL),
        (308701,'2026-11-04','N',10,0,10,'CLI','09',NULL,NULL,NULL,NULL,NULL,NULL),
        (308702,'2027-01-01','A',5,0,5,'CLI','09',NULL,NULL,NULL,NULL,NULL,NULL),
        (308703,'2026-12-12','A',900,0,900,'FUERA_T','88',NULL,NULL,NULL,NULL,NULL,NULL),
        (308704,'2026-12-13','A',1000,0,1000,'FUERA_P','70',NULL,NULL,NULL,NULL,NULL,NULL);
    CREATE TABLE cwtauxi(CodAux TEXT,NomAux TEXT);
    INSERT INTO cwtauxi VALUES ('89996200','ENVASES DEL PACIFICO S.A.'),('CLI','Otro cliente'),('CLI2','Otra empresa'),
        ('SIN_NV','Cliente sin NV'),('FUERA_T','Cliente temporal'),('FUERA_P','Cliente de otro vendedor');
    CREATE TABLE cwtvend(VenCod TEXT,VenDes TEXT);
    INSERT INTO cwtvend VALUES ('09','Vendedor Químicos'),('20','Coordinación');
    CREATE TABLE iw_tprod(CodProd TEXT,DesProd TEXT);
    INSERT INTO iw_tprod VALUES ('PQ03090020','Catálogo'),('OTRO','Producto del catálogo');
    CREATE TABLE nw_detnv(NVNumero INT,nvLinea INT,CodProd TEXT,DetProd TEXT,CodUMed TEXT,nvCant REAL,
        nvPrecio REAL,nvSubTotal REAL,nvTotDesc REAL,nvTotLinea REAL,nvFecCompr TEXT);
    INSERT INTO nw_detnv VALUES
        (308698,1,'PQ03090020','WILL (ENV. 20 KGS)','KG',60,7789,467340,93540,373800,NULL),
        (308698,2,'OTRO',' ','UN',23.9995999999999,0,0,0,0,NULL);
    CREATE TABLE iw_gsaen(NVNumero INT,Tipo TEXT,Estado TEXT,Folio INT,Fecha TEXT,NroInt INT);
    INSERT INTO iw_gsaen VALUES
        (308698,'S','V',123456,'2026-12-10',10),(308698,'S','V',123480,'2026-12-11',11),
        (308698,'F','V',382105,'2026-12-11',12),(308698,'F','V',382106,'2026-12-11',13),
        (308698,'S','A',9999,'2026-12-11',14),(308698,'F','A',9999,'2026-12-11',15),
        (308698,'D','V',9999,'2026-12-11',16),(308699,'F','V',9999,'2026-12-11',17);");
$db = new Database($pdo);
$service = new NotasVentaService($db);
$actor = ['sub'=>1,'area'=>'Ventas','menus'=>[['codigo'=>VentasPropiasAccess::NOTAS_VENTA]]];
$period = ['desde'=>'2026-12-01','hasta'=>'2026-12-31'];
$get = static fn(string $path,array $query=[],?array $user=null): array => $service->route($user??$actor,'GET',$path,$query+$period);
$checks=0;
$check=static function(bool $condition,string $label) use (&$checks): void {
    if (!$condition) throw new RuntimeException($label);
    $checks++;
};
$denied=static function(callable $call,int $status) use ($check): void {
    try { $call(); } catch (RuntimeException $error) {
        $check($error->getCode()===$status,'HTTP esperado: '.$status.' recibido: '.$error->getMessage());
        return;
    }
    $check(false,'HTTP esperado: '.$status);
};
$denied(fn()=>$get('/',[],['sub'=>1]),403);
$denied(fn()=>$get('/', ['vendedor'=>'70']),403);
$denied(fn()=>$get('/detalle/308704'),404);
$denied(fn()=>$service->route($actor,'POST','/',[]),404);
$denied(fn()=>$get('/', ['estado'=>'X']),422);
$denied(fn()=>$get('/', ['numero'=>'1 OR 1']),422);
$check(array_column($get('/')['notas'],'NVNumero')===[308699,308698,308700],'Mes, orden, límite exclusivo, P/C y exclusión de T');
$check($get('/')['notas'][0]['total']==0,'NV de monto cero');
$check($get('/', ['page'=>2,'limit'=>1])['notas'][0]['NVNumero']===308698,'Paginación');
$check($get('/', ['desde'=>'2024-01-01','hasta'=>'2027-01-31'])['total']===5,'Rango de varios años sin restricción anual');
$check(array_column($get('/', ['desde'=>'2026-12-10','hasta'=>'2026-12-10'])['notas'],'NVNumero')===[308698],
    'El mismo día incluye registros con hora y excluye el día siguiente');
$denied(fn()=>$get('/', ['desde'=>'2026-12-12','hasta'=>'2026-12-10']),422);
$denied(fn()=>$get('/resumen', ['desde'=>'2026-02-30']),422);
$denied(fn()=>$get('/filtros', ['hasta'=>'10-12-2026']),422);
$today=new DateTimeImmutable('today',new DateTimeZone('America/Santiago'));
$check($service->route($actor,'GET','/',[])===$get('/', ['desde'=>$today->format('Y-m-01'),'hasta'=>$today->format('Y-m-d')]),
    'Fechas predeterminadas según Santiago');
$check($get('/filtros')['estados']===['A'=>'Aprobada','C'=>'Concluida','N'=>'Nula','P'=>'Pendiente'],'Mapeo oficial de estados');
$check(array_column($get('/filtros')['vendedores'],'codigo')===['09','20'],'Filtro vendedor propio');
foreach (['A'=>308699,'C'=>308700,'N'=>308701,'P'=>308698] as $state=>$id) {
    $check(in_array($id,array_column($get('/', ['estado'=>$state,'desde'=>'2026-11-01'])['notas'],'NVNumero'),true),"Filtro estado $state");
}
$check($get('/', ['cliente'=>'ENVASES'])['total']===1&&$get('/', ['cliente'=>'89996200'])['total']===1,'Búsqueda por cliente y código');
$check($get('/', ['cliente'=>'%'])['total']===0,'Los comodines se escapan');
$check($get('/', ['numero'=>'308698'])['total']===1,'Búsqueda número NV');
$summary=$get('/resumen');
$check($summary===['ok'=>true,'cantidad'=>5,'cantidadPeriodo'=>3,'netoPeriodo'=>373900.0],'Tres KPI con conteo general y neto del rango');
$detail=$get('/detalle/308698');
$check($detail['nota']['cliente']==='ENVASES DEL PACIFICO S.A.'&&$detail['nota']['vendedor']==='Vendedor Químicos','Joins cliente y vendedor');
$check($detail['nota']['total']==444822&&$detail['detalle'][0]['nvTotDesc']==93540&&$detail['detalle'][0]['nvTotLinea']==373800,'Totales de cabecera y descuento de línea independientes');
$check(array_column($detail['detalle'],'producto')===['WILL (ENV. 20 KGS)','Producto del catálogo'],'Descripción de línea y respaldo de producto');
$jefe=['sub'=>3]+$actor+['perfiles'=>[['codigo'=>'jefe_comercial']],'vendedores'=>[['cod_vendedor'=>'09','tipo'=>'P']]];
$check($get('/',[],$jefe)['total']===2,'Jefatura conserva su alcance de Ventas propias');
$check($get('/', ['vendedor'=>'70'],['sub'=>2,'area'=>'Gerencia'])['total']===1,'Gerencia conserva su alcance global');
$check($get('/detalle/308704',[],['sub'=>2,'is_admin'=>true])['nota']['VenCod']==='70','Acceso administrativo global');
$find = static fn(string $term, ?array $user=null): array => array_column($get('/clientes', ['q'=>$term], $user)['clientes'],'codigo');
$check($find('89996240')===[] && $find('89996200')===['89996200'],'Autocomplete por código');
$check($find('pacifico')===['89996200'],'Autocomplete por nombre');
$check($find('cli')===['CLI2','CLI'],'Autocomplete en ambos códigos P/C sin duplicados ni clientes sin NV');
$check($find('SIN_NV')===[],'Clientes sin NV excluidos');
$check($find('FUERA')===[],'Cliente de un tercero o con vínculo T excluido');
$check($find('FUERA',['sub'=>2,'area'=>'Gerencia'])===['FUERA_P','FUERA_T'],'Autocomplete global autorizado');
$check($find('%_')===[],'Comodines del autocomplete se escapan');
$denied(fn()=>$get('/clientes',['q'=>'cli'],['sub'=>1]),403);
$selectedNotes = array_column($get('/', ['clienteCod'=>'CLI','cliente'=>'Otro'])['notas'],'NVNumero');
$check($selectedNotes===[308699], 'Selección exacta por CodAux: '.json_encode($selectedNotes));
$check($get('/resumen', ['clienteCod'=>'CLI'])['cantidadPeriodo']===1,'Resumen respeta el código seleccionado');
$check(array_column($detail['guias'],'folio')===[123456,123480],'Varias guías S vigentes, sin anulaciones ni otros tipos');
$check(array_column($detail['facturas'],'folio')===[382105,382106],'Varias facturas F vigentes, sin anulaciones ni otras NV');
$check($detail['guias'][0]===['folio'=>123456,'fecha'=>'2026-12-10','nroInterno'=>10],'Fecha y número interno reales');
$emptyDetail = $get('/detalle/308700');
$check($emptyDetail['guias']===[] && $emptyDetail['facturas']===[],'Detalle sin documentos conserva ambos arrays');
$orders = [
    'numero'=>[[308698,308699,308700],[308700,308699,308698]],
    'fecha'=>[[308700,308698,308699],[308699,308698,308700]],
    'clienteCod'=>[[308698,308699,308700],[308700,308699,308698]],
    'cliente'=>[[308698,308700,308699],[308699,308700,308698]],
    'vendedor'=>[[308700,308698,308699],[308699,308700,308698]],
    'estado'=>[[308699,308700,308698],[308698,308700,308699]],
    'neto'=>[[308699,308700,308698],[308698,308700,308699]],
];
foreach ($orders as $column=>[$ascending,$descending]) {
    $check(array_column($get('/', ['orden'=>$column,'direccion'=>'asc'])['notas'],'NVNumero')===$ascending,"Orden $column ascendente");
    $check(array_column($get('/', ['orden'=>$column,'direccion'=>'DESC'])['notas'],'NVNumero')===$descending,"Orden $column descendente");
}
$check($get('/', ['orden'=>'n.nvMonto','direccion'=>'asc'])===$get('/'),'Columna inválida usa orden por defecto');
$check($get('/', ['orden'=>'neto','direccion'=>'desc, n.nvMonto'])===$get('/'),'Dirección inválida usa orden por defecto');
$check($get('/', ['orden'=>'neto','direccion'=>'asc','page'=>2,'limit'=>1])['notas'][0]['NVNumero']===308700,'Orden antes de paginar');
$check(array_column($get('/', ['orden'=>'cliente','direccion'=>'asc','vendedor'=>'09'])['notas'],'NVNumero')===[308698,308700],
    'Orden y filtros se combinan');
$pdo->exec("WITH RECURSIVE nums(i) AS (SELECT 1 UNION ALL SELECT i+1 FROM nums WHERE i<16)
    INSERT INTO cwtauxi SELECT 'TEST'||i, 'Autocompletado '||i FROM nums;
    WITH RECURSIVE nums(i) AS (SELECT 1 UNION ALL SELECT i+1 FROM nums WHERE i<16)
    INSERT INTO nw_nventa(NVNumero,CodAux,VenCod) SELECT i,'TEST'||i,'09' FROM nums;");
$check(count($find('Autocompletado'))===15,'Autocomplete limitado a 15 coincidencias');

$pdo->exec("CREATE TABLE usuario(id INT,nombre TEXT,area TEXT,is_active INT);
    CREATE TABLE usuario_perfil(usuario_id INT,perfil_id INT,activo INT);
    CREATE TABLE perfil(id INT,codigo TEXT,activo INT);
    CREATE TABLE jefatura_comercial_supervision(supervisor_usuario_id INT,vendedor_usuario_id INT,activo INT);
    INSERT INTO usuario VALUES (1,'Ana','ventas',1),(2,'Externo','ventas',1),(4,'Beatriz','ventas',1),(5,'Inactivo','ventas',0);
    INSERT INTO perfil VALUES (1,'ventas',1);
    INSERT INTO usuario_perfil VALUES (1,1,1),(2,1,1),(4,1,1),(5,1,1);
    INSERT INTO usuario_vendedor VALUES (4,'20','C'),(4,'40','C'),(4,'42','C'),(4,'41','T'),(5,'50','P'),(1,' 20 ','C');
    INSERT INTO nw_nventa VALUES
        (308705,'2026-12-14','A',0,70,70,'CLI','40',NULL,NULL,NULL,NULL,NULL,NULL),
        (308706,'2026-12-15','A',0,30,30,'CLI2','42',NULL,NULL,NULL,NULL,NULL,NULL),
        (308707,'2026-12-15','A',0,800,800,'CLI','41',NULL,NULL,NULL,NULL,NULL,NULL),
        (308708,'2026-12-15','A',0,900,900,'CLI','50',NULL,NULL,NULL,NULL,NULL,NULL);
    INSERT INTO jefatura_comercial_supervision VALUES (3,1,1),(3,4,1),(3,2,0),(3,5,1),(6,2,1);");
$analytics = new AnalyticsService($db);
$supervision = new JefaturaComercialService(new JefaturaComercialScopeService($db), $analytics,
    new VentasService($db, $analytics), new GerenciaService($db, $analytics),
    new CobranzaService($db, $analytics, new ClienteClasificacionOverrideService($db)), $service);
$permiso = 'jefatura_comercial_notas_venta';
$supervisor = ['sub'=>3,'perfiles'=>[['codigo'=>'jefe_comercial']], 'menus'=>[['codigo'=>$permiso]]];
$admin = ['sub'=>6,'is_admin'=>1];
$sinEquipo = ['sub'=>7,'is_admin'=>1];
$getSupervision = static fn(string $path = '', array $query = [], ?array $user = null): array =>
    $supervision->route($user ?? $supervisor, 'GET', '/notas-venta'.$path, $query + $period);
$check($getSupervision('/contexto')['vendedores'] === [
    ['usuarioId'=>1,'nombre'=>'Ana','codigoPrincipal'=>'09'],
    ['usuarioId'=>4,'nombre'=>'Beatriz','codigoPrincipal'=>'20'],
], 'Un registro por vendedor supervisado: P preferente y fallback C');
$check(array_column($getSupervision('/contexto', [], $admin)['vendedores'], 'usuarioId') === [2]
    && $getSupervision('/contexto', [], $sinEquipo)['vendedores'] === [],
    'Admin usa sus supervisiones y entra con equipo vacío');
$denied(fn()=>$getSupervision('/contexto', [], ['sub'=>1,'menus'=>[['codigo'=>$permiso]]]),403);
$denied(fn()=>$getSupervision('/contexto', [], ['sub'=>3,'perfiles'=>$supervisor['perfiles'],'menus'=>$actor['menus']]),403);
$denied(fn()=>$getSupervision('/contexto', [], []),401);
$denied(fn()=>$getSupervision('/inexistente'),404);
$denied(fn()=>$getSupervision('', ['vendedorId'=>['1']]),422);
$denied(fn()=>$getSupervision(),422);
$denied(fn()=>$getSupervision('', ['vendedorId'=>'1','desde'=>'2026-02-30']),422);
foreach (['', '/filtros', '/resumen', '/clientes', '/detalle/308698'] as $path) {
    $denied(fn()=>$getSupervision($path,['vendedorId'=>2,'vendedor'=>'09']),403);
}
$denied(fn()=>$getSupervision('/detalle/308704',['vendedorId'=>1]),404);
$denied(fn()=>$getSupervision('', ['vendedorId'=>1], $admin),403);
$check($getSupervision('', ['vendedorId'=>2], $admin)['notas'][0]['VenCod']==='70','Admin puede consultar un vendedor de su propio equipo');
$equipo = ['vendedorId'=>'todos'];
$notasEquipo = $getSupervision('', $equipo + ['vendedor'=>'70']);
$check($notasEquipo['total'] === 5
    && array_column($notasEquipo['notas'], 'NVNumero') === [308706,308705,308699,308698,308700],
    'Todos incluye P/C del equipo sin repetir la nota del código compartido ni incluir relaciones externas');
$check(array_column($notasEquipo['notas'], 'VenCod') === ['42','40','20','09','09'],
    'El listado conserva los códigos reales de cada nota');
$resumenEquipo = $getSupervision('/resumen', $equipo);
$check($resumenEquipo['cantidadPeriodo'] === 5 && $resumenEquipo['netoPeriodo'] === 374000.0,
    'Los indicadores del período usan el mismo conjunto de notas');
$check(array_column($getSupervision('', ['vendedorId'=>4])['notas'], 'NVNumero') === [308706,308705,308699],
    'La selección individual conserva solo los códigos del vendedor elegido');
$check($getSupervision('', $equipo) === $notasEquipo,'Volver a Todos restablece el conjunto del equipo');
$check($getSupervision('/clientes', $equipo + ['q'=>'FUERA'])['clientes'] === []
    && $getSupervision('/detalle/308706', $equipo)['nota']['VenCod'] === '42', 'Clientes y detalle respetan el alcance de Todos');
$denied(fn()=>$getSupervision('/detalle/308704', $equipo),404);
$check(array_column($getSupervision('', $equipo, $admin)['notas'], 'VenCod') === ['70'],
    'Todos para Admin solo incluye su propio equipo');
$check($getSupervision('', $equipo, $sinEquipo)['total'] === 0
    && $getSupervision('/resumen', $equipo, $sinEquipo)['cantidad'] === 0,
    'Todos con equipo vacío no habilita acceso global');
foreach ([
    ['',[]], ['/filtros',[]], ['/resumen',[]], ['/clientes',['q'=>'cli']], ['/clientes',['q'=>'FUERA']],
    ['/detalle/308698',[]], ['/detalle/308699',[]], ['', ['page'=>2,'limit'=>1,'orden'=>'neto','direccion'=>'asc']],
    ['', ['estado'=>'A','clienteCod'=>'CLI']], ['/resumen',['estado'=>'P','cliente'=>'ENVASES']],
] as [$path,$params]) {
    $check(
        $getSupervision($path, $params + ['vendedorId'=>1,'vendedor'=>'70']) === $get($path === '' ? '/' : $path, $params),
        'Conciliación Ventas/Jefatura con P/C de Ana: '.$path.' '.json_encode($params)
    );
}
$pdo->exec("INSERT INTO nw_nventa VALUES
    (308709,'2026-12-16','N',0,40,40,'CLI','20',NULL,NULL,NULL,NULL,NULL,NULL),
    (308710,'2026-12-17','N',0,999,999,'FUERA_P','70',NULL,NULL,NULL,NULL,NULL,NULL)");
foreach ([
    ['A,C,P', [308699,308698,308700], 4, 373900.0],
    ['A,C,N,P', [308709,308699,308698,308700], 6, 373940.0],
    ['N', [308709], 2, 40.0],
    ['A,P', [308699,308698], 3, 373800.0],
    ['', [], 0, 0.0],
] as [$estados,$numeros,$historico,$neto]) {
    $params = ['estados'=>$estados];
    $ventas = $get('/', $params);
    $resumen = $get('/resumen', $params);
    $check(array_column($ventas['notas'],'NVNumero')===$numeros
        && $ventas['total']===count($numeros)
        && $resumen['ok'] === true && $resumen['cantidad'] === $historico
        && $resumen['cantidadPeriodo'] === count($numeros) && (float)$resumen['netoPeriodo'] === $neto,
        'Listado y los tres KPI respetan estados: '.$estados);
    $check($getSupervision('', $params + ['vendedorId'=>1])===$ventas
        && $getSupervision('/resumen', $params + ['vendedorId'=>1])===$resumen,
        'Jefatura concilia con Ventas para el mismo alcance: '.$estados);
}
$check($get('/', ['estados'=>' n , N '])===$get('/', ['estado'=>'N'])
    && $get('/', ['estados'=>'A,P','estado'=>'N'])===$get('/', ['estados'=>'A,P']),
    'Estados múltiples normalizan y deduplican, y estado singular se conserva');
foreach (['X','A,','A,,N','N) OR 1=1',['A','P']] as $invalido) {
    $denied(fn()=>$get('/', ['estados'=>$invalido]),422);
    $denied(fn()=>$getSupervision('/resumen', ['estados'=>$invalido,'vendedorId'=>'todos']),422);
}
$check($getSupervision('', $equipo + ['estados'=>'A,C,P'])['total']===5
    && array_column($getSupervision('', $equipo + ['estados'=>'N'])['notas'],'NVNumero')===[308709]
    && $getSupervision('/resumen', $equipo + ['estados'=>'N'])['netoPeriodo']===40.0
    && $getSupervision('', $equipo + ['estados'=>''])['total']===0,
    'Todos mis vendedores cruza los estados con el alcance P/C del equipo');
$check(array_column($getSupervision('', ['vendedorId'=>4,'estados'=>'N','clienteCod'=>'CLI','numero'=>'308709'])['notas'],'NVNumero')===[308709]
    && $getSupervision('', ['vendedorId'=>4,'estados'=>'A,P','clienteCod'=>'CLI','numero'=>'308709'])['total']===0,
    'Estados se combinan con vendedor individual, cliente y número exactos');
echo "OK $checks verificaciones de Notas de Venta, Softland simulado con SQLite.\n";

if (in_array('--mysql',$argv,true)) {
    $port = (int)env('TEST_CLIENTES_MYSQL_PORT',3306);
    $mysql = new PDO("mysql:host=127.0.0.1;port=$port;charset=utf8mb4",
        (string)env('TEST_CLIENTES_MYSQL_USER','root'),(string)env('TEST_CLIENTES_MYSQL_PASSWORD',''),
        [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $schema = 'test_notas_'.bin2hex(random_bytes(6));
    $mysql->exec("CREATE DATABASE $schema CHARACTER SET utf8mb4");
    try {
        $mysql->exec("USE $schema");
        $mysql->exec("CREATE TABLE menu(id INT AUTO_INCREMENT PRIMARY KEY,codigo VARCHAR(80) UNIQUE,nombre VARCHAR(80),
            grupo VARCHAR(80),url VARCHAR(200),icono VARCHAR(50),orden INT,activo INT);
            CREATE TABLE perfil(id INT PRIMARY KEY,codigo VARCHAR(80));
            CREATE TABLE perfil_menu(perfil_id INT,menu_id INT,activo INT,PRIMARY KEY(perfil_id,menu_id));
            INSERT INTO menu(codigo,nombre,orden) VALUES ('ventas_cotizaciones','Cotizaciones',8),('ventas_devoluciones','Devoluciones',9);
            INSERT INTO perfil VALUES (1,'ventas'),(2,'gerencia'),(3,'administracion'),(4,'admin'),(5,'jefe_comercial')");
        $migration = file_get_contents(__DIR__.'/../database/migrations/crear_menu_ventas_notas_venta.sql');
        $before = $checks;
        foreach (range(1,2) as $run) {
            foreach (explode(';',$migration) as $sql) if (trim($sql)!=='') $mysql->exec($sql);
            $check($mysql->query('SELECT codigo FROM menu ORDER BY orden')->fetchAll(PDO::FETCH_COLUMN)
                ===['ventas_cotizaciones','ventas_notas_venta','ventas_devoluciones'],"Ubicación del menú al ejecutar $run");
            $check($mysql->query('SELECT perfil_id FROM perfil_menu WHERE activo=1 ORDER BY perfil_id')->fetchAll(PDO::FETCH_COLUMN)
                ===[1,2,3,4],"Permisos idempotentes al ejecutar $run");
        }
        $migration = file_get_contents(__DIR__.'/../database/migrations/crear_menu_jefatura_comercial_notas_venta.sql');
        $ventasAntes = $mysql->query("SELECT * FROM menu WHERE grupo='Ventas' OR codigo LIKE 'ventas_%' ORDER BY id")->fetchAll();
        foreach ([1,2] as $run) {
            foreach (explode(';',$migration) as $sql) if (trim($sql)!=='') $mysql->exec($sql);
            $check($mysql->query("SELECT nombre,grupo,url,orden,activo FROM menu WHERE codigo='jefatura_comercial_notas_venta'")->fetchAll(PDO::FETCH_NUM)
                ===[['Notas de Ventas','Jefatura Comercial','/src/modulo/jefatura-comercial/notas-venta/index.php',5,1]], "Menú Jefatura $run");
            $check($mysql->query("SELECT perfil_id FROM perfil_menu pm JOIN menu m ON m.id=pm.menu_id
                WHERE m.codigo='jefatura_comercial_notas_venta' AND pm.activo=1")->fetchAll(PDO::FETCH_COLUMN)===[5], "Permiso Jefatura $run");
            $check($mysql->query("SELECT * FROM menu WHERE grupo='Ventas' OR codigo LIKE 'ventas_%' ORDER BY id")->fetchAll()===$ventasAntes,
                "Menús de Ventas intactos $run");
        }
        echo 'OK '.($checks-$before)." verificaciones de migración en MySQL local temporal.\n";
    } finally {
        $mysql->exec("DROP DATABASE $schema");
    }
}
