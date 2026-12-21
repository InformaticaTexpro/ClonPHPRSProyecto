<?php
declare(strict_types=1);

foreach (['SharedServiceHelpers', 'Security', 'VentasPropiasAccess', 'CotizacionesService'] as $class) {
    require_once __DIR__."/../api/src/$class.php";
}

final class SoftlandCotizacionesFixture extends PDO
{
    public int $consultasCotizaciones = 0;

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        if (!preg_match('/^SELECT\s/', $query)) throw new LogicException('Softland solo permite SELECT');
        if (str_contains($query, '[softland].[nwcotiza]')) $this->consultasCotizaciones++;
        $query = str_replace('[PRODIN].[softland].', '', $query);
        $query = preg_replace('/CONVERT\(varchar\(10\), ([\w.]+), 120\)/', 'DATE($1)', $query);
        $query = preg_replace('/CONVERT\(varchar\((?:max|250)\), ([\w.]+)\)/', 'CAST($1 AS TEXT)', $query);
        $query = str_replace(['ISNULL(', 'OFFSET ? ROWS FETCH NEXT ? ROWS ONLY'], ['IFNULL(', 'LIMIT ?,?'], $query);
        if (str_starts_with($query, 'SELECT DISTINCT TOP (15) ')) {
            $query = str_replace('SELECT DISTINCT TOP (15) ', 'SELECT DISTINCT ', $query).' LIMIT 15';
        } elseif (str_starts_with($query, 'SELECT TOP 1')) {
            $query = str_replace('SELECT TOP 1', 'SELECT', $query).' LIMIT 1';
        }
        return parent::prepare($query, $options);
    }
}

final class Database
{
    public function __construct(private PDO $fixture) {}
    public function softland(): PDO { return $this->fixture; }
    public function fetchAll(string $sql, array $params = []): array
    {
        $statement = $this->fixture->prepare($sql);
        $statement->execute($params);
        return $statement->fetchAll();
    }
    public function fetchOne(string $sql, array $params): ?array
    {
        return $this->fetchAll($sql, $params)[0] ?? null;
    }
}

