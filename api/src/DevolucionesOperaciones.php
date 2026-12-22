<?php
declare(strict_types=1);

trait DevolucionesOperaciones
{
    private const ACCIONES_FLUJO = [
        'crear'=>['facturacion','bodega'], 'agregar-item'=>['facturacion','bodega'], 'recibir'=>['bodega'], 'fin-recepcion'=>['bodega'],
        'ingresar'=>['facturacion','bodega'], 'aprobar'=>['facturacion'], 'derivar-pnc'=>['facturacion'],
        'origen'=>['facturacion'], 'direccionar'=>['facturacion'], 'evaluar'=>['laboratorio'], 'rectificar-evaluacion'=>['laboratorio'],
        'movimiento'=>['facturacion'], 'verificar-movimiento'=>['facturacion'], 'verificar-nc'=>['facturacion'],
        'rectificar-movimiento'=>['facturacion'], 'confirmar'=>['bodega'], 'confirmar-destinos'=>['bodega'],
        'guardar-documentos'=>['facturacion'],
        'informar-diferencia'=>['bodega'], 'resolver-diferencia'=>['facturacion'], 'regularizar'=>['facturacion'],
        'rectificar-nc'=>['facturacion'], 'solicitar'=>['facturacion'], 'responder'=>['ventas'],
        'aceptar'=>['facturacion'], 'aclarar'=>['facturacion'], 'retirar-validacion'=>['facturacion'],
        'cerrar-fisico'=>['facturacion'], 'cerrar-comercial'=>['facturacion'], 'cerrar-ambas'=>['facturacion'],
        'reabrir'=>['facturacion'],
    ];

