<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/api/bootstrap.php';
require_once dirname(__DIR__).'/api/src/ControlGuiasService.php';

if (PHP_SAPI !== 'cli' || !in_array(env('DB_HOST'), ['localhost','127.0.0.1','::1'], true)) exit(2);
$checks = 0;
$expect = static function (bool $ok, string $caso) use (&$checks): void {
    if (!$ok) throw new RuntimeException($caso);
    $checks++;
};
$denied = static function(int $status, callable $fn) use ($expect): void {
    try { $fn(); } catch (RuntimeException $error) {
        $expect($error->getCode() === $status, 'HTTP esperado '.$status.' recibido '.$error->getMessage());
        return;
    }
    $expect(false, 'Se esperaba HTTP '.$status);
};

final class ControlGuiasSoftlandFixture extends PDO
{
    public array $queries = [];

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        if (!preg_match('/^SELECT\b/i', $query)) throw new LogicException('Softland admite solo SELECT');
        $this->queries[] = $query;
        if (stripos($query, 'TtdCod') !== false) throw new LogicException('El criterio obsoleto no debe consultarse');
        $query = str_replace([
            '[PRODIN].[softland].','CONVERT(varchar(10), g.Fecha, 23)','CAST(d.FchEmis AS date)','CAST(g.Fecha AS date)',
        ], ['', 'DATE(g.Fecha)', 'DATE(d.FchEmis)', 'DATE(g.Fecha)'], $query);
        return parent::prepare($query, $options);
    }
}

function excelFixture(string $path, array $rows, string $nombre = 'Guias SII'): string {
    $zip = new PharData($path, 0, null, Phar::ZIP);
    $zip['[Content_Types].xml'] = '<Types><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/></Types>';
    $zip['xl/workbook.xml'] = '<workbook xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>'
        .'<sheet name="'.$nombre.'" r:id="r1"/><sheet name="MOV3" r:id="r2"/><sheet name="REVERSOCB" r:id="r3"/></sheets></workbook>';
    $zip['xl/_rels/workbook.xml.rels'] = '<Relationships><Relationship Id="r1" Type="test/worksheet" Target="worksheets/sheet1.xml"/>'
        .'<Relationship Id="r2" Type="test/worksheet" Target="worksheets/no.xml"/><Relationship Id="r3" Type="test/worksheet" Target="worksheets/no.xml"/></Relationships>';
    $sheet = '<worksheet><sheetData>';
    foreach ($rows as $offset=>$row) {
        $i = $offset + 1;
        $sheet .= '<row r="'.$i.'">';
        foreach (array_values($row) as $j=>$value) {
            $r = chr(65 + $j).$i;
            $sheet .= is_int($value) || is_float($value) ? '<c r="'.$r.'"><v>'.$value.'</v></c>'
                : '<c r="'.$r.'" t="inlineStr"><is><t>'.htmlspecialchars($value,ENT_XML1).'</t></is></c>';
        }
        $sheet .= '</row>';
    }
    $zip['xl/worksheets/sheet1.xml'] = $sheet.'</sheetData></worksheet>';
    return $path;
}

