<?php
declare(strict_types=1);

/** Fuente de solo lectura compartida por Control de Muestras y los dashboards comerciales. */
final class ControlMuestrasService
{
    private const INICIO_HISTORICO = '2022-01-01';
    public function __construct(private Database $db)
    {
    }

    public static function rango(array $query): array
    {
        $desde = self::fecha($query['desde'] ?? null);
        $hasta = self::fecha($query['hasta'] ?? null);
        if ($desde > $hasta || $hasta === '9999-12-31') {
            throw new RuntimeException('El rango de fechas no es valido.', 400);
        }
        return [$desde, (new DateTimeImmutable($hasta))->modify('+1 day')->format('Y-m-d')];
    }

    public function consultar(array $query, array $vendedores, ?int $usuarioId, bool $detalle): array
    {
        [$desde, $fin] = self::rango($query);
        $hasta = $query['hasta'];
        $avisos = [];
        $owners = [];
        $catalogo = [];
        usort($vendedores, static fn(array $a, array $b): int => $a['usuarioId'] <=> $b['usuarioId']);
        foreach ($vendedores as $vendedor) {
            $id = (int)$vendedor['usuarioId'];
            $catalogo[$id] = ['usuarioId' => $id, 'codigoPrincipal' => $vendedor['codigoPrincipal'], 'vendedor' => $vendedor['nombre']];
            foreach ($vendedor['codigos'] as $codigo) {
                $codigo = mb_strtoupper(trim((string)$codigo));
                if ($codigo === '') continue;
                if (isset($owners[$codigo]) && $owners[$codigo] !== $id) {
                    // En TODOS un codigo solo puede contribuir una vez. Priorizar su principal.
                    if ($codigo === mb_strtoupper($vendedor['codigoPrincipal'])) $owners[$codigo] = $id;
                    $avisos[] = 'El codigo ' . $codigo . ' tiene varias relaciones; se cuenta una sola vez en TODOS, asignado a ' . $catalogo[$owners[$codigo]]['vendedor'] . '.';
                    continue;
                }
                $owners[$codigo] = $id;
            }
        }
        $resumen = $this->metricas(0, 0, 0);
        $exportar = !$detalle && ($query['exportar'] ?? null) === '1';
        $response = ['ok' => true, 'filtros' => ['vendedorId' => $usuarioId, 'desde' => $desde, 'hasta' => $hasta],
            'resumen' => $resumen, 'evolucion' => [], 'lineas' => [], 'vendedores' => [], 'advertencias' => $avisos];
        if (!$owners) {
            if ($detalle) return $response + ['items' => []];
            return $exportar ? $response : $response + ['evolucionMensual' => $this->evolucionMensual([])];
        }

        [$cte, $params] = $this->importes($desde, $fin, $owners, $detalle);

        if ($detalle) {
            $items = $this->rows($cte . 'SELECT Tipo AS tipo, Folio AS folio, CONVERT(varchar(10), fecha, 23) AS fecha,
                producto, cantidad, valorMuestras, ventaPotencial, ventaPotencial - valorMuestras AS diferencia, linea
                FROM Importes ORDER BY fecha DESC, Folio DESC, Tipo, ordenLinea', $params);
            $folios = [];
            foreach ($items as &$item) {
                $folios[$item['tipo'] . '|' . $item['folio']] = true;
                foreach (['cantidad', 'valorMuestras', 'ventaPotencial', 'diferencia'] as $key) $item[$key] = (float)$item[$key];
            }
            unset($item);
            $response['resumen'] = $this->metricas(count($folios), array_sum(array_column($items, 'valorMuestras')), array_sum(array_column($items, 'ventaPotencial')));
            $response['items'] = $items;
            return $response;
        }

        $agregados = "
            COUNT(DISTINCT CONCAT(Tipo,'|',CONVERT(varchar(50),Folio))) AS folios,
            COALESCE(SUM(valorMuestras),0) AS valorMuestras, COALESCE(SUM(ventaPotencial),0) AS ventaPotencial";
        $sql = $exportar ? $cte . ", ResumenExportacion AS (
            SELECT CASE GROUPING_ID(usuarioId,linea,CodProd)
                WHEN 7 THEN 7 WHEN 3 THEN 6 WHEN 1 THEN 4 ELSE 8 END AS grupo,
                usuarioId, linea, CodProd AS codigoProducto,
                MAX(NULLIF(LTRIM(RTRIM(descripcion)), '')) AS descripcion,
                COALESCE(SUM(cantidad),0) AS cantidad, $agregados
            FROM Importes GROUP BY GROUPING SETS ((),(usuarioId),(usuarioId,linea),(usuarioId,linea,CodProd))
        ) SELECT E.*, COALESCE(E.descripcion, P.nombre, E.codigoProducto) AS producto
            FROM ResumenExportacion E
            OUTER APPLY (
                SELECT MAX(CONVERT(varchar(max), T.DesProd)) AS nombre FROM [TEXPRO18].[softland].[iw_tprod] T
                WHERE T.CodProd = E.codigoProducto AND E.descripcion IS NULL
            ) P"
            : $cte . "SELECT GROUPING_ID(fecha,linea,usuarioId) AS grupo,
                CONVERT(varchar(10), fecha, 23) AS fecha, linea, usuarioId, $agregados
                FROM Importes GROUP BY GROUPING SETS ((),(fecha),(linea),(usuarioId),(usuarioId,linea))";
        if (!$exportar && $usuarioId === null) {
            $placeholders = implode(',', array_fill(0, count($owners), '?'));
            [$sinRelacionSql, $sinRelacionParams] = $this->fuenteSql($desde, $fin);
            $sql .= "; WITH MuestrasFuente AS ($sinRelacionSql)
                SELECT COUNT(DISTINCT CONCAT(Tipo,'|',Folio)) AS folios,
                    COALESCE(SUM(Total),0) AS monto
                FROM MuestrasFuente
                WHERE CodVendedor IS NULL OR CodVendedor NOT IN ($placeholders)";
            $params = array_merge($params, $sinRelacionParams, array_map('strval', array_keys($owners)));
        }
        $sets = $this->rowsets($sql, $params);
        $rows = $sets[0];
        $porVendedor = [];
        $lineasVendedor = [];
        $productosVendedor = [];
        foreach ($rows as $row) {
            $m = $this->metricas((int)$row['folios'], (float)$row['valorMuestras'], (float)$row['ventaPotencial']);
            switch ((int)$row['grupo']) {
                case 7: $response['resumen'] = $m; break;
                case 3: $response['evolucion'][] = ['fecha' => $row['fecha']] + $m; break;
                case 5: $response['lineas'][] = ['linea' => $row['linea'], 'monto' => $m['valorMuestras']]; break;
                case 6: $porVendedor[(int)$row['usuarioId']] = $catalogo[(int)$row['usuarioId']] + $m; break;
                case 4: $lineasVendedor[(int)$row['usuarioId']][] = ['linea' => $row['linea'], 'monto' => $m['valorMuestras']] + $m; break;
                case 8:
                    $productosVendedor[(int)$row['usuarioId']][] = ['linea' => $row['linea'],
                        'codigoProducto' => $row['codigoProducto'], 'producto' => $row['producto'],
                        'cantidad' => (float)$row['cantidad']] + $m;
                    break;
            }
        }
        $response['lineas'] = $this->participaciones($response['lineas'], $response['resumen']['valorMuestras']);
        foreach ($porVendedor as $id => $vendedor) {
            if (!$vendedor['folios']) continue;
            $vendedor['lineas'] = $this->participaciones($lineasVendedor[$id] ?? [], $vendedor['valorMuestras']);
            if ($exportar) {
                $productos = $productosVendedor[$id] ?? [];
                usort($productos, static fn(array $a, array $b): int => strcmp($a['linea'], $b['linea'])
                    ?: ($b['valorMuestras'] <=> $a['valorMuestras']) ?: strcmp($a['codigoProducto'], $b['codigoProducto']));
                $vendedor['productos'] = $productos;
            }
            $response['vendedores'][] = $vendedor;
        }
        usort($response['vendedores'], static fn(array $a, array $b): int => ($b['valorMuestras'] <=> $a['valorMuestras']) ?: ($a['usuarioId'] <=> $b['usuarioId']));
        if ($exportar) return $response;
        usort($response['evolucion'], static fn(array $a, array $b): int => strcmp($a['fecha'], $b['fecha']));
        if ($usuarioId === null) {
            $sinRelacion = $sets[1][0];
            $response['sinRelacion'] = ['folios' => (int)$sinRelacion['folios'], 'valorMuestras' => (float)$sinRelacion['monto']];
            if ((int)$sinRelacion['folios']) $response['advertencias'][] = $sinRelacion['folios'] . ' documentos del rango tienen codigos sin relacion a vendedores principales y no se incluyen en TODOS.';
        }
        return $response + ['evolucionMensual' => $this->evolucionMensual($owners)];
    }

