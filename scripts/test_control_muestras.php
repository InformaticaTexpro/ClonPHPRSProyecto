<?php
declare(strict_types=1);

foreach (['Security', 'VentasPropiasAccess', 'SharedServiceHelpers', 'AnalyticsService', 'VentasService', 'GerenciaService'] as $class) {
    require_once __DIR__."/../api/src/$class.php";
}

final class Database
{
    public bool $menuGerenciaRegistrado = false;
    public bool $compartidaSinDocumento = false;
    public function __construct(private PDO $pdo) {}
    public function softland(): PDO { return $this->pdo; }
    public function fetchOne(string $sql, array $params = []): ?array
    {
        if ($sql === 'SELECT id FROM menu WHERE codigo = ? AND activo = 1' && $params === ['gerencia_control_muestras']) {
            return $this->menuGerenciaRegistrado ? ['id'=>123] : null;
        }
        throw new LogicException("Consulta local inesperada $sql");
    }
    public function fetchAll(string $sql, array $params = []): array
    {
        $relations = [
            ['usuarioId'=>1,'codigoPrincipal'=>'10','vendedor'=>'Ana','area'=>'Ventas','codigoAsociado'=>'10','tipo'=>'P'],
            ['usuarioId'=>1,'codigoPrincipal'=>'10','vendedor'=>'Ana','area'=>'Ventas','codigoAsociado'=>'11','tipo'=>'C'],
            ['usuarioId'=>2,'codigoPrincipal'=>'20','vendedor'=>'Luis','area'=>'Ventas','codigoAsociado'=>'20','tipo'=>'P'],
        ];
        if (str_contains($sql, 'INNER JOIN usuario_vendedor')) return $relations;
        if (str_contains($sql, 'FROM usuario_vendedor WHERE usuario_id')) {
            return array_values(array_map(static fn(array $row): array => ['usuario_id'=>$row['usuarioId'],'cod_vendedor'=>$row['codigoAsociado'],'tipo'=>$row['tipo']],
                array_filter($relations, static fn(array $row): bool => in_array($row['usuarioId'],array_map('intval',$params),true))));
        }
        if (str_contains($sql,'FROM factura_compartida')) {
            $share = ['id'=>1,'folio'=>203,'fecha'=>'2026-09-04','cliente'=>'Recuperado','porcentaje'=>20,
                'monto_neto'=>300,'monto_asignado'=>60,'codVendedorOrigen'=>'10','codVendedorDestino'=>'20'];
            if (!in_array('2026-09-01',$params,true) && !in_array(9,$params,true) && str_contains($sql,'fc.')) return [];
            return $this->compartidaSinDocumento ? [$share, array_replace($share, ['id'=>2,'folio'=>999,'monto_asignado'=>15])] : [$share];
        }
        throw new LogicException("Consulta local inesperada $sql");
    }
}

final class MuestrasStatement extends PDOStatement
{
    private array $sets = [];
    private int $index = 0;
    private int $cursor = 0;
    public function __construct(private Closure $run) {}
    public function execute(?array $params = null): bool { $this->sets = ($this->run)($params ?? []); return true; }
    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array { return $this->sets[$this->index]; }
    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
    {
        return $this->sets[$this->index][$this->cursor++] ?? false;
    }
    public function nextRowset(): bool { return ++$this->index < count($this->sets); }
    public function closeCursor(): bool { return true; }
}