$dir = sys_get_temp_dir().'/control-guias-'.bin2hex(random_bytes(6));
mkdir($dir, 0700);
$mysql = (new Database())->mysql();
$schema = 'test_control_guias_'.bin2hex(random_bytes(5));
$creado = false;
try {
    $excel = new ControlGuiasExcel();
    $headers = [' Anulada ',' FOLIO ','Tipo Doc.','Monto NETO','Fecha Docto'];
    $filas = [$headers, ['N',100,52,1000.49,'01/12/2026'], ['S',101,52,0,46357],
        ['N',103,52,1100.5,'2026-12-01'], ['N',105,52,'30,75','2026-12-02'], ['N',107,52,80,'2026-12-03']];
    $path = excelFixture($dir.'/diciembre.xlsx',$filas);
    $datos = $excel->leer($path,'diciembre.xlsx');
    $expect($datos['hoja'] === 'Guias SII' && $datos['periodo'] === '2026-12' && count($datos['registros']) === 5,
        'Detecta hoja y encabezados por nombre y excluye MOV3 y REVERSOCB');
    $expect(array_column($datos['registros'],'monto') === [1000,0,1101,31,80],'Normalización al peso');
    $expect($datos['registros'][1]['fecha'] === '2026-12-01' && $datos['registros'][1]['anulada'],'Fecha serial y anulación');
    $alterno = excelFixture($dir.'/alterno.xlsx',$filas,'Exportación');
    $expect($excel->leer($alterno,'alterno.xlsx')['hoja'] === 'Exportación','Identifica una hoja alternativa inequívoca');
    $denied(422,fn()=>$excel->leer($path,'archivo.xlsm'));
    foreach ([
        [$headers], [$headers,['X',100,52,100,'2026-12-01']], [$headers,['N',0,52,100,'2026-12-01']],
        [$headers,['N',100,33,100,'2026-12-01']], [$headers,['N',100,52,'no','2026-12-01']],
        [$headers,['N',100,52,100,'2026-02-30']], [$headers,$filas[1],$filas[1]],
        [$headers,$filas[1],['N',200,52,1,'2026-11-01']], [['Folio','Fecha Docto'],[10,'2026-12-01']]
    ] as $i=>$invalidas) {
        $invalid = excelFixture($dir."/invalido-$i.xlsx",$invalidas);
        $denied(422,fn()=>$excel->leer($invalid,'invalido.xlsx'));
    }
    if (!empty($argv[1])) {
        $reference = $excel->leer($argv[1],basename($argv[1]));
        $expect($reference['hoja']==='Guias SII' && $reference['periodo']==='2026-11'
            && count($reference['registros'])===193 && $reference['registros'][0]===
                ['folio'=>42486,'fecha'=>'2026-11-02','monto'=>1842828,'anulada'=>false],
            'Excel de referencia, verificación de folio, fecha, monto y anulación');
        echo "Referencia: Guias SII, 193 guías.\n";
    }

    $mysql->exec("CREATE DATABASE $schema CHARACTER SET utf8mb4");
    $creado = true;
    $mysql->exec("USE $schema");
    $mysql->exec("CREATE TABLE usuario (id BIGINT PRIMARY KEY,nombre VARCHAR(100));
        CREATE TABLE perfil (id INT PRIMARY KEY,codigo VARCHAR(80));
        CREATE TABLE menu (id INT AUTO_INCREMENT PRIMARY KEY,codigo VARCHAR(80) UNIQUE,nombre VARCHAR(80),
            grupo VARCHAR(80),url VARCHAR(200),icono VARCHAR(50),orden INT,activo INT);
        CREATE TABLE perfil_menu (perfil_id INT,menu_id INT,activo INT,PRIMARY KEY(perfil_id,menu_id));
        INSERT INTO usuario VALUES (1,'Facturación prueba');
        INSERT INTO perfil VALUES (1,'facturacion'),(2,'admin'),(3,'ventas');
        INSERT INTO menu(codigo,nombre,activo) VALUES ('facturacion_devoluciones','Devoluciones',1),('facturacion_control_muestras','Control de Muestras',1);
        INSERT INTO perfil_menu VALUES (3,1,0)");
    $migration = file_get_contents(dirname(__DIR__).'/database/migrations/crear_control_guias.sql');
    foreach ([1,2] as $run) {
        $mysql->exec($migration);
        $expect((int)$mysql->query("SELECT COUNT(*) FROM menu WHERE codigo='facturacion_control_guias'")->fetchColumn() === 1, "Menú idempotente $run");
        $expect($mysql->query('SELECT activo FROM perfil_menu WHERE perfil_id=3 AND menu_id=1')->fetchColumn() === 0, "Permiso ajeno intacto $run");
    }
    $db = new Database();
    (new ReflectionProperty(Database::class,'mysql'))->setValue($db,$mysql);
    $fixture = new ControlGuiasSoftlandFixture('sqlite::memory:');
    $fixture->exec("CREATE TABLE iw_gsaen (Folio INT, Fecha TEXT, Estado TEXT, SubTotal REAL, Tipo TEXT);
        CREATE TABLE dte_doccab (Folio INT, TipoDTE INT, FchEmis TEXT);
        INSERT INTO iw_gsaen VALUES
        (100,'2026-12-01 23:30:00','V',1000.4,' S '),(101,'2026-12-01','N',0,'S'),
        (102,'2026-12-01','V',100,'F'),(102,'2026-12-02','V',100,'S'),
        (103,'2026-12-02','N',999,'S'),(104,'2026-12-02','V',40,'S'),
        (105,'2026-12-02','N',31,'S'),(106,'2026-12-02','V',40,'S'),
        (108,'2027-01-01','V',80,'S'),(109,'2026-12-05','V',80,'S'),
        (110,'2026-12-15 23:45:00','V',80,'S'),(111,'2026-12-16','V',80,'S'),(112,'2026-12-20','V',80,'S'),
        (99,'2026-11-30 23:59:00','V',40,'S');
        INSERT INTO dte_doccab VALUES
        (100,52,'2026-12-01 01:00:00'),(100,52,'2026-12-01 09:00:00'),(101,52,'2026-12-01'),
        (102,52,'2026-12-01'),(102,33,'2026-12-02'),(103,52,'2026-12-02'),(104,52,'2026-12-02'),
        (105,52,'2026-12-02'),(106,52,'2026-12-02'),(108,52,'2027-01-01'),(110,52,'2026-12-05'),
        (110,52,'2026-12-15'),(111,52,'2026-12-16'),(112,52,'2026-12-20'),(99,52,'2026-11-30')");
    (new ReflectionProperty(Database::class,'softland'))->setValue($db,$fixture);
    $softland = new ControlGuiasSoftlandService($db);
    $sii = new ControlGuiasSiiService($db);
    $service = new ControlGuiasService($softland,$sii);
    $admin = ['id'=>1,'is_admin'=>1];
    $autorizado = ['id'=>1,'menus'=>[['codigo'=>ControlGuiasService::MENU,'activo'=>1]]];
    $get = static fn($actor,$query)=>$service->route($actor,'GET','/control',$query,[],[]);
    $rango = ['desde'=>'2026-12-01','hasta'=>'2026-12-20'];
    $sinSii = ['softland'=>9,'sii'=>null,'conformes'=>null,'diferencias'=>null,'faltantes'=>4,'anuladas'=>3];
    $previa = static fn($actor)=>$service->route($actor,'GET','/softland',$rango,[],[]);
    $denied(403,fn()=>$get(['id'=>1,'area'=>'facturacion'],[]));
    $denied(403,fn()=>$previa(['id'=>1,'area'=>'facturacion']));
    $denied(403,fn()=>$get(['id'=>1,'menus'=>[['codigo'=>ControlGuiasService::MENU,'activo'=>0]]],[]));
    $denied(401,fn()=>$get([],[]));
    $denied(422,fn()=>$get($admin,['desde'=>'2026-12-02','hasta'=>'2026-12-01']));
    $denied(422,fn()=>$sii->registrar($path,'diciembre.xlsx','2026-12-01',1));
    $expect($sii->historial()===[],'La carga inválida no crea versiones');
    $sinCarga = $get($admin,$rango);
    $expect($sinCarga === $previa($autorizado) && $sinCarga['kpi'] === $sinSii && $sinCarga['cargas'] === [],
        'Softland, anuladas y correlativos visibles sin carga SII; KPI SII no calculables');
    $expect(array_unique(array_column($sinCarga['filas'],'resultado')) === ['pendiente_sii'],
        'Sin fuente SII todas las guías quedan pendientes');
    $primera = $sii->registrar($path,'diciembre.xlsx','2026-12-15',1);
    $expect($primera['vigente'] === 1 && $primera['cantidad_registros'] === 5,'Primera versión vigente');
    $resultado = $get($admin,$rango);
    $expect($previa($admin)['kpi'] === $sinSii, 'La vista previa Softland es independiente de la carga SII vigente');
    $expect($resultado === $get($autorizado,$rango), 'Admin y permiso efectivo');
    $expect($resultado['kpi'] === ['softland'=>9,'sii'=>5,'conformes'=>2,'diferencias'=>6,'faltantes'=>4,'anuladas'=>3],
        'Conteo de documentos, meses, anulaciones y folio faltante');
    $rows = array_column(array_filter($resultado['filas'],fn($r)=>$r['tipo']==='guia'),null,'folio');
    $expect(array_values(array_filter($resultado['filas'],fn($r)=>$r['tipo']==='salto')) === [
        ['tipo'=>'salto','folio'=>102,'hasta'=>102], ['tipo'=>'salto','folio'=>107,'hasta'=>109]
    ],'Los correlativos de Softland son independientes del cruce inverso');
    $expect($rows[100]['resultado']==='conforme' && $rows[101]['resultado']==='conforme' &&
        $rows[103]['diferencias']===[
            ['campo'=>'fecha','softland'=>'2026-12-02','sii'=>'2026-12-01','coincide'=>false],
            ['campo'=>'estado','softland'=>'Anulada','sii'=>'Vigente','coincide'=>false],
            ['campo'=>'monto','softland'=>999.0,'sii'=>1101,'coincide'=>false,'diferencia'=>-102.0]
        ], 'Equivalencias y diferencias múltiples estructuradas con delta firmado');
    $expect($rows[104]['resultado']==='solo_softland' && $rows[107]['resultado']==='solo_sii',
        'Cruce en ambas direcciones');
    $expect($rows[110]['resultado']==='solo_softland' && $rows[110]['corte']==='2026-12-15',
        'El corte incluye todo el día 15');
    $expect($rows[111]['resultado']==='pendiente_sii' && $rows[112]['resultado']==='pendiente_sii'
        && array_column($rows[112]['validaciones'],'coincide') === [null,null,null,null],
        'Del 16 al 20 queda pendiente y sin diferencias');
    $expect(array_column($rows[105]['diferencias'],'campo')===['estado'],'Softland N y SII N difieren');
    $expect($rows[100]['softland']['monto'] === 1000.4 && $rows[100]['sii']['monto'] === 1000,
        'La consulta conserva el monto decimal Softland y el monto almacenado SII');
    $contexto = $service->route($admin,'GET','/contexto',[],[],[]);
    $expect($contexto['toleranciaMonetaria'] === 5, 'El contexto publica la tolerancia del servicio');
    $cortes = ['2026-12'=>'2026-12-15'];
    $real = ['folio'=>1,'fecha'=>'2026-12-01','estado'=>'V'];
    $declarada = ['folio'=>1,'fecha'=>'2026-12-01','anulada'=>0];
    foreach ([[100000,100000,true],[1,0,true],[0,1,true],[100000,99996,true],[100000,99995,true],
        [99995,100000,true],[100000,99994,false],[99994,100000,false],[358193,0,false],
        [100000.25,99995,false],[99995.25,100000,true]] as [$montoReal,$montoSii,$conforme]) {
        $cruce = ControlGuiasService::comparar([$real + ['monto'=>$montoReal]], [$declarada + ['monto'=>$montoSii]], $cortes);
        $fila = $cruce['filas'][0];
        $expect($fila['resultado'] === ($conforme ? 'conforme' : 'diferencias')
            && $fila['validaciones'][3]['coincide'] === $conforme
            && [$cruce['kpi']['conformes'],$cruce['kpi']['diferencias']] === [(int)$conforme,(int)!$conforme],
            "Tolerancia e indicadores para $montoReal y $montoSii");
        $expect([$fila['softland']['monto'], $fila['sii']['monto']] === [$montoReal, $montoSii]
            && $fila['diferencias'] === ($conforme ? [] : [$fila['validaciones'][3]])
            && ($conforme || $fila['diferencias'][0]['diferencia'] === $montoReal-$montoSii), 'Montos originales y delta de detalle');
    }
    foreach (['fecha'=>'2026-12-02','anulada'=>1] as $campo=>$valor) {
        $siiDistinto = array_replace($declarada, [$campo=>$valor, 'monto'=>0]);
        $fila = ControlGuiasService::comparar([$real + ['monto'=>1]], [$siiDistinto], $cortes)['filas'][0];
        $expect($fila['resultado']==='diferencias' && $fila['validaciones'][3]['coincide']
            && array_column($fila['diferencias'],'campo')===[$campo==='anulada' ? 'estado' : 'fecha'], 'La tolerancia solo afecta al monto');
    }
    foreach ([[$real, $declarada + ['monto'=>0]], [$real + ['monto'=>0], $declarada + ['monto'=>null]],
        [$real + ['monto'=>null], $declarada]] as [$filaReal,$filaSii]) {
        $fila = ControlGuiasService::comparar([$filaReal], [$filaSii], $cortes)['filas'][0];
        $expect($fila['resultado']==='diferencias' && $fila['diferencias'] === [['campo'=>'monto',
            'softland'=>$filaReal['monto'] ?? null,'sii'=>$filaSii['monto'] ?? null,'coincide'=>false]], 'Monto ausente o nulo sin delta');
    }
    $noExiste = ControlGuiasService::comparar([$real + ['monto'=>0]],
        [array_replace($declarada, ['folio'=>2,'monto'=>0])], $cortes);
    $expect(array_column($noExiste['filas'],'resultado') === ['solo_softland','solo_sii']
        && $noExiste['kpi']['conformes'] === 0 && $noExiste['kpi']['diferencias'] === 2, 'Dos montos iguales no concilian folios distintos');
    $foliosObservados = [42707=>1,42708=>1,42712=>358193,42713=>1];
    $reales = $declaradas = [];
    foreach ($foliosObservados as $folio=>$monto) {
        $reales[] = array_replace($real, ['folio'=>$folio,'monto'=>$monto]);
        $declaradas[] = array_replace($declarada, ['folio'=>$folio,'monto'=>0]);
    }
    $cruceObservado = ControlGuiasService::comparar($reales, $declaradas, $cortes);
    $expect(array_column(array_filter($cruceObservado['filas'],fn($fila)=>$fila['tipo']==='guia'),'resultado','folio')
        === [42707=>'conforme',42708=>'conforme',42712=>'diferencias',42713=>'conforme'], 'Folios observados reproducidos con fixtures');
    $expect(ControlGuiasService::comparar([['folio'=>10,'fecha'=>'2026-12-01','estado'=>'V','monto'=>1]],
        [['folio'=>10,'fecha'=>'2026-12-01','anulada'=>1,'monto'=>1]], ['2026-12'=>'2026-12-15'])
        ['filas'][0]['diferencias'][0]['campo']==='estado','Softland V y SII S difieren');
    $parcial = $get($admin,['desde'=>'2026-12-01','hasta'=>'2026-12-01']);
    $expect($parcial['kpi']['softland']===2 && $parcial['kpi']['sii']===3,'Rango parcial incluye todo el día y filtra ambas fuentes');
    $denied(409,fn()=>$sii->registrar($path,'copia.xlsx','2026-12-20',1));
    $segunda = excelFixture($dir.'/diciembre2.xlsx',[$headers,$filas[1]]);
    $sii->registrar($segunda,'diciembre2.xlsx','2026-12-20',1);
    $enero = excelFixture($dir.'/enero.xlsx',[$headers,['N',108,52,80,'2027-01-01']]);
    $sii->registrar($enero,'enero.xlsx','2027-01-03',1);
    $expect(array_column($sii->historial(),'vigente')===[1,1,0],'Segunda versión reemplaza la primera y otro mes es independiente');
    $expect(count($sii->registros([$primera['id']],'2026-12-01','2026-12-31'))===5,'Las versiones anteriores conservan todo su detalle');
    $expect($get($admin,['desde'=>'2026-12-01','hasta'=>'2026-12-31'])['kpi']['sii']===1,'No suma versiones');
    $cruceMeses = $get($admin,['desde'=>'2026-11-30','hasta'=>'2026-12-01']);
    $expect(array_column($cruceMeses['filas'],'resultado')===['pendiente_sii','conforme','solo_softland'],
        'Cada mes aplica únicamente su propia cobertura');
    $noviembre = excelFixture($dir.'/noviembre.xlsx',[$headers,['N',99,52,40,'2026-11-30']]);
    $sii->registrar($noviembre,'noviembre.xlsx','2026-11-30',1);
    $mesCompleto = $get($admin,['desde'=>'2026-11-01','hasta'=>'2026-11-30']);
    $expect($mesCompleto['kpi']['conformes']===1 && $mesCompleto['filas'][0]['resultado']==='conforme',
        'Captura de fin de mes permite conciliar hasta el último día');
    $vacio = $get($admin,['desde'=>'2026-12-03','hasta'=>'2026-12-05']);
    $expect($vacio['kpi']['softland']===0 && $vacio['kpi']['sii']===0,'Una consulta válida sin guías informa cero');
    $cargasAntes = $sii->historial();
    $fixture->exec('DROP TABLE dte_doccab');
    $denied(503,fn()=>$previa($admin));
    $denied(503,fn()=>$get($admin,['desde'=>'2026-12-01','hasta'=>'2026-12-31']));
    $expect($sii->historial()===$cargasAntes,'El error Softland no altera las cargas');
    echo "OK $checks verificaciones de Control de Guías.\n";
} finally {
    if ($creado) $mysql->exec("DROP DATABASE $schema");
    foreach (glob($dir.'/*.xlsx') ?: [] as $file) unlink($file);
    rmdir($dir);
}