$fixture = new SoftlandCotizacionesFixture('sqlite::memory:', null, null, [PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$fixture->exec("CREATE TABLE usuario_vendedor (usuario_id INT, cod_vendedor TEXT, tipo TEXT);
    INSERT INTO usuario_vendedor VALUES (1,'09','P'),(1,'20','C'),(1,'88','T'),(2,'20','C'),(5,'09','P'),(5,'20','C');
    CREATE TABLE usuario (id INT, is_admin INT);
    INSERT INTO usuario VALUES (3,0),(4,1);
    CREATE TABLE nwcotiza (CotNum INT,CtFem TEXT,CodAux TEXT,NomCon TEXT,VenCod TEXT,CtEstado TEXT,
        CtSubTotal INT,CtTotalDesc INT,CtNetoExento INT,CtNetoAfecto INT,CtMonto INT);
    INSERT INTO nwcotiza VALUES
        (101,'2026-12-10 23:59:59','92730000','Contacto','09','A',110,10,0,100,119),
        (102,'2026-12-11 00:00:00','92730000-2','','20','P',300,0,0,300,357),
        (103,'2025-11-04','92730000','','09','C',200,0,0,200,238),
        (104,'2026-12-10','FUERA','','70','A',400,0,0,400,476),
        (105,'2026-12-10','TEMPORAL','','88','A',500,0,0,500,595);
    CREATE TABLE cwtauxi (CodAux TEXT,NomAux TEXT);
    INSERT INTO cwtauxi VALUES ('92730000','Firma A'),('92730000-2','Firma B'),('FUERA','Firma fuera'),
        ('SIN_COT','Firma sin cotización'),('TEMPORAL','Firma temporal');
    CREATE TABLE cwtvend (VenCod TEXT,VenDes TEXT);
    INSERT INTO cwtvend VALUES ('09','Ventas'),('20','Coordinación');
    CREATE TABLE nwdetcot (CotNum INT,CtLinea INT,CodProd TEXT,DetProd TEXT,CodUMed TEXT,
        CtCant INT,CtPrecio INT,CtSubTotal INT,CtTotDesc INT,CtTotLinea INT,PorcIncidenciaKit INT);
    INSERT INTO nwdetcot VALUES (101,1,'PROD','Producto','UN',2,55,110,10,100,0);");

$service = new CotizacionesService(new Database($fixture));
$seller = ['sub'=>1, 'area'=>'Ventas'];
$get = static fn(string $path, array $query=[], ?array $actor=null): array => $service->route($actor??$seller, 'GET', $path, $query, []);
$checks = 0;
$check = static function (bool $result, string $reason) use (&$checks): void {
    if (!$result) throw new RuntimeException($reason);
    $checks++;
};

$today = new DateTimeImmutable('today', new DateTimeZone('America/Santiago'));
$check($get('/') === $get('/', ['desde'=>$today->format('Y-m-01'), 'hasta'=>$today->format('Y-m-d')]), 'Rango inicial de Santiago');
$range = ['desde'=>'2026-12-10', 'hasta'=>'2026-12-10', 'vendedor'=>'09'];
$list = $get('/', $range);
$check(array_column($list['cotizaciones'], 'CotNum') === [101], 'Desde y Hasta inclusivos con hora');
$check(array_column($get('/', ['desde'=>'2026-12-10','hasta'=>'2026-12-10'])['cotizaciones'], 'CotNum') === [101,105],
    'Hasta excluye el primer instante del día siguiente y conserva el alcance previo del listado');
$check($get('/', ['desde'=>'2025-01-01','hasta'=>'2026-12-31','vendedor'=>'09','page'=>2,'limit'=>1])['cotizaciones'][0]['CotNum'] === 103,
    'Rango multianual y paginación');
foreach (['/','/resumen','/filtros'] as $path) {
    foreach ([['desde'=>'2026-02-30'], ['desde'=>'2026-12-11','hasta'=>'2026-12-10'], ['hasta'=>['2026-12-11']]] as $invalid) {
        $error = null;
        try { $get($path, $invalid); } catch (RuntimeException $failure) { $error = $failure; }
        $check($error?->getCode() === 400, "$path rechaza fechas inválidas o invertidas");
    }
}
$summary = $get('/resumen', $range);
$check($summary['mes']['totalCotizaciones'] === 1 && $summary['mes']['montoCotizado'] === 119, 'KPI del período');
$check($summary['total']['totalCotizaciones'] === 2 && $summary['total']['montoCotizado'] === 357, 'KPI histórico conserva todas las fechas');
$dashboard = $get('/dashboard/resumen', ['mes'=>12,'anio'=>2026,'vendedor'=>'20']);
$check($dashboard['mes']['totalCotizaciones'] === 1 && $dashboard['mes']['preview'][0]['CotNum'] === 102,
    'Dashboard conserva el mes completo y la vista previa');
$check($get('/filtros',$range)['estados'] === ['A'], 'Opciones limitadas al rango');
$clients = static fn(array $query, ?array $actor=null): array => array_column($get('/clientes', $query, $actor)['clientes'], 'codigo');
$check($clients(['q'=>'92730000']) === ['92730000','92730000-2'], 'Autocomplete por código con P y C sin duplicados');
$period = ['desde'=>'2026-12-10','hasta'=>'2026-12-11'];
$listedClients = static function (array $query=[], ?array $actor=null) use ($get, $period): array {
    $codes = array_values(array_unique(array_column($get('/', $query+$period, $actor)['cotizaciones'], 'CodAux')));
    sort($codes, SORT_STRING);
    return $codes;
};
$pcSeller = ['sub'=>5, 'area'=>'Ventas'];
$check($clients(['q'=>'firma'], $pcSeller) === ['92730000','92730000-2'], 'Usuario P/C recibe solo sus clientes con cotización');
$check($clients(['q'=>'firma']) === ['92730000','92730000-2','TEMPORAL'], 'Autocomplete por nombre mantiene todos los códigos efectivos del listado');
$check($clients(['q'=>'firma']) === $listedClients(), 'Autocomplete y listado comparten el alcance efectivo');
$check($clients(['q'=>'firma','vendedor'=>'20']) === ['92730000-2'] && $listedClients(['vendedor'=>'20']) === ['92730000-2'],
    'Autocomplete y listado filtran el vendedor seleccionado autorizado');
$check($clients(['q'=>'firma','vendedor'=>'70']) === [] && $listedClients(['vendedor'=>'70']) === [],
    'Autocomplete y listado excluyen un vendedor seleccionado no autorizado');
foreach ($clients(['q'=>'firma']) as $code) {
    $check($listedClients(['clienteCod'=>$code]) === [$code], "La sugerencia $code es recuperable por CodAux exacto");
}
foreach (['Administración','Gerencia','Admin'] as $area) {
    $actor = ['sub'=>2,'area'=>$area];
    $check($clients(['q'=>'firma'], $actor) === ['92730000-2'] && $clients(['q'=>'firma'], $actor) === $listedClients([], $actor),
        "$area conserva los códigos efectivos del listado");
    $check($clients(['q'=>'firma','vendedor'=>'70'], $actor) === [], "$area no puede sugerir clientes fuera del alcance");
}
$noVendors = ['sub'=>3,'area'=>'Gerencia'];
$check($clients(['q'=>'firma'], $noVendors) === [] && $listedClients([], $noVendors) === [], 'Un usuario sin códigos recibe cero coincidencias');
$admin = ['sub'=>4,'is_admin'=>1];
$check($clients(['q'=>'firma'], $admin) === $listedClients([], $admin) && !in_array('FUERA', $listedClients([], $admin), true),
    'Autocomplete del administrador usa el respaldo de códigos del listado');
$check($clients(['q'=>'%_']) === [], 'Búsqueda literal de comodines');
$check($get('/', ['desde'=>'2026-12-10','hasta'=>'2026-12-11','clienteCod'=>'92730000'])['total'] === 1, 'Selección exacta por CodAux');
$detail = $get('/detalle/101')['cotizacion'];
$check($detail['CtMonto'] === 119.0 && $detail['TotalNeto'] === 100.0 && $detail['detalle'][0]['CtTotDesc'] === 10.0, 'Detalle, descuentos y montos conservados');
$fixture->exec("WITH RECURSIVE nums(i) AS (SELECT 1 UNION ALL SELECT i+1 FROM nums WHERE i<16)
    INSERT INTO cwtauxi SELECT 'TOPE'||i,'Límite '||i FROM nums;
    WITH RECURSIVE nums(i) AS (SELECT 1 UNION ALL SELECT i+1 FROM nums WHERE i<16)
    INSERT INTO nwcotiza(CotNum,CodAux,VenCod) SELECT i,'TOPE'||i,'09' FROM nums;");
$check(count($clients(['q'=>'TOPE'])) === 15, 'Autocomplete limitado a 15');
$fixture->exec("WITH RECURSIVE nums(i) AS (SELECT 1 UNION ALL SELECT i+1 FROM nums WHERE i<800)
    INSERT INTO nwcotiza SELECT 1000+i,'2025-02-15','92730000','Contacto','09','A',110,10,0,100,119 FROM nums;");
$soloKpis = static function (array $summary): array {
    unset($summary['mes']['preview'], $summary['total']['preview']);
    return $summary;
};
$fixture->consultasCotizaciones = 0;
$antes = hrtime(true);
$legacy = $get('/resumen', $range);
$msLegacy = (hrtime(true) - $antes) / 1e6;
$consultasLegacy = $fixture->consultasCotizaciones;
$fixture->consultasCotizaciones = 0;
$antes = hrtime(true);
$compacto = $get('/indicadores', $range);
$msCompacto = (hrtime(true) - $antes) / 1e6;
$check($consultasLegacy === 4 && $fixture->consultasCotizaciones === 1, 'Indicadores agregan en una consulta y omiten las lecturas de filas');
$check($compacto === $soloKpis($legacy), 'Indicadores mantienen montos, descuentos y conteos históricos y del período');
$fixture->consultasCotizaciones = 0;
$check($get('/vista', $range + ['alcance'=>'mes'])['preview'] === $legacy['mes']['preview']
    && $get('/vista', $range + ['alcance'=>'total'])['preview'] === $legacy['total']['preview']
    && $fixture->consultasCotizaciones === 2, 'Cada vista consulta solo sus filas, conserva el listado y el orden');
$seleccion = ['mes'=>12,'anio'=>2026,'vendedor'=>'20'];
$check($get('/dashboard/indicadores', $seleccion) === $soloKpis($dashboard)
    && $get('/dashboard/vista', $seleccion + ['alcance'=>'mes'])['preview'] === $dashboard['mes']['preview'],
    'Las rutas de Jefatura mantienen el mes seleccionado completo');
$check($get('/indicadores', $range) === $get('/indicadores', $range + ['mes'=>2,'anio'=>2025]), 'El vendedor mantiene el rango efectivo, independiente del mes del Dashboard');
$check($get('/indicadores', ['vendedor'=>'70'])['total']['totalCotizaciones'] === 0
    && $get('/vista', ['vendedor'=>'70','alcance'=>'total'])['preview'] === []
    && $get('/dashboard/vista', ['vendedor'=>'09','mes'=>12,'anio'=>2026,'alcance'=>'total'], ['sub'=>2])['preview'] === [],
    'Vistas e indicadores aíslan los códigos de cada vendedor');

final class RespuestaCotizacionesFixture extends RuntimeException {}
function json_response(array $data, int $status = 200): never { throw new RespuestaCotizacionesFixture('', $status); }
function require_current_user(bool $inicializarMenus = true): array { return $GLOBALS['actorCotizacionesFixture']; }
$router = require __DIR__ . '/../api/routes/cotizaciones.php';
foreach (['/dashboard/indicadores','/dashboard/vista','/dashboard/resumen','/indicadores','/vista','/resumen'] as $path) {
    foreach ([VentasPropiasAccess::DASHBOARD, VentasPropiasAccess::COTIZACIONES] as $permiso) {
        $GLOBALS['actorCotizacionesFixture'] = ['sub'=>1,'area'=>'jefatura_comercial',
            'menus'=>[['codigo'=>$permiso]],'vendedores'=>[['tipo'=>'P','cod_vendedor'=>'09']]];
        $status = 0;
        try {
            $router('GET', $path, $range + ['mes'=>12,'anio'=>2026,'alcance'=>'mes'], [], ['cotizaciones'=>$service]);
        } catch (RuntimeException $error) {
            $status = $error->getCode();
        }
        $esperado = str_starts_with($path, '/dashboard/') === ($permiso === VentasPropiasAccess::DASHBOARD) ? 200 : 403;
        $check($status === $esperado, "La ruta $path conserva la autorización esperada para $permiso");
    }
}
unset($GLOBALS['actorCotizacionesFixture']);
printf("Cotizaciones SQLite: %d → 1 consultas; %d → 1 filas SQL devueltas; %d → %d bytes; %.2f → %.2f ms.\n",
    $consultasLegacy, 2 + count($legacy['mes']['preview']) + count($legacy['total']['preview']),
    strlen(json_encode($legacy)), strlen(json_encode($compacto)), $msLegacy, $msCompacto);
echo "OK $checks verificaciones de Cotizaciones con Softland simulado en SQLite.\n";
