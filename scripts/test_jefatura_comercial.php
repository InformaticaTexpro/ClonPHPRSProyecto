<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(2);

// MySQL loopback vacío y transporte Softland simulado. No carga .env.
require_once __DIR__.'/../api/src/Env.php';
require_once __DIR__.'/../api/src/SharedServiceHelpers.php';
require_once __DIR__.'/../api/src/AnalyticsService.php';
require_once __DIR__.'/../api/src/VentasService.php';
require_once __DIR__.'/../api/src/JefaturaComercialService.php';
require_once __DIR__.'/../api/src/AdminService.php';
require_once __DIR__.'/../api/src/GerenciaService.php';
require_once __DIR__.'/../api/src/CobranzaService.php';
require_once __DIR__.'/../api/src/ConcursoVentasService.php';
require_once __DIR__.'/../api/src/ClienteClasificacionOverrideService.php';
require_once __DIR__.'/../api/src/Security.php';
require_once __DIR__.'/../api/src/VentasPropiasAccess.php';
require_once __DIR__.'/../api/src/ClienteProspectosAccess.php';
require_once __DIR__.'/../api/src/DevolucionesService.php';

final class Database
{
    public function __construct(private PDO $mysql,private PDO $softland) {}
    public function mysql(): PDO { return $this->mysql; }
    public function softland(): PDO { return $this->softland; }
    public function softlandAvailable(): bool { return true; }
    public function fetchAll(string $sql,array $params=[]): array { $s=$this->mysql->prepare($sql);$s->execute($params);return $s->fetchAll(PDO::FETCH_ASSOC); }
    public function fetchOne(string $sql,array $params=[]): ?array { return $this->fetchAll($sql,$params)[0]??null; }
    public function execute(string $sql,array $params=[]): int { $s=$this->mysql->prepare($sql);$s->execute($params);return $s->rowCount(); }
}

final class JefaturaFixtureStatement extends PDOStatement
{
    private array $rows=[];
    private int $offset=0;
    public function __construct(private Closure $run) {}
    public function execute(?array $params=null): bool { $this->rows=($this->run)($params??[]);$this->offset=0;return true; }
    public function fetchAll(int $mode=PDO::FETCH_DEFAULT,mixed ...$args): array { return $this->rows; }
    public function fetch(int $mode=PDO::FETCH_DEFAULT,int $cursorOrientation=PDO::FETCH_ORI_NEXT,int $cursorOffset=0): mixed { return $this->rows[$this->offset++]??false; }
    public function fetchColumn(int $column=0): mixed { return array_values($this->rows[$this->offset++]??[])[$column]??false; }
}

