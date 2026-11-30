<?php
declare(strict_types=1);

// Auditoría MySQL/MariaDB de solo lectura. No carga la aplicación ni .env.
function auditarEsquemaCp(PDO $db): array
{
    $contrato = json_decode(file_get_contents(__DIR__ . '/../database/cp_esquema_requerido.json'), true, 512, JSON_THROW_ON_ERROR);
    $externas = [
        'usuario'=>['id','email','nombre','area','is_active','is_admin'],
        'usuario_vendedor'=>['usuario_id','cod_vendedor','tipo'],
        'usuario_perfil'=>['usuario_id','perfil_id','activo'],
        'perfil'=>['id','codigo','nombre','descripcion','activo'],
        'menu'=>['id','codigo','nombre','grupo','url','icono','orden','activo'],
        'perfil_menu'=>['perfil_id','menu_id','activo'], 'usuario_menu'=>['usuario_id','menu_id','activo'],
    ];
    $leer = static fn(string $sql): array => $db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    $ident = static fn(string $name): string => '`' . str_replace('`', '``', $name) . '`';
    $nombres = implode(',', array_map($db->quote(...), array_keys($contrato + $externas)));
    $filtro = "(TABLE_NAME IN ($nombres) OR TABLE_NAME LIKE 'cliente!_solicitud%' ESCAPE '!' OR TABLE_NAME LIKE 'cliente!_ciclo%' ESCAPE '!')";
    $tablas = array_column($leer("SELECT TABLE_NAME, TABLE_TYPE, ENGINE, TABLE_COLLATION, AUTO_INCREMENT
        FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND $filtro ORDER BY TABLE_NAME"), null, 'TABLE_NAME');
    $columnas = [];
    foreach ($leer("SELECT TABLE_NAME, COLUMN_NAME, ORDINAL_POSITION, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, EXTRA,
        COLLATION_NAME, GENERATION_EXPRESSION FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA=DATABASE() AND $filtro ORDER BY TABLE_NAME, ORDINAL_POSITION") as $row) {
        $columnas[$row['TABLE_NAME']][$row['COLUMN_NAME']] = $row;
    }
    $indices = [];
    foreach ($leer("SELECT TABLE_NAME, INDEX_NAME, NON_UNIQUE, SEQ_IN_INDEX, COLUMN_NAME, SUB_PART, INDEX_TYPE, COLLATION
        FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND $filtro ORDER BY TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX") as $row) {
        $indices[$row['TABLE_NAME']][$row['INDEX_NAME']][] = $row;
    }
    $restricciones = $leer("SELECT TABLE_NAME, CONSTRAINT_NAME, CONSTRAINT_TYPE FROM information_schema.TABLE_CONSTRAINTS
        WHERE TABLE_SCHEMA=DATABASE() AND $filtro ORDER BY TABLE_NAME, CONSTRAINT_NAME");
    $fk = $leer("SELECT TABLE_NAME, CONSTRAINT_NAME, COLUMN_NAME, ORDINAL_POSITION, REFERENCED_TABLE_SCHEMA,
        REFERENCED_TABLE_NAME, REFERENCED_COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE
        WHERE TABLE_SCHEMA=DATABASE() AND $filtro AND REFERENCED_TABLE_NAME IS NOT NULL ORDER BY TABLE_NAME, CONSTRAINT_NAME, ORDINAL_POSITION");
    $reglasFk = $leer("SELECT TABLE_NAME, CONSTRAINT_NAME, UPDATE_RULE, DELETE_RULE FROM information_schema.REFERENTIAL_CONSTRAINTS
        WHERE CONSTRAINT_SCHEMA=DATABASE() AND $filtro ORDER BY TABLE_NAME, CONSTRAINT_NAME");

    $disponible = static fn(string $tabla, array $campos): bool => ($tablas[$tabla]['TABLE_TYPE'] ?? null) === 'BASE TABLE'
        && !array_diff($campos, array_keys($columnas[$tabla] ?? []));
    $cuenta = static fn(string $sql): int => (int)$leer($sql)[0]['total'];
    $canonTipo = static function (string $tipo): string {
        $tipo = preg_replace_callback('/^[a-z]+/i', static fn(array $m): string => strtolower($m[0]), $tipo);
        $tipo = preg_replace('/^(tinyint|smallint|int|bigint)\(\d+\)/', '$1', $tipo);
        return str_replace(' UNSIGNED', ' unsigned', $tipo);
    };
    $inventario = [];
    $duplicados = [];
    $pkNulas = [];
    foreach (array_unique(array_merge(array_keys($contrato), array_keys($externas), array_keys($tablas))) as $tabla) {
        $observadas = $columnas[$tabla] ?? [];
        $esperadas = $contrato[$tabla]['columnas'] ?? array_fill_keys($externas[$tabla] ?? [], null);
        $diferencias = [];
        foreach (array_intersect_key($observadas, $esperadas) as $nombre=>$columna) {
            $definicion = $esperadas[$nombre];
            if ($definicion === null) continue;
            preg_match('/^[A-Z]+(?:\([^)]*\))?(?: UNSIGNED)?/', $definicion, $tipo);
            $generada = str_contains($definicion, ' GENERATED ALWAYS ');
            if ($canonTipo($columna['COLUMN_TYPE']) !== $canonTipo($tipo[0])
                || (!$generada && ($columna['IS_NULLABLE'] === 'NO') !== str_contains($definicion, ' NOT NULL'))
                || ($generada && !preg_match('/(?:STORED|PERSISTENT) GENERATED/i', $columna['EXTRA']))
                || (str_contains($definicion, 'AUTO_INCREMENT') && !str_contains($columna['EXTRA'], 'auto_increment'))) {
                $diferencias[$nombre] = ['esperada'=>$definicion, 'observada'=>$columna];
            }
        }
        $indicesFaltantes = [];
        foreach ($contrato[$tabla]['indices'] ?? [] as $nombre=>$definicion) {
            $campos = $definicion['columnas'];
            $coincide = false;
            foreach ($indices[$tabla] ?? [] as $actual=>$partes) {
                if (($nombre === 'PRIMARY') !== ($actual === 'PRIMARY')) continue;
                if (array_column($partes, 'COLUMN_NAME') === $campos && !array_filter(array_column($partes, 'SUB_PART'))
                    && $partes[0]['INDEX_TYPE'] === 'BTREE'
                    && ($partes[0]['NON_UNIQUE'] == 0 || !$definicion['unico'])) $coincide = true;
            }
            if (!$coincide) $indicesFaltantes[$nombre] = $definicion;
            if (!$definicion['unico']) continue;
            $grupo = implode(',', array_map($ident, $campos));
            $noNulos = implode(' AND ', array_map(static fn(string $c): string => $ident($c) . ' IS NOT NULL', $campos));
            $duplicados["$tabla.$nombre"] = $disponible($tabla, $campos) ? $cuenta('SELECT COUNT(*) AS total FROM (SELECT 1 FROM '
                . $ident($tabla) . " WHERE $noNulos GROUP BY $grupo HAVING COUNT(*) > 1) AS grupos") : null;
            if ($nombre === 'PRIMARY') {
                $pkNulas[$tabla] = $disponible($tabla, $campos) ? $cuenta('SELECT COUNT(*) AS total FROM ' . $ident($tabla) . " WHERE NOT ($noNulos)") : null;
            }
        }
        $inventario[$tabla] = ['tabla'=>$tablas[$tabla] ?? null,
            'filas'=>$disponible($tabla, []) ? $cuenta('SELECT COUNT(*) AS total FROM ' . $ident($tabla)) : null,
            'columnas'=>$observadas, 'indices'=>$indices[$tabla] ?? [],
            'columnas_faltantes'=>array_diff_key($esperadas, $observadas),
            'tipos_o_atributos_distintos'=>$diferencias, 'indices_requeridos_sin_equivalente'=>$indicesFaltantes];
    }

    // Evalúa colisiones bajo la regla objetivo aunque aún falte la columna generada.
    $activa = "estado IN ('BORRADOR','PENDIENTE','EN_REVISION','OBSERVADA') OR (estado='RECHAZADA' AND "
        . (isset($columnas['cliente_solicitud']['rechazo_definitivo']) ? 'COALESCE(rechazo_definitivo,0)' : '0') . '=0)';
    foreach ([
        'rut_activo_objetivo'=>['cliente_solicitud',['tipo','estado','rut_normalizado'],"($activa) AND rut_normalizado <> ''",'tipo,rut_normalizado'],
        'ficha_origen_activa_objetivo'=>['cliente_solicitud',['tipo','estado','solicitud_origen_id'],"($activa) AND tipo='FICHA' AND solicitud_origen_id IS NOT NULL",'solicitud_origen_id'],
        'rut_bloqueado_objetivo'=>['cliente_ciclo_comercial',['estado','rut_normalizado'],"estado IN ('RESERVADO_BORRADOR','EN_TRAMITE','EN_GESTION','EXTENDIDO','CONVERTIDO') AND rut_normalizado <> ''",'rut_normalizado'],
    ] as $control=>[$tabla,$campos,$where,$group]) {
        $duplicados[$control] = $disponible($tabla, $campos) ? $cuenta("SELECT COUNT(*) AS total FROM
            (SELECT 1 FROM $tabla WHERE $where GROUP BY $group HAVING COUNT(*) > 1) AS grupos") : null;
    }

    $relaciones = [
        'cliente_solicitud'=>['solicitud_origen_id'=>'cliente_solicitud','solicitud_anterior_id'=>'cliente_solicitud','ciclo_comercial_id'=>'cliente_ciclo_comercial',
            'usuario_vendedor_id'=>'usuario','procesado_por'=>'usuario','rechazado_por'=>'usuario'],
        'cliente_solicitud_ficha'=>['solicitud_id'=>'cliente_solicitud'],
        'cliente_solicitud_historial'=>['solicitud_id'=>'cliente_solicitud','usuario_id'=>'usuario'],
        'cliente_solicitud_catalogo'=>['creado_por'=>'usuario','actualizado_por'=>'usuario'],
        'cliente_solicitud_responsable'=>['usuario_id'=>'usuario','creado_por'=>'usuario','actualizado_por'=>'usuario'],
        'cliente_ciclo_comercial'=>['ciclo_anterior_id'=>'cliente_ciclo_comercial','solicitud_origen_id'=>'cliente_solicitud','usuario_vendedor_id'=>'usuario'],
        'cliente_ciclo_historial'=>['ciclo_id'=>'cliente_ciclo_comercial','usuario_id'=>'usuario'],
        'cliente_ciclo_alerta'=>['ciclo_id'=>'cliente_ciclo_comercial'],
    ];
    $huerfanos = [];
    foreach ($relaciones as $origen=>$refs) foreach ($refs as $campo=>$destino) {
        $huerfanos["$origen.$campo → $destino.id"] = $disponible($origen, [$campo]) && $disponible($destino, ['id'])
            ? $cuenta("SELECT COUNT(*) AS total FROM $origen h WHERE h.$campo IS NOT NULL"
                . (in_array($origen, ['cliente_solicitud_historial','cliente_ciclo_historial'], true) && $campo === 'usuario_id' ? ' AND h.usuario_id <> 0' : '')
                . " AND NOT EXISTS (SELECT 1 FROM $destino p WHERE p.id=h.$campo)") : null;
    }

    $consulta = static fn(string $tabla, array $campos, string $sql): ?array => $disponible($tabla, $campos) ? $leer($sql) : null;
    $estados = [];
    foreach (['cliente_solicitud','cliente_ciclo_comercial','cliente_ciclo_alerta'] as $tabla) {
        $estados[$tabla] = $consulta($tabla, ['estado'], "SELECT estado, COUNT(*) AS filas FROM $tabla GROUP BY estado ORDER BY estado");
    }
    $secuencias = $consulta('cliente_solicitud_secuencia', ['anio','ultimo'], isset($columnas['cliente_solicitud_secuencia']['tipo'])
        ? 'SELECT tipo, anio, ultimo FROM cliente_solicitud_secuencia ORDER BY tipo,anio'
        : 'SELECT anio, ultimo FROM cliente_solicitud_secuencia ORDER BY anio');
    $patron = "((tipo='PROSPECTO' AND correlativo REGEXP '^PRO-[0-9]{4}-[0-9]+$') OR (tipo='FICHA' AND correlativo REGEXP '^CLI-[0-9]{4}-[0-9]+$'))";
    $maximos = $consulta('cliente_solicitud', ['tipo','correlativo'], "SELECT tipo, CAST(SUBSTRING(correlativo,5,4) AS UNSIGNED) AS anio,
        MAX(CAST(SUBSTRING(correlativo,10) AS DECIMAL(24,0))) AS maximo FROM cliente_solicitud WHERE $patron GROUP BY tipo,anio ORDER BY tipo,anio");
    $comparables = [];
    foreach ($secuencias ?? [] as $seq) if (isset($seq['tipo'])) $comparables[$seq['tipo'] . ':' . $seq['anio']] = $seq['ultimo'];
    if ($maximos !== null) {
        foreach ($maximos as &$maximo) {
            $maximo['ultimo_registrado'] = $comparables[$maximo['tipo'] . ':' . $maximo['anio']] ?? null;
            $maximo['requiere_revision'] = $maximo['ultimo_registrado'] === null || $maximo['ultimo_registrado'] < $maximo['maximo'];
        }
        unset($maximo);
    }

    $codigosMenu = "'ventas_clientes_prospectos','cobranza_clientes_prospectos'";
    $permisos = null;
    $directos = null;
    if ($disponible('menu', ['id','codigo'])) {
        $permisos = $disponible('perfil', ['id','codigo','activo']) && $disponible('perfil_menu', ['perfil_id','menu_id','activo'])
            ? $leer("SELECT m.codigo AS menu,p.codigo AS perfil,p.activo AS perfil_activo,pm.activo FROM perfil_menu pm JOIN menu m ON m.id=pm.menu_id
                JOIN perfil p ON p.id=pm.perfil_id WHERE m.codigo IN ($codigosMenu) ORDER BY m.codigo,p.codigo") : null;
        $directos = $consulta('usuario_menu', ['menu_id','activo'], "SELECT m.codigo,um.activo,COUNT(*) AS filas FROM usuario_menu um JOIN menu m ON m.id=um.menu_id
            WHERE m.codigo IN ($codigosMenu) GROUP BY m.codigo,um.activo ORDER BY m.codigo,um.activo");
    }
    return ['servidor'=>$leer('SELECT VERSION() AS version, DATABASE() AS esquema, @@SESSION.sql_mode AS sql_mode')[0],
        'inventario'=>$inventario, 'restricciones'=>$restricciones, 'claves_foraneas_observadas'=>$fk, 'reglas_claves_foraneas'=>$reglasFk,
        'grupos_duplicados'=>$duplicados, 'filas_pk_con_nulos'=>$pkNulas, 'filas_huerfanas'=>$huerfanos, 'estados'=>$estados, 'secuencias'=>$secuencias,
        'correlativos_maximos'=>$maximos, 'correlativos_fuera_de_formato'=>$consulta('cliente_solicitud', ['tipo','correlativo'],
            "SELECT COUNT(*) AS total FROM cliente_solicitud WHERE correlativo IS NOT NULL AND NOT ($patron)"),
        'catalogos'=>$consulta('cliente_solicitud_catalogo', ['tipo','codigo','activo'], 'SELECT tipo,codigo,activo FROM cliente_solicitud_catalogo ORDER BY tipo,codigo'),
        'responsables'=>$consulta('cliente_solicitud_responsable', ['activo','recibe_correo','recibe_prospecto','recibe_ficha'],
            'SELECT activo,recibe_correo,recibe_prospecto,recibe_ficha,COUNT(*) AS filas FROM cliente_solicitud_responsable
             GROUP BY activo,recibe_correo,recibe_prospecto,recibe_ficha ORDER BY activo,recibe_correo,recibe_prospecto,recibe_ficha'),
        'menus'=>$consulta('menu', ['codigo','url','activo'], "SELECT codigo,url,activo FROM menu WHERE codigo IN ($codigosMenu) ORDER BY codigo"),
        'permisos_perfil'=>$permisos, 'permisos_directos'=>$directos];
}

if (PHP_SAPI !== 'cli' || realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== realpath(__FILE__)) return;

$args = getopt('', ['host:', 'port:', 'database:', 'user:']);
$host = $args['host'] ?? '';
$schema = $args['database'] ?? '';
$user = $args['user'] ?? '';
$port = filter_var($args['port'] ?? 3306, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1,'max_range'=>65535]]);
if (!is_string($host) || !preg_match('/^[a-zA-Z0-9.:-]+$/D', $host) || !is_string($schema)
    || !preg_match('/^[a-zA-Z0-9_-]+$/D', $schema) || !is_string($user) || $user === '' || $port === false) {
    fwrite(STDERR, "Uso: php scripts/auditar_esquema_cp.php --host=HOST --database=BASE --user=LECTOR [--port=3306]\n");
    exit(2);
}
try {
    $db = new PDO("mysql:host=$host;port=$port;dbname=$schema;charset=utf8mb4", $user, (string)getenv('CP_AUDIT_PASSWORD'),
        [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES=>false]);
    $db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $db->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY');
    try { $informe = auditarEsquemaCp($db); }
    finally { $db->exec('ROLLBACK'); }
    echo json_encode($informe, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR, 'La auditoría C&P no pudo completarse. Código: ' . $e->getCode() . PHP_EOL);
    exit(1);
}
