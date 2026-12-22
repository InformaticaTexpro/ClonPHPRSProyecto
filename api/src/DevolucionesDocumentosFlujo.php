<?php
declare(strict_types=1);

trait DevolucionesDocumentosFlujo
{
    private function verificadoFlujo(string $estado): bool
    {
        return $estado === 'VERIFICADO' || ($estado === 'SIMULADO' && $this->localSimulado());
    }

    private function documentosFlujo(string $tipo,string $folio): array
    {
        $prefijo = ['FACTURA'=>'F','GUIA'=>'G','NOTA_CREDITO'=>'NC','INGRESO'=>'E','TRASLADO'=>'T','CONSUMO_INTERNO'=>'C'][$tipo] ?? null;
        if (!$prefijo) throw new RuntimeException('Tipo documental inválido.',422);
        if (!str_starts_with($folio,'SIM-')) return [];
        if (!$this->localSimulado() || !preg_match('/^SIM-' . $prefijo . '-(\d{1,6})-([A-Z0-9]{1,15})$/D',$folio,$m)) {
            throw new RuntimeException('Folio de simulación inválido.',422);
        }
        $tipos = ['INGRESO','TRASLADO','CONSUMO_INTERNO'];
        $opciones = [];
        foreach (in_array($m[2],['AMBIGUO','MISMABODEGA'],true) ? ['A','B'] : ['A'] as $opcion) {
            $opciones[$opcion] = [
                'fuente'=>'SIMULADO','tipo_documento'=>in_array($tipo,$tipos,true) ? 'INVENTARIO' : $tipo,
                'tipo_erp'=>'SIM-' . $prefijo,'nroint'=>(int)hexdec(substr(hash('sha256',$folio.$opcion),0,14)),
                'linea'=>'1','folio'=>$folio,'cantidad_documental'=>$this->decimal($this->unidades($m[1])),
                'unidad'=>'L','operacion_inventario'=>in_array($tipo,$tipos,true) ? $tipo : null,
            ];
        }
        return $opciones;
    }

    public function buscarFlujo(array $actor,array $body): array
    {
        $tipo = $this->texto($body,'tipo',30,true);
        $folio = $this->texto($body,'folio',50,true);
        if (!in_array($tipo,['FACTURA','GUIA','NOTA_CREDITO','INGRESO','TRASLADO','CONSUMO_INTERNO'],true)) {
            throw new RuntimeException('Tipo documental inválido.',422);
        }
        $origen = in_array($tipo,['FACTURA','GUIA'],true);
        if (!$this->area($actor,'facturacion') && !($origen && $this->area($actor,'bodega'))) {
            throw new RuntimeException('Consulta documental no autorizada para esta área.',403);
        }
        $elegida = $this->texto($body,'opcion',64);
        if ($origen && $elegida !== null) return [$this->vistaOrigenFlujo($actor,$tipo,$folio,$elegida)];
        if (!$origen && $elegida!==null && !str_starts_with($folio,'SIM-') && in_array($tipo,['INGRESO','NOTA_CREDITO'],true)) {
            [$cabecera,$lineas] = $this->lineasAdministrativasFlujo($tipo,$folio,$elegida);
            $previa = [];
            foreach ($lineas as $ref=>$l) {
                $previa[] = ['referencia'=>$ref,'producto'=>$l['producto'],'codigo'=>$l['codigo'],'cantidad'=>$l['documento']['cantidad_documental'],
                    'unidad'=>$l['documento']['unidad'],'saldo'=>$this->decimal($this->saldoDocumentoFlujo($l['documento']))];
            }
            return [['tipo'=>$tipo,'folio'=>$folio,'fecha'=>$cabecera['fecha_documento_origen'],'bodega'=>$cabecera['bodega_origen'],
                'estado'=>'PENDIENTE','lineas'=>$previa]];
        }
        $resultado = [];
        if (!str_starts_with($folio,'SIM-')) {
            if (in_array($tipo,['TRASLADO','CONSUMO_INTERNO'],true)) {
                throw new RuntimeException('Tipo documental todavía no soportado en Softland. Puede guardar el folio y la fecha como pendientes.',422);
            }
            $cabeceras = $origen ? $this->origenesSoftlandFlujo($tipo,$folio) : [];
            if (in_array($tipo,['NOTA_CREDITO','INGRESO'],true)) {
                $erp = new DevolucionesSoftlandService($this->db);
                foreach ($erp->coincidenciasAdministrativas($tipo==='INGRESO'?'GUIA_ENTRADA':$tipo,$folio) as $d) {
                    $cabeceras[$this->referenciaOrigenFlujo([$tipo,$folio,(string)$d['nroint_origen']])]=$d;
                }
            }
            foreach ($cabeceras as $opcion=>$doc) {
                $resultado[] = ['opcion'=>$opcion,'tipo'=>$tipo,'folio'=>$folio,'estado'=>$origen?'VERIFICADO':'PENDIENTE',
                    'fecha'=>$doc['fecha_documento_origen'],'bodega'=>$doc['bodega_origen'],'cliente'=>$doc['cliente_nombre'],
                    'rut'=>$doc['rut_cliente'],'vendedor'=>$this->area($actor,'facturacion') ? $doc['vendedor_nombre'] : null,
                    'discriminador'=>strtoupper(substr($opcion,0,8))];
            }
            return $resultado;
        }
        foreach ($this->documentosFlujo($tipo,$folio) as $opcion=>$doc) {
            $resultado[] = ['opcion'=>$opcion,'tipo'=>$tipo,'folio'=>$folio,
                'bodega'=>str_ends_with($folio,'MISMABODEGA') ? 'Simulada' : 'Simulada ' . $opcion,
                'discriminador'=>'SIM-'.$opcion,
                'cantidad'=>$doc['cantidad_documental'],'unidad'=>$doc['unidad'],'estado'=>'SIMULADO'];
        }
        return $resultado;
    }

    private function lineasAdministrativasFlujo(string $tipo,string $folio,string $opcion): array
    {
        $erp = new DevolucionesSoftlandService($this->db);
        $tipoConsulta = $tipo==='INGRESO' ? 'GUIA_ENTRADA' : 'NOTA_CREDITO';
        foreach ($erp->coincidenciasAdministrativas($tipoConsulta,$folio) as $r) {
            if (!hash_equals($this->referenciaOrigenFlujo([$tipo,$folio,(string)$r['nroint_origen']]),$opcion)) continue;
            $d = $erp->documento($tipoConsulta,$folio,null,(int)$r['nroint_origen']);
            $lineas = [];
            $vistas = [];
            foreach ($d['lineas'] as $l) {
                $linea = trim((string)$l['linea_origen']);
                if ($linea==='' || isset($vistas[$linea])) throw new RuntimeException('El documento carece de identidad de línea inequívoca.',409);
                $vistas[$linea] = true;
                if (!$l['unidad'] || !$l['cantidad_documento'] || !$this->unidades($l['cantidad_documento'],true)) continue;
                $ref = $this->referenciaOrigenFlujo([$opcion,$linea]);
                $lineas[$ref]=['producto'=>$l['descripcion_producto'],'codigo'=>$l['codigo_producto'],'documento'=>[
                    'fuente'=>'SOFTLAND','tipo_documento'=>$tipo==='INGRESO'?'INVENTARIO':'NOTA_CREDITO',
                    'tipo_erp'=>$d['tipo_softland'],'nroint'=>$d['nroint_origen'],'linea'=>$linea,'folio'=>$folio,
                    'cantidad_documental'=>$this->decimal($this->unidades($l['cantidad_documento'])),'unidad'=>$l['unidad'],
                    'operacion_inventario'=>$tipo==='INGRESO'?'INGRESO':null,
                ]];
            }
            return [$d,$lineas];
        }
        throw new RuntimeException('La coincidencia documental ya no está disponible.',409);
    }