final class JefaturaFixtureSoftland extends PDO
{
    public array $ranges=[];
    public bool $individualReport=false;
    public bool $splitRankings=false;
    public bool $nonCommercialCodeQueried=false;
    public int $classificationQueries=0;
    public int $rankingQueries=0;
    private const DOCS = [
        [1,'10','2026-01-15','F','V',100],[2,'10','2026-01-18','D','V',40],[3,'10','2026-01-19','N','V',20],
        [44,'10','2026-01-19','F','A',999],[5,'10','2026-01-14','F','V',999],[6,'20','2026-01-31','F','V',200],
        [7,'10','2026-02-10','F','V',200],[8,'10','2026-02-11','F','V',999],[9,'90','2026-02-10','F','V',999],
        [10,'10','2026-12-06','F','V',60],[11,'10','2026-12-07','F','V',999],
    ];
    public function __construct() {}
    public function prepare(string $query,array $options=[]): PDOStatement|false
    {
        if (!preg_match('/^\s*(SELECT|WITH)\b/', $query)) throw new LogicException('Consulta no autorizada en el transporte de lectura');
        return new JefaturaFixtureStatement(fn($params)=>$this->read($query,$params));
    }
    public function query(string $query, ?int $fetchMode=null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $stmt=$this->prepare($query);
        $stmt->execute();
        return $stmt;
    }
    private function read(string $sql,array $params): array
    {
        if (str_contains($sql,'AS neto_real') && str_contains($sql,'WHERE h.Folio = ?')) {
            $documented = match ((int)$params[0]) { 1=>['10','2026-01-15'], 9=>['90','2026-02-10'], default=>null };
            if (!$documented) return [];
            if (str_contains($sql,' AND (LTRIM(RTRIM(h.CodVendedor)) IN')) {
                $direct=in_array($documented[0],$params,true);
                $shared=str_contains($sql,'CONVERT(date,h.Fecha) = ?') && array_slice($params,-2)===$documented;
                if (!$direct && !$shared) return [];
            }
            return [['CodVendedor'=>$documented[0],'Tipo'=>'F','CantFacturada'=>1,'neto_total'=>100,'precio_real'=>100]];
        }
        if (str_contains($sql,'AS precioUnitario')) {
            if ($params!==['F','7','REC','2026-02-10','2026-02-11']) throw new LogicException('Consulta de documento fuera de su identidad exacta');
            return [['codigo'=>'X','producto'=>'Producto','cantidad'=>2,'precioUnitario'=>100,'totalLinea'=>200]];
        }
        if (str_contains($sql,'AS cuentaCategoria')) $this->rankingQueries++;
        if ($this->individualReport) {
            if (in_array('88',array_map('strval',$params),true)) $this->nonCommercialCodeQueried=true;
            if ($params===['softland','nwcotiza']) return [['COLUMN_NAME'=>'CodVendedor']];
            if (str_contains($sql,'MIN(enc.NomAux) AS nombreVendedor')) {
                return [['codVendedor'=>'10','nombreVendedor'=>'Vendedor A','totalFolios'=>1,'totalVentasCobrado'=>120,'ventaRealLista'=>150]];
            }
            if (str_contains($sql,'AS ventaReal') && str_contains($sql,'MONTH(enc.Fecha)')) {
                return [['codigoVendedor'=>'10','venta'=>120,'ventaReal'=>150]];
            }
            if (str_contains($sql,'MONTH(enc.Fecha) AS mes')) return [['mes'=>1,'codigoVendedor'=>'10','venta'=>120]];
            if (str_contains($sql,'AS foliosHistoricos')) return [['montoHistorico'=>0,'foliosHistoricos'=>0,'montoMes'=>0,'foliosMes'=>0]];
            if (str_contains($sql,'AS valorComercialMes')) return [['valorComercialMes'=>0]];
            if (str_contains($sql,'AS cuentaCategoria') && !str_contains($sql,'AS ventaProducto')) return [['codigoVendedor'=>'10','cuentaCategoria'=>'CAT','total'=>120]];
            return [];
        }
        if (str_contains($sql,'AS original') && str_contains($sql,'owned.RutAux')) {
            $this->classificationQueries++;
            if (!in_array('20',$params,true) || !in_array('30',$params,true)) return [];
            return [
                ['clienteCodigo'=>'CARTERA','codigoVendedor'=>'10','NroInt'=>1,'tipo'=>'F','folio'=>1,'fecha'=>'2026-01-15','rut'=>'11111111-1','cliente'=>'Cliente ficticio','original'=>100],
                ['clienteCodigo'=>'ALIAS','codigoVendedor'=>'20','NroInt'=>6,'tipo'=>'F','folio'=>6,'fecha'=>'2026-01-31','rut'=>'11.111.111-1','cliente'=>'Cliente ficticio alias','original'=>200],
                ['clienteCodigo'=>'REC','codigoVendedor'=>'10','NroInt'=>7,'tipo'=>'F','folio'=>7,'fecha'=>'2026-02-10','rut'=>'22222222-2','cliente'=>'Cliente recuperado','original'=>200],
                ['clienteCodigo'=>'REC_TA','codigoVendedor'=>'30','NroInt'=>71,'tipo'=>'F','folio'=>71,'fecha'=>'2026-02-10','rut'=>'44444444-4','cliente'=>'Retorno TA antes del umbral vigente','original'=>25],
                ['clienteCodigo'=>'EXTERNO','codigoVendedor'=>'90','NroInt'=>9,'tipo'=>'F','folio'=>9,'fecha'=>'2026-02-10','rut'=>'33333333-3','cliente'=>'Misma cartera, responsable ajeno','original'=>999],
            ];
        }
        if (str_contains($sql,'FROM IdentidadesActuales ca')) return [
            ['CodAux'=>'CARTERA','Identidad'=>'RUT:111111111','FechaPrimeraRut'=>'2026-01-15','CodAuxPrimero'=>'CARTERA','Vendedor'=>'10','NroInt'=>1,'Folio'=>1],
            ['CodAux'=>'ALIAS','Identidad'=>'RUT:111111111','FechaPrimeraRut'=>'2026-01-15','CodAuxPrimero'=>'CARTERA','Vendedor'=>'10','NroInt'=>1,'Folio'=>1],
            ['CodAux'=>'REC','Identidad'=>'RUT:222222222','FechaPrimeraRut'=>'2024-01-01','CodAuxPrimero'=>'REC','Vendedor'=>'10','NroInt'=>70,'Folio'=>70],
            ['CodAux'=>'REC_TA','Identidad'=>'RUT:444444444','FechaPrimeraRut'=>'2025-08-01','CodAuxPrimero'=>'REC_TA','Vendedor'=>'30','NroInt'=>72,'Folio'=>72],
            ['CodAux'=>'EXTERNO','Identidad'=>'RUT:333333333','FechaPrimeraRut'=>'2024-01-01','CodAuxPrimero'=>'EXTERNO','Vendedor'=>'90','NroInt'=>90,'Folio'=>90],
        ];
        if (str_contains($sql,'LAG(FechaCompra)')) return [
            ['CodAux'=>'REC','fecha'=>'2026-02-10','anterior'=>'2024-01-01'],
            ['CodAux'=>'REC_TA','fecha'=>'2026-02-10','anterior'=>'2025-08-01'],
            ['CodAux'=>'EXTERNO','fecha'=>'2026-02-10','anterior'=>'2024-01-01'],
        ];
        if (str_contains($sql,'AS VenCod') && str_contains($sql,'FROM [PRODIN].[softland].[cwtauxven]')) {
            return [['CodAux'=>'CARTERA','VenCod'=>'20'],['CodAux'=>'ALIAS','VenCod'=>'30'],
                ['CodAux'=>'REC','VenCod'=>'20'],['CodAux'=>'REC_TA','VenCod'=>'30'],['CodAux'=>'EXTERNO','VenCod'=>'20']];
        }
        if (str_contains($sql,'cwtauxven')) {
            $owners=['CARTERA'=>'20','CARTERA2'=>'30','AJENO'=>'90'];
            $allowed=isset($owners[$params[0]]) && in_array($owners[$params[0]],$params,true);
            if(str_contains($sql,'SELECT TOP 1 1'))return $allowed?[[1]]:[];
            if(str_contains($sql,'TOP 40')){
                $name = str_contains($params[0],'AJENO') ? 'AJENO' : (str_contains($params[0],'segundo') ? 'CARTERA2' : 'CARTERA');
                return in_array($owners[$name],$params,true)?[['CodAux'=>$name,'NomAux'=>'Cliente ficticio']]:[];
            }
            if(str_contains($sql,'AS telefono'))return $allowed?[['rut'=>$params[0],'nombre'=>'Cliente ficticio']]:[];
            if(!str_contains($sql,'h.Fecha <= ?') || !str_contains($sql,'m.TotLinea,') || str_contains($sql,'h.Folio')
                || str_contains($sql,'h.CodVendedor IN')) throw new LogicException('Consulta de historial distinta de Ventas');
            return [['CodAux'=>'CARTERA','NomAux'=>'Cliente ficticio','CodVendedor'=>'90','Fecha'=>'2026-02-10','CodProd'=>'X','DetProd'=>'Producto','TotLinea'=>9]];
        }
        if(!str_contains($sql,"h.Estado <>'A'")&&!str_contains($sql,"h.Estado<>'A'")&&!str_contains($sql,"h.Estado <> 'A'")) throw new LogicException('Filtro de anulación ausente');
        if(!str_contains($sql,"WHEN h.Tipo = 'N' THEN -ABS") || !preg_match('/h\.Fecha\s*<\s*\?/',$sql)) throw new LogicException('Fórmula o rango SQL incorrecto');
        $range = array_values(array_filter($params,static fn($p)=>preg_match('/^\d{4}-\d{2}-\d{2}$/',(string)$p)));
        $this->ranges[]=$range;
        $result=[];
        $params=array_map('strval',$params);
        $shared=str_contains($sql,'h.Folio IN');
        $dimension = str_contains($sql,"CONCAT(RTRIM(h.CodAux)")?'CARTERA · Cliente':(str_contains($sql,"CONCAT(RTRIM(m.CodProd)")
            ? (str_contains($sql,"COALESCE(t.CtaVentas") ? 'X · Producto · CAT' : 'X · Producto') : 'CAT');
        foreach (self::DOCS as [$folio,$code,$date,$type,$state,$value]) {
            if ($date<$range[0]||$date>=$range[1]||$state==='A'||!in_array($code,$params,true)||($shared&&!in_array((string)$folio,$params,true))) continue;
            $amount=$type==='N'?-$value:$value;
            $label = $code === '90' && $dimension !== 'CAT' ? str_replace(['CARTERA','X'],['AJENO','P-AJENO'],$dimension) : $dimension;
            if (str_contains($sql,'AS ventaDocumento')) $result[]=['codigoOrigen'=>$code,'folio'=>$folio,'tipoDocumento'=>$type,'ventaDocumento'=>$amount,'ventaRealDocumento'=>$amount];
            elseif (str_contains($sql,'AS ventaProducto')) $result[]=['codVendedorOrigen'=>$code,'folio'=>$folio,'cuentaCategoria'=>$label,'ventaProducto'=>$amount];
            elseif (str_contains($sql,'AS cuentaCategoria')) {
                if ($this->splitRankings && $dimension !== 'CAT') {
                    for ($index=1;$index<=12;$index++) {
                        $key = $code . ':' . $index;
                        $result[$key]??=['codigoVendedor'=>$code,'cuentaCategoria'=>$index.' · '.$label,'total'=>0];
                        $result[$key]['total']+=$amount*$index/78;
                    }
                } else {
                    $result[$code]??=['codigoVendedor'=>$code,'cuentaCategoria'=>$label,'total'=>0];$result[$code]['total']+=$amount;
                }
            } else { $result[$code]??=['codigoVendedor'=>$code,'venta'=>0];$result[$code]['venta']+=$amount; }
        }
        return array_values($result);
    }
}

