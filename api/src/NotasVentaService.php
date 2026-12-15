<?php
declare(strict_types=1);

final class NotasVentaService
{
    use SharedServiceHelpers;

    private const ESTADOS = ['A'=>'Aprobada', 'C'=>'Concluida', 'N'=>'Nula', 'P'=>'Pendiente'];
    private const NETO = 'COALESCE(n.nvNetoExento, 0) + COALESCE(n.nvNetoAfecto, 0)';
    private const ORDEN = ['numero'=>'n.NVNumero', 'fecha'=>'n.nvFem', 'clienteCod'=>'n.CodAux',
        'cliente'=>'a.NomAux', 'vendedor'=>'n.VenCod', 'estado'=>'n.nvEstado', 'neto'=>self::NETO];
    private const BASE = ' FROM [PRODIN].[softland].[nw_nventa] n';
    private const FROM = self::BASE . '
        LEFT JOIN [PRODIN].[softland].[cwtauxi] a ON LTRIM(RTRIM(a.CodAux)) = LTRIM(RTRIM(n.CodAux))
        LEFT JOIN [PRODIN].[softland].[cwtvend] v ON LTRIM(RTRIM(v.VenCod)) = LTRIM(RTRIM(n.VenCod))';
    private const HEADER = 'n.NVNumero, CONVERT(varchar(10), n.nvFem, 23) AS fecha,
        n.CodAux, a.NomAux AS cliente, n.VenCod, v.VenDes AS vendedor, n.nvEstado AS estado,
        ' . self::NETO . ' AS neto, n.nvMonto AS total';

    public function __construct(private Database $db)
    {
    }

