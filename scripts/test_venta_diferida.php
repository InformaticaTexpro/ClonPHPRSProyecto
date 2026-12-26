<?php
declare(strict_types=1);

// Contratos TDD sobre el servicio y la proyección reales, con fecha inyectada y doble SQLite.
foreach (['Env','Http','Services','SharedServiceHelpers','Security','AnalyticsService','GerenciaService','ConcursoVentasService',
    'VentaDiferidaService','CobranzaService','VentasService','JefaturaComercialService','NotasVentaService'] as $class) {
    require_once __DIR__ . '/../api/src/' . $class . '.php';
}
$cierreDir = sys_get_temp_dir() . '/venta-diferida-' . bin2hex(random_bytes(8));
$_ENV['CONCURSO_CIERRES_DIR'] = $cierreDir;
register_shutdown_function(static function () use ($cierreDir): void {
    if (is_file($cierreDir.'/2026-10.json')) unlink($cierreDir.'/2026-10.json');
    if (is_file($cierreDir.'/2026-11.json')) unlink($cierreDir.'/2026-11.json');
    if (is_file($cierreDir.'/.cierres.lock')) unlink($cierreDir.'/.cierres.lock');
    if (is_dir($cierreDir)) rmdir($cierreDir);
});

final class VentaDiferidaFixture extends PDO
{
    public array $cargasConcurso = [];
    public int $lecturasPrimeraCompra = 0;
    public int $lecturasCompartidas = 0;

