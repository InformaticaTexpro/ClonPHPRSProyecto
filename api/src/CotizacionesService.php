<?php
declare(strict_types=1);

final class CotizacionesService
{
    use SharedServiceHelpers;

    public function __construct(private Database $db)
    {
    }

    public function route(array $payload, string $method, string $path, array $query, array $body): array
    {
        return match (true) {
            $method === 'GET' && $path === '/' => $this->listado($payload, $query),
            $method === 'GET' && $path === '/resumen' => $this->resumen($payload, $query, $this->dateRange($query)),
            $method === 'GET' && $path === '/dashboard/resumen' => $this->resumen($payload, $query, $this->dashboardDateRange($query)),
            $method === 'GET' && $path === '/indicadores' => $this->indicadores($payload, $query, $this->dateRange($query)),
            $method === 'GET' && $path === '/dashboard/indicadores' => $this->indicadores($payload, $query, $this->dashboardDateRange($query)),
            $method === 'GET' && $path === '/vista' => $this->vista($payload, $query, $this->dateRange($query)),
            $method === 'GET' && $path === '/dashboard/vista' => $this->vista($payload, $query, $this->dashboardDateRange($query)),
            $method === 'GET' && $path === '/filtros' => $this->filtros($payload, $query),
            $method === 'GET' && $path === '/clientes' => $this->clientes($payload, $query),
            $method === 'GET' && preg_match('#^/detalle/(\d+)$#', $path, $m) => $this->detalle((int)$m[1], $payload),
            default => throw new RuntimeException('Ruta de cotizaciones no encontrada', 404),
        };
    }

    private function userVendorCodes(array $payload): array
    {
        return $this->vendorCodesFromUserId($this->currentUserIdFromPayload($payload));
    }

    private function vendorFilterSql(array $codes, array &$params, string $column = 'c.VenCod'): string
    {
        if (!$codes) {
            return '1=0';
        }

        foreach ($codes as $code) {
            $params[] = $code;
        }

        return 'LTRIM(RTRIM(' . $column . ')) IN (' . implode(',', array_fill(0, count($codes), '?')) . ')';
    }

    private function vendorAccessWhere(array $payload, array $query, array &$params): string
    {
        $codes = $this->userVendorCodes($payload);
        if (!$codes) {
            return '1=0';
        }

        $selectedVendor = trim((string)($query['vendedor'] ?? $query['cod_vendedor'] ?? ''));
        if ($selectedVendor !== '') {
            $selectedVendor = Security::validate_cod_vendedor($selectedVendor);
            if (!in_array($selectedVendor, $codes, true)) {
                return '1=0';
            }

            $params[] = $selectedVendor;
            return 'LTRIM(RTRIM(c.VenCod)) = ?';
        }

        return $this->vendorFilterSql($codes, $params);
    }

    private function escapedLike(string $value): string
    {
        return str_replace(['\\', '%', '_', '['], ['\\\\', '\\%', '\\_', '\\['], $value);
    }

    private function softlandOne(string $sql, array $params = []): ?array
    {
        $stmt = $this->softland()->prepare($sql);
        $index = 1;
        foreach (array_values($params) as $value) {
            if (is_int($value)) {
                $stmt->bindValue($index, $value, PDO::PARAM_INT);
            } elseif ($value === null) {
                $stmt->bindValue($index, null, PDO::PARAM_NULL);
            } else {
                $stmt->bindValue($index, (string)$value, PDO::PARAM_STR);
            }
            $index += 1;
        }
        $stmt->execute();
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    private function softlandAll(string $sql, array $params = []): array
    {
        $stmt = $this->softland()->prepare($sql);
        $index = 1;
        foreach (array_values($params) as $value) {
            if (is_int($value)) {
                $stmt->bindValue($index, $value, PDO::PARAM_INT);
            } elseif ($value === null) {
                $stmt->bindValue($index, null, PDO::PARAM_NULL);
            } else {
                $stmt->bindValue($index, (string)$value, PDO::PARAM_STR);
            }
            $index += 1;
        }
        $stmt->execute();
        return $stmt->fetchAll();
    }

    private function dateRange(array $query): array
    {
        $today = new DateTimeImmutable('today', new DateTimeZone('America/Santiago'));
        $dates = [];
        foreach (['desde' => 'Y-m-01', 'hasta' => 'Y-m-d'] as $key => $format) {
            $value = array_key_exists($key, $query) ? $query[$key] : $today->format($format);
            $date = is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value)
                ? DateTimeImmutable::createFromFormat('!Y-m-d', $value) : false;
            if (!$date || $date->format('Y-m-d') !== $value || $value < '1753-01-01' || $value >= '9999-12-31') {
                throw new RuntimeException("Fecha $key inválida. Use AAAA-MM-DD.", 400);
            }
            $dates[$key] = $date;
        }
        if ($dates['desde'] > $dates['hasta']) {
            throw new RuntimeException('Desde debe ser anterior o igual a Hasta.', 400);
        }
        return [$dates['desde']->format('Y-m-d'), $dates['hasta']->modify('+1 day')->format('Y-m-d')];
    }