final class MuestrasSoftlandFixture extends PDO
{
    // Fecha, código vendedor, tipo, folio, producto, categoría, cantidad, importe y precio PRODIN.
    private const DOCUMENTOS = [
        ['2022-01-02','10','NV','1','PQ1','QUIMICOS',1,10,30],
        ['2026-08-14','10','NV','2','PQ1','QUIMICOS',1,10,30],
        ['2026-08-31','10','NV','3','PQ1','QUIMICOS',2,20,30],
        ['2026-09-01','10','NV','4','PQ1','QUIMICOS',10,100,30],
        ['2026-08-31','10','F','8','PQ1','QUIMICOS',10,100,30],
        ['2026-09-01','10','F','5','PQ1','QUIMICOS',3,30,30],
        ['2026-09-20','10','N','5','PQ1','QUIMICOS',-1,-10,30],
        ['2026-09-20','11','D','6','AE1','AEROSOLES',2,40,50],
        ['2026-09-20','20','F','7','GS1','ACCESORIOS',50,500,60],
        ['2025-10-05','90','NV','100','PQ1','QUIMICOS',1,8,30],
        ['2025-10-05','90','NV','100','PQ1','QUIMICOS',0.5,4,30],
        ['2025-10-05','90','NV','100','PQ2','QUIMICOS',0.5,8,30],
        ['2025-10-05','90','NV','100','AE1','AEROSOLES',1,10,20],
        ['2025-10-20','91','NV','101','GS1','ACCESORIOS',1,15,60],
        ['2025-11-01','90','NV','102','GS1','ACCESORIOS',1,100,60],
    ];
    public array $consultas = [];
    public array $consultasComerciales = [];
    public bool $ventasConFracciones = false;
    public array $documentosExtra = [];
    public function __construct() {}

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        if (str_contains($query,'[PRODIN].[softland]') && !str_contains($query,'MuestrasFuente')) {
            return new MuestrasStatement(fn(array $params)=>[$this->comercial($query,$params)]);
        }
        if (!str_starts_with($query, 'WITH ') || preg_match('/\b(INSERT|UPDATE|DELETE|MERGE)\b/i', $query)) {
            throw new LogicException('Softland debe ser de solo lectura.');
        }
        return new MuestrasStatement(function (array $params) use ($query): array {
            $this->consultas[] = [$query, $params];
            preg_match('/FROM \(VALUES (.+)\) V/', $query, $values);
            $count = substr_count($values[1], '(?,?)');
            $owners = [];
            for ($i=0; $i<$count; $i++) $owners[$params[$i*2]] = $params[$i*2+1];
            $offset = $count*2;
            $nv = $iw = null;
            if (str_contains($query, '[NW_NVENTA]')) {
                $nv = [$params[$offset],$params[$offset+1]];
                $offset += 2;
            }
            if (str_contains($query, '[iw_gsaen]')) {
                $iw = [$params[$offset], str_contains($query, 'G.Fecha < ?') ? $params[$offset+1] : '9999-12-31'];
            }
            if (!str_contains($query, '[PRODIN].[softland].[iw_tprod]') || !str_contains($query, '* CONVERT(decimal(18,6), COALESCE(PP.PrecioVentaProdin,0))')) {
                throw new LogicException('La consulta debe reutilizar el precio PRODIN y la cantidad del documento.');
            }
            $documents = [...self::DOCUMENTOS, ...$this->documentosExtra];
            if (str_contains($query, 'GROUP BY MONTH(fecha)')) {
                $today = new DateTimeImmutable('today', new DateTimeZone('America/Santiago'));
                $start = $today->format('Y-01-01');
                $tomorrow = $today->modify('+1 day')->format('Y-m-d');
                $type = static fn(string $day): string => $day < '2026-09-01' ? 'NV' : 'F';
                array_push($documents,
                    [$start,'90',$type($start),'a','PQ1','QUIMICOS',2,14,30],
                    [$start,'91',$type($start),'b','AE1','AEROSOLES',3,38,20],
                    [$tomorrow,'90',$type($tomorrow),'c','PQ1','QUIMICOS',99,990,30]);
            }
            $universe = array_values(array_filter($documents, static function (array $row) use ($nv, $iw): bool {
                $range = $row[2] === 'NV' ? $nv : $iw;
                return $range && $row[0] >= $range[0] && $row[0] < $range[1];
            }));
            $own = array_values(array_filter($universe, static fn(array $row): bool => isset($owners[$row[1]])));
            $metrics = static function (array $rows): array {
                $folios = [];
                $monto = $precio = $cantidad = 0;
                foreach ($rows as $row) {
                    $folios[$row[2].'|'.$row[3]] = true;
                    $monto += $row[7];
                    $precio += $row[6]*$row[8];
                    $cantidad += $row[6];
                }
                return ['folios'=>count($folios),'valorMuestras'=>$monto,'ventaPotencial'=>$precio,'cantidad'=>$cantidad];
            };
            if (str_contains($query, 'FROM Importes ORDER BY fecha')) {
                return [array_map(static fn(array $d): array => ['tipo'=>$d[2],'folio'=>$d[3],'fecha'=>$d[0],
                    'producto'=>$d[4],'cantidad'=>$d[6],'linea'=>$d[5],'ordenLinea'=>1,
                    'total'=>$d[7],'valorMuestras'=>$d[7],'ventaPotencial'=>$d[6]*$d[8],'diferencia'=>$d[6]*$d[8]-$d[7]], $own)];
            }
            if (str_contains($query, 'AS grupo')) {
                $sets = [['grupo'=>7] + $metrics($own)];
                $vendors = [];
                foreach ($own as $row) $vendors[$owners[$row[1]]][] = $row;
                foreach ($vendors as $id=>$vendorRows) {
                    $sets[] = ['grupo'=>6,'usuarioId'=>$id] + $metrics($vendorRows);
                    $categories = [];
                    foreach ($vendorRows as $row) $categories[$row[5]][] = $row;
                    foreach ($categories as $label=>$categoryRows) {
                        $sets[] = ['grupo'=>4,'usuarioId'=>$id,'linea'=>$label] + $metrics($categoryRows);
                        if (!str_contains($query, '(usuarioId,linea,CodProd)')) continue;
                        $products = [];
                        foreach ($categoryRows as $row) $products[$row[4]][] = $row;
                        foreach ($products as $code=>$productRows) {
                            $sets[] = ['grupo'=>8,'usuarioId'=>$id,'linea'=>$label,'codigoProducto'=>$code,'producto'=>'Producto '.$code]
                                + $metrics($productRows);
                        }
                    }
                }
                return [$sets, [['folios'=>0,'monto'=>0]]];
            }
            if (str_contains($query, 'GROUP BY MONTH(fecha)')) {
                $groups = [];
                foreach ($own as $row) $groups[(int)substr($row[0], 5, 2)][] = $row;
                $monthly = [];
                foreach ($groups as $month => $rows) {
                    $m = $metrics($rows);
                    $monthly[] = ['mes'=>$month, 'montoMuestras'=>$m['valorMuestras'], 'ventaPotencial'=>$m['ventaPotencial']];
                }
                return [$monthly];
            }
            if (str_contains($query, 'GROUP BY GROUPING SETS ((enHistorico), (anio, mes, enComparativo))')) {
                [$inicioHistorico,$finHistorico,$inicioComparativo,$finComparativo] = array_slice($params, -4);
                $historicas = $grupos = [];
                foreach ($own as $row) {
                    if ($row[0] >= $inicioHistorico && $row[0] < $finHistorico) $historicas[] = $row;
                    if ($row[0] >= $inicioComparativo && $row[0] < $finComparativo) $grupos[substr($row[0],0,7)][] = $row;
                }
                $out = $historicas ? [['historico'=>1] + $metrics($historicas)] : [];
                foreach ($grupos as $periodo=>$filas) {
                    [$anio,$mes] = explode('-', $periodo);
                    $out[] = ['historico'=>0,'anio'=>(int)$anio,'mes'=>(int)$mes] + $metrics($filas);
                }
                return [$out];
            }
            if (!preg_match('/GROUP BY GROUPING SETS \(\(\)([^\r\n]*)/', $query, $sets)) {
                throw new LogicException('El dashboard debe agregar en SQL.');
            }
            $empty = ['linea'=>null,'codigoProducto'=>null];
            $out = [$empty + $metrics($own)];
            foreach (['linea'=>5,'CodProd'=>4] as $group=>$col) {
                if (!str_contains($sets[1], "($group)")) continue;
                $groups = [];
                foreach ($own as $row) $groups[$row[$col]][] = $row;
                foreach ($groups as $key=>$rows) {
                    $row = $empty;
                    if ($group === 'CodProd') {
                        $row['codigoProducto'] = $key;
                        $row['nombreProducto'] = ['PZ-A'=>'Alfa','PA-Z'=>'Zeta'][$key] ?? $key;
                        $row['primeraLinea'] = $row['ultimaLinea'] = $rows[0][5];
                    } else {
                        $row[$group] = $key;
                    }
                    $out[] = $row + $metrics($rows);
                }
            }
            usort($out, static fn(array $a,array $b): int => $b['valorMuestras'] <=> $a['valorMuestras']);
            return [$out];
        });
    }

    private function comercial(string $sql, array $params): array
    {
        $this->consultasComerciales[] = [$sql,$params];
        $compras = [
            ['2026-09-01','10','A','F',200,'P1',3,30],
            ['2026-09-02','10','A2','F',201,'P1',4,120],
            ['2026-09-03','11','A','F',202,'P2',10,100],
            ['2026-09-04','10','B','F',203,'P2',10,300],
            ['2026-09-06','10','A','N',204,'P1',-1,-30],
            ['2026-09-07','10','Z','F',205,'P1',1,40],
            ['2026-09-07','10','Z','N',206,'P1',-1,-40],
            ['2026-09-12','10','A','F',207,'P1',100,900],
        ];
        if ($this->ventasConFracciones) {
            $compras[2][7] = 101;
            $compras[] = ['2026-09-08','11','Y','F',208,'P2',1,1];
        }
        if (str_contains($sql,'MIN(CONVERT(varchar(10), h.Fecha, 23)) AS primera')) {
            $clientes = [['clienteCodigo'=>'A','primera'=>'2026-09-01','ultimaPrevia'=>null,'cliente'=>'Empresa A'],
                ['clienteCodigo'=>'A2','primera'=>'2026-09-02','ultimaPrevia'=>null,'cliente'=>'Empresa A'],
                ['clienteCodigo'=>'B','primera'=>'2025-01-01','ultimaPrevia'=>'2025-04-01','cliente'=>'Recuperado'],
                ['clienteCodigo'=>'Z','primera'=>'2026-09-07','ultimaPrevia'=>null,'cliente'=>'Revertido']];
            if ($this->ventasConFracciones) $clientes[] = ['clienteCodigo'=>'Y','primera'=>'2026-09-08','ultimaPrevia'=>null,'cliente'=>'Empresa Y'];
            return $clientes;
        }
        if (str_contains($sql,'PrimerasComprasRut')) {
            $firsts = ['A'=>['A','RUT:11','2026-09-01',200], 'A2'=>['A','RUT:11','2026-09-01',200],
                'B'=>['B','RUT:22','2025-01-01',111], 'Z'=>['Z','RUT:33','2026-09-07',205], 'Y'=>['Y','RUT:44','2026-09-08',208]];
            return array_map(static fn($code)=>array_combine(['CodAux','CodAuxPrimero','Identidad','FechaPrimeraRut','NroInt'],
                [$code,...$firsts[$code]]),array_values(array_intersect($params,array_keys($firsts))));
        }
        if (str_contains($sql,'LTRIM(RTRIM(a.VenCod)) AS vendedor')) {
            $asignados = array_map(fn($code)=>['clienteCodigo'=>$code,'vendedor'=>'10'],['A','A2','B','Z']);
            if ($this->ventasConFracciones) $asignados[] = ['clienteCodigo'=>'Y','vendedor'=>'11'];
            return $asignados;
        }
        if (str_contains($sql,'AS tipoDocumento')) {
            return [['codigoOrigen'=>'10','folio'=>203,'tipoDocumento'=>'F','ventaDocumento'=>300,'ventaRealDocumento'=>300]];
        }
        $fechas = array_values(array_filter($params,fn($p)=>is_string($p) && preg_match('/^\d{4}-\d{2}-\d{2}$/',$p)));
        [$desde,$fin] = $fechas ?: ['2026-09-01','2026-10-01'];
        $filas = $netos = [];
        foreach ($compras as [$fecha,$codigo,$cliente,$tipo,$folio,$producto,$cantidad,$monto]) {
            if ($fecha < $desde || $fecha >= $fin) continue;
            if (str_contains($sql,'enc.CodVendedor IN')) {
                if (in_array($codigo,array_map('strval',$params),true)) {
                    $netos[$codigo] ??= ['codigoVendedor'=>$codigo,'venta'=>0,'ventaReal'=>0];
                    $netos[$codigo]['venta'] += $monto;
                    $netos[$codigo]['ventaReal'] += $monto;
                }
                continue;
            }
            if (str_contains($sql,'WITH Candidatos') && $tipo !== 'F') continue;
            if (str_contains($sql,'AS productoCodigo') && !in_array($cliente,$params,true)) continue;
            if (!str_contains($sql,'WITH Candidatos') && !in_array($codigo,array_map('strval',$params),true)) continue;
            $filas[] = ['fecha'=>$fecha,'codigoVendedor'=>$codigo,'clienteCodigo'=>$cliente,'tipo'=>$tipo,
                'folio'=>$folio,'NroInt'=>$folio,'original'=>$monto,'productoCodigo'=>$producto,'producto'=>$producto,'cantidad'=>$cantidad];
        }
        return str_contains($sql,'enc.CodVendedor IN') ? array_values($netos) : $filas;
    }
}