    private function evolucionMensual(array $owners): array
    {
        $hoy = new DateTimeImmutable('today', new DateTimeZone('America/Santiago'));
        $meses = array_map(static fn(int $mes): array => [
            'mes' => $mes, 'montoMuestras' => 0.0, 'ventaPotencial' => 0.0,
        ], range(1, 12));
        if ($owners) {
            [$cte, $params] = $this->importes($hoy->format('Y-01-01'), $hoy->modify('+1 day')->format('Y-m-d'), $owners);
            $rows = $this->rows($cte . 'SELECT MONTH(fecha) AS mes, SUM(valorMuestras) AS montoMuestras,
                SUM(ventaPotencial) AS ventaPotencial FROM Importes GROUP BY MONTH(fecha)', $params);
            foreach ($rows as $row) {
                $mes = (int)$row['mes'];
                $meses[$mes - 1] = ['mes' => $mes, 'montoMuestras' => (float)$row['montoMuestras'],
                    'ventaPotencial' => (float)$row['ventaPotencial']];
            }
        }
        return ['anio' => (int)$hoy->format('Y'), 'meses' => $meses];
    }

    public function dashboard(array $codigos, string $vista, array $query, ?array $periodo): array
    {
        $hoy = new DateTimeImmutable('today', new DateTimeZone('America/Santiago'));
        $hastaHoy = $hoy->format('Y-m-d');
        if ($vista === 'historico') {
            $desde = self::fecha($query['desde'] ?? self::INICIO_HISTORICO);
            $hasta = self::fecha($query['hasta'] ?? $hastaHoy);
            if ($desde > $hasta || $hasta === '9999-12-31') {
                throw new RuntimeException('El rango de fechas es inválido. Desde debe ser anterior o igual a Hasta.', 400);
            }
            $fin = (new DateTimeImmutable($hasta))->modify('+1 day')->format('Y-m-d');
            return ['ok' => true, 'filtros' => compact('desde', 'hasta')]
                + $this->agregar($codigos, $desde, $fin, categorias: true);
        }

        $periodo ??= ['mes' => (int)$hoy->format('n'), 'anio' => (int)$hoy->format('Y')];
        $desde = sprintf('%04d-%02d-01', $periodo['anio'], $periodo['mes']);
        $fin = $desde === $hoy->format('Y-m-01') ? $hoy->modify('+1 day')->format('Y-m-d')
            : (new DateTimeImmutable($desde))->modify('+1 month')->format('Y-m-d');
        if ($vista === 'mes') return ['ok' => true] + $this->agregar($codigos, $desde, $fin, categorias: true);
        if ($vista === 'resumen') return $this->resumenDashboard($codigos, $periodo, $fin, $hastaHoy);

        $mes = $this->agregar($codigos, $desde, $fin, productos: true);
        usort($mes['productos'], static fn(array $a, array $b): int =>
            ($b['valorMuestras'] <=> $a['valorMuestras']) ?: strcasecmp($a['producto'], $b['producto'])
                ?: strcmp($a['codigoProducto'], $b['codigoProducto']));
        return ['ok' => true, 'mes' => $mes['resumen'], 'periodoMes' => $periodo,
            'productosMes' => $mes['productos'], 'cantidadMes' => $mes['cantidad']];
    }

    private function resumenDashboard(array $codigos, array $periodo, string $finMes, string $hastaHoy): array
    {
        ['anio'=>$anio, 'mes'=>$mes] = $periodo;
        $anterior = $anio - 1;
        $inicioComparativo = sprintf('%04d-01-01', $anterior);
        $finHistorico = (new DateTimeImmutable($hastaHoy))->modify('+1 day')->format('Y-m-d');
        $historico = $mensual = $this->metricas(0, 0, 0);
        $comparativo = [$anterior=>array_fill(0, 12, 0.0), $anio=>array_pad(array_fill(0, $mes, 0.0), 12, null)];

        if ($codigos) {
            [$cte, $params] = $this->importes(min(self::INICIO_HISTORICO, $inicioComparativo), max($finHistorico, $finMes),
                array_fill_keys($codigos, 0));
            $rows = $this->rows($cte . ", Periodos AS (
                SELECT Tipo, Folio, valorMuestras, ventaPotencial, YEAR(fecha) AS anio, MONTH(fecha) AS mes,
                    CASE WHEN fecha >= ? AND fecha < ? THEN 1 ELSE 0 END AS enHistorico,
                    CASE WHEN fecha >= ? AND fecha < ? THEN 1 ELSE 0 END AS enComparativo
                FROM Importes
            ) SELECT anio, mes, GROUPING(anio) AS historico,
                COUNT(DISTINCT CONCAT(Tipo,'|',Folio)) AS folios,
                SUM(valorMuestras) AS valorMuestras, SUM(ventaPotencial) AS ventaPotencial
            FROM Periodos
            GROUP BY GROUPING SETS ((enHistorico), (anio, mes, enComparativo))
            HAVING (GROUPING(anio)=1 AND enHistorico=1) OR (GROUPING(anio)=0 AND enComparativo=1)",
                [...$params, self::INICIO_HISTORICO, $finHistorico, $inicioComparativo, $finMes]);
            foreach ($rows as $row) {
                $metricas = $this->metricas((int)$row['folios'], (float)$row['valorMuestras'], (float)$row['ventaPotencial']);
                if ((int)$row['historico'] === 1) {
                    $historico = $metricas;
                } else {
                    $anioFila = (int)$row['anio'];
                    $mesFila = (int)$row['mes'];
                    $comparativo[$anioFila][$mesFila - 1] = $metricas['valorMuestras'];
                    if ($anioFila === $anio && $mesFila === $mes) $mensual = $metricas;
                }
            }
        }

        return ['ok'=>true, 'mes'=>$mensual, 'periodoMes'=>$periodo,
            'historico'=>$historico + ['desde'=>self::INICIO_HISTORICO, 'hasta'=>$hastaHoy],
            'comparativo'=>array_map(static fn(int $anio, array $meses): array =>
                ['anio'=>$anio, 'meses'=>$meses, 'total'=>array_sum($meses)], array_keys($comparativo), array_values($comparativo))];
    }