    public function route(array $actor, string $method, string $path, array $query): array
    {
        if ($method !== 'GET') throw new RuntimeException('Ruta de notas de venta no encontrada.', 404);
        $actor = VentasPropiasAccess::autorizar($actor, [VentasPropiasAccess::NOTAS_VENTA]);
        $id = $this->currentUserIdFromPayload($actor);
        $area = mb_strtolower(trim((string)($actor['area'] ?? '')));
        $area = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $area) ?: $area;
        $global = !VentasPropiasAccess::esJefatura($actor)
            && ((bool)($actor['is_admin'] ?? false) || in_array($area, ['gerencia','admin','administracion'], true));
        if (!$global && !VentasPropiasAccess::tienePermisoVentas($actor, [VentasPropiasAccess::NOTAS_VENTA])) {
            throw new RuntimeException('Sin acceso a Notas de Venta.', 403);
        }
        $codes = $global ? null : array_values(array_unique(array_column(
            VentasPropiasAccess::relacionesPropias(['vendedores'=>$this->vendorRelationsFromUserId($id)]), 'cod_vendedor')));
        return $this->consultar($path, $query, $codes);
    }

    public function consultarConCodigos(string $path, array $query, array $codes): array
    {
        return $this->consultar($path, $query, $codes);
    }

    private function consultar(string $path, array $query, ?array $codes): array
    {
        $codes = $codes === null ? null : $this->normalizeVendorCodes($codes);
        if (preg_match('#^/detalle/([0-9]+)$#D', $path, $match)) {
            return $this->detalle($this->numero($match[1]), $codes);
        }
        if ($path === '/clientes') {
            return $this->clientes($query['q'] ?? null, $codes);
        }
        if (!in_array($path, ['/', '/resumen', '/filtros'], true)) {
            throw new RuntimeException('Ruta de notas de venta no encontrada.', 404);
        }
        $dates = $this->fechas($query);
        if ($path === '/filtros') {
            [$where,$params] = $this->filtrosSql($codes, [], $dates);
            $rows = $this->rows('SELECT LTRIM(RTRIM(n.VenCod)) AS codigo, MAX(CONVERT(varchar(250),v.VenDes)) AS nombre'
                . self::FROM . " WHERE $where AND LTRIM(RTRIM(n.VenCod)) <> '' GROUP BY LTRIM(RTRIM(n.VenCod)) ORDER BY codigo", $params);
            return ['ok'=>true, 'vendedores'=>$rows, 'estados'=>self::ESTADOS];
        }
        if ($path === '/resumen') {
            [$where,$params] = $this->filtrosSql($codes, $query, []);
            $rows = $this->rows("SELECT COUNT(*) AS cantidad,
                COUNT(CASE WHEN n.nvFem >= ? AND n.nvFem < ? THEN 1 END) AS cantidadPeriodo,
                COALESCE(SUM(CASE WHEN n.nvFem >= ? AND n.nvFem < ?
                    THEN COALESCE(n.nvNetoExento,0) + COALESCE(n.nvNetoAfecto,0) ELSE 0 END),0) AS netoPeriodo"
                . self::BASE . " WHERE $where", [...$dates,...$dates,...$params]);
            return ['ok'=>true] + $rows[0];
        }
        [$where,$params] = $this->filtrosSql($codes, $query, $dates);
        $page = max(1, min(1000000, (int)($query['page'] ?? 1)));
        $limit = max(1, min(100, (int)($query['limit'] ?? 20)));
        $total = (int)$this->rows('SELECT COUNT(*) AS cantidad' . self::BASE . " WHERE $where", $params)[0]['cantidad'];
        $orden = $this->ordenSql($query);
        $rows = $this->rows('SELECT ' . self::HEADER . self::FROM
            . " WHERE $where ORDER BY $orden OFFSET ? ROWS FETCH NEXT ? ROWS ONLY",
            [...$params, ($page-1)*$limit, $limit]);
        return ['ok'=>true, 'notas'=>$rows, 'total'=>$total, 'page'=>$page, 'limit'=>$limit];
    }

    private function ordenSql(array $query): string
    {
        $key = $query['orden'] ?? 'fecha';
        $direction = $query['direccion'] ?? 'desc';
        if (!is_string($key) || !isset(self::ORDEN[$key]) || !is_string($direction)
            || !in_array(strtoupper($direction), ['ASC','DESC'], true)) {
            return 'n.nvFem DESC, n.NVNumero DESC';
        }
        return self::ORDEN[$key] . ' ' . strtoupper($direction) . ($key === 'numero' ? '' : ', n.NVNumero DESC');
    }

    private function clientes(mixed $query, ?array $codes): array
    {
        $search = is_string($query) ? trim($query) : '';
        if (mb_strlen($search) < 2 || mb_strlen($search) > 250) {
            return ['ok'=>true, 'clientes'=>[]];
        }
        [$where,$params] = $this->filtrosSql($codes, [], []);
        $like = $this->textoLike($search);
        $rows = $this->rows("SELECT DISTINCT TOP (15) LTRIM(RTRIM(n.CodAux)) AS codigo,
            CONVERT(varchar(250), a.NomAux) AS nombre" . self::BASE . "
            INNER JOIN [PRODIN].[softland].[cwtauxi] a ON LTRIM(RTRIM(a.CodAux)) = LTRIM(RTRIM(n.CodAux))
            WHERE $where AND (n.CodAux LIKE ? ESCAPE '\\' OR a.NomAux LIKE ? ESCAPE '\\')
            ORDER BY nombre, codigo", [...$params, $like, $like]);
        return ['ok'=>true, 'clientes'=>$rows];
    }

    private function textoLike(string $value): string
    {
        return '%' . strtr($value, ['\\'=>'\\\\', '%'=>'\\%', '_'=>'\\_', '['=>'\\[']) . '%';
    }

    private function fechas(array $query): array
    {
        $hoy = new DateTimeImmutable('today', new DateTimeZone('America/Santiago'));
        $desde = $query['desde'] ?? $hoy->format('Y-m-01');
        $hasta = $query['hasta'] ?? $hoy->format('Y-m-d');
        foreach ([$desde, $hasta] as $date) {
            $parsed = is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date)
                ? DateTimeImmutable::createFromFormat('!Y-m-d', $date) : false;
            if (!$parsed || $parsed->format('Y-m-d') !== $date || $date < '1753-01-01' || $date >= '9999-12-31') {
                throw new RuntimeException('Fecha inválida. Use AAAA-MM-DD.', 422);
            }
        }
        if ($desde > $hasta) throw new RuntimeException('Desde debe ser anterior o igual a Hasta.', 422);
        return [$desde, (new DateTimeImmutable($hasta))->modify('+1 day')->format('Y-m-d')];
    }

    private function numero(string $value): int
    {
        $numero = filter_var(ltrim($value, '0'), FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
        if ($numero === false) throw new RuntimeException('Número de Nota de Venta inválido.', 422);
        return $numero;
    }

    private function filtrosSql(?array $codes, array $query, array $dates): array
    {
        $where = ['1=1'];
        $params = [];
        $vendor = trim((string)($query['vendedor'] ?? ''));
        if ($vendor !== '') {
            $vendor = Security::validate_cod_vendedor($vendor);
            if ($codes !== null && !in_array($vendor,$codes,true)) throw new RuntimeException('Vendedor fuera de su alcance.', 403);
            $codes = [$vendor];
        }
        if ($codes !== null) {
            $where[] = $codes ? 'LTRIM(RTRIM(n.VenCod)) IN (' . implode(',',array_fill(0,count($codes),'?')) . ')' : '1=0';
            $params = $codes;
        }
        if ($dates) {
            $where[] = 'n.nvFem >= ? AND n.nvFem < ?';
            array_push($params,...$dates);
        }
        $states = $this->estadosFiltro($query);
        if ($states !== null) {
            $where[] = $states ? 'n.nvEstado IN (' . implode(',', array_fill(0, count($states), '?')) . ')' : '1=0';
            array_push($params, ...$states);
        }
        $client = trim((string)($query['cliente'] ?? ''));
        $clientCode = trim((string)($query['clienteCod'] ?? ''));
        if ($clientCode !== '') {
            $where[] = 'LTRIM(RTRIM(n.CodAux)) = ?';
            $params[] = $clientCode;
        } elseif ($client !== '') {
            $like = $this->textoLike($client);
            $where[] = "(n.CodAux LIKE ? ESCAPE '\\' OR EXISTS (
                SELECT 1 FROM [PRODIN].[softland].[cwtauxi] aux
                WHERE LTRIM(RTRIM(aux.CodAux)) = LTRIM(RTRIM(n.CodAux)) AND aux.NomAux LIKE ? ESCAPE '\\'))";
            array_push($params,$like,$like);
        }
        $number = trim((string)($query['numero'] ?? ''));
        if ($number !== '') {
            $where[] = 'n.NVNumero = ?';
            $params[] = $this->numero($number);
        }
        return [implode(' AND ', $where), $params];
    }

    private function estadosFiltro(array $query): ?array
    {
        $multiple = array_key_exists('estados', $query);
        $value = $multiple ? $query['estados'] : ($query['estado'] ?? '');
        if (!is_string($value)) throw new RuntimeException('Estado de Nota de Venta inválido.', 422);
        if (trim($value) === '') return $multiple ? [] : null;

        $states = [];
        foreach ($multiple ? explode(',', $value) : [$value] as $raw) {
            $state = strtoupper(trim($raw));
            if (!isset(self::ESTADOS[$state])) throw new RuntimeException('Estado de Nota de Venta inválido.', 422);
            $states[$state] = true;
        }
        return array_keys($states);
    }

    private function detalle(int $numero, ?array $codes): array
    {
        [$where,$params] = $this->filtrosSql($codes, ['numero'=>(string)$numero], []);
        $rows = $this->rows('SELECT ' . self::HEADER . ', n.CotNum, n.NumOC,
            CONVERT(varchar(10),n.nvFeEnt,23) AS fechaEntrega, n.NomCon, n.CodBode,
            n.nvObser, n.nvNetoExento, n.nvNetoAfecto'
            . self::FROM . " WHERE $where", $params);
        if (!$rows) throw new RuntimeException('Nota de Venta no encontrada.', 404);
        $detail = $this->rows("SELECT d.nvLinea, d.CodProd,
            COALESCE(NULLIF(LTRIM(RTRIM(CONVERT(varchar(max),d.DetProd))),''), CONVERT(varchar(max),p.DesProd)) AS producto,
            d.CodUMed, d.nvCant, d.nvPrecio, d.nvSubTotal, d.nvTotDesc, d.nvTotLinea,
            CONVERT(varchar(10),d.nvFecCompr,23) AS fechaCompromiso
            FROM [PRODIN].[softland].[nw_detnv] d
            INNER JOIN [PRODIN].[softland].[nw_nventa] n ON n.NVNumero=d.NVNumero
            LEFT JOIN [PRODIN].[softland].[iw_tprod] p ON LTRIM(RTRIM(p.CodProd))=LTRIM(RTRIM(d.CodProd))
            WHERE $where ORDER BY d.nvLinea", $params);
        $documents = $this->rows("SELECT g.Tipo AS tipo, g.Folio AS folio,
            CONVERT(varchar(10), g.Fecha, 23) AS fecha, g.NroInt AS nroInterno
            FROM [PRODIN].[softland].[iw_gsaen] g
            WHERE g.NVNumero = ? AND g.Estado = 'V' AND g.Tipo IN ('S', 'F')
            ORDER BY g.Fecha, g.Folio, g.NroInt", [$numero]);
        $guias = $facturas = [];
        foreach ($documents as $document) {
            $type = $document['tipo'];
            unset($document['tipo']);
            if ($type === 'S') $guias[] = $document;
            else $facturas[] = $document;
        }
        return ['ok'=>true, 'nota'=>$rows[0], 'detalle'=>$detail, 'guias'=>$guias, 'facturas'=>$facturas];
    }

    private function rows(string $sql, array $params): array
    {
        $stmt = $this->softland()->prepare($sql);
        foreach ($params as $index=>$value) $stmt->bindValue($index+1, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}
