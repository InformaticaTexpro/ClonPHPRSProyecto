<?php
declare(strict_types=1);

trait DevolucionesEstadisticas
{
    private const SIN_MOTIVO_ESTADISTICAS = 'Sin antecedentes de motivo';

    public function estadisticasFlujo(array $actor, array $query, bool $exportar = false): array
    {
        if (!DevolucionesAccess::habilitada()) {
            throw new RuntimeException('Sin permiso para acceder a Devoluciones.',403);
        }
        $this->autoridadFlujo($actor,'facturacion');
        [$alcance,$args] = $this->alcanceFlujo($actor);
        $desde = $this->fecha($query,'desde');
        $hasta = $this->fecha($query,'hasta');
        if ($desde===null || $hasta===null || $desde<'1000-01-01' || $desde>$hasta) {
            throw new RuntimeException('Ingrese un período válido con la fecha inicial anterior o igual a la final.',422);
        }

        $db = $this->db->mysql();
        $db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
        return $this->transaccion(function () use ($alcance,$args,$desde,$hasta,$query,$exportar): array {
            $parametros = [$desde,$hasta,...$args];
            $scope = "WITH expedientes AS (
                SELECT d.* FROM devolucion d
                WHERE d.fecha BETWEEN ? AND ? AND d.estado_comercial<>'ANULADA' AND ($alcance)
            )";
            $partidas = "$scope, evaluaciones_vigentes AS (
                SELECT ri.id partida, MAX(e.id) evaluacion_id
                FROM expedientes d JOIN devolucion_recepcion r ON r.devolucion_id=d.id AND r.estado IN ('PARCIAL','COMPLETA')
                JOIN devolucion_recepcion_item ri ON ri.recepcion_id=r.id
                LEFT JOIN devolucion_calidad_evaluacion e ON e.recepcion_item_id=ri.id
                GROUP BY ri.id
            ), partidas AS (
                SELECT ri.*, e.evaluacion_id FROM evaluaciones_vigentes e JOIN devolucion_recepcion_item ri ON ri.id=e.partida
            )";
            $datos = $this->filas("$scope SELECT d.id expediente,d.numero,d.fecha,d.rut_cliente,d.cliente_nombre,
                d.tipo_documento_origen,d.folio_origen,d.estado_fisico,d.estado_comercial,d.cerrado_en,d.nroint_origen,
                (COALESCE(d.tipo_softland,'') LIKE 'SIM-%' OR EXISTS (
                    SELECT 1 FROM devolucion_resolucion r WHERE r.devolucion_id=d.id AND r.estado='ACTIVA' AND r.estado_verificacion='SIMULADO'
                )) simulado,
                i.id item,i.codigo_producto codigo,i.descripcion_producto producto,i.unidad,i.cantidad_solicitada,i.requiere_calidad,
                mo.id motivo_id,mo.codigo motivo_codigo,mo.nombre motivo,fd.codigo destino_item,fd.nombre nombre_destino,
                d.autorizado_en,
                EXISTS (SELECT 1 FROM devolucion_resolucion_item ri JOIN devolucion_resolucion r ON r.id=ri.resolucion_id
                    WHERE ri.devolucion_item_id=i.id AND r.estado='ACTIVA' AND r.estado_verificacion IN ('PENDIENTE','OBSERVADO')) nc_pendiente
                FROM expedientes d LEFT JOIN devolucion_item i ON i.devolucion_id=d.id
                LEFT JOIN devolucion_motivo mo ON mo.id=i.motivo_id
                LEFT JOIN devolucion_destino_fisico fd ON fd.id=i.destino_fisico_id ORDER BY d.fecha,d.id,i.secuencia",$parametros);
            $recepciones = $this->filas("$partidas SELECT p.devolucion_item_id item, f.codigo destino, f.nombre nombre,
                p.requiere_control_calidad calidad, p.unidad_recibida unidad, SUM(p.cantidad) cantidad,
                (e.id IS NOT NULL) evaluada, e.unidad_efectiva, SUM(e.cantidad_efectiva) efectiva, e.resultado,
                MAX(p.requiere_control_calidad=1 AND (e.cantidad_efectiva IS NULL OR (e.cantidad_efectiva>0 AND NOT EXISTS (
                    SELECT 1 FROM devolucion_clasificacion c WHERE c.recepcion_item_id=p.id AND c.evaluacion_id=p.evaluacion_id
                    AND c.estado='VIGENTE' AND c.cantidad>0)))) falta_clasificacion
                FROM partidas p LEFT JOIN devolucion_destino_fisico f ON f.id=p.destino_inicial_id
                LEFT JOIN devolucion_calidad_evaluacion e ON e.id=p.evaluacion_id
                GROUP BY item,destino,nombre,calidad,unidad,evaluada,e.unidad_efectiva,e.resultado",$parametros);
            $clasificaciones = $this->filas("$partidas SELECT p.devolucion_item_id item, f.codigo destino,f.nombre nombre,
                c.unidad,SUM(c.cantidad) cantidad
                FROM partidas p JOIN devolucion_clasificacion c ON c.recepcion_item_id=p.id AND c.evaluacion_id=p.evaluacion_id
                JOIN devolucion_destino_fisico f ON f.id=c.destino_fisico_id
                WHERE c.estado='VIGENTE' AND c.cantidad>0 GROUP BY item,destino,nombre,c.unidad",$parametros);
            $movimientos = $this->filas("$scope SELECT d.id expediente,mi.devolucion_item_id item,
                COALESCE(m.tipo_operacion,m.documento_tipo) operacion,f.codigo destino,f.nombre nombre,
                mi.unidad,SUM(mi.cantidad) cantidad,(m.confirmado_en IS NOT NULL) confirmado,m.estado_verificacion verificacion
                FROM expedientes d JOIN devolucion_movimiento m ON m.devolucion_id=d.id AND m.estado='REGISTRADO'
                LEFT JOIN devolucion_movimiento_item mi ON mi.movimiento_id=m.id
                LEFT JOIN devolucion_destino_fisico f ON f.id=m.destino_fisico_id
                GROUP BY expediente,item,operacion,destino,nombre,mi.unidad,confirmado,verificacion",$parametros);

            $catalogoMotivos = $this->filas('SELECT codigo,nombre FROM devolucion_motivo ORDER BY orden,id');
            [$resumen,$detalle] = $this->consolidarEstadisticasFlujo($datos,$recepciones,$clasificaciones,$movimientos,$catalogoMotivos,$exportar);
            $periodo = compact('desde','hasta');
            $revision = hash('sha256',json_encode([$periodo,$resumen],JSON_THROW_ON_ERROR));
            if (!$exportar) return compact('periodo','resumen','revision');
            if ($this->texto($query,'revision',64,true)!==$revision) {
                throw new RuntimeException('Los resultados cambiaron. Consulte el período antes de volver a exportar.',409);
            }
            return compact('periodo','resumen','revision','detalle')+['generado_en'=>date('Y-m-d H:i:s')];
        });
    }

    private function filasPorItemEstadisticas(array $filas): array
    {
        $items = [];
        foreach ($filas as $fila) if ($fila['item']!==null) $items[$fila['item']][] = $fila;
        return $items;
    }

    private function consolidarEstadisticasFlujo(array $datos,array $recepciones,array $clasificaciones,array $movimientos,array $catalogoMotivos,bool $exportar): array
    {
        $recepciones = $this->filasPorItemEstadisticas($recepciones);
        $clasificaciones = $this->filasPorItemEstadisticas($clasificaciones);
        $porItem = $this->filasPorItemEstadisticas($movimientos);
        $simulados = [];
        $total = $indicadores = $motivos = $conMotivo = $destinos = $productos = $productosPorMotivo = $detalle = [];
        foreach ($catalogoMotivos as $motivo) {
            $motivos[$motivo['codigo']] = $motivo+['expedientes'=>[]];
        }
        $hayItemsSinMotivo = false;
        foreach ($movimientos as $m) {
            if ($m['verificacion']==='SIMULADO') $simulados[$m['expediente']] = true;
            if ($m['operacion']==='INGRESO' && $m['destino']==='PNC') $indicadores['ingreso_pnc'][$m['expediente']] = true;
        }
        foreach ($datos as $fila) if ($fila['simulado']) $simulados[$fila['expediente']] = true;
        foreach ($datos as $fila) {
            $id = $fila['expediente'];
            $total[$id] = true;
            if ($fila['item']===null) continue;
            $item = $fila['item'];
            $recepcion = $recepciones[$item] ?? [];
            $clasificacion = $clasificaciones[$item] ?? [];
            $movs = $porItem[$item] ?? [];
            $ingresos = array_filter($movs,fn($m)=>$m['operacion']==='INGRESO');
            $pnc = in_array('PNC',array_column($ingresos,'destino'),true);
            $definitivo = in_array('PNC',array_column($clasificacion,'destino'),true);
            $malEstado = $fila['motivo_codigo']==='DEV06';
            $autorizados = $this->destinosEstadisticasFlujo($fila,$recepcion,$clasificacion);
            foreach (['mal_estado'=>$malEstado,'pnc_definitivo'=>$definitivo] as $k=>$aplica) {
                if ($aplica) $indicadores[$k][$id] = true;
            }
            $codigoMotivo = $fila['motivo_codigo'] ?? '';
            if ($codigoMotivo!=='') {
                $conMotivo[$id] = true;
                $motivos[$codigoMotivo]['expedientes'][$id] = true;
            } else {
                $hayItemsSinMotivo = true;
            }
            foreach ($autorizados as $codigo=>$nombre) {
                $destinos[$codigo]['nombre'] = $nombre;
                $destinos[$codigo]['expedientes'][$id] = true;
            }
            $codigo = trim((string)$fila['codigo']);
            $clave = $codigo!=='' ? 'codigo:'.mb_strtoupper($codigo) : 'producto:'.mb_strtoupper(trim((string)$fila['producto']));
            $datosProducto = ['codigo'=>$codigo,'producto'=>$fila['producto']];
            $indicadoresProducto = ['ingreso_pnc'=>$pnc,'pnc_definitivo'=>$definitivo];
            if ($codigo!=='') {
                $productos[$clave] ??= $datosProducto;
                $this->acumularProductoEstadisticas($productos[$clave],$id,['mal_estado'=>$malEstado]+$indicadoresProducto);
            }
            $productosPorMotivo[$codigoMotivo][$clave] ??= $datosProducto+[
                'motivo_codigo'=>$codigoMotivo,'motivo'=>$fila['motivo'] ?? self::SIN_MOTIVO_ESTADISTICAS,
            ];
            $this->acumularProductoEstadisticas($productosPorMotivo[$codigoMotivo][$clave],$id,$indicadoresProducto);
            if ($exportar) {
                $detalle[] = $this->filaEstadisticasFlujo($fila,$recepcion,$clasificacion,$movs,$ingresos,$autorizados,isset($simulados[$id]));
            }
        }
        $cantidad = count($total);
        $sinMotivo = array_diff_key($total,$conMotivo);
        if ($sinMotivo) {
            $motivos[''] = ['codigo'=>'','nombre'=>self::SIN_MOTIVO_ESTADISTICAS,'expedientes'=>$sinMotivo];
        }
        if ($hayItemsSinMotivo || $sinMotivo) {
            $catalogoMotivos[] = ['codigo'=>'','nombre'=>self::SIN_MOTIVO_ESTADISTICAS];
        }
        $distribucion = static function (array $grupos) use ($cantidad): array {
            $resultados = [];
            foreach ($grupos as $grupo) {
                $n = count($grupo['expedientes']);
                $resultados[] = array_intersect_key($grupo,['codigo'=>true,'nombre'=>true])+
                    ['total'=>$n,'porcentaje'=>$cantidad ? $n*100/$cantidad : 0];
            }
            usort($resultados,fn($a,$b)=>$b['total']<=>$a['total'] ?: strcmp($a['nombre'],$b['nombre']));
            return $resultados;
        };
        $porMotivo = [];
        foreach ($productosPorMotivo as $grupo) array_push($porMotivo,...array_values($grupo));
        return [[
            'total'=>$cantidad,
            'mal_estado'=>count($indicadores['mal_estado'] ?? []),
            'ingreso_pnc'=>count($indicadores['ingreso_pnc'] ?? []),
            'pnc_definitivo'=>count($indicadores['pnc_definitivo'] ?? []),
            'contiene_simulados'=>(bool)$simulados,
            'motivos'=>$distribucion($motivos),'catalogo_motivos'=>$catalogoMotivos,
            'destinos'=>$distribucion($destinos),
            'productos'=>$this->resumirProductosEstadisticas($productos,['mal_estado','ingreso_pnc','pnc_definitivo']),
            'productos_por_motivo'=>$this->resumirProductosEstadisticas($porMotivo,['ingreso_pnc','pnc_definitivo']),
        ],$detalle];
    }

    private function acumularProductoEstadisticas(array &$producto,int|string $id,array $indicadores): void
    {
        $producto['total'][$id] = true;
        foreach ($indicadores as $clave=>$aplica) {
            if ($aplica) $producto[$clave][$id] = true;
        }
    }

    private function resumirProductosEstadisticas(array $productos,array $indicadores): array
    {
        $resultado = array_map(static function (array $p) use ($indicadores): array {
            foreach (['total',...$indicadores] as $clave) $p[$clave] = count($p[$clave] ?? []);
            return $p;
        },array_values($productos));
        usort($resultado,fn($a,$b)=>$b['total']<=>$a['total'] ?: strcmp($a['codigo'],$b['codigo']) ?:
            strcmp($a['producto'] ?? '',$b['producto'] ?? '') ?: strcmp($a['motivo_codigo'] ?? '',$b['motivo_codigo'] ?? ''));
        return $resultado;
    }

    private function destinosEstadisticasFlujo(array $fila,array $recepcion,array $clasificacion): array
    {
        $destinos = [];
        foreach ($clasificacion as $c) $destinos[$c['destino']] = $c['destino']==='PNC' ? 'PNC definitivo' : $c['nombre'];
        foreach ($recepcion as $r) {
            if ($r['destino'] && !$r['calidad'] && $r['destino']!=='PNC') $destinos[$r['destino']] = $r['nombre'];
            elseif (!$r['evaluada'] || $r['falta_clasificacion']) $destinos['PENDIENTE'] = 'Pendiente de clasificación o destino';
        }
        if (!$recepcion && !$clasificacion) {
            if ($fila['destino_item'] && $fila['destino_item']!=='PNC' && !$fila['requiere_calidad']) {
                $destinos[$fila['destino_item']] = $fila['nombre_destino'];
            } else {
                $destinos['PENDIENTE'] = 'Pendiente de clasificación o destino';
            }
        }
        return $destinos;
    }

    private function cantidadEstadisticasFlujo(array $partidas,string $campo,string $unidad,?string $base,string $sinDato): mixed
    {
        $cantidades = [];
        foreach ($partidas as $p) {
            if ($p[$campo]===null) continue;
            $u = mb_strtoupper(trim((string)$p[$unidad]));
            $cantidades[$u] = ($cantidades[$u] ?? 0)+$this->unidades($p[$campo],true);
        }
        if (!$cantidades) return $sinDato;
        $unidadBase = mb_strtoupper(trim((string)$base));
        if (count($cantidades)===1 && array_key_exists($unidadBase,$cantidades)) {
            return array_values($cantidades)[0]/10000;
        }
        $textos = [];
        foreach ($cantidades as $u=>$cantidad) {
            $textos[] = str_replace('.',',',rtrim(rtrim($this->decimal($cantidad),'0'),'.')).' '.($u ?: '(unidad sin antecedentes)');
        }
        return implode(' · ',$textos);
    }

    private function filaEstadisticasFlujo(array $fila,array $recepcion,array $clasificacion,array $movs,array $ingresos,array $destinos,bool $simulado): array
    {
        $unidad = $fila['unidad'];
        $evaluadas = array_filter($recepcion,fn($r)=>$r['evaluada']);
        $pendiente = isset($destinos['PENDIENTE']);
        $cantidadDestino = function (string $codigo) use ($fila,$recepcion,$clasificacion,$evaluadas,$unidad,$pendiente,$destinos) {
            $partidas = array_values(array_filter($clasificacion,fn($c)=>$c['destino']===$codigo));
            foreach ($recepcion as $r) if ($r['destino']===$codigo && !$r['calidad'] && $codigo!=='PNC') $partidas[] = $r;
            if (!$partidas && !$recepcion && isset($destinos[$codigo]) && $fila['autorizado_en']) {
                $partidas[] = ['cantidad'=>$fila['cantidad_solicitada'],'unidad'=>$unidad];
            }
            if (!$partidas && $evaluadas && !$pendiente) return 0;
            return $this->cantidadEstadisticasFlujo($partidas,'cantidad','unidad',$unidad,$pendiente?'Pendiente':'No aplica');
        };
        $confirmables = array_filter($movs,fn($m)=>in_array($m['operacion'],['INGRESO','TRASLADO'],true));
        $confirmados = array_column(array_filter($confirmables,fn($m)=>$m['confirmado']),'destino');
        $exigibles = array_diff(array_keys($destinos),['PENDIENTE','PNC']);
        $confirmacion = !$confirmables ? ($destinos?'Sin confirmación registrada':'No aplica') :
            ($pendiente || count($confirmados)!==count($confirmables) || array_diff($exigibles,$confirmados) ? 'Pendiente' : 'Confirmada');
        $verificados = array_column($movs,'verificacion');
        $verificacion = ($fila['nc_pendiente'] || array_intersect($verificados,['PENDIENTE','OBSERVADO']) || !$fila['nroint_origen']) ?
            'Pendiente' : ($verificados?'Verificada':'Origen verificado');
        if ($simulado) $verificacion = $verificacion==='Pendiente'?'Pendiente · Incluye simulación':'Incluye simulación';
        $consumos = array_filter($movs,fn($m)=>$m['operacion']==='CONSUMO_INTERNO');
        $resultados = array_unique(array_column($evaluadas,'resultado'));
        $estado = $fila['cerrado_en'] ? 'Finalizada' : ($fila['estado_comercial']==='RECHAZADA'?'Rechazada':'En proceso');
        return [
            $fila['numero'],$fila['fecha'],$fila['rut_cliente'] ?? '',$fila['cliente_nombre'] ?? '',$fila['codigo'] ?? '',$fila['producto'] ?? '',
            ['FACTURA'=>'Factura','GUIA'=>'Guía de Despacho'][$fila['tipo_documento_origen']] ?? '',$fila['folio_origen'] ?? '',
            $fila['motivo'] ?? self::SIN_MOTIVO_ESTADISTICAS,
            $this->cantidadEstadisticasFlujo($recepcion,'cantidad','unidad',$unidad,'Sin recepción registrada'),$unidad ?? '',
            implode(' · ',array_unique(array_filter(array_column($ingresos,'nombre')))) ?: 'Sin ingreso administrativo',
            $this->cantidadEstadisticasFlujo($evaluadas,'efectiva','unidad_efectiva',$unidad,$pendiente?'Pendiente':'No aplica'),
            $resultados ? implode(' · ',array_map(fn($r)=>self::RESULTADOS_CALIDAD[$r] ?? $r,$resultados)) : ($pendiente?'Pendiente':'No aplica'),
            $cantidadDestino('BOD102'),$cantidadDestino('BOD101'),$cantidadDestino('PNC'),
            $this->cantidadEstadisticasFlujo($consumos,'cantidad','unidad',$unidad,$evaluadas?'Sin consumo registrado':'No aplica'),
            implode(' · ',array_values($destinos)) ?: 'Sin destino registrado',$confirmacion,$verificacion,
            $fila['estado_fisico'],$fila['estado_comercial'],$estado.($simulado?' · Expediente simulado':''),
        ];
    }
}