    public function vendedorGerencia(array $codigos, string $desde, string $fin): array
    {
        $mes = $this->agregar($codigos, $desde, $fin)['resumen'];
        $historico = $this->agregar($codigos, self::INICIO_HISTORICO, null, categorias: true, productos: true, top: 10);
        $mapResumen = static fn(array $m): array => ['monto' => $m['valorMuestras'], 'folios' => $m['folios']];
        $resumenMes = $desde < self::INICIO_HISTORICO ? ['monto' => 0.0, 'folios' => 0] : $mapResumen($mes);
        return ['historico' => $mapResumen($historico['resumen']), 'mes' => $resumenMes,
            'composicion' => ['historico' => array_map(static fn(array $r): array => [
                'clasificacion' => $r['linea'], 'monto' => $r['monto'], 'participacion' => $r['participacion'],
            ], $historico['categorias'])],
            'topProductosHistorico' => array_map(static fn(array $r): array => [
                'codigoProducto' => $r['codigoProducto'], 'producto' => $r['producto'],
                'monto' => $r['valorMuestras'], 'participacion' => $r['participacion'],
            ], $historico['productos']), 'valorComercialMes' => $mes['ventaPotencial']];
    }

    public function detalleGerencia(array $codigos, string $desde, string $fin): array
    {
        if (!$codigos) return ['ok' => true, 'items' => [], 'monto' => 0, 'folios' => 0, 'valorComercialMes' => 0];
        [$cte, $params] = $this->importes($desde, $fin, array_fill_keys($codigos, 0), true);
        $items = $this->rows($cte . 'SELECT Tipo AS tipo, Folio AS folio, CONVERT(varchar(10), fecha, 23) AS fecha,
            producto, cantidad, valorMuestras AS total, linea, ordenLinea, ventaPotencial
            FROM Importes ORDER BY fecha DESC, Folio DESC, ordenLinea', $params);
        $centavos = 0;
        $folios = [];
        $potencial = 0.0;
        foreach ($items as &$item) {
            $item['total'] = (float)$item['total'];
            $item['cantidad'] = (float)$item['cantidad'];
            $centavos += (int)round($item['total'] * 100);
            $potencial += (float)$item['ventaPotencial'];
            unset($item['ventaPotencial']);
            $folios[$item['tipo'] . '|' . $item['folio']] = true;
        }
        unset($item);
        return ['ok' => true, 'items' => $items, 'monto' => $centavos / 100,
            'folios' => count($folios), 'valorComercialMes' => $potencial];
    }

    private function agregar(array $codigos, string $desde, ?string $fin, bool $categorias = false,
        bool $productos = false, int $top = 0): array
    {
        $resultado = ['resumen' => $this->metricas(0, 0, 0), 'categorias' => []];
        if ($productos) {
            $resultado['productos'] = [];
            $resultado['cantidad'] = 0.0;
        }
        if (!$codigos) return $resultado;

        [$cte, $params] = $this->importes($desde, $fin, array_fill_keys($codigos, 0));
        $grupos = ['()'];
        if ($categorias) $grupos[] = '(linea)';
        if ($productos) $grupos[] = '(CodProd)';
        $gruposSql = implode(', ', $grupos);
        $categoriaSql = $categorias ? 'linea' : 'CAST(NULL AS varchar(250))';
        $codigoSql = $productos ? 'CodProd' : 'CAST(NULL AS varchar(100))';
        $productoSql = $productos ? 'MAX(descripcion) AS producto, MIN(linea) AS primeraLinea, MAX(linea) AS ultimaLinea,
            COALESCE(SUM(cantidad),0) AS cantidad,' : '';
        $topSql = $top > 0 ? "WHERE codigoProducto IS NULL OR posicion <= $top" : '';
        $consulta = $cte . ", Totales AS (
            SELECT $categoriaSql AS linea, $codigoSql AS codigoProducto, $productoSql
                COUNT(DISTINCT CONCAT(Tipo,'|',Folio)) AS folios,
                COALESCE(SUM(valorMuestras),0) AS valorMuestras, COALESCE(SUM(ventaPotencial),0) AS ventaPotencial
            FROM Importes
            GROUP BY GROUPING SETS ($gruposSql)
        ), Ordenados AS (
            SELECT *, ROW_NUMBER() OVER (PARTITION BY CASE WHEN codigoProducto IS NULL THEN 0 ELSE 1 END
                ORDER BY valorMuestras DESC, codigoProducto) AS posicion
            FROM Totales
        ) SELECT O.*" . ($productos ? ",
            COALESCE(NULLIF(LTRIM(RTRIM(O.producto)), ''), P.nombre, O.codigoProducto) AS nombreProducto" : '') . "
            FROM Ordenados O " . ($productos ? 'OUTER APPLY (
                SELECT MAX(CONVERT(varchar(max), T.DesProd)) AS nombre
                FROM [TEXPRO18].[softland].[iw_tprod] T WHERE T.CodProd = O.codigoProducto
            ) P' : '') . "
            $topSql ORDER BY posicion";