    private function dashboardDateRange(array $query): array
    {
        $period = $this->monthYear($query);
        $start = $this->monthStart($period['anio'], $period['mes']);
        return [$start, (new DateTimeImmutable($start))->modify('+1 month')->format('Y-m-d')];
    }

    private function buildFilters(array $payload, array $query, array $dates, array &$params): string
    {
        $conditions = [];

        if ($dates) {
            $conditions[] = 'c.CtFem >= ?';
            $conditions[] = 'c.CtFem < ?';
            array_push($params, ...$dates);
        }

        $conditions[] = $this->vendorAccessWhere($payload, $query, $params);

        $estado = trim((string)($query['estado'] ?? ''));
        if ($estado !== '') {
            $conditions[] = 'LTRIM(RTRIM(c.CtEstado)) = ?';
            $params[] = $estado;
        }

        $numero = trim((string)($query['cotizacion'] ?? $query['numero'] ?? ''));
        if ($numero !== '') {
            $numero = preg_replace('/[^0-9]/', '', $numero) ?? '';
            if ($numero !== '') {
                $conditions[] = 'CAST(c.CotNum AS varchar(30)) LIKE ?';
                $params[] = '%' . $numero . '%';
            }
        }

        $cliente = trim((string)($query['cliente'] ?? $query['q'] ?? ''));
        $codigoCliente = trim((string)($query['clienteCod'] ?? ''));
        if ($codigoCliente !== '') {
            $conditions[] = 'LTRIM(RTRIM(c.CodAux)) = ?';
            $params[] = $codigoCliente;
        } elseif ($cliente !== '') {
            $like = '%' . $this->escapedLike($cliente) . '%';
            $conditions[] = '(c.CodAux LIKE ? OR a.NomAux LIKE ? OR c.NomCon LIKE ?)';
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
        }

        return implode(' AND ', $conditions);
    }