    public function __construct()
    {
        parent::__construct('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
        $this->sqliteCreateFunction('YEAR', static fn($date) => (int)substr($date, 0, 4));
        $this->sqliteCreateFunction('MONTH', static fn($date) => (int)substr($date, 5, 2));
        $this->sqliteCreateFunction('ISO_DATE', static fn($date) =>
            strlen($date) === 8 ? substr($date, 0, 4).'-'.substr($date, 4, 2).'-'.substr($date, 6, 2) : $date);
        $this->exec("CREATE TABLE iw_gsaen (NroInt INT, Folio INT, Tipo TEXT, Fecha TEXT, Estado TEXT, CodVendedor TEXT, CodAux TEXT, NomAux TEXT,CanCod TEXT,
                TipoDctoRefAut TEXT, NroIntDctoRefAut INT, DTE_SiiTDoc INT DEFAULT 33, FechaGenDTE TEXT, FecHoraCreacion TEXT, SubTipoDocto TEXT);
            CREATE TABLE iw_gmovi (NroInt INT, Tipo TEXT, CodProd TEXT, TotLinea REAL, CantFacturada REAL, Linea INT DEFAULT 1);
            CREATE TABLE IW_vsnpDocRefFacturaBatch (TipoRef TEXT,NroIntRef INT,Tipo TEXT,NroInt INT);
            CREATE TABLE IW_GSaEn_RefDTE (Tipo TEXT,NroInt INT,FolioRef TEXT,CodRefSII TEXT,FechaRef TEXT);
            CREATE TABLE iw_tprod (CodProd TEXT, DesProd TEXT, CtaVentas TEXT, PrecioVta REAL);
            CREATE TABLE cwtauxi (CodAux TEXT, NomAux TEXT, RutAux TEXT);
            CREATE TABLE cwtauxven (CodAux TEXT, VenCod TEXT);
            CREATE TABLE cwtvend (VenCod TEXT,VenDes TEXT);
            CREATE TABLE cwtcvcl (CodAux TEXT);
            CREATE TABLE usuario (id INT, codigo TEXT, nombre TEXT, area TEXT, email TEXT, is_active INT);
            CREATE TABLE usuario_vendedor (usuario_id INT, cod_vendedor TEXT, tipo TEXT);
            CREATE TABLE vendedor_meta (id INTEGER PRIMARY KEY, usuario_id INT, fecha TEXT, tipo_periodo TEXT, meta REAL, activo INT, observacion TEXT);
            CREATE TABLE categoriasproducto (Cta TEXT, Categoria TEXT);
            CREATE TABLE factura_compartida (id INT, folio INT, fecha TEXT, cliente TEXT, monto_neto REAL, monto_asignado REAL,
                porcentaje REAL, cod_vendedor_principal TEXT, cod_vendedor_compartido TEXT, rol TEXT, mes INT, anio INT);
            INSERT INTO usuario VALUES (7,'629','Vendedor fixture','PRODUCTOS_QUIMICOS','vendedor@example.test',1),
                (42,'01','01 TEXPRO','VENTAS','texpro@example.test',1);
            INSERT INTO usuario_vendedor VALUES (7,'629','P'),(42,'01','P');
            INSERT INTO cwtvend VALUES ('629','Vendedor fixture'),('01','01 TEXPRO');
            INSERT INTO vendedor_meta (usuario_id,fecha,tipo_periodo,meta,activo)
                VALUES (7,'2026-01-01','anual',10000000,1);
            INSERT INTO iw_tprod VALUES ('BASE','Producto base','Q',1000000),('DIF-PROD','Producto proyecto','Q',5000000);
            INSERT INTO categoriasproducto VALUES ('Q','QUIMICOS');
            INSERT INTO cwtauxi VALUES ('PROY','Cliente proyecto','10000000-8'),('BASE','Cliente habitual','10000001-6'),
                ('CORP','Cliente corporativo habitual','10000002-4');
            INSERT INTO cwtauxven VALUES ('PROY','629'),('BASE','629');");
        $migration = file_get_contents(__DIR__.'/../database/migrations/012_ventas_diferidas.sql');
        $ddl = explode(';',$migration)[0];
        // Solo dialecto de persistencia. Se reutiliza el esquema de producción.
        $ddl = str_replace('BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY','INTEGER PRIMARY KEY AUTOINCREMENT',$ddl);
        $ddl = preg_replace('/ENUM\([^)]*\)/','TEXT',$ddl);
        $ddl = preg_replace('/UNIQUE KEY \w+ \(([^)]+)\)/','UNIQUE ($1)',$ddl);
        $ddl = preg_replace('/,\s*KEY \w+ \([^)]+\)/','',$ddl);
        $this->exec(preg_replace('/\) ENGINE=.*$/s',')',$ddl));
        $ncDdl = explode(';',file_get_contents(__DIR__.'/../database/migrations/013_ventas_diferidas_nc.sql'))[1];
        $this->exec(preg_replace('/\) ENGINE=.*$/s',')',$ncDdl));
        $periodDdl = explode(';',file_get_contents(__DIR__.'/../database/migrations/014_ventas_diferidas_periodo_reconocimiento.sql'))[0];
        $this->exec(str_replace(['IF NOT EXISTS ',' AFTER activado_en'],'',$periodDdl));
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        if (str_contains($query, 'FROM IdentidadesActuales ca LEFT JOIN PrimerasComprasRut')) $this->lecturasPrimeraCompra++;
        if (str_contains($query, 'AS ventaDocumento')) $this->lecturasCompartidas++;
        if (str_contains($query,' AS grupoPrefijoSA')) {
            $this->cargasConcurso[] = str_contains($query,' AS codigoProducto,') ? 'productos detalle' : 'productos resumen';
        } elseif (str_contains($query,'WITH Candidatos AS') && str_contains($query,'h.NroInt, h.Tipo AS tipo')) {
            $this->cargasConcurso[] = str_contains($query,'LTRIM(RTRIM(h.CodVendedor)) IN') ? 'clientes individual' : 'clientes global';
        }
        // Traducción de dialecto: conserva filtros, fechas, joins y agregaciones del servicio real.
        $query = str_replace(['[PRODIN].[softland].', ' + ', 'ISNULL(', 'COUNT_BIG(', 'CONVERT(date, ?, 23)'],
            ['', ' || ', 'IFNULL(', 'COUNT(', 'DATE(?)'], $query);
        $query = preg_replace('/CONVERT\(varchar\(10\),\s*([\w.]+),\s*(?:23|120)\)/i', 'DATE($1)', $query);
        $query = preg_replace('/CONVERT\(date,\s*([\w.]+)\)/i', 'DATE($1)', $query);
        $query = preg_replace('/CONVERT\(varchar\((?:50|80|250|max)\),\s*([\w.]+)\)/i', 'CAST($1 AS TEXT)', $query);
        $query = str_replace('CONVERT(nvarchar(255),NomAux)','CAST(NomAux AS TEXT)',$query);
        $query = preg_replace('/CONVERT\(varchar\(19\),\s*([\w.]+),\s*120\)/i','CAST($1 AS TEXT)',$query);
        $query = preg_replace('/TRY_CONVERT\((?:bigint|int),\s*([\w.]+)\)/i','CAST($1 AS INTEGER)',$query);
        $query = preg_replace('/SUM\(CONVERT\(decimal\(38,\s*6\), (CASE.*?END)\)\)/s', 'SUM($1)', $query);
        $query = preg_replace('/FROM \(VALUES (.+?)\) c\(CodAux\)/s', 'FROM (SELECT column1 AS CodAux FROM (VALUES $1)) c', $query);
        $query = preg_replace('/CONVERT\(varchar\(64\),0x([0-9a-f]+)\)/i', "CAST(X'$1' AS TEXT)", $query);
        $query = preg_replace('/JOIN \(VALUES (.+?)\) AS a\(Folio,Vendedor,Periodo,Factor\)/s',
            'JOIN (SELECT column1 AS Folio,column2 AS Vendedor,column3 AS Periodo,column4 AS Factor FROM (VALUES $1)) AS a', $query);
        $query = preg_replace('/((?:MONTH|YEAR)\([\w.]+\)\s*[<>=]+\s*)\?/i', '$1CAST(? AS INTEGER)', $query);
        $query = preg_replace('/(\bFecha\s*[<>=]+\s*)\?/i', '$1ISO_DATE(?)', $query);
        $query = preg_replace("/'(20\d{2})(\d{2})(\d{2})'/", "'$1-$2-$3'", $query);
        return parent::prepare($query, $options);
    }

    public function factura(int $id, string $date, string $vendor, string $client, int $amount, string $product = 'BASE'): void
    {
        $this->prepare("INSERT INTO iw_gsaen (NroInt,Folio,Tipo,Fecha,Estado,CodVendedor,CodAux,NomAux) VALUES (?, ?, 'F', ?, 'V', ?, ?, ?)")
            ->execute([$id,$id,$date,$vendor,$client,$client]);
        $this->prepare("INSERT INTO iw_gmovi (NroInt,Tipo,CodProd,TotLinea,CantFacturada) VALUES (?, 'F', ?, ?, 1)")->execute([$id,$product,$amount]);
    }

    public function credito(int $id, string $date, int $amount, string $product = 'DIF-PROD', string $reference = 'interno'): void
    {
        $stmt = $this->prepare("INSERT INTO iw_gsaen
            (NroInt,Folio,Tipo,Fecha,Estado,CodVendedor,CodAux,NomAux,TipoDctoRefAut,NroIntDctoRefAut,FechaGenDTE)
            VALUES (?,?,'N',?,'V','629','PROY','Proyecto',?,?,?)");
        $stmt->execute([$id,$id,$date,$reference==='interno'?'F':null,$reference==='interno'?380382:null,$date.' 09:15:00']);
        $this->prepare("INSERT INTO iw_gmovi (NroInt,Tipo,CodProd,TotLinea,CantFacturada) VALUES (?,'N',?,?,0)")
            ->execute([$id,$product,$amount]);
        if ($reference === 'vista') {
            $this->prepare("INSERT INTO IW_vsnpDocRefFacturaBatch VALUES ('N',?,'F',380382)")->execute([$id]);
        } elseif ($reference === 'dte') {
            $this->prepare("INSERT INTO IW_GSaEn_RefDTE VALUES ('N',?,'380382','33','2026-09-15')")->execute([$id]);
        }
    }

    public function intencion(string $type, string $date, int $nroint = 380382, array $activation = []): array
    {
        $db = new Database($this);
        $actor = ['id'=>($date === '2026-11-20' ? 8 : 9),'menus'=>[['codigo'=>VentaDiferidaService::MENU]]];
        $service = new VentaDiferidaService($db,new AnalyticsService($db),static fn() => new DateTimeImmutable($date.' 12:00:00',new DateTimeZone('America/Santiago')));
        if ($type === 'DIFERIR') {
            return $service->route($actor,'POST','/ventas-diferidas',[],['folio'=>$nroint,'nroint'=>$nroint,'motivo'=>'Proyecto fixture']);
        } else {
            $stmt = $this->prepare('SELECT id FROM venta_reconocimiento_diferido WHERE nroint=?');
            $stmt->execute([$nroint]);
            $id = (int)$stmt->fetchColumn();
            return $service->route($actor,'PATCH',"/ventas-diferidas/$id/activar",[],$activation);
        }
    }
}

// Inyección de la misma base en memoria para ambos orígenes. No hay conexión externa.
final class Database
{
    public static ?PDO $authFixture = null;
    public ?Closure $antesDeActualizar = null;
    private PDO $fixture;
    public function __construct(?PDO $fixture = null) { $this->fixture = $fixture ?? self::$authFixture; }
    public function softland(): PDO { return $this->fixture; }
    public function mysql(): PDO { return $this->fixture; }
    public function softlandAvailable(): bool { return true; }
    public function fetchAll(string $sql, array $params = []): array
    {
        $stmt=$this->fixture->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
    public function fetchOne(string $sql, array $params = []): ?array
    {
        return $this->fetchAll($sql, $params)[0] ?? null;
    }
    public function execute(string $sql, array $params = []): int
    {
        if ($this->antesDeActualizar && str_starts_with($sql,'UPDATE venta_reconocimiento_diferido')) {
            $hook = $this->antesDeActualizar;
            $this->antesDeActualizar = null;
            $hook();
        }
        $stmt = $this->fixture->prepare($sql);
        $stmt->execute($params);
        return $stmt->rowCount();
    }
}

function ventaDiferidaEscenario(?string $compraPrevia = null): VentaDiferidaFixture
{
    $fixture = new VentaDiferidaFixture();
    $fixture->factura(1,'2025-01-01','629','BASE',1000000);
    $fixture->factura(8,'2026-08-28','01','CORP',1000000);
    if ($compraPrevia !== null) $fixture->factura(2,$compraPrevia,'629','PROY',1000000);
    $fixture->factura(380382,'2026-09-15','629','PROY',5000000,'DIF-PROD');
    $fixture->factura(3,'2026-09-16','629','BASE',2000000);
    $fixture->factura(4,'2026-09-17','01','CORP',1000000);
    return $fixture;
}

function ventaDiferidaComprasPosteriores(VentaDiferidaFixture $fixture): void
{
    $fixture->factura(5,'2026-10-10','629','PROY',1000000);
    $fixture->factura(6,'2026-11-08','629','PROY',1000000);
    $fixture->factura(7,'2026-11-09','629','BASE',3000000);
}

final class VentaDiferidaLecturas
{
    private AnalyticsService $analytics;
    private GerenciaService $gerencia;
    private ConcursoVentasService $concurso;
    private array $relations = [];

    public function __construct(private VentaDiferidaFixture $fixture)
    {
        $db = new Database($fixture);
        $this->analytics = new AnalyticsService($db,null,new VentaDiferidaAtribucion($db));
        $this->gerencia = new GerenciaService($db, $this->analytics);
        $this->concurso = new ConcursoVentasService($db, $this->analytics, $this->gerencia);
        $this->relations = $db->fetchAll('SELECT u.id AS usuarioId, u.area AS area, uv.cod_vendedor AS codigoAsociado, uv.tipo AS tipo
            FROM usuario u INNER JOIN usuario_vendedor uv ON uv.usuario_id=u.id');
    }

    public function global(int $month): int
    {
        // Motor de facturación del resumen comercial de Gerencia, sin calcular guías u otros KPI.
        return (new ReflectionMethod(GerenciaService::class,'obtenerMontosDescuento'))
            ->invoke($this->gerencia,2026,$month,$month)['montoVenta'];
    }

    public function vendedor(int $month, int $user = 7): array
    {
        return $this->analytics->resumen(['sub'=>$user],['anio'=>2026,'mes'=>$month]);
    }

    public function folio(int $month, int $user = 7): array
    {
        return array_values(array_filter($this->ventasMes($month,$user),static fn($row) => $row['Folio'] === 380382));
    }

    public function ventaCliente(int $month): int
    {
        $projectRows = array_filter($this->ventasMes($month,7),static fn($row) => $row['CodAux'] === 'PROY');
        return array_sum(array_column($projectRows,'monto'));
    }

    private function ventasMes(int $month, int $user): array
    {
        return $this->analytics->ventasMes(['sub'=>$user],['anio'=>2026,'mes'=>$month])['ventas'];
    }

    public function evento(int $month, int $user = 7): array
    {
        $result=$this->analytics->concursoClientes($this->relations,$month,$user,null,true,true);
        $categories = [];
        $points = 0.0;
        $folios = [];
        foreach ($result['clientes'] as $row) {
            if ($row['clienteCodigo'] !== 'PROY') continue;
            $categories[] = $row['categoria'];
            $points += (float)$row['puntos'];
            array_push($folios, ...array_map('intval',array_column($row['folios'],'folio')));
        }
        sort($folios);
        return [$categories ? implode(',', $categories) : 'ninguno',$points,$folios];
    }

    public function clasificacionOriginal(): string
    {
        // Clasificación a la fecha de la factura, independiente de la bandeja de eventos acreditados.
        $fecha = new DateTimeImmutable((string)$this->fixture->query("SELECT Fecha FROM iw_gsaen
            WHERE NroInt=380382 AND Tipo='F' AND Estado<>'A'")->fetchColumn());
        $primera = $this->analytics->firstPurchasesByRut(['PROY'])['PROY']['FechaPrimeraRut'];
        $stmt = $this->fixture->prepare("SELECT MAX(Fecha) FROM iw_gsaen WHERE CodAux='PROY' AND Tipo='F' AND Estado<>'A' AND Fecha<?");
        $stmt->execute([$fecha->format('Y-m-d')]);
        $previa = $stmt->fetchColumn();
        $dias = (int)ConcursoReglasMeta::load()['clientesRecuperados']['diasMinimosSinCompra'];
        $classification = (new ReflectionMethod(AnalyticsService::class,'clasificarClienteCartera'))->invoke(
            $this->analytics,new DateTimeImmutable($primera),$previa ? new DateTimeImmutable($previa) : null,$fecha,$fecha,$fecha,$dias
        );
        return $classification['nuevo'] ? 'nuevos' : ($classification['recuperado'] ? 'recuperados' : 'ninguno');
    }

    public function puntajeSeptiembre(): int
    {
        return $this->concurso->puntaje(['sub'=>7],['anio'=>2026,'mes'=>9])['puntos'];
    }

    public function concurso(int $month, int $user = 7, bool $detail = true): array
    {
        // Base congelada de prueba, sin consultar cierres oficiales ni escribir snapshots.
        $categories = array_fill_keys(['QUIMICOS','ACCESORIOS','TRAT_AGUA','AEROSOLES'],['promedioBase'=>0]);
        $base = ['version'=>1,'periodoDesde'=>'2026-06','periodoHasta'=>'2026-08',
            'vendedores'=>[['usuarioId'=>$user,'categorias'=>$categories]]];
        $rows = (new ReflectionMethod(GerenciaService::class,'concursoResumenMes'))->invoke(
            $this->gerencia,['anio'=>'2026','mes'=>(string)$month],$detail ? $user : null,$base
        )['items'];
        return array_column($rows,null,'usuarioId')[$user];
    }
}

$fixture=ventaDiferidaEscenario();
$reads=new VentaDiferidaLecturas($fixture);
$globalBefore=$reads->global(9);
$original=$reads->vendedor(9)['totalVentas'];
$corporate=$reads->vendedor(9,42)['totalVentas'];
$corpBefore=$reads->concurso(9,42,false);
$originalEvent=$reads->evento(9);
$originalKind=$reads->clasificacionOriginal();
$fixture->intencion('DIFERIR','2026-09-15');
$reads=new VentaDiferidaLecturas($fixture);
$pending=[$reads->vendedor(9)['totalVentas'],$reads->vendedor(9,42)['totalVentas']];
$pendingProgress=$reads->vendedor(9)['progreso'];
$corpContest=$reads->concurso(9,42,false);
$pendingOwnerEvent=$reads->evento(9);
$pendingGlobal=$reads->global(9);
ventaDiferidaComprasPosteriores($fixture);
$beforeNovember=$reads->vendedor(11)['totalVentas'];
$globalNovember=$reads->global(11);
$beforePoints=$reads->concurso(11)['puntosMeta'];
$fixture->intencion('ACTIVAR','2026-11-20');
$reads=new VentaDiferidaLecturas($fixture);
$november=$reads->concurso(11);
$novemberEvent=$reads->evento(11);
$novemberRow=$reads->folio(11);
$recognized=$beforeNovember+5000000;
$rules=ConcursoReglasMeta::load();
$newPoints=(float)$rules['clientesNuevos']['puntos'];
$recoveredPoints=(float)$rules['clientesRecuperados']['puntos'];
$targetPoints=ConcursoReglasMeta::evaluate(10000000,$recognized)['puntosMeta'];

$threshold=(int)$rules['clientesRecuperados']['diasMinimosSinCompra'];
$previous=(new DateTimeImmutable('2026-09-15'))->modify("-$threshold days")->format('Y-m-d');
$recovery=ventaDiferidaEscenario($previous);
$recoveryReads=new VentaDiferidaLecturas($recovery);
$recoveryOriginal=$recoveryReads->evento(9);
$recoveryKind=$recoveryReads->clasificacionOriginal();
$recovery->intencion('DIFERIR','2026-09-15');
$recoveryReads=new VentaDiferidaLecturas($recovery);
$recoveryPending=$recoveryReads->evento(9);
ventaDiferidaComprasPosteriores($recovery);
$recovery->intencion('ACTIVAR','2026-11-20');
$recoveryReads=new VentaDiferidaLecturas($recovery);
$recoveryNovember=$recoveryReads->evento(11);
$none=ventaDiferidaEscenario('2026-08-15');
$noneReads=new VentaDiferidaLecturas($none);
$noneBefore=$noneReads->evento(9);
$noneKind=$noneReads->clasificacionOriginal();
$none->intencion('DIFERIR','2026-09-15');
ventaDiferidaComprasPosteriores($none);
$none->intencion('ACTIVAR','2026-11-20');
$noneReads=new VentaDiferidaLecturas($none);

$projectProductRows=[];
foreach ($november['productos'] as $category) foreach ($category['documentos'] ?? [] as $document) {
    if ((int)$document['folio'] === 380382 && $document['codigoProducto'] === 'DIF-PROD') $projectProductRows[]=$document;
}
$ranking = new ConcursoHistorialRankingService(static fn(int $month): array => [
    'estado'=>'CERRADO','version'=>1,'snapshot'=>['vendedores'=>[$november,$corpContest]],
]);
$rankingRows=array_merge(...array_column($ranking->ranking(['anio'=>2026,'mes'=>11])['tramos'],'vendedores'));
$rankingRow=$rankingRows[0];
$expectedRankingPoints=$targetPoints+$newPoints+array_sum(array_map(static fn($cat) =>
    ConcursoReglasMeta::productPoints((float)($cat['superacion'] ?? 0) + ($cat['categoria'] === 'QUIMICOS' ? 5000000 : 0)),
    array_filter($november['productos'],static fn($cat) => empty($cat['informativo']))));

$repeatedBefore=[$reads->vendedor(11)['totalVentas'],count($reads->folio(11)),$reads->evento(11)[1]];
$fixture->intencion('ACTIVAR','2026-12-01');
$reads=new VentaDiferidaLecturas($fixture);
$repeatedAfter=[$reads->vendedor(11)['totalVentas'],count($reads->folio(11)),$reads->evento(11)[1]];
$boundary=[];
foreach (['2026-11-30','2026-12-01'] as $activationDate) {
    $edge=ventaDiferidaEscenario();
    $edge->intencion('DIFERIR','2026-09-15');
    ventaDiferidaComprasPosteriores($edge);
    $edge->intencion('ACTIVAR',$activationDate);
    $edgeReads=new VentaDiferidaLecturas($edge);
    $boundary[]= [count($edgeReads->folio(11)),count($edgeReads->folio(12)),$edgeReads->clasificacionOriginal(),
        $edgeReads->evento(11)[1],$edgeReads->evento(12)[1]];
}

// Los importes base evitan verdes por falta de documentos o por un adaptador que filtre de más.
if ([$globalBefore,$original,$corporate,$globalNovember,$beforeNovember] !== [8000000,7000000,1000000,4000000,4000000]
    || [$originalKind,$recoveryKind,$noneKind] !== ['nuevos','recuperados','ninguno']
    || $originalEvent[0] !== 'nuevos' || $recoveryOriginal !== ['recuperados',$recoveredPoints,[380382]] || $noneBefore[0] !== 'ninguno') {
    throw new LogicException('Las lecturas históricas del fixture no coinciden con el control.');
}

$document=$fixture->query('SELECT Fecha,CodVendedor FROM iw_gsaen WHERE NroInt=380382')->fetch(PDO::FETCH_NUM);
$tests=[
    ['01 Global septiembre', [$globalBefore,$globalBefore], [$globalBefore,$pendingGlobal]],
    ['02 Atribucion septiembre 629/01/suma', [$original-5000000,$corporate+5000000,$globalBefore], [...$pending,array_sum($pending)]],
    ['03 01 corporativo: importe, meta, cumplimiento, variacion de puntos/eventos, ranking',
        [$corporate+5000000,0,0,0.0,0,0,false],
        [$pending[1],$reads->vendedor(9,42)['meta'],$reads->vendedor(9,42)['progreso'],
            (float)$corpContest['totalMes']-(float)$corpBefore['totalMes'],
            $corpContest['clientesNuevos']-$corpBefore['clientesNuevos'],
            $corpContest['clientesRecuperados']-$corpBefore['clientesRecuperados'],
            in_array('01 TEXPRO',array_column($rankingRows,'vendedor'),true)]],
    ['04 Global noviembre', [$globalNovember,$globalNovember], [$globalNovember,$reads->global(11)]],
    ['05 Venta y apariciones noviembre', [$recognized,1], [$reads->vendedor(11)['totalVentas'],count($novemberRow)]],
    ['06 Cumplimiento Sep pendiente / Sep activada / Nov', [20,20,90], [$pendingProgress,$reads->vendedor(9)['progreso'],$reads->vendedor(11)['progreso']]],
    ['07 Puntos Sep oficiales / meta Nov antes y despues / nuevo Nov', [0,ConcursoReglasMeta::evaluate(10000000,$beforeNovember)['puntosMeta'],$targetPoints,$newPoints],
        [$reads->puntajeSeptiembre(),$beforePoints,$november['puntosMeta'],(float)$november['puntosNuevos']]],
    ['08 Nuevo: clasificacion original, Sep pendiente, Oct, Nov acreditado', ['nuevos','ninguno','ninguno',['nuevos',$newPoints,[380382]]],
        [$originalKind,$pendingOwnerEvent[0],$reads->evento(10)[0],$novemberEvent]],
    ['09 Recuperado: original, Sep pendiente, Oct, Nov acreditado', ['recuperados','ninguno','ninguno',['recuperados',$recoveredPoints,[380382]]],
        [$recoveryKind,$recoveryPending[0],$recoveryReads->evento(10)[0],$recoveryNovember]],
    ['10 Clasificacion original estable tras compras', ['nuevos','recuperados','ninguno'],
        [$reads->clasificacionOriginal(),$recoveryReads->clasificacionOriginal(),$noneReads->clasificacionOriginal()]],
    ['11 Producto/cliente/ranking vendedor y global Nov', [1,5000000,6000000,$recognized,$expectedRankingPoints,$globalNovember],
        [count($projectProductRows),(int)array_sum(array_column($projectProductRows,'atribuida')),$reads->ventaCliente(11),(int)$november['venta'],
            $rankingRow['totalMes'],$reads->global(11)]],
    ['12 Septiembre historico tras activar: 629/01/folio 01', [$original-5000000,$corporate+5000000,1],
        [$reads->vendedor(9)['totalVentas'],$reads->vendedor(9,42)['totalVentas'],count($reads->folio(9,42))]],
    ['13 Activar dos veces: sumar una sola vez', [[$recognized,1,$newPoints],[$recognized,1,$newPoints]], [$repeatedBefore,$repeatedAfter]],
    ['14 30-11 / 01-12: apariciones, clasificacion original y puntos Nov/Dic',
        [[1,0,'nuevos',$newPoints,0.0],[0,1,'nuevos',0.0,$newPoints]],$boundary],
    ['15 Fecha y vendedor originales preservados', ['2026-09-15','629','629'],
        [$document[0],$document[1],$novemberRow[0]['CodVendedor'] ?? null]],
];

$failures=0;
foreach ($tests as [$label,$expected,$actual]) {
    $passed=$expected===$actual;
    if (!$passed) $failures++;
    printf("%s | %s | esperado=%s | actual=%s\n",$passed?'PASS':'FAIL',$label,json_encode($expected),json_encode($actual));
}
printf("%d casos, %d PASS, %d FAIL. Servicios actuales sobre SQLite en memoria.\n",count($tests),count($tests)-$failures,$failures);

$integracion = 0;
$check = static function (bool $pass, string $test) use (&$integracion): void {
    if (!$pass) throw new RuntimeException('FALLO integración: '.$test);
    $integracion++;
};
$expectError = static function (int $code, Closure $call) use ($check): void {
    try { $call(); } catch (RuntimeException $e) { $check($e->getCode() === $code,$e->getMessage()); return; }
    throw new LogicException("Faltó HTTP $code.");
};
$db = new Database($fixture);
$service = new VentaDiferidaService($db,new AnalyticsService($db));
$menu = ['codigo'=>VentaDiferidaService::MENU,'activo'=>1];
foreach ([
    ['id'=>1,'area'=>'rrhh','menus'=>[$menu]],
    ['id'=>2,'area'=>'bodega','is_admin'=>1],
    ['id'=>3,'area'=>'cobranza','menus_directos'=>[$menu]],
] as $actor) {
    $check(VentaDiferidaService::permite($actor) && $service->route($actor,'GET','/ventas-diferidas',[],[])['ok'],'Permiso efectivo de página y API');
}
foreach ([['id'=>3,'area'=>'rrhh'],['id'=>4,'area'=>'ventas'],['id'=>5,'area'=>'cobranza','menus_directos'=>[array_replace($menu,['activo'=>0])]]] as $actor) {
    $check(!VentaDiferidaService::permite($actor),'Sin permiso de página');
    foreach ([['GET','/ventas-diferidas'],['GET','/ventas-diferidas/facturas'],['POST','/ventas-diferidas'],['PATCH','/ventas-diferidas/1/activar']] as [$method,$path]) {
        $expectError(403,fn()=>$service->route($actor,$method,$path,[],[]));
    }
}
$actor = ['id'=>10,'menus'=>[$menu]];
$row = $service->route($actor,'GET','/ventas-diferidas',['estado'=>'ACTIVADA'],[])['ventas'][0];
$check($row['activado_en'] === '2026-11-20 12:00:00' && (int)$row['activado_por'] === 8,'Reintento un mes posterior conserva fecha y usuario');
$expectError(409,fn()=>$service->route($actor,'POST','/ventas-diferidas',[],['folio'=>380382,'nroint'=>380382,'motivo'=>'Duplicado']));

$authData = ventaDiferidaEscenario();
$authData->exec("ALTER TABLE usuario ADD is_admin INT DEFAULT 0;
    INSERT INTO usuario (id,codigo,nombre,area,email,is_active,is_admin) VALUES
        (201,'ADM','Admin fixture','bodega','admin@example.test',1,1),
        (202,'RR','Perfil fixture','rrhh','rrhh@example.test',1,0),
        (203,'DIR','Directo fixture','ventas','directo@example.test',1,0),
        (204,'SIN','Sin permiso fixture','rrhh','sin@example.test',1,0),
        (205,'INA','Inactivo fixture','rrhh','inactivo@example.test',0,0);
    CREATE TABLE menu(id INT,codigo TEXT,nombre TEXT,url TEXT,icono TEXT,grupo TEXT,orden INT,activo INT);
    CREATE TABLE usuario_menu(usuario_id INT,menu_id INT,activo INT);
    CREATE TABLE perfil(id INT,codigo TEXT,nombre TEXT,descripcion TEXT,activo INT);
    CREATE TABLE usuario_perfil(usuario_id INT,perfil_id INT,activo INT);
    CREATE TABLE perfil_menu(perfil_id INT,menu_id INT,activo INT);
    INSERT INTO menu VALUES (91,'rrhh_ventas_diferidas','Ventas Diferidas','/src/modulo/rrhh/ventas-diferidas/index.php','receipt','RRHH',8,1);
    INSERT INTO perfil VALUES (92,'rrhh','RRHH','',1);
    INSERT INTO perfil_menu VALUES (92,91,1);
    INSERT INTO usuario_perfil VALUES (202,92,1),(204,92,0);
    INSERT INTO usuario_menu VALUES (203,91,1),(204,91,0)");
Database::$authFixture = $authData;
$authDb = new Database($authData);
$authService = new VentaDiferidaService($authDb,new AnalyticsService($authDb),static fn()=>new DateTimeImmutable('2026-11-20 10:00:00 America/Santiago'));
$_ENV['JWT_SECRET'] = 'solo-pruebas-en-memoria-ventas-diferidas';
$rrhhRoute = require __DIR__.'/../api/routes/rrhh.php';
$apiServices = ['rrhh'=>null,'ventas_diferidas'=>$authService];
$authChecks = 0;
$authCheck = static function (bool $ok, string $label) use (&$authChecks): void {
    if (!$ok) throw new RuntimeException('FALLO autenticación Ventas Diferidas: '.$label);
    $authChecks++;
};
$authError = static function (int $code, Closure $call) use ($authCheck): void {
    try { $call(); } catch (RuntimeException $error) { $authCheck($error->getCode()===$code, "HTTP $code"); return; }
    throw new LogicException("Faltó HTTP $code.");
};
$token = static fn(int $id)=>Security::jwt_encode(['sub'=>$id, 'is_admin'=>false],env('JWT_SECRET'),3600);
unset($_COOKIE['texpro_token'], $_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION']);
$authError(401,fn()=>$rrhhRoute('POST','/ventas-diferidas',[],[],$apiServices));
$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer token-invalido';
$authError(401,fn()=>$rrhhRoute('GET','/ventas-diferidas',[],[],$apiServices));
$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer '.$token(205);
$authError(401,fn()=>$rrhhRoute('POST','/ventas-diferidas',[],[],$apiServices));
$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer '.$token(204);
$authError(403,fn()=>VentaDiferidaService::autorizar(require_current_user(false)));
$authError(403,fn()=>$rrhhRoute('POST','/ventas-diferidas',[],[],$apiServices));
$authCheck((int)$authData->query('SELECT COUNT(*) FROM venta_reconocimiento_diferido')->fetchColumn()===0,'intentos rechazados sin escrituras');
foreach ([201=>380382,202=>3,203=>1] as $userId=>$folio) {
    $_COOKIE['texpro_token'] = $token($userId);
    unset($_SERVER['HTTP_AUTHORIZATION']);
    $authCheck(VentaDiferidaService::autorizar(require_current_user(false))===$userId,'página con cookie');
    unset($_COOKIE['texpro_token']);
    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer '.$token($userId);
    $actor = require_current_user(false);
    $authCheck($actor['id']===$userId && $actor['sub']===$userId && VentaDiferidaService::permite($actor),'actor vigente preservado');
    $authCheck(array_column($actor['menus'],'codigo')===[VentaDiferidaService::MENU],'menú efectivo del sidebar');
    $authCheck($authService->route($actor,'GET','/ventas-diferidas',[],[])['ok'],'carga de bandeja');
    $authCheck((int)$authService->route($actor,'GET','/ventas-diferidas/facturas',['folio'=>$folio],[])['facturas'][0]['nroint']===$folio,'búsqueda válida');
    $body = ['folio'=>$folio,'nroint'=>$folio,'motivo'=>'Prueba de acceso','creado_por'=>999];
    $saved = $authService->route($actor,'POST','/ventas-diferidas',[],$body)['venta'];
    $authCheck((int)$saved['creado_por']===$userId,'POST audita actor autenticado');
    $items = $authService->route($actor,'GET','/ventas-diferidas',[],[])['ventas'];
    $authCheck((int)$items[0]['folio']===$folio && $items[0]['estado']==='PENDIENTE','bandeja refleja el nuevo registro');
}
$authData->exec('UPDATE menu SET activo=0');
$authError(403,fn()=>VentaDiferidaService::autorizar(require_current_user(false)));
unset($_SERVER['HTTP_AUTHORIZATION'], $_ENV['JWT_SECRET']);
Database::$authFixture = null;
printf("OK %d comprobaciones de autenticación, permisos y registro.\n", $authChecks);

$race = ventaDiferidaEscenario();
$race->intencion('DIFERIR','2026-09-15');
$raceDb = new Database($race);
$sameData = new Database($race);
$raceService = new VentaDiferidaService($raceDb,new AnalyticsService($raceDb),static fn()=>new DateTimeImmutable('2027-01-01 12:00:00',new DateTimeZone('America/Santiago')));
$winner = new VentaDiferidaService($sameData,new AnalyticsService($sameData),static fn()=>new DateTimeImmutable('2027-01-01 12:00:01',new DateTimeZone('America/Santiago')));
$id = (int)$race->query('SELECT id FROM venta_reconocimiento_diferido')->fetchColumn();
$activate = "/ventas-diferidas/$id/activar";
$raceDb->antesDeActualizar = static fn()=>$winner->route(['id'=>11,'menus'=>[$menu]],'PATCH',$activate,[],[]);
$raceResult = $raceService->route($actor,'PATCH',$activate,[],[])['venta'];
$check((int)$raceResult['activado_por'] === 11 && $raceResult['activado_en'] === '2027-01-01 12:00:01','Ambos leen pendiente; solo el primer UPDATE efectivo fija la activación');
$check((int)$race->query('SELECT COUNT(*) FROM venta_reconocimiento_diferido')->fetchColumn() === 1,'Sin doble persistencia');

$corporateTest = ventaDiferidaEscenario();
$corporateTest->exec("INSERT INTO vendedor_meta(usuario_id,fecha,tipo_periodo,meta,activo)
    VALUES (42,'2026-09-01','mensual',10000000,1)");
$corporateTest->intencion('DIFERIR','2026-09-15');
$corporateSummary = (new VentaDiferidaLecturas($corporateTest))->vendedor(9,42);
$check([$corporateSummary['totalVentas'],$corporateSummary['progreso']] === [6000000,10],
    'El monto corporativo temporal queda fuera de la meta aun si existe una meta histórica para el usuario');

$crearCompartida = static function (): VentaDiferidaFixture {
    $data = ventaDiferidaEscenario();
    $data->exec("INSERT INTO usuario VALUES (8,'700','Vendedor compartido','PRODUCTOS_QUIMICOS','otro@example.test',1);
        INSERT INTO usuario_vendedor VALUES (8,'700','C');
        INSERT INTO factura_compartida VALUES (1,380382,'2026-09-15','PROY',5000000,2000000,40,'629','700','compartido',9,2026)");
    return $data;
};
$split = $crearCompartida();
$splitBaseline = new VentaDiferidaLecturas($split);
$oldPoints = [$splitBaseline->evento(9)[1],$splitBaseline->evento(9,8)[1]];
$split->intencion('DIFERIR','2026-09-15');
$splitReads = new VentaDiferidaLecturas($split);
$check($splitReads->vendedor(9)['totalVentas'] === 2000000 && $splitReads->vendedor(9,8)['totalVentas'] === 0
    && $splitReads->vendedor(9,42)['totalVentas'] === 6000000,'Compartida pendiente: solo distribución corporativa');
$split->intencion('ACTIVAR','2026-12-07',380382,['periodo_reconocimiento'=>'2026-11']);
$splitReads = new VentaDiferidaLecturas($split);
$check([$splitReads->vendedor(11)['totalVentas'],$splitReads->vendedor(11,8)['totalVentas'],$splitReads->global(11)]
    === [3000000,2000000,0],'Compartida activada: 60/40, sin doble global ni segundo factor C');
$check(min($oldPoints) > 0 && [$splitReads->evento(11)[1],$splitReads->evento(11,8)[1]] === $oldPoints
    && [$splitReads->evento(9)[1],$splitReads->evento(9,8)[1]] === [0.0,0.0],'Compartida P/C conserva exactamente el puntaje histórico por participante, una sola vez');

$evolucionFixture = $crearCompartida();
$evolucionFixture->intencion('DIFERIR','2026-09-15');
$evolucionFixture->intencion('ACTIVAR','2026-12-07',380382,['periodo_reconocimiento'=>'2026-11']);
$evolucionFixture->credito(380383,'2026-12-09',500000);
$evolucionFixture->factura(621,'2026-10-06','629','BASE',900000);
$evolucionFixture->factura(622,'2026-12-31 23:59:59','629','BASE',1200000);
$evolucionFixture->factura(623,'2027-01-01','629','BASE',500000);
$evolucionFixture->exec("UPDATE iw_gsaen SET Folio=621 WHERE NroInt=622;
    INSERT INTO factura_compartida VALUES
        (2,621,'2026-10-06','BASE',900000,90000,10,'629','700','compartido',10,2026),
        (3,621,'2026-12-31','BASE',1200000,240000,20,'629','700','compartido',12,2026)");
$splitDb = new Database($evolucionFixture);
$splitAnalytics = new AnalyticsService($splitDb, null, new VentaDiferidaAtribucion($splitDb));
$documentosMensuales = new ReflectionMethod(AnalyticsService::class, 'fetchSharedVendorBalances');
$saldosAnuales = new ReflectionMethod(AnalyticsService::class, 'saldosCompartidosEvolucion');
$evolucionFixture->lecturasCompartidas = 0;
$esperados = [];
foreach (range(1, 12) as $mes) $esperados[$mes] = $documentosMensuales->invoke($splitAnalytics, ['629','700'], $mes, 2026);
$consultasMensuales = $evolucionFixture->lecturasCompartidas;
$evolucionFixture->lecturasCompartidas = 0;
$agrupados = $saldosAnuales->invoke($splitAnalytics, [], ['629','700'], 2026);
$check($esperados === $agrupados && $consultasMensuales === 3 && $evolucionFixture->lecturasCompartidas === 1,
    'Evolución agrupa consultas Softland sin mezclar folios de meses distintos, ventas diferidas ni NC');
$check($agrupados[12][700]['incoming'] === 40000.0 && $agrupados[11][700]['incoming'] === 2000000.0,
    'La NC conserva su mes y descuento compartido; la venta diferida conserva el período reconocido');
$evolucion = $splitAnalytics->evolucion(['sub'=>8], ['anio'=>2026])['evolucion'];
$check($evolucion[9]['ventas'] === 90000 && $evolucion[10]['ventas'] === 2000000 && $evolucion[11]['ventas'] === 40000,
    'Evolución visible conserva la atribución P/C y excluye enero siguiente');
$check($splitAnalytics->resumen(['sub'=>7], ['anio'=>2026,'mes'=>12])['totalVentas'] === 660000,
    'Resumen incluye el último segundo de diciembre y excluye el primer instante del año siguiente');
printf("Evolución fixture SQLite: %d → %d consultas Softland de documentos compartidos.\n", $consultasMensuales, 1);

$calendarFixture = $crearCompartida();
$calendarFixture->exec("UPDATE usuario_vendedor SET tipo='C' WHERE cod_vendedor='629';
    INSERT INTO cwtauxven VALUES ('SOLO','629'),('NUEVOC','629'),('NUEVOC','700');
    INSERT INTO factura_compartida VALUES
        (2,382286,'2026-11-05','NUEVOC',314160,219912,70,'629','700','compartido',11,2026)");
$calendarFixture->factura(382286,'2026-11-05','629','NUEVOC',314160);
$calendarFixture->factura(382287,'2026-11-06','629','SOLO',200000);
$calendarAnalytics = new AnalyticsService(new Database($calendarFixture));
$readNovember = static function (int $id) use ($calendarAnalytics): array {
    $years = array_column($calendarAnalytics->clientesNuevosCalendarioForUser($id,['anio'=>2026])['anios'],null,'anio');
    return $years[2026]['meses'][10];
};
$check($readNovember(7) === ['mes'=>11,'cantidad'=>2,'monto'=>194248]
    && $readNovember(8) === ['mes'=>11,'cantidad'=>1,'monto'=>219912],
    'Calendario conserva las cohortes y el factor C histórico, y atribuye el folio compartido según el porcentaje explícito');
$readFolio = static function (int $id) use ($calendarAnalytics): array {
    $sales = $calendarAnalytics->ventasMes(['sub'=>$id],['anio'=>2026,'mes'=>11,'include_compartidas'=>true])['ventas'];
    return array_column(array_values(array_filter($sales,static fn(array $row): bool => (int)$row['Folio']===382286)),'monto');
};
$check($readFolio(7)===[94248] && $readFolio(8)===[219912],
    'Ventas del Mes muestra el saldo del origen C y la parte recibida sin duplicar el folio');
$calendarFixture->exec("INSERT INTO usuario_vendedor VALUES (7,'700','C')");
$consolidatedAnalytics = new AnalyticsService(new Database($calendarFixture));
$consolidated = $consolidatedAnalytics->ventasMes(['sub'=>7],['anio'=>2026,'mes'=>11,'include_compartidas'=>true])['ventas'];
$folioRows = array_values(array_filter($consolidated,static fn(array $row): bool => (int)$row['Folio']===382286));
$check(count($folioRows)===1 && $folioRows[0]['monto']===314160 && $folioRows[0]['venta_lista_folio']===1000000
    && $folioRows[0]['pct_descuento']===68.58,'Ventas del Mes consolida origen y receptor del mismo usuario con el descuento original');

$evolucionFixture->exec("ALTER TABLE iw_gsaen ADD Concepto INT;
    ALTER TABLE iw_gsaen ADD Factura INT;
    INSERT INTO iw_gsaen (NroInt,Folio,Tipo,Fecha,Estado,CodVendedor,CodAux,Concepto,Factura) VALUES
        (801,801,'S','2026-11-30 23:59:59','V','629','BASE',1,0),
        (802,802,'S','2026-12-01 00:00:00','V','629','BASE',1,0),
        (803,803,'S','2026-12-31 23:59:59','V','629','BASE',1,0),
        (804,804,'S','2027-01-01 00:00:00','V','629','BASE',1,0),
        (805,805,'S','2026-12-15','V','700','BASE',1,0),
        (806,806,'S','2026-12-15','V','629','BASE',1,1);
    INSERT INTO iw_gmovi (NroInt,Tipo,TotLinea) VALUES (801,'S',1),(802,'S',2),(803,'S',3),(804,'S',4),(805,'S',5),(806,'S',6);");
$guias = $splitAnalytics->guiasDespacho(['sub'=>7], ['anio'=>2026,'mes'=>12]);
$check(array_column($guias['guias'], 'Folio') === [802,803] && $guias['resumen']['total_monto'] === 5,
    'Guías conserva límites de diciembre, vendedor y condición de no facturada');

$evolucionFixture->factura(625,'2026-10-08','629','PROY',400000);
$relationsSplit = $splitDb->fetchAll('SELECT u.id AS usuarioId, u.area AS area, uv.cod_vendedor AS codigoAsociado, uv.tipo
    FROM usuario u INNER JOIN usuario_vendedor uv ON uv.usuario_id=u.id');
$evolucionFixture->lecturasPrimeraCompra = 0;
$sinReuso = [$splitAnalytics->concursoClientes($relationsSplit, 10), $splitAnalytics->concursoClientes($relationsSplit, 11)];
$consultasPrimeras = $evolucionFixture->lecturasPrimeraCompra;
$evolucionFixture->lecturasPrimeraCompra = 0;
$primeras = [];
$conReuso = [$splitAnalytics->concursoClientes($relationsSplit, 10, primerasCompras: $primeras),
    $splitAnalytics->concursoClientes($relationsSplit, 11, primerasCompras: $primeras)];
$check($sinReuso === $conReuso && $consultasPrimeras === 2 && $evolucionFixture->lecturasPrimeraCompra === 1,
    'Concurso conserva resultados de ambos meses y evita consultar el historial de códigos ya leídos');
printf("Concurso fixture SQLite: %d → %d consultas de primeras compras por RUT en dos meses.\n",
    $consultasPrimeras, $evolucionFixture->lecturasPrimeraCompra);
$evolucionFixture->lecturasPrimeraCompra = 0;
$check($splitAnalytics->concursoClientes($relationsSplit, 11, primerasCompras: $primeras) === $conReuso[1]
    && $evolucionFixture->lecturasPrimeraCompra === 0, 'Concurso reutiliza compras iniciales ya leídas dentro de la solicitud');

foreach ([[$fixture,'nuevos'],[$recovery,'recuperados']] as [$current,$kind]) {
    $currentDb = new Database($current);
    $analytics = new AnalyticsService($currentDb,null,new VentaDiferidaAtribucion($currentDb));
    $cobranza = new CobranzaService($currentDb,$analytics);
    $report = (new ReflectionMethod(CobranzaService::class,'report'))->invoke($cobranza,['desde'=>'2026-11-01','hasta'=>'2026-11-30'],false);
    $event = array_column($report[$kind],null,'codigoCliente')['PROY'] ?? null;
    $check($event && $event['fechaOriginal'] === '2026-09-15' && $event['periodo'] === '2026-11','Cobranzas reconoce '.$kind.' con fecha original preservada');
}
printf("OK %d comprobaciones adicionales de integración.\n",$integracion);

$basePeriodo = $integracion;
$backdated = ventaDiferidaEscenario();
$backdated->exec("UPDATE iw_gsaen SET Fecha='2026-09-08' WHERE Tipo='F' AND NroInt=380382;
    UPDATE iw_gmovi SET TotLinea=9355500 WHERE Tipo='F' AND NroInt=380382");
$backdated->intencion('DIFERIR','2026-12-07');
ventaDiferidaComprasPosteriores($backdated);
$before = new VentaDiferidaLecturas($backdated);
$months = [9,11,12];
$beforeSales = array_map(static fn(int $month)=>$before->vendedor($month)['totalVentas'],$months);
$beforeGlobal = array_map($before->global(...),$months);

foreach (['2026-00','2026-13','2026-1','2026-11-01','2026-08','2027-01',null,202611] as $invalid) {
    $expectError(422,fn()=>$backdated->intencion('ACTIVAR','2026-12-07',380382,['periodo_reconocimiento'=>$invalid]));
}
$octSnapshot = $cierreDir.'/2026-10.json';
copy(__DIR__.'/../api/storage/concurso-ventas-2026/cierres/2026-10.json',$octSnapshot);
try {
    $expectError(409,fn()=>$backdated->intencion('ACTIVAR','2026-12-07',380382,['periodo_reconocimiento'=>'2026-10']));
    $check(hash_file('sha256',$octSnapshot)===hash_file('sha256',__DIR__.'/../api/storage/concurso-ventas-2026/cierres/2026-10.json'),
        'Reconocimiento retroactivo conserva cierre oficial');
} finally { unlink($octSnapshot); }
$nov = ['periodo_reconocimiento'=>'2026-11'];
$backdated->exec("UPDATE iw_gmovi SET TotLinea=9355500.0001 WHERE Tipo='F' AND NroInt=380382");
$expectError(409,fn()=>$backdated->intencion('ACTIVAR','2026-12-07',380382,$nov));
$backdated->exec("UPDATE iw_gmovi SET TotLinea=9355500.000000002 WHERE Tipo='F' AND NroInt=380382");
$activation = $backdated->intencion('ACTIVAR','2026-12-07',380382,$nov)['venta'];
$check([$activation['activado_en'],(int)$activation['activado_por'],$activation['periodo_reconocimiento']]
    === ['2026-12-07 12:00:00',9,'2026-11-01'],'Período comercial y auditoría independientes');
$after = new VentaDiferidaLecturas($backdated);
$afterSales = array_map(static fn(int $month)=>$after->vendedor($month)['totalVentas'],$months);
$check(array_map(static fn($a,$b)=>$a-$b,$afterSales,$beforeSales)===[0,9355500,0],'Dashboard 629: $9.355.500 solo en noviembre');
$check(array_map($after->global(...),$months)===$beforeGlobal,'Sin duplicación fiscal por reconocimiento');
$check(count($after->folio(11))===1 && !$after->folio(12) && !$after->folio(9)
    && count($after->folio(9,42))===1,'Detalle: una aparición comercial y una corporativa original');
$check((int)$after->concurso(11)['venta']===$afterSales[1] && (int)$after->concurso(12)['venta']===$afterSales[2]
    && $after->evento(11)===['nuevos',$newPoints,[380382]] && $after->evento(12)===['ninguno',0.0,[]],'Puntos y ventas Concurso usan noviembre');
$dbBackdated = new Database($backdated);
$cobranzaBackdated = new CobranzaService($dbBackdated,new AnalyticsService($dbBackdated,null,new VentaDiferidaAtribucion($dbBackdated)));
$report = (new ReflectionMethod(CobranzaService::class,'report'))->invoke($cobranzaBackdated,['desde'=>'2026-11-01','hasta'=>'2026-11-30'],false);
$event = array_column($report['nuevos'],null,'codigoCliente')['PROY'] ?? null;
$check($event && $event['fechaOriginal']==='2026-09-08' && $event['periodo']==='2026-11','Cobranzas conserva fecha original y usa período elegido');
$check($backdated->intencion('ACTIVAR','2026-12-08',380382,$nov)['venta']===$activation,'Reintento conserva período y auditoría');
$expectError(409,fn()=>$backdated->intencion('ACTIVAR','2026-12-08',380382,['periodo_reconocimiento'=>'2026-12']));

$beforeActionNc=ventaDiferidaEscenario();
$beforeActionNc->intencion('DIFERIR','2026-12-07');
$beforeActionNc->credito(814,'2026-11-20',1000000);
$beforeActionNc->intencion('ACTIVAR','2026-12-07',380382,$nov);
$beforeActionReads = new VentaDiferidaLecturas($beforeActionNc);
$check($beforeActionReads->vendedor(11)['totalVentas']===4000000 && $beforeActionReads->vendedor(11,42)['totalVentas']===-1000000,
    'La NC previa a la acción se atribuye a 01 aunque sea posterior al inicio del mes elegido');
printf("OK %d comprobaciones de período de reconocimiento.\n",$integracion-$basePeriodo);

$casosNc = [];
$verifyNc = static function (string $label, bool $valid) use (&$casosNc): void {
    $casosNc[$label] = $valid;
    printf("%s NC | %s\n",$valid?'PASS':'FAIL',$label);
};
$partial = ventaDiferidaEscenario();
$partial->intencion('DIFERIR','2026-09-15');
$partial->credito(801,'2026-10-20',1000000);
// La misma relación por dos vías no multiplica la NC.
$partial->exec("INSERT INTO IW_vsnpDocRefFacturaBatch VALUES ('N',801,'F',380382)");
ventaDiferidaComprasPosteriores($partial);
$partial->intencion('ACTIVAR','2026-11-20');
$pr = new VentaDiferidaLecturas($partial);
$verifyNc('A. Parcial pendiente: 01 recibe la NC y el vendedor solo el saldo',[
    $pr->global(9),$pr->global(10),$pr->global(11),$pr->vendedor(9,42)['totalVentas'],
    $pr->vendedor(10,42)['totalVentas'],$pr->vendedor(10)['totalVentas'],$pr->folio(11)[0]['monto'],
] === [8000000,0,4000000,6000000,-1000000,1000000,4000000]);
$productLines = $pr->concurso(11)['productos'][0]['documentos'];
$netProduct = array_values(array_filter($productLines,static fn($d)=>$d['codigoProducto']==='DIF-PROD'))[0]['atribuida'] ?? null;
$verifyNc('E. Parcial conserva Nuevo y el producto identificado refleja el neto',
    $pr->evento(11) === ['nuevos',$newPoints,[380382]] && (int)$netProduct === 4000000);

$cancel = ventaDiferidaEscenario();
$cancel->intencion('DIFERIR','2026-09-15');
$cancel->credito(802,'2026-10-10',5000000,'DIF-PROD','vista');
$expectError(409,fn()=>$cancel->intencion('ACTIVAR','2026-11-20'));
$cr = new VentaDiferidaLecturas($cancel);
$verifyNc('B. Total pendiente: cancelada con trazabilidad, sin reconocimiento ni evento',
    $cancel->query('SELECT estado FROM venta_reconocimiento_diferido')->fetchColumn()==='CANCELADA_NC'
    && $cancel->query('SELECT COUNT(*) FROM venta_diferida_liquidacion_nc WHERE saldo=0 AND decidido_por>0')->fetchColumn()==1
    && $cr->vendedor(10,42)['totalVentas']===-5000000 && $cr->vendedor(11)['totalVentas']===0
    && $cr->evento(11)===['ninguno',0.0,[]]);

$post = ventaDiferidaEscenario();
$post->intencion('DIFERIR','2026-09-15');
ventaDiferidaComprasPosteriores($post);
$post->intencion('ACTIVAR','2026-11-20');
$post->credito(803,'2026-12-10',1000000,'DIF-PROD','dte');
$post->exec("UPDATE iw_gsaen SET DTE_SiiTDoc=0,SubTipoDocto='T' WHERE Tipo='F' AND NroInt=380382");
$postReads = new VentaDiferidaLecturas($post);
$afterPartial = [
    $postReads->vendedor(11)['totalVentas'],$postReads->vendedor(12)['totalVentas'],
    $postReads->global(11),$postReads->global(12),(int)$postReads->concurso(12)['productos'][0]['ventaMes'],
];
$verifyNc('C. Parcial posterior: descuenta diciembre y deja noviembre intacto',
    $afterPartial === [9000000,-1000000,4000000,-1000000,-1000000]);
$post->credito(804,'2026-12-20',4000000);
$postReads = new VentaDiferidaLecturas($post);
$verifyNc('D. Total posterior: reconoce las NC en su mes, sin recortar la activación',[
    $postReads->vendedor(11)['totalVentas'],$postReads->vendedor(12)['totalVentas'],$postReads->global(12),
] === [9000000,-5000000,-5000000]);
$verifyNc('F. Total de Nuevo: el siguiente documento pasa a ser el primer evento',
    $postReads->evento(11)===['ninguno',0.0,[]] && $postReads->evento(10)===['nuevos',$newPoints,[5]]);

$recNc = ventaDiferidaEscenario($previous);
$recNc->intencion('DIFERIR','2026-09-15');
ventaDiferidaComprasPosteriores($recNc);
$recNc->intencion('ACTIVAR','2026-11-20');
$recNc->credito(805,'2026-12-05',1000000);
$verifyNc('G. Parcial conserva Recuperado',(new VentaDiferidaLecturas($recNc))->evento(11)===['recuperados',$recoveredPoints,[380382]]);
$recNc->credito(806,'2026-12-12',4000000);
$rr = new VentaDiferidaLecturas($recNc);
$verifyNc('H. Total de Recuperado: recalcula con el historial anterior y el siguiente documento',
    $rr->evento(11)===['ninguno',0.0,[]] && $rr->evento(10)===['recuperados',$recoveredPoints,[5]]);

$split->credito(807,'2026-12-10',1000000);
$splitNc = new VentaDiferidaLecturas($split);
$verifyNc('I. Compartida P/C: descuento histórico 60/40, una sola vez',[
    $splitNc->vendedor(12)['totalVentas'],$splitNc->vendedor(12,8)['totalVentas'],$splitNc->global(12),
] === [-600000,-400000,-1000000]);

$closed = ventaDiferidaEscenario();
$closed->intencion('DIFERIR','2026-09-15');
$closed->intencion('ACTIVAR','2026-10-15');
$snapshotPath = $cierreDir.'/2026-10.json';
$snapshot = file_get_contents(__DIR__.'/../api/storage/concurso-ventas-2026/cierres/2026-10.json');
file_put_contents($snapshotPath,$snapshot);
$cdb = new Database($closed);
$closedGerencia = new GerenciaService($cdb,new AnalyticsService($cdb,null,new VentaDiferidaAtribucion($cdb)));
$closedRead = new ReflectionMethod(GerenciaService::class,'concursoResumenMes');
$october = ['anio'=>'2026','mes'=>'10'];
$oldClose = $closedRead->invoke($closedGerencia,$october);
$closed->credito(808,'2026-12-15',5000000);
$verifyNc('J. Total posterior a un cierre: resumen oficial y archivo permanecen idénticos',
    $oldClose['estadoMes']==='CERRADO' && $closedRead->invoke($closedGerencia,$october)===$oldClose
    && file_get_contents($snapshotPath)===$snapshot);
unlink($snapshotPath);

$unknown = ventaDiferidaEscenario();
$unknown->intencion('DIFERIR','2026-09-15');
$unknown->credito(809,'2026-10-20',1000000,'SIN-EVIDENCIA');
$unknown->intencion('ACTIVAR','2026-11-20');
$ur = new VentaDiferidaLecturas($unknown);
$verifyNc('Producto no identificable: neto $4M, producto mantiene $5M y ajuste separado $1M',[
    $ur->vendedor(11)['totalVentas'],(int)$ur->concurso(11)['productos'][0]['ventaMes'],
    (int)$unknown->query('SELECT sin_desglose FROM venta_diferida_liquidacion_nc')->fetchColumn(),
] === [4000000,5000000,1000000]);

$ambiguous = ventaDiferidaEscenario();
$ambiguous->intencion('DIFERIR','2026-09-15');
$ambiguous->credito(810,'2026-10-20',1000000);
$ambiguous->exec("INSERT INTO IW_vsnpDocRefFacturaBatch VALUES ('N',810,'F',3)");
$expectError(409,fn()=>$ambiguous->intencion('ACTIVAR','2026-11-20'));
$verifyNc('Vínculo múltiple: conflicto y conservación del estado pendiente',
    $ambiguous->query('SELECT estado FROM venta_reconocimiento_diferido')->fetchColumn()==='PENDIENTE');

$sameDay = ventaDiferidaEscenario();
$sameDay->intencion('DIFERIR','2026-09-15');
$sameDay->credito(811,'2026-11-20',1000000);
$sameDay->exec("UPDATE iw_gsaen SET FechaGenDTE=NULL WHERE Tipo='N' AND NroInt=811");
$expectError(409,fn()=>$sameDay->intencion('ACTIVAR','2026-11-20'));
$sameDay->exec("UPDATE iw_gsaen SET FecHoraCreacion='2026-11-20 09:15:00' WHERE Tipo='N' AND NroInt=811");
$sameDay->intencion('ACTIVAR','2026-11-20');
$sr = new VentaDiferidaLecturas($sameDay);
$verifyNc('Mismo día: la hora permite conciliar; sin hora se devuelve conflicto',
    $sr->vendedor(11)['totalVentas']===4000000 && $sr->vendedor(11,42)['totalVentas']===-1000000);

$nextDeferred = ventaDiferidaEscenario();
$nextDeferred->intencion('DIFERIR','2026-09-15');
$nextDeferred->factura(812,'2026-10-10','629','PROY',1000000);
$nextDeferred->intencion('DIFERIR','2026-10-10',812);
$nextDeferred->intencion('ACTIVAR','2026-11-20');
$nextDeferred->intencion('ACTIVAR','2026-11-21',812);
$nextDeferred->credito(813,'2026-12-10',5000000);
$verifyNc('La siguiente factura diferida también puede heredar el evento Nuevo',
    (new VentaDiferidaLecturas($nextDeferred))->evento(11)===['nuevos',$newPoints,[812]]);

$ncFailures = count(array_filter($casosNc,static fn(bool $passed): bool => !$passed));
printf("%d casos NC, %d PASS, %d FAIL.\n",count($casosNc),count($casosNc)-$ncFailures,$ncFailures);

$checksJefatura = $integracion;
$baseFisica = (new AnalyticsService($dbBackdated,null,new VentaDiferidaAtribucion($dbBackdated)))->ventasGlobalesSoftlandPorCodigo(['2026-09-01','2026-10-01']);
$check(round($baseFisica['porCodigo'][629]['venta'],2)===11355500.0 && $baseFisica['porCodigo'][1]['venta']===1000000.0,
    'Empresa consulta septiembre físico incluso con Venta Diferida activa');

foreach ([false,true] as $conCompartida) {
    $norelbys = ventaDiferidaEscenario();
    $norelbys->exec("CREATE TABLE perfil(id INT,codigo TEXT,activo INT);
        CREATE TABLE usuario_perfil(usuario_id INT,perfil_id INT,activo INT);
        CREATE TABLE jefatura_comercial_supervision(supervisor_usuario_id INT,vendedor_usuario_id INT,activo INT);
        INSERT INTO perfil VALUES (1,'ventas',1);
        INSERT INTO usuario_perfil VALUES (7,1,1),(8,1,1);
        INSERT INTO jefatura_comercial_supervision VALUES (9,7,1),(9,8,1);
        UPDATE usuario SET nombre='Norelbys Oliveros' WHERE id=7;
        INSERT INTO usuario VALUES (8,'700','Vendedor compartido','PRODUCTOS_QUIMICOS','otro@example.test',1);
        INSERT INTO usuario_vendedor VALUES (7,'630','C'),(8,'700','C');
        UPDATE iw_gsaen SET Fecha='2026-09-08' WHERE NroInt=380382 AND Tipo='F';
        UPDATE iw_gmovi SET TotLinea=9355500 WHERE NroInt=380382 AND Tipo='F'");
    if ($conCompartida) $norelbys->exec("INSERT INTO factura_compartida VALUES
        (1,380382,'2026-09-08','PROY',9355500,3742200,40,'629','700','compartido',9,2026)");
    ventaDiferidaComprasPosteriores($norelbys);
    $norelbys->factura(630,'2026-11-12','630','BASE',200000);

    $servicioJefatura = static function () use ($norelbys): JefaturaComercialService {
        $db = new Database($norelbys);
        $analytics = new AnalyticsService($db,null,new VentaDiferidaAtribucion($db));
        return new JefaturaComercialService(new JefaturaComercialScopeService($db),$analytics,
            new VentasService($db,$analytics),new GerenciaService($db,$analytics),new CobranzaService($db,$analytics),new NotasVentaService($db));
    };
    $actorJefatura = ['sub'=>9,'perfiles'=>[['codigo'=>'jefe_comercial']],'menus'=>[['codigo'=>'jefatura_comercial']]];
    $before = $servicioJefatura();
    $periods = [9=>['desde'=>'2026-09-01','hasta'=>'2026-09-30'], 11=>['desde'=>'2026-11-01','hasta'=>'2026-11-30']];
    $beforeDeferral = array_map(static fn(array $rango): array => $before->route($actorJefatura,'GET','/dashboard',$rango)['empresa'],$periods);
    $norelbys->intencion('DIFERIR','2026-12-07');
    $norelbys->intencion('ACTIVAR','2026-12-07',380382,['periodo_reconocimiento'=>'2026-11']);
    $jefatura = $servicioJefatura();
    $individualDb = new Database($norelbys);
    $individualAnalytics = new AnalyticsService($individualDb,null,new VentaDiferidaAtribucion($individualDb));
    $individualRows = new ReflectionMethod(AnalyticsService::class,'filasAtribuidasDashboard');
    foreach ([9=>[12355500.0,11355500.0,2000000.0,1000000.0,91.91],
               11=>[4200000.0,4200000.0,13455500.0,0.0,100.0]] as $mes=>$expected) {
        $dashboard = $jefatura->route($actorJefatura,'GET','/dashboard',$periods[$mes]);
        $e = $dashboard['empresa'];
        $check([$e['ventaEmpresa'],$e['ventaFisicaEquipo'],$e['ventaEquipoAtribuida'],$e['ventaFisicaFueraEquipo'],$e['coberturaFisicaEquipo']]===$expected,
            "Folio 380382 mes $mes: el Dashboard separa fecha física y reconocimiento");
        $check($e['conciliacionFisicaMensual']===$beforeDeferral[$mes]['conciliacionFisicaMensual']
            && $e['codigosFueraEquipo']===$beforeDeferral[$mes]['codigosFueraEquipo']
            && $e['ventaEquipoAtribuida']-$beforeDeferral[$mes]['ventaEquipoAtribuida']===($mes===9 ? -9355500.0 : 9355500.0),
            "Folio 380382 mes $mes: diferir y activar cambia solo la atribución");
        $ventas = array_column($dashboard['vendedores'],'venta','id');
        $nativa = new VentaDiferidaLecturas($norelbys);
        $check($ventas[7]===(float)$nativa->vendedor($mes,7)['totalVentas']
            && $ventas[8]===(float)$nativa->vendedor($mes,8)['totalVentas'],
            "Ambos vendedores usan el KPI nativo en mes $mes con sus códigos y compartidas");
        foreach ([7=>['629','630'],8=>['700']] as $id=>$codes) {
            $before = $individualRows->invoke($individualAnalytics,$id,$codes,$mes,2026);
            $after = array_column($dashboard['vendedores'],null,'id')[$id];
            foreach (['ventaBaseAtribuida','ventaCompartidaRecibida','ventaCompartidaEntregada'] as $field) {
                $check(abs($after[$field]-array_sum(array_column($before,$field)))<=0.01,
                    "Folio diferido: equivalencia de $field para vendedor $id en mes $mes");
            }
        }
        if ($mes === 11) $check([$ventas[7],$ventas[8]]===($conCompartida ? [9713300.0,3742200.0] : [13455500.0,0.0]),
            'La compartida mueve solo el KPI atribuido y C conserva su factor de participación');
        if ($conCompartida) printf("Fixture folio 380382, mes %02d | Empresa %.2f | Físico equipo %.2f | Físico fuera %.2f | Atribuida %.2f | Cobertura %.2f%%\n",
            $mes,$e['ventaEmpresa'],$e['ventaFisicaEquipo'],$e['ventaFisicaFueraEquipo'],$e['ventaEquipoAtribuida'],$e['coberturaFisicaEquipo']);
    }
}
printf("OK %d comprobaciones de Jefatura y equivalencia con Dashboard de Ventas.\n", $integracion - $checksJefatura);

$enrollmentChecks = $integracion;
$octReal = __DIR__.'/../api/storage/concurso-ventas-2026/cierres/2026-10.json';
$octHash = hash_file('sha256',$octReal);
$baseFile = __DIR__.'/../api/storage/concurso-ventas-2026/base-oficial.json';
$baseHash = hash_file('sha256',$baseFile);
$baseStore = new ConcursoBaseOficialStore();
$historicalBase = $baseStore->load();
$extended = $baseStore->paraMes($historicalBase,11);
$check($baseStore->paraMes($historicalBase,10)===$historicalBase && $extended['version']===$historicalBase['version']
    && array_slice($extended['vendedores'],0,count($historicalBase['vendedores']))===$historicalBase['vendedores'],
    'Alta por mes conserva todas las bases históricas y la versión');
$check(in_array(40,array_column($historicalBase['vendedores'],'usuarioId'),true),'Mario continúa en la base histórica');

$contestData = $backdated;
$contestData->exec("INSERT INTO usuario VALUES (60,'654','MARIANA BAUTE H','PRODUCTOS_QUIMICOS','mariana@example.test',1),
    (61,'653','KATERINE RODRIGUEZ','PRODUCTOS_QUIMICOS','katerine@example.test',1),
    (40,'650','MARIO ALVAREZ','PRODUCTOS_QUIMICOS','mario@example.test',0);
    INSERT INTO usuario_vendedor VALUES (60,'654','P'),(61,'653','P'),(40,'650','P');
    INSERT INTO vendedor_meta (usuario_id,fecha,tipo_periodo,meta,activo) VALUES
    (60,'2026-01-01','anual',10000000,1),(61,'2026-01-01','anual',10000000,1);
    INSERT INTO cwtauxi VALUES ('MN','Nuevo M',''),('MR','Recuperado M',''),('KN','Nuevo K',''),('KR','Recuperado K','');
    INSERT INTO cwtauxven VALUES ('MN','654'),('MR','654'),('KN','653'),('KR','653')");
foreach ([[60,'654','MN','MR'],[61,'653','KN','KR']] as [$id,$code,$new,$recovered]) {
    $contestData->factura($id*10,'2025-01-05',$code,$recovered,1000000);
    $contestData->factura($id*10+1,'2026-11-05',$code,$new,18000000);
    $contestData->factura($id*10+2,'2026-11-06',$code,$recovered,10000000);
}
// Completar el universo de 39 usando los IDs de la base, sin colisiones de códigos en la fixture.
$insertUser = $contestData->prepare('INSERT INTO usuario VALUES (?,?,?,?,?,1)');
$insertRelation = $contestData->prepare("INSERT INTO usuario_vendedor VALUES (?,?,'P')");
foreach ($historicalBase['vendedores'] as $historical) {
    $id = $historical['usuarioId'];
    if (in_array($id,[7,40,42],true)) continue;
    $code = $id===49 ? $historical['codigoPrincipal'] : 'H'.$id;
    $insertUser->execute([$id,$historical['codigoPrincipal'],$historical['vendedorNombre'],'PRODUCTOS_QUIMICOS',null]);
    $insertRelation->execute([$id,$code]);
}
$contestData->factura(9149,'2026-11-16','8479','BASE',2000000);
$contestData->exec("INSERT INTO usuario_vendedor VALUES (49,'700','C');
    INSERT INTO factura_compartida VALUES (9149,601,'2026-11-05','MN',18000000,7200000,40,'654','700','compartido',11,2026)");
$contestDb = new Database($contestData);
$contestAnalytics = new AnalyticsService($contestDb,null,new VentaDiferidaAtribucion($contestDb));
$gerencia = new GerenciaService($contestDb,$contestAnalytics);
$summary = new ReflectionMethod(GerenciaService::class,'concursoResumenMes');
$period = static fn(int $month): array => ['anio'=>2026,'mes'=>$month];
$sinVendedorFuturo = $summary->invoke($gerencia,$period(11));
$futureId = 999;
$contestData->exec("INSERT INTO usuario VALUES (999,'699','Vendedor futuro fixture','PRODUCTOS_QUIMICOS','futuro@example.test',1);
    INSERT INTO usuario_vendedor VALUES (999,'699','P');
    INSERT INTO vendedor_meta (usuario_id,fecha,tipo_periodo,meta,activo) VALUES (999,'2026-01-01','anual',10000000,1);
    INSERT INTO cwtauxi VALUES ('FUT','Cliente futuro','');
    INSERT INTO cwtauxven VALUES ('FUT','699')");
foreach ([10,11,12] as $month) $contestData->factura(9000+$month,sprintf('2026-%02d-15',$month),'699','FUT',99000000);
$gerencia = new GerenciaService($contestDb,$contestAnalytics);
$opening = static fn(int $month) => array_column($summary->invoke($gerencia,$period($month))['items'],null,'usuarioId');
$octRows = $opening(10);
$decRows = $opening(12);
$check(!array_intersect([60,61],array_keys($octRows)) && count(array_intersect([60,61],array_keys($decRows)))===2,
    'Octubre dinámico excluye altas y diciembre las incluye');
$novRows = $opening(11);
$check(isset($octRows[7],$novRows[7],$decRows[7]),'Histórico activo participa en octubre, noviembre y diciembre');
$check(!isset($octRows[$futureId]) && !isset($novRows[$futureId]) && !isset($decRows[$futureId]),
    'Vendedor futuro activo queda fuera de los tres meses');
$check($summary->invoke($gerencia,$period(11))===$sinVendedorFuturo
    && count(array_filter($novRows,static fn(array $r): bool => $r['productosPuntos']===null))===0,
    'Vendedor futuro no cambia resultados ni deja Productos sin base');
$relojDiciembre = new ConcursoHistorialRankingService(static fn(int $mes): ?array => null,
    static fn() => new DateTimeImmutable('2026-12-20'));
$actorPuntaje = ['sub'=>7];
$contestData->cargasConcurso = [];
$puntajeNoviembre = $gerencia->concursoPuntajeUsuario($actorPuntaje, $period(11));
$historialSinReuso = $relojDiciembre->historial(7, static fn(int $mes): array =>
    $gerencia->concursoPuntajeUsuario($actorPuntaje, $period($mes)) ?? []);
$lecturasSinReuso = array_count_values($contestData->cargasConcurso)['clientes global'];
$contestData->cargasConcurso = [];
$puntajeDashboard = (new ConcursoVentasService($contestDb,$contestAnalytics,$gerencia,$relojDiciembre))
    ->puntaje($actorPuntaje, $period(11) + ['historial'=>'1']);
$lecturasConReuso = array_count_values($contestData->cargasConcurso)['clientes global'];
$check(array_intersect_key($puntajeDashboard,$puntajeNoviembre) === $puntajeNoviembre
    && $puntajeDashboard['historialConcurso'] === $historialSinReuso
    && $lecturasSinReuso === 5 && $lecturasConReuso === 3, 'Concurso omite recálculos de meses abiertos repetidos entre puntaje e historial');
printf("Concurso fixture SQLite: %d → %d cargas mensuales de clientes para puntaje e historial.\n",
    $lecturasSinReuso, $lecturasConReuso);
$expectError(404,fn()=>$gerencia->concursoProductosUsuario(['sub'=>$futureId],$period(11)+['categoria'=>'QUIMICOS','detalle'=>'venta']));
$expectError(404,fn()=>$gerencia->concursoClientesUsuario(['sub'=>$futureId],$period(11)+['categoria'=>'nuevos']));
$fixtureStore = new ConcursoBaseOficialStore([
    $futureId=>['mes'=>12,'codigoPrincipal'=>'699','vendedorNombre'=>'Vendedor futuro fixture'],
]);
foreach ([10,11,12] as $month) {
    $baseFixture = $fixtureStore->paraMes($historicalBase,$month);
    $rowsFixture = array_column($summary->invoke($gerencia,$period($month),null,$baseFixture)['items'],null,'usuarioId');
    $check(isset($rowsFixture[$futureId])===($month===12),"Alta temporal del vendedor futuro en el mes $month");
    if ($month===12) $check($rowsFixture[$futureId]['productos'][0]['promedioBase']===0.0
        && $rowsFixture[$futureId]['productosPuntos']>0,'Alta temporal puntúa con base cero desde diciembre');
}
$check(!isset($novRows[40]) && is_numeric($summary->invoke($gerencia,$period(11))['puntosParciales']),'Mario inactivo fuera y noviembre completo');
$check(count(array_filter($contestAnalytics->ventasMes(['sub'=>7],$period(11))['ventas'],static fn(array $r): bool =>
    (int)$r['Folio']===380382 && (int)$r['monto']===9355500))===1,'Norelbys conserva el folio y el importe reconocido en noviembre');
foreach ([60,61] as $id) {
    $row = $novRows[$id];
    $products = array_column($row['productos'],null,'categoria');
    foreach (ConcursoBaseOficialStore::CATEGORIAS as $category) {
        $p = $products[$category];
        $check($p['promedioBase']===0.0 && $p['superacion']===$p['ventaMes']
            && $p['puntos']===ConcursoReglasMeta::productPoints($p['ventaMes']),"Alta $id: puntaje normal de $category");
    }
    $check($row['productosEstadoBase']==='DISPONIBLE' && is_int($row['productosPuntos']) && $row['totalMes']>$novRows[7]['totalMes']
        && min($row['puntosMeta'],$row['puntosNuevos'],$row['puntosRecuperados'],$row['productosPuntos'])>0,
        "Alta $id: puntuación en las cuatro dimensiones");
    $query = ['categoria'=>'QUIMICOS','detalle'=>'base'];
    $detail = $gerencia->concursoProductosUsuario(['sub'=>$id],$period(11)+$query);
    $check($detail['promedioBase']===0.0 && array_column($detail['meses'],'venta')===[0.0,0.0,0.0],
        "Alta $id: detalle de base completo en noviembre");
    $expectError(404,fn()=>$gerencia->concursoProductosUsuario(['sub'=>$id],$period(10)+$query));
}
$broken = $historicalBase;
$historicIndex = array_search(7,array_column($broken['vendedores'],'usuarioId'),true);
unset($broken['vendedores'][$historicIndex]['categorias']['QUIMICOS']);
$check($summary->invoke($gerencia,$period(11),null,$baseStore->paraMes($broken,11))['puntosParciales']===null,
    'Alta formal no encubre una base histórica incompleta');
$validateBase = new ReflectionMethod(ConcursoBaseOficialStore::class,'validate');
$broken = $historicalBase;
unset($broken['vendedores'][$historicIndex]['categorias']['QUIMICOS']['meses']['2026-06']);
$expectError(409,fn()=>$validateBase->invoke($baseStore,$broken));
$broken = $historicalBase;
$broken['vendedores'][$historicIndex]['categorias']['QUIMICOS']['promedioBase'] = 'inválido';
$expectError(409,fn()=>$validateBase->invoke($baseStore,$broken));

copy($octReal,$cierreDir.'/2026-10.json');
$relations = (new ReflectionMethod(GerenciaService::class,'concursoRelaciones'))->invoke($gerencia,$extended['vendedores']);
$basesById = array_column($extended['vendedores'],null,'usuarioId');
$freeze = new ReflectionMethod(GerenciaService::class,'concursoCongelarVendedor');
$contestData->cargasConcurso = [];
$legacy = $summary->invoke($gerencia,$period(11),null,$extended,$relations);
$legacyRows = [];
foreach ($legacy['items'] as $row) $legacyRows[] = $freeze->invoke($gerencia,$row,$basesById[$row['usuarioId']],11,$relations);
$legacyCalls = array_count_values($contestData->cargasConcurso);
$check(count($legacyRows)===39 && $legacyCalls===['clientes global'=>40,'productos resumen'=>1,'productos detalle'=>156],
    'El flujo individual mide 156 cargas de detalle y 40 de clientes con el alcance de calificación global');
$contestData->cargasConcurso = [];
$start = hrtime(true);
$closure = (new ReflectionMethod(GerenciaService::class,'concursoCerrar'))->invoke($gerencia,['sub'=>7],$period(11));
$elapsed = (hrtime(true)-$start)/1e9;
$batchCalls = array_count_values($contestData->cargasConcurso);
$check($batchCalls===['clientes global'=>1,'productos detalle'=>1], 'Cierre oficial: una carga de clientes y una de productos');
$closed = (new ConcursoCierreStore())->load(11);
$check($closed['snapshot']['vendedores']===$legacyRows,'Snapshot idéntico vendedor a vendedor, incluidas ventas, puntos, productos y clientes');
$closedRows = array_column($closed['snapshot']['vendedores'],null,'usuarioId');
$check($closure['estadoMes']==='CERRADO' && $closed['baseOficial']['incorporacionesVersion']===1
    && $closedRows[60]['baseInicialCero'] && $closedRows[61]['baseInicialCero'] && !isset($closedRows[$futureId]),
    'Cierre temporal válido registra ambas altas y excluye al vendedor futuro');
$detail = $gerencia->concursoProductosUsuario(['sub'=>60],$period(11)+['categoria'=>'QUIMICOS','detalle'=>'base','periodoBase'=>'2026-06']);
$check($detail['baseInicialCero'] && $detail['coincide'] && $detail['documentos']===[] && $detail['total']===0.0,
    'Detalle de alta congelado sin regenerar junio');
$rank = (new ConcursoHistorialRankingService())->ranking($period(11));
$legacySnapshot = $closed;
$legacySnapshot['snapshot']['vendedores'] = $legacyRows;
$check($rank===(new ConcursoHistorialRankingService(static fn(int $month): array => $legacySnapshot))->ranking($period(11)),
    'Ranking oficial idéntico con el detalle individual y en lote');
$check(!in_array('Vendedor futuro fixture',array_column(array_merge(...array_column($rank['tramos'],'vendedores')),'vendedor'),true),
    'Ranking oficial excluye al vendedor futuro con ventas');
$tier = array_column($rank['tramos'],null,'tramo')[$novRows[7]['tipo']]['vendedores'];
$names = array_column($tier,'vendedor');
$historicPosition = array_search($novRows[7]['vendedor'],$names,true);
$check(is_int($historicPosition) && $historicPosition>=2 && array_diff([$novRows[60]['vendedor'],$novRows[61]['vendedor']],array_slice($names,0,$historicPosition))===[],
    'Ranking oficial permite adelantar al vendedor histórico');
$check(hash_file('sha256',$octReal)===$octHash && hash_file('sha256',$cierreDir.'/2026-10.json')===$octHash
    && hash_file('sha256',$baseFile)===$baseHash,'Octubre y Base Oficial quedan byte a byte intactos');
printf("OK %d comprobaciones de incorporaciones al Concurso 2026.\n",$integracion-$enrollmentChecks);
printf("Cierre fixture: %d vendedores, %.0f puntos, %.3f s. Cargas antes %s; después %s.\n", count($legacyRows),
    $legacy['puntosParciales'],$elapsed,json_encode($legacyCalls),json_encode($batchCalls));
exit($failures === 0 && $ncFailures===0 ? 0 : 1);