$checks=0;
$expect=static function(mixed $actual,mixed $expected,string $case)use(&$checks):void{
    if($actual!==$expected)throw new RuntimeException($case.' '.json_encode([$actual,$expected],JSON_UNESCAPED_UNICODE));
    $checks++;
};
$error=static function(int $code, Closure $action)use($expect):void{
    try{$action();}catch(RuntimeException $e){$expect($e->getCode(),$code,$e->getMessage());return;}
    throw new RuntimeException('Faltó el rechazo HTTP '.$code);
};
$port=(int)env('TEST_CLIENTES_MYSQL_PORT',3306);
$user=(string)env('TEST_CLIENTES_MYSQL_USER','root');
$pass=(string)env('TEST_CLIENTES_MYSQL_PASSWORD','');
$server=new PDO("mysql:host=127.0.0.1;port=$port;charset=utf8mb4",$user,$pass,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$schema='test_jefatura_'.bin2hex(random_bytes(7));
$cacheFile=null;
$server->exec("CREATE DATABASE `$schema` CHARACTER SET utf8mb4");
try {
    $pdo=new PDO("mysql:host=127.0.0.1;port=$port;dbname=$schema;charset=utf8mb4",$user,$pass,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $pdo->exec("CREATE TABLE usuario(id BIGINT PRIMARY KEY,nombre VARCHAR(80),area VARCHAR(80),email VARCHAR(80),codigo VARCHAR(20),is_active INT);
        CREATE TABLE perfil(id BIGINT AUTO_INCREMENT PRIMARY KEY,codigo VARCHAR(80) UNIQUE,nombre VARCHAR(80),descripcion VARCHAR(255),es_base INT,activo INT);
        CREATE TABLE area(id BIGINT AUTO_INCREMENT PRIMARY KEY,codigo VARCHAR(80) UNIQUE,nombre VARCHAR(80),descripcion VARCHAR(255),perfil_base_id BIGINT NULL,activo INT);
        CREATE TABLE usuario_perfil(usuario_id BIGINT,perfil_id BIGINT,activo INT);
        CREATE TABLE usuario_vendedor(usuario_id BIGINT,cod_vendedor VARCHAR(20),tipo CHAR(1));
        CREATE TABLE menu(id BIGINT AUTO_INCREMENT PRIMARY KEY,codigo VARCHAR(80) UNIQUE,nombre VARCHAR(80),url VARCHAR(255),icono VARCHAR(30),grupo VARCHAR(80),orden INT,activo INT);
        CREATE TABLE perfil_menu(perfil_id BIGINT,menu_id BIGINT,activo INT,PRIMARY KEY(perfil_id,menu_id));
        CREATE TABLE vendedor_meta(id BIGINT AUTO_INCREMENT PRIMARY KEY,usuario_id BIGINT,fecha DATE,tipo_periodo VARCHAR(10),meta DECIMAL(12,2),activo INT,observacion VARCHAR(40));
        CREATE TABLE categoriasproducto(Cta VARCHAR(20),Categoria VARCHAR(50));
        CREATE TABLE factura_compartida(id BIGINT AUTO_INCREMENT PRIMARY KEY,folio INT,fecha DATE,cliente VARCHAR(50),monto_neto DECIMAL(12,2),monto_asignado DECIMAL(12,2),porcentaje DECIMAL(5,2),cod_vendedor_principal VARCHAR(20),cod_vendedor_compartido VARCHAR(20),rol VARCHAR(20),mes INT AS (MONTH(fecha)),anio INT AS (YEAR(fecha)));");
    $migration=file_get_contents(__DIR__.'/../database/migrations/011_jefatura_comercial.sql');
    foreach ([1,2] as $i) {
        foreach (explode(';',$migration) as $stmt) if(trim($stmt)!=='')$pdo->exec($stmt);
        $expect($pdo->query("SELECT codigo,nombre,activo,perfil_base_id FROM area WHERE codigo='jefatura_comercial'")->fetchAll(PDO::FETCH_NUM),
            [['jefatura_comercial','Jefatura Comercial',1,null]],"Área única, activa y sin perfil base al ejecutar 011 ($i)");
        $expect($pdo->query("SELECT es_base,activo FROM perfil WHERE codigo='jefe_comercial'")->fetchAll(PDO::FETCH_NUM),[[0,1]],"Perfil activo no base ($i)");
        $expect((int)$pdo->query('SELECT COUNT(*) FROM menu WHERE activo=1')->fetchColumn(),3,"Tres menús activos ($i)");
        $expect((int)$pdo->query('SELECT COUNT(*) FROM perfil_menu WHERE activo=1')->fetchColumn(),3,"Tres permisos activos ($i)");
        foreach (['usuario','usuario_perfil','jefatura_comercial_supervision'] as $table) {
            $expect((int)$pdo->query("SELECT COUNT(*) FROM $table")->fetchColumn(),0,"011 no crea filas en $table ($i)");
        }
    }
    $pdo->exec(file_get_contents(__DIR__.'/../database/migrations/crear_cliente_clasificacion_override.sql'));
    $expect((int)$pdo->query("SELECT COUNT(*) FROM perfil WHERE codigo='jefe_comercial'")->fetchColumn(),1,'Perfil único');
    $expect((int)$pdo->query('SELECT COUNT(*) FROM perfil_menu')->fetchColumn(),3,'Permisos idempotentes');
    $pdo->exec("INSERT INTO usuario VALUES (1,'Jefe A','',NULL,'',1),(2,'Vendedor A','Químicos',NULL,'',1),(3,'Vendedor B','TRATAMIENTO_AGUA',NULL,'',1),
        (4,'Vendedor ajeno','Agua',NULL,'',1),(5,'Inactivo','',NULL,'',0),(6,'Sin códigos','',NULL,'',1),(7,'Jefe B','',NULL,'',1),(8,'Sin perfil','',NULL,'',1),
        (9,'Solo código no comercial','',NULL,'',1),(10,'Solo C','',NULL,'',1);
        INSERT INTO perfil(codigo,nombre,activo) VALUES ('ventas','Ventas',1);
        INSERT INTO usuario_perfil SELECT u.id,p.id,1 FROM usuario u CROSS JOIN perfil p WHERE (p.codigo='jefe_comercial' AND u.id IN (1,7)) OR (p.codigo='ventas' AND u.id IN (1,2,3,4,5,6,9,10));
        INSERT INTO usuario_vendedor VALUES (1,'01','P'),(2,'10','P'),(2,'20','C'),(2,' 20','C'),(3,'30','P'),(4,'90','P'),(5,'50','P'),(8,'80','P'),(9,'99','T'),(10,'91','C'),(10,'92','T');
        INSERT INTO categoriasproducto VALUES ('CAT','Químicos');
        INSERT INTO vendedor_meta(usuario_id,fecha,tipo_periodo,meta,activo) VALUES (2,'2026-01-01','anual',100,1),(2,'2026-01-01','mensual',120,1),(2,'2026-02-01','mensual',999,0),(9,'2026-01-01','anual',10000,1);
        INSERT INTO factura_compartida(folio,fecha,cliente,monto_neto,monto_asignado,porcentaje,cod_vendedor_principal,cod_vendedor_compartido,rol) VALUES
        (1,'2026-01-15','Cliente',100,50,50,'10','30','compartido'),(6,'2026-01-31','Cliente',200,100,50,'20','30','compartido'),(4,'2026-01-19','Cliente',999,499.5,50,'10','30','compartido');");
    $softland=new JefaturaFixtureSoftland();$db=new Database($pdo,$softland);$scope=new JefaturaComercialScopeService($db);
    $analytics=new AnalyticsService($db);$ventas=new VentasService($db,$analytics);$admin=new AdminService($db);
    $gerencia=new GerenciaService($db,$analytics);
    $service=new JefaturaComercialService($scope,$analytics,$ventas,$gerencia,
        new CobranzaService($db,$analytics,new ClienteClasificacionOverrideService($db)));
    $actor=['id'=>1,'perfiles'=>[['codigo'=>'jefe_comercial','activo'=>true]],'menus'=>array_map(static fn($m)=>['codigo'=>$m],['jefatura_comercial','jefatura_comercial_ventas_vendedor','jefatura_comercial_historial'])];
    $administrator=['id'=>8,'is_admin'=>1];
    $get=static fn($p,$q=[])=>$service->route($actor,'GET',$p,$q);
    $getAsAdmin=static fn($p,$q=[])=>$service->route($administrator,'GET',$p,$q);
    $save=static fn($id,$ids)=>$admin->route($administrator,'PUT',"/jefatura-comercial/$id/supervision",[],['vendedor_usuario_ids'=>$ids]);
    $period=['desde'=>'2026-01-15','hasta'=>'2026-02-10'];
    $expect($get('/dashboard',$period)['total']['vendedores'],0,'Jefe sin equipo');
    $error(403,fn()=>$admin->route($actor,'GET','/jefatura-comercial/contexto',[],[]));
    $context=$admin->route($administrator,'GET','/jefatura-comercial/contexto',[],[]);
    $expect(array_map('intval',array_column($context['supervisores'],'id')),[1,7],'Solo jefes activos');
    $eligible=array_map('intval',array_column($context['vendedoresElegibles'],'id'));sort($eligible);
    $expect($eligible,[1,2,3,4,10],'P, C y P+C son elegibles, otro tipo queda excluido');
    $byVendor=array_column($context['vendedoresElegibles'],'codigos','id');
    $expect(array_column($byVendor[2],'tipo'),['P','C'],'Elegibilidad retorna únicamente las relaciones comerciales');
    $expect(array_column($byVendor[10],'tipo'),['C'],'Los códigos no comerciales no se incluyen junto a un C válido');
    $error(422,fn()=>$save(1,[9]));
    $pdo->exec('INSERT INTO jefatura_comercial_supervision (supervisor_usuario_id,vendedor_usuario_id) VALUES (1,9)');
    $expect($scope->supervisedUsers(1),[],'Una supervisión histórica sin P/C queda fuera del equipo');
    $empty=$get('/dashboard',$period)['total'];
    $expect([$empty['vendedores'],$empty['meta']],[0,null],'Una supervisión sin P/C no aporta contador ni meta');
    $expect($get('/vendedores-principales')['vendedores'],[],'Una supervisión sin P/C no se ofrece en Ventas por Vendedor');
    $expect($get('/clientes',['q'=>'Cliente'])['clientes'],[],'Una supervisión sin P/C no aporta clientes a Historial');
    $save(1,[10]);
    $expect(array_map('intval',array_column($scope->supervisedUsers(1),'id')),[10],'Un vendedor con solo C integra el equipo');
    $save(1,[]);
    foreach ([1,5,6,8] as $invalid) $error(422,fn()=>$save(1,[$invalid]));
    $save(7,[3]);$save(1,[2,3]);
    $expect($getAsAdmin('/contexto')['vendedores'],[],'Admin sin perfil ni menus de Jefatura accede al contexto con equipo vacio');
    foreach (['/dashboard','/ventas-vendedor'] as $path) {
        $expect($getAsAdmin($path,$period)['vendedores'],[],"Admin sin asignaciones accede a $path con equipo vacio");
    }
    $expect($getAsAdmin('/clientes',['q'=>'Cliente'])['clientes'],[],'Admin accede a la busqueda de Historial con cartera vacia');
    $error(403,fn()=>$getAsAdmin('/ventas-vendedor/2',$period));
    $error(403,fn()=>$getAsAdmin('/historial-cliente',['codAux'=>'CARTERA']+$period));
    $error(403,fn()=>$service->route(['id'=>8,'is_admin'=>0,'perfiles'=>[['codigo'=>'administracion']]],'GET','/dashboard',$period));
    $expect($scope->supervisedUsers(7),[],'Transferencia retira vendedor anterior');
    $save(7,[4]);
    $historial=[VentasPropiasAccess::HISTORIAL];
    $salesMenu=['codigo'=>VentasPropiasAccess::HISTORIAL,'url'=>'/src/modulo/ventas/historial-cliente/index.html'];
    $supervisor=$actor;
    $supervisor['menus'][]=$salesMenu;
    $supervisor['menus_directos']=[$salesMenu];
    $supervisor['perfiles'][]=['codigo'=>'ventas'];
    $supervisor['vendedores']=[['cod_vendedor'=>'20','tipo'=>'T'],['cod_vendedor'=>' ','tipo'=>'C']];
    $expect(VentasPropiasAccess::ajustarActor($supervisor)['menus'],$actor['menus'],'Supervisar vendedores no conserva acceso efectivo a Ventas sin códigos propios P/C');
    $error(403,fn()=>VentasPropiasAccess::autorizar($supervisor,$historial));
    $error(403,fn()=>ClienteProspectosAccess::authorize($supervisor,'ventas'));
    $devoluciones=new DevolucionesService($db);
    $error(403,fn()=>$devoluciones->validarScope($supervisor,'ventas'));
    $primary=[['cod_vendedor'=>'40','tipo'=>'P']];
    $own=[...$primary,['cod_vendedor'=>'41','tipo'=>'C'],['cod_vendedor'=>'42','tipo'=>'C']];
    foreach ([[],[['cod_vendedor'=>'41','tipo'=>'C']],[['cod_vendedor'=>' ','tipo'=>'P']]] as $codes) {
        $blocked=array_replace($supervisor,['vendedores'=>$codes]);
        $adjusted=VentasPropiasAccess::ajustarActor($blocked);
        $expect(VentasPropiasAccess::tieneCodigoPrincipal($blocked),false,'Sin un P válido no hay habilitación propia');
        $expect([$adjusted['menus'],$adjusted['menus_directos']],[$actor['menus'],[]],'Se revocan menús efectivos heredados y directos');
        $error(403,fn()=>VentasPropiasAccess::autorizar($blocked,$historial));
        $error(403,fn()=>ClienteProspectosAccess::authorize($blocked,'ventas'));
        $error(403,fn()=>$devoluciones->validarScope($blocked,'ventas'));
    }
    $error(403,fn()=>VentasPropiasAccess::autorizar(array_replace($actor,['vendedores'=>$own]),$historial));
    $error(403,fn()=>VentasPropiasAccess::autorizar(array_replace($actor,['vendedores'=>$primary,'menus'=>[$salesMenu+['activo'=>0]]]),$historial));
    $principalDirecto=array_replace($actor,['id'=>101,'vendedores'=>$primary,'menus_directos'=>[$salesMenu]]);
    $expect(VentasPropiasAccess::autorizar($principalDirecto,$historial)['vendedores'],$primary,'P con permiso directo habilita el Historial de Ventas');
    $expect(VentasPropiasAccess::scope(101),$primary,'P con permiso directo limita el alcance al principal');
    $expect(VentasPropiasAccess::autorizar(array_replace($supervisor,['id'=>101,'vendedores'=>array_merge($own,$supervisor['vendedores'])]),$historial)['vendedores'],
        $own,'Rol doble con permiso explícito utiliza solo los códigos propios P/C');
    $expect(VentasPropiasAccess::scope(101),$own,'Las consultas de Ventas reciben solo el alcance propio');
    $error(403,fn()=>VentasPropiasAccess::autorizar(array_replace($principalDirecto,['vendedores'=>[]]),$historial));
    $expect(VentasPropiasAccess::scope(101),null,'Perder el principal borra el alcance anterior');
    $normal=['id'=>4,'area'=>'ventas','vendedores'=>[['cod_vendedor'=>'90','tipo'=>'C']],'menus'=>[$salesMenu]];
    $expect(VentasPropiasAccess::autorizar($normal,$historial),$normal,'Vendedor normal conserva su autorización histórica');
    $hybrid=array_replace($supervisor,['vendedores'=>$own]);
    $error(403,fn()=>$devoluciones->validarScope($hybrid,'ventas'));
    foreach ([VentasPropiasAccess::DASHBOARD,VentasPropiasAccess::COTIZACIONES] as $permiso) {
        $error(403,fn()=>$devoluciones->validarScope(array_replace($actor,['vendedores'=>$primary,'menus'=>[['codigo'=>$permiso]]]),'ventas'));
    }
    foreach ([$primary,$own] as $relations) {
        $devActor=array_replace($actor,['vendedores'=>$relations,'menus'=>[['codigo'=>VentasPropiasAccess::DEVOLUCIONES]]]);
        $expect($devoluciones->validarScope($devActor,'ventas'),'ventas','Con P y permiso específico opera sin perfil Ventas adicional');
        $predicate=new ReflectionMethod(DevolucionesService::class,'visibilidad');
        [, $codes]=$predicate->invoke($devoluciones,$devActor,'ventas');
        $expect($codes,array_column($relations,'cod_vendedor'),'Devoluciones limita la cartera a P+C propios');
    }
    $expect($devoluciones->validarScope($normal,'ventas'),'ventas','Devoluciones conserva el acceso histórico del vendedor normal');
    $dashboardAccess=[VentasPropiasAccess::DASHBOARD];
    $ownFolio=array_replace($actor,['id'=>110,'menus'=>[['codigo'=>VentasPropiasAccess::DASHBOARD]],'vendedores'=>[['cod_vendedor'=>'10','tipo'=>'P']]]);
    $ownFolio=VentasPropiasAccess::autorizar($ownFolio,$dashboardAccess);
    $expect(array_column($analytics->detalleFolio($ownFolio,1)['detalle'],'CodVendedor'),['10'],'Detalle propio accesible');
    $error(403,fn()=>$analytics->detalleFolio($ownFolio,9));
    $sharedFolio=VentasPropiasAccess::autorizar(array_replace($ownFolio,['id'=>111,'vendedores'=>[['cod_vendedor'=>'30','tipo'=>'P']]]),$dashboardAccess);
    $expect(array_column($analytics->detalleFolio($sharedFolio,1)['detalle'],'CodVendedor'),['10'],'Detalle compartido recibido, acotado por origen y fecha');
    $error(403,fn()=>$analytics->detalleFolio($sharedFolio,9));
    $expect(array_column($analytics->detalleFolio($normal,9)['detalle'],'CodVendedor'),['90'],'Vendedor normal conserva detalle histórico');
    $cpMenu=['codigo'=>VentasPropiasAccess::SOLICITUDES,'grupo'=>'Ventas'];
    $jefeCP=array_replace($hybrid,['menus'=>[$cpMenu],'menus_directos'=>[$cpMenu]]);
    $expect(VentasPropiasAccess::tienePermisoVentas($jefeCP,[VentasPropiasAccess::SOLICITUDES]),false,'El permiso C&P no habilita a Jefatura');
    $expect(VentasPropiasAccess::ventasHabilitadas($jefeCP),false,'C&P por sí solo no habilita Ventas propias');
    $error(403,fn()=>ClienteProspectosAccess::authorize($jefeCP,'ventas'));
    $jefeAdmin=array_replace($jefeCP,['is_admin'=>1]);
    foreach (['ventas','gestion','admin'] as $ambito) $error(403,fn()=>ClienteProspectosAccess::authorize($jefeAdmin,$ambito));
    $expect(ClienteProspectosAccess::authorize(array_replace($normal,['menus'=>[$cpMenu]]),'ventas'),4,'C&P conserva el permiso de Ventas normal');
    $expect((int)$pdo->query('SELECT COUNT(*) FROM jefatura_comercial_supervision WHERE vendedor_usuario_id=3 AND activo=1')->fetchColumn(),1,'Un solo jefe activo');
    $expect((int)$pdo->query('SELECT COUNT(*) FROM jefatura_comercial_supervision WHERE vendedor_usuario_id=3 AND activo=0')->fetchColumn(),1,'Conserva asignación histórica');
    $error(403,fn()=>$get('/ventas-vendedor/4',$period));
    $error(403,fn()=>$service->route(array_replace($actor,['menus'=>[['codigo'=>'jefatura_comercial']]]),'GET','/ventas-vendedor',$period));
    $error(403,fn()=>$service->route(array_replace($actor,['perfiles'=>[]]),'GET','/dashboard',$period));
    $error(422,fn()=>$get('/dashboard',['desde'=>'2026-02-30','hasta'=>'2026-03-01']));
    $report=$get('/ventas-vendedor',$period);
    $expect($report['meses'],[],'Desglose mensual omitido por defecto');
    $yearToDate=['desde'=>'2026-01-01','hasta'=>'2026-12-06'];
    $yearDashboard=$get('/dashboard',$yearToDate+['mensual'=>'1']);
    $expect(array_column($yearDashboard['meses'],'mes'),array_map(static fn(int $m): string=>sprintf('2026-%02d',$m),range(1,12)),
        'El Dashboard entrega doce meses para el año parcial');
    $expect($yearDashboard['meses'][11],['mes'=>'2026-12','parcial'=>true,'venta'=>60.0,'meta'=>100.0,'cumplimiento'=>60.0],
        'Diciembre conserva la meta completa y excluye ventas posteriores al día seis');
    $expect($get('/dashboard',$yearToDate),$yearDashboard,'El desglose visual conserva el mismo resultado comercial');
    $before = [$softland->classificationQueries, $softland->rankingQueries];
    $started = hrtime(true);
    $dashboard=$get('/dashboard',$period);$a=$dashboard['vendedores'][0];$b=$dashboard['vendedores'][1];
    $timings=['principal'=>(hrtime(true)-$started)/1e6];
    $expect([$softland->classificationQueries,$softland->rankingQueries],$before,'El Dashboard principal no ejecuta clasificación ni dimensiones del ranking');
    $expect(array_intersect(['clientes','rankings'],array_keys($dashboard)),[],'El contrato principal contiene solo datos prioritarios');
    $started = hrtime(true);
    $analitica = $get('/dashboard/analitica',$period);
    $timings['analítica completa']=(hrtime(true)-$started)/1e6;
    $expect($analitica['periodo'],$period,'Las dos fases aplican el mismo período exacto');
    $expect($softland->classificationQueries-$before[0],1,'La clasificación usa una consulta inicial para todo el equipo');
    $expect($analytics->metasMensualesEfectivas([2,3],2026,1),[2=>$analytics->metaMensualEfectiva(2,2026,1)],'Metas por lote conservan la precedencia individual');
    $error(403,fn()=>$service->route(array_replace($actor,['menus'=>[['codigo'=>'jefatura_comercial_historial']]]),'GET','/dashboard/analitica',$period));
    $error(403,fn()=>$get('/dashboard/analitica',$period+['vendedor_usuario_id'=>4]));
    $dashboard += $analitica;
    $classified=$analitica['clasificacion'];
    $expect(isset($classified['detalle']),false,'La analítica devuelve agregados y no listados completos');
    foreach (['nuevos','recuperados'] as $kind) {
        $expect((float)array_sum(array_column($classified['ranking'][$kind],'ventaAtribuida')),$classified['venta'][$kind],"Ranking reconcilia venta de $kind");
        $expect((float)array_sum(array_column($classified['meses'],$kind.'Venta')),$classified['venta'][$kind],"Evolución reconcilia venta de $kind");
    }
    $expect(array_column($classified['meses'],'nuevosCantidad'),[1,0],'La evolución cuenta una vez la identidad RUT nueva');
    $expect(array_column($classified['meses'],'recuperadosCantidad'),[0,1],'La evolución cuenta el evento recuperado en su mes');
    $q=$period+['vendedorId'=>2,'clasificacion'=>'recuperados','snapshot'=>$classified['snapshot']];
    $queries=$softland->classificationQueries;
    $started = hrtime(true);
    $clients=$get('/clientes-clasificados',$q)['clientes'];
    $timings['clientes']=(hrtime(true)-$started)/1e6;
    $expect(array_column($clients,'codigo'),['REC'],'Clientes del vendedor y clasificación seleccionados');
    $url='/clientes-clasificados/'.$clients[0]['id'].'/documentos';
    $started = hrtime(true);
    $docs=$get($url,$q)['documentos'];
    $timings['documentos']=(hrtime(true)-$started)/1e6;
    $expect([$docs[0]['tipo'],$docs[0]['nroInt'],$docs[0]['ventaAtribuida']],['F','7',$clients[0]['ventaAtribuida']],'El documento exacto reconcilia el importe del cliente');
    $started = hrtime(true);
    $lines=$get($url.'/F/7/productos',$q)['productos'];
    $timings['productos del documento']=(hrtime(true)-$started)/1e6;
    $expect(array_column($lines,'codigo'),['X'],'El detalle devuelve líneas del documento autorizado');
    $error(403,fn()=>$get($url.'/N/7/productos',$q));
    $error(403,fn()=>$get($url.'/F/999/productos',$q));
    $error(403,fn()=>$get('/clientes-clasificados/'.str_repeat('f',64).'/documentos',$q));
    $error(403,fn()=>$get('/clientes-clasificados',array_replace($q,['vendedorId'=>4])));
    $error(403,fn()=>$service->route(array_replace($actor,['id'=>7]),'GET','/clientes-clasificados',array_replace($q,['vendedorId'=>4])));
    $error(403,fn()=>$get('/clientes-clasificados',array_replace($q,['hasta'=>'2026-02-11'])));
    $save(1,[2]);
    $error(403,fn()=>$get('/clientes-clasificados',$q));
    $error(403,fn()=>$get('/clientes-clasificados',array_replace($q,['vendedorId'=>3])));
    $save(1,[2,3]);
    $expect($get('/clientes-clasificados',$q)['clientes'],$clients,'Mismo actor, equipo y período conservan el detalle');
    $error(403,fn()=>$get('/clientes-clasificados',array_replace($q,['snapshot'=>'inválido'])));
    $token=$q['snapshot'];
    $modified=($token[0]==='a'?'b':'a').substr($token,1);
    $error(403,fn()=>$get('/clientes-clasificados',array_replace($q,['snapshot'=>$modified])));
    $files=glob(sys_get_temp_dir().DIRECTORY_SEPARATOR.'jc-clasificacion-*-'.$token);
    $expect(count($files),1,'El snapshot tiene un solo archivo temporal');
    $cacheFile=$files[0];
    $cipher=file_get_contents($cacheFile);
    $corrupted=$cipher;
    $corrupted[28]=$corrupted[28] ^ chr(1);
    file_put_contents($cacheFile,$corrupted,LOCK_EX);
    $error(403,fn()=>$get('/clientes-clasificados',$q));
    file_put_contents($cacheFile,$cipher,LOCK_EX);
    touch($cacheFile,time()-901);
    clearstatcache(true,$cacheFile);
    $error(409,fn()=>$get('/clientes-clasificados',$q));
    clearstatcache(true,$cacheFile);
    $expect(is_file($cacheFile),false,'Leer un snapshot vencido elimina el archivo');
    $expect($softland->classificationQueries,$queries,'El desglose reutiliza la clasificación sin nuevas consultas de clasificación');
    foreach ($timings as $label=>$milliseconds) printf("Tiempo fixture %s: %.2f ms\n",$label,$milliseconds);
    $expect(array_map('intval',array_column($dashboard['vendedores'],'id')),[2,3],'Solo supervisados');
    $expect([$a['meta'],$a['meses']['2026-01']['meta'],$a['meses']['2026-02']['meta'],$b['meta']],[220.0,120.0,100.0,null],'Meta mensual prioritaria, anual completa y ausencia');
    $expect(array_column($dashboard['meses'],'parcial'),[true,true],'Se identifican meses parciales');
    $expect([$a['venta'],$a['ventaBaseAtribuida'],$a['ventaCompartidaEntregada'],$b['venta'],$b['ventaCompartidaRecibida']],
        [-129.5,420.0,549.5,649.5,649.5],'Atribución F/D/N y P/C conserva el monto registrado del folio 4 ausente en Softland');
    $expect($dashboard['total']['venta'],520.0,'La transferencia del folio 4 no aumenta la venta del equipo');
    foreach (['cliente','producto'] as $type) {
        $expect($dashboard['rankings'][$type]['universo'],520.0,'Ranking reconcilia la atribución para '.$type);
        $expect($dashboard['rankings'][$type]['top'][0]['participacion'],100.0,'Participación sobre el total del equipo para '.$type);
    }
    $expect($dashboard['rankings']['producto']['top'][0]['categoria'],'Químicos','Categoría del catálogo comercial');
    $expect($dashboard['clientes'],['nuevos'=>1,'recuperados'=>1],'Cobranzas conserva identidad RUT, distingue el umbral TA y excluye al responsable externo');
    $outside = $service->route(array_replace($actor,['id'=>7]),'GET','/dashboard/analitica',$period)['rankings'];
    $expect([$outside['cliente']['universo'],$outside['cliente']['top'][0]['codigo'],$outside['producto']['top'][0]['codigo']],
        [999.0,'AJENO','P-AJENO'],'El segundo jefe solo ve sus ventas');
    $expect([array_column($dashboard['rankings']['cliente']['top'],'codigo'),array_column($dashboard['rankings']['producto']['top'],'codigo')],
        [['CARTERA'],['X']],'Los rankings de Jefe A excluyen cliente y producto del vendedor externo');
    $softland->splitRankings=true;
    $rankings=$get('/dashboard/analitica',$period)['rankings'];
    foreach (['cliente','producto'] as $type) {
        $rows=array_column($rankings[$type]['top'],'venta');
        $sorted=$rows;
        rsort($sorted,SORT_NUMERIC);
        $expect(count($rows),10,'Ranking muestra un máximo de diez filas');
        $expect($rows,$sorted,'Ranking ordena por venta descendente');
        $expect(round($rankings[$type]['universo'],6),520.0,'El universo completo reconcilia aunque el ranking muestre diez');
    }
    $softland->splitRankings=false;
    $pdo->exec("INSERT INTO cliente_clasificacion_override(periodo,tipo_evento,accion,rut_normalizado,motivo_codigo)
        VALUES ('2026-02','RECUPERADO','EXCLUIR','222222222','FIXTURE')");
    $expect($get('/dashboard/analitica',$period)['clientes'],['nuevos'=>1,'recuperados'=>0],'El total supervisado aplica exclusiones vigentes de Cobranzas');
    $expect(array_column($get('/vendedores-principales')['vendedores'],'usuarioId'),[2,3],'Selector comercial restringido al equipo');
    foreach (['','/guias-pendientes','/clientes-nuevos','/cotizaciones','/muestras-detalle'] as $suffix) {
        $error(403,fn()=>$get('/ventas-vendedor'.$suffix,['vendedorId'=>4,'mes'=>1,'anio'=>2026]));
    }
    $error(403,fn()=>$get('/ventas-vendedor',['vendedor_usuario_id'=>4,'mes'=>1,'anio'=>2026]));
    $month = ['vendedorId'=>2,'mes'=>2,'anio'=>2026];
    $softland->individualReport=true;
    $individual = $get('/ventas-vendedor',$month);
    $expect($individual,$gerencia->route($administrator,'GET','/comercial/ventas-vendedor',$month,[]),
        'Respuesta comercial idéntica a Gerencia para el vendedor supervisado');
    $expect([$individual['resumen']['totalVentas'],$individual['resumen']['meta'],$individual['resumen']['progreso'],
        $individual['totales']['pctDescuento']],[120,100,120,20.0],'Valores comerciales del vendedor en el mes de comparación');
    foreach (['/guias-pendientes','/clientes-nuevos','/cotizaciones','/muestras-detalle'] as $suffix) {
        $query = $month + ['modo'=>'mensual'];
        $expect($get('/ventas-vendedor'.$suffix,$query),$gerencia->route($administrator,'GET','/comercial/ventas-vendedor'.$suffix,$query,[]),
            'Detalle individual idéntico a Gerencia '.$suffix);
    }
    $pdo->exec("INSERT INTO usuario_vendedor VALUES (2,'88','X')");
    $expect($get('/ventas-vendedor',$month),$individual,'El informe mantiene los códigos autorizados P/C ante un código ajeno al esquema');
    $expect($softland->nonCommercialCodeQueried,false,'Las consultas del informe compartido nunca usan el código no comercial');
    $pdo->exec("DELETE FROM usuario_vendedor WHERE usuario_id=2 AND cod_vendedor='88'");
    $softland->individualReport=false;
    $expect($softland->ranges[0],['2026-01-15','2026-02-01'],'Desde inclusivo y fin del mes exclusivo');
    $expect(in_array(['2026-02-01','2026-02-11'],$softland->ranges,true),true,'Hasta inclusivo exacto');
    $expect([$a['cumplimiento'],$dashboard['total']['cumplimiento'],$b['cumplimiento']],[-129.5/220*100,520/220*100,null],'Cumplimiento por cociente, sin meta nulo');
    $expect($a['meses']['2026-01']['cumplimiento'],-329.5/120*100,'Cumplimiento mensual');
    $expect($get('/ventas-vendedor/2',$period)['detalle'],['categoria'=>['Químicos'=>370,'Otros'=>-500],'cliente'=>['CARTERA · Cliente'=>370,'Otros'=>-500],
        'producto'=>['X · Producto'=>370,'Otros'=>-500]],'Análisis conserva la entrega sin líneas de Softland en Otros');
    $expect($get('/ventas-vendedor/3',$period)['detalle']['categoria'],['Otros'=>500,'Químicos'=>150],
        'Análisis conserva la recepción sin líneas de Softland en Otros');
    $expect(count($get('/clientes',['q'=>'Cliente'])['clientes']),1,'Autocomplete por código C de cartera');
    $expect($get('/clientes',['q'=>'segundo'])['clientes'][0]['CodAux'],'CARTERA2','Autocomplete de otro vendedor supervisado');
    $expect($get('/clientes',['q'=>'AJENO'])['clientes'],[],'Autocomplete excluye ajenos');
    $expect($get('/cliente-info',['codAux'=>'CARTERA'])['cliente']['rut'],'CARTERA','Información autorizada');
    $historialQuery = ['codAux'=>'CARTERA']+$period;
    $historialJefatura = $get('/historial-cliente',$historialQuery);
    $expect($historialJefatura['historial'][0]['CodVendedor'],'90','Historial completo de cliente autorizado');
    $expect($historialJefatura,$ventas->route(['id'=>2],'GET','/historial-cliente',$historialQuery,[]),'Jefatura conserva la respuesta del Historial de Ventas');
    $error(403,fn()=>$get('/cliente-info',['codAux'=>'AJENO']));
    $error(403,fn()=>$get('/historial-cliente',['codAux'=>'AJENO']+$period));
    $save(1,[2]);
    $expect((int)$pdo->query('SELECT COUNT(*) FROM jefatura_comercial_supervision WHERE vendedor_usuario_id=3 AND activo=1')->fetchColumn(),0,'Remoción desactiva');
    echo "OK $checks verificaciones de Jefatura Comercial. Softland simulado, MySQL temporal.\n";
} finally {
    if ($cacheFile && is_file($cacheFile)) unlink($cacheFile);
    if(preg_match('/^test_jefatura_[a-f0-9]{14}$/D',$schema))$server->exec("DROP DATABASE `$schema`");
}