    private function clientes(array $payload, array $query): array
    {
        $search = is_string($query['q'] ?? null) ? trim($query['q']) : '';
        if (mb_strlen($search) < 2 || mb_strlen($search) > 250) {
            return ['ok' => true, 'clientes' => []];
        }

        $params = [];
        $where = $this->vendorAccessWhere($payload, $query, $params);
        $like = '%' . $this->escapedLike($search) . '%';
        $rows = $this->softlandAll("SELECT DISTINCT TOP (15) LTRIM(RTRIM(c.CodAux)) AS codigo,
                CONVERT(varchar(250), a.NomAux) AS nombre
            FROM [PRODIN].[softland].[nwcotiza] c
            INNER JOIN [PRODIN].[softland].[cwtauxi] a ON LTRIM(RTRIM(a.CodAux)) = LTRIM(RTRIM(c.CodAux))
            WHERE $where AND (c.CodAux LIKE ? ESCAPE '\\' OR a.NomAux LIKE ? ESCAPE '\\')
            ORDER BY nombre, codigo", [...$params, $like, $like]);
        return ['ok' => true, 'clientes' => $rows];
    }

    private function baseFromClause(): string
    {
        return "FROM [PRODIN].[softland].[nwcotiza] c
                LEFT JOIN [PRODIN].[softland].[cwtvend] v ON v.VenCod = c.VenCod
                LEFT JOIN [PRODIN].[softland].[cwtauxi] a ON LTRIM(RTRIM(a.CodAux)) = LTRIM(RTRIM(c.CodAux))";
    }

    private function mapRow(array $row): array
    {
        $codigoCliente = trim((string)($row['CodAux'] ?? ''));
        $cliente = trim((string)($row['Cliente'] ?? ''));
        $contacto = trim((string)($row['Contacto'] ?? ''));
        $nomCon = trim((string)($row['NomCon'] ?? ''));

        return [
            'CotNum' => (int)($row['CotNum'] ?? 0),
            'fecha_formato' => substr((string)($row['fecha_formato'] ?? ''), 0, 10),
            'CodAux' => $codigoCliente,
            'Cliente' => $cliente !== '' ? $cliente : ($codigoCliente !== '' ? $codigoCliente : ''),
            'cliente' => $cliente !== '' ? $cliente : ($codigoCliente !== '' ? $codigoCliente : ''),
            'Contacto' => $contacto !== '' ? $contacto : $nomCon,
            'NomCon' => $contacto !== '' ? $contacto : $nomCon,
            'VenCod' => trim((string)($row['VenCod'] ?? '')),
            'vendedor_nombre' => trim((string)($row['vendedor_nombre'] ?? '')),
            'CtEstado' => trim((string)($row['CtEstado'] ?? '')),
            'CtSubTotal' => (float)($row['CtSubTotal'] ?? 0),
            'CtTotalDesc' => (float)($row['CtTotalDesc'] ?? 0),
            'CtNetoExento' => (float)($row['CtNetoExento'] ?? 0),
            'CtNetoAfecto' => (float)($row['CtNetoAfecto'] ?? 0),
            'TotalNeto' => (float)($row['TotalNeto'] ?? (($row['CtNetoExento'] ?? 0) + ($row['CtNetoAfecto'] ?? 0))),
            'CtMonto' => (float)($row['CtMonto'] ?? 0),
        ];
    }

    private function fetchPage(array $payload, array $query, array $dates, int $limit, int $offset): array
    {
        $params = [];
        $where = $this->buildFilters($payload, $query, $dates, $params);

        if ($where === '1=0') {
            return ['total' => 0, 'rows' => [], 'totals' => ['subtotal' => 0, 'descuento' => 0, 'neto_exento' => 0, 'neto_afecto' => 0, 'monto' => 0]];
        }

        $countSql = "SELECT
                        COUNT(DISTINCT c.CotNum) AS total,
                        COALESCE(SUM(ISNULL(c.CtSubTotal, 0)), 0) AS subtotal,
                        COALESCE(SUM(ISNULL(c.CtTotalDesc, 0)), 0) AS descuento,
                        COALESCE(SUM(ISNULL(c.CtNetoExento, 0)), 0) AS neto_exento,
                        COALESCE(SUM(ISNULL(c.CtNetoAfecto, 0)), 0) AS neto_afecto,
                        COALESCE(SUM(ISNULL(c.CtMonto, 0)), 0) AS monto
                     " . $this->baseFromClause() . "
                     WHERE {$where}";
        $summary = $this->softlandOne($countSql, $params) ?: [];

        return [
            'total' => (int)($summary['total'] ?? 0),
            'rows' => $this->fetchRows($where, $params, $limit, $offset),
            'totals' => [
                'subtotal' => (float)($summary['subtotal'] ?? 0),
                'descuento' => (float)($summary['descuento'] ?? 0),
                'neto_exento' => (float)($summary['neto_exento'] ?? 0),
                'neto_afecto' => (float)($summary['neto_afecto'] ?? 0),
                'monto' => (float)($summary['monto'] ?? 0),
            ],
        ];
    }

    private function fetchRows(string $where, array $params, int $limit, int $offset = 0): array
    {
        if ($where === '1=0') return [];
        $rowSql = "SELECT
                    c.CotNum,
                    CONVERT(varchar(10), c.CtFem, 120) AS fecha_formato,
                    LTRIM(RTRIM(c.CodAux)) AS CodAux,
                    COALESCE(NULLIF(LTRIM(RTRIM(CONVERT(varchar(max), a.NomAux))), ''), LTRIM(RTRIM(c.CodAux))) AS Cliente,
                    COALESCE(NULLIF(LTRIM(RTRIM(CONVERT(varchar(max), c.NomCon))), ''), '') AS Contacto,
                    COALESCE(NULLIF(LTRIM(RTRIM(CONVERT(varchar(max), c.NomCon))), ''), '') AS NomCon,
                    LTRIM(RTRIM(COALESCE(c.VenCod, ''))) AS VenCod,
                    COALESCE(NULLIF(LTRIM(RTRIM(CONVERT(varchar(max), v.VenDes))), ''), LTRIM(RTRIM(c.VenCod))) AS vendedor_nombre,
                    LTRIM(RTRIM(COALESCE(c.CtEstado, ''))) AS CtEstado,
                    CAST(ISNULL(c.CtSubTotal, 0) AS FLOAT) AS CtSubTotal,
                    CAST(ISNULL(c.CtTotalDesc, 0) AS FLOAT) AS CtTotalDesc,
                    CAST(ISNULL(c.CtNetoExento, 0) AS FLOAT) AS CtNetoExento,
                    CAST(ISNULL(c.CtNetoAfecto, 0) AS FLOAT) AS CtNetoAfecto,
                    CAST(ISNULL(c.CtMonto, 0) AS FLOAT) AS CtMonto
                 " . $this->baseFromClause() . "
                 WHERE {$where}
                 GROUP BY c.CotNum, c.CtFem, c.CodAux, a.NomAux, c.NomCon, c.VenCod, v.VenDes, c.CtEstado, c.CtSubTotal, c.CtTotalDesc, c.CtNetoExento, c.CtNetoAfecto, c.CtMonto
                 ORDER BY c.CtFem DESC, c.CotNum DESC";
        $rowsParams = $params;
        if ($limit > 0) {
            $rowSql .= " OFFSET ? ROWS FETCH NEXT ? ROWS ONLY";
            $rowsParams = array_merge($rowsParams, [$offset, $limit]);
        }
        $rows = array_map([$this, 'mapRow'], $this->softlandAll($rowSql, $rowsParams));

        return $rows;
    }

    private function indicadores(array $payload, array $query, array $dates): array
    {
        $params = [];
        $where = $this->buildFilters($payload, $query, [], $params);
        $summary = $where === '1=0' ? [] : ($this->softlandOne(
            "SELECT COUNT(DISTINCT CASE WHEN en_periodo = 1 THEN CotNum END) AS mes_total,
                    SUM(CASE WHEN en_periodo = 1 THEN CtMonto ELSE 0 END) AS mes_monto,
                    SUM(CASE WHEN en_periodo = 1 THEN CtSubTotal ELSE 0 END) AS mes_subtotal,
                    SUM(CASE WHEN en_periodo = 1 THEN CtTotalDesc ELSE 0 END) AS mes_descuento,
                    COUNT(DISTINCT CotNum) AS total_total, SUM(CtMonto) AS total_monto,
                    SUM(CtSubTotal) AS total_subtotal, SUM(CtTotalDesc) AS total_descuento
             FROM (
                SELECT c.CotNum, c.CtMonto, c.CtSubTotal, c.CtTotalDesc,
                       CASE WHEN c.CtFem >= ? AND c.CtFem < ? THEN 1 ELSE 0 END AS en_periodo
                " . $this->baseFromClause() . " WHERE $where
             ) cotizaciones", [...$dates, ...$params]) ?? []);
        $kpis = static fn(string $prefix): array => [
            'totalCotizaciones' => (int)($summary[$prefix.'_total'] ?? 0),
            'montoCotizado' => (int)round((float)($summary[$prefix.'_monto'] ?? 0)),
            'subtotal' => (int)round((float)($summary[$prefix.'_subtotal'] ?? 0)),
            'totalDescuento' => (int)round((float)($summary[$prefix.'_descuento'] ?? 0)),
        ];
        return ['ok' => true, 'mes' => $kpis('mes'), 'total' => $kpis('total')];
    }

    private function vista(array $payload, array $query, array $dates): array
    {
        $alcance = $query['alcance'] ?? '';
        if (!in_array($alcance, ['mes', 'total'], true)) throw new RuntimeException('Alcance de cotizaciones inválido.', 400);
        $mes = $alcance === 'mes';
        $params = [];
        $where = $this->buildFilters($payload, $query, $mes ? $dates : [], $params);
        return ['ok' => true, 'preview' => $this->fetchRows($where, $params, $mes ? 20 : 0)];
    }

    private function resumen(array $payload, array $query, array $dates): array
    {
        $period = $this->fetchPage($payload, $query, $dates, 20, 0);
        $all = $this->fetchPage($payload, $query, [], 0, 0);

        return [
            'ok' => true,
            'mes' => [
                'totalCotizaciones' => $period['total'],
                'montoCotizado' => (int)round($period['totals']['monto'] ?? 0),
                'subtotal' => (int)round($period['totals']['subtotal'] ?? 0),
                'totalDescuento' => (int)round($period['totals']['descuento'] ?? 0),
                'preview' => $period['rows'],
            ],
            'total' => [
                'totalCotizaciones' => $all['total'],
                'montoCotizado' => (int)round($all['totals']['monto'] ?? 0),
                'subtotal' => (int)round($all['totals']['subtotal'] ?? 0),
                'totalDescuento' => (int)round($all['totals']['descuento'] ?? 0),
                'preview' => $all['rows'],
            ],
        ];
    }

    private function listado(array $payload, array $query): array
    {
        $dates = $this->dateRange($query);
        $page = max(1, (int)($query['page'] ?? $query['pagina'] ?? 1));
        if (array_key_exists('limit', $query) || array_key_exists('por_pagina', $query)) {
            $limit = (int)($query['limit'] ?? $query['por_pagina'] ?? 20);
            $limit = $limit < 0 ? 20 : $limit;
        } else {
            $limit = 20;
        }
        $offset = ($page - 1) * $limit;

        $data = $this->fetchPage($payload, $query, $dates, $limit, $offset);

        return [
            'ok' => true,
            'page' => $page,
            'limit' => $limit,
            'total' => $data['total'],
            'cotizaciones' => $data['rows'],
            'totales' => $data['totals'],
        ];
    }

    private function filtros(array $payload, array $query): array
    {
        $dates = $this->dateRange($query);
        $params = [];
        $where = $this->buildFilters($payload, $query, $dates, $params);

        if ($where === '1=0') {
            return ['ok' => true, 'vendedores' => [], 'estados' => []];
        }

        $vendorRows = $this->softlandAll(
            "SELECT DISTINCT
                LTRIM(RTRIM(c.VenCod)) AS codigo,
                COALESCE(NULLIF(LTRIM(RTRIM(CONVERT(varchar(max), v.VenDes))), ''), LTRIM(RTRIM(c.VenCod))) AS nombre
             " . $this->baseFromClause() . "
             WHERE {$where}
             ORDER BY nombre ASC, codigo ASC",
            $params
        );

        $estadoRows = $this->softlandAll(
            "SELECT DISTINCT
                LTRIM(RTRIM(c.CtEstado)) AS estado
             " . $this->baseFromClause() . "
             WHERE {$where}
             ORDER BY estado ASC",
            $params
        );

        return [
            'ok' => true,
            'periodo' => ['desde' => $dates[0], 'hasta' => (new DateTimeImmutable($dates[1]))->modify('-1 day')->format('Y-m-d')],
            'vendedores' => array_values(array_filter(array_map(static function (array $row): array {
                $codigo = trim((string)($row['codigo'] ?? ''));
                if ($codigo === '') {
                    return [];
                }
                return [
                    'codigo' => $codigo,
                    'nombre' => trim((string)($row['nombre'] ?? '')) ?: $codigo,
                ];
            }, $vendorRows))),
            'estados' => array_values(array_filter(array_map(static fn(array $row): string => trim((string)($row['estado'] ?? '')), $estadoRows))),
        ];
    }

    private function detalle(int $cotNum, array $payload): array
    {
        if ($cotNum <= 0) {
            throw new RuntimeException('Cotización inválida.', 400);
        }

        $params = [$cotNum];
        $accessCodes = $this->userVendorCodes($payload);
        if (!$accessCodes) {
            throw new RuntimeException('Sin acceso a esta cotización.', 403);
        }

        $where = 'c.CotNum = ? AND ' . $this->vendorFilterSql($accessCodes, $params);

        $header = $this->softlandOne(
            "SELECT TOP 1
                c.CotNum,
                CONVERT(varchar(10), c.CtFem, 120) AS fecha_formato,
                LTRIM(RTRIM(c.CodAux)) AS CodAux,
                COALESCE(NULLIF(LTRIM(RTRIM(CONVERT(varchar(max), a.NomAux))), ''), LTRIM(RTRIM(c.CodAux))) AS Cliente,
                COALESCE(NULLIF(LTRIM(RTRIM(CONVERT(varchar(max), c.NomCon))), ''), '') AS Contacto,
                COALESCE(NULLIF(LTRIM(RTRIM(CONVERT(varchar(max), c.NomCon))), ''), '') AS NomCon,
                LTRIM(RTRIM(c.VenCod)) AS VenCod,
                COALESCE(NULLIF(LTRIM(RTRIM(CONVERT(varchar(max), v.VenDes))), ''), LTRIM(RTRIM(c.VenCod))) AS vendedor_nombre,
                LTRIM(RTRIM(COALESCE(c.CtEstado, ''))) AS CtEstado,
                CAST(ISNULL(c.CtSubTotal, 0) AS FLOAT) AS CtSubTotal,
                CAST(ISNULL(c.CtTotalDesc, 0) AS FLOAT) AS CtTotalDesc,
                CAST(ISNULL(c.CtNetoExento, 0) AS FLOAT) AS CtNetoExento,
                CAST(ISNULL(c.CtNetoAfecto, 0) AS FLOAT) AS CtNetoAfecto,
                CAST(ISNULL(c.CtNetoExento, 0) + ISNULL(c.CtNetoAfecto, 0) AS FLOAT) AS TotalNeto,
                CAST(ISNULL(c.CtMonto, 0) AS FLOAT) AS CtMonto
             " . $this->baseFromClause() . "
             WHERE {$where}",
            $params
        );

        if (!$header) {
            throw new RuntimeException('Cotización no encontrada.', 404);
        }

        $detalle = $this->softlandAll(
            "SELECT
                d.CotNum,
                d.CtLinea,
                RTRIM(d.CodProd) AS CodProd,
                COALESCE(NULLIF(LTRIM(RTRIM(CONVERT(varchar(max), d.DetProd))), ''), RTRIM(d.CodProd)) AS DetProd,
                RTRIM(d.CodUMed) AS CodUMed,
                CAST(ISNULL(d.CtCant, 0) AS FLOAT) AS CtCant,
                CAST(ISNULL(d.CtPrecio, 0) AS FLOAT) AS CtPrecio,
                CAST(ISNULL(d.CtSubTotal, 0) AS FLOAT) AS CtSubTotal,
                CAST(ISNULL(d.CtTotDesc, 0) AS FLOAT) AS CtTotDesc,
                CAST(ISNULL(d.CtTotLinea, 0) AS FLOAT) AS CtTotLinea,
                CAST(ISNULL(d.PorcIncidenciaKit, 0) AS FLOAT) AS PorcIncidenciaKit
             FROM [PRODIN].[softland].[nwdetcot] d
             WHERE d.CotNum = ?
             ORDER BY d.CtLinea ASC",
            [$cotNum]
        );

        return [
            'ok' => true,
            'cotizacion' => array_merge($this->mapRow($header), [
                'detalle' => array_map(static function (array $row): array {
                    return [
                        'CotNum' => (int)($row['CotNum'] ?? 0),
                        'CtLinea' => (int)($row['CtLinea'] ?? 0),
                        'CodProd' => trim((string)($row['CodProd'] ?? '')),
                        'DetProd' => trim((string)($row['DetProd'] ?? '')),
                        'CodUMed' => trim((string)($row['CodUMed'] ?? '')),
                        'CtCant' => (float)($row['CtCant'] ?? 0),
                        'CtPrecio' => (float)($row['CtPrecio'] ?? 0),
                        'CtSubTotal' => (float)($row['CtSubTotal'] ?? 0),
                        'CtTotDesc' => (float)($row['CtTotDesc'] ?? 0),
                        'CtTotLinea' => (float)($row['CtTotLinea'] ?? 0),
                        'PorcIncidenciaKit' => (float)($row['PorcIncidenciaKit'] ?? 0),
                    ];
                }, $detalle),
            ]),
        ];
    }
}
