<?php
declare(strict_types=1);

foreach (['Env','SharedServiceHelpers','Security','VentasPropiasAccess','NotasVentaService'] as $class) {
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
$service = new NotasVentaService(new Database($pdo));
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
        echo 'OK '.($checks-$before)." verificaciones de migración en MySQL local temporal.\n";
    } finally {
        $mysql->exec("DROP DATABASE $schema");
    }
}
