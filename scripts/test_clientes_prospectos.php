<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }

// Prueba aislada. Nunca carga bootstrap, .env, Softland ni credenciales existentes.
// Por defecto: SQLite en memoria. --mysql: BD temporal en MySQL loopback exclusivamente.
require_once dirname(__DIR__) . '/api/src/Env.php';
$_ENV['CLIENT_SOLICITUD_MAIL_ENABLED'] = 'false';
$_ENV['CLIENT_SOLICITUD_MAIL_TEST_MODE'] = 'false';
date_default_timezone_set('America/Santiago');
final class Database
{
    public function __construct(private PDO $pdo) {}
    public function mysql(): PDO { return $this->pdo; }
    public function fetchAll(string $sql, array $params = []): array
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}
require_once dirname(__DIR__) . '/api/src/ClienteSolicitudesService.php';

// Trabajadores de concurrencia: solo admiten el nombre aleatorio de una BD de prueba.
if (($argv[1] ?? '') === '--worker') {
    $name = $argv[2] ?? '';
    if (!preg_match('/^gicotex_prospectos_test_[a-f0-9]{12}$/D',$name)) exit(2);
    $workerPdo = new PDO('mysql:host=127.0.0.1;port=' . (int)env('TEST_CLIENTES_MYSQL_PORT',3306) . ';dbname=' . $name . ';charset=utf8mb4',
        (string)env('TEST_CLIENTES_MYSQL_USER','root'),(string)env('TEST_CLIENTES_MYSQL_PASSWORD',''),
        [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
    $worker = new ClienteSolicitudesService(new Database($workerPdo));
    while (microtime(true) < (float)($argv[4] ?? 0)) usleep(1000);
    try {
        $tipo = ($argv[5] ?? '') === 'FICHA' ? 'FICHA' : 'PROSPECTO';
        $ficha = [];
        if ($tipo === 'FICHA') foreach (ClienteSolicitudesService::FICHA as $key=>$spec) {
            $format = $spec[3] ?? null;
            $ficha[$key] = is_array($format) ? $format[0] : ($format === 'email' ? 'test@example.test' : ($format === 'url' ? '' : ($spec[2] ? 'TEST' : '')));
        }
        if ($tipo === 'FICHA') $ficha = array_replace($ficha,['origen_canal'=>'GOOGLE_INTERNET','rubro'=>'METALURGICA','forma_pago'=>'CONTADO']);
        $result = $worker->route(['id'=>11,'nombre'=>'Concurrencia','email'=>'test@example.test','perfiles'=>['ventas'],'menus'=>[['codigo'=>'ventas_clientes_prospectos']]],
            'POST',$tipo === 'FICHA' ? '/fichas' : '/prospectos',[],['codigo_vendedor'=>'246','rut_original'=>$argv[3],'razon_social'=>'Concurrencia',
                'contacto_nombre'=>'Test','contacto_email'=>'test@example.test','telefono'=>'123','productos_interes'=>'Test',
                'tipo_precio'=>'Santiago','enviar'=>true,'ficha'=>$ficha]);
        echo json_encode(['status'=>200,'correlativo'=>$result['solicitud']['correlativo']]);
    } catch (Throwable $e) { echo json_encode(['status'=>$e->getCode(),'error'=>$e->getMessage()]); }
    exit;
}

$mysql = in_array('--mysql', $argv, true);
$server = null; $databaseName = null;
if ($mysql) {
    $port = (int)env('TEST_CLIENTES_MYSQL_PORT',3306);
    $server = new PDO('mysql:host=127.0.0.1;port=' . $port . ';charset=utf8mb4',
        (string)env('TEST_CLIENTES_MYSQL_USER','root'), (string)env('TEST_CLIENTES_MYSQL_PASSWORD',''),
        [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $databaseName = 'gicotex_prospectos_test_' . bin2hex(random_bytes(6));
    $server->exec('CREATE DATABASE `' . $databaseName . '` CHARACTER SET utf8mb4');
    $pdo = new PDO('mysql:host=127.0.0.1;port=' . $port . ';dbname=' . $databaseName . ';charset=utf8mb4',
        (string)env('TEST_CLIENTES_MYSQL_USER','root'), (string)env('TEST_CLIENTES_MYSQL_PASSWORD',''),
        [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
} else {
    $pdo = new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
}

$checks = 0;
$expect = static function ($actual, $expected, string $label) use (&$checks): void {
    $checks++;
    if ($actual !== $expected) throw new RuntimeException($label . ': ' . json_encode([$actual,$expected]));
};
$error = static function (callable $operation, int $status) use ($expect): void {
    try { $operation(); } catch (RuntimeException $e) { $expect($e->getCode(),$status,$e->getMessage()); return; }
    throw new RuntimeException('Se esperaba rechazo HTTP ' . $status);
};

try {
    if ($mysql) {
        require_once __DIR__ . '/auditar_esquema_cp.php';
        $deltaCp = file_get_contents(__DIR__ . '/../database/migrations/008_cp_columnas_nulas_aditivas.sql');
        $vacio = auditarEsquemaCp($pdo);
        $expect($vacio['inventario']['cliente_solicitud']['tabla'],null,'Auditoría identifica esquema vacío');
        $expect($vacio['grupos_duplicados']['rut_activo_objetivo'],null,'Auditoría distingue control no evaluable');
        $pdo->exec($deltaCp);
        $expect(auditarEsquemaCp($pdo),$vacio,'Delta omite tablas ausentes');

        $legacyName = $databaseName . '_auditoria';
        $server->exec('CREATE DATABASE `' . $legacyName . '` CHARACTER SET utf8mb4');
        try {
            $legacy = new PDO('mysql:host=127.0.0.1;port=' . $port . ';dbname=' . $legacyName . ';charset=utf8mb4',
                (string)env('TEST_CLIENTES_MYSQL_USER','root'), (string)env('TEST_CLIENTES_MYSQL_PASSWORD',''),
                [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES=>false]);
            $legacy->exec("CREATE TABLE cliente_solicitud (id INT PRIMARY KEY, tipo VARCHAR(20), estado VARCHAR(20),
                rut_normalizado VARCHAR(12), correlativo VARCHAR(24), solicitud_origen_id INT, rechazo_comentario TEXT);
                INSERT INTO cliente_solicitud VALUES (1,'PROSPECTO','BORRADOR','123','PRO-2026-00041',NULL,'Conservar'),
                (2,'PROSPECTO','RECHAZADA','123','PRO-2026-00042',99,NULL);
                CREATE TABLE cliente_solicitud_secuencia (anio SMALLINT PRIMARY KEY, ultimo INT);
                INSERT INTO cliente_solicitud_secuencia VALUES (2026,41);
                CREATE TABLE cliente_solicitud_ficha (solicitud_id INT PRIMARY KEY, origen_codigo VARCHAR(64),
                    CONSTRAINT fk_ficha_prueba FOREIGN KEY (solicitud_id) REFERENCES cliente_solicitud(id));
                INSERT INTO cliente_solicitud_ficha VALUES (1,'CODIGO_EXISTENTE');");
            $filasOriginales = 'SELECT id,tipo,estado,rut_normalizado,correlativo,solicitud_origen_id,rechazo_comentario FROM cliente_solicitud ORDER BY id';
            $solicitudesOriginales = $legacy->query($filasOriginales)->fetchAll(PDO::FETCH_ASSOC);
            $antes = auditarEsquemaCp($legacy);
            $expect($antes['grupos_duplicados']['rut_activo_objetivo'],1,'Detecta choque de RUT con rechazo apelable');
            $expect($antes['filas_huerfanas']['cliente_solicitud.solicitud_origen_id → cliente_solicitud.id'],1,'Detecta origen huérfano');
            $expect($antes['correlativos_maximos'][0]['requiere_revision'],true,'Detecta correlativo sin secuencia comparable');
            $expect(array_column($antes['claves_foraneas_observadas'],'CONSTRAINT_NAME'),['fk_ficha_prueba'],'Informa FK preexistente');
            $envAuditoria = array_replace(getenv(), ['CP_AUDIT_PASSWORD'=>(string)env('TEST_CLIENTES_MYSQL_PASSWORD','')]);
            $proceso = proc_open([PHP_BINARY,__DIR__ . '/auditar_esquema_cp.php','--host=127.0.0.1','--port=' . $port,
                '--database=' . $legacyName,'--user=' . (string)env('TEST_CLIENTES_MYSQL_USER','root')],
                [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$canales,null,$envAuditoria);
            if (!is_resource($proceso)) throw new RuntimeException('No se pudo ejecutar la auditoría CLI.');
            fclose($canales[0]);
            $salida = stream_get_contents($canales[1]); fclose($canales[1]);
            $diagnostico = stream_get_contents($canales[2]); fclose($canales[2]);
            $expect(proc_close($proceso),0,'Auditoría CLI abre transacción de solo lectura: ' . $diagnostico);
            $expect(json_decode($salida,true,512,JSON_THROW_ON_ERROR),$antes,'CLI y auditoría de esquema parcial coinciden');
            $legacy->exec('SET SESSION group_concat_max_len=64');
            $legacy->exec($deltaCp);
            $expect((int)$legacy->query('SELECT @@SESSION.group_concat_max_len')->fetchColumn(),64,'Delta restaura el límite de concatenación de la sesión');
            $despues = auditarEsquemaCp($legacy);
            $expect(array_keys(array_diff_key($despues['inventario']['cliente_solicitud']['columnas'],
                $antes['inventario']['cliente_solicitud']['columnas'])), ['apelable_hasta','apelacion_comentario','apelacion_resuelta_en',
                'apelacion_resultado','apelada_en','ciclo_comercial_id','rechazado_en','rechazado_por','rechazado_por_nombre',
                'rechazo_motivo_codigo','rechazo_motivo_texto','solicitud_anterior_id'],'Delta agrega solo columnas nulas faltantes');
            $expect($legacy->query('SELECT rechazo_comentario FROM cliente_solicitud WHERE id=1')->fetchColumn(),'Conservar','Delta conserva comentario previo');
            $expect($legacy->query($filasOriginales)->fetchAll(PDO::FETCH_ASSOC),$solicitudesOriginales,'Conserva todas las columnas preexistentes de solicitudes');
            $expect($legacy->query('SELECT origen_codigo FROM cliente_solicitud_ficha WHERE solicitud_id=1')->fetchColumn(),'CODIGO_EXISTENTE','Delta conserva código de ficha');
            $expect($despues['secuencias'],$antes['secuencias'],'Delta conserva secuencia');
            $legacy->exec($deltaCp);
            $expect(auditarEsquemaCp($legacy),$despues,'Segunda aplicación del delta es idempotente');
        } finally {
            $legacy = null;
            $server->exec('DROP DATABASE `' . $legacyName . '`');
        }
    }
    $pdo->exec('CREATE TABLE usuario (id BIGINT PRIMARY KEY,nombre VARCHAR(255),email VARCHAR(254),area VARCHAR(100),is_active INT)');
    $pdo->exec("INSERT INTO usuario VALUES (11,'Vendedor prueba','vendedor@example.test','PRODUCTOS_QUIMICOS',1),
        (12,'Otro vendedor','otro@example.test','TRATAMIENTO_AGUA',1),(13,'Vendedor adicional','adicional@example.test','QUIMICOS',1),
        (14,'Vendedor ventas','ventas@example.test','VENTAS',1)");
    $pdo->exec('CREATE TABLE usuario_vendedor (usuario_id BIGINT,cod_vendedor VARCHAR(30),tipo CHAR(1))');
    $pdo->exec("INSERT INTO usuario_vendedor VALUES (11,'246','P'),(11,'120','C'),(11,'311','S'),(12,'999','P'),(13,'100','C')");
    $pdo->exec('CREATE TABLE menu (id INTEGER NOT NULL PRIMARY KEY ' . ($mysql ? 'AUTO_INCREMENT' : 'AUTOINCREMENT') . ', codigo VARCHAR(80) UNIQUE,nombre VARCHAR(120),grupo VARCHAR(100),url VARCHAR(255),icono VARCHAR(50),orden INT,activo INT)');
    $pdo->exec('CREATE TABLE perfil (id INTEGER PRIMARY KEY,codigo VARCHAR(80) UNIQUE)');
    $pdo->exec("INSERT INTO perfil VALUES (1,'ventas'),(2,'cobranza'),(3,'administracion'),(4,'admin'),(5,'otro')");
    $pdo->exec('CREATE TABLE perfil_menu (perfil_id INTEGER,menu_id INTEGER,activo INTEGER,PRIMARY KEY (perfil_id,menu_id))');
    $migrations = dirname(__DIR__) . '/database/migrations/';
    $sql = file_get_contents($migrations . 'crear_solicitudes_clientes_prospectos.sql');
    $rechazoSql = file_get_contents($migrations . 'agregar_rechazo_apelacion_clientes.sql');
    $ciclosSql = file_get_contents($migrations . 'crear_ciclos_comerciales_clientes.sql');
    if ($mysql) {
        // Simula la primera migración ya instalada y verifica su actualización sin perder folios.
        $oldMain = explode(';',$sql)[0];
        $oldMain = str_replace("CASE WHEN estado IN", "CASE WHEN tipo='PROSPECTO' AND estado IN",$oldMain);
        $oldMain = str_replace('uq_cliente_solicitud_rut_activo (tipo,rut_activo)','uq_cliente_solicitud_rut_activo (rut_activo)',$oldMain);
        $oldMain = preg_replace('/\s*ficha_origen_activa BIGINT.*?STORED,/s','',$oldMain);
        $oldMain = preg_replace('/\s*UNIQUE KEY uq_cliente_ficha_origen_activo \(ficha_origen_activa\),/','',$oldMain);
        $pdo->exec($oldMain);
        $pdo->exec('CREATE TABLE cliente_solicitud_secuencia (anio SMALLINT NOT NULL PRIMARY KEY,ultimo BIGINT NOT NULL DEFAULT 0)');
        $pdo->exec('INSERT INTO cliente_solicitud_secuencia VALUES (' . (int)date('Y') . ',41)');
    }
    if (!$mysql) {
        $sql = preg_replace('/-- Actualización compatible.*?(?=CREATE TABLE IF NOT EXISTS cliente_solicitud_ficha)/s','',$sql);
        $sql = preg_replace('/-- Upgrade catálogo:.*?-- Fin upgrade catálogo\./s','',$sql);
        // SQLite define las columnas generadas al crear la tabla.
        preg_match_all("/'ALTER TABLE cliente_solicitud ADD COLUMN ([^']+)'/", $rechazoSql, $columnas);
        $sql = str_replace(' rut_activo VARCHAR', ' ' . implode(",\n ", $columnas[1]) . ",\n ciclo_comercial_id BIGINT NULL,\n rut_activo VARCHAR", $sql);
        $vigentes = "estado IN ('BORRADOR','PENDIENTE','EN_REVISION','OBSERVADA')";
        $sql = str_replace($vigentes, "($vigentes OR (estado='RECHAZADA' AND rechazo_definitivo=0))", $sql);
        $sql .= "\n" . explode('-- Inicio upgrade ciclo', $ciclosSql, 2)[0];
        $sql .= "\n" . substr($rechazoSql, strpos($rechazoSql, 'INSERT INTO cliente_solicitud_catalogo'));
        // Traduce únicamente dialecto DDL/UPSERT. Se prueban las columnas e índices del SQL versionado.
        $sql = str_replace('BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY','INTEGER PRIMARY KEY AUTOINCREMENT',$sql);
        $sql = preg_replace('/\bUNSIGNED\b/','',$sql);
        $sql = preg_replace('/ENUM\([^)]*\)/','TEXT',$sql);
        $sql = str_replace(' ON UPDATE CURRENT_TIMESTAMP','',$sql);
        $sql = preg_replace('/\) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;/',');',$sql);
        $sql = preg_replace('/UNIQUE KEY (\w+) (\([^)]*\))/','CONSTRAINT $1 UNIQUE $2',$sql);
        $sql = preg_replace('/,\s*KEY \w+ \([^)]*\)/','',$sql);
        $sql = str_replace('ON DUPLICATE KEY UPDATE id = id','ON CONFLICT(email) DO NOTHING',$sql);
        $sql = preg_replace('/ON DUPLICATE KEY UPDATE\s+nombre\s*=\s*VALUES\(nombre\),\s*grupo\s*=\s*VALUES\(grupo\),\s*url\s*=\s*VALUES\(url\),\s*icono\s*=\s*VALUES\(icono\),\s*orden\s*=\s*VALUES\(orden\),\s*activo\s*=\s*VALUES\(activo\)/',
            'ON CONFLICT(codigo) DO UPDATE SET nombre=excluded.nombre,grupo=excluded.grupo,url=excluded.url,icono=excluded.icono,orden=excluded.orden,activo=excluded.activo',$sql);
        $sql = str_replace('ON DUPLICATE KEY UPDATE menu_id=menu_id','WHERE 1 ON CONFLICT(perfil_id,menu_id) DO NOTHING',$sql);
        $sql = str_replace('ON DUPLICATE KEY UPDATE activo=VALUES(activo)','WHERE 1 ON CONFLICT(perfil_id,menu_id) DO UPDATE SET activo=excluded.activo',$sql);
    }
    $ejecutarSql = static function (string $script) use ($pdo): void {
        foreach (explode(';',$script) as $statement) if (trim($statement) !== '') $pdo->exec($statement);
    };
    $migrate = static function () use ($ejecutarSql,$sql,$mysql,$rechazoSql): void {
        $ejecutarSql($sql);
        if ($mysql) $ejecutarSql($rechazoSql);
    };
    $migrate();
    if ($mysql) {
        $ejecutarSql($ciclosSql);
        $precioSql = file_get_contents($migrations . '010_cp_precio_prospectos.sql');
        $ejecutarSql($precioSql);
        $ejecutarSql($precioSql);
    } else {
        $pdo->exec('ALTER TABLE cliente_solicitud ADD COLUMN tipo_precio VARCHAR(20) NULL');
    }
    if ($mysql) $expect((int)$pdo->query("SELECT ultimo FROM cliente_solicitud_secuencia WHERE tipo='PROSPECTO' AND anio=" . (int)date('Y'))->fetchColumn(),41,'Upgrade conserva secuencia PRO anterior');
    $pdo->exec("UPDATE cliente_solicitud_responsable SET recibe_correo=0 WHERE email='ptapia@texpro.cl'");
    $migrate();
    $expect((int)$pdo->query('SELECT COUNT(*) FROM menu')->fetchColumn(),2,'Menús no se duplican');
    $expect((int)$pdo->query('SELECT COUNT(*) FROM perfil_menu')->fetchColumn(),6,'Herencia de perfiles');
    $expect((int)$pdo->query('SELECT COUNT(*) FROM cliente_solicitud_responsable')->fetchColumn(),2,'Responsables iniciales');
    $expect((int)$pdo->query("SELECT recibe_correo FROM cliente_solicitud_responsable WHERE email='ptapia@texpro.cl'")->fetchColumn(),0,'Reejecución conserva configuración');
    $pdo->exec("UPDATE cliente_solicitud_responsable SET recibe_correo=1 WHERE email='ptapia@texpro.cl'");
    $db = new Database($pdo);
    $reloj = null;
    $ciclos = new ClienteCiclosService($db, clock: static function () use (&$reloj): DateTimeImmutable {
        return $reloj ?? new DateTimeImmutable();
    });
    $service = new ClienteSolicitudesService($db, $ciclos);
    $seller = ['id'=>11,'nombre'=>'Vendedor prueba','email'=>'vendedor@example.test','perfiles'=>[['codigo'=>'ventas']],'menus'=>[['codigo'=>'ventas_clientes_prospectos']]];
    $other = array_replace($seller,['id'=>12,'nombre'=>'Otro vendedor']);
    $collector = ['id'=>20,'nombre'=>'Cobranza prueba','perfiles'=>[['codigo'=>'cobranza']],'menus'=>[['codigo'=>'cobranza_clientes_prospectos']]];
    $admin = ['id'=>30,'nombre'=>'Administración prueba','perfiles'=>[['codigo'=>'administracion']],'menus'=>[['codigo'=>'ventas_clientes_prospectos'],['codigo'=>'cobranza_clientes_prospectos']]];
    $call = static fn(array $user,string $method,string $path,array $body=[],array $query=[]) => $service->route($user,$method,$path,$query,$body);
    $expect((int)$pdo->query('SELECT SUM(activo) FROM perfil_menu')->fetchColumn(),4,'Solo cuatro asociaciones iniciales activas');
    $expect((int)$pdo->query("SELECT COUNT(*) FROM menu WHERE nombre='Solicitudes C&P' AND activo=1 AND icono='handshake'")->fetchColumn(),2,'Ambos menús visibles y activos con nombre nuevo');
    $pdo->exec('CREATE TABLE usuario_perfil (usuario_id BIGINT,perfil_id BIGINT,activo INT)');
    $pdo->exec('CREATE TABLE usuario_menu (usuario_id BIGINT,menu_id BIGINT,activo INT)');
    $pdo->exec('ALTER TABLE perfil ADD COLUMN activo INT NOT NULL DEFAULT 1');
    $pdo->exec('INSERT INTO usuario_perfil VALUES (11,1,1),(20,2,1),(30,3,1),(31,4,1)');
    $authSource = file_get_contents(dirname(__DIR__).'/api/src/Services.php');
    $loadStart = strpos($authSource,'private function load_user_menus(');
    $loadSource = substr($authSource,$loadStart,strpos($authSource,'private function ensure_common_menus(',$loadStart)-$loadStart);
    preg_match_all('/fetchAll\(\s*\x27([^\x27]+)\x27\s*,\s*\[\$userId\]/s',$loadSource,$menuQueries);
    $effective = static function (int $id) use ($pdo,$menuQueries): array {
        $rows=[];
        foreach (array_slice($menuQueries[1],0,2) as $query) {$stmt=$pdo->prepare($query);$stmt->execute([$id]);$rows=array_merge($rows,$stmt->fetchAll(PDO::FETCH_ASSOC));}
        return $rows;
    };
    foreach ([30=>'administracion',31=>'admin'] as $userId=>$profile) {
        $authorized=['id'=>$userId,'perfiles'=>[$profile],'menus'=>$effective($userId)];
        $expect($call($authorized,'GET','/contexto')['ok'],true,$profile.' accede Ventas por perfil_menu');
        $withoutMenus = array_replace($authorized,['menus'=>[]]);
        $expect($call($withoutMenus,'GET','/contexto',[],['ambito'=>'gestion'])['ok'],true,$profile.' accede a gestión sin menús');
        $error(fn()=>$call($withoutMenus,'GET','/contexto'),403);
    }
    $expect(count($effective(11)),0,'Ventas sin herencia inicial');
    $expect(count($effective(20)),0,'Cobranza sin herencia inicial');
    $error(fn()=>$call(array_replace($seller,['menus'=>$effective(11)]),'GET','/contexto'),403);
    $error(fn()=>$call(array_replace($collector,['menus'=>$effective(20)]),'GET','/contexto',[],['ambito'=>'gestion']),403);
    // Simular el CRUD actual: la concesión por perfil debe sobrevivir otra migración.
    $pdo->exec('UPDATE perfil_menu SET activo=1 WHERE perfil_id IN (1,2)');
    $migrate();
    $expect($call(array_replace($seller,['menus'=>$effective(11)]),'GET','/contexto')['ok'],true,'CRUD perfil habilita Ventas');
    $expect($call(array_replace($collector,['menus'=>$effective(20)]),'GET','/contexto',[],['ambito'=>'gestion'])['ok'],true,'CRUD perfil habilita Cobranza');
    // Simular el upgrade del estado anterior, que sí concedía estos menús por defecto.
    $pdo->exec("UPDATE menu SET nombre='Clientes y Prospectos'");$migrate();
    $expect(count($effective(11)),0,'Upgrade retira herencia anterior de Ventas');
    $expect(count($effective(20)),0,'Upgrade retira herencia anterior de Cobranza');
    $pdo->exec("INSERT INTO usuario_menu SELECT 11,id,1 FROM menu WHERE codigo='ventas_clientes_prospectos'");
    $pdo->exec("INSERT INTO usuario_menu SELECT 20,id,1 FROM menu WHERE codigo='cobranza_clientes_prospectos'");
    $migrate();
    $expect($call(array_replace($seller,['menus'=>$effective(11)]),'GET','/contexto')['ok'],true,'usuario_menu concede Ventas y sobrevive migración');
    $expect($call(array_replace($collector,['menus'=>$effective(20)]),'GET','/contexto',[],['ambito'=>'gestion'])['ok'],true,'usuario_menu concede Cobranza y sobrevive migración');
    $expect((int)$pdo->query('SELECT SUM(activo) FROM perfil_menu')->fetchColumn(),4,'Acceso individual no activa herencia');
    $expect((int)$pdo->query('SELECT COUNT(*) FROM cliente_solicitud_catalogo')->fetchColumn(),21,'Tabla y seeds idempotentes');
    $expect((int)$pdo->query("SELECT COUNT(*) FROM cliente_solicitud_catalogo WHERE tipo='MOTIVO_RECHAZO'")->fetchColumn(),8,'Catálogo de rechazo presente');
    foreach (['ORIGEN'=>7,'RUBRO'=>5,'FORMA_PAGO'=>1] as $tipo=>$count) {
        $expect(count($call($seller,'GET','/catalogos',[],['tipo'=>$tipo])['catalogos']),$count,'Seeds ' . $tipo);
    }
    $cat = $call($admin,'POST','/catalogos',['tipo'=>'ORIGEN','nombre'=>'Árbol / Internet','orden'=>50])['catalogo'];
    $cid = (int)$cat['id'];
    $expect($cat['codigo'],'ARBOL_INTERNET','Genera código normalizado');
    $expect((int)$cat['creado_por'],30,'Auditoría creador');
    $expect($cat['creado_por_nombre'],$admin['nombre'],'Auditoría nombre');
    $collision = $call($admin,'POST','/catalogos',['tipo'=>'ORIGEN','nombre'=>'Árbol / Internet'])['catalogo'];
    $expect($collision['codigo']!==$cat['codigo'],true,'Resuelve colisión sin modificar código previo');
    $call($admin,'DELETE','/catalogos/' . $collision['id']);
    $edited = $call($admin,'PATCH',"/catalogos/$cid",['nombre'=>'Origen editado','orden'=>-1,'activo'=>false])['catalogo'];
    $expect($edited['codigo'],$cat['codigo'],'Código estable al editar nombre');
    $expect((int)$edited['orden'],-1,'Cambia orden');
    $expect(count($call($seller,'GET','/catalogos',[],['tipo'=>'ORIGEN'])['catalogos']),7,'Formulario solo activos');
    $expect(count($call($collector,'GET','/catalogos',[],['tipo'=>'ORIGEN'])['catalogos']),7,'Cobranza puede leer');
    $error(fn()=>$call($collector,'GET','/catalogos',[],['tipo'=>'ORIGEN','todos'=>1]),403);
    foreach ([$collector,$seller] as $denied) {
        $error(fn()=>$call($denied,'POST','/catalogos',['tipo'=>'ORIGEN','nombre'=>'No permitido']),403);
        $error(fn()=>$call($denied,'PATCH',"/catalogos/$cid",['activo'=>true]),403);
        $error(fn()=>$call($denied,'DELETE',"/catalogos/$cid"),403);
    }
    $error(fn()=>$call($admin,'POST','/catalogos',['tipo'=>'INVALIDO','nombre'=>'Test']),422);
    $error(fn()=>$call($admin,'PATCH',"/catalogos/$cid",['codigo'=>'OTRO']),422);
    $call(['id'=>31,'perfiles'=>['admin']],'PATCH',"/catalogos/$cid",['activo'=>true]);
    $expect($call($seller,'GET','/catalogos',[],['tipo'=>'ORIGEN'])['catalogos'][0]['codigo'],$cat['codigo'],'Activa y ordena por orden');
    $call($admin,'DELETE',"/catalogos/$cid");
    $expect(count($call($seller,'GET','/catalogos',[],['tipo'=>'ORIGEN'])['catalogos']),7,'Elimina no usado');
    $pdo->exec("UPDATE cliente_solicitud_catalogo SET nombre='Origen personalizado',activo=0 WHERE codigo='WHATSAPP' AND tipo='ORIGEN'");
    $migrate();
    $seed = $pdo->query("SELECT nombre,activo FROM cliente_solicitud_catalogo WHERE tipo='ORIGEN' AND codigo='WHATSAPP'")->fetch(PDO::FETCH_ASSOC);
    $expect($seed['nombre'],'Origen personalizado','Seed no renombra');$expect((int)$seed['activo'],0,'Seed no reactiva');
    $pdo->exec("UPDATE cliente_solicitud_catalogo SET nombre='WhatsApp',activo=1 WHERE codigo='WHATSAPP' AND tipo='ORIGEN'");
    foreach (['12.345.678-5','12345678-5','123456785'] as $rut) $expect(ClienteSolicitudesService::normalizarRut($rut),'123456785','Normaliza RUT');
    foreach (['14.156.064-6','141560646'] as $rut) $expect(ClienteSolicitudesService::normalizarRut($rut),'141560646','RUT solicitado válido');
    $error(fn()=>ClienteSolicitudesService::normalizarRut('14.156.064-5'),422);
    $error(fn()=>ClienteSolicitudesService::normalizarRut('141'),422);
    $expect(ClienteSolicitudesService::normalizarRut('1.000.005-k'),'1000005K','DV K');
    foreach (['12.345.678-9','abc123456785','0-0','1234567K5','12345678--5'] as $rut) $error(fn()=>ClienteSolicitudesService::normalizarRut($rut),422);
    $context = $call($seller,'GET','/contexto');
    $expect(count($context['vendedores']),3,'Todos los códigos');
    $expect($context['vendedores'][0]['tipo'],'P','Principal por defecto');
    $expect($call(array_replace($seller,['id'=>13]),'GET','/contexto')['vendedores'][0]['cod_vendedor'],'100','Sin principal selecciona primero');
    $error(fn()=>$call(['id'=>40,'perfiles'=>[]],'GET','/mis-solicitudes'),403);
    $error(fn()=>$call($collector,'POST','/prospectos',['codigo_vendedor'=>'246']),403);
    $error(fn()=>$call($seller,'GET','/gestion'),403);
    $error(fn()=>$call($seller,'GET','/resumen',[],['ambito'=>'gestion']),403);
    $error(fn()=>$call($seller,'POST','/prospectos',['codigo_vendedor'=>'999']),403);
    $draft = $call($seller,'POST','/prospectos',['codigo_vendedor'=>'120','usuario_vendedor_id'=>12,'estado'=>'COMPLETADA','correlativo'=>'PRO-FAKE']);
    $id = (int)$draft['solicitud']['id'];
    $expect($draft['solicitud']['estado'],'BORRADOR','Guarda borrador incompleto');
    $expect((int)$draft['solicitud']['usuario_vendedor_id'],11,'No permite suplantar creador');
    $expect($draft['solicitud']['correlativo'],null,'Borrador sin correlativo');
    $expect($draft['correo']['estado'],'no_aplica','Borrador no envía correo');
    $error(fn()=>$call($seller,'POST',"/prospectos/$id/enviar"),422);
    $body = ['codigo_vendedor'=>'311','rut_original'=>'12.345.678-5','razon_social'=>'Cliente de prueba','contacto_nombre'=>'Contacto',
        'contacto_email'=>'contacto@example.test','telefono'=>'+56 9 1111 1111','productos_interes'=>'Productos prueba','observacion_vendedor'=>'Inicial','tipo_precio'=>'Santiago'];
    $rutCiclo = ['rut'=>$body['rut_original']];
    $expect($call($seller,'GET','/validar-rut',[],$rutCiclo)['bloqueado'],false,'RUT disponible antes de la toma');
    $saved = $call($seller,'PATCH',"/prospectos/$id",$body);
    $expect($saved['solicitud']['codigo_vendedor'],'311','Código supervisor permitido');
    $cicloA = (int)$saved['solicitud']['ciclo_comercial_id'];
    $rutaLiberarA = "/ciclos/$cicloA/liberar";
    $expect($call($seller,'GET',"/ciclos/$cicloA")['ciclo']['estado'],'RESERVADO_BORRADOR','Vendedor A reserva el RUT como borrador');
    $expect($call($other,'GET','/validar-rut',[],$rutCiclo)['bloqueado'],true,'La reserva bloquea al otro vendedor');
    $sent = $call($seller,'POST',"/prospectos/$id/enviar");
    $correlativo = $sent['solicitud']['correlativo'];
    $expect((bool)preg_match('/^PRO-' . date('Y') . '-\d{5,}$/',$correlativo),true,'Correlativo anual');
    $expect($sent['solicitud']['estado'],'PENDIENTE','BORRADOR a PENDIENTE');
    $expect($sent['correo']['estado'],'omitido','Correo deshabilitado no rompe envío');
    $expect(!empty($sent['solicitud']['enviado_en']),true,'Fecha envío');
    $expect($call($seller,'GET',"/ciclos/$cicloA")['ciclo']['estado'],'EN_TRAMITE','Enviar conserva la reserva en trámite');
    $error(fn()=>$call($seller,'PATCH',"/prospectos/$id",$body),409);
    $error(fn()=>$call($seller,'POST',"/prospectos/$id/enviar"),409);
    foreach (["/prospectos/$id","/$id/historial"] as $path) $error(fn()=>$call($other,'GET',$path),404);
    $error(fn()=>$call($other,'PATCH',"/prospectos/$id",$body),404);
    $error(fn()=>$call($other,'POST',"/prospectos/$id/enviar"),404);
    $expect($call($other,'GET','/mis-solicitudes')['total'],0,'Vendedor no lista ajenos');
    $expect($call($collector,'GET','/gestion')['total'],1,'Cobranza ve global');
    $expect((int)$call($collector,'GET',"/prospectos/$id",[],['ambito'=>'gestion'])['solicitud']['id'],$id,'Detalle global autorizado');
    $error(fn()=>$call($seller,'POST',"/$id/revision"),403);
    $error(fn()=>$call($collector,'POST',"/$id/observar"),422);
    $error(fn()=>$call($collector,'POST',"/$id/completar"),422);
    $expect($call($collector,'POST',"/$id/revision")['solicitud']['estado'],'EN_REVISION','Inicia revisión');
    $error(fn()=>$call($collector,'POST',"/$id/revision"),409);
    $observed = $call($collector,'POST',"/$id/observar",['comentario'=>'Corregir contacto']);
    $expect($observed['solicitud']['estado'],'OBSERVADA','Observa');
    $expect($observed['correo']['estado'],'omitido','Observación sin correo real');
    $error(fn()=>$call($other,'POST','/prospectos',array_replace($body,['codigo_vendedor'=>'999'])),409);
    $resent = $call($seller,'POST',"/prospectos/$id/enviar",['contacto_nombre'=>'Contacto corregido']);
    $expect($resent['solicitud']['estado'],'PENDIENTE','OBSERVADA a PENDIENTE');
    $expect($resent['solicitud']['correlativo'],$correlativo,'Reenvío conserva correlativo');
    $expect($resent['solicitud']['tipo_precio'],'Santiago','Reenvío conserva el Precio guardado');
    $completed = $call($collector,'POST',"/$id/completar",['codigo_auxiliar_softland'=>'AUX-TEST']);
    $expect($completed['solicitud']['estado'],'COMPLETADA','Completar');
    $expect($completed['solicitud']['codigo_auxiliar_softland'],'AUX-TEST','CodAux histórico');
    $expect((int)$completed['solicitud']['procesado_por'],20,'Usuario procesador');
    $expect($completed['solicitud']['procesado_por_nombre'],'Cobranza prueba','Nombre procesador');
    $expect(!empty($completed['solicitud']['completado_en']),true,'Fecha completado');
    $expect($completed['correo']['estado'],'omitido','Completado sin correo real');
    $gestionA = $call($seller,'GET',"/ciclos/$cicloA")['ciclo'];
    $expect($gestionA['estado'],'EN_GESTION','Completar activa el ciclo comercial');
    $expect([$gestionA['tipo_area'],(int)$gestionA['dias_plazo_inicial'],(int)$gestionA['dias_extension']],['QUIMICOS',60,30],'Productos Químicos tiene plazos 60/30');
    $expect($gestionA['vence_inicial'],(new DateTimeImmutable($gestionA['inicio_gestion']))->modify('+60 days')->format('Y-m-d'),'Vencimiento inicial a 60 días');
    foreach ([13,14] as $userId) {
        $plazos = $ciclos->plazos($userId);
        $expect([$plazos['tipo_area'],(int)$plazos['dias_plazo_inicial'],(int)$plazos['dias_extension']],['QUIMICOS',60,30],
            'Alias de área química ' . $plazos['area']);
    }
    $error(fn()=>$call($collector,'POST',"/$id/observar",['comentario'=>'Otra']),409);
    $error(fn()=>$call($seller,'PATCH',"/prospectos/$id",$body),409);
    $history = $call($seller,'GET',"/$id/historial")['historial'];
    $expect(count($history),8,'Historial conserva cambios');
    $expect($history[5]['comentario'],'Corregir contacto','Comentario histórico');
    $expect(json_decode($history[6]['datos_evento'],true)['campos']['contacto_nombre'],'Contacto corregido','Datos de reenvío históricos');
    $expect(count($call($collector,'GET',"/$id/historial",[],['ambito'=>'gestion'])['historial']),8,'Cobranza consulta historial completo');
    $error(fn()=>$call($seller,'POST','/prospectos',$body + ['enviar'=>true]),409);
    $bodyB = array_replace($body,['codigo_vendedor'=>'999']);
    $error(fn()=>$call($other,'POST','/prospectos',$bodyB + ['enviar'=>true]),409);
    $validacionPropia = $call($seller,'GET','/validar-rut',[],$rutCiclo);
    $expect([$validacionPropia['bloqueado'],$validacionPropia['propio'],(int)$validacionPropia['solicitud']['id']],[true,true,$id],
        'Vendedor A recibe su solicitud existente en vez de otro alta');
    $error(fn()=>$call($seller,'POST',$rutaLiberarA,['comentario'=>'Intento de Ventas']),403);
    $otroRut = array_replace($body,['rut_original'=>'44444444-4']);
    $new = $call($seller,'POST','/prospectos',$otroRut + ['enviar'=>true]);
    $expect($new['solicitud']['correlativo'] !== $correlativo,true,'Correlativo no se reutiliza');
    $newId = (int)$new['solicitud']['id'];
    $error(fn()=>$call($seller,'POST','/prospectos',$otroRut),409);
    $call($collector,'POST',"/$newId/observar",['comentario'=>'Revisar']);
    $expect($call($seller,'PATCH',"/prospectos/$newId",['observacion_vendedor'=>'Guardado parcial'])['solicitud']['estado'],'BORRADOR','Observada permite guardar borrador');
    $expect($call($seller,'POST',"/prospectos/$newId/enviar")['solicitud']['correlativo'],$new['solicitud']['correlativo'],'Conserva correlativo tras guardar borrador');
    $expect($call($seller,'GET','/mis-solicitudes',[],['buscar'=>'123456785'])['total'],1,'Búsqueda RUT normalizado');
    $expect($call($collector,'GET','/gestion',[],['vendedor'=>12])['total'],0,'Filtro vendedor');
    $expect((int)$call($seller,'GET','/resumen')['resumen'][0]['total']>0,true,'Resumen vendedor');
    $error(fn()=>$call($collector,'GET','/responsables'),403);
    $error(fn()=>$call($collector,'POST','/responsables',['nombre'=>'No','email'=>'no@example.test']),403);
    $responsables = $call($admin,'GET','/responsables')['responsables'];
    $expect(count($responsables),2,'Admin lista responsables');
    $expect(count($service->destinatarios()),2,'Ambos destinatarios iniciales');
    $responsableId = (int)$responsables[0]['id'];
    $call($admin,'PATCH','/responsables/' . $responsableId,['recibe_correo'=>false]);
    $expect(count($service->destinatarios()),1,'Respeta recibe_correo');
    $call($admin,'PATCH','/responsables/' . $responsableId,['recibe_correo'=>true,'activo'=>false]);
    $expect(count($service->destinatarios()),1,'Respeta activo');
    $call($admin,'PATCH','/responsables/' . $responsableId,['activo'=>true,'recibe_prospecto'=>false]);
    $expect(count($service->destinatarios()),1,'Respeta recibe_prospecto');
    $call($admin,'POST','/responsables',['nombre'=>'Nuevo','email'=>'nuevo@example.test','recibe_prospecto'=>true,'recibe_correo'=>true,'recibe_ficha'=>true,'activo'=>true]);
    $expect(count($service->destinatarios()),2,'Alta responsable');
    $error(fn()=>$call($admin,'POST','/responsables',['nombre'=>'Duplicado','email'=>'nuevo@example.test']),409);
    $error(fn()=>$call($admin,'POST','/responsables',['nombre'=>'Inválido','email'=>'x']),422);
    $error(fn()=>$call($admin,'DELETE','/responsables/' . $responsableId),404);

    // Sin configurar la bandera también debe omitir correo, aunque Graph no tenga configuración.
    unset($_ENV['CLIENT_SOLICITUD_MAIL_ENABLED']); putenv('CLIENT_SOLICITUD_MAIL_ENABLED');
    $call($collector,'POST',"/$newId/observar",['comentario'=>'Correo omitido por defecto']);
    $expect($call($seller,'POST',"/prospectos/$newId/enviar")['correo']['estado'],'omitido','Correo apagado por defecto');
    foreach (['MAIL_TENANT_ID','MAIL_CLIENT_ID','MAIL_CLIENT_SECRET','MAIL_FROM_ADDRESS'] as $key) $_ENV[$key] = '';
    $_ENV['CLIENT_SOLICITUD_MAIL_ENABLED'] = 'true';
    $call($collector,'POST',"/$newId/observar",['comentario'=>'Prueba fallo controlado de correo']);
    $mailFailure = $call($seller,'POST',"/prospectos/$newId/enviar");
    $expect($mailFailure['solicitud']['estado'],'PENDIENTE','Fallo correo no revierte envío');
    $expect($mailFailure['correo']['estado'],'error','Fallo correo se informa');
    $_ENV['CLIENT_SOLICITUD_MAIL_ENABLED'] = 'false';
$_ENV['CLIENT_SOLICITUD_MAIL_TEST_MODE'] = 'false';
    require_once dirname(__DIR__) . '/api/src/Services.php';
    $recovery = new RecoveryService(new Database($pdo));
    $otpHtml = (new ReflectionMethod($recovery,'build_otp_html'))->invoke($recovery,'123456');
    $expect(str_contains($otpHtml,'123456'),true,'Recovery conserva plantilla OTP');
    $unsafeOtpHtml = (new ReflectionMethod($recovery,'build_otp_html'))->invoke($recovery,'<test>');
    $expect(str_contains($unsafeOtpHtml,'&lt;test&gt;'),true,'Recovery escapa OTP');
    $error(fn()=>(new ReflectionMethod($recovery,'send_otp'))->invoke($recovery,'test@example.test','123456'),500);
    // Ejecutar el send real con transporte sustituido: ninguna llamada HTTP ni correo.
    $graphSource=file_get_contents(dirname(__DIR__).'/api/src/GraphMailService.php');
    $graphSource=substr($graphSource,strpos($graphSource,'final class GraphMailService'));
    $graphSource=str_replace('final class GraphMailService','final class GraphMailErrorFixture',$graphSource);
    $graphSource=substr($graphSource,0,strpos($graphSource,'    private function httpPost('));
    $graphSource.= <<<'PHP'
    public static array $sentRecipients=[];
    private function httpPost(string $url,string $body,array $headers): array {
        if (str_contains($url,'/token')) return ['status'=>200,'body'=>'{"access_token":"TOKEN_FICTICIO"}'];
        self::$sentRecipients=json_decode($body,true)['message']['toRecipients'];
        return ['status'=>503,'body'=>'FALLO_SIMULADO'];
    }
}
PHP;
    eval($graphSource);
    foreach (['MAIL_TENANT_ID','MAIL_CLIENT_ID','MAIL_CLIENT_SECRET','MAIL_FROM_ADDRESS'] as $key) $_ENV[$key]='LOCAL_FIXTURE';
    $_ENV['CLIENT_SOLICITUD_MAIL_TEST_MODE']='true';
    try {
        $error(fn()=>(new GraphMailErrorFixture())->send(['test@example.test'],'OTP ficticio',$otpHtml),500);
        $expect(GraphMailErrorFixture::$sentRecipients,[['emailAddress'=>['address'=>'test@example.test']]],'Transporte conserva destinatario aunque C&P esté en modo TEST');
    } finally {
        foreach (['MAIL_TENANT_ID','MAIL_CLIENT_ID','MAIL_CLIENT_SECRET','MAIL_FROM_ADDRESS'] as $key) $_ENV[$key]='';
        $_ENV['CLIENT_SOLICITUD_MAIL_TEST_MODE']='false';
    }
    require_once dirname(__DIR__) . '/src/modulo/varios/login/return-url.php';
    foreach (['ventas','cobranza'] as $area) {
        $return = '/src/modulo/' . $area . '/clientes-prospectos/index.html?solicitud=123';
        $expect(clientes_prospectos_return_url($return),$return,'Login conserva enlace original de solicitud');
    }
    foreach (['https://example.test/','//example.test/','/\\example.test/',"/src/modulo/ventas/clientes-prospectos/index.html\r\nX:1",'/src/modulo/ventas/clientes-prospectos/index.html?x=</script>','/api/auth/logout',[]] as $return) {
        $expect(clientes_prospectos_return_url($return),'','Login rechaza retorno externo o inválido');
    }
    // Ejecuta la pantalla PHP real con una respuesta de autenticación ficticia y sin bootstrap/.env.
    $loginSource = file_get_contents(dirname(__DIR__) . '/src/modulo/varios/login/index.php');
    $fakeAuth = <<<'PHP'
final class Database {}
final class AuthService {
    public function __construct($db) {}
    public function login($user,$password) { return ['token'=>'TOKEN_FICTICIO','user'=>['area'=>'','vendedores'=>[['cod_vendedor'=>'246','tipo'=>'P']],'perfiles'=>[['codigo'=>'ventas']],'menus'=>[['url'=>'/src/modulo/ventas/clientes-prospectos/index.html','orden'=>-100],['url'=>'/src/modulo/ventas/dashboard/index.html','orden'=>99]]]]; }
}
function set_auth_cookie($token) {}
function clear_auth_cookie() {}
PHP;
    $loginSource = str_replace("require_once __DIR__ . '/../../../../api/bootstrap.php';",$fakeAuth,$loginSource);
    $loginSource = str_replace("require_once __DIR__ . '/return-url.php';",'require_once ' . var_export(dirname(__DIR__) . '/src/modulo/varios/login/return-url.php',true) . ';',$loginSource);
    foreach ([
        '',
        '/src/modulo/ventas/clientes-prospectos/index.html?solicitud=123',
        '/src/modulo/cobranza/clientes-prospectos/index.html?solicitud=456',
        'https://example.test/', '/src/modulo/ventas/clientes-prospectos/index.html?x=</script>',
    ] as $return) {
        $fixture = tempnam(sys_get_temp_dir(),'gicotex-login-');
        try {
            $setup = '$_SERVER["REQUEST_METHOD"]="POST"; $_GET=[]; $_POST=' . var_export(['usuario'=>'FICTICIO','password'=>'FICTICIO','returnUrl'=>$return],true) . ';';
            file_put_contents($fixture,str_replace('declare(strict_types=1);','declare(strict_types=1);' . $setup,$loginSource));
            $pipes = [];
            $child = proc_open([PHP_BINARY,$fixture],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
            if (!is_resource($child)) throw new RuntimeException('No se pudo iniciar fixture de login.');
            fclose($pipes[0]);$html = stream_get_contents($pipes[1]);$stderr = stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);
            $expect(proc_close($child),0,'Login PHP renderiza sin errores: ' . $stderr);
            if (!preg_match('/const payload = (.*?);/s',$html,$match)) throw new RuntimeException('Login no generó payload.');
            $payload = json_decode($match[1],true,512,JSON_THROW_ON_ERROR);
            $expect($payload['redirect'],clientes_prospectos_return_url($return) ?: '/src/modulo/ventas/dashboard/index.html','Login exitoso vuelve al enlace original o al destino habitual seguro');
        } finally { if (is_file($fixture)) unlink($fixture); }
    }
    // Probar el resolver real sin ejecutar el bootstrap ni autenticar usuarios reales.
    $functions = substr($loginSource,strpos($loginSource,'function normalize_login_area('));
    $functions = substr($functions,0,strpos($functions,'$authService ='));
    eval($functions);
    $salesDashboard=['url'=>'/src/modulo/ventas/dashboard/index.html','orden'=>999];
    $cpMenu=['url'=>'/src/modulo/ventas/clientes-prospectos/index.html','orden'=>-999];
    foreach (['','ventas','Vendedores','Comercial'] as $area) {
        $expect(resolve_login_route(['area'=>$area,'vendedores'=>[['cod_vendedor'=>'246']],'menus'=>[$cpMenu,$salesDashboard]]),$salesDashboard['url'],'Login vendedor prioriza Dashboard con área '.$area);
    }
    foreach (['gerencia'=>'/src/modulo/gerencia/dashboard-comercial/index.html','produccion'=>'/src/modulo/produccion/produccion/index.html','rrhh'=>'/src/modulo/rrhh/rrhh/index.html','cobranza'=>'/src/modulo/contabilidad/contabilidad/index.html','administracion'=>'/src/modulo/admin/admin/index.html'] as $area=>$url) {
        $expect(resolve_login_route(['area'=>$area,'menus'=>[$cpMenu,$salesDashboard,['url'=>$url,'orden'=>1000]]]),$url,'Conserva destino de '.$area);
        $expect(resolve_login_route(['area'=>$area,'menus'=>[$cpMenu,$salesDashboard]]),$cpMenu['url'],'Conserva fallback sin menú preferido de '.$area);
    }
    $expect(resolve_login_route(['area'=>'desconocida','menus'=>[$cpMenu]]),$cpMenu['url'],'Sin Dashboard conserva fallback previo');
    $expect(resolve_login_route(['menus'=>[]]),'/src/modulo/varios/sin-acceso/index.html','Sin menús conserva sin acceso');
    $supportDashboard=['url'=>'/src/modulo/soporte-ti/dashboard/index.html','orden'=>1];
    foreach ([[],[['cod_vendedor'=>' ']]] as $codes) {
        $expect(resolve_login_route(['area'=>'soporte-ti','perfiles'=>[['codigo'=>'soporte-ti']],'vendedores'=>$codes,'menus'=>[$supportDashboard,$salesDashboard]]),$supportDashboard['url'],'Soporte sin código vendedor conserva su inicio aunque tenga acceso a Ventas');
    }
    $expect(resolve_login_route(['area'=>'soporte-ti','vendedores'=>[['cod_vendedor'=>'246']],'menus'=>[$supportDashboard,$salesDashboard]]),$salesDashboard['url'],'Código asociado identifica vendedor real');
    $expect($pdo->inTransaction(),false,'Transacciones cerradas');
    // Ficha 1:1 y permisos efectivos de ambos menús.
    $error(fn()=>$call(array_replace($seller,['menus'=>[]]),'GET','/mis-solicitudes'),403);
    $direct = array_replace($collector,['perfiles'=>[]]);
    $expect($call($direct,'GET','/gestion')['total'],2,'usuario_menu Cobranza sin perfil');
    $error(fn()=>$call(array_replace($direct,['menus'=>[['codigo'=>'cobranza_clientes_prospectos','activo'=>false]]]),'GET','/gestion'),403);
    $expect($call(array_replace($seller,['perfiles'=>[]]),'GET','/mis-solicitudes')['total'],2,'usuario_menu Ventas sin perfil');
    $fichaInput = [];
    foreach (ClienteSolicitudesService::FICHA as $key=>$spec) {
        $format = $spec[3] ?? null;
        $fichaInput[$key] = is_array($format) ? $format[0] : ($format === 'email' ? 'test@example.test' : ($format === 'url' ? 'https://example.test' : ($spec[2] ? 'Prueba' : '')));
    }
    $fichaInput = array_replace($fichaInput,['origen_canal'=>'GOOGLE_INTERNET','rubro'=>'METALURGICA','forma_pago'=>'CONTADO']);
    $beforePreview = (int)$pdo->query('SELECT COUNT(*) FROM cliente_solicitud')->fetchColumn();
    $lookup = $call($seller,'GET','/fichas/buscar-rut',[],['rut'=>'123456785']);
    $expect((int)$lookup['prospecto_completado']['id'],$id,'Detecta Prospecto completado propio');
    $expect($lookup['existe_activa'],false,'Sin Ficha activa antes de crear');
    $expect((int)$pdo->query('SELECT COUNT(*) FROM cliente_solicitud')->fetchColumn(),$beforePreview,'Consultar/precargar no crea solicitud');
    $error(fn()=>$call($collector,'GET','/fichas/buscar-rut',[],['rut'=>'123456785']),403);
    $derived = $call($seller,'POST','/fichas',['solicitud_origen_id'=>$id]);
    $fid = (int)$derived['solicitud']['id'];
    $expect($derived['solicitud']['tipo'],'FICHA','Crea Ficha desde Prospecto');
    $expect((int)$derived['solicitud']['solicitud_origen_id'],$id,'Origen histórico');
    foreach (['rut_original','razon_social','contacto_nombre','contacto_email','telefono','productos_interes','codigo_vendedor','vendedor_nombre','codigo_auxiliar_softland'] as $key) {
        $expect($derived['solicitud'][$key],$completed['solicitud'][$key],'Precarga ' . $key);
    }
    foreach (['encargado_compras'=>'contacto_nombre','email_compras'=>'contacto_email','telefono_compras'=>'telefono','linea_productos'=>'productos_interes'] as $key=>$sourceKey) $expect($derived['solicitud']['ficha'][$key],$completed['solicitud'][$sourceKey],'Precarga de Ficha: ' . $key);
    $expect($derived['solicitud']['correlativo'],null,'Borrador Ficha sin correlativo');
    $error(fn()=>$call($seller,'POST','/fichas',['solicitud_origen_id'=>$id]),409);
    $lookup = $call($seller,'GET','/fichas/buscar-rut',[],['rut'=>'123456785']);
    $expect((int)$lookup['solicitud']['id'],$fid,'Devuelve Ficha activa propia para abrir');
    $otherLookup = $call($other,'GET','/fichas/buscar-rut',[],['rut'=>'123456785']);
    $expect($otherLookup['existe_activa'],true,'Detecta duplicado global');
    $expect($otherLookup['solicitud'],null,'No expone ID ni detalle de Ficha ajena');
    $expect($otherLookup['prospecto_completado'],null,'No expone origen ajeno');
    try {
        $pdo->exec("INSERT INTO cliente_solicitud (tipo,estado,usuario_vendedor_id,vendedor_nombre,vendedor_email,codigo_vendedor,solicitud_origen_id,rut_normalizado) VALUES ('FICHA','BORRADOR',11,'TEST','test@example.test','246',$id,'222222222')");
        throw new RuntimeException('El índice de origen debió impedir el duplicado.');
    } catch (PDOException $e) { $expect(str_contains($e->getMessage(),'ficha_origen'),true,'MySQL/SQLite protege origen incluso con otro RUT'); }
    $error(fn()=>$call($other,'POST','/fichas',['solicitud_origen_id'=>$id]),404);
    $error(fn()=>$call($seller,'POST','/fichas',['solicitud_origen_id'=>$newId]),409);
    $error(fn()=>$call($seller,'PATCH',"/fichas/$fid",['rut_original'=>'11111111-1']),422);
    $error(fn()=>$call($seller,'PATCH',"/fichas/$fid",['ficha'=>['observacion_cobranza'=>'Suplantación']]),403);
    $error(fn()=>$call($seller,'POST',"/fichas/$fid/enviar"),422);
    $error(fn()=>$call($seller,'PATCH',"/fichas/$fid",['codigo_vendedor'=>'999','ficha'=>$fichaInput]),403);
    $call($seller,'PATCH',"/fichas/$fid",['codigo_vendedor'=>'120','ficha'=>array_replace($fichaInput,['direccion_despacho'=>''])]);
    $error(fn()=>$call($seller,'POST',"/fichas/$fid/enviar"),422);
    $call($seller,'PATCH',"/fichas/$fid",['ficha'=>$fichaInput]);
    $fsent = $call($seller,'POST',"/fichas/$fid/enviar");
    $expect($fsent['solicitud']['correlativo'],'CLI-' . date('Y') . '-00001','Secuencia CLI independiente');
    $expect($fsent['solicitud']['ficha']['giro'],'Prueba','Guarda campos de cliente');
    $expect($fsent['solicitud']['codigo_vendedor'],'120','Ficha permite cambiar a otro código propio');
    $expect($fsent['solicitud']['ficha']['telefono_compras'],'','Teléfono compras opcional');
    $expect((int)$fsent['solicitud']['ciclo_comercial_id'],(int)$completed['solicitud']['ciclo_comercial_id'],'Ficha y Prospecto comparten el ciclo vigente');
    $error(fn()=>$call($seller,'POST','/fichas',$body+['ficha'=>$fichaInput]),409);
    $error(fn()=>$call($other,'GET',"/fichas/$fid"),404);
    $error(fn()=>$call($other,'PATCH',"/fichas/$fid",['ficha'=>$fichaInput]),404);
    $error(fn()=>$call($collector,'POST',"/$fid/observar"),422);
    $call($collector,'POST',"/$fid/revision");
    $call($collector,'POST',"/$fid/observar",['comentario'=>'Corregir giro']);
    $call($seller,'PATCH',"/fichas/$fid",['ficha'=>['giro'=>'Giro corregido']]);
    $fresent = $call($seller,'POST',"/fichas/$fid/enviar");
    $expect($fresent['solicitud']['correlativo'],$fsent['solicitud']['correlativo'],'Reenvía Ficha con mismo correlativo');
    $error(fn()=>$call($collector,'POST',"/$fid/completar"),422);
    $error(fn()=>$call($collector,'POST',"/$fid/completar",['codigo_auxiliar_softland'=>'AUX-FICHA']),422);
    $fcompleted = $call($collector,'POST',"/$fid/completar",['codigo_auxiliar_softland'=>'AUX-TEST','ficha_interna'=>[
        'cliente_clasificacion_interna'=>'Cliente Nuevo','ultima_compra'=>'2026-10-20','mes_creacion'=>'2026-11',
        'correlativo_interno'=>'LOCAL-1','observacion_cobranza'=>'Validación local']]);
    $expect($fcompleted['solicitud']['estado'],'COMPLETADA','Completa Ficha');
    $expect($fcompleted['solicitud']['ficha']['observacion_cobranza'],'Validación local','Guarda campos internos');
    $expect(isset($call($seller,'GET',"/fichas/$fid")['solicitud']['ficha']['observacion_cobranza']),false,'Datos internos ocultos para Ventas');
    $expect(str_contains(json_encode($call($seller,'GET',"/$fid/historial")),'Validación local'),false,'Historial vendedor oculta campos internos');
    $expect((int)$pdo->query("SELECT COUNT(*) FROM cliente_solicitud_historial WHERE solicitud_id=$fid AND accion='FICHA_CREADA_DESDE_PROSPECTO'")->fetchColumn(),1,'Historial de origen');
    foreach (['FICHA_BORRADOR_CREADA','FICHA_BORRADOR_ACTUALIZADA','FICHA_ENVIADA','REENVIADA','COMPLETADA'] as $action) {
        $stmt=$pdo->prepare('SELECT COUNT(*) FROM cliente_solicitud_historial WHERE solicitud_id=? AND accion=?');$stmt->execute([$fid,$action]);
        $expect((int)$stmt->fetchColumn()>0,true,'Historial ' . $action);
    }
    $directBody = array_replace($body,['rut_original'=>'11111111-1','ficha'=>$fichaInput]);
    foreach (['contacto_nombre','contacto_email','telefono','productos_interes'] as $key) unset($directBody[$key]);
    $directFicha = $call($seller,'POST','/fichas',$directBody);
    $did = (int)$directFicha['solicitud']['id'];
    $expect($directFicha['solicitud']['solicitud_origen_id'],null,'Ficha directa sin origen');
    $expect($directFicha['solicitud']['contacto_nombre'],$fichaInput['encargado_compras'],'Ficha directa usa contacto de compras');
    $error(fn()=>$call($seller,'POST','/fichas',$directBody),409);
    $error(fn()=>$call($seller,'POST',"/fichas/$did/enviar",['ficha'=>['rubro'=>'Otros','rubro_otro'=>'']]),422);
    $directSent = $call($seller,'POST',"/fichas/$did/enviar",['ficha'=>['rubro'=>'Otros','rubro_otro'=>'Textil']]);
    $expect($directSent['solicitud']['correlativo'],'CLI-' . date('Y') . '-00002','Segundo correlativo CLI');
    $expect($call($collector,'GET','/gestion',[],['tipo'=>'FICHA'])['total'],2,'Filtro tipo Ficha');
    $expect($call($seller,'GET','/mis-solicitudes',[],['tipo'=>'PROSPECTO'])['total'],2,'Filtro tipo Prospecto');
    $listed = $call($seller,'GET','/mis-solicitudes',[],['tipo'=>'FICHA'])['solicitudes'];
    $derivedListed = array_values(array_filter($listed,static fn($item)=>(int)$item['id']===$fid))[0];
    $expect($derivedListed['origen_correlativo'],$correlativo,'Listado muestra origen PRO');
    $again = $call($seller,'POST','/fichas',['solicitud_origen_id'=>$id]);
    $expect($again['solicitud']['estado'],'BORRADOR','Puede derivar otra Ficha tras completar la anterior');
    $usedOrigin = $pdo->query("SELECT id FROM cliente_solicitud_catalogo WHERE tipo='ORIGEN' AND codigo='GOOGLE_INTERNET'")->fetchColumn();
    $call($admin,'PATCH','/catalogos/'.$usedOrigin,['nombre'=>'Google Ads / Internet','activo'=>false]);
    $snapshot = $call($seller,'GET',"/fichas/$fid")['solicitud']['ficha'];
    $expect($snapshot['origen_codigo'],'GOOGLE_INTERNET','Referencia estable');
    $expect($snapshot['origen_canal'],'Google / Internet','Snapshot preservado al renombrar');
    $error(fn()=>$call($admin,'DELETE','/catalogos/'.$usedOrigin),409);
    $error(fn()=>$call($seller,'PATCH','/fichas/'.$again['solicitud']['id'],['ficha'=>['origen_canal'=>'GOOGLE_INTERNET']]),422);
    $call($admin,'PATCH','/catalogos/'.$usedOrigin,['activo'=>true]);
    // Reejecutar migración conserva exactamente los textos de una ficha antigua.
    $legacyId = (int)$again['solicitud']['id'];
    $pdo->exec("UPDATE cliente_solicitud_ficha SET origen_canal='Canal antiguo libre',rubro='Metalúrgica',forma_pago='CONTADO',origen_codigo=NULL,rubro_codigo=NULL,forma_pago_codigo=NULL WHERE solicitud_id=$legacyId");
    $migrate();
    $legacy = $call($seller,'GET',"/fichas/$legacyId")['solicitud']['ficha'];
    foreach (['origen_canal'=>'Canal antiguo libre','rubro'=>'Metalúrgica','forma_pago'=>'CONTADO','rubro_codigo'=>'METALURGICA','forma_pago_codigo'=>'CONTADO'] as $key=>$value) $expect($legacy[$key],$value,'Migración conserva/completa '.$key);
    $expect($legacy['origen_codigo'],null,'No inventa referencia para texto desconocido');
    $resaved = $call($seller,'PATCH',"/fichas/$legacyId",['ficha'=>['giro'=>'Editado']])['solicitud']['ficha'];
    $expect($resaved['origen_canal'],'Canal antiguo libre','Editar ficha antigua conserva origen');
    $usageCat = $call($admin,'POST','/catalogos',['tipo'=>'ORIGEN','nombre'=>'Uso permanente'])['catalogo'];
    $call($seller,'PATCH',"/fichas/$legacyId",['ficha'=>['origen_canal'=>$usageCat['codigo']]]);
    $call($seller,'PATCH',"/fichas/$legacyId",['ficha'=>['origen_canal'=>'WHATSAPP']]);
    $error(fn()=>$call($admin,'DELETE','/catalogos/'.$usageCat['id']),409);
    $allOrigins = $call($admin,'GET','/catalogos',[],['tipo'=>'ORIGEN','todos'=>1])['catalogos'];
    $usedRow = array_values(array_filter($allOrigins,fn($r)=>$r['id']===$usageCat['id']))[0];
    $expect((int)$usedRow['puede_eliminar'],0,'Uso anterior sigue impidiendo eliminar tras cambiar selección');
    // Snapshots de los tres catálogos sobreviven renombres y una edición posterior de ficha.
    $historicalDraft = $call($seller,'PATCH',"/fichas/$legacyId",['ficha'=>['origen_canal'=>'GOOGLE_INTERNET','rubro'=>'METALURGICA','forma_pago'=>'CONTADO']])['solicitud']['ficha'];
    foreach (['ORIGEN'=>['origen_canal','origen_codigo'],'RUBRO'=>['rubro','rubro_codigo'],'FORMA_PAGO'=>['forma_pago','forma_pago_codigo']] as $tipo=>[$field,$codeField]) {
        $catalogId = $pdo->query("SELECT id FROM cliente_solicitud_catalogo WHERE tipo='$tipo' AND codigo='".$historicalDraft[$codeField]."'")->fetchColumn();
        $call($admin,'PATCH','/catalogos/'.$catalogId,['nombre'=>'Nombre nuevo '.$tipo,'activo'=>false]);
        $error(fn()=>$call($admin,'DELETE','/catalogos/'.$catalogId),409);
        $unchanged = $call($seller,'PATCH',"/fichas/$legacyId",['ficha'=>[$field=>$historicalDraft[$codeField]]])['solicitud']['ficha'];
        $expect($unchanged[$field],$historicalDraft[$field],'Snapshot intacto '.$tipo);
        $expect($unchanged[$codeField],$historicalDraft[$codeField],'Referencia intacta '.$tipo);
        $call($admin,'PATCH','/catalogos/'.$catalogId,['nombre'=>$historicalDraft[$field],'activo'=>true]);
    }
    $othersId = $pdo->query("SELECT id FROM cliente_solicitud_catalogo WHERE tipo='RUBRO' AND codigo='OTROS'")->fetchColumn();
    $call($admin,'PATCH','/catalogos/'.$othersId,['nombre'=>'Otro sector']);
    $error(fn()=>$call($seller,'POST',"/fichas/$legacyId/enviar",['ficha'=>array_replace($fichaInput,['rubro'=>'OTROS','rubro_otro'=>''])]),422);
    $call($admin,'PATCH','/catalogos/'.$othersId,['nombre'=>'Otros']);
    $a = $call($admin,'POST','/catalogos',['tipo'=>'RUBRO','nombre'=>'AAA orden','orden'=>-50])['catalogo'];
    $z = $call($admin,'POST','/catalogos',['tipo'=>'RUBRO','nombre'=>'ZZZ orden','orden'=>-50])['catalogo'];
    $ordered = $call($seller,'GET','/catalogos',[],['tipo'=>'RUBRO'])['catalogos'];
    $expect(array_column(array_slice($ordered,0,2),'codigo'),[$a['codigo'],$z['codigo']],'Orden por orden y nombre');
    $call($admin,'DELETE','/catalogos/'.$a['id']);$call($admin,'DELETE','/catalogos/'.$z['id']);
    $call($admin,'PATCH','/responsables/' . $responsableId,['activo'=>true,'recibe_correo'=>true,'recibe_ficha'=>false,'recibe_prospecto'=>true]);
    $expect(count($service->destinatarios('FICHA')),2,'Respeta recibe_ficha');
    $_ENV['CLIENT_SOLICITUD_MAIL_TEST_MODE'] = 'true';
    $_ENV['CLIENT_SOLICITUD_MAIL_TEST_RECIPIENT'] = 'arivera@texpro.cl';
    foreach ([$completed['solicitud'],$fcompleted['solicitud']] as $mailRow) foreach (['enviar','observar','completar'] as $event) {
        $mail = $service->prepararCorreo($mailRow,$event);
        $expect($mail['destinatarios'],['arivera@texpro.cl'],'TEST fuerza destinatario único');
        $expect(str_starts_with($mail['asunto'],'[LOCAL TEST] '),true,'Asunto LOCAL TEST');
        $expect(str_contains($mail['html'],'Destinatario lógico original:'),true,'Incluye destino lógico');
        $expect(count($mail['destinatarios_logicos'])>0,true,'Conserva destinatarios lógicos');
    }
    $_ENV['CLIENT_SOLICITUD_MAIL_TEST_RECIPIENT'] = 'otro@example.test';
    $error(fn()=>$service->prepararCorreo($completed['solicitud'],'enviar'),422);
    $_ENV['CLIENT_SOLICITUD_MAIL_TEST_MODE'] = 'false';
    $preservedPros = $pdo->query("SELECT id,correlativo,estado,rut_normalizado FROM cliente_solicitud WHERE tipo='PROSPECTO' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
    $preservedHistory = $pdo->query("SELECT h.* FROM cliente_solicitud_historial h JOIN cliente_solicitud s ON s.id=h.solicitud_id WHERE s.tipo='PROSPECTO' ORDER BY h.id")->fetchAll(PDO::FETCH_ASSOC);
    $migrate();
    $expect($pdo->query("SELECT id,correlativo,estado,rut_normalizado FROM cliente_solicitud WHERE tipo='PROSPECTO' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC),$preservedPros,'Reaplicar migración conserva Prospectos y correlativos');
    $expect($pdo->query("SELECT h.* FROM cliente_solicitud_historial h JOIN cliente_solicitud s ON s.id=h.solicitud_id WHERE s.tipo='PROSPECTO' ORDER BY h.id")->fetchAll(PDO::FETCH_ASSOC),$preservedHistory,'Reaplicar migración conserva historial de Prospectos');
    $leerHistorial = static function (int $ciclo) use ($pdo): array {
        $stmt = $pdo->prepare('SELECT * FROM cliente_ciclo_historial WHERE ciclo_id=? ORDER BY id');
        $stmt->execute([$ciclo]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    };
    $historialA = $leerHistorial($cicloA);
    $expect($gestionA['dias_restantes']>0,true,'Cobranzas libera antes del vencimiento inicial');
    $error(fn()=>$call($collector,'POST',$rutaLiberarA,['comentario'=>'  ']),422);
    $comentarioA = 'Liberación temprana solicitada a Cobranzas';
    $liberadoA = $call($collector,'POST',$rutaLiberarA,['comentario'=>$comentarioA])['ciclo'];
    $expect([$liberadoA['estado'],$liberadoA['liberado_motivo'],$liberadoA['liberado_comentario']],
        ['LIBERADO','LIBERACION_MANUAL',$comentarioA],'Cobranzas libera y conserva motivo y comentario');
    $expect(!empty($liberadoA['liberado_en']),true,'Fecha de liberación registrada');
    $historialLiberado = $leerHistorial($cicloA);
    $eventoA = array_pop($historialLiberado);
    $expect($historialLiberado,$historialA,'Liberar conserva los eventos previos');
    $expect([$eventoA['accion'],$eventoA['estado_anterior'],$eventoA['estado_nuevo'],(int)$eventoA['usuario_id'],$eventoA['comentario']],
        ['LIBERACION_MANUAL','EN_GESTION','LIBERADO',20,$comentarioA],'Libera con transición, operador y comentario auditados');
    $expect($call($seller,'GET',"/prospectos/$id")['solicitud']['estado'],'COMPLETADA','Liberar conserva el Prospecto original completado');
    $expect($call($seller,'GET',"/$id/historial")['historial'],$history,'Liberar conserva el historial del Prospecto completado');
    $expect($call($other,'GET','/validar-rut',[],$rutCiclo)['bloqueado'],false,'La liberación vuelve a dejar disponible el RUT');
    $tomaB = $call($other,'POST','/prospectos',$bodyB + ['enviar'=>true])['solicitud'];
    $cicloB = (int)$tomaB['ciclo_comercial_id'];
    $expect($cicloB!==$cicloA,true,'Vendedor B toma el mismo RUT con un ciclo nuevo');
    $expect((int)$tomaB['usuario_vendedor_id'],12,'La solicitud pertenece al vendedor B');
    $expect((int)$call($other,'GET',"/ciclos/$cicloB")['ciclo']['ciclo_anterior_id'],$cicloA,'El nuevo ciclo referencia al anterior');
    $error(fn()=>$call($seller,'POST','/prospectos',$body),409);
    $call($collector,'POST','/' . $tomaB['id'] . '/completar',['codigo_auxiliar_softland'=>'AUX-TEST']);
    $gestionB = $call($other,'GET',"/ciclos/$cicloB")['ciclo'];
    $expect([$gestionB['tipo_area'],(int)$gestionB['dias_plazo_inicial'],(int)$gestionB['dias_extension']],['TRAT_AGUA',120,60],
        'Tratamiento Agua tiene plazos 120/60');
    $expect($gestionB['vence_inicial'],(new DateTimeImmutable($gestionB['inicio_gestion']))->modify('+120 days')->format('Y-m-d'),
        'Vencimiento inicial a 120 días');
    $pdo->prepare('UPDATE cliente_ciclo_comercial SET cotizaciones_count=1 WHERE id=?')->execute([$cicloB]);
    $vence = new DateTimeImmutable($gestionB['vence_inicial']);
    $reloj = $vence->modify('-5 days');
    $extension = $call($other,'POST',"/ciclos/$cicloB/extender")['ciclo'];
    $expect([$extension['estado'],$extension['vence_extension']],['EXTENDIDO',$vence->modify('+60 days')->format('Y-m-d')],
        'Extensión de 60 días desde el vencimiento inicial');
    $error(fn()=>$call($other,'POST',"/ciclos/$cicloB/extender"),409);
    $adminPuro = array_replace($admin,['menus'=>[]]);
    $ambitoGestion = ['ambito'=>'gestion'];
    $solicitudCicloB = (int)$call($other,'GET',"/ciclos/$cicloB")['ciclo']['solicitud_origen_id'];
    $rutasGestion = ['/contexto','/gestion','/resumen',"/prospectos/$solicitudCicloB","/$solicitudCicloB/historial",'/ciclos','/ciclos/resumen',"/ciclos/$cicloB","/ciclos/$cicloB/historial"];
    foreach ($rutasGestion as $path) {
        foreach ([$adminPuro,$collector] as $operator) {
            $expect($call($operator,'GET',$path,[],$ambitoGestion)['ok'],true,$operator['nombre'].' accede a '.$path);
        }
        $error(fn()=>$call($seller,'GET',$path,[],$ambitoGestion),403);
    }
    $comentarioB = 'Liberación temprana por Administración';
    $liberadoB = $call($adminPuro,'POST',"/ciclos/$cicloB/liberar",['comentario'=>$comentarioB])['ciclo'];
    $expect([$liberadoB['estado'],$liberadoB['liberado_motivo'],$liberadoB['liberado_comentario'],$liberadoB['liberado_en']],
        ['LIBERADO','LIBERACION_MANUAL',$comentarioB,$reloj->format('Y-m-d H:i:s')],'Administración sin menú de Cobranzas libera antes del vencimiento');
    $expect($call($adminPuro,'GET',"/prospectos/$solicitudCicloB",[],$ambitoGestion)['solicitud']['ciclo']['estado'],
        'LIBERADO','Administración sin menú consulta la solicitud después de liberar');
    $historialB = $leerHistorial($cicloB);
    $eventoB = end($historialB);
    $expect([$eventoB['accion'],$eventoB['estado_anterior'],$eventoB['estado_nuevo'],(int)$eventoB['usuario_id'],$eventoB['comentario']],
        ['LIBERACION_MANUAL','EXTENDIDO','LIBERADO',30,$comentarioB],'Liberación por Administración queda auditada');
    $expect($call($seller,'GET','/validar-rut',[],$rutCiclo)['bloqueado'],false,'Administración deja nuevamente el RUT disponible');
    $reloj = null;
    $retoma = $call($seller,'POST','/prospectos',$body)['solicitud'];
    $cicloRetoma = (int)$retoma['ciclo_comercial_id'];
    $expect((int)$call($seller,'GET',"/ciclos/$cicloRetoma")['ciclo']['ciclo_anterior_id'],$cicloB,'Retomar tras Administración enlaza al ciclo recién liberado');
    $expect($leerHistorial($cicloB),$historialB,'La nueva toma conserva el historial del ciclo liberado por Administración');

    $gestionQuimicos = $call($collector,'POST',"/$newId/completar",['codigo_auxiliar_softland'=>'AUX-QUIMICOS'])['solicitud']['ciclo'];
    $cicloQuimicos = (int)$gestionQuimicos['id'];
    $venceQuimicos = new DateTimeImmutable($gestionQuimicos['vence_inicial']);
    $pdo->prepare('UPDATE cliente_ciclo_comercial SET notas_venta_count=1 WHERE id=?')->execute([$cicloQuimicos]);
    $reloj = $venceQuimicos->modify('-5 days');
    $extensionQuimicos = $call($seller,'POST',"/ciclos/$cicloQuimicos/extender")['ciclo'];
    $expect([$extensionQuimicos['estado'],$extensionQuimicos['vence_extension']],
        ['EXTENDIDO',$venceQuimicos->modify('+30 days')->format('Y-m-d')],'Extensión Químicos de 30 días desde el vencimiento inicial');
    $adminSistema = ['id'=>31,'nombre'=>'Admin de prueba','is_admin'=>true,'menus'=>[]];
    $expect($call($adminSistema,'POST',"/ciclos/$cicloQuimicos/liberar",['comentario'=>'Liberación por administrador'])['ciclo']['estado'],
        'LIBERADO','Admin sin menú ni perfil explícito puede liberar');
    $reloj = null;

    $leerSolicitud = $pdo->prepare('SELECT estado,rut_activo FROM cliente_solicitud WHERE id=?');
    foreach ([
        ['88888888-8','RESERVADO_BORRADOR','BORRADOR',$collector],
        ['99999999-9','EN_TRAMITE','PENDIENTE',$adminPuro],
        ['14156064-6','EN_TRAMITE','RECHAZADA',['id'=>31,'nombre'=>'Perfil admin','perfiles'=>[['codigo'=>'admin']],'menus'=>[]]],
    ] as [$rut,$estadoCiclo,$estadoSolicitud,$operador]) {
        $datos = array_replace($body, ['rut_original'=>$rut,'enviar'=>$estadoSolicitud!=='BORRADOR']);
        $solicitud = $call($seller,'POST','/prospectos',$datos)['solicitud'];
        $solicitudId = (int)$solicitud['id'];
        $ciclo = (int)$solicitud['ciclo_comercial_id'];
        $ruta = "/ciclos/$ciclo/liberar";
        if ($estadoSolicitud === 'RECHAZADA') {
            $call($collector,'POST',"/$solicitudId/rechazar",['motivo_codigo'=>'OTRO','comentario'=>'Rechazo apelable de prueba']);
        }
        $expect($call($seller,'GET',"/ciclos/$ciclo")['ciclo']['estado'],$estadoCiclo,'Estado protegido antes de liberar');
        $leerSolicitud->execute([$solicitudId]);
        $expect(array_values($leerSolicitud->fetch(PDO::FETCH_ASSOC)),[$estadoSolicitud,ClienteSolicitudesService::normalizarRut($rut)],
            'La solicitud activa bloquea el RUT antes de liberar');
        $error(fn()=>$call($seller,'POST',$ruta,['comentario'=>'Intento de Ventas']),403);
        $historialCiclo = $leerHistorial($ciclo);
        $historialSolicitud = $call($seller,'GET',"/$solicitudId/historial")['historial'];
        $comentario = "Liberación anticipada desde $estadoCiclo con solicitud $estadoSolicitud";
        $liberacion = $call($operador,'POST',$ruta,['comentario'=>$comentario])['ciclo'];
        $expect([$liberacion['estado'],$liberacion['liberado_motivo'],$liberacion['liberado_comentario']],
            ['LIBERADO','LIBERACION_MANUAL',$comentario],'Liberación autorizada en etapa temprana');
        $cambiosCiclo = $leerHistorial($ciclo);
        $evento = array_pop($cambiosCiclo);
        $expect($cambiosCiclo,$historialCiclo,'Se conservan eventos previos del ciclo temprano');
        $expect([$evento['accion'],$evento['estado_anterior'],$evento['estado_nuevo'],(int)$evento['usuario_id']],
            ['LIBERACION_MANUAL',$estadoCiclo,'LIBERADO',$operador['id']],'El historial del ciclo registra la liberación temprana');
        $leerSolicitud->execute([$solicitudId]);
        $expect(array_values($leerSolicitud->fetch(PDO::FETCH_ASSOC)),['ANULADA',null],'Solicitud anterior anulada y sin bloqueo');
        $cambiosSolicitud = $call($seller,'GET',"/$solicitudId/historial")['historial'];
        $evento = array_pop($cambiosSolicitud);
        $expect($cambiosSolicitud,$historialSolicitud,'Se conservan eventos previos de la solicitud anulada');
        $expect([$evento['accion'],$evento['estado_anterior'],$evento['estado_nuevo']],
            ['LIBERACION_MANUAL',$estadoSolicitud,'ANULADA'],'La anulación queda auditada');
        $expect($call($other,'GET','/validar-rut',[],['rut'=>$rut])['bloqueado'],false,'RUT liberado disponible para otro vendedor');
        $nueva = $call($other,'POST','/prospectos',array_replace($datos,['codigo_vendedor'=>'999','enviar'=>true]))['solicitud'];
        $expect((int)$call($other,'GET','/ciclos/' . $nueva['ciclo_comercial_id'])['ciclo']['ciclo_anterior_id'],$ciclo,
            'El otro vendedor toma el RUT y enlaza el ciclo anterior');
    }

    $gestionaRetoma = $call($seller,'POST','/prospectos/' . $retoma['id'] . '/enviar')['solicitud'];
    $convertido = $call($collector,'POST','/' . $gestionaRetoma['id'] . '/completar',['codigo_auxiliar_softland'=>'AUX-TEST'])['solicitud']['ciclo'];
    $ciclos->sincronizar([$convertido], ['facturas'=>[[
        'codaux'=>'AUX-TEST','fecha'=>$convertido['inicio_gestion'],'estado'=>'V','neto'=>100,'numero'=>'54321','vendedor'=>'311',
    ]]],false);
    $reasignable = $call($seller,'POST','/prospectos',array_replace($body,['rut_original'=>'1000006-8','enviar'=>true]))['solicitud'];
    $gestionReasignable = $call($collector,'POST','/' . $reasignable['id'] . '/completar',['codigo_auxiliar_softland'=>'AUX-REASIGNAR'])['solicitud']['ciclo'];
    $cicloReasignado = (int)$gestionReasignable['id'];
    $call($collector,'POST',"/ciclos/$cicloReasignado/reasignar",['usuario_vendedor_id'=>12,'comentario'=>'Reasignación de prueba']);
    foreach (['CONVERTIDO'=>$cicloRetoma,'LIBERADO'=>$cicloA,'REASIGNADO'=>$cicloReasignado] as $estado=>$ciclo) {
        $historialAntes = $leerHistorial($ciclo);
        $expect($call($seller,'GET',"/ciclos/$ciclo")['ciclo']['estado'],$estado,'Estado excluido de liberación manual');
        foreach ([$collector,$adminPuro] as $operador) {
            $error(fn()=>$call($operador,'POST',"/ciclos/$ciclo/liberar",['comentario'=>'Intento en estado excluido']),409);
        }
        $expect($leerHistorial($ciclo),$historialAntes,'El intento rechazado conserva el historial del ciclo');
        $expect($call($seller,'GET',"/ciclos/$ciclo")['ciclo']['estado'],$estado,'El intento rechazado conserva el estado');
    }
    if ($mysql) {
        $parallel = static function (array $ruts, string $tipo = 'PROSPECTO') use ($databaseName): array {
            $processes = []; $start = microtime(true) + 0.5;
            foreach ($ruts as $rut) {
                $pipes = [];
                $process = proc_open([PHP_BINARY,__FILE__,'--worker',$databaseName,$rut,(string)$start,$tipo],
                    [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
                if (!is_resource($process)) throw new RuntimeException('No se pudo iniciar trabajador.');
                fclose($pipes[0]);
                $processes[] = [$process,$pipes];
            }
            $results = [];
            foreach ($processes as [$process,$pipes]) {
                $output = stream_get_contents($pipes[1]); $errors = stream_get_contents($pipes[2]);
                fclose($pipes[1]); fclose($pipes[2]);
                if (proc_close($process) !== 0) throw new RuntimeException('Falló trabajador: ' . $errors);
                $results[] = json_decode($output,true,512,JSON_THROW_ON_ERROR);
            }
            return $results;
        };
        $results = $parallel(['55555555-5','66666666-6']);
        $expect(array_column($results,'status'),[200,200],'Envíos simultáneos');
        $expect(count(array_unique(array_column($results,'correlativo'))),2,'Correlativos concurrentes únicos');
        $results = $parallel(['1000005-K','1000005-K']);
        $statuses = array_column($results,'status'); sort($statuses);
        $expect($statuses,[200,409],'RUT concurrente permite solo una solicitud');
        $results = $parallel(['22222222-2','33333333-3'],'FICHA');
        $expect(array_column($results,'status'),[200,200],'Fichas simultáneas');
        $expect(count(array_unique(array_column($results,'correlativo'))),2,'Correlativos CLI concurrentes únicos');
        $results = $parallel(['77777777-7','77777777-7'],'FICHA');
        $statuses = array_column($results,'status'); sort($statuses);
        $expect($statuses,[200,409],'RUT Ficha concurrente protegido');
        $auditoriaCompleta = auditarEsquemaCp($pdo);
        $contrato = json_decode(file_get_contents(__DIR__ . '/../database/cp_esquema_requerido.json'),true,512,JSON_THROW_ON_ERROR);
        foreach (array_keys($contrato) as $tabla) {
            $inventario = $auditoriaCompleta['inventario'][$tabla];
            // El upgrade de la secuencia conserva los tipos con signo del esquema legado de la prueba.
            $tiposLegados = $tabla === 'cliente_solicitud_secuencia' ? ['anio','ultimo'] : [];
            $expect([$inventario['columnas_faltantes'],array_keys($inventario['tipos_o_atributos_distintos']),
                $inventario['indices_requeridos_sin_equivalente']],[[],$tiposLegados,[]], 'Contrato de esquema instalado ' . $tabla);
        }
        $expect(array_sum($auditoriaCompleta['grupos_duplicados']),0,'Esquema instalado sin colisiones de unicidad');
        $pdo->exec($deltaCp);
        $expect(auditarEsquemaCp($pdo),$auditoriaCompleta,'Delta no altera el esquema completo ni sus datos auditados');
    }
    $sinPrecio = array_replace($body,['rut_original'=>'17000001-3']);
    unset($sinPrecio['tipo_precio']);
    $error(fn()=>$call($seller,'POST','/prospectos',$sinPrecio+['enviar'=>true]),422);
    $precioDraft = $call($seller,'POST','/prospectos',$sinPrecio)['solicitud'];
    $precioPath = '/prospectos/' . $precioDraft['id'];
    $expect([$precioDraft['estado'],$precioDraft['tipo_precio']],['BORRADOR',null],'Precio opcional en borrador');
    $error(fn()=>$call($seller,'POST',$precioPath.'/enviar'),422);
    foreach (['Otra ciudad',str_repeat('X',21),['Santiago']] as $invalido) {
        $error(fn()=>$call($seller,'POST',$precioPath.'/enviar',['tipo_precio'=>$invalido]),422);
    }
    foreach (['Santiago','Provincia'] as $precio) {
        $expect($call($seller,'PATCH',$precioPath,['tipo_precio'=>$precio])['solicitud']['tipo_precio'],$precio,'Guarda precio '.$precio);
        $expect($call($seller,'GET',$precioPath)['solicitud']['tipo_precio'],$precio,'Reabre borrador con '.$precio);
    }
    $expect($call($seller,'POST',$precioPath.'/enviar')['solicitud']['tipo_precio'],'Provincia','Envío conserva Precio guardado');
    foreach (['17000002-1'=>'Santiago','17000003-K'=>'Provincia','17000004-8'=>null] as $rut=>$precio) {
        $prospecto = $call($seller,'POST','/prospectos',array_replace($body,['rut_original'=>$rut,'tipo_precio'=>$precio ?? 'Santiago','enviar'=>true]))['solicitud'];
        $origenId = (int)$prospecto['id'];
        $expect($prospecto['estado'],'PENDIENTE','Envío de Prospecto con Precio válido');
        $expect($prospecto['tipo_precio'],$precio ?? 'Santiago','Respuesta publica el Precio enviado');
        $call($collector,'POST',"/$origenId/completar",['codigo_auxiliar_softland'=>'PRECIO-'.$origenId]);
        if ($precio === null) $pdo->prepare('UPDATE cliente_solicitud SET tipo_precio=NULL WHERE id=?')->execute([$origenId]);
        $expect($call($seller,'GET',"/prospectos/$origenId")['solicitud']['tipo_precio'],$precio,'Detalle de vendedor incluido histórico');
        $expect($call($collector,'GET',"/prospectos/$origenId",[],['ambito'=>'gestion'])['solicitud']['tipo_precio'],$precio,'Detalle de Cobranzas');
        $derivedPrice = $call($seller,'POST','/fichas',['solicitud_origen_id'=>$origenId])['solicitud'];
        $expect($derivedPrice['ficha']['tipo_precio'],$precio ?? '','Hereda Precio o conserva vacío histórico');
        $derivedPath = '/fichas/' . $derivedPrice['id'];
        $sinPrecioFicha = $fichaInput;
        unset($sinPrecioFicha['tipo_precio']);
        if ($precio === null) {
            $error(fn()=>$call($seller,'POST',$derivedPath.'/enviar',['ficha'=>$sinPrecioFicha]),422);
        } elseif ($precio === 'Santiago') {
            $expect($call($seller,'PATCH',$derivedPath,['ficha'=>['tipo_precio'=>'Provincia']])['solicitud']['ficha']['tipo_precio'],
                'Provincia','Precio heredado editable');
        }
        $fichaEnvio = $precio === null ? $sinPrecioFicha+['tipo_precio'=>'Santiago'] : $sinPrecioFicha;
        $expect($call($seller,'POST',$derivedPath.'/enviar',['ficha'=>$fichaEnvio])['solicitud']['estado'],'PENDIENTE','Ficha derivada envía con Precio resuelto');
    }
    $directPrice = array_replace($body,['rut_original'=>'17000005-6','ficha'=>$fichaInput]);
    $directDraft = $call($seller,'POST','/fichas',$directPrice)['solicitud'];
    $expect($directDraft['ficha']['tipo_precio'],'Santiago','Ficha directa conserva Santiago');
    $expect($call($seller,'PATCH','/fichas/'.$directDraft['id'],['ficha'=>['tipo_precio'=>'Provincia']])['solicitud']['ficha']['tipo_precio'],
        'Provincia','Ficha directa conserva Provincia');
    $expect($directDraft['ciclo']['inicio_gestion'],null,'Ficha directa sin plazo antes de completarse');
    $directId = (int)$directDraft['id'];
    $call($seller,'POST',"/fichas/$directId/enviar");
    $directComplete = $call($collector,'POST',"/$directId/completar",['codigo_auxiliar_softland'=>'COMPARTIDOS-DIRECTA'])['solicitud'];
    $expect($directComplete['ciclo']['inicio_gestion'],substr($directComplete['completado_en'],0,10),'Ficha directa inicia plazo al completar');

    $pros = $call($seller,'POST','/prospectos',array_replace($body,['rut_original'=>'17000006-4','razon_social'=>'Bandeja compartida TEST','enviar'=>true]))['solicitud'];
    $prosId = (int)$pros['id'];
    $expect($pros['ciclo']['inicio_gestion'],null,'Prospecto enviado aún sin plazo');
    $pros = $call($collector,'POST',"/$prosId/completar",['codigo_auxiliar_softland'=>'COMPARTIDOS-TEST'])['solicitud'];
    $commercial = $pros['ciclo'];
    $prosCycle = (int)$commercial['id'];
    $start = $commercial['inicio_gestion'];
    $due = $commercial['vence_inicial'];
    $expect($start,substr($pros['completado_en'],0,10),'Prospecto inicia plazo al completar');
    $search = ['tipo'=>'PROSPECTO','buscar'=>'Bandeja compartida TEST'];
    $expect($call($seller,'GET','/mis-solicitudes',[],$search)['total'],1,'Prospecto en gestión cuenta en bandeja operativa');

    $mkDoc = static fn(int $n,string $code,array $extra=[]): array => array_replace([
        'numero'=>$n,'vendedor'=>$code,'fecha'=>$start,'codaux'=>'COMPARTIDOS-TEST','estado'=>'V','neto'=>200,'interno'=>$n,
    ],$extra);
    $previousDay = (new DateTimeImmutable($start))->modify('-1 day')->format('Y-m-d');
    $invalidInvoices = [$mkDoc(11,'999'),$mkDoc(12,'120',['estado'=>'A']),$mkDoc(13,'120',['neto'=>0]),
        $mkDoc(14,'120',['fecha'=>$previousDay]),$mkDoc(15,'120',['neto'=>-1])];
    $docs = [
        'cotizaciones'=>[$mkDoc(21,'311'),$mkDoc(22,'120'),$mkDoc(23,'8479'),$mkDoc(24,'999'),$mkDoc(25,'NOEXISTE')],
        'notas-venta'=>[$mkDoc(31,'8479')], 'facturas'=>[$mkDoc(41,'8479'),$mkDoc(42,'999')],
    ];
    $pdo->exec("INSERT INTO usuario_vendedor VALUES (12,'8479','C')");
    $activityFixture = new ClienteActividadSoftlandService($db,static function (string $sql,array $params) use (&$docs): array {
        if (!str_starts_with($sql,'SELECT ')) throw new LogicException('La consulta de Softland debe ser de lectura');
        foreach (['[nwcotiza]'=>'cotizaciones','[nw_nventa]'=>'notas-venta','[iw_gsaen]'=>'facturas'] as $table=>$type) {
            if (str_contains($sql,$table)) return $docs[$type] ?? [];
        }
        return [['producto'=>'DEMO','cantidad'=>1]];
    });
    $fixtureCycles = new ClienteCiclosService($db,$activityFixture,static function () use (&$reloj): DateTimeImmutable {
        return $reloj ?? new DateTimeImmutable();
    });
    $ownCodes = $activityFixture->codigos(11);
    $sharedCodes = $activityFixture->codigosCompartidos();
    foreach (['311'=>'PROPIO','999'=>'OTRO','120'=>'COMPARTIDO','8479'=>'COMPARTIDO','NOEXISTE'=>'OTRO'] as $code=>$class) {
        $expect($activityFixture->clasificarCodigo((string)$code,$ownCodes,$sharedCodes),$class,'Clasificación CodV '.$code);
    }
    foreach ($invalidInvoices as $invoice) {
        $expect($fixtureCycles->sincronizar([$commercial],['facturas'=>[$invoice]],false)[0]['convertido'],false,'Factura no convierte: '.$invoice['numero']);
    }
    foreach (['cotizaciones'=>23,'notas-venta'=>31,'facturas'=>41] as $type=>$number) {
        $headers = $fixtureCycles->route($seller,'GET',"/ciclos/$prosCycle/$type",[],[])['documentos'];
        $expect(array_column($headers,'numero'),['cotizaciones'=>[21,22,23],'notas-venta'=>[31],'facturas'=>[41]][$type],'Bandeja vendedor filtra documentos '.$type);
        $detailDoc = $fixtureCycles->route($seller,'GET',"/ciclos/$prosCycle/$type/$number",[],[]);
        $expect([$detailDoc['documento']['vendedor'],count($detailDoc['lineas'])],['8479',1],'Vendedor abre documento compartido '.$type);
    }
    $error(fn()=>$fixtureCycles->route($seller,'GET',"/ciclos/$prosCycle/facturas/42",[],[]),404);
    $expect($fixtureCycles->route($collector,'GET',"/ciclos/$prosCycle/facturas/42",['ambito'=>'gestion'],[])['documento']['vendedor'],'999','Cobranzas conserva acceso a otros documentos');

    $prosBeforeCount = array_column($call($seller,'GET','/resumen',[],['tipo'=>'PROSPECTO'])['resumen'],'total','estado');
    $fixtureCycles->sincronizar([$commercial],$docs,false);
    $convertedShared = $fixtureCycles->obtener($prosCycle,$collector,true);
    $expect(array_map('intval',array_intersect_key($convertedShared,array_flip(['cotizaciones_count','cotizaciones_otros_count','notas_venta_count','notas_venta_otros_count','facturas_count','facturas_otros_count']))),
        ['cotizaciones_count'=>3,'cotizaciones_otros_count'=>2,'notas_venta_count'=>1,'notas_venta_otros_count'=>0,'facturas_count'=>1,'facturas_otros_count'=>1], 'Contadores separan actividad propia/compartida y otra');
    $expect([$convertedShared['estado'],$convertedShared['factura_conversion_folio'],$convertedShared['factura_conversion_fecha'],$convertedShared['factura_conversion_cod_vendedor']],
        ['CONVERTIDO','41',$start,'8479'],'Factura compartida convierte con metadatos');
    $listShared = $call($seller,'GET','/mis-solicitudes',[],$search);
    $expect([$listShared['total'],$listShared['solicitudes'][0]['pendiente_ficha']],[1,true],'Convertido sin Ficha permanece en bandeja');
    $fichaShared = $call($seller,'POST','/fichas',['solicitud_origen_id'=>$prosId,'ficha'=>$fichaInput,'enviar'=>true])['solicitud'];
    $fichaSharedId = (int)$fichaShared['id'];
    $expect($call($seller,'GET','/mis-solicitudes',[],$search)['total'],1,'Ficha pendiente no oculta Prospecto');
    $fichaShared = $call($collector,'POST',"/$fichaSharedId/completar",['codigo_auxiliar_softland'=>'COMPARTIDOS-TEST'])['solicitud'];
    $expect([(int)$fichaShared['solicitud_origen_id'],(int)$fichaShared['ciclo_comercial_id'],$fichaShared['ciclo']['inicio_gestion'],$fichaShared['ciclo']['vence_inicial']],
        [$prosId,$prosCycle,$start,$due],'Ficha derivada conserva origen, ciclo y fechas');
    $histShared = $leerHistorial($prosCycle);
    $expect(count(array_filter($histShared,static fn($event)=>$event['accion']==='GESTION_INICIADA')),1,'Ficha derivada no registra un segundo inicio');
    $events = array_values(array_filter($histShared,static fn($event)=>$event['accion']==='CONVERTIDO_POR_FACTURA'));
    $expect(count($events),1,'Historial conserva un evento de conversión');
    $eventData = json_decode($events[0]['datos_evento'],true,512,JSON_THROW_ON_ERROR);
    $expect([$eventData['factura_conversion_folio'],$eventData['factura_conversion_fecha'],$eventData['factura_conversion_cod_vendedor']],['41',$start,'8479'],'Evento conserva folio, fecha y CodV');
    foreach ([[$seller,'/mis-solicitudes'],[$collector,'/gestion']] as [$actor,$path]) {
        $operativo=$call($actor,'GET',$path,[],$search+['pagina'=>2]);
        $expect([$operativo['total'],$operativo['solicitudes']],[0,[]],'Exclusión previa a contar y paginar '.$path);
        $clientes=$call($actor,'GET',$path,[],array_replace($search,['tipo'=>'FICHA']));
        $expect([(int)$clientes['solicitudes'][0]['id'],$clientes['solicitudes'][0]['ciclo']['estado']],[$fichaSharedId,'CONVERTIDO'],'Ficha permanece visible '.$path);
    }
    $prosAfterCount = array_column($call($seller,'GET','/resumen',[],['tipo'=>'PROSPECTO'])['resumen'],'total','estado');
    $expect((int)$prosAfterCount['COMPLETADA'],(int)$prosBeforeCount['COMPLETADA']-1,'Resumen operativo excluye el Prospecto convertido');
    $expect($call($seller,'GET',"/prospectos/$prosId")['solicitud']['estado'],'COMPLETADA','Prospecto conserva detalle e historial');
    $pageFixture = $pdo->prepare("INSERT INTO cliente_solicitud (usuario_vendedor_id,vendedor_nombre,vendedor_email,codigo_vendedor,razon_social) VALUES (11,'TEST','test@example.test','311',?)");
    for ($i=1;$i<=51;$i++) $pageFixture->execute(['Bandeja compartida TEST '.$i]);
    foreach ([1=>50,2=>1] as $pageNumber=>$expectedRows) {
        $pageResult = $call($seller,'GET','/mis-solicitudes',[],$search+['pagina'=>$pageNumber]);
        $expect([$pageResult['total'],count($pageResult['solicitudes'])],[51,$expectedRows],'Total y límite con Prospecto oculto, página '.$pageNumber);
    }
    $reloj = (new DateTimeImmutable($due))->modify('-10 days');
    $docs = [];
    $fixtureCycles->procesar(false,true);
    $reloj = (new DateTimeImmutable($due))->modify('+1 day');
    $fixtureCycles->procesar(false,true);
    $expect($fixtureCycles->sincronizar([$convertedShared],[]),[],'Convertido no expira ni vuelve a sincronizarse');
    $expect($fixtureCycles->obtener($prosCycle,$collector,true)['estado'],'CONVERTIDO','La tarea posterior al vencimiento conserva la conversión');
    $expect((int)$pdo->query("SELECT COUNT(*) FROM cliente_ciclo_alerta WHERE ciclo_id=$prosCycle")->fetchColumn(),0,'Convertido no genera alertas al umbral');
    $expect($fixtureCycles->publico($convertedShared)['dias_restantes'],null,'Convertido no muestra días restantes');
    $error(fn()=>$fixtureCycles->extender($prosCycle,$seller),409);
    echo "OK: $checks verificaciones (" . ($mysql ? 'MySQL, migración original' : 'SQLite, migración adaptada al dialecto') . "). Sin Softland ni correo real.\n";
} finally {
    $pdo = null;
    if ($server && $databaseName && preg_match('/^gicotex_prospectos_test_[a-f0-9]{12}$/D',$databaseName)) {
        $server->exec('DROP DATABASE `' . $databaseName . '`');
    }
}