    private function saldoDocumentoFlujo(array $doc): int
    {
        $saldo = $this->fila("SELECT COALESCE(SUM(CASE WHEN i.devolucion_item_id IS NOT NULL OR r.estado='ACTIVA'
            OR m.estado='REGISTRADO' THEN i.cantidad_documento ELSE 0 END),0) usado
            FROM devolucion_documento_linea d JOIN devolucion_documento_imputacion i ON i.documento_linea_id=d.id
            LEFT JOIN devolucion_resolucion_item ri ON ri.id=i.resolucion_item_id LEFT JOIN devolucion_resolucion r ON r.id=ri.resolucion_id
            LEFT JOIN devolucion_movimiento_item mi ON mi.id=i.movimiento_item_id LEFT JOIN devolucion_movimiento m ON m.id=mi.movimiento_id
            WHERE d.fuente=? AND d.tipo_erp=? AND d.nroint=? AND d.linea=?",
            [$doc['fuente'],$doc['tipo_erp'],$doc['nroint'],$doc['linea']]);
        return max(0,$this->unidades($doc['cantidad_documental'])-$this->unidades($saldo['usado'],true));
    }

    private function documentoAdministrativoFlujo(array $dev,array $item,string $tipo,string $folio,array $body,?string $destino=null): array
    {
        if (($body['guardar_pendiente'] ?? false)===true) return [null,null];
        if (str_starts_with($folio,'SIM-')) return [$this->seleccionarFlujo($tipo,$folio,$body),null];
        $opcion = $this->texto($body,'opcion',64);
        $ref = $this->texto($body,'referencia',64);
        if (!$opcion || !$ref || !in_array($tipo,['INGRESO','NOTA_CREDITO'],true)) return [null,null];
        [$cabecera,$lineas] = $this->lineasAdministrativasFlujo($tipo,$folio,$opcion);
        $l = $lineas[$ref] ?? null;
        if (!$l || !$item['codigo_producto'] || strcasecmp($item['codigo_producto'],$l['codigo'])!==0 || !$cabecera['fecha_documento_origen']) {
            throw new RuntimeException('La línea de Softland no acredita el producto o la fecha del documento.',409);
        }
        if ($tipo==='INGRESO') {
            $bodega = ['BOD102'=>'102','PNC'=>'PNC'][$destino] ?? null;
            if (!$bodega || strcasecmp((string)$cabecera['bodega_origen'],$bodega)!==0) {
                throw new RuntimeException('La bodega de Softland no coincide inequívocamente con el destino autorizado.',409);
            }
        } else {
            $erp = new DevolucionesSoftlandService($this->db);
            if (!$dev['nroint_origen'] || !$dev['codaux_cliente'] || strcasecmp($dev['codaux_cliente'],(string)$cabecera['codaux_cliente'])!==0
                || !$erp->vinculoNotaCredito((int)$l['documento']['nroint'],(int)$dev['nroint_origen'],$dev['tipo_documento_origen'],
                    $this->texto($body,'factura_relacionada',50))) {
                throw new RuntimeException('Softland no acredita el vínculo de la NC con el documento original y cliente.',409);
            }
        }
        return [$l['documento'],$cabecera['fecha_documento_origen']];
    }

    private function origenesSoftlandFlujo(string $tipo,string $folio): array
    {
        $resultados = [];
        $erp = new DevolucionesSoftlandService($this->db);
        foreach ($erp->coincidenciasOrigen($tipo,$folio) as $cabecera) {
            $clave = $this->referenciaOrigenFlujo([$tipo,$folio,(string)$cabecera['nroint_origen']]);
            $resultados[$clave] = $cabecera;
        }
        return $resultados;
    }

    private function referenciaOrigenFlujo(array $datos): string
    {
        return hash_hmac('sha256',json_encode($datos,JSON_THROW_ON_ERROR),(string)env('JWT_SECRET'));
    }

    public function catalogoRecepcionFlujo(array $actor,array $query): array
    {
        $this->autoridadFlujo($actor,'bodega');
        $tipo = $this->texto($query,'tipo',12,true);
        $buscar = $this->texto($query,'buscar',70,true);
        if (!in_array($tipo,['clientes','productos'],true) || mb_strlen($buscar)<3) {
            throw new RuntimeException('Ingrese al menos tres caracteres.',422);
        }
        return (new DevolucionesSoftlandService($this->db))->catalogoRecepcion($tipo,$buscar);
    }

    public function recepcionesPreviasFlujo(array $actor,array $query): array
    {
        $this->autoridadFlujo($actor,'bodega');
        return $this->recepcionesClienteFlujo($query);
    }

    private function recepcionesClienteFlujo(array $datos,?int $excluir=null): array
    {
        $cliente = $this->texto($datos,'cliente',255);
        $rut = preg_replace('/[^0-9Kk]/','',$this->texto($datos,'rut',30) ?? '');
        if (!$cliente && !$rut) return [];
        $where = $rut ? "REPLACE(REPLACE(rut_cliente,'.',''),'-','')=?" : 'cliente_nombre=?';
        return $this->filas("SELECT id,numero,fecha FROM devolucion WHERE $where AND id<>? AND cerrado_en IS NULL
            AND estado_comercial NOT IN ('ANULADA','RECHAZADA') ORDER BY id DESC LIMIT 15".($excluir ? ' FOR UPDATE' : ''),
            [$rut ?: $cliente,$excluir ?? 0]);
    }

    private function cargarOrigenFlujo(string $tipo,string $folio,string $opcion): array
    {
        $mapa = [];
        if (str_starts_with($folio,'SIM-')) {
            $d = $this->seleccionarFlujo($tipo,$folio,['opcion'=>$opcion]);
            $cabecera = ['cliente_nombre'=>'PRUEBA · ' . $folio,'bodega_origen'=>'Simulación'];
            $mapa['SIM-'.$opcion] = ['documento'=>$d,'codigo'=>'PRUEBA','producto'=>'Producto simulado'];
            if (str_contains($folio,'-MULTI')) {
                $mapa['SIM-'.$opcion.'-2'] = ['documento'=>array_replace($d,['linea'=>'2']),
                    'codigo'=>'PRUEBA-2','producto'=>'Segundo producto simulado'];
            }
        } else {
            $candidatos = $this->origenesSoftlandFlujo($tipo,$folio);
            if (!isset($candidatos[$opcion])) throw new RuntimeException('La coincidencia seleccionada ya no está disponible.',409);
            $rc = $candidatos[$opcion];
            $cabecera = ($this->leerDocumento)($tipo,$folio,null,(int)$rc['nroint_origen']);
            $vistos = [];
            foreach ($cabecera['lineas'] as $l) {
                $clave = $this->referenciaOrigenFlujo([$opcion,(string)$l['linea_origen']]);
                if ((!is_int($l['linea_origen']) && !is_string($l['linea_origen'])) || trim((string)$l['linea_origen'])==='' || isset($vistos[$clave])) {
                    throw new RuntimeException('Softland no devolvió líneas inequívocas para este documento.',409);
                }
                $vistos[$clave] = true;
                if (!$l['unidad'] || !$l['cantidad_documento'] || !$this->unidades($l['cantidad_documento'],true)) continue;
                $mapa[$clave] = ['codigo'=>$l['codigo_producto'],'producto'=>$l['descripcion_producto'],'documento'=>[
                    'fuente'=>'SOFTLAND','tipo_documento'=>$tipo,'tipo_erp'=>$cabecera['tipo_softland'],'nroint'=>$cabecera['nroint_origen'],
                    'linea'=>(string)$l['linea_origen'],'folio'=>$folio,'cantidad_documental'=>$this->decimal($this->unidades($l['cantidad_documento'])),
                    'unidad'=>$l['unidad'],'operacion_inventario'=>null,
                ]];
            }
        }
        if (!$mapa) throw new RuntimeException('El documento carece de productos con cantidad y unidad verificables.',409);
        return ['cabecera'=>$cabecera,'lineas'=>$mapa];
    }

    private function vistaOrigenFlujo(array $actor,string $tipo,string $folio,string $opcion): array
    {
        ['cabecera'=>$cabecera,'lineas'=>$mapa] = $this->cargarOrigenFlujo($tipo,$folio,$opcion);
        $lineas = [];
        $doc = reset($mapa)['documento'];
        foreach ($mapa as $ref=>$l) {
            $d = $l['documento'];
            $usada = $this->fila('SELECT COALESCE(SUM(i.cantidad_documento),0) total FROM devolucion_documento_imputacion i
                JOIN devolucion_documento_linea l ON l.id=i.documento_linea_id
                WHERE i.devolucion_item_id IS NOT NULL AND l.fuente=? AND l.tipo_erp=? AND l.nroint=? AND l.linea=?',
                [$d['fuente'],$d['tipo_erp'],$d['nroint'],$d['linea']])['total'];
            $saldo = max(0,$this->unidades($d['cantidad_documental'])-$this->unidades($usada,true));
            $lineas[] = ['referencia'=>$ref,'codigo'=>$l['codigo'],'producto'=>$l['producto'],'unidad'=>$d['unidad'],
                'original'=>$d['cantidad_documental'],'saldo'=>$this->decimal($saldo)];
        }
        [$where,$args] = $this->alcanceFlujo($actor);
        $previas = $this->filas("SELECT d.id,d.numero,d.fecha FROM devolucion d WHERE d.tipo_documento_origen=? AND d.folio_origen=?
            AND (d.nroint_origen IS NULL OR (d.nroint_origen=? AND d.tipo_softland=?)) AND $where ORDER BY d.id DESC LIMIT 15",
            [$tipo,$folio,$doc['nroint'],$doc['tipo_erp'],...$args]);
        return ['tipo'=>$tipo,'folio'=>$folio,'opcion'=>$opcion,'estado'=>$doc['fuente']==='SIMULADO'?'SIMULADO':'VERIFICADO',
            'cliente'=>$cabecera['cliente_nombre'],'rut'=>$cabecera['rut_cliente'] ?? null,'fecha'=>$cabecera['fecha_documento_origen'] ?? null,
            'bodega'=>$cabecera['bodega_origen'] ?? null,'vendedor'=>$this->area($actor,'facturacion') ? ($cabecera['vendedor_nombre'] ?? null) : null,
            'lineas'=>$lineas,'previas'=>$previas];
    }

    private function seleccionarFlujo(string $tipo,string $folio,array $body): ?array
    {
        $opciones = $this->documentosFlujo($tipo,$folio);
        if (!$opciones) return null;
        $opcion = $this->texto($body,'opcion',64);
        if ($opcion === null && count($opciones) === 1) return reset($opciones);
        if (!isset($opciones[$opcion])) throw new RuntimeException('Seleccione explícitamente una coincidencia documental.',422);
        return $opciones[$opcion];
    }

    private function origenElegidoFlujo(string $tipo,string $folio,array $body,array $item): array
    {
        $referencia = $this->texto($body,'referencia',64);
        if ($referencia !== null) {
            ['cabecera'=>$c,'lineas'=>$lineas] = $this->cargarOrigenFlujo($tipo,$folio,$this->texto($body,'opcion',64,true));
            $elegida = $lineas[$referencia] ?? null;
            if (!$elegida || ($item['codigo_producto'] && strcasecmp($item['codigo_producto'],$elegida['codigo'])!==0)) {
                throw new RuntimeException('Seleccione la línea documental correspondiente al producto recibido.',422);
            }
            return [$elegida['documento'],array_intersect_key($c,array_flip(['fecha_documento_origen','bodega_origen','rut_cliente',
                'codaux_cliente','cliente_nombre','codigo_vendedor','vendedor_nombre']))];
        }
        if (str_starts_with($folio,'SIM-')) return [$this->seleccionarFlujo($tipo,$folio,$body),[]];
        $opcion = $this->texto($body,'opcion',64);
        if ($opcion === null) return [null,[]];
        $cabeceras = $this->origenesSoftlandFlujo($tipo,$folio);
        if (!isset($cabeceras[$opcion])) throw new RuntimeException('La coincidencia seleccionada ya no está disponible.',409);
        $cabecera = $cabeceras[$opcion];
        $doc = ($this->leerDocumento)($tipo,$folio,null,(int)$cabecera['nroint_origen']);
        $producto = $this->texto($body,'codigo_producto',50) ?? $item['codigo_producto'];
        if (!$producto) throw new RuntimeException('Indique el código de producto para identificar la línea del documento.',422);
        $linea = $this->texto($body,'linea',50);
        $lineas = array_values(array_filter($doc['lineas'],fn($l)=>strcasecmp($l['codigo_producto'],$producto)===0
            && ($linea===null || (string)$l['linea_origen']===$linea)));
        if (count($lineas)!==1 || !$lineas[0]['unidad'] || !$lineas[0]['cantidad_documento']) {
            throw new RuntimeException('Identifique una línea inequívoca con cantidad y unidad documental.',422);
        }
        $l = $lineas[0];
        return [[
            'fuente'=>'SOFTLAND','tipo_documento'=>$tipo,'tipo_erp'=>$doc['tipo_softland'],'nroint'=>$doc['nroint_origen'],
            'linea'=>(string)$l['linea_origen'],'folio'=>$folio,'cantidad_documental'=>$this->decimal($this->unidades($l['cantidad_documento'])),
            'unidad'=>$l['unidad'],'operacion_inventario'=>null,
        ],array_intersect_key($doc,array_flip(['fecha_documento_origen','bodega_origen','rut_cliente','codaux_cliente',
            'cliente_nombre','codigo_vendedor','vendedor_nombre']))];
    }

    private function crearConDocumentoFlujo(int $usuario,string $rol,array $body): array
    {
        $tipo = $this->texto($body,'tipo',12,true);
        $folio = $this->texto($body,'folio',50,true);
        if (!in_array($tipo,['FACTURA','GUIA'],true)) throw new RuntimeException('Seleccione una factura o guía de despacho.',422);
        ['cabecera'=>$cabecera,'lineas'=>$lineas] = $this->cargarOrigenFlujo($tipo,$folio,$this->texto($body,'opcion',64,true));
        $seleccion = $body['seleccion'];
        if (!is_array($seleccion) || count($seleccion)<1 || count($seleccion)>50 || array_diff_key($seleccion,$lineas)) {
            throw new RuntimeException('Seleccione los productos del documento que desea devolver.',422);
        }
        $id = $this->crearFlujo($usuario,['observaciones'=>$body['observaciones'] ?? null],false);
        $doc = reset($lineas)['documento'];
        $previo = $this->fila("SELECT id FROM devolucion WHERE id<>? AND tipo_documento_origen=? AND folio_origen=? AND cerrado_en IS NULL
            AND estado_comercial NOT IN ('ANULADA','RECHAZADA')
            AND (nroint_origen IS NULL OR (tipo_softland=? AND nroint_origen=?)) LIMIT 1 FOR UPDATE",
            [$id,$tipo,$folio,$doc['tipo_erp'],$doc['nroint']]);
        if ($previo && ($body['nueva_parcial'] ?? false)!==true) {
            throw new RuntimeException('Existe una devolución en curso. Registre allí la recepción o confirme una devolución parcial distinta.',409);
        }
        $datos = array_intersect_key($cabecera,array_flip(['fecha_documento_origen','bodega_origen','rut_cliente','codaux_cliente',
            'cliente_nombre','codigo_vendedor','vendedor_nombre']));
        $this->actualizar('devolucion',$id,$datos + ['tipo_documento_origen'=>$tipo,'folio_origen'=>$folio,
            'tipo_softland'=>$doc['tipo_erp'],'nroint_origen'=>$doc['nroint']]);
        ksort($seleccion,SORT_STRING);
        $recepcion = null;
        foreach ($seleccion as $ref=>$e) {
            if (!is_array($e)) throw new RuntimeException('Selección de producto inválida.',422);
            $motivoId = $rol==='facturacion' || !empty($body['requiere_motivo_por_producto'])
                ? $this->id($e['motivo_id'] ?? $body['motivo_id'] ?? null,'motivo de devolución') : null;
            if ($motivoId && !$this->fila('SELECT id FROM devolucion_motivo WHERE id=? AND activo=1',[$motivoId])) {
                throw new RuntimeException('Seleccione un motivo vigente para cada producto.',422);
            }
            $l = $lineas[$ref];
            $doc = $this->guardarDocumentoFlujo($l['documento'],$usuario);
            $cantidad = $this->unidades($e['cantidad'] ?? null);
            $item = $this->insertar('devolucion_item',[
                'devolucion_id'=>$id,'secuencia'=>$this->secuencia('devolucion_item',$id),'codigo_producto'=>$l['codigo'],
                'descripcion_producto'=>$l['producto'],'unidad'=>$doc['unidad'],'cantidad_documento'=>$doc['cantidad_documental'],
                'cantidad_solicitada'=>$rol==='facturacion' ? $this->decimal($cantidad) : null,'motivo_id'=>$motivoId,
            ]);
            $this->imputarFlujo('devolucion_item_id',$item,$cantidad,$usuario,$doc['unidad'],$doc,[]);
            if ($rol==='bodega') {
                $recepcion = $this->registroRecepcionFlujo($id,$usuario,['unidad'=>$doc['unidad'],'cantidad'=>$e['cantidad'],
                    'condicion'=>$e['condicion'] ?? null,'descripcion_condicion'=>$e['descripcion_condicion'] ?? null,
                    'observaciones'=>$body['observaciones'] ?? null],$this->itemFlujo($id,['item_id'=>$item]),$recepcion);
            }
        }
        return [$id,$recepcion];
    }

    private function crearRecepcionProvisionalFlujo(int $usuario,array $body): array
    {
        $productos = $body['productos'];
        if (!is_array($productos) || count($productos)<1 || count($productos)>50) throw new RuntimeException('Registre los productos recibidos.',422);
        $id = $this->crearFlujo($usuario,array_intersect_key($body,array_flip(['cliente','observaciones'])),false);
        if (($body['nueva_parcial'] ?? false)!==true && $this->recepcionesClienteFlujo($body,$id)) {
            throw new RuntimeException('El cliente ya tiene una devolución abierta. Revísela o confirme que la recepción corresponde a otra devolución.',409);
        }
        $rut = $this->texto($body,'rut',30);
        if ($rut) $this->actualizar('devolucion',$id,['rut_cliente'=>$rut]);
        $recepcion = null;
        foreach ($productos as $p) {
            if (!is_array($p)) throw new RuntimeException('Producto inválido.',422);
            $item = $this->agregarItemFlujo($id,array_intersect_key($p,array_flip(['producto','unidad','codigo_producto'])));
            if (!empty($body['requiere_motivo_por_producto'])) {
                $motivo = $this->id($p['motivo_id'] ?? null,'motivo de devolución');
                if (!$this->fila('SELECT id FROM devolucion_motivo WHERE id=? AND activo=1',[$motivo])) {
                    throw new RuntimeException('Seleccione un motivo vigente para cada producto.',422);
                }
                $this->actualizar('devolucion_item',$item,['motivo_id'=>$motivo]);
            }
            $recepcion = $this->registroRecepcionFlujo($id,$usuario,array_intersect_key($p,array_flip([
                'cantidad','unidad','condicion','descripcion_condicion'])),$this->itemFlujo($id,['item_id'=>$item]),$recepcion);
        }
        return [$id,$recepcion];
    }

    private function guardarDocumentoFlujo(array $doc,int $usuario): array
    {
        $this->db->execute('INSERT INTO devolucion_documento_linea
            (fuente,tipo_documento,tipo_erp,nroint,linea,folio,cantidad_documental,unidad,operacion_inventario,consultado_en,consultado_por_usuario_id)
            VALUES (?,?,?,?,?,?,?,?,?,NOW(),?) ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id)',[...array_values($doc),$usuario]);
        $guardado = $this->fila('SELECT * FROM devolucion_documento_linea WHERE id=? FOR UPDATE',[(int)$this->db->mysql()->lastInsertId()]);
        foreach (['tipo_documento','folio','cantidad_documental','unidad','operacion_inventario'] as $k) {
            if ($guardado[$k] !== $doc[$k]) throw new RuntimeException('Cambió la identidad o el contenido documental.',409);
        }
        return $guardado;
    }

    private function equivalenciaFlujo(?string $origen,string $destino,int $usuario,array $body): ?array
    {
        if ($origen !== null && strcasecmp($origen,$destino) === 0) return null;
        if (!$origen) throw new RuntimeException('No se conoce la unidad de origen.',422);
        $num = $this->unidades($body['numerador'] ?? null);
        $den = $this->unidades($body['denominador'] ?? null);
        $item = $this->id($body['item_id'] ?? null);
        $id = $this->insertar('devolucion_equivalencia',[
            'devolucion_item_id'=>$item,'unidad_origen'=>$origen,'unidad_destino'=>$destino,
            'numerador'=>$this->decimal($num),'denominador'=>$this->decimal($den),
            'justificacion'=>$this->texto($body,'motivo_equivalencia',4000,true),'registrado_por_usuario_id'=>$usuario,
        ]);
        return ['id'=>$id,'num'=>$num,'den'=>$den];
    }

    private function convertirFlujo(int $cantidad,array $equivalencia): string
    {
        return $this->fila('SELECT ROUND(CAST(? AS DECIMAL(15,4)) * CAST(? AS DECIMAL(18,4)) /
            CAST(? AS DECIMAL(18,4)),4) AS cantidad',[$this->decimal($cantidad),$this->decimal($equivalencia['num']),
                $this->decimal($equivalencia['den'])])['cantidad'];
    }

    private function imputarFlujo(string $campo,int $relacion,int $cantidad,int $usuario,string $unidad,array $doc,array $body,?int $origen=null): void
    {
        $equivalencia = $this->equivalenciaFlujo($unidad,$doc['unidad'],$usuario,$body);
        $cantidadOp = $this->decimal($cantidad);
        $cantidadDoc = $equivalencia ? $this->convertirFlujo($cantidad,$equivalencia) : $cantidadOp;
        $disponible = $this->fila("SELECT d.cantidad_documental-COALESCE(SUM(CASE
                WHEN i.devolucion_item_id IS NOT NULL OR r.estado='ACTIVA' OR m.estado='REGISTRADO'
                THEN i.cantidad_documento ELSE 0 END),0) disponible
            FROM devolucion_documento_linea d LEFT JOIN devolucion_documento_imputacion i ON i.documento_linea_id=d.id
            LEFT JOIN devolucion_resolucion_item ri ON ri.id=i.resolucion_item_id LEFT JOIN devolucion_resolucion r ON r.id=ri.resolucion_id
            LEFT JOIN devolucion_movimiento_item mi ON mi.id=i.movimiento_item_id LEFT JOIN devolucion_movimiento m ON m.id=mi.movimiento_id
            WHERE d.id=? GROUP BY d.id,d.cantidad_documental FOR UPDATE",[$doc['id']]);
        if ($this->unidades($cantidadDoc) > $this->unidades($disponible['disponible'],true)) {
            throw new RuntimeException('La cantidad supera el saldo de la línea documental.',409);
        }
        $this->insertar('devolucion_documento_imputacion',[
            $campo=>$relacion,'documento_linea_id'=>$doc['id'],'cantidad_operacion'=>$cantidadOp,'cantidad_documento'=>$cantidadDoc,
            'equivalencia_id'=>$equivalencia['id'] ?? null,'imputacion_origen_id'=>$origen,
        ]);
    }

    private function origenFlujo(array $dev,int $usuario,array $body): void
    {
        $id = (int)$dev['id'];
        $item = $this->itemFlujo($id,$body);
        $tipo = $this->texto($body,'tipo',12,true);
        $folio = $this->texto($body,'folio',50,true);
        if (!in_array($tipo,['FACTURA','GUIA'],true)) throw new RuntimeException('Tipo de origen inválido.',422);
        [$doc,$comprobados] = $this->origenElegidoFlujo($tipo,$folio,$body,$item);
        if ($dev['estado_fisico'] === 'CERRADO' && $dev['cliente_nombre'] !== null &&
            !empty($comprobados['cliente_nombre']) && strcasecmp($dev['cliente_nombre'],$comprobados['cliente_nombre']) !== 0) {
            throw new RuntimeException('La identidad del cliente cambia. Reabra la dimensión física para corregir el expediente.',409);
        }
        if ($dev['nroint_origen'] !== null && ($doc === null || (string)$dev['nroint_origen'] !== (string)$doc['nroint'] ||
            $dev['tipo_softland'] !== $doc['tipo_erp'])) throw new RuntimeException('Ya existe un documento verificado para el expediente.',409);
        $datos = ['tipo_documento_origen'=>$tipo,'folio_origen'=>$folio];
        if ($doc) {
            if ($this->fila('SELECT id FROM devolucion_documento_imputacion WHERE devolucion_item_id=?',[$item['id']])) {
                throw new RuntimeException('El ítem ya tiene una imputación de origen.',409);
            }
            $linea = $this->guardarDocumentoFlujo($doc,$usuario);
            $cantidad = $this->unidades($body['cantidad'] ?? $doc['cantidad_documental']);
            $unidad = $this->texto($body,'unidad',30) ?? $doc['unidad'];
            $this->imputarFlujo('devolucion_item_id',(int)$item['id'],$cantidad,$usuario,$unidad,$linea,$body);
            $codigo = $doc['fuente'] === 'SIMULADO' ? $this->texto($body,'codigo_vendedor',30) : null;
            if ($codigo && !$this->usuariosArea('ventas',$codigo)) throw new RuntimeException('Código de vendedor sin cuenta de Ventas activa.',422);
            $datos += $comprobados + ['nroint_origen'=>$doc['nroint'],'tipo_softland'=>$doc['tipo_erp'],
                'codigo_vendedor'=>$codigo ?? $dev['codigo_vendedor']];
            $this->actualizar('devolucion_item',(int)$item['id'],['cantidad_documento'=>$doc['cantidad_documental']]);
        }
        $this->actualizar('devolucion',$id,$datos);
    }

    private function regularizarFlujo(array $dev,int $usuario,array $body): void
    {
        $id = (int)$dev['id'];
        $previo = isset($body['resolucion_id']) ? $this->fila("SELECT r.id,ri.id linea_id,ri.devolucion_item_id,ri.cantidad,r.documento_folio
            FROM devolucion_resolucion r JOIN devolucion_resolucion_item ri ON ri.resolucion_id=r.id
            WHERE r.id=? AND r.devolucion_id=? AND r.estado='ACTIVA' AND r.documento_tipo='NOTA_CREDITO'
                AND r.estado_verificacion IN ('PENDIENTE','OBSERVADO')",[$this->id($body['resolucion_id']),$id]) : null;
        if (isset($body['resolucion_id']) && !$previo) throw new RuntimeException('Seleccione una NC pendiente del expediente.',409);
        if ($previo && (int)$this->fila('SELECT COUNT(*) total FROM devolucion_resolucion_item WHERE resolucion_id=?',[$previo['id']])['total']!==1) {
            throw new RuntimeException('La NC histórica requiere conciliar todas sus partidas. Se conserva pendiente.',409);
        }
        if ($previo) {
            if (isset($body['cantidad']) && $this->unidades($body['cantidad'])!==$this->unidades($previo['cantidad'])) {
                throw new RuntimeException('La verificación debe conservar la cantidad de la regularización pendiente.',409);
            }
            $body = ['tipo'=>'NOTA_CREDITO','item_id'=>$previo['devolucion_item_id'],'cantidad'=>$previo['cantidad']]
                + $body + ['folio'=>$previo['documento_folio']];
        }
        $item = $this->itemFlujo($id,$body);
        $tipo = $this->texto($body,'tipo',30,true);
        $totalNc = $tipo==='NC_TOTAL';
        if ($totalNc) $tipo = 'NOTA_CREDITO';
        if (!in_array($tipo,['NOTA_CREDITO','SIN_MODIFICACION'],true)) throw new RuntimeException('Regularización inválida.',422);
        $sinNc = $tipo === 'SIN_MODIFICACION';
        $folio = $this->texto($body,'folio',50,!$sinNc);
        $motivo = $this->texto($body,'motivo',4000,$sinNc);
        $origen = $this->fila('SELECT i.id,i.cantidad_operacion,d.folio,d.fuente,COALESCE(e.unidad_origen,d.unidad) unidad
            FROM devolucion_documento_imputacion i JOIN devolucion_documento_linea d ON d.id=i.documento_linea_id
            LEFT JOIN devolucion_equivalencia e ON e.id=i.equivalencia_id WHERE i.devolucion_item_id=? FOR UPDATE',[$item['id']]);
        $usada = $this->fila("SELECT COALESCE(SUM(ri.cantidad),0) cantidad FROM devolucion_resolucion_item ri
            JOIN devolucion_resolucion r ON r.id=ri.resolucion_id WHERE ri.devolucion_item_id=? AND r.estado='ACTIVA' AND r.id<>? FOR UPDATE",
            [$item['id'],$previo['id'] ?? 0]);
        if ($totalNc && !$origen) throw new RuntimeException('Asocie el documento original para calcular el saldo comercial.',409);
        $base = $origen['cantidad_operacion'] ?? $item['cantidad_solicitada'] ?? null;
        $saldo = $base===null ? null : $this->unidades($base,true)-$this->unidades($usada['cantidad'],true);
        $cantidad = $totalNc ? $saldo : $this->unidades($body['cantidad'] ?? null);
        if ($cantidad<=0) throw new RuntimeException('No queda saldo comercial para este producto.',409);
        if ($saldo!==null && $cantidad>$saldo) throw new RuntimeException('La cantidad supera el saldo comercial del ítem.',409);
        [$doc] = $sinNc ? [null] : $this->documentoAdministrativoFlujo($dev,$item,$tipo,$folio,$body);
        if ($previo && !$doc && ($body['guardar_pendiente'] ?? false)!==true) {
            throw new RuntimeException('La NC permanece pendiente. Seleccione una línea respaldada y vuelva a verificar.',409);
        }
        if (($doc || $sinNc) && !$origen) throw new RuntimeException('Identifique primero la línea de origen para conciliar.',422);
        if ($doc && $doc['fuente']==='SIMULADO') {
            if ($origen['fuente'] !== 'SIMULADO') throw new RuntimeException('Una NC simulada requiere un origen simulado.',422);
            $sufijo = substr($origen['folio'],strrpos($origen['folio'],'-'));
            if (!str_ends_with($folio,$sufijo)) throw new RuntimeException('La NC simulada no corresponde a la serie del origen.',422);
            if ($dev['tipo_documento_origen'] === 'GUIA') {
                $factura = $this->texto($body,'factura_relacionada',50,true);
                if (!str_ends_with($factura,$sufijo) || count($this->documentosFlujo('FACTURA',$factura)) !== 1) {
                    throw new RuntimeException('Factura relacionada sin vínculo inequívoco en la simulación.',422);
                }
                $motivo = trim(($motivo ?? '') . ' Verificación simulada de factura relacionada: ' . $factura);
            }
        }
        if ($folio && $this->fila("SELECT r.id FROM devolucion_resolucion r JOIN devolucion_resolucion_item ri ON ri.resolucion_id=r.id
            WHERE r.devolucion_id=? AND ri.devolucion_item_id=? AND r.documento_folio=? AND r.estado='ACTIVA' AND r.id<>?",[$id,$item['id'],$folio,$previo['id'] ?? 0])) {
            throw new RuntimeException('La NC ya está asociada a ese ítem.',409);
        }
        $catalogo = $this->fila('SELECT id FROM devolucion_resolucion_tipo WHERE codigo=? AND activo=1',[$tipo]);
        if (!$catalogo) throw new RuntimeException('Tipo de regularización no habilitado.',409);
        $real = $doc && $doc['fuente']==='SOFTLAND';
        $datos = [
            'documento_nroint'=>$doc['nroint'] ?? null,'documento_folio'=>$folio,'fuente_documento'=>$real?'SOFTLAND':'MANUAL',
            'observacion'=>$motivo,'estado_verificacion'=>$sinNc ? 'NO_APLICA' : ($doc ? ($real?'VERIFICADO':'SIMULADO') : 'PENDIENTE'),
            'verificado_en'=>$real?date('Y-m-d H:i:s'):null,'verificado_por_usuario_id'=>$real?$usuario:null,
        ];
        if ($previo) {
            unset($datos['observacion']);
            $this->actualizar('devolucion_resolucion',(int)$previo['id'],$datos);
            $ri = (int)$previo['linea_id'];
        } else {
        $r = $this->insertar('devolucion_resolucion',$datos + [
            'devolucion_id'=>$id,'secuencia'=>$this->secuencia('devolucion_resolucion',$id),'resolucion_tipo_id'=>$catalogo['id'],
            'alcance'=>'ITEMS','documento_tipo'=>$sinNc ? null : $tipo,'registrado_por_usuario_id'=>$usuario,
        ]);
        $ri = $this->insertar('devolucion_resolucion_item',[
            'resolucion_id'=>$r,'devolucion_item_id'=>$item['id'],'secuencia'=>1,'cantidad'=>$this->decimal($cantidad),
            'justificacion_sin_nc'=>$sinNc ? $motivo : null,
        ]);
        }
        if ($doc) {
            $linea = $this->guardarDocumentoFlujo($doc,$usuario);
            $this->imputarFlujo('resolucion_item_id',$ri,$cantidad,$usuario,$origen['unidad'],$linea,$body,(int)$origen['id']);
        }
    }

    private function movimientoFlujo(array $dev,int $usuario,array $body,bool $porPartida=false,?int $origenAutorizado=null): int
    {
        $id = (int)$dev['id'];
        $previo = isset($body['movimiento_id']) ? $this->fila("SELECT m.*,mi.id linea_id,mi.devolucion_item_id,mi.cantidad,mi.unidad,d.codigo destino
            FROM devolucion_movimiento m JOIN devolucion_movimiento_item mi ON mi.movimiento_id=m.id
            LEFT JOIN devolucion_destino_fisico d ON d.id=m.destino_fisico_id WHERE m.id=? AND m.devolucion_id=?
            AND m.estado='REGISTRADO' AND m.estado_verificacion IN ('PENDIENTE','OBSERVADO')",[$this->id($body['movimiento_id']),$id]) : null;
        if (isset($body['movimiento_id']) && !$previo) throw new RuntimeException('Seleccione un movimiento pendiente del expediente.',409);
        if ($previo && (int)$this->fila('SELECT COUNT(*) total FROM devolucion_movimiento_item WHERE movimiento_id=?',[$previo['id']])['total']!==1) {
            throw new RuntimeException('El movimiento histórico requiere conciliar todas sus partidas. Se conserva pendiente.',409);
        }
        if ($previo) {
            $fijo = ['tipo'=>$previo['tipo_operacion'] ?? $previo['documento_tipo'],'item_id'=>$previo['devolucion_item_id'],
                'unidad'=>$previo['unidad'],'destino'=>$previo['destino']];
            if ($this->esTareaTecnicaFlujo($id,(int)$previo['id'])) $fijo['cantidad'] = $previo['cantidad'];
            $body = $fijo + $body + ['folio'=>$previo['documento_folio'],'fecha'=>$previo['fecha_documento'],'cantidad'=>$previo['cantidad']];
        }
        $item = $this->itemFlujo($id,$body);
        $tipo = $this->texto($body,'tipo',30,true);
        $folio = $this->texto($body,'folio',50);
        if (!in_array($tipo,['INGRESO','TRASLADO','CONSUMO_INTERNO'],true)) throw new RuntimeException('Movimiento inválido.',422);
        $cantidad = $this->unidades($body['cantidad'] ?? null);
        $unidad = $this->texto($body,'unidad',30,true);
        $desde = $tipo === 'INGRESO' ? null : ($origenAutorizado ?? ($previo['origen_fisico_id'] ?? $this->destinoFlujo('PNC')));
        $hasta = $tipo === 'CONSUMO_INTERNO' ? null : $this->texto($body,'destino',15,true);
        $destino = $hasta === null ? null : $this->destinoFlujo($hasta);
        if (!$previo && !$porPartida && ($body['motivo'] ?? '')!=='' && $tipo!=='INGRESO') {
            $equivalentes = $this->filas("SELECT m.id FROM devolucion_movimiento m JOIN devolucion_movimiento_item i ON i.movimiento_id=m.id
                WHERE m.devolucion_id=? AND i.devolucion_item_id=? AND m.estado='REGISTRADO' AND m.origen_fisico_id=?
                AND m.destino_fisico_id <=> ? AND COALESCE(m.tipo_operacion,m.documento_tipo)=? AND i.cantidad=? AND i.unidad=?",
                [$id,$item['id'],$desde,$destino,$tipo,$this->decimal($cantidad),$unidad]);
            if (array_intersect(array_column($equivalentes,'id'),$this->tareasTecnicasFlujo($id))) {
                throw new RuntimeException('Ya existe una tarea documental con esos datos. Complete la referencia en la tabla de documentos.',409);
            }
        }
        [$doc,$fechaErp] = $folio===null ? [null,null] : $this->documentoAdministrativoFlujo($dev,$item,$tipo,$folio,$body,$hasta);
        if ($previo && !$doc && ($body['guardar_pendiente'] ?? false)!==true) {
            throw new RuntimeException('El documento permanece pendiente. Seleccione una línea respaldada y vuelva a verificar.',409);
        }
        $ingresoAprobado = $tipo==='INGRESO' && (int)($item['destino_fisico_id'] ?? 0)===$destino && ($porPartida || $previo);
        $trasladoAutorizado = $tipo==='TRASLADO' && $hasta==='PNC' && ($origenAutorizado || $previo && $previo['origen_fisico_id']);
        if (($tipo === 'INGRESO' && !$ingresoAprobado && !$this->fila("SELECT ri.id FROM devolucion_recepcion_item ri JOIN devolucion_recepcion r ON r.id=ri.recepcion_id
            WHERE r.devolucion_id=? AND ri.devolucion_item_id=? AND ri.destino_inicial_id=? AND r.estado IN ('PARCIAL','COMPLETA')",[$id,$item['id'],$destino])) ||
            ($tipo === 'TRASLADO' && !$trasladoAutorizado && (!in_array($hasta,['BOD101','BOD102'],true) || !$this->fila("SELECT c.id FROM devolucion_clasificacion c
                JOIN devolucion_recepcion_item ri ON ri.id=c.recepcion_item_id WHERE ri.devolucion_item_id=? AND c.destino_fisico_id=? AND c.estado='VIGENTE'",[$item['id'],$destino])))) {
            throw new RuntimeException('El destino debe estar autorizado en una partida o clasificación.',422);
        }
        if ($this->fila("SELECT m.id FROM devolucion_movimiento m JOIN devolucion_movimiento_item mi ON mi.movimiento_id=m.id
            WHERE m.devolucion_id=? AND mi.devolucion_item_id=? AND m.documento_folio=? AND m.documento_tipo=? AND m.estado='REGISTRADO' AND m.id<>?
            AND (m.documento_nroint IS NULL OR ? IS NULL OR m.documento_nroint=?)",
            [$id,$item['id'],$folio,$tipo,$previo['id'] ?? 0,$doc['nroint'] ?? null,$doc['nroint'] ?? null]) && !$porPartida && !$previo) {
            throw new RuntimeException('El documento ya está asociado a ese ítem.',409);
        }
        if ($desde !== null && $doc) {
            $saldo = $this->saldoInventarioFlujo((int)$item['id'],$desde,$unidad,false);
            if ($saldo < $cantidad) throw new RuntimeException('El movimiento supera el saldo administrativo en PNC.',409);
        }
        $real = $doc && $doc['fuente']==='SOFTLAND';
        $fechaManual = $this->fecha($body,'fecha');
        if ($fechaErp && $fechaManual && $fechaErp!==$fechaManual) {
            throw new RuntimeException('La fecha ingresada difiere de la fecha en Softland.',409);
        }
        $fecha = $fechaErp ?? $fechaManual ?? ($doc ? date('Y-m-d') : null);
        $datos = ['tipo_operacion'=>$folio && $fecha ? $tipo : null,'documento_tipo'=>$tipo,'documento_folio'=>$folio,
            'documento_nroint'=>$doc['nroint'] ?? null,'fuente_documento'=>$real?'SOFTLAND':'MANUAL','fecha_documento'=>$fecha,
            'estado_verificacion'=>$doc ? ($real?'VERIFICADO':'SIMULADO') : 'PENDIENTE',
            'verificado_en'=>$real?date('Y-m-d H:i:s'):null,'verificado_por_usuario_id'=>$real?$usuario:null];
        if ($previo) {
            if ($previo['confirmado_en'] && $this->unidades($previo['cantidad'])!==$cantidad &&
                !$this->partidaMovimientoFlujo($id,(int)$previo['id']) && !$this->planIngresoFlujo($id,(int)$previo['id'])) {
                throw new RuntimeException('La cantidad confirmada debe conservarse durante la verificación.',409);
            }
            $this->actualizar('devolucion_movimiento',(int)$previo['id'],$datos);
            $mi = (int)$previo['linea_id'];
            $this->actualizar('devolucion_movimiento_item',$mi,['cantidad'=>$this->decimal($cantidad)]);
        } else {
            $m = $this->insertar('devolucion_movimiento',$datos + [
                'devolucion_id'=>$id,'secuencia'=>$this->secuencia('devolucion_movimiento',$id),'destino_fisico_id'=>$destino,
                'origen_fisico_id'=>$desde,'registrado_por_usuario_id'=>$usuario,'observaciones'=>$this->texto($body,'motivo',4000),
            ]);
            $mi = $this->insertar('devolucion_movimiento_item',[
                'movimiento_id'=>$m,'devolucion_item_id'=>$item['id'],'secuencia'=>1,'cantidad'=>$this->decimal($cantidad),'unidad'=>$unidad,
            ]);
        }
        if ($doc) {
            $linea = $this->guardarDocumentoFlujo($doc,$usuario);
            $this->imputarFlujo('movimiento_item_id',$mi,$cantidad,$usuario,$unidad,$linea,$body);
        }
        return (int)($previo['id'] ?? $m);
    }

    private function cantidadComparableFlujo(int $item,string $origen,string $destino,mixed $cantidad): int
    {
        if (strcasecmp($origen,$destino)===0) return $this->unidades($cantidad,true);
        $conversiones = $this->filas("SELECT ROUND(CAST(? AS DECIMAL(15,4)) *
            CASE WHEN unidad_origen=? THEN numerador/denominador ELSE denominador/numerador END,4) cantidad
            FROM devolucion_equivalencia WHERE devolucion_item_id=?
            AND ((unidad_origen=? AND unidad_destino=?) OR (unidad_origen=? AND unidad_destino=?))",
            [$cantidad,$origen,$item,$origen,$destino,$destino,$origen]);
        $resultados = array_unique(array_column($conversiones,'cantidad'));
        if (count($resultados)!==1) throw new RuntimeException('Debe conciliar una equivalencia inequívoca entre las unidades físicas y de inventario.',409);
        return $this->unidades(reset($resultados),true);
    }

    private function saldoInventarioFlujo(int $item,int $destino,string $unidad,bool $confirmado=true,bool $conciliarUnidades=false): int
    {
        $filtroUnidad = $conciliarUnidades ? '' : ' AND i.unidad=?';
        $filas = $this->filas("SELECT m.tipo_operacion,m.destino_fisico_id,m.origen_fisico_id,m.estado_verificacion,m.confirmado_en,i.cantidad,i.unidad
            FROM devolucion_movimiento m JOIN devolucion_movimiento_item i ON i.movimiento_id=m.id
            WHERE i.devolucion_item_id=? AND m.estado='REGISTRADO' AND (m.destino_fisico_id=? OR m.origen_fisico_id=?) $filtroUnidad",
            [$item,$destino,$destino,...($conciliarUnidades ? [] : [$unidad])]);
        $saldo = 0;
        foreach ($filas as $fila) {
            if (!$this->verificadoFlujo($fila['estado_verificacion']) || ($confirmado && $fila['tipo_operacion'] !== 'CONSUMO_INTERNO' && !$fila['confirmado_en'])) continue;
            $cantidad = $this->cantidadComparableFlujo($item,$fila['unidad'] ?? '',$unidad,$fila['cantidad']);
            $saldo += (int)$fila['destino_fisico_id'] === $destino ? $cantidad : -$cantidad;
        }
        return $saldo;
    }

    private function cerrarFlujo(array $dev,string $accion,int $usuario,string $ahora): void
    {
        if ($accion==='cerrar-ambas') {
            $this->validarCierreFlujo($dev,'cerrar-fisico');
            $this->validarCierreFlujo($dev,'cerrar-comercial');
            $this->actualizar('devolucion',(int)$dev['id'],['estado_fisico'=>'CERRADO','estado_comercial'=>'CERRADA',
                'cerrado_en'=>$ahora,'cerrado_por_usuario_id'=>$usuario]);
            return;
        }
        $this->validarCierreFlujo($dev,$accion);
        $comercial = $accion==='cerrar-comercial';
        $cambio = $comercial ? ['estado_comercial'=>'CERRADA'] : ['estado_fisico'=>'CERRADO'];
        $ambos = $comercial ? $dev['estado_fisico']==='CERRADO' : $dev['estado_comercial']==='CERRADA';
        $this->actualizar('devolucion',(int)$dev['id'],$cambio + ($ambos ? ['cerrado_en'=>$ahora,'cerrado_por_usuario_id'=>$usuario] : []));
    }

    private function validarCierreFlujo(array $dev,string $accion): void
    {
        $id = (int)$dev['id'];
        if ($accion === 'cerrar-comercial') {
            if ($this->fila("SELECT id FROM devolucion_respaldo WHERE devolucion_id=? AND estado NOT IN ('VALIDADO','CANCELADO')",[$id])) {
                throw new RuntimeException('Facturación debe aceptar la validación solicitada.',409);
            }
            foreach ($this->items($id) as $item) {
                $origen = $this->fila('SELECT cantidad_operacion FROM devolucion_documento_imputacion WHERE devolucion_item_id=?',[$item['id']]);
                $total = 0;
                foreach ($this->filas("SELECT ri.cantidad,r.estado_verificacion FROM devolucion_resolucion_item ri JOIN devolucion_resolucion r ON r.id=ri.resolucion_id
                    WHERE ri.devolucion_item_id=? AND r.estado='ACTIVA'",[$item['id']]) as $r) {
                    if ($r['estado_verificacion'] !== 'NO_APLICA' && !$this->verificadoFlujo($r['estado_verificacion'])) {
                        throw new RuntimeException('Existen notas de crédito sin verificar.',409);
                    }
                    $total += $this->unidades($r['cantidad']);
                }
                if (!$origen || $total !== $this->unidades($origen['cantidad_operacion'])) throw new RuntimeException('El saldo comercial aún no está conciliado.',409);
            }
        } else {
            if (!$dev['recepcion_finalizada_en']) throw new RuntimeException('La recepción física aún está abierta.',409);
            $cantidades = [];
            $ingresos = [];
            $bases = array_column($this->items($id),'unidad','id');
            foreach ($this->filas("SELECT m.id,m.tipo_operacion,m.estado_verificacion,m.confirmado_en,m.destino_fisico_id,m.origen_fisico_id,i.devolucion_item_id,i.unidad
                FROM devolucion_movimiento m JOIN devolucion_movimiento_item i ON i.movimiento_id=m.id WHERE m.devolucion_id=? AND m.estado='REGISTRADO'",[$id]) as $m) {
                if ($this->diferenciaMovimientoFlujo($id,(int)$m['id'])) throw new RuntimeException('Facturación debe resolver las diferencias físicas informadas.',409);
                if (!$this->verificadoFlujo($m['estado_verificacion'])) throw new RuntimeException('Existen documentos de inventario sin verificar.',409);
                if ($m['tipo_operacion'] !== 'CONSUMO_INTERNO' && !$m['confirmado_en']) throw new RuntimeException('Bodega debe confirmar los movimientos físicos pendientes.',409);
                $item = (int)$m['devolucion_item_id'];
                $unidad = mb_strtoupper($bases[$item] ?? $m['unidad'] ?? '');
                foreach (['destino_fisico_id','origen_fisico_id'] as $campo) {
                    if ($m[$campo]) $cantidades[$item][$unidad][(int)$m[$campo]] ??= 0;
                }
                if ($m['tipo_operacion']==='INGRESO' || ($m['tipo_operacion']==='TRASLADO' && (int)$m['destino_fisico_id']===$this->destinoFlujo('PNC'))) {
                    $ingresos[$item][(int)$m['destino_fisico_id']] = true;
                }
            }
            $partidas = $this->filas("SELECT ri.* FROM devolucion_recepcion_item ri JOIN devolucion_recepcion r ON r.id=ri.recepcion_id
                WHERE r.devolucion_id=? AND r.estado IN ('PARCIAL','COMPLETA')",[$id]);
            foreach ($partidas as $ri) {
                if (!$ri['destino_inicial_id']) throw new RuntimeException('Quedan partidas sin direccionar.',409);
                $item = (int)$ri['devolucion_item_id'];
                $recibida = $ri['unidad_recibida'] ?? '';
                $unidad = mb_strtoupper($bases[$item] ?? $recibida);
                $destino = (int)$ri['destino_inicial_id'];
                if (empty($ingresos[$item][$destino])) throw new RuntimeException('Falta la Guía de Entrada confirmada para el destino inicial.',409);
                $cantidades[$item][$unidad][$destino] ??= 0;
                if (!$ri['requiere_control_calidad']) {
                    $cantidades[$item][$unidad][$destino] += $this->cantidadComparableFlujo($item,$recibida,$unidad,$ri['cantidad']);
                    continue;
                }
                if (!$this->fila('SELECT id FROM devolucion_calidad_evaluacion WHERE recepcion_item_id=?',[$ri['id']])) {
                    throw new RuntimeException('Quedan partidas sin dictamen de Laboratorio.',409);
                }
                foreach ($this->filas("SELECT cantidad,unidad,destino_fisico_id FROM devolucion_clasificacion WHERE recepcion_item_id=? AND estado='VIGENTE'",[$ri['id']]) as $c) {
                    $d = (int)$c['destino_fisico_id'];
                    $enRecepcion = $this->cantidadComparableFlujo($item,$c['unidad'],$recibida,$c['cantidad']);
                    $cantidad = $this->cantidadComparableFlujo($item,$recibida,$unidad,$this->decimal($enRecepcion));
                    $cantidades[$item][$unidad][$d] = ($cantidades[$item][$unidad][$d] ?? 0) + $cantidad;
                }
            }
            foreach ($cantidades as $item=>$unidades) foreach ($unidades as $unidad=>$destinos) foreach ($destinos as $destino=>$esperada) {
                if ($this->saldoInventarioFlujo($item,$destino,$unidad,conciliarUnidades:true) !== $esperada) {
                    throw new RuntimeException('Los movimientos no concilian con las cantidades físicas por destino y unidad.',409);
                }
            }
        }
    }
}