$pdo = new MuestrasSoftlandFixture();
$db = new Database($pdo);
$analytics = new AnalyticsService($db);
$ventas = new VentasService($db, $analytics);
$gerencia = new GerenciaService($db, $analytics);
$service = new ControlMuestrasService($db);
$checks = 0;
$expect = static function (mixed $actual, mixed $expected, string $label) use (&$checks): void {
    if ($actual !== $expected) throw new RuntimeException($label.' '.json_encode([$actual,$expected]));
    $checks++;
};
$error = static function (int $status, callable $run) use ($expect): void {
    $actual = 0;
    try { $run(); } catch (RuntimeException $e) { $actual = $e->getCode(); }
    $expect($actual, $status, 'Estado HTTP');
};
$actor = ['sub'=>1,'area'=>'Ventas'];
$sales = static fn(string $path, array $query=[]) => $ventas->route($actor,'GET','/muestras/'.$path,$query,[]);
$periodo = ['mes'=>9,'anio'=>2026,'vendedorId'=>2,'vendedor'=>'20'];
$resumen = $sales('resumen',$periodo);
$mes = $sales('mes',$periodo);
$expect($resumen['mes']['valorMuestras'],60.0,'Actor autenticado y fuente posterior al corte, con signos originales');
$expect($resumen['mes']['folios'],3,'Tipo+folio distingue factura y nota de crédito con igual número');
$expect($resumen['mes']['ventaPotencial'],160.0,'Precio PRODIN por cantidad con signo');
$expect(array_sum(array_column($mes['categorias'],'monto')),60.0,'Categorías concilian el mes');
$expect(array_column($mes['categorias'],'linea'),['AEROSOLES','QUIMICOS'],'Categorías del vendedor autenticado, en orden descendente');
$expect(array_column($mes['categorias'],'monto'),[40.0,20.0],'Monto por categoría conserva signos');
$expect(array_column($mes['categorias'],'ventaPotencial'),[100.0,60.0],'Valor PRODIN por categoría');
$expect(array_column($mes['categorias'],'diferencia'),[60.0,40.0],'Diferencia por categoría');
$expect(array_column($mes['categorias'],'participacion'),[40/60*100,20/60*100],'Participación respecto del total mensual');
$expect(array_sum(array_column($mes['categorias'],'ventaPotencial')),$mes['resumen']['ventaPotencial'],'PRODIN mensual concilia');
$expect($mes['resumen'],$resumen['mes'],'Resumen de modal y tarjeta idénticos');
$historico = $sales('historico');
$expect($historico['filtros'],['desde'=>'2022-01-01','hasta'=>(new DateTimeImmutable('today',new DateTimeZone('America/Santiago')))->format('Y-m-d')],'Rango histórico predeterminado');
$expect($historico['resumen']['valorMuestras'],100.0,'Histórico conserva ambos orígenes y llega hasta hoy');
$expect($resumen['historico']['valorMuestras'],100.0,'Tarjeta histórica conserva acumulado desde 2022');
$rangos = ['desde'=>'2026-08-31','hasta'=>'2026-09-10'];
$parcial = $sales('historico',$rangos + ['vendedorId'=>2,'vendedor'=>'20']);
$expect($parcial['filtros'],$rangos,'Rango histórico personalizable');
$expect($parcial['resumen']['valorMuestras'],50.0,'Los extremos parciales excluyen documentos fuera de fecha');
$expect(array_column($parcial['categorias'],'linea'),['QUIMICOS'],'Histórico devuelve solo categorías con movimientos propios');
$expect(array_sum(array_column($parcial['categorias'],'monto')),50.0,'Monto de categorías del rango concilia');
$expect(array_sum(array_column($parcial['categorias'],'ventaPotencial')),150.0,'Equivalente de categorías del rango concilia');
$expect([$parcial['categorias'][0]['diferencia'],$parcial['categorias'][0]['participacion']],[100.0,100.0],'Diferencia y participación históricas');
$expect(array_keys($parcial), ['ok','filtros','resumen','categorias'], 'Histórico sin detalle por producto ni evolución');
$error(400,fn()=>$sales('historico',['desde'=>'2026-09-11','hasta'=>'2026-09-10']));
$error(400,fn()=>$sales('historico',['desde'=>'2026-02-30']));
$legacy = $service->vendedorGerencia(['10','11'],'2026-09-01','2026-10-01');
$expect($legacy['mes'],['monto'=>60.0,'folios'=>3],'Ventas por vendedor conserva la respuesta mensual');
$expect($legacy['valorComercialMes'],160.0,'Ventas por vendedor reutiliza precio y origen');
$control = '/comercial/control-muestras';
$factura = ['sub'=>3,'area'=>'Facturación','menus'=>[['codigo'=>'facturacion_control_muestras']]];
$gerente = ['sub'=>3,'area'=>'Gerencia','menus'=>[['codigo'=>'gerencia_control_muestras']]];
$admin = ['sub'=>3,'is_admin'=>1];
$aerosoles = ['sub'=>3,'area'=>'aerosoles','menus'=>[['codigo'=>'aerosoles_control_muestras']]];
$gerenciaBase = ['sub'=>3,'area'=>'Gerencia','menus'=>[['codigo'=>'gerencia']]];
$query = ['vendedorId'=>1,'desde'=>'2026-09-01','hasta'=>'2026-09-30'];
foreach ([$control,$control.'/vendedor-detalle'] as $path) {
    $ger = $gerencia->route($gerente,'GET',$path,$query,[]);
    $expect($ger['resumen']['valorMuestras'],60.0,'Control de Muestras de Gerencia conserva el resultado');
    $std = $gerencia->route($factura,'GET',$path,$query,[]);
    if ($path === $control) {
        $expect($std['capacidades'],['vistaBase'=>true,'detalleComercial'=>false],'Facturación usa la vista estándar');
        $expect($ger['capacidades'],['vistaBase'=>true,'detalleComercial'=>true],'Gerencia usa la vista ampliada');
        $expect($std['vendedores'][0],array_diff_key($ger['vendedores'][0],array_flip([
            'venta','clientesNuevos','ventaClientesNuevos','clientesRecuperados','ventaClientesRecuperados'
        ])),
            'La fila estándar conserva los campos y valores de muestras');
    } else {
        $expect($std,$ger,'Facturación reutiliza el detalle sin cambios');
    }
    $expect($gerencia->route($admin,'GET',$path,$query,[]),$ger,'Administrador conserva acceso');
    $error(403,fn()=>$gerencia->route(['sub'=>3,'area'=>'Facturación'],'GET',$path,$query,[]));
}
$error(403,fn()=>$gerencia->route($factura,'GET','/comercial/ventas-vendedor',$periodo,[]));
$expect($gerencia->route($factura,'GET',$control.'/vendedores',[],[]),
    $gerencia->route($gerente,'GET','/comercial/vendedores-principales',[],[]),'Facturación puede cargar el catálogo del módulo compartido');
