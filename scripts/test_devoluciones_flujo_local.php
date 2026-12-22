<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }

require_once __DIR__ . '/../api/src/Env.php';
require_once __DIR__ . '/../api/src/Database.php';
require_once __DIR__ . '/../api/src/DevolucionesService.php';
load_env_file(__DIR__ . '/../.env');

if (!DevolucionesAccess::habilitada() || env('DB_NAME') !== 'bdtexpro_vps_test_20261205') exit(2);
$_ENV['DB_NAME'] = 'bdtexpro_vps_test_20261205_devs8_20261221';
$db = new Database();
if ($db->fetchAll('SELECT DATABASE() AS esquema')[0]['esquema'] !== $_ENV['DB_NAME']) exit(2);
$service = new DevolucionesService($db);
$usuario = (int)$db->fetchAll('SELECT MIN(id) AS id FROM usuario WHERE is_active=1')[0]['id'];
if (!$usuario) exit(2);
$fact = ['id'=>$usuario,'area'=>'facturacion'];
$bodega = ['id'=>$usuario,'area'=>'bodega'];
$lab = ['id'=>$usuario,'area'=>'laboratorio'];
$otro = ['id'=>$usuario,'area'=>'despacho'];
$serie = strtoupper(bin2hex(random_bytes(5)));
$clave = static fn() => vsprintf('%s%s-%s-%s-%s-%s%s%s',str_split(bin2hex(random_bytes(16)),4));
$paso = '';
$op = function (array $actor,?int $id,string $accion,array $body=[]) use ($service,$clave,&$paso): int {
    $paso = $accion;
    return $service->operarFlujo($actor,$id,$accion,$body+['clave_operacion'=>$clave()])['id'];
};
$pruebas = 0;
$verificar = function (bool $ok,string $msg) use (&$pruebas): void {
    if (!$ok) throw new LogicException($msg);
    ++$pruebas;
};
$rechazar = function (int $codigo,callable $fn) use ($verificar): void {
    try { $fn(); } catch (RuntimeException $e) {
        $verificar($e->getCode() === $codigo,"Código esperado $codigo, obtenido " . $e->getCode());
        return;
    }
    throw new LogicException('Se aceptó una operación inválida.');
};
try {
    $rechazar(403,fn() => $service->contextoFlujo($otro));
    $body = ['cliente'=>"PRUEBA DEV-S.8 $serie",'producto'=>'PRUEBA Litros','unidad'=>'L','solicitada'=>'20','clave_operacion'=>$clave()];
    $id = $op($fact,null,'crear',$body);
    $verificar($op($fact,null,'crear',$body) === $id,'Alta idempotente');
    $rechazar(409,fn() => $op($fact,null,'crear',['producto'=>'Otro']+$body));
    $rechazar(403,fn() => $service->detalleFlujo($lab,$id));
    $item = $service->detalleFlujo($fact,$id)['items'][0]['id'];
    $a = ['item_id'=>$item,'unidad'=>'L'];
    $op($fact,$id,'origen',['tipo'=>'FACTURA','folio'=>"SIM-F-20-$serie"]+$a);
    $op($fact,$id,'regularizar',['tipo'=>'NOTA_CREDITO','folio'=>"SIM-NC-20-$serie",'cantidad'=>'20']+$a);
    $op($fact,$id,'cerrar-comercial');
    $d = $service->detalleFlujo($fact,$id);
    $verificar($d['cabecera']['estado_comercial'] === 'CERRADA' && $d['cabecera']['estado_fisico'] === 'NO_RECIBIDO','Cierre comercial previo');
    $rechazar(403,fn() => $op($bodega,$id,'movimiento'));
    $op($bodega,$id,'recibir',['cantidad'=>'12','condicion'=>'ABIERTO']+$a);
    $op($bodega,$id,'recibir',['cantidad'=>'3','condicion'=>'EN_DUDA','descripcion_condicion'=>'PRUEBA condición dudosa']+$a);
    $rechazar(422,fn() => $op($bodega,$id,'fin-recepcion'));
    $op($bodega,$id,'fin-recepcion',['motivo'=>'PRUEBA diferencia de cinco litros']);
    $d = $service->detalleFlujo($bodega,$id);
    $verificar(count($d['partidas']) === 2 && $d['items'][0]['cantidad_recibida'] === '15.0000','Recepción parcial de 15');
    $verificar(isset($d['cabecera']['folio_origen']) && !$d['resoluciones'] && !isset($d['items'][0]['cantidad_documento']),
        'Bodega ve el folio para operar y carece de información comercial reservada');
    foreach ($d['partidas'] as $p) $op($fact,$id,'direccionar',['partida_id'=>$p['id']]);
    $d = $service->detalleFlujo($lab,$id);
    $verificar(count($d['partidas']) === 2,'Laboratorio solo ve PNC');
    foreach ($d['partidas'] as $i=>$p) {
        $op($lab,$id,'evaluar',['partida_id'=>$p['id'],'cantidad'=>$i ? '3' : '12','unidad'=>'L',
            'resultado'=>'OBSERVADO','dictamen'=>'PRUEBA DEV-S.8','destinos'=>$i ? ['PNC'=>'3'] : ['BOD101'=>'10','PNC'=>'2']]);
    }
    $op($fact,$id,'movimiento',['tipo'=>'INGRESO','folio'=>"SIM-E-20-$serie",'destino'=>'PNC','cantidad'=>'20']+$a);
    $op($fact,$id,'movimiento',['tipo'=>'CONSUMO_INTERNO','folio'=>"SIM-C-5-$serie",'cantidad'=>'5']+$a);
    $rechazar(409,fn() => $op($fact,$id,'movimiento',['tipo'=>'CONSUMO_INTERNO','folio'=>"SIM-C-16-$serie",'cantidad'=>'16']+$a));
    $op($fact,$id,'movimiento',['tipo'=>'TRASLADO','folio'=>"SIM-T-10-$serie",'destino'=>'BOD101','cantidad'=>'10']+$a);
    $rechazar(409,fn() => $op($fact,$id,'cerrar-fisico'));
    foreach ($service->detalleFlujo($bodega,$id)['movimientos'] as $m) {
        if ($m['tipo_operacion'] !== 'CONSUMO_INTERNO') $op($bodega,$id,'confirmar',['movimiento_id'=>$m['id']]);
    }
    $op($fact,$id,'cerrar-fisico');
    $d = $service->detalleFlujo($fact,$id);
    $verificar($d['cabecera']['cerrado_en'] !== null && count($d['partidas']) === 2 && $d['items'][0]['cantidad_recibida'] === '15.0000',
        'Cierre 20/15/5 y confirmaciones sin duplicar recepciones');
    $verificar(count($d['movimientos']) === 3 && $d['resoluciones'][0]['cantidad'] === '20.0000','NC separada de inventario');
    $rechazar(403,fn() => $op($fact,$id,'reabrir',['dimension'=>'fisica','motivo'=>'PRUEBA']));
    $previo = $db->fetchAll("SELECT id FROM usuario_permiso WHERE usuario_id=? AND permiso='devoluciones_reabrir'",[$usuario]);
    if ($previo) throw new LogicException('La cuenta de prueba ya tiene permiso individual en la copia.');
    $admin = ['id'=>$usuario,'area'=>'administracion','is_admin'=>1];
    $db->execute("INSERT INTO usuario_permiso (usuario_id,permiso) VALUES (?,'devoluciones_reabrir')",[$usuario]);
    try {
        $op($fact,$id,'reabrir',['dimension'=>'fisica','motivo'=>'PRUEBA reapertura']);
        $d = $service->detalleFlujo($fact,$id);
        $verificar($d['cabecera']['estado_comercial']==='CERRADA' && !$d['cabecera']['cerrado_en'],'Reapertura física independiente');
        $op($lab,$id,'rectificar-evaluacion',['partida_id'=>$d['partidas'][1]['id'],'cantidad'=>'3','unidad'=>'L',
            'resultado'=>'OBSERVADO','dictamen'=>'PRUEBA dictamen rectificado','destinos'=>['PNC'=>'3'],'motivo'=>'PRUEBA corrección']);
        $nuevo = $service->detalleFlujo($lab,$id);
        $verificar($nuevo['partidas'][1]['dictamen']==='PRUEBA dictamen rectificado' && count($nuevo['partidas'])===2,
            'La rectificación conserva partidas y expone el último dictamen');
        $op($fact,$id,'cerrar-fisico');
    } finally {
        $service->permisoFlujo($admin,['usuario_id'=>$usuario,'activo'=>false,'motivo'=>'Fin de prueba en copia aislada']);
    }
    $id2 = $op($bodega,null,'crear',['cliente'=>"PRUEBA DEV-S.8 $serie",'producto'=>'PRUEBA sellado','cantidad'=>'1','unidad'=>'L','condicion'=>'SELLADO_APTO']);
    $d2 = $service->detalleFlujo($bodega,$id2);
    $op($bodega,$id2,'fin-recepcion');
    $op($fact,$id2,'direccionar',['partida_id'=>$d2['partidas'][0]['id']]);
    $rechazar(403,fn() => $service->detalleFlujo($lab,$id2));
    $item2 = $d2['items'][0]['id'];
    $op($fact,$id2,'movimiento',['tipo'=>'INGRESO','destino'=>'BOD102','cantidad'=>'1','unidad'=>'L','item_id'=>$item2,'folio'=>"SIM-E-1-$serie"]);
    $op($bodega,$id2,'confirmar',['movimiento_id'=>$service->detalleFlujo($bodega,$id2)['movimientos'][0]['id']]);
    $op($fact,$id2,'cerrar-fisico');
    $d2 = $service->detalleFlujo($fact,$id2);
    $verificar($d2['cabecera']['estado_fisico'] === 'CERRADO' && $d2['cabecera']['estado_comercial'] === 'BORRADOR','Cierre físico anterior al comercial');
    $op($fact,$id2,'origen',['tipo'=>'FACTURA','folio'=>"SIM-F-1-$serie",'item_id'=>$item2]);
    $op($fact,$id2,'regularizar',['tipo'=>'SIN_MODIFICACION','motivo'=>'PRUEBA sin NC después de cerrar lo físico','cantidad'=>'1','item_id'=>$item2]);
    $op($fact,$id2,'cerrar-comercial');
    $verificar($service->detalleFlujo($fact,$id2)['cabecera']['cerrado_en'] !== null,'Completar documento y cierre comercial después del físico');
    $vendedorLocal = $db->fetchAll("SELECT u.id,TRIM(uv.cod_vendedor) codigo FROM usuario_vendedor uv JOIN usuario u ON u.id=uv.usuario_id
        WHERE u.is_active=1 AND (u.area='ventas' OR EXISTS (SELECT 1 FROM usuario_perfil up JOIN perfil p ON p.id=up.perfil_id
        WHERE up.usuario_id=u.id AND up.activo=1 AND p.activo=1 AND p.codigo='ventas')) LIMIT 1")[0] ?? null;
    if (!$vendedorLocal) throw new LogicException('Se requiere un vendedor local para la prueba de validación.');
    $s = [];
    for ($i=0;$i<2;$i++) {
        $eid = $op($fact,null,'crear',['cliente'=>"PRUEBA DEV-S.8 compartida $serie",'producto'=>'PRUEBA compartida']);
        $iid = $service->detalleFlujo($fact,$eid)['items'][0]['id'];
        $s[$i] = [$eid,$iid];
        $op($fact,$eid,'origen',['tipo'=>'GUIA','folio'=>"SIM-G-29-$serie",'codigo_vendedor'=>$vendedorLocal['codigo'],'cantidad'=>'10','item_id'=>$iid,'unidad'=>'L']);
        $op($fact,$eid,'regularizar',['tipo'=>'NOTA_CREDITO','folio'=>"SIM-NC-14-$serie",'factura_relacionada'=>"SIM-F-29-$serie",'cantidad'=>'7','item_id'=>$iid]);
        $op($fact,$eid,'regularizar',['tipo'=>'SIN_MODIFICACION','motivo'=>'PRUEBA sin NC','cantidad'=>'3','item_id'=>$iid]);
    }
    [$eid,$iid] = $s[1];
    $vendedor = ['id'=>(int)$vendedorLocal['id'],'area'=>'ventas'];
    $op($fact,$eid,'solicitar',['vendedor_usuario_id'=>$vendedor['id'],'motivo'=>'PRUEBA validación']);
    $rechazar(409,fn() => $op($fact,$eid,'cerrar-comercial'));
    $validacion = $service->detalleFlujo($vendedor,$eid)['validaciones'][0]['id'];
    $op($vendedor,$eid,'responder',['validacion_id'=>$validacion,'resultado'=>'CONFIRMACION','respuesta'=>'PRUEBA confirmada']);
    $rechazar(409,fn() => $op($fact,$eid,'cerrar-comercial'));
    $op($fact,$eid,'aclarar',['validacion_id'=>$validacion,'motivo'=>'PRUEBA aclaración']);
    $nuevaValidacion = array_values(array_filter($service->detalleFlujo($vendedor,$eid)['validaciones'],fn($v)=>$v['estado']==='PENDIENTE'))[0];
    $verificar((int)$nuevaValidacion['aclaracion_de_id']===(int)$validacion,'La aclaración conserva la solicitud y respuesta previas');
    $op($vendedor,$eid,'responder',['validacion_id'=>$nuevaValidacion['id'],'resultado'=>'CONFIRMACION','respuesta'=>'PRUEBA aclarada']);
    $op($fact,$eid,'aceptar',['validacion_id'=>$nuevaValidacion['id']]);
    $prueba = $service->detalleFlujo($fact,$eid);
    $verificar(count($prueba['resoluciones'])===2 && in_array('VALIDADO',array_column($prueba['validaciones'],'estado'),true),
        'NC compartida parcial y sin NC conciliadas, vendedor aceptado');
    $op($fact,$eid,'solicitar',['vendedor_usuario_id'=>$vendedor['id'],'motivo'=>'PRUEBA segunda solicitud']);
    $pendiente = array_values(array_filter($service->detalleFlujo($fact,$eid)['validaciones'],fn($v)=>$v['estado']==='PENDIENTE'))[0];
    $rechazar(403,fn()=>$op($vendedor,$eid,'retirar-validacion',['validacion_id'=>$pendiente['id'],'motivo'=>'PRUEBA']));
    $op($fact,$eid,'retirar-validacion',['validacion_id'=>$pendiente['id'],'motivo'=>'PRUEBA ya no se requiere']);
    $gestiones = array_column($service->detalleFlujo($fact,$eid)['validaciones'],'estado','id');
    $verificar($gestiones[$pendiente['id']]==='CANCELADO','Retiro justificado conserva la validación en el expediente');
    $op($fact,$eid,'cerrar-comercial');
    $eid3 = $op($fact,null,'crear',['cliente'=>"PRUEBA DEV-S.8 exceso $serie",'producto'=>'PRUEBA compartida']);
    $iid3 = $service->detalleFlujo($fact,$eid3)['items'][0]['id'];
    $rechazar(409,fn() => $op($fact,$eid3,'origen',['tipo'=>'GUIA','folio'=>"SIM-G-29-$serie",'cantidad'=>'10','item_id'=>$iid3,'unidad'=>'L']));
    $rechazar(422,fn() => $op($fact,$eid3,'origen',['tipo'=>'FACTURA','folio'=>'SIM-F-1-AMBIGUO','item_id'=>$iid3]));
    $op($fact,$eid3,'regularizar',['tipo'=>'NOTA_CREDITO','folio'=>'PENDIENTE-'.$serie,'cantidad'=>'1','item_id'=>$iid3]);
    $rechazar(409,fn() => $op($fact,$eid3,'cerrar-comercial'));
    $adminSolo = ['id'=>$usuario,'area'=>'administracion','is_admin'=>1];
    $verificar(in_array($id,array_column($service->listaFlujo($adminSolo,[]),'id')) &&
        $service->detalleFlujo($adminSolo,$id)['cabecera']['id']===$id,'Administración consulta general');
    $rechazar(403,fn() => $op($adminSolo,null,'crear',['producto'=>'PRUEBA']));
    $multi = 'SIM-F-20-MULTI' . $serie;
    $consulta = $service->buscarFlujo($bodega,['tipo'=>'FACTURA','folio'=>$multi]);
    $documento = $service->buscarFlujo($bodega,['tipo'=>'FACTURA','folio'=>$multi,'opcion'=>$consulta[0]['opcion']])[0];
    $verificar(count($documento['lineas'])===2 && !isset($documento['nroint']) && !isset($documento['lineas'][0]['precio']),
        'Bodega selecciona varias líneas sin identidad interna ni precios');
    $motivoId = $service->contextoFlujo($fact)['motivos'][0]['id'];
    $dSolicitud = $op($fact,null,'crear',['tipo'=>'FACTURA','folio'=>$multi,'opcion'=>'A','motivo_id'=>$motivoId,'seleccion'=>[
        'SIM-A'=>['cantidad'=>'12'],'SIM-A-2'=>['cantidad'=>'9'],
    ]]);
    $det = $service->detalleFlujo($fact,$dSolicitud);
    $verificar(count($det['items'])===2 && $det['cabecera']['folio_origen']===$multi && !$det['partidas'],
        'Alta documental carga automáticamente cliente y productos sin recepción');
    $mismo = $service->buscarFlujo($bodega,['tipo'=>'FACTURA','folio'=>$multi,'opcion'=>'A'])[0];
    $verificar($mismo['lineas'][0]['saldo']==='8.0000' && (int)$mismo['previas'][0]['id']===$dSolicitud,'Saldo y solicitud existente');
    $rechazar(409,fn() => $op($fact,null,'crear',['tipo'=>'FACTURA','folio'=>$multi,'opcion'=>'A','motivo_id'=>$motivoId,'seleccion'=>[
        'SIM-A'=>['cantidad'=>'1'],
    ]]));
    $rechazar(409,fn() => $op($fact,null,'crear',['tipo'=>'FACTURA','folio'=>$multi,'opcion'=>'A','motivo_id'=>$motivoId,'nueva_parcial'=>true,'seleccion'=>[
        'SIM-A'=>['cantidad'=>'9'],
    ]]));
    $bodId = $op($bodega,null,'crear',['modo'=>'recepcion','tipo'=>'FACTURA','folio'=>$multi,'opcion'=>'A','nueva_parcial'=>true,'seleccion'=>[
        'SIM-A'=>['cantidad'=>'2','condicion'=>'SELLADO_APTO'],
        'SIM-A-2'=>['cantidad'=>'1','condicion'=>'ABIERTO'],
    ]]);
    $dBod = $service->detalleFlujo($bodega,$bodId);
    $verificar(count($dBod['partidas'])===2 && count(array_unique(array_column($dBod['partidas'],'recepcion_id')))===1,
        'Recepción documental de dos productos en una sola recepción');
    $filaBod = $service->listaFlujo($bodega,['buscar'=>$dBod['cabecera']['numero']])[0];
    $verificar($filaBod['accion_pendiente']===$dBod['cabecera']['accion_pendiente'] &&
        $filaBod['areas_pendientes']===$dBod['cabecera']['areas_pendientes'],'Bandeja y detalle comparten cálculo');
    $pagina = null;
    $bandeja = $service->listaFlujo($bodega,['pagina'=>'1','estado'=>'en-proceso'],$pagina);
    $verificar(count($bandeja)<=15 && $pagina['total']>=count($bandeja) && $pagina['finalizadas']===0 &&
        !array_filter(array_slice($bandeja,0,min(15,$pagina['propias'])),fn($fila)=>!$fila['tarea_propia']),
        'Paginación y conteos respetan filtro y prioridad de Bodega');
    $op($bodega,$dSolicitud,'recibir',['recepciones'=>[
        $det['items'][0]['id']=>['cantidad'=>'1','unidad'=>'L','condicion'=>'SELLADO_APTO'],
        $det['items'][1]['id']=>['cantidad'=>'2','unidad'=>'L','condicion'=>'ABIERTO'],
    ]]);
    $detalleRec = $service->detalleFlujo($bodega,$dSolicitud);
    $verificar(count($detalleRec['partidas'])===2 && count(array_unique(array_column($detalleRec['partidas'],'recepcion_id')))===1,
        'Recepción de varias líneas sobre una solicitud ya existente');
    $op($fact,$bodId,'direccionar',['partida_id'=>$dBod['partidas'][0]['id']]);
    $op($fact,$bodId,'movimiento',['tipo'=>'INGRESO','destino'=>'BOD102','cantidad'=>'2','unidad'=>'L',
        'item_id'=>$dBod['items'][0]['id'],'folio'=>"SIM-E-2-DIF$serie"]);
    $mid = $service->detalleFlujo($bodega,$bodId)['movimientos'][0]['id'];
    $op($bodega,$bodId,'informar-diferencia',['movimiento_id'=>$mid,'motivo'=>'PRUEBA diferencia']);
    $rechazar(409,fn()=>$op($bodega,$bodId,'confirmar',['movimiento_id'=>$mid]));
    $op($fact,$bodId,'resolver-diferencia',['movimiento_id'=>$mid,'motivo'=>'PRUEBA conciliada']);
    $op($bodega,$bodId,'confirmar',['movimiento_id'=>$mid]);
    $verificar(count($service->detalleFlujo($bodega,$bodId)['partidas'])===2,'Confirmación tras resolver diferencias sin duplicar recepciones');
    $op($fact,$bodId,'direccionar',['partida_id'=>$dBod['partidas'][1]['id']]);
    $evaluar = ['partida_id'=>$dBod['partidas'][1]['id'],'cantidad'=>'999','unidad'=>'ML','numerador'=>'1000','denominador'=>'1',
        'motivo_equivalencia'=>'PRUEBA 1 L equivale a 1000 mL','resultado'=>'OBSERVADO','dictamen'=>'PRUEBA cambio de unidades'];
    $rechazar(422,fn()=>$op($lab,$bodId,'evaluar',$evaluar+['destinos'=>['PNC'=>'999']]));
    $rechazar(422,fn()=>$op($lab,$bodId,'evaluar',$evaluar+['destinos'=>['PNC'=>'1000'],'justificacion_diferencia'=>'PRUEBA merma']));
    $op($lab,$bodId,'evaluar',$evaluar+['destinos'=>['PNC'=>'999'],'justificacion_diferencia'=>'PRUEBA merma de 1 mL']);
    $info = $service->detalleFlujo($lab,$bodId)['partidas'][0];
    $verificar($info['cantidad']==='1.0000' && $info['cantidad_efectiva']==='999.0000' && $info['unidad_efectiva']==='ML',
        'La equivalencia y su diferencia conservan la recepción original');
    $pin = ['item_id'=>$dBod['items'][1]['id'],'unidad'=>'L'];
    $op($fact,$bodId,'movimiento',['tipo'=>'INGRESO','destino'=>'PNC','folio'=>"SIM-E-1-EQ$serie",'cantidad'=>'1']+$pin);
    $op($fact,$bodId,'movimiento',['tipo'=>'CONSUMO_INTERNO','folio'=>"SIM-C-1-EQ$serie",'cantidad'=>'0.001']+$pin);
    $op($bodega,$bodId,'fin-recepcion');
    foreach ($service->detalleFlujo($bodega,$bodId)['movimientos'] as $mov) {
        if ($mov['tipo_operacion']==='INGRESO' && !$mov['confirmado_en']) $op($bodega,$bodId,'confirmar',['movimiento_id'=>$mov['id']]);
    }
    $op($fact,$bodId,'cerrar-fisico');
    $verificar($service->detalleFlujo($fact,$bodId)['cabecera']['estado_fisico']==='CERRADO','Cierre físico concilia cantidades invertidas con equivalencia explícita');
    $coincidencias = $service->buscarFlujo($fact,['tipo'=>'FACTURA','folio'=>'SIM-F-20-MISMABODEGA']);
    $verificar(count($coincidencias)===2 && $coincidencias[0]['bodega']===$coincidencias[1]['bodega'] &&
        $coincidencias[0]['opcion']!==$coincidencias[1]['opcion'],'Coincidencias en una misma bodega con referencias distintas');
    $provisional = ['modo'=>'recepcion','cliente'=>"PRUEBA recepción provisional $serie",'productos'=>[
        ['producto'=>'PRUEBA primero','cantidad'=>'2','unidad'=>'L','condicion'=>'SELLADO_APTO'],
        ['producto'=>'PRUEBA segundo','cantidad'=>'1','unidad'=>'UN','condicion'=>'DANADO','descripcion_condicion'=>'PRUEBA daño'],
    ],'clave_operacion'=>$clave()];
    $alta = $service->operarFlujo($bodega,null,'crear',$provisional);
    $repetida = $service->operarFlujo($bodega,null,'crear',$provisional);
    $previas = $service->recepcionesPreviasFlujo($bodega,['cliente'=>$provisional['cliente']]);
    $dProvisional = $service->detalleFlujo($bodega,$alta['id']);
    $verificar($alta===$repetida && $alta['recepcion_id'] && count($dProvisional['partidas'])===2 &&
        (int)$previas[0]['id']===$alta['id'],'Alta provisional múltiple conserva recepción idempotente y detecta expedientes abiertos');
    $rechazar(409,fn() => $op($bodega,null,'crear',array_replace($provisional,['clave_operacion'=>$clave()])));
    $nuevo = $op($bodega,null,'crear',['cliente'=>"PRUEBA DEV-S.9.6 $serie",'producto'=>'PRUEBA guía pendiente',
        'cantidad'=>'1','unidad'=>'L','condicion'=>'SELLADO_APTO']);
    $op($bodega,$nuevo,'fin-recepcion');
    $dato = $service->detalleFlujo($fact,$nuevo);
    $op($fact,$nuevo,'direccionar',['partida_id'=>$dato['partidas'][0]['id'],'vincular_entrada'=>true]);
    $dato = $service->detalleFlujo($bodega,$nuevo);
    $mov = $dato['movimientos'][0];
    $verificar($mov['documento_folio']===null && $mov['tipo_operacion']==='INGRESO' && $mov['destino']==='BOD102' &&
        in_array('Bodega',$dato['cabecera']['areas_pendientes'],true) && in_array('Facturación',$dato['cabecera']['areas_pendientes'],true),
        'Dirección guarda destino pendiente de folio y genera tareas concurrentes');
    $op($bodega,$nuevo,'confirmar',['movimiento_id'=>$mov['id']]);
    $rechazar(409,fn()=>$op($fact,$nuevo,'cerrar-fisico'));
    $rechazar(403,fn()=>$op($bodega,$nuevo,'verificar-movimiento',['movimiento_id'=>$mov['id']]));
    $op($fact,$nuevo,'verificar-movimiento',['movimiento_id'=>$mov['id'],'folio'=>"SIM-E-1-OK$serie"]);
    $f = $service->detalleFlujo($fact,$nuevo);
    $verificar(count($f['partidas'])===1 && $f['items'][0]['cantidad_recibida']==='1.0000' &&
        count($f['movimientos'])===1 && $f['movimientos'][0]['confirmado_en']!==null,
        'La reverificación actualiza el movimiento y conserva la recepción y confirmación originales');
    $op($fact,$nuevo,'cerrar-fisico');
    $itemNuevo=$f['items'][0]['id'];
    $op($fact,$nuevo,'origen',['item_id'=>$itemNuevo,'tipo'=>'FACTURA','folio'=>"SIM-F-1-OK$serie"]);
    $op($fact,$nuevo,'regularizar',['item_id'=>$itemNuevo,'tipo'=>'NOTA_CREDITO','folio'=>"SIM-NC-1-OK$serie",'cantidad'=>'1','guardar_pendiente'=>true]);
    $f = $service->detalleFlujo($fact,$nuevo);
    $verificar(!$f['cierres']['comercial']['habilitado'] && $f['resoluciones'][0]['estado_verificacion']==='PENDIENTE',
        'La NC pendiente impide solamente el cierre comercial');
    $rechazar(409,fn()=>$op($fact,$nuevo,'verificar-nc',['resolucion_id'=>$f['resoluciones'][0]['id'],'cantidad'=>'0.5']));
    $op($fact,$nuevo,'verificar-nc',['resolucion_id'=>$f['resoluciones'][0]['id']]);
    $op($fact,$nuevo,'cerrar-comercial');
    $f = $service->detalleFlujo($fact,$nuevo);
    $verificar($f['cabecera']['cerrado_en']!==null && count($f['resoluciones'])===1 &&
        $f['seguimiento'][3]['estado']==='completo' && !$f['validaciones'],'La verificación de la NC conserva el registro y habilita el cierre manual');

    $serie98 = 'Q' . $serie;
    $caso180 = $op($bodega,null,'ingresar',['modo'=>'recepcion','tipo'=>'FACTURA','folio'=>"SIM-F-180-$serie98",'opcion'=>'A',
        'seleccion'=>['SIM-A'=>['cantidad'=>'180','condicion'=>'ABIERTO','motivo_id'=>$motivoId]]]);
    $d180 = $service->detalleFlujo($fact,$caso180);
    $item180 = $d180['items'][0]['id'];
    $verificar($d180['cabecera']['etapa_actual']==='Aprobación' && $d180['cabecera']['accion_pendiente']['accion']==='Aprobar y derivar devolución'
        && count($d180['partidas'])===1,'El ingreso de Bodega queda pendiente de aprobación');
    $rechazar(403,fn()=>$op($bodega,$caso180,'aprobar',[]));
    $rechazar(409,fn()=>$op($bodega,$caso180,'recibir',['item_id'=>$item180]));
    $aprobacion = ['folio'=>"SIM-E-180-$serie98",'productos'=>[$item180=>['destino'=>'PNC','cantidad'=>'180']]];
    $rechazar(422,fn()=>$op($fact,$caso180,'aprobar',['productos'=>[$item180=>['destino'=>'BOD102']]]));
    $op($fact,$caso180,'aprobar',$aprobacion);
    $d180 = $service->detalleFlujo($fact,$caso180);
    $verificar($d180['cabecera']['etapa_actual']==='Destino' && $d180['movimientos'][0]['destino']==='PNC'
        && $d180['movimientos'][0]['cantidad']==='180.0000','Aprobación y Guía de Entrada directas a PNC');
    $regularizacion=['item_id'=>$item180,'tipo'=>'SIN_MODIFICACION','motivo'=>'PRUEBA: sin Nota de Crédito'];
    $rechazar(409,fn()=>$op($fact,$caso180,'regularizar',$regularizacion+['cantidad'=>'200']));
    $rechazar(409,fn()=>$op($fact,$caso180,'regularizar',[
        'item_id'=>$item180,'tipo'=>'NOTA_CREDITO','folio'=>"SIM-NC-200-$serie98",'cantidad'=>'200','guardar_pendiente'=>true,
    ]));
    $rechazar(422,fn()=>$op($fact,$caso180,'regularizar',$regularizacion+['cantidad'=>'-1']));
    $rechazar(422,fn()=>$op($fact,$caso180,'regularizar',$regularizacion+['cantidad'=>'0']));
    $op($fact,$caso180,'regularizar',$regularizacion+['cantidad'=>'100']);
    $verificar($service->detalleFlujo($fact,$caso180)['items'][0]['saldo_comercial']==='80.0000','Una regularización por 100 reserva saldo y deja 80 L');
    $rechazar(409,fn()=>$op($fact,$caso180,'regularizar',$regularizacion+['cantidad'=>'100']));
    $rechazar(409,fn()=>$op($fact,$caso180,'cerrar-comercial'));
    $op($fact,$caso180,'regularizar',$regularizacion+['cantidad'=>'80']);
    $comercial180=$service->detalleFlujo($fact,$caso180);
    $verificar($comercial180['items'][0]['saldo_comercial']==='0.0000' && $comercial180['cierres']['comercial']['habilitado'] &&
        !$comercial180['cierres']['fisico']['habilitado'] && count(array_unique(array_column($comercial180['resoluciones'],'secuencia')))===2 &&
        $comercial180['resoluciones'][0]['creado_en'],'Quedan 0 L con dos regularizaciones identificables y cierre comercial independiente');
    $rechazar(409,fn()=>$op($fact,$caso180,'regularizar',$regularizacion+['cantidad'=>'1']));
    $op($fact,$caso180,'rectificar-nc',['resolucion_id'=>$comercial180['resoluciones'][0]['id'],'motivo'=>'PRUEBA: corregir primera regularización']);
    $rectificado180=$service->detalleFlujo($fact,$caso180);
    $verificar($rectificado180['items'][0]['saldo_comercial']==='100.0000' && !$rectificado180['cierres']['comercial']['habilitado'],
        'La rectificación recalcula el saldo y vuelve a bloquear el cierre comercial');
    $op($fact,$caso180,'regularizar',$regularizacion+['cantidad'=>'100']);
    $op($fact,$caso180,'cerrar-comercial');
    $rechazar(409,fn()=>$op($bodega,$caso180,'confirmar',['movimiento_id'=>$d180['movimientos'][0]['id']]));
    $d180 = $service->detalleFlujo($lab,$caso180);
    $evaluacion = ['partida_id'=>$d180['partidas'][0]['id'],'cantidad'=>'175','unidad'=>'L','resultado'=>'OBSERVADO',
        'dictamen'=>'PRUEBA: dos tambores aptos y uno parcialmente recuperable','justificacion_diferencia'=>'PRUEBA: 5 L utilizados',
        'consumo_previo'=>true,'destinos'=>['BOD102'=>'120','BOD101'=>'55'],'clave_operacion'=>$clave()];
    $rechazar(422,fn()=>$op($lab,$caso180,'evaluar',['destinos'=>['BOD102'=>'120','BOD101'=>'60']]+$evaluacion));
    $rechazar(422,fn()=>$op($lab,$caso180,'evaluar',['cantidad'=>'174']+$evaluacion));
    $rechazar(422,fn()=>$op($lab,$caso180,'evaluar',['destinos'=>['BOD102'=>'176','PNC'=>'-1']]+$evaluacion));
    $rechazar(422,fn()=>$op($lab,$caso180,'evaluar',['justificacion_diferencia'=>' ']+$evaluacion));
    $rechazar(422,fn()=>$op($lab,$caso180,'evaluar',['consumo_previo'=>false]+$evaluacion));
    $rechazar(422,fn()=>$op($lab,$caso180,'evaluar',['cantidad'=>'180','destinos'=>['BOD102'=>'120','BOD101'=>'60']]+$evaluacion));
    $op($lab,$caso180,'evaluar',$evaluacion);
    $op($lab,$caso180,'evaluar',$evaluacion);
    $porDestino=[];
    foreach ($service->detalleFlujo($fact,$caso180)['movimientos'] as $m) {
        if ($m['tarea_tecnica']) $porDestino[$m['destino'] ?? $m['tipo_operacion']]=$m;
    }
    $verificar(count($porDestino)===3 && $porDestino['BOD102']['cantidad']==='120.0000' &&
        $porDestino['BOD101']['cantidad']==='55.0000' && $porDestino['CONSUMO_INTERNO']['cantidad']==='5.0000',
        'La evaluación genera exactamente tres tareas idempotentes');
    $rechazar(409,fn()=>$op($fact,$caso180,'cerrar-fisico'));
    $mov102tecnico=$porDestino['BOD102']['id'];
    $mov101tecnico=$porDestino['BOD101']['id'];
    $movConsumo=$porDestino['CONSUMO_INTERNO']['id'];
    $op($bodega,$caso180,'confirmar-destinos',['movimientos'=>[$mov102tecnico,$mov101tecnico]]);
    $movimientos180=array_column($service->detalleFlujo($fact,$caso180)['movimientos'],null,'id');
    $verificar($movimientos180[$mov102tecnico]['confirmado_en'] && $movimientos180[$mov101tecnico]['confirmado_en'] &&
        !$movimientos180[$movConsumo]['confirmado_en'] && $movimientos180[$mov102tecnico]['estado_verificacion']==='PENDIENTE' &&
        count(array_filter($movimientos180,fn($m)=>$m['estado_verificacion']==='PENDIENTE'))===3,
        'Los destinos confirmados conservan la verificación pendiente y la salida de consumo no requiere confirmación');
    $op($fact,$caso180,'guardar-documentos',['documentos'=>[$mov102tecnico=>[
        'folio'=>'9000001','fecha'=>'2026-12-21','guardar_pendiente'=>true,'cantidad'=>'1','destino'=>'PNC',
    ]]]);
    $m=array_column($service->detalleFlujo($fact,$caso180)['movimientos'],null,'id')[$mov102tecnico];
    $verificar($m['documento_folio']==='9000001' && $m['fecha_documento']==='2026-12-21' && $m['cantidad']==='120.0000' &&
        $m['destino']==='BOD102' && $m['confirmado_en'] && $m['estado_verificacion']==='PENDIENTE',
        'Referencia pendiente persiste en la misma fila con fecha, cantidad y confirmación física');
    $rechazar(422,fn()=>$service->buscarFlujo($fact,['tipo'=>'TRASLADO','folio'=>'9000001']));
    $rechazar(403,fn()=>$op($lab,$caso180,'guardar-documentos',['documentos'=>[$mov102tecnico=>[]]]));
    $rechazar(409,fn()=>$op($fact,$caso180,'cerrar-fisico'));
    $rectificacion=$evaluacion;
    unset($rectificacion['clave_operacion']);
    $rectificacion['motivo']='PRUEBA: ajuste de clasificación';
    $rectificacion['destinos']=['BOD102'=>'119','BOD101'=>'56'];
    $rechazar(409,fn()=>$op($lab,$caso180,'rectificar-evaluacion',$rectificacion));
    $op($fact,$caso180,'guardar-documentos',['documentos'=>[
        $mov102tecnico=>['folio'=>"SIM-T-120-$serie98",'fecha'=>'2026-12-21'],
        $mov101tecnico=>['folio'=>"SIM-T-55-$serie98",'fecha'=>'2026-12-21'],
        $movConsumo=>['folio'=>"SIM-C-5-$serie98",'fecha'=>'2026-12-21'],
    ]]);
    $op($fact,$caso180,'cerrar-fisico');
    $d180=$service->detalleFlujo($fact,$caso180);
    $saldo=0;
    foreach($d180['movimientos'] as $m){
        if($m['destino']==='PNC')$saldo+=(int)$m['cantidad'];
        if($m['origen']==='PNC')$saldo-=(int)$m['cantidad'];
    }
    $verificar($saldo===0 && count($d180['partidas'])===1 && $d180['partidas'][0]['cantidad']==='180.0000' &&
        $d180['partidas'][0]['cantidad_efectiva']==='175.0000' && count($d180['partidas'][0]['clasificaciones'])===2
        && $d180['seguimiento'][3]['estado']==='completo','Caso 180/175/5: cero saldo, sin duplicar recepción ni clasificar la pérdida como PNC definitivo');

    $serieDirecta='A'.$serie;
    $directa=$op($bodega,null,'ingresar',['modo'=>'recepcion','tipo'=>'FACTURA','folio'=>"SIM-F-2-$serieDirecta",'opcion'=>'A',
        'seleccion'=>['SIM-A'=>['cantidad'=>'2','condicion'=>'SELLADO_APTO','motivo_id'=>$motivoId]]]);
    $iDirecta=$service->detalleFlujo($fact,$directa)['items'][0]['id'];
    $op($fact,$directa,'aprobar',['folio'=>"SIM-E-2-$serieDirecta",'productos'=>[$iDirecta=>['destino'=>'BOD102']]]);
    $mDirecto=$service->detalleFlujo($bodega,$directa)['movimientos'][0]['id'];
    $op($bodega,$directa,'informar-diferencia',['movimiento_id'=>$mDirecto,'cantidad_fisica'=>'1.5','unidad_fisica'=>'L','motivo'=>'PRUEBA reconteo']);
    $diferencia=$service->detalleFlujo($fact,$directa)['movimientos'][0]['diferencia'];
    $verificar($diferencia['cantidad']==='1.5000','Bodega informa cantidad efectiva y Facturación recupera la diferencia');
    $rechazar(409,fn()=>$op($bodega,$directa,'confirmar-destinos',['movimientos'=>[$mDirecto]]));
    $op($fact,$directa,'resolver-diferencia',['movimiento_id'=>$mDirecto,'motivo'=>'PRUEBA se verificaron los 2 L tras el reconteo']);
    $op($bodega,$directa,'confirmar-destinos',['movimientos'=>[$mDirecto]]);
    $verificar($service->detalleFlujo($fact,$directa)['items'][0]['saldo_comercial']==='2.0000' &&
        !array_key_exists('saldo_comercial',$service->detalleFlujo($bodega,$directa)['items'][0]),'Saldo comercial exacto y reservado a Facturación');
    $op($fact,$directa,'regularizar',['item_id'=>$iDirecta,'tipo'=>'SIN_MODIFICACION','cantidad'=>'2','motivo'=>'PRUEBA sin NC']);
    $op($fact,$directa,'cerrar-ambas');
    $resultadoDirecto=$service->detalleFlujo($fact,$directa);
    $verificar($resultadoDirecto['items'][0]['saldo_comercial']==='0.0000','El saldo proyectado excluye cantidades ya regularizadas');
    $verificar(count($resultadoDirecto['partidas'])===1 && !$resultadoDirecto['partidas'][0]['evaluacion_id'] &&
        $resultadoDirecto['seguimiento'][3]['estado']==='completo','Ingreso directo a 102 finaliza sin segunda recepción ni Laboratorio');

    $serie102='B'.$serie;
    $antes102=$op($fact,null,'ingresar',['modo'=>'solicitud','tipo'=>'FACTURA','folio'=>"SIM-F-2-$serie102",'opcion'=>'A',
        'seleccion'=>['SIM-A'=>['cantidad'=>'2','motivo_id'=>$motivoId]]]);
    $d102=$service->detalleFlujo($fact,$antes102);
    $item102=$d102['items'][0]['id'];
    $op($fact,$antes102,'aprobar',['productos'=>[$item102=>['destino'=>'BOD102','cantidad'=>'2']]]);
    $d102=$service->detalleFlujo($bodega,$antes102);
    $verificar(!$d102['partidas'] && $d102['cabecera']['accion_pendiente']['accion']==='Confirmar ingreso a Bodega 102',
        'Una solicitud anticipada aprobada no es una recepción');
    $mov102=$d102['movimientos'][0]['id'];
    $op($bodega,$antes102,'confirmar-destinos',['movimientos'=>[$mov102]]);
    $rechazar(409,fn()=>$op($bodega,$antes102,'confirmar',['movimiento_id'=>$mov102]));
    $rechazar(409,fn()=>$op($fact,$antes102,'cerrar-fisico'));
    $rechazar(403,fn()=>$service->detalleFlujo($lab,$antes102));
    $op($fact,$antes102,'verificar-movimiento',['movimiento_id'=>$mov102,'folio'=>"SIM-E-2-$serie102"]);
    $op($fact,$antes102,'derivar-pnc',['item_id'=>$item102,'motivo'=>'PRUEBA: se detectó una condición sospechosa','folio'=>"SIM-T-2-$serie102"]);
    $d102=$service->detalleFlujo($bodega,$antes102);
    $op($bodega,$antes102,'confirmar',['movimiento_id'=>$d102['movimientos'][1]['id']]);
    $d102=$service->detalleFlujo($lab,$antes102);
    $verificar(count($d102['partidas'])===1 && $d102['partidas'][0]['cantidad']==='2.0000',
        'La derivación 102 a PNC habilita Laboratorio sin duplicar la recepción');

    $serie20='R'.$serie;
    $caso20=$op($fact,null,'ingresar',['tipo'=>'FACTURA','folio'=>"SIM-F-20-$serie20",'opcion'=>'A',
        'seleccion'=>['SIM-A'=>['cantidad'=>'20','motivo_id'=>$motivoId]]]);
    $item20=$service->detalleFlujo($fact,$caso20)['items'][0]['id'];
    $op($fact,$caso20,'aprobar',['folio'=>"SIM-E-20-$serie20",'productos'=>[$item20=>['destino'=>'PNC']]]);
    $d20=$service->detalleFlujo($lab,$caso20);
    $verificar($d20['cabecera']['accion_pendiente']['rol']==='laboratorio' && isset($d20['partidas'][0]['ingreso_pnc_id'])
        && $service->detalleFlujo($bodega,$caso20)['partidas']===[],'PNC anticipado se deriva a Laboratorio sin recepción ficticia');
    $op($fact,$caso20,'regularizar',['item_id'=>$item20,'tipo'=>'NC_TOTAL','folio'=>"SIM-NC-20-$serie20",'cantidad'=>'200']);
    $datos20=['ingreso_pnc_id'=>$d20['partidas'][0]['ingreso_pnc_id'],'cantidad'=>'15','unidad'=>'L',
        'resultado'=>'OBSERVADO','dictamen'=>'PRUEBA: clasificación','justificacion_diferencia'=>'PRUEBA: 5 L utilizados',
        'consumo_previo'=>true,'destinos'=>['BOD101'=>'10','PNC'=>'5']];
    $op($lab,$caso20,'evaluar',['consumo_previo'=>false,'motivo_diferencia'=>'PRUEBA: causa pendiente de determinar']+$datos20);
    $d20=$service->detalleFlujo($fact,$caso20);
    $verificar(count($d20['movimientos'])===2 && !str_contains($d20['partidas'][0]['dictamen'],'5 L utilizados') &&
        str_contains($d20['partidas'][0]['dictamen'],'causa pendiente de determinar'),'Una diferencia sin marcar no crea consumo ni conserva justificación residual');
    $rechazar(409,fn()=>$op($fact,$caso20,'cerrar-fisico'));
    unset($datos20['ingreso_pnc_id']);
    $op($lab,$caso20,'rectificar-evaluacion',['partida_id'=>$d20['partidas'][0]['id'],'motivo'=>'PRUEBA: se acreditó el consumo previo']+$datos20);
    $d20=$service->detalleFlujo($fact,$caso20);
    $traslado20=$d20['movimientos'][1]['id'];
    $consumo20=$d20['movimientos'][2]['id'];
    $op($fact,$caso20,'guardar-documentos',['documentos'=>[
        $traslado20=>['folio'=>"SIM-T-10-$serie20"],$consumo20=>['folio'=>"SIM-C-5-$serie20"],
    ]]);
    $op($bodega,$caso20,'confirmar-destinos',['movimientos'=>[$traslado20]]);
    $op($fact,$caso20,'cerrar-ambas');
    $d20=$service->detalleFlujo($fact,$caso20);
    $verificar(count($d20['movimientos'])===3 && count($d20['partidas'])===1 && $d20['partidas'][0]['cantidad']==='15.0000' &&
        $d20['items'][0]['cantidad_no_recibida']==='5.0000' && $d20['resoluciones'][0]['cantidad']==='20.0000' &&
        $d20['seguimiento'][3]['estado']==='completo','Caso 20/15/5: recepción real por 15, NC por 20 y cierre con 5 en PNC definitivo');

    $motivoMalEstado=(int)$db->fetchAll("SELECT id FROM devolucion_motivo WHERE codigo='DEV06'")[0]['id'];
    $partidaPrueba=['unidad'=>'L','cantidad'=>'12.1250','condicion'=>'SELLADO_APTO','motivo_id'=>$motivoMalEstado];
    $multi=$op($bodega,null,'ingresar',['modo'=>'recepcion','cliente'=>"PRUEBA DEV-S.20 $serie",'productos'=>[
        ['producto'=>'=1+1','codigo_producto'=>'000012']+$partidaPrueba,
        ['producto'=>'=1+1','codigo_producto'=>'000012']+$partidaPrueba,
        ['producto'=>'=1+1','codigo_producto'=>'000012']+$partidaPrueba,
        ['producto'=>'Producto distinto','codigo_producto'=>'000013','motivo_id'=>$motivoId]+$partidaPrueba,
    ]]);
    $itemsMulti=array_column($service->detalleFlujo($fact,$multi)['items'],'id');
    $destinosMulti=array_fill_keys($itemsMulti,['destino'=>'BOD102']);
    $destinosMulti[$itemsMulti[0]]=['destino'=>'PNC'];
    $op($fact,$multi,'aprobar',['productos'=>$destinosMulti]);
    $originales=$db->fetchAll('SELECT id,fecha,estado_comercial FROM devolucion WHERE id IN (?,?,?,?,?)',[$caso180,$caso20,$multi,$directa,$id2]);
    $motivosOriginales=$db->fetchAll('SELECT id,motivo_id FROM devolucion_item WHERE devolucion_id=? OR id=?',[$directa,$itemsMulti[2]]);
    $ano=random_int(2200,8900);
    $desde="$ano-03-01";
    $hasta="$ano-03-02";
    $periodo=compact('desde','hasta');
    try {
        $db->execute('UPDATE devolucion SET fecha=? WHERE id IN (?,?)',[$desde,$caso180,$multi]);
        $db->execute('UPDATE devolucion SET fecha=? WHERE id IN (?,?)',[$hasta,$caso20,$directa]);
        $db->execute("UPDATE devolucion SET fecha=?,estado_comercial='ANULADA' WHERE id=?",[$hasta,$id2]);
        $db->execute('UPDATE devolucion_item SET motivo_id=NULL WHERE devolucion_id=? OR id=?',[$directa,$itemsMulti[2]]);
        $stats=$service->estadisticasFlujo($fact,$periodo);
        $s=$stats['resumen'];
        $verificar($s['total']===4 && $s['mal_estado']===1 && $s['ingreso_pnc']===3 && $s['pnc_definitivo']===1 &&
            $s['contiene_simulados'] && !isset($stats['detalle']),'Período inclusivo, expediente anulado excluido e indicadores independientes');
        $porDestino=array_column($s['destinos'],'total','nombre');
        $verificar(($porDestino['PNC definitivo'] ?? 0)===1 && ($porDestino['Bodega 102'] ?? 0)===3 &&
            ($porDestino['Pendiente de clasificación o destino'] ?? 0)===1,'Los destinos usan clasificaciones vigentes y expedientes distintos');
        $porProducto=array_column($s['productos'],null,'codigo');
        $verificar($porProducto['PRUEBA']['total']===3 && $porProducto['PRUEBA']['pnc_definitivo']===1 &&
            $porProducto['000012']['mal_estado']===1 && $porProducto['000013']['mal_estado']===0,'Indicadores por producto sin atribuir el motivo al otro ítem');
        $porMotivo=array_column($s['motivos'],null,'codigo');
        $verificar($porMotivo['']['total']===1 && $porMotivo['']['porcentaje']===25 && $porMotivo['DEV06']['total']===1 &&
            count($s['catalogo_motivos'])===count($db->fetchAll('SELECT id FROM devolucion_motivo'))+1,
            'Solo expedientes totalmente sin motivo se cuentan en la distribución y se conserva el catálogo completo');
        $motivosProducto=[];
        foreach ($s['productos_por_motivo'] as $p) $motivosProducto[$p['codigo']][$p['motivo_codigo']]=$p;
        $verificar($motivosProducto['000012']['DEV06']['total']===1 && $motivosProducto['000012']['DEV06']['ingreso_pnc']===1 &&
            $motivosProducto['000012']['']['total']===1 && $motivosProducto['000012']['']['ingreso_pnc']===0 &&
            $motivosProducto['000013']['DEV01']['ingreso_pnc']===0 && $motivosProducto['PRUEBA']['DEV01']['pnc_definitivo']===1,
            'Producto repetido por motivo cuenta una vez, conserva ítems sin motivo y aísla PNC al ítem');
        $libro=$service->estadisticasFlujo($fact,$periodo+['revision'=>$stats['revision']],true);
        $filasExcel=$libro['detalle'];
        $fila180=array_values(array_filter($filasExcel,fn($r)=>$r[0]===$d180['cabecera']['numero']));
        $fila20=array_values(array_filter($filasExcel,fn($r)=>$r[0]===$d20['cabecera']['numero']));
        $fraccion=array_values(array_filter($filasExcel,fn($r)=>$r[4]==='000012'))[0];
        $sinAntecedente=array_filter($filasExcel,fn($r)=>$r[8]==='Sin antecedentes de motivo');
        $verificar($libro['resumen']===$s && count($filasExcel)===7 && count($fila180)===1 && count($fila20)===1 && count($sinAntecedente)===2,
            'El resumen de exportación coincide y el detalle conserva una fila por ítem');
        $verificar([$fila180[0][9],$fila180[0][12],...array_slice($fila180[0],14,4)]===[180,175,120,55,0,5] &&
            [$fila20[0][9],$fila20[0][12],...array_slice($fila20[0],14,4)]===[15,15,0,10,5,5] &&
            $fraccion[5]==='=1+1' && $fraccion[9]===12.125,'Consolidación de 180/175/5 y 20/15/5 y precisión decimal para el libro');
        $vacio=$service->estadisticasFlujo($fact,['desde'=>"$ano-03-04",'hasta'=>"$ano-03-04"]);
        $verificar($vacio['resumen']['total']===0 && $vacio['resumen']['destinos']===[],'Rango sin resultados');
        $rechazar(422,fn()=>$service->estadisticasFlujo($fact,['desde'=>$hasta,'hasta'=>$desde]));
        $rechazar(422,fn()=>$service->estadisticasFlujo($fact,['desde'=>"$ano-02-30",'hasta'=>$hasta]));
        $rechazar(409,fn()=>$service->estadisticasFlujo($fact,$periodo+['revision'=>$vacio['revision']],true));
        foreach ([$bodega,$lab,$vendedor,$adminSolo] as $otroRol) {
            $rechazar(403,fn()=>$service->estadisticasFlujo($otroRol,$periodo));
            $rechazar(403,fn()=>$service->estadisticasFlujo($otroRol,$periodo+['revision'=>$stats['revision']],true));
        }
    } finally {
        foreach ($motivosOriginales as $original) {
            $db->execute('UPDATE devolucion_item SET motivo_id=? WHERE id=?',[$original['motivo_id'],$original['id']]);
        }
        foreach ($originales as $original) {
            $db->execute('UPDATE devolucion SET fecha=?,estado_comercial=? WHERE id=?',[$original['fecha'],$original['estado_comercial'],$original['id']]);
        }
    }
    $avisos = $db->fetchAll('SELECT estado,exclusion_despacho FROM devolucion_email_log WHERE devolucion_id IN (?,?,?,?)',[$id,$id2,$caso180,$caso20]);
    $verificar(count($avisos)>0 && !array_filter($avisos,fn($a) => $a['estado'] !== 'PENDIENTE' || $a['exclusion_despacho'] !== 'PRUEBA'),'Avisos excluidos');
    $_ENV['APP_ENV'] = 'production';
    $verificar(!DevolucionesAccess::habilitada(),'Bloqueo en producción simulada');
    $rechazar(403,fn()=>$service->estadisticasFlujo($fact,$periodo));
    $rechazar(403,fn()=>$service->estadisticasFlujo($fact,$periodo+['revision'=>$stats['revision']],true));
    echo "$pruebas verificaciones aprobadas. Expedientes de prueba $id y $id2 en la copia aislada.\n";
} catch (Throwable $e) {
    fwrite(STDERR,"$paso: " . $e->getMessage() . "\n");
    exit(1);
}
