<?php
declare(strict_types=1);

trait DevolucionesFlujo
{
    private const FLUJO_ROLES = ['facturacion', 'bodega', 'laboratorio', 'ventas', 'jefatura', 'gerencia', 'administracion'];

    private function rolesFlujo(array $actor): array
    {
        $roles = array_values(array_filter(self::FLUJO_ROLES, fn($area) => $area === 'jefatura'
            ? VentasPropiasAccess::esJefatura($actor) : $this->area($actor, $area)));
        if (!$roles) throw new RuntimeException('Sin acceso a Devoluciones.', 403);
        return $roles;
    }

    private function autoridadFlujo(array $actor, string $rol): void
    {
        if (!in_array($rol, $this->rolesFlujo($actor), true)) throw new RuntimeException('Acción no autorizada para esta área.', 403);
    }

    private function alcanceFlujo(array $actor): array
    {
        $roles = $this->rolesFlujo($actor);
        if (array_intersect($roles, ['facturacion', 'gerencia', 'jefatura', 'administracion'])) return ['1=1', []];
        $sql = [];
        $args = [];
        if (in_array('bodega', $roles, true)) {
            $sql[] = "d.estado_comercial NOT IN ('ANULADA','RECHAZADA')";
        }
        if (in_array('laboratorio', $roles, true)) {
            $sql[] = "(EXISTS (SELECT 1 FROM devolucion_recepcion_item ri JOIN devolucion_recepcion r ON r.id=ri.recepcion_id
                WHERE r.devolucion_id=d.id AND ri.requiere_control_calidad=1 AND r.estado IN ('PARCIAL','COMPLETA'))
                OR EXISTS (SELECT 1 ".$this->ingresosPncPendientesSqlFlujo("d.id")."))";
        }
        if (in_array('ventas', $roles, true)) {
            $sql[] = "(EXISTS (SELECT 1 FROM usuario_vendedor uv WHERE uv.usuario_id=? AND TRIM(uv.cod_vendedor)=d.codigo_vendedor)
                OR EXISTS (SELECT 1 FROM devolucion_respaldo s WHERE s.devolucion_id=d.id AND s.vendedor_usuario_id=?
                    AND s.estado IN ('PENDIENTE','RECIBIDO')))";
            $args = [$this->usuario($actor), $this->usuario($actor)];
        }
        return [$sql ? '(' . implode(' OR ', $sql) . ')' : '0=1', $args];
    }

    private function comercialVisibleFlujo(array $actor, array $expediente): bool
    {
        return (bool)array_intersect($this->rolesFlujo($actor), ['facturacion', 'gerencia', 'jefatura', 'administracion'])
            || $this->vendedor($actor, $expediente['codigo_vendedor']);
    }

    private function verFlujo(array $actor, int $id): void
    {
        [$where, $args] = $this->alcanceFlujo($actor);
        if (!$this->fila("SELECT d.id FROM devolucion d WHERE d.id=? AND $where", [$id, ...$args])) {
            throw new RuntimeException('Expediente no disponible para esta área.', 403);
        }
    }

    public function contextoFlujo(array $actor): array
    {
        $roles = $this->rolesFlujo($actor);
        return ['roles'=>$roles, 'simulacion'=>$this->localSimulado(), 'puede_reabrir'=>$this->reaperturaPermitida($actor),
            'motivos'=>array_intersect(['facturacion','bodega'],$roles) ? $this->filas('SELECT id,nombre FROM devolucion_motivo WHERE activo=1 ORDER BY orden,id') : []];
    }

    public function detalleFlujo(array $actor, int $id): array
    {
        $this->verFlujo($actor,$id);
        $dev = $this->expediente($id);
        $roles = $this->rolesFlujo($actor);
        $comercial = $this->comercialVisibleFlujo($actor,$dev);
        $operativo = (bool)array_intersect($roles,['facturacion','gerencia','bodega','laboratorio','administracion']);
        $facturacion = in_array('facturacion',$roles,true);
        $calidad = in_array('laboratorio',$roles,true) && !array_intersect($roles,['facturacion','gerencia','bodega','administracion']);
        $cabecera = array_intersect_key($dev,array_flip(['id','numero','fecha','cliente_nombre','estado_fisico','estado_comercial',
            'origen_registro','recepcion_finalizada_en','cerrado_en']));
        if ($comercial || in_array('bodega',$roles,true)) $cabecera += array_intersect_key($dev,array_flip(['folio_origen','tipo_documento_origen']));
        if ($comercial) $cabecera += array_intersect_key($dev,array_flip(['codigo_vendedor','rut_cliente','bodega_origen','fecha_documento_origen','vendedor_nombre']));
        $cabecera['origen_verificado'] = isset($cabecera['folio_origen']) && $dev['nroint_origen'] !== null;
        $cabecera['origen_simulado'] = $cabecera['origen_verificado'] && str_starts_with((string)$dev['tipo_softland'],'SIM-');
        $filtroLab = $calidad ? ' AND ri.requiere_control_calidad=1' : '';
        $partidas = $operativo ? $this->filas("SELECT ri.id,ri.recepcion_id,ri.devolucion_item_id,ri.cantidad,ri.unidad_recibida,ri.condicion_fisica,
            NULLIF(CONCAT_WS(' · ',ri.observaciones,r.observaciones),'') observaciones,
            i.codigo_producto,i.descripcion_producto producto,COALESCE(i.cantidad_documento,i.cantidad_solicitada) cantidad_original,mo.nombre motivo,
            (SELECT SUM(mi.cantidad) FROM devolucion_movimiento m JOIN devolucion_movimiento_item mi ON mi.movimiento_id=m.id
                WHERE mi.devolucion_item_id=i.id AND m.estado='REGISTRADO' AND COALESCE(m.tipo_operacion,m.documento_tipo)='INGRESO'
                AND mi.unidad=ri.unidad_recibida) cantidad_administrativa,
            ri.requiere_control_calidad,r.fecha_recepcion,f.codigo destino,e.id evaluacion_id,e.cantidad_efectiva,e.unidad_efectiva,e.dictamen,e.resultado
            FROM devolucion_recepcion_item ri JOIN devolucion_recepcion r ON r.id=ri.recepcion_id JOIN devolucion_item i ON i.id=ri.devolucion_item_id
            LEFT JOIN devolucion_destino_fisico f ON f.id=ri.destino_inicial_id
            LEFT JOIN devolucion_motivo mo ON mo.id=i.motivo_id
            LEFT JOIN devolucion_calidad_evaluacion e ON e.id=(SELECT MAX(ev.id) FROM devolucion_calidad_evaluacion ev WHERE ev.recepcion_item_id=ri.id)
            WHERE r.devolucion_id=? AND r.estado IN ('PARCIAL','COMPLETA') $filtroLab ORDER BY r.secuencia,ri.secuencia,e.id",[$id]) : [];
        foreach ($partidas as &$partida) {
            $partida['clasificaciones'] = $this->filas("SELECT f.codigo destino,c.cantidad,c.unidad FROM devolucion_clasificacion c
                JOIN devolucion_destino_fisico f ON f.id=c.destino_fisico_id WHERE c.recepcion_item_id=? AND c.estado='VIGENTE'",[$partida['id']]);
            if ($partida['requiere_control_calidad'] && $partida['destino']==='PNC') {
                $tecnico = $this->ingresoTecnicoFlujo($id,$partida + ['destino_inicial_id'=>$this->destinoFlujo('PNC')]);
                if ($tecnico) {
                    $partida['cantidad_administrativa'] = isset($tecnico['cantidad_asignable']) ? $this->decimal($this->cantidadComparableFlujo(
                        (int)$partida['devolucion_item_id'],$tecnico['unidad'],$partida['unidad_recibida'],$tecnico['cantidad_asignable'])) : null;
                }
                $partida['consumo_clasificable'] = isset($tecnico['cantidad_asignable']);
                $partida['consumo_previo'] = $partida['evaluacion_id'] &&
                    isset($this->tareasTecnicasFlujo($id,(int)$partida['id'])['CONSUMO_INTERNO']);
            }
        }
        unset($partida);
        if (in_array('laboratorio',$roles,true)) {
            $anticipadas = $this->filas("SELECT m.id ingreso_pnc_id,CONCAT('pnc-',m.id) id,i.id devolucion_item_id,
                i.codigo_producto,i.descripcion_producto producto,COALESCE(i.cantidad_documento,i.cantidad_solicitada) cantidad_original,
                i.cantidad_solicitada cantidad,mi.cantidad cantidad_administrativa,mi.unidad unidad_recibida,mo.nombre motivo,
                1 requiere_control_calidad,'PNC' destino,NULL evaluacion_id,NULL fecha_recepcion,i.observaciones
                ".$this->ingresosPncPendientesSqlFlujo('?'),[$id]);
            foreach ($anticipadas as $anticipada) $partidas[] = $anticipada+['clasificaciones'=>[],'consumo_clasificable'=>true];
        }
        $movimientos = $operativo && !$calidad ? $this->filas("SELECT m.id,COALESCE(m.tipo_operacion,m.documento_tipo) tipo_operacion,m.documento_folio,
            m.estado_verificacion,m.confirmado_en,m.fecha_documento,
            f.codigo destino,fo.codigo origen,m.estado,i.cantidad,i.unidad,di.descripcion_producto producto,di.id item_id,
            (SELECT GROUP_CONCAT(DISTINCT ri.condicion_fisica) FROM devolucion_recepcion_item ri WHERE ri.devolucion_item_id=di.id) condicion
            FROM devolucion_movimiento m JOIN devolucion_movimiento_item i ON i.movimiento_id=m.id JOIN devolucion_item di ON di.id=i.devolucion_item_id
            LEFT JOIN devolucion_destino_fisico f ON f.id=m.destino_fisico_id
            LEFT JOIN devolucion_destino_fisico fo ON fo.id=m.origen_fisico_id WHERE m.devolucion_id=? ORDER BY m.secuencia",[$id]) : [];
        $saldoComercial = $facturacion ? ", GREATEST(0,COALESCE((
            SELECT imp.cantidad_operacion FROM devolucion_documento_imputacion imp WHERE imp.devolucion_item_id=i.id
            ),i.cantidad_solicitada)-COALESCE((
            SELECT SUM(ri.cantidad) FROM devolucion_resolucion_item ri JOIN devolucion_resolucion r ON r.id=ri.resolucion_id
            WHERE ri.devolucion_item_id=i.id AND r.estado='ACTIVA'),0)) saldo_comercial" : '';
        $items = $this->filas("SELECT i.id,i.codigo_producto,i.descripcion_producto,i.unidad,i.cantidad_solicitada,i.cantidad_recibida,i.cantidad_documento,i.cantidad_no_recibida,
            mo.nombre motivo,f.codigo destino,EXISTS(SELECT 1 FROM devolucion_documento_imputacion imp WHERE imp.devolucion_item_id=i.id) origen_asociado
            $saldoComercial
            FROM devolucion_item i LEFT JOIN devolucion_motivo mo ON mo.id=i.motivo_id LEFT JOIN devolucion_destino_fisico f ON f.id=i.destino_fisico_id
            WHERE i.devolucion_id=? ORDER BY i.secuencia",[$id]);
        if ($calidad) $items = array_values(array_filter($items,fn($i) => in_array($i['id'],array_column($partidas,'devolucion_item_id'))));
        if (!$comercial) foreach ($items as &$item) unset($item['cantidad_documento'],$item['origen_asociado']);
        $gestiona = $facturacion || (bool)array_intersect($roles,['gerencia','administracion']);
        $sqlVal = 'SELECT s.id,s.estado,s.motivo_solicitud,s.respuesta,s.resultado_respuesta,s.aclaracion_de_id,u.nombre vendedor
            FROM devolucion_respaldo s LEFT JOIN usuario u ON u.id=s.vendedor_usuario_id WHERE s.devolucion_id=?';
        $validaciones = $gestiona ? $this->filas($sqlVal,[$id])
            : $this->filas($sqlVal.' AND s.vendedor_usuario_id=?',[$id,$this->usuario($actor)]);
        $tareasTecnicas = $movimientos ? $this->tareasTecnicasFlujo($id) : [];
        foreach ($movimientos as &$m) {
            $diferencia = $this->observacionMovimientoFlujo($id,(int)$m['id']);
            $m['diferencia_pendiente'] = $diferencia!==null;
            $m['diferencia'] = $diferencia;
            $fisica = $this->partidaMovimientoFlujo($id,(int)$m['id']);
            $plan = $m['tipo_operacion']==='INGRESO' ? $this->planIngresoFlujo($id,(int)$m['id']) : null;
            $m['cantidad_fisica']=$fisica['cantidad'] ?? $plan['cantidad'] ?? $m['cantidad'];
            $m['unidad_fisica']=$fisica['unidad_recibida'] ?? $plan['unidad'] ?? $m['unidad'];
            $m['tarea_tecnica'] = in_array((int)$m['id'],$tareasTecnicas,true);
            $m['acredita_laboratorio'] = ($plan['destino'] ?? null)==='PNC';
        }
        unset($m);
        $estadoTareas = $this->fila('SELECT '.$this->tareasSqlFlujo().' FROM devolucion d WHERE d.id=?',[$id])+$dev;
        $cabecera += $this->resumenTareasFlujo($estadoTareas,$roles);
        $cabecera['flujo_aprobacion'] = (bool)$estadoTareas['flujo_aprobacion'] || $cabecera['aprobacion_pendiente'];
        $resoluciones = $comercial ? $this->filas('SELECT r.id,r.secuencia,r.creado_en,t.codigo tipo,r.documento_folio,r.estado_verificacion,r.estado,ri.cantidad,i.unidad
            FROM devolucion_resolucion r JOIN devolucion_resolucion_tipo t ON t.id=r.resolucion_tipo_id
            JOIN devolucion_resolucion_item ri ON ri.resolucion_id=r.id JOIN devolucion_item i ON i.id=ri.devolucion_item_id
            WHERE r.devolucion_id=? ORDER BY r.secuencia',[$id]) : [];
        $historial = $gestiona ? $this->filas('SELECT accion,area,creado_en,usuario_nombre,comentario FROM devolucion_historial WHERE devolucion_id=? ORDER BY id DESC LIMIT 100',[$id])
            : ($operativo ? $this->filas('SELECT accion,area,creado_en,usuario_nombre,comentario FROM devolucion_historial WHERE devolucion_id=? AND area=? ORDER BY id DESC LIMIT 100',
                [$id,$calidad ? 'LABORATORIO' : 'BODEGA']) : []);
        $adjuntos = array_values(array_filter($this->filas('SELECT id,contexto,categoria_acceso,respaldo_id,nombre_original FROM devolucion_adjunto WHERE devolucion_id=?',[$id]),
            fn($a) => $this->adjuntoVisibleFlujo($actor,$id,$a)));
        $vendedores = $facturacion && $dev['codigo_vendedor'] ? $this->usuariosArea('ventas',$dev['codigo_vendedor'],todos:true) : [];
        $cierres = [];
        if ($facturacion) foreach (['fisico'=>'CERRADO','comercial'=>'CERRADA'] as $dimension=>$estado) {
            if ($dev["estado_$dimension"]===$estado) {
                $cierres[$dimension] = ['habilitado'=>false,'cerrado'=>true,'mensaje'=>'Gestión finalizada.'];
                continue;
            }
            try {
                $this->dimensionAbiertaFlujo($dev,"cerrar-$dimension");
                $this->validarCierreFlujo($dev,"cerrar-$dimension");
                $cierres[$dimension] = ['habilitado'=>true,'mensaje'=>'Requisitos completos. Puede finalizar esta gestión.'];
            } catch (RuntimeException $e) {
                if ($e->getCode()!==409) throw $e;
                $cierres[$dimension] = ['habilitado'=>false,'mensaje'=>$e->getMessage()];
            }
        }
        $seguimiento = $this->etapasFlujo($estadoTareas,$cabecera['tareas'],$cabecera['accion_pendiente']);
        return compact('cabecera','items','partidas','movimientos','resoluciones','validaciones','historial','adjuntos','vendedores','cierres','seguimiento');
    }

    private function adjuntoVisibleFlujo(array $actor,int $id,array $adjunto): bool
    {
        $roles = $this->rolesFlujo($actor);
        if (array_intersect($roles,['facturacion','gerencia','administracion'])) return true;
        if (in_array('bodega',$roles,true) && $adjunto['contexto'] === 'RECEPCION') return true;
        if (in_array('laboratorio',$roles,true) && $adjunto['categoria_acceso'] === 'TECNICO') return true;
        return in_array('ventas',$roles,true) && $adjunto['contexto'] === 'RESPALDO' && $adjunto['respaldo_id']
            && (bool)$this->fila('SELECT id FROM devolucion_respaldo WHERE id=? AND devolucion_id=? AND vendedor_usuario_id=?',
                [$adjunto['respaldo_id'],$id,$this->usuario($actor)]);
    }

    public function descargarFlujo(array $actor,int $id,int $adjunto): array
    {
        $this->verFlujo($actor,$id);
        $meta = $this->fila('SELECT contexto,categoria_acceso,respaldo_id FROM devolucion_adjunto WHERE id=? AND devolucion_id=?',[$adjunto,$id]);
        if (!$meta || !$this->adjuntoVisibleFlujo($actor,$id,$meta)) throw new RuntimeException('Adjunto no disponible.',404);
        return $this->archivoAdjunto($id,$adjunto);
    }

    private function localSimulado(): bool
    {
        return DevolucionesAccess::habilitada()
            && in_array(env('DB_NAME'), ['bdtexpro_vps_test_20261205', 'bdtexpro_vps_test_20261205_devs8_20261221'], true);
    }

    public function listaFlujo(array $actor,array $query,?array &$paginacion=null): array
    {
        [$where, $args] = $this->alcanceFlujo($actor);
        $roles = $this->rolesFlujo($actor);
        $estado = $this->texto($query,'estado',14);
        $ambito = $this->texto($query,'ambito',14);
        $buscar = $this->texto($query, 'buscar', 80);
        if ($buscar !== null) {
            $folio = array_intersect($roles,['facturacion','gerencia','jefatura','administracion','bodega']) ? ' OR LOCATE(?,d.folio_origen)>0' : '';
            $where .= " AND (LOCATE(?,d.numero)>0 OR LOCATE(?,d.cliente_nombre)>0 $folio
                OR EXISTS (SELECT 1 FROM devolucion_item i WHERE i.devolucion_id=d.id AND LOCATE(?,i.descripcion_producto)>0))";
            array_push($args, $buscar, $buscar, $buscar);
            if ($folio) $args[] = $buscar;
        }
        $base = "SELECT d.id,d.numero,d.fecha,d.cliente_nombre,d.folio_origen,d.tipo_documento_origen,d.codigo_vendedor,
            d.estado_fisico,d.estado_comercial,d.cerrado_en,d.recepcion_finalizada_en,".$this->tareasSqlFlujo()."
            FROM devolucion d WHERE $where";
        $prioridad = $this->prioridadSqlFlujo($roles);
        $finalizadas = "(t.cerrado_en IS NOT NULL OR t.estado_comercial IN ('ANULADA','RECHAZADA'))";
        $categorias = ['propias'=>$prioridad,'otras'=>"NOT $prioridad AND NOT $finalizadas",
            'en-proceso'=>"NOT $finalizadas",'finalizadas'=>$finalizadas];
        $filtroEstado = $categorias[$estado] ?? '1=1';
        $filtroAmbito = $categorias[$ambito] ?? '1=1';
        $consulta = "SELECT t.* FROM ($base) t WHERE ($filtroEstado) AND ($filtroAmbito) ORDER BY $prioridad DESC,t.id DESC";
        $pagina = $this->texto($query,'pagina',9);
        if ($pagina !== null) {
            if (!ctype_digit($pagina) || (int)$pagina<1) throw new RuntimeException('Página inválida.',422);
            $tamano = 15;
            $conteo = $this->fila("SELECT COUNT(*) todos,COALESCE(SUM($prioridad),0) propias,
                COALESCE(SUM(NOT $prioridad AND NOT $finalizadas),0) otras,
                COALESCE(SUM($finalizadas),0) finalizadas,COALESCE(SUM($filtroAmbito),0) total FROM ($base) t WHERE $filtroEstado",$args);
            $total = (int)$conteo['total'];
            $paginas = max(1,(int)ceil($total/$tamano));
            $pagina = min((int)$pagina,$paginas);
            $inicio = ($pagina-1)*$tamano;
            $consulta .= " LIMIT $tamano OFFSET $inicio";
            $paginacion = ['pagina'=>$pagina,'paginas'=>$paginas,'total'=>$total,'tamano'=>$tamano,
                'propias'=>(int)$conteo['propias'],'otras'=>(int)$conteo['otras'],'todos'=>(int)$conteo['todos'],
                'finalizadas'=>(int)$conteo['finalizadas'],'en_proceso'=>(int)$conteo['todos']-(int)$conteo['finalizadas']];
        } else {
            $consulta .= ' LIMIT 200';
        }
        $rows = $this->filas($consulta,$args);
        foreach ($rows as &$row) {
            if (!$this->comercialVisibleFlujo($actor, $row)) {
                unset($row['codigo_vendedor']);
                if (!in_array('bodega',$roles,true)) unset($row['folio_origen'],$row['tipo_documento_origen']);
            }
            $tareas = $this->resumenTareasFlujo($row,$roles);
            $row = array_intersect_key($row,array_flip(['id','numero','fecha','cliente_nombre','folio_origen','tipo_documento_origen',
                'codigo_vendedor','estado_fisico','estado_comercial','cerrado_en','recepcion_finalizada_en'])) + $tareas;
        }
        return $rows;
    }

    private function prioridadSqlFlujo(array $roles): string
    {
        $expresiones = [
            'bodega'=>"(t.estado_fisico<>'CERRADO' AND NOT t.aprobacion_pendiente
                AND (t.confirmacion OR (NOT t.flujo_aprobacion AND t.recepcion_finalizada_en IS NULL)))",
            'laboratorio'=>"(t.estado_fisico<>'CERRADO' AND t.calidad)",
            'ventas'=>'t.vendedor_pendiente',
            'facturacion'=>"((t.estado_comercial<>'CERRADA' AND (NOT t.vendedor_pendiente OR t.nc_pendiente OR t.saldo_comercial))
                OR t.vendedor_recibido OR (t.estado_fisico<>'CERRADO' AND
                (t.aprobacion_pendiente OR t.diferencia OR t.direccion OR t.inventario_pendiente OR t.guia_pendiente OR t.traslado_pendiente
                    OR (t.recepcion_finalizada_en IS NOT NULL AND NOT t.confirmacion AND NOT t.calidad))))",
        ];
        $activas = array_intersect_key($expresiones,array_flip($roles));
        return $activas ? "(t.estado_comercial NOT IN ('ANULADA','RECHAZADA') AND (".implode(' OR ',$activas).'))' : '(0=1)';
    }

    private function tareasSqlFlujo(): string
    {
        $diferencia = "(SELECT h.accion FROM devolucion_historial h WHERE h.devolucion_id=d.id
            AND h.accion IN ('INFORMAR_DIFERENCIA','RESOLVER_DIFERENCIA')
            AND JSON_UNQUOTE(JSON_EXTRACT(h.detalle_json,'$.movimiento_id'))=CAST(m.id AS CHAR)
            ORDER BY h.id DESC LIMIT 1)";
        $acreditaLaboratorio = "(COALESCE(m.tipo_operacion,m.documento_tipo)='INGRESO' AND d.autorizado_en IS NOT NULL
            AND EXISTS (SELECT 1 FROM devolucion_destino_fisico f WHERE f.id=m.destino_fisico_id AND f.codigo='PNC')
            AND EXISTS (SELECT 1 FROM devolucion_historial h WHERE h.devolucion_id=d.id AND h.accion='APROBAR'))";
        return $this->aprobacionSqlFlujo()." AS aprobacion_pendiente,
            (d.autorizado_en IS NOT NULL) AS aprobada,
            EXISTS (SELECT 1 FROM devolucion_historial h WHERE h.devolucion_id=d.id AND h.accion IN ('INGRESAR','APROBAR')) AS flujo_aprobacion,
            EXISTS (SELECT 1 FROM devolucion_respaldo s WHERE s.devolucion_id=d.id AND s.estado='PENDIENTE') AS vendedor_pendiente,
            EXISTS (SELECT 1 FROM devolucion_respaldo s WHERE s.devolucion_id=d.id AND s.estado='RECIBIDO') AS vendedor_recibido,
            EXISTS (SELECT 1 FROM devolucion_respaldo s WHERE s.devolucion_id=d.id) AS vendedor_solicitado,
            EXISTS (SELECT 1 FROM devolucion_recepcion r WHERE r.devolucion_id=d.id AND r.estado IN ('PARCIAL','COMPLETA')) AS recibida,
            EXISTS (SELECT 1 FROM devolucion_item i WHERE i.devolucion_id=d.id AND NOT EXISTS
                (SELECT 1 FROM devolucion_documento_imputacion di WHERE di.devolucion_item_id=i.id)) AS origen_pendiente,
            EXISTS (SELECT 1 FROM devolucion_resolucion r WHERE r.devolucion_id=d.id AND r.estado='ACTIVA') AS regularizada,
            EXISTS (SELECT 1 FROM devolucion_item i LEFT JOIN devolucion_documento_imputacion di ON di.devolucion_item_id=i.id
                WHERE i.devolucion_id=d.id AND (di.id IS NULL OR di.cantidad_operacion<>(SELECT COALESCE(SUM(ri.cantidad),0)
                    FROM devolucion_resolucion_item ri JOIN devolucion_resolucion r ON r.id=ri.resolucion_id
                    WHERE ri.devolucion_item_id=i.id AND r.estado='ACTIVA'))) AS saldo_comercial,
            EXISTS (SELECT 1 FROM devolucion_resolucion r WHERE r.devolucion_id=d.id AND r.estado='ACTIVA'
                AND r.estado_verificacion IN ('PENDIENTE','OBSERVADO')) AS nc_pendiente,
            EXISTS (SELECT 1 FROM devolucion_recepcion_item ri JOIN devolucion_recepcion r ON r.id=ri.recepcion_id
                WHERE r.devolucion_id=d.id AND r.estado IN ('PARCIAL','COMPLETA') AND ri.requiere_control_calidad=1) AS calidad_aplica,
            EXISTS (SELECT 1 FROM devolucion_clasificacion c JOIN devolucion_recepcion_item ri ON ri.id=c.recepcion_item_id
                JOIN devolucion_recepcion r ON r.id=ri.recepcion_id JOIN devolucion_destino_fisico f ON f.id=c.destino_fisico_id
                WHERE r.devolucion_id=d.id AND c.estado='VIGENTE' AND f.codigo IN ('BOD101','BOD102')) AS traslado_aplica,
            EXISTS (SELECT 1 FROM devolucion_clasificacion c JOIN devolucion_recepcion_item ri ON ri.id=c.recepcion_item_id
                JOIN devolucion_recepcion r ON r.id=ri.recepcion_id JOIN devolucion_destino_fisico f ON f.id=c.destino_fisico_id
                WHERE r.devolucion_id=d.id AND c.estado='VIGENTE' AND f.codigo IN ('BOD101','BOD102')
                  AND NOT EXISTS (SELECT 1 FROM devolucion_movimiento m JOIN devolucion_movimiento_item mi ON mi.movimiento_id=m.id
                    WHERE m.devolucion_id=d.id AND m.estado='REGISTRADO' AND m.tipo_operacion='TRASLADO'
                    AND m.destino_fisico_id=c.destino_fisico_id AND mi.devolucion_item_id=ri.devolucion_item_id
                    AND m.estado_verificacion IN ('VERIFICADO','SIMULADO'))) AS traslado_pendiente,
            EXISTS (SELECT 1 FROM devolucion_movimiento m WHERE m.devolucion_id=d.id AND m.estado='REGISTRADO'
                AND COALESCE(m.tipo_operacion,m.documento_tipo) IN ('TRASLADO','CONSUMO_INTERNO')) AS adicional,
            EXISTS (SELECT 1 FROM devolucion_movimiento m WHERE m.devolucion_id=d.id AND m.estado='REGISTRADO'
                AND COALESCE(m.tipo_operacion,m.documento_tipo) IN ('TRASLADO','CONSUMO_INTERNO') AND m.estado_verificacion IN ('PENDIENTE','OBSERVADO')) AS adicional_pendiente,
            EXISTS (SELECT 1 FROM devolucion_movimiento m WHERE m.devolucion_id=d.id AND m.estado='REGISTRADO'
                AND COALESCE(m.tipo_operacion,m.documento_tipo) IN ('INGRESO','TRASLADO','CONSUMO_INTERNO')
                AND m.estado_verificacion IN ('PENDIENTE','OBSERVADO')) AS inventario_pendiente,
            EXISTS (SELECT 1 FROM devolucion_movimiento m WHERE m.devolucion_id=d.id AND m.estado='REGISTRADO'
                AND COALESCE(m.tipo_operacion,m.documento_tipo) IN ('INGRESO','TRASLADO')) AS confirma_aplica,
            EXISTS (SELECT 1 FROM devolucion_recepcion_item ri JOIN devolucion_recepcion r ON r.id=ri.recepcion_id
                WHERE r.devolucion_id=d.id AND r.estado IN ('PARCIAL','COMPLETA') AND ri.destino_inicial_id IS NOT NULL
                AND NOT EXISTS (SELECT 1 FROM devolucion_movimiento m JOIN devolucion_movimiento_item mi ON mi.movimiento_id=m.id
                    WHERE m.devolucion_id=d.id AND m.estado='REGISTRADO' AND m.destino_fisico_id=ri.destino_inicial_id
                    AND mi.devolucion_item_id=ri.devolucion_item_id AND (m.tipo_operacion='INGRESO'
                        OR (m.tipo_operacion='TRASLADO' AND m.confirmado_en IS NOT NULL
                            AND EXISTS (SELECT 1 FROM devolucion_destino_fisico p WHERE p.id=m.destino_fisico_id AND p.codigo='PNC')))
                    AND m.estado_verificacion IN ('VERIFICADO','SIMULADO'))) AS guia_pendiente,
            (EXISTS (SELECT 1 FROM devolucion_recepcion_item ri JOIN devolucion_recepcion r ON r.id=ri.recepcion_id
                WHERE r.devolucion_id=d.id AND r.estado IN ('PARCIAL','COMPLETA') AND ri.requiere_control_calidad=1 AND NOT EXISTS
                    (SELECT 1 FROM devolucion_calidad_evaluacion e WHERE e.recepcion_item_id=ri.id))
                OR EXISTS (SELECT 1 ".$this->ingresosPncPendientesSqlFlujo('d.id').")) AS calidad,
            EXISTS (SELECT 1 FROM devolucion_recepcion_item ri JOIN devolucion_recepcion r ON r.id=ri.recepcion_id
                WHERE r.devolucion_id=d.id AND r.estado IN ('PARCIAL','COMPLETA') AND ri.destino_inicial_id IS NULL) AS direccion,
            EXISTS (SELECT 1 FROM devolucion_movimiento m WHERE m.devolucion_id=d.id AND m.estado='REGISTRADO'
                AND COALESCE(m.tipo_operacion,m.documento_tipo) IN ('INGRESO','TRASLADO') AND m.confirmado_en IS NULL
                AND NOT $acreditaLaboratorio AND COALESCE($diferencia,'')<>'INFORMAR_DIFERENCIA') AS confirmacion,
            EXISTS (SELECT 1 FROM devolucion_movimiento m JOIN devolucion_destino_fisico f ON f.id=m.destino_fisico_id
                WHERE m.devolucion_id=d.id AND m.estado='REGISTRADO' AND f.codigo='BOD102'
                AND COALESCE(m.tipo_operacion,m.documento_tipo)='INGRESO' AND m.confirmado_en IS NULL
                AND COALESCE($diferencia,'')<>'INFORMAR_DIFERENCIA') AS confirmacion_102,
            EXISTS (SELECT 1 FROM devolucion_movimiento m WHERE m.devolucion_id=d.id AND m.estado='REGISTRADO'
                AND $diferencia='INFORMAR_DIFERENCIA') AS diferencia";
    }

    private function ingresosPncPendientesSqlFlujo(string $expediente): string
    {
        return "FROM devolucion_movimiento m JOIN devolucion_movimiento_item mi ON mi.movimiento_id=m.id
            JOIN devolucion_item i ON i.id=mi.devolucion_item_id
            JOIN devolucion_destino_fisico f ON f.id=m.destino_fisico_id
            LEFT JOIN devolucion_motivo mo ON mo.id=i.motivo_id
            WHERE m.devolucion_id=$expediente AND m.estado='REGISTRADO' AND m.confirmado_en IS NULL
            AND f.codigo='PNC' AND COALESCE(m.tipo_operacion,m.documento_tipo)='INGRESO'
            AND COALESCE(i.cantidad_recibida,0)=0
            AND EXISTS (SELECT 1 FROM devolucion_historial h WHERE h.devolucion_id=m.devolucion_id AND h.accion='APROBAR')";
    }

    private function aprobacionSqlFlujo(): string
    {
        return "(d.autorizado_en IS NULL AND d.estado_fisico<>'CERRADO' AND d.estado_comercial NOT IN ('ANULADA','RECHAZADA')
            AND EXISTS(SELECT 1 FROM devolucion_historial h WHERE h.devolucion_id=d.id AND h.accion IN ('CREAR','INGRESAR'))
            AND NOT EXISTS(SELECT 1 FROM devolucion_movimiento m WHERE m.devolucion_id=d.id AND m.estado='REGISTRADO')
            AND NOT EXISTS(SELECT 1 FROM devolucion_recepcion_item ri JOIN devolucion_recepcion r ON r.id=ri.recepcion_id
                WHERE r.devolucion_id=d.id AND r.estado IN ('PARCIAL','COMPLETA') AND ri.destino_inicial_id IS NOT NULL))";
    }

    private function resumenTareasFlujo(array $dev,array $roles): array
    {
        $tareas = [];
        $agregar = static function (string $rol,string $area,string $accion,string $etapa='Destino') use (&$tareas): void {
            $tareas[] = compact('rol','area','accion','etapa');
        };
        if (!in_array($dev['estado_comercial'],['ANULADA','RECHAZADA'],true)) {
            if ($dev['estado_fisico']!=='CERRADO') {
                if ($dev['aprobacion_pendiente']) {
                    $agregar('facturacion','Facturación','Aprobar y derivar devolución','Aprobación');
                } else {
                if ($dev['diferencia']) $agregar('facturacion','Facturación','Resolver diferencia física');
                if ($dev['confirmacion']) $agregar('bodega','Bodega',$dev['confirmacion_102']?'Confirmar ingreso a Bodega 102':'Confirmar destino físico');
                if (!$dev['recepcion_finalizada_en'] && !$dev['flujo_aprobacion']) $agregar('bodega','Bodega','Registrar o finalizar la recepción');
                if ($dev['calidad']) $agregar('laboratorio','Laboratorio','Evaluar producto devuelto');
                if ($dev['direccion']) $agregar('facturacion','Facturación','Direccionar partidas recibidas');
                if ($dev['inventario_pendiente']) $agregar('facturacion','Facturación','Verificar documentos de inventario');
                elseif ($dev['guia_pendiente']) $agregar('facturacion','Facturación','Asociar Guía de Entrada');
                elseif ($dev['traslado_pendiente']) $agregar('facturacion','Facturación','Conciliar traslados por destino');
                if (!$tareas) $agregar('facturacion','Facturación','Finalizar gestión física','Cierre');
                }
            }
            if ($dev['vendedor_pendiente']) $agregar('ventas','Ventas','Responder solicitud de validación','Cierre');
            if ($dev['vendedor_recibido']) $agregar('facturacion','Facturación','Revisar respuesta del vendedor','Cierre');
            if ($dev['estado_comercial']!=='CERRADA' && !$dev['vendedor_recibido']) {
                if (!$dev['vendedor_pendiente'] || $dev['nc_pendiente'] || $dev['saldo_comercial']) {
                    $agregar('facturacion','Facturación',$dev['nc_pendiente']?'Verificar notas de crédito':'Regularizar y finalizar gestión comercial','Cierre');
                }
            }
        }
        $propias = array_values(array_filter($tareas,fn($t)=>in_array($t['rol'],$roles,true)));
        $etapas = $this->etapasFlujo($dev,$tareas);
        $actual = array_values(array_filter($etapas,static fn($e)=>$e['estado']==='activo'))[0]['nombre'] ?? 'Cierre';
        return ['areas_pendientes'=>array_values(array_unique(array_column($tareas,'area'))),
            'tareas'=>$tareas,'tarea_propia'=>(bool)$propias,'accion_pendiente'=>$propias[0] ?? $tareas[0] ?? null,
            'aprobacion_pendiente'=>(bool)$dev['aprobacion_pendiente'],'etapa_actual'=>$actual];
    }

    private function etapasFlujo(array $s,array $tareas,?array $propia=null): array
    {
        $e = static fn(string $nombre,string $estado,string $area=''): array=>compact('nombre','estado','area');
        $final = $s['estado_fisico']==='CERRADO' && $s['estado_comercial']==='CERRADA';
        $aprobacion = $s['aprobacion_pendiente'];
        $destino = !$final && !$aprobacion && $s['estado_fisico']!=='CERRADO' &&
            (!$s['recepcion_finalizada_en'] || $s['confirmacion'] || $s['calidad'] || $s['diferencia'] || $s['direccion']
                || $s['traslado_pendiente'] || $s['guia_pendiente'] || $s['inventario_pendiente']);
        $inactivo = in_array($s['estado_comercial'],['ANULADA','RECHAZADA'],true);
        $responsable = static function (string $etapa) use ($tareas,$propia): string {
            if (($propia['etapa'] ?? null)===$etapa) return $propia['area'];
            foreach ($tareas as $tarea) if ($tarea['etapa']===$etapa) return $tarea['area'];
            return 'Facturación';
        };
        return [
            $e('Ingreso','completo'),
            $e('Aprobación',$aprobacion?'activo':($inactivo&&!$s['aprobada']?'espera':'completo'),'Facturación'),
            $e('Destino',$aprobacion||$inactivo?'espera':($destino?'activo':'completo'),$responsable('Destino')),
            $e('Cierre',$final?'completo':($aprobacion||$destino||$inactivo?'espera':'activo'),$responsable('Cierre')),
        ];
    }

    private function reaperturaPermitida(array $actor): bool
    {
        return $this->area($actor, 'facturacion') && (bool)$this->fila(
            "SELECT id FROM usuario_permiso WHERE usuario_id=? AND permiso='devoluciones_reabrir'", [$this->usuario($actor)]);
    }

    public function permisoFlujo(array $actor, array $body): array
    {
        $this->autoridadFlujo($actor, 'administracion');
        $destinatario = $this->id($body['usuario_id'] ?? null);
        $motivo = $this->texto($body, 'motivo', 4000, true);
        $activo = $body['activo'] ?? null;
        if (!is_bool($activo)) throw new RuntimeException('Indique si concede o revoca el permiso.', 422);
        return $this->transaccion(function () use ($actor, $destinatario, $motivo, $activo): array {
            $u = $this->fila('SELECT id,area,is_active FROM usuario WHERE id=? FOR UPDATE', [$destinatario]);
            if (!$u || ($activo && (!$u['is_active'] || (!$this->area($u, 'facturacion') && !$this->fila(
                "SELECT p.id FROM usuario_perfil up JOIN perfil p ON p.id=up.perfil_id WHERE up.usuario_id=?
                    AND up.activo=1 AND p.activo=1 AND p.codigo='facturacion'", [$destinatario]))))) {
                throw new RuntimeException('Seleccione un usuario activo de Facturación.', 422);
            }
            $evento = $activo ? 'PERMISO_REAPERTURA_CONCEDIDO' : 'PERMISO_REAPERTURA_REVOCADO';
            if ($activo) {
                $this->db->execute("INSERT INTO usuario_permiso (permiso,usuario_id) VALUES ('devoluciones_reabrir',?)
                    ON DUPLICATE KEY UPDATE permiso='devoluciones_reabrir'", [$destinatario]);
            } else {
                $this->db->execute("DELETE FROM usuario_permiso WHERE permiso='devoluciones_reabrir' AND usuario_id=?", [$destinatario]);
            }
            error_log(json_encode(['devoluciones'=>$evento,'actor_id'=>$this->usuario($actor),'usuario_id'=>$destinatario,'motivo'=>$motivo], JSON_UNESCAPED_UNICODE));
            return ['activo'=>$activo];
        });
    }

    public function usuariosReaperturaFlujo(array $actor): array
    {
        $this->autoridadFlujo($actor,'administracion');
        return $this->filas("SELECT u.id,u.nombre,EXISTS(SELECT 1 FROM usuario_permiso up
            WHERE up.usuario_id=u.id AND up.permiso='devoluciones_reabrir') permiso FROM usuario u
            WHERE (u.is_active=1 AND (LOWER(u.area) IN ('facturacion','facturación') OR EXISTS(
                SELECT 1 FROM usuario_perfil up JOIN perfil p ON p.id=up.perfil_id WHERE up.usuario_id=u.id
                    AND up.activo=1 AND p.activo=1 AND p.codigo='facturacion')))
            OR EXISTS(SELECT 1 FROM usuario_permiso up WHERE up.usuario_id=u.id AND up.permiso='devoluciones_reabrir')
            ORDER BY u.nombre,u.id");
    }
}