$error(403,fn()=>$gerencia->route($actor,'GET',$control.'/vendedores',[],[]));
foreach ([$control,$control.'/vendedores',$control.'/vendedor-detalle'] as $path) {
    $expected = $gerencia->route($factura,'GET',$path,$query,[]);
    $expect($gerencia->route($aerosoles,'GET',$path,$query,[]),$expected,'Aerosoles conserva todos los datos y categorías '.$path);
    $expect($gerencia->route($gerenciaBase,'GET',$path,$query,[]),$gerencia->route($gerente,'GET',$path,$query,[]),
        'Se mantiene el acceso derivado de Gerencia '.$path);
    $error(403,fn()=>$gerencia->route(['sub'=>3,'area'=>'aerosoles'],'GET',$path,$query,[]));
    $error(403,fn()=>$gerencia->route(['sub'=>3,'area'=>'Gerencia'],'GET',$path,$query,[]));
    $error(403,fn()=>$gerencia->route(['sub'=>3,'area'=>'Administración'],'GET',$path,$query,[]));
    $laboratorio = ['sub'=>3,'area'=>'Laboratorio'];
    $error(403,fn()=>$gerencia->route($laboratorio,'GET',$path,$query,[]));
    $expect($gerencia->route($laboratorio + ['menus'=>$aerosoles['menus']],'GET',$path,$query,[]),$expected,
        'El permiso Aerosoles autoriza la misma ruta a otra área '.$path);
}
$db->menuGerenciaRegistrado = true;
$error(403,fn()=>$gerencia->route($gerenciaBase,'GET',$control,$query,[]));
$db->menuGerenciaRegistrado = false;
$error(403,fn()=>$gerencia->route($aerosoles,'GET','/comercial/ventas-vendedor',$periodo,[]));
$expect($gerencia->route($aerosoles,'GET',$control,$query+['exportar'=>'1'],[]),
    $gerencia->route($factura,'GET',$control,$query+['exportar'=>'1'],[]),'Aerosoles reutiliza ambas hojas del Excel');
$vendors = [
    ['usuarioId'=>90,'codigoPrincipal'=>'90','nombre'=>'A','codigos'=>['90']],
    ['usuarioId'=>91,'codigoPrincipal'=>'91','nombre'=>'B','codigos'=>['91']],
];
$annual = $service->consultar($query,$vendors,null,false)['evolucionMensual'];
$ownAnnual = $service->consultar($query,[$vendors[0]],90,false)['evolucionMensual'];
$emptyAnnual = $service->consultar($query,[],null,false)['evolucionMensual'];
$expect($annual['anio'],(int)(new DateTimeImmutable('today',new DateTimeZone('America/Santiago')))->format('Y'),'Año dinámico de Santiago');
$expect(array_column($annual['meses'],'mes'),range(1,12),'Meses completos y ordenados');
$expect($annual['meses'][0],['mes'=>1,'montoMuestras'=>52.0,'ventaPotencial'=>120.0],
    'TODOS usa el importe y la cantidad por precio PRODIN de ambos vendedores');
$expect($ownAnnual['meses'][0],['mes'=>1,'montoMuestras'=>14.0,'ventaPotencial'=>60.0],'Un vendedor excluye los códigos ajenos');
$expect(array_sum(array_column($annual['meses'],'montoMuestras')),52.0,'Datos posteriores a hoy excluidos');
$expect($annual['meses'][1],['mes'=>2,'montoMuestras'=>0.0,'ventaPotencial'=>0.0],'Mes sin movimientos en cero');
$expect(array_sum(array_column($emptyAnnual['meses'],'ventaPotencial')),0.0,'Sin vendedores todavía hay doce meses con cero');
$expect($service->consultar(['desde'=>'2025-01-01','hasta'=>'2025-02-15'],$vendors,null,false)['evolucionMensual'],$annual,
    'El rango general no afecta la serie anual');
$expect(array_key_exists('evolucionMensual',$gerencia->route($gerente,'GET',$control.'/vendedor-detalle',$query,[])),false,
    'El detalle individual no recibe la serie anual');
$mesExportacion = ['desde'=>'2025-10-01','hasta'=>'2025-10-31'];
$todosExportacion = $service->consultar($mesExportacion, $vendors, null, false);
$unoExportacion = $service->consultar($mesExportacion, [$vendors[0]], 90, false);
$expect(array_column($todosExportacion['vendedores'],'usuarioId'), [90,91], 'Exportación de todos los vendedores');
$expect(array_column($unoExportacion['vendedores'],'usuarioId'), [90], 'Exportación del vendedor seleccionado');
$expect($unoExportacion['filtros']['desde'], $mesExportacion['desde'], 'Desde respeta el rango');
$expect($unoExportacion['filtros']['hasta'], $mesExportacion['hasta'], 'Hasta respeta el rango');
$categoria = $unoExportacion['vendedores'][0]['lineas'];
$expect(array_column($categoria,'linea'), ['QUIMICOS','AEROSOLES'], 'Desglose por vendedor y categoría sin categorías vacías');
$expect(array_column($categoria,'valorMuestras'), [20.0,10.0], 'Importe real por categoría');
$expect(array_column($categoria,'ventaPotencial'), [60.0,20.0], 'PRODIN por categoría');
$expect(array_column($categoria,'diferencia'), [40.0,10.0], 'Diferencia por categoría');
$expect(array_column($categoria,'porcentajeDiferencia'), [40/60*100,50.0], 'Porcentaje de Control de Muestras');
$totalVendedor = $unoExportacion['vendedores'][0];
$expect(array_sum(array_column($categoria,'valorMuestras')), $totalVendedor['valorMuestras'], 'Importe por categoría reconcilia con el subtotal del vendedor');
$expect(array_sum(array_column($categoria,'ventaPotencial')), $totalVendedor['ventaPotencial'], 'Venta potencial por categoría reconcilia con el subtotal del vendedor');
$expect([array_sum(array_column($categoria,'folios')),$totalVendedor['folios']], [2,1], 'Folio compartido se cuenta una vez en el subtotal');
$expect(array_sum(array_column($todosExportacion['vendedores'],'valorMuestras')), $todosExportacion['resumen']['valorMuestras'], 'Importe de la exportación reconcilia con el total general');
$expect($todosExportacion['resumen'], ['folios'=>2,'valorMuestras'=>45.0,'ventaPotencial'=>140.0,'diferencia'=>95.0,
    'porcentajeDiferencia'=>95/140*100], 'Resumen completo del período sin incluir noviembre');