    public function operarFlujo(array $actor, ?int $id, string $accion, array $body): array
    {
        $creacion = in_array($accion,['crear','ingresar'],true);
        if (!isset(self::ACCIONES_FLUJO[$accion]) || (($id === null) !== $creacion)) {
            throw new RuntimeException('Operación inexistente.', 404);
        }
        $roles = array_values(array_intersect(self::ACCIONES_FLUJO[$accion], $this->rolesFlujo($actor)));
        if (!$roles) throw new RuntimeException('Acción no autorizada para esta área.', 403);
        $rol = $creacion && (isset($body['cantidad']) || ($body['modo'] ?? null)==='recepcion') ? 'bodega' : $roles[0];
        $this->autoridadFlujo($actor, $rol);
        $usuario = $this->usuario($actor);
        $clave = $this->texto($body, 'clave_operacion', 36, true);
        if (!preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D', $clave)) {
            throw new RuntimeException('Clave de operación inválida.', 422);
        }
        ksort($body);
        $huella = hash('sha256', json_encode([$usuario,$id,$accion,$body], JSON_THROW_ON_ERROR));
        $repeticion = function () use ($clave, $huella): ?array {
            $anterior = $this->fila("SELECT devolucion_id,LOWER(HEX(huella_solicitud)) huella,
                JSON_UNQUOTE(JSON_EXTRACT(detalle_json,'$.recepcion_id')) recepcion_id
                FROM devolucion_historial WHERE clave_operacion=?", [$clave]);
            if (!$anterior) return null;
            if (!hash_equals($anterior['huella'], $huella)) throw new RuntimeException('Clave de operación ya utilizada.', 409);
            return ['id'=>(int)$anterior['devolucion_id'],'recepcion_id'=>$anterior['recepcion_id'] ? (int)$anterior['recepcion_id'] : null];
        };
        try {
            return $this->transaccion(function () use ($actor,$id,$accion,$body,$rol,$usuario,$clave,$huella,$repeticion): array {
                $antes = $id === null ? null : $this->expediente($id, true);
                if ($id !== null) $this->verFlujo($actor, $id);
                if ($repetida = $repeticion()) return $repetida;
                $ahora = date('Y-m-d H:i:s');
                if ($antes) $this->dimensionAbiertaFlujo($antes, $accion);
                $motivo = $this->texto($body, 'motivo', 4000);
                $avisos = [];
                $recepcion = null;
                $flujoNuevo = $antes && $this->ingresoNuevoFlujo($id);
                if ($flujoNuevo && in_array($accion,['recibir','fin-recepcion','direccionar','agregar-item'],true)) {
                    throw new RuntimeException('Use la aprobación y la confirmación del destino de este expediente.',409);
                }
                if ($flujoNuevo && !$antes['autorizado_en'] && in_array($accion,['movimiento','verificar-movimiento','guardar-documentos',
                    'confirmar','confirmar-destinos','evaluar','rectificar-evaluacion','derivar-pnc','cerrar-fisico','cerrar-ambas'],true)) {
                    throw new RuntimeException('Facturación debe aprobar el ingreso antes de continuar la gestión física.',409);
                }
                switch ($accion) {
                    case 'ingresar':
                        $body['requiere_motivo_por_producto'] = true;
                        if (!isset($body['seleccion']) && !($rol==='bodega' && isset($body['productos']))) {
                            throw new RuntimeException('Seleccione los productos del documento o registre un ingreso provisional en Bodega.',422);
                        }
                    case 'crear':
                        if (isset($body['seleccion'])) {
                            [$id,$recepcion] = $this->crearConDocumentoFlujo($usuario,$rol,$body);
                        } elseif (isset($body['productos']) && $rol==='bodega') {
                            [$id,$recepcion] = $this->crearRecepcionProvisionalFlujo($usuario,$body);
                        } else {
                            $id = $this->crearFlujo($usuario,$body);
                        }
                        if ($rol === 'bodega' && !isset($body['seleccion']) && !isset($body['productos'])) {
                            $recepcion = $this->registroRecepcionFlujo($id,$usuario,$body, $this->items($id)[0]);
                        }
                        if ($rol==='bodega' || $accion==='ingresar') $avisos[]=['facturacion',null];
                        break;
                    case 'aprobar':
                        if (!$this->aprobacionDisponibleFlujo($antes)) throw new RuntimeException('Este expediente no requiere una nueva aprobación.',409);
                        $body['plan'] = $this->aprobarIngresoFlujo($antes,$usuario,$body,$ahora);
                        $destinos = array_column($body['plan'],'destino');
                        if (in_array('BOD102',$destinos,true)) $avisos[]=['bodega',null];
                        if (in_array('PNC',$destinos,true)) $avisos[]=['laboratorio',null];
                        break;
                    case 'derivar-pnc':
                        if (!$motivo) throw new RuntimeException('Justifique la derivación a PNC.',422);
                        $body['movimiento_id'] = $this->derivarIngresoFlujo($antes,$usuario,$body);
                        $avisos[]=['bodega',null];
                        break;
                    case 'recibir':
                        if (isset($body['recepciones'])) {
                            $recepcion = $this->recibirPartidasFlujo($id,$usuario,$body);
                        } else {
                            $item = $this->itemFlujo($id,$body);
                            $recepcion = $this->registroRecepcionFlujo($id,$usuario,$body,$item);
                        }
                        $avisos[] = ['facturacion',null];
                        break;
                    case 'agregar-item':
                        if ($antes['recepcion_finalizada_en']) throw new RuntimeException('La recepción ya finalizó.',409);
                        $this->agregarItemFlujo($id,$body);
                        break;
                    case 'fin-recepcion':
                        $this->finalizarRecepcionFlujo($id,$usuario,$ahora,$motivo);
                        break;
                    case 'direccionar':
                        $partida = $this->partidaFlujo($id,$body);
                        if ($partida['destino_inicial_id']) throw new RuntimeException('La partida ya fue direccionada.', 409);
                        $codigo = match ($partida['condicion_fisica']) {
                            'SELLADO_APTO' => 'BOD102', 'ABIERTO','DANADO','EN_DUDA' => 'PNC',
                            default => throw new RuntimeException('Antes debe constar la condición física.', 422),
                        };
                        if (isset($body['destino']) && $body['destino']!==$codigo) {
                            throw new RuntimeException('El destino seleccionado no corresponde a la condición de la partida.',422);
                        }
                        $this->actualizar('devolucion_recepcion_item',(int)$partida['id'],[
                            'destino_inicial_id'=>$this->destinoFlujo($codigo),'requiere_control_calidad'=>(int)($codigo === 'PNC'),
                        ]);
                        if (($body['vincular_entrada'] ?? false)===true) {
                            $mov = $this->movimientoFlujo($antes,$usuario,[
                                'tipo'=>'INGRESO','item_id'=>$partida['devolucion_item_id'],'destino'=>$codigo,
                                'unidad'=>$partida['unidad_recibida'],
                            ] + $body + ['cantidad'=>$partida['cantidad']],true);
                            $body['movimiento_id'] = $mov;
                        }
                        $avisos[] = [$codigo === 'PNC' ? 'laboratorio' : 'bodega',null];
                        break;
                    case 'evaluar':
                    case 'rectificar-evaluacion':
                        if ($accion==='evaluar' && isset($body['ingreso_pnc_id'])) {
                            [$recepcion,$body['partida_id']] = $this->recepcionEvaluadaFlujo($antes,$usuario,$body,$ahora);
                        }
                        $body['tareas_documentales'] = $this->evaluarFlujo($antes,$usuario,$body,$accion==='rectificar-evaluacion',$ahora);
                        $avisos[] = ['facturacion',null];
                        if (!empty($body['destinos']['BOD101']) || !empty($body['destinos']['BOD102'])) $avisos[] = ['bodega',null];
                        break;
                    case 'solicitar':
                    case 'responder':
                    case 'aceptar':
                    case 'aclarar':
                    case 'retirar-validacion':
                        $avisos = $this->validarVendedorFlujo($antes,$usuario,$accion,$body,$ahora);
                        break;
                    case 'origen':
                        $this->origenFlujo($antes,$usuario,$body);
                        break;
                    case 'regularizar':
                    case 'verificar-nc':
                        if ($accion==='verificar-nc') $this->id($body['resolucion_id'] ?? null);
                        $this->regularizarFlujo($antes,$usuario,$body);
                        break;
                    case 'rectificar-nc':
                        $rid = $this->id($body['resolucion_id'] ?? null);
                        if (!$motivo || !$this->fila("SELECT id FROM devolucion_resolucion WHERE id=? AND devolucion_id=? AND estado='ACTIVA'",[$rid,$id])) {
                            throw new RuntimeException('Seleccione una regularización activa e indique el motivo de corrección.', 422);
                        }
                        $this->actualizar('devolucion_resolucion',$rid,['estado'=>'ANULADA']);
                        break;
                    case 'movimiento':
                    case 'verificar-movimiento':
                        if ($accion==='verificar-movimiento') $this->id($body['movimiento_id'] ?? null);
                        if ($flujoNuevo && $accion==='movimiento' && empty($body['movimiento_id']) && !$motivo) {
                            throw new RuntimeException('Justifique el movimiento excepcional.',422);
                        }
                        $this->movimientoFlujo($antes,$usuario,$body);
                        break;
                    case 'guardar-documentos':
                        $documentos = $body['documentos'] ?? null;
                        if (!is_array($documentos) || !$documentos || count($documentos)>150) {
                            throw new RuntimeException('Seleccione los documentos que desea guardar.',422);
                        }
                        foreach ($documentos as $mid=>$documento) {
                            if (!is_array($documento)) throw new RuntimeException('Referencia documental inválida.',422);
                            $permitidos = array_intersect_key($documento,array_flip(['folio','fecha','opcion','referencia','guardar_pendiente',
                                'numerador','denominador','motivo_equivalencia']));
                            $this->movimientoFlujo($antes,$usuario,['movimiento_id'=>$this->id($mid)]+$permitidos);
                        }
                        $body['movimientos'] = array_keys($documentos);
                        break;
                    case 'rectificar-movimiento':
                        $mid = $this->id($body['movimiento_id'] ?? null);
                        if (!$motivo || $this->esTareaTecnicaFlujo($id,$mid) || !$this->fila("SELECT id FROM devolucion_movimiento WHERE id=? AND devolucion_id=? AND estado='REGISTRADO'
                            AND estado_verificacion='PENDIENTE' AND confirmado_en IS NULL AND tipo_operacion IS NOT NULL",[$mid,$id])) {
                            throw new RuntimeException('Se requiere un documento pendiente, sin confirmación física, y el motivo de la corrección.',422);
                        }
                        $this->actualizar('devolucion_movimiento',$mid,['estado'=>'ANULADO']);
                        break;
                    case 'confirmar-destinos':
                        $movimientos = $body['movimientos'] ?? null;
                        if (!is_array($movimientos) || !$movimientos || count($movimientos)>150) {
                            throw new RuntimeException('Seleccione los productos que puede confirmar.',422);
                        }
                        foreach (array_unique(array_map(fn($mid)=>$this->id($mid),$movimientos)) as $mid) {
                            [$nueva,$laboratorio] = $this->confirmarMovimientoFlujo($antes,$mid,$usuario,$ahora);
                            $recepcion = $nueva ?? $recepcion;
                            if ($laboratorio) $avisos['laboratorio']=['laboratorio',null];
                        }
                        break;
                    case 'confirmar':
                    case 'informar-diferencia':
                    case 'resolver-diferencia':
                        $mov = $this->fila("SELECT id,COALESCE(tipo_operacion,documento_tipo) tipo_operacion,confirmado_en,estado_verificacion FROM devolucion_movimiento WHERE id=? AND devolucion_id=? AND estado='REGISTRADO'",
                            [$this->id($body['movimiento_id'] ?? null),$id]);
                        if (!$mov || !in_array($mov['tipo_operacion'],['INGRESO','TRASLADO'],true) || $mov['confirmado_en']) {
                            throw new RuntimeException('El movimiento no se puede confirmar.', 409);
                        }
                        $diferencia = $this->diferenciaMovimientoFlujo($id,(int)$mov['id']);
                        if ($accion==='informar-diferencia') {
                            $plan = $this->planIngresoFlujo($id,(int)$mov['id']);
                            if (($plan['destino'] ?? null)==='PNC') throw new RuntimeException('Laboratorio registra las diferencias del ingreso a PNC.',409);
                            if (!$motivo || $diferencia) throw new RuntimeException('Describa la diferencia física pendiente de resolver.',422);
                            if (isset($body['cantidad_fisica'])) {
                                $body['cantidad_fisica'] = $this->decimal($this->unidades($body['cantidad_fisica'],true));
                                $fisica = $this->partidaMovimientoFlujo($id,(int)$mov['id']);
                                $body['unidad_fisica'] = $fisica['unidad_recibida'] ?? $plan['unidad'] ?? $this->fila(
                                    'SELECT unidad FROM devolucion_movimiento_item WHERE movimiento_id=? ORDER BY secuencia LIMIT 1',[$mov['id']])['unidad'];
                            }
                            $avisos[] = ['facturacion',null];
                        } elseif ($accion==='resolver-diferencia') {
                            if (!$motivo || !$diferencia) throw new RuntimeException('Justifique la resolución de la diferencia física.',422);
                            $avisos[] = ['bodega',null];
                        } else {
                            [$recepcion,$laboratorio] = $this->confirmarMovimientoFlujo($antes,(int)$mov['id'],$usuario,$ahora);
                            if ($laboratorio) $avisos[]=['laboratorio',null];
                            $partida = $this->partidaMovimientoFlujo($id,(int)$mov['id']);
                            if ($partida) {
                                $body['cantidad_fisica'] = $partida['cantidad'];
                                $body['unidad_fisica'] = $partida['unidad_recibida'];
                            }
                        }
                        break;
                    case 'cerrar-fisico':
                    case 'cerrar-comercial':
                    case 'cerrar-ambas':
                        $this->cerrarFlujo($antes,$accion,$usuario,$ahora);
                        break;
                    case 'reabrir':
                        $this->reabrirFlujo($actor,$antes,$body,$motivo);
                        break;
                }
                $despues = $this->expediente($id);
                if (empty($antes['cerrado_en']) && $despues['cerrado_en']) {
                    $avisos[] = ['facturacion',$despues['ejecutivo_usuario_id'] ? (int)$despues['ejecutivo_usuario_id'] : null,'cierre-general'];
                    if ($despues['codigo_vendedor']) {
                        $vendedor = $this->destinatario('ventas',$despues['codigo_vendedor']);
                        if ($vendedor) $avisos[] = ['ventas',$vendedor,'cierre-general'];
                    }
                }
                $detalle = array_intersect_key($body,array_flip(['item_id','partida_id','movimiento_id','resolucion_id','validacion_id',
                    'dimension','tipo','folio','cantidad','unidad','destinos','cantidad_fisica','unidad_fisica','plan','movimientos','tareas_documentales']));
                if ($recepcion) $detalle['recepcion_id'] = $recepcion;
                $this->historia($id,$actor,strtoupper($rol),strtoupper(str_replace('-','_',$accion)),$antes,$despues,$motivo,$detalle);
                $historial = (int)$this->db->mysql()->lastInsertId();
                $this->db->execute('UPDATE devolucion_historial SET clave_operacion=?,huella_solicitud=UNHEX(?) WHERE id=?',[$clave,$huella,$historial]);
                foreach ($avisos as $aviso) {
                    [$area,$destino] = $aviso;
                    $this->avisoFlujo($id,$historial,$aviso[2] ?? $accion,$area,$destino,$despues);
                }
                return ['id'=>$id,'recepcion_id'=>$recepcion];
            });
        } catch (PDOException $e) {
            if ((int)($e->errorInfo[1] ?? 0) === 1062 && ($repetida = $repeticion())) return $repetida;
            throw $e;
        }
    }

    private function dimensionAbiertaFlujo(array $dev, string $accion): void
    {
        if (in_array($dev['estado_comercial'],['RECHAZADA','ANULADA'],true)) throw new RuntimeException('Expediente inactivo.',409);
        $fisicas = ['recibir','fin-recepcion','direccionar','aprobar','derivar-pnc','evaluar','rectificar-evaluacion','movimiento','verificar-movimiento',
            'guardar-documentos','rectificar-movimiento','confirmar','confirmar-destinos','informar-diferencia','resolver-diferencia','cerrar-fisico','cerrar-ambas'];
        $comerciales = ['origen','regularizar','verificar-nc','rectificar-nc','solicitar','responder','aceptar','aclarar','retirar-validacion','cerrar-comercial','cerrar-ambas'];
        if (($dev['estado_fisico'] === 'CERRADO' && in_array($accion,$fisicas,true)) ||
            ($dev['estado_comercial'] === 'CERRADA' && in_array($accion,$comerciales,true)) ||
            ($accion === 'agregar-item' && ($dev['estado_fisico'] === 'CERRADO' || $dev['estado_comercial'] === 'CERRADA'))) {
            throw new RuntimeException('La dimensión afectada está cerrada.',409);
        }
    }

    private function ingresoNuevoFlujo(int $id): bool
    {
        return (bool)$this->fila("SELECT id FROM devolucion_historial WHERE devolucion_id=?
            AND accion IN ('INGRESAR','APROBAR') LIMIT 1",[$id]);
    }

    private function aprobacionDisponibleFlujo(array $dev): bool
    {
        return (bool)$this->fila('SELECT d.id FROM devolucion d WHERE d.id=? AND '.$this->aprobacionSqlFlujo(),[$dev['id']]);
    }

    private function aprobarIngresoFlujo(array $dev,int $usuario,array $body,string $ahora): array
    {
        $id = (int)$dev['id'];
        $items = $this->items($id);
        $decisiones = $body['productos'] ?? null;
        if (!$items || !is_array($decisiones) || count($decisiones)!==count($items)) {
            throw new RuntimeException('Defina un destino para cada producto ingresado.',422);
        }
        $plan = [];
        foreach ($items as $item) {
            $indice = (int)$item['id'];
            $d = $decisiones[$indice] ?? null;
            if (!is_array($d)) throw new RuntimeException('Defina un destino para cada producto ingresado.',422);
            $destino = $this->texto($d,'destino',15,true);
            if (!in_array($destino,['BOD102','PNC'],true)) throw new RuntimeException('Seleccione Bodega 102 o PNC como destino inicial.',422);
            $unidad = (string)$item['unidad'];
            $recibido = $this->unidades($item['cantidad_recibida'] ?? '0',true);
            $declarado = $recibido ?: $this->unidades($item['cantidad_solicitada'] ?? null);
            $partida = $this->fila("SELECT ri.id FROM devolucion_recepcion_item ri JOIN devolucion_recepcion r ON r.id=ri.recepcion_id
                WHERE ri.devolucion_item_id=? AND r.estado IN ('PARCIAL','COMPLETA') AND ri.condicion_fisica IN ('ABIERTO','DANADO','EN_DUDA') LIMIT 1",
                [$indice]);
            if ($destino==='BOD102' && $partida) throw new RuntimeException('Un producto abierto, dañado o en duda requiere PNC.',422);
            $destinoId = $this->destinoFlujo($destino);
            $calidad = (int)($destino==='PNC');
            $this->actualizar('devolucion_item',$indice,['destino_fisico_id'=>$destinoId,'requiere_calidad'=>$calidad]);
            $this->db->execute("UPDATE devolucion_recepcion_item ri JOIN devolucion_recepcion r ON r.id=ri.recepcion_id
                SET ri.destino_inicial_id=?,ri.requiere_control_calidad=?
                WHERE ri.devolucion_item_id=? AND r.estado IN ('PARCIAL','COMPLETA')",[$destinoId,$calidad,$indice]);
            $movimiento = $this->movimientoFlujo($dev,$usuario,[
                'tipo'=>'INGRESO','item_id'=>$indice,'destino'=>$destino,'unidad'=>$unidad,
                'guardar_pendiente'=>($body['guardar_pendiente'] ?? false)===true,
            ] + $d + ['folio'=>$body['folio'] ?? null,'cantidad'=>$this->decimal($declarado)],true);
            $plan[] = ['item_id'=>$indice,'movimiento_id'=>$movimiento,'destino'=>$destino,
                'cantidad'=>$this->decimal($declarado),'unidad'=>$unidad,'capturada'=>$recibido>0];
        }
        $this->actualizar('devolucion',$id,['autorizado_en'=>$ahora,'autorizado_por_usuario_id'=>$usuario]);
        if (!$dev['recepcion_finalizada_en'] && !in_array(false,array_column($plan,'capturada'),true)) {
            $this->finalizarRecepcionFlujo($id,$usuario,$ahora,$this->texto($body,'motivo',4000));
        }
        return $plan;
    }

    private function planIngresoFlujo(int $id,int $movimiento): ?array
    {
        $h = $this->fila("SELECT detalle_json FROM devolucion_historial WHERE devolucion_id=? AND accion='APROBAR' ORDER BY id DESC LIMIT 1",[$id]);
        foreach (json_decode($h['detalle_json'] ?? '{}',true)['plan'] ?? [] as $linea) {
            if ((int)$linea['movimiento_id']===$movimiento) return $linea;
        }
        return null;
    }

    private function confirmarMovimientoFlujo(array $dev,int $mid,int $usuario,string $ahora): array
    {
        $id = (int)$dev['id'];
        $movimiento = $this->fila("SELECT COALESCE(tipo_operacion,documento_tipo) operacion,confirmado_en
            FROM devolucion_movimiento WHERE id=? AND devolucion_id=? AND estado='REGISTRADO'",[$mid,$id]);
        if (!$movimiento || !in_array($movimiento['operacion'],['INGRESO','TRASLADO'],true) || $movimiento['confirmado_en']) {
            throw new RuntimeException('El movimiento no se puede confirmar.',409);
        }
        if ($this->diferenciaMovimientoFlujo($id,$mid)) throw new RuntimeException('Resuelva la diferencia física antes de confirmar.',409);
        $plan = $movimiento['operacion']==='INGRESO' ? $this->planIngresoFlujo($id,$mid) : null;
        if (($plan['destino'] ?? null)==='PNC') {
            throw new RuntimeException('Laboratorio acredita la existencia física con la evaluación.',409);
        }
        $this->actualizar('devolucion_movimiento',$mid,['confirmado_en'=>$ahora,'confirmado_por_usuario_id'=>$usuario]);
        $recepcion = $plan ? $this->confirmarIngresoFlujo($id,$plan,$usuario,$ahora) : null;
        $derivada = $this->activarDerivacionFlujo($id,$mid);
        return [$recepcion,$derivada];
    }

    private function confirmarIngresoFlujo(int $id,array $plan,int $usuario,string $ahora): ?int
    {
        if ($plan['capturada']) return null;
        $item = $this->itemFlujo($id,['item_id'=>$plan['item_id']]);
        $recepcion = $this->registroRecepcionFlujo($id,$usuario,[
            'unidad'=>$plan['unidad'],'cantidad'=>$plan['cantidad'],
        ],$item,null,true);
        $this->db->execute('UPDATE devolucion_recepcion_item SET destino_inicial_id=?,requiere_control_calidad=? WHERE recepcion_id=?',
            [$item['destino_fisico_id'],$item['requiere_calidad'],$recepcion]);
        if (!$this->fila('SELECT id FROM devolucion_item WHERE devolucion_id=? AND COALESCE(cantidad_recibida,0)=0 LIMIT 1',[$id])) {
            $this->finalizarRecepcionFlujo($id,$usuario,$ahora,null);
        }
        return $recepcion;
    }

    private function recepcionEvaluadaFlujo(array $dev,int $usuario,array $body,string $ahora): array
    {
        $id = (int)$dev['id'];
        $mid = $this->id($body['ingreso_pnc_id']);
        $plan = $this->planIngresoFlujo($id,$mid);
        $movimiento = $this->fila("SELECT m.confirmado_en,mi.cantidad,mi.unidad FROM devolucion_movimiento m
            JOIN devolucion_movimiento_item mi ON mi.movimiento_id=m.id WHERE m.id=? AND m.devolucion_id=? AND m.estado='REGISTRADO'",
            [$mid,$id]);
        if (!$movimiento || $movimiento['confirmado_en'] || ($plan['destino'] ?? null)!=='PNC' || $plan['capturada'] ||
            $this->diferenciaMovimientoFlujo($id,$mid)) {
            throw new RuntimeException('Seleccione un ingreso a PNC pendiente de acreditar.',409);
        }
        $item = $this->itemFlujo($id,['item_id'=>$plan['item_id']]);
        $unidad = $this->texto($body,'unidad',30,true);
        $efectiva = $this->unidades($body['cantidad'] ?? null,true);
        if ($efectiva===0) throw new RuntimeException('Para registrar una evaluación sin producto recuperado debe constar una recepción física previa.',422);
        if (strcasecmp($unidad,$plan['unidad'])!==0 || $efectiva>$this->unidades($plan['cantidad'])) {
            throw new RuntimeException('La recepción acreditada debe respetar la unidad y cantidad del ingreso aprobado.',422);
        }
        $justificacion = $this->justificacionEvaluacionFlujo($body,$efectiva!==$this->unidades($plan['cantidad']));
        $recepcion = $this->registroRecepcionFlujo($id,$usuario,['unidad'=>$plan['unidad'],'cantidad'=>$this->decimal($efectiva)],$item,null,true);
        $this->db->execute('UPDATE devolucion_recepcion_item SET destino_inicial_id=?,requiere_control_calidad=1 WHERE recepcion_id=?',
            [$this->destinoFlujo('PNC'),$recepcion]);
        if ($justificacion) $this->actualizar('devolucion_item',(int)$item['id'],[
            'motivo_no_recibida'=>$justificacion,'no_recibida_por_usuario_id'=>$usuario,
        ]);
        if (!$this->fila('SELECT id FROM devolucion_item WHERE devolucion_id=? AND COALESCE(cantidad_recibida,0)=0 LIMIT 1',[$id])) {
            $this->finalizarRecepcionFlujo($id,$usuario,$ahora,null);
        }
        return [$recepcion,(int)$this->fila('SELECT id FROM devolucion_recepcion_item WHERE recepcion_id=?',[$recepcion])['id']];
    }

    private function derivarIngresoFlujo(array $dev,int $usuario,array $body): int
    {
        $id = (int)$dev['id'];
        $item = $this->itemFlujo($id,$body);
        $bodega102 = $this->destinoFlujo('BOD102');
        $ingreso = $this->fila("SELECT m.id FROM devolucion_movimiento m JOIN devolucion_movimiento_item mi ON mi.movimiento_id=m.id
            WHERE m.devolucion_id=? AND mi.devolucion_item_id=? AND m.estado='REGISTRADO' AND m.destino_fisico_id=?
              AND COALESCE(m.tipo_operacion,m.documento_tipo)='INGRESO' AND m.confirmado_en IS NOT NULL LIMIT 1",[$id,$item['id'],$bodega102]);
        $destinoPnc = $this->destinoFlujo('PNC');
        if (!$ingreso || $this->fila("SELECT m.id FROM devolucion_movimiento m JOIN devolucion_movimiento_item mi ON mi.movimiento_id=m.id
            WHERE m.devolucion_id=? AND mi.devolucion_item_id=? AND m.estado='REGISTRADO' AND m.origen_fisico_id=? AND m.destino_fisico_id=?",
            [$id,$item['id'],$bodega102,$destinoPnc])) {
            throw new RuntimeException('La derivación requiere un ingreso confirmado en 102 y una sola gestión vigente hacia PNC.',409);
        }
        return $this->movimientoFlujo($dev,$usuario,[
            'tipo'=>'TRASLADO','destino'=>'PNC','cantidad'=>$item['cantidad_recibida'],'unidad'=>$item['unidad'],
        ] + $body,true,$bodega102);
    }

    private function activarDerivacionFlujo(int $id,int $movimiento): bool
    {
        $m = $this->fila("SELECT mi.devolucion_item_id FROM devolucion_movimiento m JOIN devolucion_movimiento_item mi ON mi.movimiento_id=m.id
            JOIN devolucion_destino_fisico origen ON origen.id=m.origen_fisico_id
            JOIN devolucion_destino_fisico destino ON destino.id=m.destino_fisico_id
            WHERE m.id=? AND m.devolucion_id=? AND origen.codigo='BOD102' AND destino.codigo='PNC'",
            [$movimiento,$id]);
        if (!$m) return false;
        $this->db->execute("UPDATE devolucion_recepcion_item ri JOIN devolucion_recepcion r ON r.id=ri.recepcion_id
            SET ri.requiere_control_calidad=1 WHERE ri.devolucion_item_id=? AND r.estado IN ('PARCIAL','COMPLETA')",[$m['devolucion_item_id']]);
        return true;
    }

    private function diferenciaMovimientoFlujo(int $id,int $movimiento): bool
    {
        return $this->observacionMovimientoFlujo($id,$movimiento)!==null;
    }

    private function observacionMovimientoFlujo(int $id,int $movimiento): ?array
    {
        $evento = $this->fila("SELECT accion,comentario,
            JSON_UNQUOTE(JSON_EXTRACT(detalle_json,'$.cantidad_fisica')) cantidad,
            JSON_UNQUOTE(JSON_EXTRACT(detalle_json,'$.unidad_fisica')) unidad FROM devolucion_historial WHERE devolucion_id=?
            AND accion IN ('INFORMAR_DIFERENCIA','RESOLVER_DIFERENCIA')
            AND JSON_UNQUOTE(JSON_EXTRACT(detalle_json,'$.movimiento_id'))=? ORDER BY id DESC LIMIT 1",[$id,(string)$movimiento]);
        if (($evento['accion'] ?? null)!=='INFORMAR_DIFERENCIA') return null;
        unset($evento['accion']);
        return $evento;
    }

    private function partidaMovimientoFlujo(int $id,int $movimiento): ?array
    {
        return $this->fila("SELECT ri.cantidad,ri.unidad_recibida FROM devolucion_historial h JOIN devolucion_recepcion_item ri
            ON ri.id=CAST(JSON_UNQUOTE(JSON_EXTRACT(h.detalle_json,'$.partida_id')) AS UNSIGNED)
            WHERE h.devolucion_id=? AND h.accion='DIRECCIONAR'
            AND JSON_UNQUOTE(JSON_EXTRACT(h.detalle_json,'$.movimiento_id'))=? ORDER BY h.id DESC LIMIT 1",[$id,(string)$movimiento]);
    }

    private function crearFlujo(int $usuario, array $body,bool $itemInicial=true): int
    {
        $fecha = $this->fecha($body,'fecha') ?? date('Y-m-d');
        $cliente = $this->texto($body,'cliente',255);
        $id = $this->insertar('devolucion',[
            'numero'=>$this->correlativo((int)substr($fecha,0,4)), 'fecha'=>$fecha,
            'creado_por_usuario_id'=>$usuario,'cliente_nombre'=>$cliente,'observaciones'=>$this->texto($body,'observaciones',4000),
        ]);
        if ($itemInicial) $this->agregarItemFlujo($id,$body);
        return $id;
    }

    private function agregarItemFlujo(int $id,array $body): int
    {
        $producto = $this->texto($body,'producto',250,true);
        $solicitada = isset($body['solicitada']) ? $this->decimal($this->unidades($body['solicitada'])) : null;
        $unidad = $this->texto($body,'unidad',30,$solicitada !== null);
        return $this->insertar('devolucion_item',[
            'devolucion_id'=>$id,'secuencia'=>$this->secuencia('devolucion_item',$id),'descripcion_producto'=>$producto,
            'unidad'=>$unidad,'cantidad_solicitada'=>$solicitada,'codigo_producto'=>$this->texto($body,'codigo_producto',50),
            'observaciones'=>$this->texto($body,'observaciones',4000),
        ]);
    }

    private function itemFlujo(int $id, array $body): array
    {
        $item = $this->fila('SELECT * FROM devolucion_item WHERE id=? AND devolucion_id=?',[$this->id($body['item_id'] ?? null),$id]);
        if (!$item) throw new RuntimeException('El producto no pertenece al expediente.',404);
        return $item;
    }

    private function partidaFlujo(int $id, array $body): array
    {
        $partida = $this->fila("SELECT ri.* FROM devolucion_recepcion_item ri JOIN devolucion_recepcion r ON r.id=ri.recepcion_id
            WHERE ri.id=? AND r.devolucion_id=? AND r.estado IN ('PARCIAL','COMPLETA')",[$this->id($body['partida_id'] ?? null),$id]);
        if (!$partida) throw new RuntimeException('La partida no pertenece al expediente.',404);
        return $partida;
    }

    private function destinoFlujo(string $codigo): int
    {
        $d = $this->fila('SELECT id FROM devolucion_destino_fisico WHERE codigo=? AND activo=1',[$codigo]);
        if (!$d) throw new RuntimeException('Destino no habilitado.',422);
        return (int)$d['id'];
    }

    private function registroRecepcionFlujo(int $id,int $usuario,array $body,array $item,?int $recepcion=null,bool $condicionOpcional=false): int
    {
        if ($this->expediente($id)['recepcion_finalizada_en']) throw new RuntimeException('La recepción ya finalizó.',409);
        $cantidad = $this->unidades($body['cantidad'] ?? null);
        $unidad = $this->texto($body,'unidad',30,true);
        $condicion = $this->texto($body,'condicion',20,!$condicionOpcional);
        if ($condicion!==null && !in_array($condicion,['SELLADO_APTO','ABIERTO','DANADO','EN_DUDA'],true)) {
            throw new RuntimeException('Condición física inválida.',422);
        }
        $equivalencia = $item['unidad'] === null ? null : $this->equivalenciaFlujo($unidad,$item['unidad'],$usuario,
            ['item_id'=>$item['id']] + $body);
        $cantidadAnterior = $item['cantidad_recibida'];
        $convertida = $equivalencia ? $this->unidades($this->convertirFlujo($cantidad,$equivalencia)) : $cantidad;
        $total = $cantidadAnterior !== null ? $this->unidades($cantidadAnterior,true) + $convertida : null;
        if ($total !== null && $item['cantidad_solicitada'] !== null && $total > $this->unidades($item['cantidad_solicitada'])) {
            throw new RuntimeException('La cantidad supera lo solicitado.',422);
        }
        if ($total !== null && $item['cantidad_solicitada']===null) $this->ampliarReservaRecepcionFlujo($id,(int)$item['id'],$total);
        $recepcion ??= $this->insertar('devolucion_recepcion',[
            'devolucion_id'=>$id,'secuencia'=>$this->secuencia('devolucion_recepcion',$id),'recibido_por_usuario_id'=>$usuario,
            'fecha_recepcion'=>date('Y-m-d H:i:s'),
            'observaciones'=>$this->texto($body,'observaciones',4000),
        ]);
        $this->insertar('devolucion_recepcion_item',[
            'recepcion_id'=>$recepcion,'devolucion_item_id'=>$item['id'],'secuencia'=>(int)$this->fila(
                'SELECT COALESCE(MAX(secuencia),0)+1 numero FROM devolucion_recepcion_item WHERE recepcion_id=?',[$recepcion])['numero'],
            'cantidad'=>$this->decimal($cantidad),'unidad_recibida'=>$unidad,'condicion_fisica'=>$condicion,'equivalencia_id'=>$equivalencia['id'] ?? null,
            'observaciones'=>$this->texto($body,'descripcion_condicion',4000, $condicion==='DANADO' || $condicion==='EN_DUDA'),
        ]);
        $this->actualizar('devolucion_item',(int)$item['id'],[
            'unidad'=>$item['unidad'] ?? $unidad,'cantidad_recibida'=>$total === null ? null : $this->decimal($total),'estado'=>'RECIBIDO_PARCIAL',
        ]);
        $cliente = $this->texto($body,'cliente',255);
        if ($cliente && $this->expediente($id)['estado_comercial'] === 'CERRADA') {
            throw new RuntimeException('Para corregir los antecedentes del cliente se requiere reabrir la dimensión comercial.',409);
        }
        $this->actualizar('devolucion',$id,['estado_fisico'=>'RECEPCION_PARCIAL'] + ($cliente ? ['cliente_nombre'=>$cliente] : []));
        return $recepcion;
    }

    private function ampliarReservaRecepcionFlujo(int $id,int $item,int $total): void
    {
        $imp = $this->fila('SELECT id,documento_linea_id,cantidad_operacion,equivalencia_id FROM devolucion_documento_imputacion
            WHERE devolucion_item_id=?',[$item]);
        if (!$imp || $total<=$this->unidades($imp['cantidad_operacion'])) return;
        if ($imp['equivalencia_id'] || $this->expediente($id)['estado_comercial']==='CERRADA') {
            throw new RuntimeException('Facturación debe revisar la cantidad reservada para este producto.',409);
        }
        $linea = $this->fila('SELECT cantidad_documental FROM devolucion_documento_linea WHERE id=? FOR UPDATE',[$imp['documento_linea_id']]);
        $asignada = $this->fila('SELECT COALESCE(SUM(cantidad_documento),0) cantidad FROM devolucion_documento_imputacion
            WHERE documento_linea_id=? AND devolucion_item_id IS NOT NULL AND id<>? FOR UPDATE',[$imp['documento_linea_id'],$imp['id']]);
        if ($total+$this->unidades($asignada['cantidad'],true)>$this->unidades($linea['cantidad_documental'])) {
            throw new RuntimeException('La cantidad recibida excede el saldo del documento original.',409);
        }
        $cantidad = $this->decimal($total);
        $this->actualizar('devolucion_documento_imputacion',(int)$imp['id'],['cantidad_operacion'=>$cantidad,'cantidad_documento'=>$cantidad]);
    }

    private function recibirPartidasFlujo(int $id,int $usuario,array $body): int
    {
        $partidas = $body['recepciones'];
        if (!is_array($partidas) || count($partidas)<1 || count($partidas)>50) throw new RuntimeException('Seleccione los productos recibidos.',422);
        $recepcion = null;
        foreach ($partidas as $itemId=>$partida) {
            if (!is_array($partida)) throw new RuntimeException('Partida inválida.',422);
            $item = $this->itemFlujo($id,['item_id'=>$itemId]);
            $recepcion = $this->registroRecepcionFlujo($id,$usuario,$partida + [
                'observaciones'=>$body['observaciones'] ?? null,
            ],$item,$recepcion);
        }
        return $recepcion;
    }

    private function finalizarRecepcionFlujo(int $id,int $usuario,string $ahora,?string $motivo): void
    {
        if ($this->expediente($id)['recepcion_finalizada_en']) throw new RuntimeException('La recepción ya finalizó.',409);
        $ultima = $this->fila("SELECT id FROM devolucion_recepcion WHERE devolucion_id=? AND estado='PARCIAL' ORDER BY secuencia DESC LIMIT 1",[$id]);
        if (!$ultima) throw new RuntimeException('Registre la recepción antes de finalizarla.',409);
        foreach ($this->items($id) as $item) {
            if ($item['cantidad_recibida'] === null) throw new RuntimeException('Resuelva la equivalencia entre unidades de recepción.',409);
            $faltante = $item['cantidad_solicitada'] === null ? 0 : $this->unidades($item['cantidad_solicitada']) - $this->unidades($item['cantidad_recibida'],true);
            $justificacion = $item['motivo_no_recibida'] ?? $motivo;
            if (($faltante > 0 || $this->unidades($item['cantidad_recibida'],true) === 0) && !$justificacion) {
                throw new RuntimeException('Justifique los productos o cantidades no recibidos.',422);
            }
            $this->actualizar('devolucion_item',(int)$item['id'],[
                'cantidad_no_recibida'=>$this->decimal($faltante),'motivo_no_recibida'=>$faltante > 0 ? $justificacion : null,
                'no_recibida_por_usuario_id'=>$faltante > 0 ? ($item['no_recibida_por_usuario_id'] ?? $usuario) : null,'estado'=>'RECIBIDO',
            ]);
        }
        $this->actualizar('devolucion_recepcion',(int)$ultima['id'],['estado'=>'COMPLETA']);
        $this->actualizar('devolucion',$id,[
            'estado_fisico'=>'RECIBIDO','recepcion_finalizada_en'=>$ahora,'recepcion_finalizada_por_usuario_id'=>$usuario,
        ]);
    }

    private function evaluarFlujo(array $dev,int $usuario,array $body,bool $rectificar,string $ahora): array
    {
        $id = (int)$dev['id'];
        $partida = $this->partidaFlujo($id,$body);
        $anterior = $this->fila('SELECT id FROM devolucion_calidad_evaluacion WHERE recepcion_item_id=? ORDER BY id DESC LIMIT 1',[$partida['id']]);
        if (!$partida['requiere_control_calidad'] || ($rectificar !== ($anterior !== null))) {
            throw new RuntimeException('La partida no admite esta operación de Laboratorio.',409);
        }
        $unidad = $this->texto($body,'unidad',30,true);
        $efectiva = $this->unidades($body['cantidad'] ?? null,true);
        $equivalencia = $this->equivalenciaFlujo($partida['unidad_recibida'],$unidad,$usuario,
            ['item_id'=>$partida['devolucion_item_id']] + $body);
        $cantidadComparada = $this->unidades($partida['cantidad']);
        if ($equivalencia) $cantidadComparada = $this->unidades($this->convertirFlujo($cantidadComparada,$equivalencia),true);
        $ingreso = $this->ingresoTecnicoFlujo($id,$partida);
        $administrativa = isset($ingreso['cantidad_asignable']) ? $this->cantidadComparableFlujo(
            (int)$partida['devolucion_item_id'],$ingreso['unidad'],$unidad,$ingreso['cantidad_asignable']) : null;
        $consumoPrevio = ($body['consumo_previo'] ?? false)===true;
        if ($consumoPrevio && ($administrativa===null || $administrativa<=$efectiva)) {
            throw new RuntimeException('Solo puede registrar consumo previo cuando existe una diferencia administrativa positiva y conciliable.',422);
        }
        $diferencia = $this->justificacionEvaluacionFlujo($body,$cantidadComparada!==$efectiva ||
            ($administrativa!==null && $administrativa!==$efectiva));
        $resultado = $this->texto($body,'resultado',20,true);
        if (!isset(self::RESULTADOS_CALIDAD[$resultado])) throw new RuntimeException('Resultado inválido.',422);
        $destinos = $body['destinos'] ?? null;
        if (!is_array($destinos) || array_diff(array_keys($destinos),['BOD101','BOD102','PNC'])) throw new RuntimeException('Destinos inválidos.',422);
        $cantidades = array_map(fn($c) => $this->unidades($c,true),$destinos);
        $total = array_sum($cantidades);
        if ($total > $efectiva) throw new RuntimeException('La distribución supera la cantidad efectiva.',422);
        if ($total < $efectiva) throw new RuntimeException('Queda cantidad efectiva por distribuir.',422);
        $previas = [];
        if ($rectificar) {
            $this->texto($body,'motivo',4000,true);
            $previas = array_column($this->filas("SELECT id,destino_fisico_id FROM devolucion_clasificacion
                WHERE recepcion_item_id=? AND estado='VIGENTE'",[$partida['id']]),'id','destino_fisico_id');
            $this->db->execute("UPDATE devolucion_clasificacion SET estado='ANULADA' WHERE recepcion_item_id=? AND estado='VIGENTE'",[$partida['id']]);
        }
        $evaluacion = $this->insertar('devolucion_calidad_evaluacion',[
            'devolucion_item_id'=>$partida['devolucion_item_id'],'recepcion_item_id'=>$partida['id'],
            'cantidad_documental_controlada'=>$partida['cantidad'],'cantidad_efectiva'=>$this->decimal($efectiva),
            'resultado'=>$resultado,'dictamen'=>$this->texto($body,'dictamen',4000,true) . ($diferencia ? "\nDiferencia física. " . $diferencia : ''),'unidad_efectiva'=>$unidad,
            'fecha_evaluacion'=>date('Y-m-d'),'registrado_por_usuario_id'=>$usuario,
            'equivalencia_id'=>$equivalencia['id'] ?? null,
        ]);
        foreach ($cantidades as $destino=>$cantidad) {
            if ($cantidad === 0) continue;
            $destinoId = $this->destinoFlujo($destino);
            $this->insertar('devolucion_clasificacion',[
                'recepcion_item_id'=>$partida['id'],'evaluacion_id'=>$evaluacion,'destino_fisico_id'=>$destinoId,
                'cantidad'=>$this->decimal($cantidad),'unidad'=>$unidad,'registrado_por_usuario_id'=>$usuario,
                'equivalencia_id'=>$equivalencia['id'] ?? null,'reemplaza_id'=>$previas[$destinoId] ?? null,
            ]);
        }
        if (!$ingreso) return [];
        if (!$ingreso['confirmado_en']) {
            $this->actualizar('devolucion_movimiento',(int)$ingreso['id'],['confirmado_en'=>$ahora,'confirmado_por_usuario_id'=>$usuario]);
        }
        unset($cantidades['PNC']);
        if ($consumoPrevio) {
            $cantidades['CONSUMO_INTERNO'] = $administrativa-$efectiva;
        }
        return $this->reconciliarTareasTecnicasFlujo($dev,$usuario,$partida,$unidad,$cantidades);
    }

    private function justificacionEvaluacionFlujo(array $body,bool $diferencia): ?string
    {
        if (!is_bool($body['consumo_previo'] ?? false)) {
            throw new RuntimeException('La clasificación de la diferencia es inválida.',422);
        }
        if (($body['consumo_previo'] ?? false)===true) {
            return $this->texto($body,'justificacion_diferencia',4000,true);
        }
        if (!$diferencia) return null;
        $campo = array_key_exists('consumo_previo',$body) ? 'motivo_diferencia' : 'justificacion_diferencia';
        return $this->texto($body,$campo,4000,true);
    }

    private function ingresoTecnicoFlujo(int $id,array $partida): ?array
    {
        if (!$this->ingresoNuevoFlujo($id)) return null;
        $pnc = $this->destinoFlujo('PNC');
        if ((int)$partida['destino_inicial_id']!==$pnc) return null;
        $partidas = $this->filas("SELECT ri.cantidad,ri.unidad_recibida FROM devolucion_recepcion_item ri JOIN devolucion_recepcion r ON r.id=ri.recepcion_id
            WHERE ri.devolucion_item_id=? AND r.estado IN ('PARCIAL','COMPLETA') AND ri.destino_inicial_id=?",[$partida['devolucion_item_id'],$pnc]);
        $entradas = $this->filas("SELECT m.id,m.confirmado_en,mi.cantidad,mi.unidad FROM devolucion_movimiento m
            JOIN devolucion_movimiento_item mi ON mi.movimiento_id=m.id WHERE m.devolucion_id=? AND mi.devolucion_item_id=?
            AND m.estado='REGISTRADO' AND m.destino_fisico_id=? AND (COALESCE(m.tipo_operacion,m.documento_tipo)='INGRESO'
                OR (COALESCE(m.tipo_operacion,m.documento_tipo)='TRASLADO' AND m.origen_fisico_id IS NOT NULL AND m.confirmado_en IS NOT NULL))",
            [$id,$partida['devolucion_item_id'],$pnc]);
        if (count($entradas)!==1) return null;
        $entrada = $entradas[0];
        if (count($partidas)===1) return $entrada+['cantidad_asignable'=>$entrada['cantidad']];
        $total = 0;
        foreach ($partidas as $recibida) {
            $total += $this->cantidadComparableFlujo((int)$partida['devolucion_item_id'],$recibida['unidad_recibida'],$entrada['unidad'],$recibida['cantidad']);
        }
        // Solo se atribuye consumo automáticamente si cada partida tiene base administrativa inequívoca.
        if ($total===$this->unidades($entrada['cantidad'])) {
            $entrada['cantidad_asignable'] = $this->decimal($this->cantidadComparableFlujo(
                (int)$partida['devolucion_item_id'],$partida['unidad_recibida'],$entrada['unidad'],$partida['cantidad']));
        }
        return $entrada;
    }

    private function tareasTecnicasFlujo(int $id,?int $partida=null): array
    {
        $filas = $this->filas("SELECT detalle_json FROM devolucion_historial WHERE devolucion_id=?
            AND accion IN ('EVALUAR','RECTIFICAR_EVALUACION') ORDER BY id DESC",[$id]);
        $tareas = [];
        foreach ($filas as $fila) {
            $detalle = json_decode($fila['detalle_json'] ?? '{}',true) ?? [];
            if ($partida!==null && (int)($detalle['partida_id'] ?? 0)!==$partida) continue;
            $registradas = $detalle['tareas_documentales'] ?? [];
            if ($partida!==null) return $registradas;
            array_push($tareas,...array_values($registradas));
        }
        return $tareas;
    }

    private function esTareaTecnicaFlujo(int $id,int $movimiento): bool
    {
        return in_array($movimiento,$this->tareasTecnicasFlujo($id),true);
    }

    private function reconciliarTareasTecnicasFlujo(array $dev,int $usuario,array $partida,string $unidad,array $cantidades): array
    {
        $id = (int)$dev['id'];
        $item = (int)$partida['devolucion_item_id'];
        $pnc = $this->destinoFlujo('PNC');
        $previas = $this->tareasTecnicasFlujo($id,(int)$partida['id']);
        $automaticas = $this->tareasTecnicasFlujo($id);
        $tareas = [];
        foreach (['BOD102','BOD101','CONSUMO_INTERNO'] as $clave) {
            $tipo = $clave==='CONSUMO_INTERNO' ? $clave : 'TRASLADO';
            $destino = $tipo==='TRASLADO' ? $this->destinoFlujo($clave) : null;
            $cantidad = $cantidades[$clave] ?? 0;
            $existentes = $this->filas("SELECT m.id,m.confirmado_en,m.estado_verificacion,i.cantidad,i.unidad
                FROM devolucion_movimiento m JOIN devolucion_movimiento_item i ON i.movimiento_id=m.id
                WHERE m.devolucion_id=? AND i.devolucion_item_id=? AND m.estado='REGISTRADO'
                AND m.origen_fisico_id=? AND m.destino_fisico_id <=> ? AND COALESCE(m.tipo_operacion,m.documento_tipo)=?",
                [$id,$item,$pnc,$destino,$tipo]);
            if (array_diff(array_map('intval',array_column($existentes,'id')),$automaticas)) {
                throw new RuntimeException('Ya existen movimientos para este producto y destino. Facturación debe conciliar esas referencias antes de rectificar.',409);
            }
            $anterior = array_column($existentes,null,'id')[$previas[$clave] ?? 0] ?? null;
            if ($anterior && $anterior['unidad']===$unidad && $this->unidades($anterior['cantidad'])===$cantidad) {
                $tareas[$clave] = (int)$anterior['id'];
                continue;
            }
            if ($anterior) {
                if ($anterior['confirmado_en'] || $this->verificadoFlujo($anterior['estado_verificacion'])) {
                    throw new RuntimeException('La rectificación cambia un destino confirmado o un documento verificado. Concilie la corrección con Facturación.',409);
                }
                $this->actualizar('devolucion_movimiento',(int)$anterior['id'],['estado'=>'ANULADO']);
            }
            if ($cantidad>0) $tareas[$clave] = $this->movimientoFlujo($dev,$usuario,[
                'tipo'=>$tipo,'destino'=>$clave,'item_id'=>$item,'unidad'=>$unidad,'cantidad'=>$this->decimal($cantidad),
            ]);
        }
        return $tareas;
    }

    private function validarVendedorFlujo(array $dev,int $usuario,string $accion,array $body,string $ahora): array
    {
        $id = (int)$dev['id'];
        if ($accion === 'solicitar') {
            $codigo = $dev['codigo_vendedor'];
            $vendedor = $this->id($body['vendedor_usuario_id'] ?? null);
            if (!$codigo || !$this->usuariosArea('ventas',$codigo,$vendedor) ||
                $this->fila("SELECT id FROM devolucion_respaldo WHERE devolucion_id=? AND estado IN ('PENDIENTE','RECIBIDO')",[$id])) {
                throw new RuntimeException('Seleccione un vendedor vinculado al documento y resuelva primero la validación activa.',422);
            }
            $this->insertar('devolucion_respaldo',[
                'devolucion_id'=>$id,'codigo_vendedor'=>$codigo,'vendedor_usuario_id'=>$vendedor,
                'solicitado_por_usuario_id'=>$usuario,'motivo_solicitud'=>$this->texto($body,'motivo',4000,true),
            ]);
            $this->actualizar('devolucion',$id,['estado_comercial'=>'PENDIENTE_RESPALDO']);
            return [['ventas',$vendedor]];
        }
        $respaldo = $this->fila('SELECT * FROM devolucion_respaldo WHERE devolucion_id=? AND id=?',[$id,$this->id($body['validacion_id'] ?? null)]);
        if (!$respaldo) throw new RuntimeException('Validación inexistente.',404);
        if ($accion === 'responder') {
            if ((int)$respaldo['vendedor_usuario_id'] !== $usuario) throw new RuntimeException('Validación asignada a otro vendedor.',403);
            if ($respaldo['estado'] !== 'PENDIENTE') throw new RuntimeException('La validación ya fue respondida.',409);
            $resultado = $this->texto($body,'resultado',20,true);
            if (!in_array($resultado,['CONFIRMACION','DIFERENCIAS'],true)) throw new RuntimeException('Seleccione el resultado de la validación.',422);
            $this->actualizar('devolucion_respaldo',(int)$respaldo['id'],[
                'estado'=>'RECIBIDO','respondido_en'=>$ahora,'respondido_por_usuario_id'=>$usuario,
                'respuesta'=>$this->texto($body,'respuesta',4000,true),'resultado_respuesta'=>$resultado,
            ]);
            return [['facturacion',null]];
        }
        if ($accion==='retirar-validacion') {
            if (!in_array($respaldo['estado'],['PENDIENTE','RECIBIDO'],true)) {
                throw new RuntimeException('Solo puede retirar una solicitud pendiente o recién respondida.',409);
            }
            $this->actualizar('devolucion_respaldo',(int)$respaldo['id'],[
                'estado'=>'CANCELADO','gestionado_por_usuario_id'=>$usuario,'gestionado_en'=>$ahora,
                'observaciones'=>$this->texto($body,'motivo',4000,true),
            ]);
            $this->actualizar('devolucion',$id,['estado_comercial'=>'EN_REVISION']);
            return [['ventas',(int)$respaldo['vendedor_usuario_id']]];
        }
        if ($respaldo['estado'] !== 'RECIBIDO') throw new RuntimeException('La validación aún no puede aceptarse.',409);
        if ($accion==='aclarar') {
            $motivo = $this->texto($body,'motivo',4000,true);
            $this->actualizar('devolucion_respaldo',(int)$respaldo['id'],[
                'estado'=>'CANCELADO','gestionado_por_usuario_id'=>$usuario,'gestionado_en'=>$ahora,'observaciones'=>$motivo,
            ]);
            $this->insertar('devolucion_respaldo',[
                'devolucion_id'=>$id,'codigo_vendedor'=>$respaldo['codigo_vendedor'],'vendedor_usuario_id'=>$respaldo['vendedor_usuario_id'],
                'solicitado_por_usuario_id'=>$usuario,'motivo_solicitud'=>$motivo,'aclaracion_de_id'=>$respaldo['id'],
            ]);
            return [['ventas',(int)$respaldo['vendedor_usuario_id']]];
        }
        $this->actualizar('devolucion_respaldo',(int)$respaldo['id'],[
            'estado'=>'VALIDADO','gestionado_por_usuario_id'=>$usuario,'gestionado_en'=>$ahora,
            'observaciones'=>$this->texto($body,'motivo',4000,$respaldo['resultado_respuesta'] === 'DIFERENCIAS'),
        ]);
        $this->actualizar('devolucion',$id,['estado_comercial'=>'EN_REVISION']);
        return [];
    }

    private function reabrirFlujo(array $actor,array $dev,array $body,?string $motivo): void
    {
        if (!$this->reaperturaPermitida($actor)) throw new RuntimeException('Se requiere permiso individual de reapertura.',403);
        $dimension = $this->texto($body,'dimension',12,true);
        if (!$motivo || !in_array($dimension,['fisica','comercial','ambas'],true)) throw new RuntimeException('Indique la dimensión y justifique la reapertura.',422);
        $cambios = [];
        if ($dimension !== 'comercial' && $dev['estado_fisico'] === 'CERRADO') $cambios['estado_fisico'] = 'RECIBIDO';
        if ($dimension !== 'fisica' && $dev['estado_comercial'] === 'CERRADA') $cambios['estado_comercial'] = 'EN_REVISION';
        if (!$cambios) throw new RuntimeException('La dimensión solicitada está abierta.',409);
        $this->actualizar('devolucion',(int)$dev['id'],$cambios + ['cerrado_en'=>null,'cerrado_por_usuario_id'=>null]);
    }

    private function avisoFlujo(int $id,int $historial,string $accion,string $area,?int $destino,array $dev): void
    {
        $destinos = $destino ? [['id'=>$destino]] : $this->usuariosArea($area,todos:true);
        foreach ($destinos ?: [['id'=>null]] as $u) {
            $this->insertar('devolucion_email_log',[
                'devolucion_id'=>$id,'historial_id'=>$historial,'evento'=>strtoupper($accion),
                'destinatario_usuario_id'=>$u['id'],'asunto'=>'Devoluciones · ' . ucfirst($area),
                'mensaje_resumen'=>'Gestión pendiente en ' . $dev['numero'] . '.',
                'estado'=>'PENDIENTE','exclusion_despacho'=>$this->localSimulado() ? 'PRUEBA' : 'ENVIO_DESACTIVADO',
            ]);
        }
    }
}