        foreach ($this->rows($consulta, $params) as $row) {
            $metricas = $this->metricas((int)$row['folios'], (float)$row['valorMuestras'], (float)$row['ventaPotencial']);
            if ($row['codigoProducto'] !== null) {
                $resultado['productos'][] = ['codigoProducto' => $row['codigoProducto'], 'producto' => $row['nombreProducto'],
                    'cantidad' => (float)$row['cantidad'],
                    'categoria' => $row['primeraLinea'] === $row['ultimaLinea'] ? $row['primeraLinea'] : 'Varias categorías'] + $metricas;
            } elseif ($row['linea'] !== null) {
                $resultado['categorias'][] = ['linea' => $row['linea'], 'monto' => $metricas['valorMuestras']] + $metricas;
            } else {
                $resultado['resumen'] = $metricas;
                if ($productos) $resultado['cantidad'] = (float)$row['cantidad'];
            }
        }
        $total = $resultado['resumen']['valorMuestras'];
        $resultado['categorias'] = $this->participaciones($resultado['categorias'], $total);
        if ($productos) {
            foreach ($resultado['productos'] as &$producto) {
                $producto['participacion'] = $total != 0.0 ? $producto['valorMuestras'] / $total * 100 : 0;
            }
            unset($producto);
        }
        return $resultado;
    }

    private function importes(string $desde, ?string $fin, array $owners, bool $detalle = false): array
    {
        $params = [];
        foreach ($owners as $codigo => $id) { $params[] = (string)$codigo; $params[] = $id; }
        $values = implode(',', array_fill(0, count($owners), '(?,?)'));
        [$fuenteSql, $fuenteParams] = $this->fuenteSql($desde, $fin);
        $params = array_merge($params, $fuenteParams);
        $producto = $detalle ? ", COALESCE(NULLIF(LTRIM(RTRIM(M.Producto)), ''), TP.DesProd) AS producto" : '';
        $productoJoin = $detalle ? 'LEFT JOIN [TEXPRO18].[softland].[iw_tprod] TP ON TP.CodProd = M.CodProd' : '';
        $precioSql = $this->precioProdinSql();
        $cte = "WITH Relaciones AS (
            SELECT DISTINCT CAST(codigo AS varchar(100)) AS codigo, CAST(usuarioId AS int) AS usuarioId
            FROM (VALUES $values) V(codigo, usuarioId)
        ), MuestrasFuente AS (
            $fuenteSql
        ), MuestrasFiltradas AS (
            SELECT M.*, R.usuarioId
            FROM MuestrasFuente M
            INNER JOIN Relaciones R ON R.codigo = M.CodVendedor
        ), Productos AS (
            SELECT DISTINCT CodProd FROM MuestrasFiltradas
        ), PreciosProdin AS (
            SELECT P.CodProd, PR.CodProd AS CodigoProdin, PR.PrecioVta AS PrecioVentaProdin
            FROM Productos P $precioSql
        ), Importes AS (
            SELECT M.Tipo, M.Folio, CAST(M.Fecha AS date) AS fecha, M.usuarioId, M.CodProd, M.Producto AS descripcion,
                M.Cantidad AS cantidad, M.ordenLinea, M.Categoria AS linea,
                M.Total AS valorMuestras,
                CONVERT(decimal(18,6), M.Cantidad) * CONVERT(decimal(18,6), COALESCE(PP.PrecioVentaProdin,0)) AS ventaPotencial
                $producto
            FROM MuestrasFiltradas M
            $productoJoin
            LEFT JOIN PreciosProdin PP ON PP.CodProd = M.CodProd
        ) ";

        return [$cte, $params];
    }

    private function precioProdinSql(): string
    {
        $codProdSql = 'P.CodProd';
        return "OUTER APPLY (
                SELECT TOP 1 PP.CodProd, PP.PrecioVta
                FROM [PRODIN].[softland].[iw_tprod] PP
                WHERE (
                    LTRIM(RTRIM($codProdSql)) LIKE 'MU%'
                    AND LTRIM(RTRIM(PP.CodProd)) LIKE 'PQ' + SUBSTRING(LTRIM(RTRIM($codProdSql)), 3, 4) + '%'
                    AND TRY_CONVERT(INT, SUBSTRING(LTRIM(RTRIM(PP.CodProd)), 7, LEN(LTRIM(RTRIM(PP.CodProd))))) >= 10
                ) OR (
                    LTRIM(RTRIM($codProdSql)) NOT LIKE 'MU%'
                    AND LTRIM(RTRIM(PP.CodProd)) = LTRIM(RTRIM($codProdSql))
                )
                ORDER BY CASE
                    WHEN LTRIM(RTRIM($codProdSql)) LIKE 'MU%'
                        AND TRY_CONVERT(INT, SUBSTRING(LTRIM(RTRIM(PP.CodProd)), 7, LEN(LTRIM(RTRIM(PP.CodProd))))) = 10 THEN 0
                    WHEN LTRIM(RTRIM($codProdSql)) LIKE 'MU%' THEN 1
                    ELSE 0 END,
                    CASE WHEN LTRIM(RTRIM($codProdSql)) LIKE 'MU%'
                        THEN TRY_CONVERT(INT, SUBSTRING(LTRIM(RTRIM(PP.CodProd)), 7, LEN(LTRIM(RTRIM(PP.CodProd))))) ELSE 0 END,
                    PP.CodProd
             ) PR";
    }

    /** Devuelve solo las fuentes necesarias para el rango; $fin es exclusivo. */
    private function fuenteSql(string $desde, ?string $fin): array
    {
        $corte = '2026-09-01';
        $partes = [];
        $params = [];
        $finNw = $fin === null || $fin > $corte ? $corte : $fin;

        if ($desde < $corte && $desde < $finNw) {
            $partes[] = "SELECT CAST('NV' AS varchar(2)) AS Tipo,
                    CONVERT(varchar(50), NV.NVNumero) AS Folio,
                    CONVERT(varchar(50), NV.NVNumero) AS NotaVenta,
                    CAST(NV.NvFem AS date) AS Fecha,
                    LTRIM(RTRIM(NV.VenCod)) AS CodVendedor,
                    LTRIM(RTRIM(D.CodProd)) AS CodProd,
                    CAST(D.DetProd AS varchar(max)) AS Producto,
                    CONVERT(decimal(38,6), D.NvCant) AS Cantidad,
                    CONVERT(decimal(38,6), D.NvPrecio) AS Precio,
                    CONVERT(decimal(38,2), D.NvTotLinea) AS Total,
                    CASE
                        WHEN LTRIM(RTRIM(D.CodProd)) LIKE 'PQ0762%' THEN 'AEROSOLES'
                        WHEN LTRIM(RTRIM(D.CodProd)) LIKE 'MU%' THEN 'QUIMICOS'
                        WHEN LTRIM(RTRIM(D.CodProd)) LIKE 'PQ%' THEN 'QUIMICOS'
                        WHEN LTRIM(RTRIM(D.CodProd)) LIKE 'AE%' THEN 'AEROSOLES'
                        WHEN LTRIM(RTRIM(D.CodProd)) LIKE 'GS%' THEN 'ACCESORIOS'
                        ELSE 'OTRO' END AS Categoria,
                    D.NvLinea AS ordenLinea
                FROM [TEXPRO18].[softland].[NW_NVENTA] NV
                INNER JOIN [TEXPRO18].[softland].[NW_DETNV] D ON D.NVNumero = NV.NVNumero
                WHERE NV.NvFem >= ? AND NV.NvFem < ?
                    AND ISNULL(NV.NvEstado, '') <> 'N'
                    AND D.CodProd IS NOT NULL AND LTRIM(RTRIM(D.CodProd)) <> ''";
            $params = array_merge($params, [$desde, $finNw]);
        }

        $inicioIw = $desde < $corte ? $corte : $desde;
        if ($fin === null || $inicioIw < $fin) {
            $finSql = $fin === null ? '' : ' AND G.Fecha < ?';
            $partes[] = "SELECT CAST(G.Tipo AS varchar(2)) AS Tipo,
                    CONVERT(varchar(50), G.Folio) AS Folio,
                    CONVERT(varchar(50), G.Folio) AS NotaVenta,
                    CAST(G.Fecha AS date) AS Fecha,
                    LTRIM(RTRIM(G.CodVendedor)) AS CodVendedor,
                    LTRIM(RTRIM(M.CodProd)) AS CodProd,
                    CAST(M.DetProd AS varchar(max)) AS Producto,
                    CONVERT(decimal(38,6), M.CantFacturada) AS Cantidad,
                    COALESCE(CONVERT(decimal(38,6), M.TotLinea)
                        / NULLIF(CONVERT(decimal(38,6), M.CantFacturada), 0), 0) AS Precio,
                    CONVERT(decimal(38,2), M.TotLinea) AS Total,
                    COALESCE(NULLIF(LTRIM(RTRIM(CC.DescCC)), ''),
                        COALESCE(NULLIF(LTRIM(RTRIM(M.CodiCC)), ''), NULLIF(LTRIM(RTRIM(G.CentrodeCosto)), '')),
                        'SIN CENTRO DE COSTO') AS Categoria,
                    M.Linea AS ordenLinea
                FROM [TEXPRO18].[softland].[iw_gsaen] G
                INNER JOIN [TEXPRO18].[softland].[iw_gmovi] M ON M.Tipo = G.Tipo AND M.NroInt = G.NroInt
                LEFT JOIN [TEXPRO18].[softland].[cwtccos] CC
                    ON CC.CodiCC = COALESCE(NULLIF(LTRIM(RTRIM(M.CodiCC)), ''), NULLIF(LTRIM(RTRIM(G.CentrodeCosto)), ''))
                WHERE G.Tipo IN ('F','N','D') AND G.Fecha >= ?$finSql
                    AND M.CodProd IS NOT NULL AND LTRIM(RTRIM(M.CodProd)) <> ''";
            $params[] = $inicioIw;
            if ($fin !== null) $params[] = $fin;
        }

        return [implode("\nUNION ALL\n", $partes), $params];
    }

    private static function fecha(mixed $value): string
    {
        if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value)) throw new RuntimeException('Debe indicar fechas validas.', 400);
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if (!$date || $date->format('Y-m-d') !== $value || substr($value,0,4) === '0000') throw new RuntimeException('Debe indicar fechas validas.', 400);
        return $value;
    }

    private function rowsets(string $sql, array $params): array
    {
        $stmt = $this->db->softland()->prepare($sql);
        try {
            $stmt->execute($params);
            $sets = [];
            do { $sets[] = $stmt->fetchAll(PDO::FETCH_ASSOC); } while ($stmt->nextRowset());
            return $sets;
        } finally { $stmt->closeCursor(); }
    }

    private function rows(string $sql, array $params): array
    {
        $stmt = $this->db->softland()->prepare($sql);
        try { $stmt->execute($params); return $stmt->fetchAll(PDO::FETCH_ASSOC); }
        finally { $stmt->closeCursor(); }
    }

    private function metricas(int $folios, float $muestras, float $potencial): array
    {
        $diferencia = $potencial - $muestras;
        return ['folios' => $folios, 'valorMuestras' => $muestras, 'ventaPotencial' => $potencial,
            'diferencia' => $diferencia, 'porcentajeDiferencia' => $potencial != 0.0 ? $diferencia / $potencial * 100 : 0];
    }

    private function participaciones(array $rows, float $total): array
    {
        foreach ($rows as &$row) $row['participacion'] = $total != 0.0 ? $row['monto'] / $total * 100 : 0;
        unset($row);
        usort($rows, static fn(array $a, array $b): int => $b['monto'] <=> $a['monto']);
        return $rows;
    }
}