$conProductos = $mesExportacion + ['exportar'=>'1'];
$before = count($pdo->consultas);
$detalleTodos = $service->consultar($conProductos,$vendors,null,false);
$expect(count($pdo->consultas)-$before,1,'Una agregación para ambas hojas y sin cargar la evolución');
$detalleUno = $service->consultar($conProductos,[$vendors[0]],90,false);
$expect($detalleTodos['resumen'],$todosExportacion['resumen'],'La nueva hoja no cambia el resumen de la primera');
$expect(array_column($detalleTodos['vendedores'],'usuarioId'),[90,91],'Detalle de todos los vendedores');
$expect(array_column($detalleUno['vendedores'],'usuarioId'),[90],'Detalle solo del vendedor seleccionado');
$productos = $detalleUno['vendedores'][0]['productos'];
$expect(array_column($productos,'codigoProducto'),['AE1','PQ1','PQ2'],'Producto agrupado y ordenado por categoría e importe');
$expect($productos[1]['producto'],'Producto PQ1','Nombre conservado en la exportación');
$expect([$productos[1]['cantidad'],$productos[1]['folios']],[1.5,1],'Cantidad agregada y folio DISTINCT para líneas repetidas');
$expect([$productos[1]['valorMuestras'],$productos[1]['ventaPotencial'],$productos[1]['diferencia'],$productos[1]['porcentajeDiferencia']],
    [12.0,45.0,33.0,33/45*100],'Importe, PRODIN, diferencia y porcentaje por producto');
$global = array_merge(...array_column($detalleTodos['vendedores'],'productos'));
foreach (['valorMuestras','ventaPotencial','diferencia'] as $metrica) {
    foreach ($detalleTodos['vendedores'] as $vendedor) {
        $expect(array_sum(array_column($vendedor['productos'],$metrica)),$vendedor[$metrica],"Conciliación de vendedor $metrica");
        foreach ($vendedor['lineas'] as $categoria) {
            $filtrado = array_filter($vendedor['productos'],static fn(array $r): bool => $r['linea']===$categoria['linea']);
            $expect(array_sum(array_column($filtrado,$metrica)),$categoria[$metrica],"Conciliación de categoría $metrica");
        }
    }
    $expect(array_sum(array_column($global,$metrica)),$detalleTodos['resumen'][$metrica],"Conciliación general $metrica");
}
$exportApi = $query + ['exportar'=>'1'];
$estandarExport = $gerencia->route($factura,'GET',$control,$exportApi,[]);
$expect($estandarExport,$gerencia->route($aerosoles,'GET',$control,$exportApi,[]),'La exportación estándar es común');
$comercialExport = $gerencia->route($gerente,'GET',$control,$exportApi,[]);
$expect($comercialExport['vendedores'][0]['productos'],$estandarExport['vendedores'][0]['productos'],'Se conservan los productos de muestras al exportar');
$expect(isset($comercialExport['vendedores'][0]['venta']) && !isset($estandarExport['vendedores'][0]['venta']),true,'Solo la exportación comercial incluye venta');
$error(403,fn()=>$gerencia->route($actor,'GET',$control,$exportApi,[]));

$acotado = ['vendedorId'=>1,'desde'=>'2026-09-01','hasta'=>'2026-09-08'];
$labo = ['menus'=>[['codigo'=>'laboratorio_control_muestras','url'=>'/src/modulo/gerencia/comercial/control-muestras/index.html']]];
$doble = ['menus'=>array_merge($gerente['menus'],$factura['menus'])];
$inicioComercial = count($pdo->consultasComerciales);
$estandar = $gerencia->route($factura,'GET',$control,$acotado,[]);
$expect(count($pdo->consultasComerciales),$inicioComercial,'Vista estándar no consulta Analytics');
$muestrasAnteriores = $service->consultar($acotado,[['usuarioId'=>1,'codigoPrincipal'=>'10','nombre'=>'Ana','codigos'=>['10','11']]],1,false);
$expect(array_diff_key($estandar,['capacidades'=>true]),$muestrasAnteriores,'Facturación preserva toda la respuesta histórica de muestras');
$expect(array_diff_key($gerencia->route($aerosoles,'GET',$control,$acotado,[]),['capacidades'=>true]),$muestrasAnteriores,
    'Aerosoles preserva toda la respuesta histórica de muestras');
$expect($gerencia->route($labo,'GET',$control,$acotado,[]),$estandar,'Alias futuro de URL compartida usa vista estándar');
$expect($gerencia->route($doble,'GET',$control,$acotado+['contexto'=>'facturacion_control_muestras'],[]),$estandar,'Un usuario mixto puede elegir vista estándar');
$ampliado = $gerencia->route($gerente,'GET',$control,$acotado,[]);
$expect($gerencia->route($admin,'GET',$control,$acotado+['contexto'=>'facturacion_control_muestras'],[]),$ampliado,'Admin entra desde Facturación con vista ampliada');
$expect($gerencia->route($admin,'GET',$control,$acotado,[]),$ampliado,'Admin entra por URL directa con vista ampliada');
$esperada = $analytics->ventasAtribuidasPorEquipo([1=>[['cod_vendedor'=>'10','tipo'=>'P'],['cod_vendedor'=>'11','tipo'=>'C']]],9,2026,
    ['2026-09-01','2026-09-09'],true);
$expect($ampliado['vendedores'][0]['venta'],410.0,'Venta P/C neta con NC y asignación entregada, sin compra fuera del rango');
$expect($ampliado['vendedores'][0]['venta'],array_sum(array_column($esperada[1],'venta')),'Conciliación con Analytics');
$expect([$ampliado['vendedores'][0]['clientesNuevos'],$ampliado['vendedores'][0]['clientesRecuperados']],[1,1],
    'Un nuevo por RUT, un recuperado y exclusión de actividad revertida');
foreach ([$control.'/clientes',$control.'/productos'] as $recurso) {
    foreach ([$factura,$aerosoles,$labo] as $estandarActor) {
        $error(403,fn()=>$gerencia->route($estandarActor,'GET',$recurso,$acotado+['tipo'=>'nuevos'],[]));
        $error(403,fn()=>$gerencia->route($estandarActor,'GET',$recurso,$acotado+['tipo'=>'nuevos','contexto'=>'gerencia_control_muestras'],[]));
    }
}
$nuevos = $gerencia->route($gerente,'GET',$control.'/clientes',$acotado+['tipo'=>'nuevos'],[])['clientes'];
$expect([array_column($nuevos,'codigo'),array_column($nuevos,'venta')],[['A'],[170.0]],'Dos CodAux de un RUT, múltiples compras y NC en una fila');
$recuperados = $gerencia->route($admin,'GET',$control.'/clientes',$acotado+['tipo'=>'recuperados'],[])['clientes'];
$expect([array_column($recuperados,'codigo'),array_column($recuperados,'venta'),array_column($recuperados,'ultimaCompra')],
    [['B'],[240.0],['2025-04-01']],'Recuperado con última compra y neto compartido');
$filaAmpliada = $ampliado['vendedores'][0];
$expect([$filaAmpliada['clientesNuevos'],$filaAmpliada['ventaClientesNuevos']],
    [count($nuevos),array_sum(array_column($nuevos,'venta'))],'Nuevos concilia cantidad y venta con el modal');
$expect([$filaAmpliada['clientesRecuperados'],$filaAmpliada['ventaClientesRecuperados']],
    [count($recuperados),array_sum(array_column($recuperados,'venta'))],'Recuperados concilia cantidad y venta con el modal');
// El tramo parcial conserva muestras del día 1 y todavía no incluye la compra recuperada del día 4.
$hastaDiaUno = $gerencia->route($admin,'GET',$control,array_replace($acotado,['hasta'=>'2026-09-01']),[])['vendedores'][0];
$expect([$hastaDiaUno['ventaClientesNuevos'],$hastaDiaUno['clientesRecuperados'],$hastaDiaUno['ventaClientesRecuperados']],
    [30.0,0,0],'El rango parcial incluye solo el día seleccionado y devuelve cero donde no hay clientes');
$pdo->ventasConFracciones = true;
$filaFracciones = $gerencia->route($gerente,'GET',$control,$acotado,[])['vendedores'][0];
$nuevosFracciones = $gerencia->route($gerente,'GET',$control.'/clientes',$acotado+['tipo'=>'nuevos'],[])['clientes'];
$expect(array_column($nuevosFracciones,'venta'),[171.0,1.0],'Los dos clientes muestran sus ventas en pesos enteros');
$expect([$filaFracciones['clientesNuevos'],$filaFracciones['ventaClientesNuevos']],[2,172.0],
    'El total en CLP suma los importes que se ven en el modal cuando la atribución trae fracciones');
$pdo->ventasConFracciones = false;
$productos = $gerencia->route($gerente,'GET',$control.'/productos',$acotado+['tipo'=>'nuevos','cliente'=>'A'],[])['productos'];
$expect($productos,[['codigo'=>'P1','producto'=>'P1','cantidad'=>6.0,'venta'=>120.0],
    ['codigo'=>'P2','producto'=>'P2','cantidad'=>5.0,'venta'=>50.0]],'Productos agrupados con NC y participación C');
$productoRec = $gerencia->route($admin,'GET',$control.'/productos',$acotado+['tipo'=>'recuperados','cliente'=>'B'],[])['productos'];
$expect($productoRec,[['codigo'=>'P2','producto'=>'P2','cantidad'=>8.0,'venta'=>240.0]],'Producto de venta compartida conciliado');
$receptor = array_replace($acotado,['vendedorId'=>2,'tipo'=>'recuperados']);
$expect($gerencia->route($gerente,'GET',$control.'/clientes',$receptor,[])['clientes'],
    [['codigo'=>'B','cliente'=>'Recuperado','ultimaCompra'=>'2025-04-01','venta'=>60.0]],'Compartida recibida sin venta física del receptor');
$expect($gerencia->route($gerente,'GET',$control.'/productos',$receptor+['cliente'=>'B'],[])['productos'],
    [['codigo'=>'P2','producto'=>'P2','cantidad'=>2.0,'venta'=>60.0]],'Conciliación del producto para el receptor de la compartida');
$equipo = [1=>[['cod_vendedor'=>'10','tipo'=>'P'],['cod_vendedor'=>'11','tipo'=>'C']],2=>[['cod_vendedor'=>'20','tipo'=>'P']]];
$relaciones = $db->fetchAll('INNER JOIN usuario_vendedor');
$previo = count($pdo->consultasComerciales);
$analytics->resumenComercialMuestras([1=>$equipo[1]],array_slice($relaciones,0,2),['2026-09-01','2026-09-09']);
$consultasUnaPersona = count($pdo->consultasComerciales) - $previo;
$previo = count($pdo->consultasComerciales);
$resumenEquipo = $analytics->resumenComercialMuestras($equipo,$relaciones,['2026-09-01','2026-09-09']);
$expect(count($pdo->consultasComerciales) - $previo,$consultasUnaPersona,'La carga de Analytics se hace en bloque y no crece por vendedor');
$expect(array_column($resumenEquipo,'venta'),[410.0,60.0],'El importe compartido se conserva entre la entrega y la recepción');
$db->compartidaSinDocumento = true;
$expect($gerencia->route($gerente,'GET',$control,$acotado,[])['vendedores'][0]['venta'],395.0,
    'La venta atribuida conserva la asignación histórica sin documento reconstruible');
$sinDocumento = $gerencia->route($gerente,'GET',$control.'/clientes',$acotado+['tipo'=>'recuperados'],[]);
$expect([$sinDocumento['ajustesSinDetalle'],$sinDocumento['clientes'][0]['venta']],[true,240.0],
    'La asignación sin evidencia se informa sin imputarla a un cliente');
$db->compartidaSinDocumento = false;
$error(404,fn()=>$gerencia->route($gerente,'GET',$control.'/productos',$acotado+['tipo'=>'nuevos','cliente'=>'Z'],[]));
$error(404,fn()=>$gerencia->route($admin,'GET',$control.'/clientes',array_replace($acotado,['vendedorId'=>999,'tipo'=>'nuevos']),[]));
$hoyMuestras = new DateTimeImmutable('today',new DateTimeZone('America/Santiago'));
$inicioMes = $hoyMuestras->format('Y-m-01');
$hoyTexto = $hoyMuestras->format('Y-m-d');
$manana = $hoyMuestras->modify('+1 day')->format('Y-m-d');
$tipoFecha = static fn(string $fecha): string => $fecha < '2026-09-01' ? 'NV' : 'F';
$pdo->documentosExtra = [
    [$inicioMes,'10',$tipoFecha($inicioMes),'pa','PX','QUIMICOS',1,10,10],
    [$hoyTexto,'10',$tipoFecha($hoyTexto),'pb','PX','QUIMICOS',2,20,10],
    [$hoyTexto,'10',$tipoFecha($hoyTexto),'pc','PA-Z','QUIMICOS',2,20,20],
    [$hoyTexto,'11',$tipoFecha($hoyTexto),'pd','PZ-A','AEROSOLES',1,20,50],
    [$manana,'10',$tipoFecha($manana),'pe','FUERA_FECHA','QUIMICOS',1,500,30],
    [$hoyTexto,'20',$tipoFecha($hoyTexto),'pf','VENDEDOR_AJENO','QUIMICOS',1,500,30],
];
$antesResumen = count($pdo->consultas);
$resumenMuestras = $sales('resumen',['vendedorId'=>2,'vendedor'=>'20']);
$consultasResumen = array_slice($pdo->consultas,$antesResumen);
$expect(count($consultasResumen),1,'Un agregado sirve para resumen mensual, histórico y comparativo');
$expect(str_contains($consultasResumen[0][0],'nombreProducto'),false,'El resumen no consulta el catálogo de productos');
$expect(array_keys($resumenMuestras),['ok','mes','periodoMes','historico','comparativo'],'El resumen no transfiere detalle');
$expect($resumenMuestras['periodoMes'], ['mes'=>(int)$hoyMuestras->format('n'),'anio'=>(int)$hoyMuestras->format('Y')],
    'Período predeterminado del mes actual en Santiago');
$expect([$resumenMuestras['historico']['desde'],$resumenMuestras['historico']['hasta']],['2022-01-01',$hoyTexto], 'Rango histórico efectivo');
$expect($resumenMuestras['historico']['folios'],$sales('historico',['desde'=>'2022-01-01','hasta'=>$hoyTexto])['resumen']['folios'],
    'Folios históricos distintos en todo el rango');
$antesProductos = count($pdo->consultas);
$productosMes = $sales('productos',['vendedorId'=>2,'vendedor'=>'20']);
$expect(count($pdo->consultas)-$antesProductos,1,'El detalle consulta solo el mes seleccionado');
$expect($productosMes['mes'],$resumenMuestras['mes'],'Detalle y resumen concilian métricas y permisos');
$expect(array_column($productosMes['productosMes'],'codigoProducto'), ['PX','PZ-A','PA-Z'],
    'Una fila por producto, importe descendente y nombre en empate. Excluye fechas futuras y vendedores ajenos');
$expect(array_column($productosMes['productosMes'],'cantidad'), [3.0,1.0,2.0],'Cantidades agregadas en SQL');
$expect(array_column($productosMes['productosMes'],'valorMuestras'), [30.0,20.0,20.0],'Montos por producto');
$expect(array_column($productosMes['productosMes'],'ventaPotencial'), [30.0,50.0,40.0],'Precio PRODIN por cantidad');
$expect(array_column($productosMes['productosMes'],'diferencia'), [0.0,30.0,20.0],'Diferencia de cada producto');
$expect(array_column($productosMes['productosMes'],'porcentajeDiferencia'), [0.0,60.0,50.0],'Porcentaje de diferencia vigente');
$expect(array_column($productosMes['productosMes'],'participacion'), [30/70*100,20/70*100,20/70*100],'Participación en monto mensual');
$expect($productosMes['cantidadMes'],6.0,'Cantidad total');
foreach (['valorMuestras','ventaPotencial','diferencia'] as $metric) {
    $expect(array_sum(array_column($productosMes['productosMes'],$metric)), $productosMes['mes'][$metric],
        "Conciliación de $metric con tarjeta mensual");
}
$expect($sales('mes')['resumen'], $productosMes['mes'], 'Modal mensual usa el mismo fin de período');
$sinProductos = $ventas->route(['sub'=>999,'area'=>'Ventas'],'GET','/muestras/productos',['vendedorId'=>1],[]);
$expect([$sinProductos['productosMes'],$sinProductos['cantidadMes']], [[],0.0],'Mes sin productos');
$pdo->documentosExtra = [
    ['2024-12-05','10','NV','ca','PA','QUIMICOS',1,12,20],
    ['2025-06-05','10','NV','cb','PA','QUIMICOS',1,14,20],
    ['2025-08-05','10','NV','cc','PA','QUIMICOS',1,15,20],
    ['2025-12-05','10','NV','cd','PA','QUIMICOS',1,17,20],
    ['2026-06-05','10','NV','ce','PA','QUIMICOS',1,18,20],
    ['2026-12-01','10','F','cf','PA','QUIMICOS',1,19,20],
    ['2026-06-05','20','NV','cg','OTRO VENDEDOR','QUIMICOS',1,999,20],
    ['2027-01-01','10','F','ch','PA','QUIMICOS',1,23,20],
];
foreach ([[2026,12,2025,19.0,46.0],[2026,6,2025,18.0,46.0],[2025,8,2024,15.0,12.0],[2027,1,2026,23.0,127.0]]
    as [$anio,$mes,$anterior,$valor,$totalAnterior]) {
    $rango = ['anio'=>$anio,'mes'=>$mes];
    $resumen = $sales('resumen',$rango);
    [$filaAnterior,$filaActual] = $resumen['comparativo'];
    $expect([$filaAnterior['anio'],$filaActual['anio']],[$anterior,$anio],'Años consecutivos en orden');
    $expect([$filaAnterior['total'],$filaActual['meses'][$mes-1],$resumen['mes']['valorMuestras']],
        [$totalAnterior,$valor,$valor],'Año anterior completo y mes seleccionado e indicador equivalentes');
    $expect([count($filaActual['meses']),$filaActual['total'],array_slice($filaActual['meses'],$mes)],
        [12,array_sum($filaActual['meses']),array_fill(0,12-$mes,null)],'Total de los meses incluidos y exclusión de meses posteriores');
    $expect($resumen['mes'],$sales('productos',$rango+['vendedorId'=>2])['mes'],'Detalle del mismo mes, sin ampliar los códigos autorizados');
}
$expect($sales('resumen',['mes'=>6,'anio'=>2026])['comparativo'][1]['meses'][0],0.0,'Mes transcurrido sin muestras');
$error(400,fn()=>$sales('resumen',['mes'=>6,'anio'=>2024]));

final class RespuestaMuestrasFixture extends RuntimeException
{
    public function __construct(public array $datos) { parent::__construct(); }
}
function require_current_user(bool $inicializarMenus = true): array { return $GLOBALS['actorRutaMuestras']; }
function json_response(array $datos): never { throw new RespuestaMuestrasFixture($datos); }
$rutaVentas = require __DIR__.'/../api/routes/ventas.php';
$GLOBALS['actorRutaMuestras'] = ['sub'=>51,'area'=>'jefatura_comercial',
    'vendedores'=>[['cod_vendedor'=>'10','tipo'=>'P']], 'menus'=>[['codigo'=>VentasPropiasAccess::COTIZACIONES]]];
$servicios = ['ventas'=>$ventas,'sales'=>null];
$consultaRuta = static fn(string $vista) => $rutaVentas('GET','/muestras/'.$vista,['anio'=>2026,'mes'=>6,'vendedorId'=>2],[],$servicios);
$error(403,fn()=>$consultaRuta('resumen'));
$error(403,fn()=>$consultaRuta('productos'));
$GLOBALS['actorRutaMuestras']['menus'] = [['codigo'=>VentasPropiasAccess::DASHBOARD]];
foreach (['resumen','productos'] as $vista) {
    try {
        $consultaRuta($vista);
        throw new LogicException('La ruta de Muestras no devolvió respuesta');
    } catch (RespuestaMuestrasFixture $respuesta) {
        $expect($respuesta->datos['mes']['valorMuestras'],18.0,'La ruta limita la consulta a los códigos autorizados, aun con identificador ajeno');
    }
}
echo "OK $checks verificaciones de muestras con Softland simulado.\n";

if (in_array('--mysql', $argv, true)) {
    require_once __DIR__.'/../api/src/Env.php';
    $port = (int)env('TEST_CLIENTES_MYSQL_PORT', 3306);
    $mysql = new PDO("mysql:host=127.0.0.1;port=$port;charset=utf8mb4",
        (string)env('TEST_CLIENTES_MYSQL_USER','root'), (string)env('TEST_CLIENTES_MYSQL_PASSWORD',''),
        [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $schema = 'test_menu_muestras_'.bin2hex(random_bytes(5));
    $mysql->exec("CREATE DATABASE $schema CHARACTER SET utf8mb4");
    try {
        $mysql->exec("USE $schema");
        $mysql->exec("CREATE TABLE menu(id INT AUTO_INCREMENT PRIMARY KEY,codigo VARCHAR(80) UNIQUE,nombre VARCHAR(80),
            grupo VARCHAR(80),url VARCHAR(200),icono VARCHAR(50),orden INT,activo INT);
            CREATE TABLE perfil(id INT AUTO_INCREMENT PRIMARY KEY,codigo VARCHAR(80) UNIQUE,nombre VARCHAR(80),
                descripcion VARCHAR(255),area VARCHAR(80),es_base INT,activo INT);
            CREATE TABLE area(id INT AUTO_INCREMENT PRIMARY KEY,codigo VARCHAR(80) UNIQUE,nombre VARCHAR(80),
                descripcion VARCHAR(255),perfil_base_id INT,activo INT);
            CREATE TABLE perfil_menu(perfil_id INT,menu_id INT,activo INT,PRIMARY KEY(perfil_id,menu_id));
            INSERT INTO menu(codigo,nombre,grupo,url,orden,activo) VALUES
            ('facturacion','Facturación','Facturación','/facturacion',7,1),
            ('facturacion_devoluciones','Devoluciones','Facturación','/src/modulo/facturacion/devoluciones/index.html',8,1),
            ('gerencia_control_muestras','Control de Muestras','Gerencia','/src/modulo/gerencia/comercial/control-muestras/index.html',4,1);
            INSERT INTO perfil (id,codigo) VALUES(1,'facturacion'),(2,'gerencia'),(3,'administracion'),(4,'admin'),(5,'ventas');
            INSERT INTO perfil_menu SELECT 2,id,1 FROM menu WHERE codigo='gerencia_control_muestras';
            INSERT INTO perfil_menu SELECT 1,id,1 FROM menu WHERE codigo='facturacion_devoluciones'");
        $migration = file_get_contents(__DIR__.'/../database/migrations/crear_menu_facturacion_control_muestras.sql');
        $before = $checks;
        foreach ([1,2,3] as $run) {
            foreach (explode(';',$migration) as $sql) if(trim($sql)!=='') $mysql->exec($sql);
            $expect($mysql->query("SELECT grupo FROM menu WHERE url='/src/modulo/gerencia/comercial/control-muestras/index.html'
                ORDER BY grupo")->fetchAll(PDO::FETCH_COLUMN), ['Facturación','Gerencia'], "Dos menús con la misma URL en ejecución $run");
            $expect(array_map('intval',$mysql->query("SELECT perfil_id FROM perfil_menu pm JOIN menu m ON m.id=pm.menu_id
                WHERE m.codigo='facturacion_control_muestras' AND pm.activo=1 ORDER BY perfil_id")->fetchAll(PDO::FETCH_COLUMN)),
                [1,3,4], "Solo los perfiles permitidos en ejecución $run");
            $expect((int)$mysql->query("SELECT COUNT(*) FROM perfil_menu pm JOIN menu m ON m.id=pm.menu_id
                WHERE m.codigo='gerencia_control_muestras' AND pm.perfil_id=2 AND pm.activo=1")->fetchColumn(),1,
                "Permiso original de Gerencia en ejecución $run");
            $expect($mysql->query("SELECT codigo FROM menu WHERE grupo='Facturación' AND codigo<>'facturacion' ORDER BY orden")
                ->fetchAll(PDO::FETCH_COLUMN), ['facturacion_control_muestras','facturacion_devoluciones'], "Orden de Facturación en ejecución $run");
            $expect($mysql->query("SELECT orden FROM menu WHERE codigo IN ('facturacion','facturacion_control_muestras') ORDER BY codigo")
                ->fetchAll(PDO::FETCH_COLUMN), [7,7], "Control de Muestras hereda el orden del grupo en ejecución $run");
            $expect((int)$mysql->query("SELECT pm.activo FROM perfil_menu pm JOIN menu m ON m.id=pm.menu_id
                WHERE m.codigo='facturacion_devoluciones' AND pm.perfil_id=1")->fetchColumn(), (int)($run !== 3),
                "La migración conserva la asignación existente de Devoluciones en ejecución $run");
            if ($run === 1) {
                $mysql->exec("UPDATE perfil_menu pm JOIN menu m ON m.id=pm.menu_id SET pm.activo=0 WHERE m.codigo='facturacion_control_muestras'");
            }
            if ($run === 2) {
                $mysql->exec("UPDATE perfil_menu pm JOIN menu m ON m.id=pm.menu_id SET pm.activo=0
                    WHERE m.codigo='facturacion_devoluciones' AND pm.perfil_id=1");
            }
        }
        echo 'OK '.($checks-$before)." verificaciones de migración en MySQL temporal local.\n";
        $aerosolesMigration = file_get_contents(__DIR__.'/../database/migrations/crear_menu_aerosoles_control_muestras.sql');
        $mysql->exec("UPDATE menu SET orden=CASE WHEN codigo='facturacion_devoluciones' THEN 2 ELSE 1 END
            WHERE codigo IN ('facturacion','facturacion_control_muestras','facturacion_devoluciones')");
        $mysql->exec("INSERT INTO menu(codigo,nombre,grupo,url,orden,activo) VALUES
            ('adquisiciones','Adquisiciones','Adquisiciones','/adquisiciones',1,1),
            ('bodega','Bodega','Bodega','/bodega',1,1),
            ('contabilidad','Contabilidad','Contabilidad','/contabilidad',1,1),
            ('gerencia','Dashboard Comercial','Gerencia','/gerencia',1,1),
            ('ventas_dashboard','Dashboard','Ventas','/ventas',1,1),
            ('ventas_asignadas','Ventas Asignadas','Ventas','/ventas/asignadas',2,1)");
        $permisosAjenos = static fn(): array => $mysql->query("SELECT p.codigo,m.codigo AS menu,pm.activo FROM perfil_menu pm
            JOIN perfil p ON p.id=pm.perfil_id JOIN menu m ON m.id=pm.menu_id
            WHERE m.codigo<>'aerosoles_control_muestras' ORDER BY p.codigo,m.codigo")->fetchAll(PDO::FETCH_ASSOC);
        $permisosAntes = $permisosAjenos();
        $before = $checks;
        foreach ([1,2] as $run) {
            foreach (explode(';',$aerosolesMigration) as $sql) if (trim($sql)!=='') $mysql->exec($sql);
            $expect($mysql->query("SELECT codigo FROM menu WHERE url='/src/modulo/gerencia/comercial/control-muestras/index.html'
                ORDER BY codigo")->fetchAll(PDO::FETCH_COLUMN), ['aerosoles_control_muestras','facturacion_control_muestras','gerencia_control_muestras'],
                "Tres permisos independientes con la misma URL, ejecución $run");
            $expect($mysql->query("SELECT grupo FROM menu WHERE activo=1 GROUP BY grupo
                ORDER BY MIN(orden),grupo")->fetchAll(PDO::FETCH_COLUMN),
                ['Adquisiciones','Aerosoles','Bodega','Contabilidad','Facturación','Gerencia','Ventas'],"Orden de los grupos $run");
            $expect(array_map('intval',$mysql->query("SELECT orden FROM menu WHERE codigo IN
                ('gerencia','gerencia_control_muestras','ventas_dashboard','ventas_asignadas') ORDER BY codigo")->fetchAll(PDO::FETCH_COLUMN)),
                [1,4,2,1],"Orden interno de otros grupos conservado $run");
            $expect($mysql->query("SELECT p.codigo FROM area a JOIN perfil p ON p.id=a.perfil_base_id
                WHERE a.codigo='aerosoles' AND a.activo=1 AND p.activo=1 AND p.es_base=1")->fetchAll(PDO::FETCH_COLUMN),['aerosoles'],"Perfil base $run");
            $expect($mysql->query("SELECT p.codigo FROM perfil_menu pm JOIN perfil p ON p.id=pm.perfil_id JOIN menu m ON m.id=pm.menu_id
                WHERE m.codigo='aerosoles_control_muestras' AND pm.activo=1")->fetchAll(PDO::FETCH_COLUMN),['aerosoles'],"Permiso de Aerosoles $run");
            $expect($permisosAjenos(),$permisosAntes,"Otros permisos intactos $run");
        }
        echo 'OK '.($checks-$before)." verificaciones de la migración Aerosoles en MySQL temporal local.\n";
    } finally {
        $mysql->exec("DROP DATABASE $schema");
    }
}
