<?php
declare(strict_types=1);
require_once __DIR__ . '/ConcursoReglasMeta.php';
require_once __DIR__ . '/ClienteClasificacionEfectivaService.php';
require_once __DIR__ . '/VentaDiferidaAtribucion.php';

final class AnalyticsService
{
    use SharedServiceHelpers;

    private ?string $quoteVendorField = null;
    private array $concursoDiagnosticosOverride = [];
    private array $concursoTrazabilidadOverride = [];

    /** Solo para diagnóstico administrativo y congelación; nunca se agrega a respuestas del vendedor. */
    public function concursoOverrideDiagnosticos(): array { return $this->concursoDiagnosticosOverride; }
    public function concursoOverrideTrazabilidad(): array { return $this->concursoTrazabilidadOverride; }

    public function __construct(
        private Database $db,
        private ?ClienteClasificacionOverrideService $overridesCartera = null,
        private ?VentaDiferidaAtribucion $ventasDiferidas = null
    )
    {
    }

    public function fuenteVentaComercial(string $sql, bool $corporativo = true): string
    {
        return $this->ventasDiferidas?->sql($sql,$corporativo) ?? $sql;
    }

    public function fuenteHistoriaComercial(string $sql): string
    {
        return $this->ventasDiferidas?->historia($sql) ?? $sql;
    }

    public function asignacionesComerciales(array $rows, ?string $desde, string $hasta, ?array $codes = null): array
    {
        return $this->ventasDiferidas?->asignaciones($rows,$desde,$hasta,$codes) ?? $rows;
    }

    public function ventaDiferidaDocumento(array $doc): ?array
    {
        return $this->ventasDiferidas?->documento((int)$doc['NroInt'],$doc['tipo']);
    }

    public function ventaDiferidaClasificacion(array $doc, int $userId): ?array
    {
        return $this->ventasDiferidas?->clasificacion($doc,$userId,$this->clasificarFacturaDiferida(...));
    }

    public function clasificarFacturaDiferida(array $doc, array $compartidos): array
    {
        $fecha = new DateTimeImmutable($doc['fecha_original']);
        $codaux = $doc['codaux'];
        $primera = $this->firstPurchasesByRut([$codaux])[$codaux] ?? null;
        $stmt = $this->softland()->prepare("SELECT MAX(CONVERT(varchar(10), h.Fecha, 23))
            FROM {$this->fuenteHistoriaComercial('[PRODIN].[softland].[iw_gsaen]')} h
            WHERE h.Tipo='F' AND h.Estado<>'A' AND h.CodAux=? AND h.Fecha<?");
        $stmt->execute([$codaux,$doc['fecha_original']]);
        $anterior = $stmt->fetchColumn();
        if (isset($doc['clasificaciones_json'])) {
            $participants = array_keys(json_decode($doc['clasificaciones_json'],true,512,JSON_THROW_ON_ERROR));
            if (!$participants) return [];
            $in = implode(',',array_fill(0,count($participants),'?'));
            $users = $this->db->fetchAll("SELECT id,nombre,area FROM usuario WHERE id IN ($in)",$participants);
        } else {
            $codes = array_values(array_unique([$doc['vendedor_codigo'],...$compartidos]));
            $in = implode(',',array_fill(0,count($codes),'?'));
            $users = $this->db->fetchAll("SELECT DISTINCT u.id,u.nombre,u.area,TRIM(v.cod_vendedor) AS codigo
                FROM usuario u JOIN usuario_vendedor v ON v.usuario_id=u.id WHERE u.is_active=1 AND TRIM(v.cod_vendedor) IN ($in)",$codes);
            if (!in_array($doc['vendedor_codigo'],array_column($users,'codigo'),true)) {
                throw new RuntimeException('El vendedor original no tiene una cuenta activa asociada.',422);
            }
        }
        $default = (int)ConcursoReglasMeta::load()['clientesRecuperados']['diasMinimosSinCompra'];
        $out = [];
        foreach ($users as $user) {
            $first = !empty($primera['FechaPrimeraRut']) ? new DateTimeImmutable($primera['FechaPrimeraRut']) : null;
            $previous = $anterior ? new DateTimeImmutable($anterior) : null;
            $record = ['usuario_id'=>(int)$user['id'],'vendedor'=>$user['nombre'],'ultima_compra'=>$anterior ?: null];
            foreach (['cartera'=>$this->carteraDaysForArea($user['area'])['recuperacion'],
                'concurso'=>$this->concursoRecoveredDaysForArea($user['area'],$default)] as $channel=>$days) {
                $event = $this->clasificarClienteCartera($first,$previous,$fecha,$fecha,$fecha,$days);
                $isFirstDocument = (int)($primera['NroInt'] ?? 0) === (int)$doc['nroint'];
                $record[$channel] = $event['nuevo'] && $isFirstDocument ? 'nuevos' : ($event['recuperado'] ? 'recuperados' : 'ninguno');
                $record['dias'] = $event['diasInactividad'];
            }
            $out[$user['id']] = $record;
        }
        return $out;
    }

    /** Lectura en bloque para Administración; reutiliza la hidratación comercial compartida. */
    public function concursoPromediosFuente(string $desdePeriodo, string $hastaPeriodo, bool $productos = false): array
    {
        if (!preg_match('/^2026-(0[1-9]|1[0-2])$/', $desdePeriodo) || !preg_match('/^2026-(0[1-9]|1[0-2])$/', $hastaPeriodo)) {
            throw new RuntimeException('Solo se permiten períodos correspondientes al año 2026.', 400);
        }
        if ($desdePeriodo > $hastaPeriodo) throw new RuntimeException('El período Hasta no puede ser anterior al período Desde.', 400);
        $relations = $this->db->fetchAll(
            'SELECT u.id AS usuarioId, u.codigo AS codigoPrincipal, u.nombre AS vendedor,
                    uv.cod_vendedor AS codigoAsociado, uv.tipo
             FROM usuario u INNER JOIN usuario_vendedor uv ON uv.usuario_id = u.id
             WHERE u.is_active = 1 ORDER BY u.nombre, u.id, uv.cod_vendedor'
        );
        $catalog = $this->fetchCategoriaCatalogo();
        $codes = array_column($relations, 'codigoAsociado');
        $assignments = [];
        $deferredKeys = [];
        foreach (range((int)substr($desdePeriodo, 5), (int)substr($hastaPeriodo, 5)) as $month) {
            foreach ($this->fetchSharedAssignments($codes, $month, 2026) as $assignment) {
                $assignment['mes'] = $month;
                $assignment['origenClave'] = $this->sharedCodeKey($assignment['codVendedorOrigen']);
                $assignment['destinoClave'] = $this->sharedCodeKey($assignment['codVendedorDestino']);
                $assignment['documentoClave'] = $month . '|' . $assignment['origenClave'] . '|' . $this->sharedFolioKey($assignment['folio']);
                if (isset($assignment['nroint_diferido'])) {
                    $identity = $assignment['tipoDocumento'] . '|' . $assignment['nroint_diferido'];
                    $assignment['documentoClave'] .= '|' . $identity;
                    $deferredKeys[$identity] = true;
                }
                $assignments[] = $assignment;
            }
        }
        foreach ($relations as &$relation) {
            $relation['claveCompartida'] = $this->sharedCodeKey($relation['codigoAsociado']);
        }
        unset($relation);
        $desde = (new DateTimeImmutable($desdePeriodo . '-01'))->format('Ymd');
        $hasta = (new DateTimeImmutable($hastaPeriodo . '-01'))->modify('+1 month')->format('Ymd');
        $amount = $this->commercialAmountSql('h.Tipo', 'm.TotLinea');
        // Separar SA- solo en noviembre/diciembre 2026, según el período de cada fila.
        // Fuera de esos meses se conserva también la agrupación/redondeo histórico.
        // SQL Server LTRIM/RTRIM solo quita espacios. Convertir los otros blancos
        // de trim() a espacios conserva la prueba del prefijo, sin concatenar letras.
        $saCode = 'm.CodProd';
        foreach ([9,10,11,13] as $blank) $saCode = "REPLACE($saCode, CHAR($blank), ' ')";
        $saCode = "UPPER(LTRIM(RTRIM($saCode)))";
        $saGroup = "CASE WHEN h.Fecha >= '20261101' AND h.Fecha < '20270101'
            AND $saCode LIKE 'SA-%' THEN 1 ELSE 0 END";
        $productSelect = $productos ? ', RTRIM(m.CodProd) AS codigoProducto, MAX(CONVERT(varchar(250), t.DesProd)) AS producto, SUM(m.CantFacturada) AS cantidad' : '';
        $productGroup = $productos ? ', m.CodProd' : '';
        $stmt = $this->softland()->prepare(
            "SELECT h.NroInt AS documentoId, h.Tipo AS tipo, h.Folio AS folio,
                    CONVERT(varchar(10), h.Fecha, 120) AS fecha,
                    RTRIM(h.CodAux) AS clienteCodigo, MAX(CONVERT(varchar(250), h.NomAux)) AS cliente,
                    RTRIM(h.CodVendedor) AS codigoVendedor,
                    LTRIM(RTRIM(COALESCE(t.CtaVentas, ''))) AS cuentaCategoria,
                    $saGroup AS grupoPrefijoSA, MIN(LTRIM(RTRIM(m.CodProd))) AS codigoProductoClasificacion,
                    SUM(CONVERT(decimal(38,6), $amount)) AS original $productSelect
             FROM {$this->fuenteVentaComercial('[PRODIN].[softland].[iw_gsaen]',false)} h
             INNER JOIN {$this->fuenteVentaComercial('[PRODIN].[softland].[iw_gmovi]',false)} m ON m.NroInt = h.NroInt AND m.Tipo = h.Tipo
             INNER JOIN {$this->fuenteVentaComercial('[PRODIN].[softland].[iw_tprod]',false)} t ON t.CodProd = m.CodProd
             WHERE h.Fecha >= ? AND h.Fecha < ? AND h.Tipo IN ('F','N','D') AND h.Estado <> 'A'
             GROUP BY h.NroInt, h.Tipo, h.Folio, h.Fecha, h.CodAux, h.CodVendedor, t.CtaVentas, $saGroup $productGroup
             ORDER BY h.Fecha, h.NroInt, h.Tipo, t.CtaVentas $productGroup"
        );
        $stmt->execute([$desde, $hasta]);
        $rows = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $row['mes'] = (int)substr($row['fecha'], 5, 2);
            $row['documentoClave'] = $row['mes'] . '|' . $this->sharedCodeKey($row['codigoVendedor']) . '|' . $this->sharedFolioKey($row['folio']);
            $identity = $row['tipo'] . '|' . $row['documentoId'];
            if (isset($deferredKeys[$identity])) $row['documentoClave'] .= '|' . $identity;
            if (!$productos) {
                $rows[] = $row;
                continue;
            }
            // Conserva el nivel de agregación y redondeo del cálculo principal.
            $groupKey = json_encode([$row['documentoId'], $row['tipo'], $row['fecha'], $row['codigoVendedor'], $row['cuentaCategoria'], $row['grupoPrefijoSA']]);
            if (!isset($rows[$groupKey])) $rows[$groupKey] = array_merge($row, ['original' => 0.0, 'productos' => []]);
            $rows[$groupKey]['original'] += (float)$row['original'];
            $rows[$groupKey]['productos'][] = ['codigoProducto' => $row['codigoProducto'], 'producto' => $row['producto'], 'cantidad' => (float)$row['cantidad'], 'original' => (float)$row['original']];
        }
        return ['relaciones' => $relations, 'catalogo' => $catalog['mapa'], 'asignaciones' => $assignments, 'ventas' => $rows];
    }

    public function dashboardForUser(int $userId, array $query): array
    {
        $payload = ['sub' => $userId];
        $resumen = $this->resumen($payload, $query);
        $evolucion = $this->evolucion($payload, $query);
        $vendedores = $this->vendedores($payload, $query, true);
        $vendedores['vendedores'] = $this->completarCodigosVendedor($userId, $vendedores['vendedores'] ?? []);
        $periodo = $this->monthYear($query);
        $codigos = $this->normalizeVendorCodes($this->getVendorCodes($userId));
        $asignacionesCompartidas = $this->fetchSharedAssignments($codigos, $periodo['mes'], $periodo['anio']);
        $productosCompartidos = $this->sharedProductCategories($asignacionesCompartidas, $periodo['mes'], $periodo['anio']);
        $categorias = $this->sharedCategoryDistribution(
            $codigos,
            $periodo['mes'],
            $periodo['anio'],
            $asignacionesCompartidas,
            $productosCompartidos,
            $this->vendorCodeTypeMapFromUserId($userId)
        );
        $totalCategorias = array_sum(array_column($categorias, 'total'));
        $ventasCompartidas = $this->sharedSalesOriginSummary($codigos, $asignacionesCompartidas, $productosCompartidos);
        $clientes = $this->clientesResumen($payload, $query);
        $cartera = $this->carteraForUser($userId, $query);
        $clientesNuevosCalendario = $this->clientesNuevosCalendarioForUser($userId, $query);
        $cotizaciones = $this->cotizacionesResumenForUser($userId, $query);
        $guiasPendientes = $this->pendingGuidesForUser($codigos, $periodo['mes'], $periodo['anio']);

        return [
            'ok' => true,
            'resumen' => $resumen,
            'evolucion' => $evolucion['evolucion'] ?? [],
            'vendedores' => $vendedores['vendedores'] ?? [],
            'totales' => $vendedores['totales'] ?? [
                'totalVentasCobrado' => 0,
                'ventaRealLista' => 0,
                'pctDescuento' => 0,
            ],
            'categorias' => $categorias,
            'totalCategorias' => $totalCategorias,
            'ventasCompartidas' => $ventasCompartidas,
            'clientes' => $clientes,
            'cartera' => $cartera,
            'clientesNuevosCalendario' => $clientesNuevosCalendario,
            'cotizaciones' => $cotizaciones,
            'guiasPendientes' => $guiasPendientes,
        ];
    }

    private function pendingGuidesForUser(array $vendorCodes, int $month, int $year): array
    {
        return $this->pendingGuides($month, $year, $vendorCodes);
    }

    public function pendingGuidesGlobal(int $month, int $year): array
    {
        return $this->pendingGuides($month, $year);
    }

    private function pendingGuides(int $month, int $year, ?array $vendorCodes = null): array
    {
        $codes = $vendorCodes === null ? null : $this->normalizeVendorCodes($vendorCodes);
        if ($codes === []) {
            return ['total' => 0, 'folios' => 0];
        }

        $start = new DateTimeImmutable($this->monthStart($year, $month));
        $vendorFilter = '';
        if ($codes !== null) {
            $placeholders = implode(',', array_fill(0, count($codes), '?'));
            $vendorFilter = "\n               AND LTRIM(RTRIM(enc.CodVendedor)) IN ($placeholders)";
        }
        $stmt = $this->softland()->prepare(
            "SELECT
                COALESCE(SUM(CONVERT(decimal(38, 2), enc.SubTotal)), 0) AS totalPendiente,
                COUNT(DISTINCT enc.Folio) AS cantidadFolios
             FROM [PRODIN].[softland].[iw_gsaen] enc
             WHERE enc.Fecha >= ?
               AND enc.Fecha < ?
               AND enc.Concepto = ?
               AND enc.Tipo = ?
               AND enc.Factura = ?
               AND enc.Estado = ?$vendorFilter"
        );
        $params = [
            $start->format('Y-m-d'),
            $start->modify('first day of next month')->format('Y-m-d'),
            '01',
            'S',
            0,
            'V',
        ];
        $stmt->execute($codes === null ? $params : array_merge($params, $codes));
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

        return [
            'total' => (int)round((float)($row['totalPendiente'] ?? 0)),
            'folios' => (int)($row['cantidadFolios'] ?? 0),
        ];
    }

    public function pendingGuidesDetailForUser(int $userId, int $month, int $year): array
    {
        $codes = $this->normalizeVendorCodes($this->getVendorCodes($userId));
        return $this->pendingGuidesDetail($month, $year, $codes);
    }

    public function pendingGuidesDetailGlobal(int $month, int $year): array
    {
        return $this->pendingGuidesDetail($month, $year);
    }

    private function pendingGuidesDetail(int $month, int $year, ?array $vendorCodes = null): array
    {
        $codes = $vendorCodes === null ? null : $this->normalizeVendorCodes($vendorCodes);
        if ($codes === []) {
            return ['ok' => true, 'cantidad' => 0, 'monto' => 0, 'items' => []];
        }

        $start = new DateTimeImmutable($this->monthStart($year, $month));
        $vendorFilter = '';
        if ($codes !== null) {
            $placeholders = implode(',', array_fill(0, count($codes), '?'));
            $vendorFilter = "\n               AND LTRIM(RTRIM(enc.CodVendedor)) IN ($placeholders)";
        }
        $stmt = $this->softland()->prepare(
            "SELECT
                CONVERT(varchar(50), enc.Folio) AS numero,
                CONVERT(varchar(10), enc.Fecha, 23) AS fecha,
                LTRIM(RTRIM(CONVERT(varchar(50), enc.CodAux))) AS codigoCliente,
                LTRIM(RTRIM(aux.NomAux)) AS cliente,
                CONVERT(decimal(38, 2), enc.SubTotal) AS monto
             FROM [PRODIN].[softland].[iw_gsaen] enc
             LEFT JOIN [PRODIN].[softland].[cwtauxi] aux
                ON LTRIM(RTRIM(aux.CodAux)) = LTRIM(RTRIM(enc.CodAux))
             WHERE enc.Fecha >= ?
               AND enc.Fecha < ?
               AND enc.Concepto = ?
               AND enc.Tipo = ?
               AND enc.Factura = ?
               AND enc.Estado = ?$vendorFilter
             ORDER BY enc.Fecha DESC, enc.Folio DESC"
        );
        $params = [
            $start->format('Y-m-d'),
            $start->modify('first day of next month')->format('Y-m-d'),
            '01',
            'S',
            0,
            'V',
        ];
        $stmt->execute($codes === null ? $params : array_merge($params, $codes));
        $items = array_map(static function (array $row): array {
            $codigoCliente = trim((string)($row['codigoCliente'] ?? ''));
            $cliente = trim((string)($row['cliente'] ?? ''));
            return [
                'numero' => trim((string)($row['numero'] ?? '')),
                'fecha' => substr((string)($row['fecha'] ?? ''), 0, 10),
                'codigoCliente' => $codigoCliente,
                'cliente' => $cliente !== '' ? $cliente : $codigoCliente,
                'monto' => (float)($row['monto'] ?? 0),
            ];
        }, $stmt->fetchAll(PDO::FETCH_ASSOC));

        return [
            'ok' => true,
            'cantidad' => count(array_unique(array_column($items, 'numero'))),
            'monto' => (int)round(array_sum(array_column($items, 'monto'))),
            'items' => $items,
        ];
    }

    private function emptyNewClientsCalendar(int $selectedYear, array $codes, string $selectedCode = ''): array
    {
        $years = [];
        foreach ([$selectedYear - 1, $selectedYear] as $year) {
            $months = [];
            for ($month = 1; $month <= 12; $month++) {
                $months[] = ['mes' => $month, 'cantidad' => 0, 'monto' => 0];
            }
            $years[(string)$year] = [
                'anio' => $year,
                'meses' => $months,
                'totalCantidad' => 0,
                'totalMonto' => 0,
            ];
        }

        return [
            'anioAnterior' => $selectedYear - 1,
            'anioSeleccionado' => $selectedYear,
            'codigoSeleccionado' => $selectedCode,
            'codigos' => $codes,
            'anios' => array_values($years),
        ];
    }

    public static function newClientIdentitySql(string $rut, string $code): string
    {
        $normalized = "UPPER(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(CONVERT(varchar(80), $rut), ''), '.', ''), '-', ''), ' ', ''), CHAR(9), ''), CHAR(10), ''), CHAR(13), ''))";
        return "CASE WHEN $normalized <> '' THEN 'RUT:' + $normalized ELSE 'CODAUX:' + LTRIM(RTRIM($code)) END";
    }

    /** Historia global de nuevos; no altera el historial por CodAux de recuperados. */
    public static function newClientHistoryCtes(string $candidateSql): string
    {
        $identity = self::newClientIdentitySql('a.RutAux', 'a.CodAux');
        return "CodigosActuales AS ($candidateSql),
            Identidades AS (
                SELECT LTRIM(RTRIM(a.CodAux)) AS CodAux, $identity AS Identidad
                FROM [PRODIN].[softland].[cwtauxi] a
            ),
            IdentidadesActuales AS (
                SELECT DISTINCT c.CodAux, COALESCE(i.Identidad, 'CODAUX:' + c.CodAux) AS Identidad
                FROM CodigosActuales c LEFT JOIN Identidades i ON i.CodAux = c.CodAux
            ),
            ComprasRut AS (
                SELECT COALESCE(i.Identidad, 'CODAUX:' + LTRIM(RTRIM(h.CodAux))) AS Identidad,
                    LTRIM(RTRIM(h.CodAux)) AS CodAux, LTRIM(RTRIM(h.CodVendedor)) AS Vendedor,
                    h.Fecha, h.NroInt, h.Folio,
                    ROW_NUMBER() OVER (
                        PARTITION BY COALESCE(i.Identidad, 'CODAUX:' + LTRIM(RTRIM(h.CodAux)))
                        ORDER BY h.Fecha, h.NroInt, h.Folio, h.CodAux, h.CodVendedor
                    ) AS Orden
                FROM [PRODIN].[softland].[iw_gsaen] h
                LEFT JOIN Identidades i ON i.CodAux = LTRIM(RTRIM(h.CodAux))
                INNER JOIN (SELECT DISTINCT Identidad FROM IdentidadesActuales) buscados
                    ON buscados.Identidad = COALESCE(i.Identidad, 'CODAUX:' + LTRIM(RTRIM(h.CodAux)))
                WHERE h.Tipo = 'F' AND h.Estado <> 'A'
            ),
            PrimerasComprasRut AS (SELECT * FROM ComprasRut WHERE Orden = 1)";
    }

    private function concursoDetailClientScope(string $clientCode): array
    {
        $identitySql = self::newClientIdentitySql('a.RutAux', 'a.CodAux');
        $stmt = $this->softland()->prepare("SELECT $identitySql AS Identidad
            FROM [PRODIN].[softland].[cwtauxi] a WHERE a.CodAux = ?");
        $stmt->execute([$clientCode]);
        $identity = ($stmt->fetch(PDO::FETCH_ASSOC) ?: [])['Identidad'] ?? 'CODAUX:' . $clientCode;
        $codes = [$clientCode];
        if (str_starts_with($identity, 'RUT:')) {
            $stmt = $this->softland()->prepare("SELECT LTRIM(RTRIM(a.CodAux)) AS CodAux
                FROM [PRODIN].[softland].[cwtauxi] a WHERE $identitySql = ?");
            $stmt->execute([$identity]);
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) $codes[] = trim((string)$row['CodAux']);
        }
        return ['identity' => $identity, 'codes' => array_values(array_unique($codes))];
    }

    public function firstPurchasesByRut(array $clientCodes, ?string $resolvedIdentity = null): array
    {
        if (!$clientCodes) return [];
        if ($resolvedIdentity !== null) {
            $placeholders = implode(',', array_fill(0, count($clientCodes), '?'));
            $stmt = $this->softland()->prepare("SELECT TOP 1 LTRIM(RTRIM(h.CodAux)) AS CodAuxPrimero,
                CONVERT(varchar(10), h.Fecha, 23) AS FechaPrimeraRut,
                LTRIM(RTRIM(h.CodVendedor)) AS Vendedor, h.NroInt, h.Folio
                FROM {$this->fuenteHistoriaComercial('[PRODIN].[softland].[iw_gsaen]')} h
                WHERE h.CodAux IN ($placeholders) AND h.Tipo = 'F' AND h.Estado <> 'A'
                ORDER BY h.Fecha, h.NroInt, h.Folio, h.CodAux, h.CodVendedor");
            $stmt->execute(array_map('strval', array_values($clientCodes)));
            $first = $stmt->fetch(PDO::FETCH_ASSOC);
            $firsts = [];
            if ($first) foreach ($clientCodes as $code) $firsts[$code] = array_replace($first,
                ['CodAux' => (string)$code, 'Identidad' => $resolvedIdentity]);
            return $firsts;
        }
        if (count($clientCodes) > 1000) {
            $firsts = [];
            foreach (array_chunk($clientCodes, 1000) as $lote) $firsts += $this->firstPurchasesByRut($lote);
            return $firsts;
        }
        $values = implode(',', array_fill(0, count($clientCodes), '(?)'));
        $ctes = self::newClientHistoryCtes("SELECT CONVERT(varchar(80), CodAux) AS CodAux FROM (VALUES $values) c(CodAux)");
        $ctes = $this->fuenteHistoriaComercial($ctes);
        $stmt = $this->softland()->prepare("WITH $ctes
            SELECT ca.CodAux, ca.Identidad, CONVERT(varchar(10), p.Fecha, 23) AS FechaPrimeraRut,
                p.CodAux AS CodAuxPrimero, p.Vendedor, p.NroInt, p.Folio
            FROM IdentidadesActuales ca LEFT JOIN PrimerasComprasRut p ON p.Identidad = ca.Identidad");
        $stmt->execute(array_map('strval', array_values($clientCodes)));
        $firsts = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) $firsts[trim((string)$row['CodAux'])] = $row;
        return $firsts;
    }

    /** Clasificación comercial efectiva y venta calificadora. Concurso usa el mes completo. */
    public function concursoClientes(array $relations, int $mes, ?int $detailUser = null, ?string $clientCode = null, bool $includeFolios = false, bool $allDetails = false,
        ?array $rango = null, int $anio = 2026, ?array &$primerasCompras = null): array
    {
        $this->concursoDiagnosticosOverride = $this->concursoTrazabilidadOverride = [];
        if ($mes < 1 || $mes > 12) throw new RuntimeException('Mes inválido.', 400);
        $parameters = ConcursoReglasMeta::load();
        $newRules = $parameters['clientesNuevos'];
        $recoveredRules = $parameters['clientesRecuperados'];
        $periodo = sprintf('%04d-%02d', $anio, $mes);
        [$desde, $hasta] = $rango ?? [$periodo.'-01', (new DateTimeImmutable($periodo.'-01'))->modify('+1 month')->format('Y-m-d')];
        $owners = $types = $summary = $recoveredDaysByUser = [];
        $defaultRecoveredDays = (int)$recoveredRules['diasMinimosSinCompra'];
        foreach ($relations as $relation) {
            $id = (int)$relation['usuarioId'];
            $code = $this->sharedCodeKey($relation['codigoAsociado']);
            $owners[$code][$id] = true;
            $types[$id][$code] = strtoupper(trim((string)$relation['tipo']));
            $summary[$id] = ['clientesNuevos' => 0, 'puntosNuevos' => 0, 'clientesRecuperados' => 0, 'puntosRecuperados' => 0];
            $recoveredDaysByUser[$id] = max($recoveredDaysByUser[$id] ?? $defaultRecoveredDays,
                $this->concursoRecoveredDaysForArea((string)($relation['area'] ?? ''), $defaultRecoveredDays));
        }
        if (!$owners) return ['resumen' => [], 'clientes' => []];
        $overrides = $this->overridesCartera?->listar(['periodo' => $periodo, 'activo' => 1]) ?? [];
        if ($rango !== null) {
            $overrides = array_filter($overrides, static fn(array $fila): bool =>
                $fila['accion'] !== 'INCLUIR' || empty($fila['fecha_documento'])
                || ($fila['fecha_documento'] >= $desde && $fila['fecha_documento'] < $hasta));
        }

        $candidateSql = "SELECT DISTINCT CodAux FROM {$this->fuenteVentaComercial('[PRODIN].[softland].[iw_gsaen]',false)} ventas
            WHERE Tipo = 'F' AND Estado <> 'A' AND Fecha >= ? AND Fecha < ?";
        $candidateParams = [$desde, $hasta];
        $detailScope = $clientCode === null ? null : $this->concursoDetailClientScope($clientCode);
        if ($detailScope !== null) {
            $candidateSql .= ' AND CodAux IN (' . implode(',', array_fill(0, count($detailScope['codes']), '?')) . ')';
            $candidateParams = array_merge($candidateParams, $detailScope['codes']);
        }
        $params = array_merge($candidateParams, [$desde, $hasta]);
        $stmt = $this->softland()->prepare("WITH Candidatos AS ($candidateSql)
            SELECT LTRIM(RTRIM(h.CodAux)) AS clienteCodigo, MIN(CONVERT(varchar(10), h.Fecha, 23)) AS primera,
                MAX(CASE WHEN h.Fecha < ? THEN CONVERT(varchar(10), h.Fecha, 23) END) AS ultimaPrevia,
                MAX(RTRIM(COALESCE(cli.NomAux, h.NomAux, h.CodAux))) AS cliente
            FROM {$this->fuenteHistoriaComercial('[PRODIN].[softland].[iw_gsaen]')} h INNER JOIN Candidatos c ON c.CodAux = h.CodAux
            LEFT JOIN [PRODIN].[softland].[cwtauxi] cli ON cli.CodAux = h.CodAux
            WHERE h.Tipo = 'F' AND h.Estado <> 'A' AND h.Fecha < ?
            GROUP BY LTRIM(RTRIM(h.CodAux))");
        $stmt->execute($params);
        $clients = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) $clients[$row['clienteCodigo']] = $row;
        if (!$clients) {
            foreach ($overrides as $override) if ($override['accion'] === 'INCLUIR') $this->concursoVerificarInclusionSinCandidato($override, $desde, $hasta);
            return ['resumen' => $summary, 'clientes' => []];
        }
        if ($detailScope !== null) {
            $firstsByRut = $this->firstPurchasesByRut($detailScope['codes'], $detailScope['identity']);
        } elseif ($primerasCompras === null) {
            $firstsByRut = $this->firstPurchasesByRut(array_keys($clients));
        } else {
            // La primera compra por RUT usa todo el historial, sin depender del mes del Concurso.
            $faltantes = array_diff_key($clients, $primerasCompras);
            $consultadas = $this->firstPurchasesByRut(array_keys($faltantes));
            foreach ($faltantes as $codigo => $_) $primerasCompras[$codigo] = $consultadas[$codigo] ?? null;
            $firstsByRut = array_filter(array_intersect_key($primerasCompras, $clients));
        }
        $stmt = $this->softland()->prepare("WITH Candidatos AS ($candidateSql)
            SELECT DISTINCT LTRIM(RTRIM(a.CodAux)) AS clienteCodigo, LTRIM(RTRIM(a.VenCod)) AS vendedor
            FROM [PRODIN].[softland].[cwtauxven] a INNER JOIN Candidatos c ON c.CodAux = a.CodAux");
        $stmt->execute($candidateParams);
        $assigned = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            foreach ($owners[$this->sharedCodeKey($row['vendedor'])] ?? [] as $id => $_) $assigned[$id][$row['clienteCodigo']] = true;
        }
        // Histórico de compartidas en una consulta; mismos porcentajes acotados que fetchSharedAssignments.
        $shared = [];
        $sharedPeriodFilter = $detailScope === null ? '' : ' AND fecha >= ?';
        $sharedParams = $detailScope === null ? [$hasta] : [$hasta, $desde];
        $sharedRows = $this->db->fetchAll("SELECT folio, fecha, porcentaje, cod_vendedor_principal AS codVendedorOrigen,
            cod_vendedor_compartido AS codVendedorDestino FROM factura_compartida WHERE rol = 'compartido' AND fecha < ? $sharedPeriodFilter", $sharedParams);
        foreach ($this->asignacionesComerciales($sharedRows,$detailScope === null ? null : $desde,$hasta) as $row) {
            if (($row['tipoDocumento'] ?? 'F') !== 'F') continue;
            // Los dobles históricos devuelven los alias anteriores.
            $row['origen'] = $row['codVendedorOrigen'] ?? $row['origen'];
            $row['destino'] = $row['codVendedorDestino'] ?? $row['destino'];
            $key = substr((string)$row['fecha'], 0, 7) . '|' . $this->sharedCodeKey($row['origen']) . '|' . $this->sharedFolioKey($row['folio']);
            $shared[$key][] = $row;
        }
        // Todos los documentos de los clientes candidatos intervienen en la calificación
        // de los participantes, también al consultar el detalle de un solo vendedor.
        $expression = $this->commercialAmountSql('h.Tipo', 'm.TotLinea');
        // El histórico solo necesita fechas de compras positivas: no sumar todas sus líneas.
        // EXISTS conserva exactamente los mismos productos/documentos comerciales válidos.
        $stmt = $this->softland()->prepare("WITH Candidatos AS ($candidateSql)
            SELECT LTRIM(RTRIM(h.CodAux)) AS clienteCodigo, LTRIM(RTRIM(h.CodVendedor)) AS codigoVendedor,
                h.NroInt, h.Tipo AS tipo, h.Folio AS folio, CONVERT(varchar(10), h.Fecha, 23) AS fecha,
                SUM($expression) AS original
            FROM {$this->fuenteVentaComercial('[PRODIN].[softland].[iw_gsaen]',false)} h
            INNER JOIN Candidatos c ON c.CodAux = h.CodAux
            INNER JOIN {$this->fuenteVentaComercial('[PRODIN].[softland].[iw_gmovi]',false)} m ON m.NroInt = h.NroInt AND m.Tipo = h.Tipo
            INNER JOIN {$this->fuenteVentaComercial('[PRODIN].[softland].[iw_tprod]',false)} t ON t.CodProd = m.CodProd
            WHERE h.Tipo = 'F' AND h.Estado <> 'A' AND h.Fecha >= ? AND h.Fecha < ?
            GROUP BY h.CodAux, h.CodVendedor, h.NroInt, h.Tipo, h.Folio, CONVERT(varchar(10), h.Fecha, 23)");
        $documentParams = array_merge($candidateParams, [$desde, $hasta]);
        $stmt->execute($documentParams);
        $monthly = $qualificationDocs = $deferred = [];
        while ($doc = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $client = trim((string)$doc['clienteCodigo']);
            if ($client === '') continue;
            $code = $this->sharedCodeKey($doc['codigoVendedor']);
            $key = substr($doc['fecha'], 0, 7) . '|' . $code . '|' . $this->sharedFolioKey($doc['folio']);
            $shares = array_filter($shared[$key] ?? [], static fn(array $s): bool =>
                (float)$s['porcentaje']>0 && (!isset($s['nroint_diferido']) || (int)$s['nroint_diferido']===(int)$doc['NroInt']));
            $documentKey = $doc['tipo'] . '|' . $doc['NroInt'];
            $recognized = $this->ventaDiferidaDocumento($doc);
            foreach ($this->clientDocumentAttributions($doc, $owners, $types, $shares) as $id => $attribution) {
                ['factor' => $factor, 'labels' => $labels, 'amount' => $amount] = $attribution;
                if ($recognized !== null) {
                    $saved = $this->ventaDiferidaClasificacion($recognized,$id);
                    $kind = $saved['concurso'] ?? 'ninguno';
                    if ($kind === 'ninguno' || $amount <= 0) continue;
                    $rules = $kind === 'nuevos' ? $newRules : $recoveredRules;
                    $qualifying = $shares ? (float)$doc['original'] : $amount;
                    $deferred[] = ['usuarioId'=>$id,'clienteCodigo'=>$client,'cliente'=>$clients[$client]['cliente'],
                        'categoria'=>$kind,'ultimaCompra'=>$saved['ultima_compra'],'dias'=>$saved['dias'],
                        'ventaMes'=>$amount,'ventaCalificadora'=>$qualifying,'cantidadFolios'=>1,'primeraMes'=>$doc['fecha'],
                        'fechaOriginal'=>$recognized['fecha_original'],'califica'=>$qualifying >= $rules['ventaMinima'],
                        'puntosBase'=>(float)$rules['puntos'],'puntos'=>0.0,'motivo'=>$qualifying < $rules['ventaMinima']
                            ? 'VENTA < $'.number_format($rules['ventaMinima'],0,',','.') : '',
                        'foliosCompartidos'=>$shares ? [$documentKey=>true] : [],
                        'newIdentity'=>$kind === 'nuevos' ? ($firstsByRut[$client]['Identidad'] ?? $client) : null,
                        'folios'=>[['tipo'=>$doc['tipo'],'folio'=>$doc['folio'],'fecha'=>$doc['fecha'],
                            'fechaOriginal'=>$recognized['fecha_original'],'codigoVendedor'=>$doc['codigoVendedor'],
                            'original'=>(float)$doc['original'],'atribuida'=>$amount,'porcentaje'=>$factor*100,
                            'atribucion'=>array_keys($labels) ?: ['DIRECTA']]]];
                    continue;
                }
                // Solo una factura F constituye venta para nuevo/recuperado.
                $purchase = $doc['tipo'] !== 'N' && $amount > 0;
                $monthly[$id][$client] ??= ['ventaMes' => 0.0, 'ventaCalificadora' => 0.0, 'cantidadFolios' => 0, 'primeraMes' => null, 'folios' => [],
                    'foliosCompartidos' => []];
                $entry = &$monthly[$id][$client];
                if (isset($qualificationDocs[$id][$client][$documentKey])) {
                    unset($entry);
                    continue;
                }
                $entry['ventaMes'] += $amount;
                $entry['ventaCalificadora'] += $shares ? (float)$doc['original'] : $amount;
                $qualificationDocs[$id][$client][$documentKey] = $purchase && $factor > 0 && !empty($shares);
                $entry['cantidadFolios']++;
                if ($purchase && $shares) $entry['foliosCompartidos'][$documentKey] = true;
                if ($purchase && ($entry['primeraMes'] === null || $doc['fecha'] < $entry['primeraMes'])) $entry['primeraMes'] = $doc['fecha'];
                if ($amount != 0.0 && (($allDetails && $includeFolios)
                    || ($detailUser === $id && ($clientCode !== null || $includeFolios)))) $entry['folios'][] = [
                    'tipo' => $doc['tipo'], 'folio' => $doc['folio'], 'fecha' => $doc['fecha'], 'codigoVendedor' => $doc['codigoVendedor'],
                    'original' => (float)$doc['original'], 'porcentaje' => $factor * 100, 'atribuida' => $amount,
                    'atribucion' => array_keys($labels) ?: ['DIRECTA']];
                unset($entry);
            }
        }
        $newMonthly = $newAssignments = [];
        foreach ($assigned as $id => $codes) foreach ($codes as $client => $_) {
            if (isset($firstsByRut[$client])) $newAssignments[$id][$firstsByRut[$client]['Identidad']] = true;
        }
        foreach ($monthly as $id => $entries) foreach ($entries as $client => $entry) {
            $firstRut = $firstsByRut[$client] ?? null;
            if (!$firstRut || $firstRut['FechaPrimeraRut'] < $desde || $firstRut['FechaPrimeraRut'] >= $hasta) continue;
            if ($this->ventasDiferidas?->documento((int)$firstRut['NroInt'],'F') !== null) continue;
            $identity = $firstRut['Identidad'];
            $firstSharedParticipation = $qualificationDocs[$id][$firstRut['CodAuxPrimero']]['F|' . $firstRut['NroInt']] ?? null;
            if ($firstSharedParticipation === null || (!isset($newAssignments[$id][$identity]) && !$firstSharedParticipation)) continue;
            if (!isset($newMonthly[$id][$identity])) {
                $newMonthly[$id][$identity] = $entry + ['clienteCodigo' => (string)$firstRut['CodAuxPrimero'], 'newIdentity' => $identity];
            } else {
                $group = &$newMonthly[$id][$identity];
                foreach (['ventaMes', 'ventaCalificadora', 'cantidadFolios'] as $field) $group[$field] += $entry[$field];
                $group['foliosCompartidos'] += $entry['foliosCompartidos'];
                $group['folios'] = array_merge($group['folios'], $entry['folios']);
                if ($entry['primeraMes'] !== null && ($group['primeraMes'] === null || $entry['primeraMes'] < $group['primeraMes'])) $group['primeraMes'] = $entry['primeraMes'];
                unset($group);
            }
        }
        $classificationEntries = [];
        foreach ($monthly as $id => $entries) foreach ($entries as $client => $entry) {
            // Recuperados conserva el historial y la identidad originales del CodAux.
            $classificationEntries[] = $entry + ['usuarioId' => $id, 'clienteCodigo' => (string)$client];
        }
        foreach ($newMonthly as $id => $entries) foreach ($entries as $entry) $classificationEntries[] = $entry + ['usuarioId' => $id];
        $classified = [];
        $pointParticipants = ['nuevos' => [], 'recuperados' => []];
        foreach ($classificationEntries as $entry) {
            $id = $entry['usuarioId'];
            $client = $entry['clienteCodigo'];
            if ($entry['cantidadFolios'] === 0 && $entry['ventaMes'] == 0.0) continue;
            $first = new DateTimeImmutable($clients[$client]['primera']);
            $last = !empty($clients[$client]['ultimaPrevia']) ? new DateTimeImmutable((string)$clients[$client]['ultimaPrevia']) : null;
            $current = $entry['primeraMes'] ? new DateTimeImmutable($entry['primeraMes']) : null;
            $diasRecuperacion = $recoveredDaysByUser[$id] ?? $defaultRecoveredDays;
            $classification = $this->clasificarClienteCartera($first, $last, $current,
                new DateTimeImmutable($desde), (new DateTimeImmutable($hasta))->modify('-1 day'), $diasRecuperacion);
            $new = isset($entry['newIdentity']);
            $kind = $new ? 'nuevos' : ($classification['recuperado'] ? 'recuperados' : null);
            if ($kind === null) continue;
            if (!$new && $clientCode !== null && $client !== $clientCode) continue;
            $pointClient = $new ? $entry['newIdentity'] : $client;
            $minimum = $new ? $newRules['ventaMinima'] : $recoveredRules['ventaMinima'];
            $qualifies = $entry['ventaCalificadora'] >= $minimum && ($new || $classification['recuperado']);
            $basePoints = $new ? (float)$newRules['puntos'] : (float)$recoveredRules['puntos'];
            $classified[] = $entry + ['usuarioId' => $id, 'clienteCodigo' => (string)$client, 'cliente' => $clients[$client]['cliente'],
                'categoria' => $kind, 'ultimaCompra' => $last?->format('Y-m-d'), 'dias' => $classification['diasInactividad'],
                'califica' => $qualifies, 'puntosBase' => $basePoints, 'puntos' => 0.0,
                'motivo' => $entry['ventaCalificadora'] < $minimum ? 'VENTA < $' . number_format($minimum, 0, ',', '.') : ''];
        }
        $classified = $this->concursoAplicarClasificacionEfectiva([...$classified,...$deferred], $monthly, $clients, $firstsByRut, $overrides, $periodo, $clientCode, $newRules, $recoveredRules);
        // Distribuir solo después de retirar eventos excluidos y forzar categorías sobre ventas reales.
        foreach ($classified as $entry) {
            $id = $entry['usuarioId'];
            $kind = $entry['categoria'];
            $pointClient = $entry['newIdentity'] ?? $entry['clienteCodigo'];
            if ($entry['califica']) {
                $participant = &$pointParticipants[$kind][$pointClient][$id];
                $participant ??= ['foliosCompartidos'=>[], 'basePoints'=>$entry['puntosBase']];
                $participant['foliosCompartidos'] += $entry['foliosCompartidos'];
                unset($participant);
            }
        }
        $distributedPoints = ['nuevos' => [], 'recuperados' => []];
        foreach ($pointParticipants as $kind => $clientsByKind) {
            foreach ($clientsByKind as $client => $participants) {
                $firstParticipant = reset($participants);
                $basePoints = (float)($firstParticipant['basePoints'] ?? 0);
                $distributedPoints[$kind][$client] = self::splitSharedClientPoints($participants, $basePoints);
            }
        }
        $details = $awardedSharedEvents = [];
        foreach ($classified as $row) {
            $id = (int)$row['usuarioId'];
            $kind = (string)$row['categoria'];
            $client = (string)$row['clienteCodigo'];
            $pointClient = $row['newIdentity'] ?? $client;
            $counts = !empty($row['califica']);
            $points = $counts ? (float)$row['puntosBase'] : 0.0;
            if ($counts && $row['foliosCompartidos']) {
                $counts = !isset($awardedSharedEvents[$kind][$pointClient][$id]);
                $awardedSharedEvents[$kind][$pointClient][$id] = true;
                $points = $counts ? (float)$distributedPoints[$kind][$pointClient][$id] : 0.0;
            }
            $row['puntos'] = $points;
            if ($allDetails) $row['ventaCalificadoraMes'] = $row['ventaCalificadora'];
            unset($row['puntosBase'], $row['foliosCompartidos'], $row['ventaCalificadora'], $row['newIdentity']);
            if ($counts) {
                $summary[$id][$kind === 'nuevos' ? 'clientesNuevos' : 'clientesRecuperados']++;
                $summary[$id][$kind === 'nuevos' ? 'puntosNuevos' : 'puntosRecuperados'] += $points;
            }
            if ($allDetails || ($detailUser !== null && $id === $detailUser)) $details[] = $row;
        }
        return ['resumen' => $summary, 'clientes' => $details];
    }

    private function concursoAplicarClasificacionEfectiva(array $classified, array $monthly, array $clients, array $firsts, array $overrides,
        string $period, ?string $clientCode, array $newRules, array $recoveredRules): array
    {
        if (!$overrides) return $classified;
        $ruts = [];
        foreach ($firsts as $code => $first) {
            if (str_starts_with($first['Identidad'], 'RUT:')) {
                $ruts[(string)$code] = substr($first['Identidad'], 4);
                $ruts[(string)$first['CodAuxPrimero']] = substr($first['Identidad'], 4);
            }
        }
        // Recuperados sigue agrupado por CodAux; el RUT solo sirve para resolver la decisión global.
        $missing = array_values(array_diff(array_map('strval', array_keys($clients)), array_map('strval', array_keys($ruts))));
        foreach (array_chunk($missing, 500) as $batch) {
            $stmt = $this->softland()->prepare('SELECT LTRIM(RTRIM(CodAux)) AS CodAux, RutAux FROM [PRODIN].[softland].[cwtauxi] WHERE CodAux IN (' . implode(',', array_fill(0, count($batch), '?')) . ')');
            $stmt->execute($batch);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) $ruts[(string)$row['CodAux']] = $row['RutAux'];
        }
        $identity = static fn(array $entry): ?string => ClienteClasificacionEfectivaService::clave($period, $ruts[$entry['clienteCodigo']] ?? null);
        $byUser = [];
        foreach ($classified as $row) $byUser[$row['usuarioId']][$row['categoria']][] = $row;
        $allKeys = [];
        foreach ($monthly as $entries) foreach ($entries as $code => $entry) {
            $key = ClienteClasificacionEfectivaService::clave($period, $ruts[(string)$code] ?? null);
            if ($key !== null) $allKeys[$key] = true;
        }
        $verified = [];
        foreach ($overrides as $row) if ($row['accion'] === 'INCLUIR') {
            try { ClienteClasificacionEfectivaService::evidencia($row); $verified[$row['id']] = true; }
            catch (RuntimeException) { $this->concursoDiagnosticosOverride[] = ['overrideId' => (int)$row['id'], 'condicion' => 'EVIDENCIA_INSUFICIENTE']; }
            if (!isset($allKeys[ClienteClasificacionEfectivaService::clave($period, $row['rut_normalizado'])])) {
                $this->concursoVerificarInclusionSinCandidato($row, $period . '-01', (new DateTimeImmutable($period . '-01'))->modify('+1 month')->format('Y-m-d'));
            }
        }
        $effective = [];
        foreach ($monthly + $byUser as $id => $_) {
            $entries = $monthly[$id] ?? [];
            $plan = ClienteClasificacionEfectivaService::planificar($byUser[$id]['nuevos'] ?? [], $byUser[$id]['recuperados'] ?? [], $overrides, $identity);
            foreach ($plan['inclusiones'] as $inclusion) {
                $override = $inclusion['override'];
                if (!isset($verified[$override['id']])) continue;
                $kind = $inclusion['categoria'];
                $candidates = [];
                foreach ($entries as $code => $entry) {
                    if ($identity(['clienteCodigo' => (string)$code]) === ClienteClasificacionEfectivaService::clave($period, $override['rut_normalizado'])) $candidates[(string)$code] = $entry;
                }
                if (!$candidates) continue; // Sin atribución real para este vendedor, no se crea una participación.
                $code = isset($candidates[$override['codaux']]) ? $override['codaux'] : (string)array_key_first($candidates);
                $entry = $candidates[$code];
                if ($kind === 'nuevos') {
                    foreach ($candidates as $otherCode => $other) {
                        if ((string)$otherCode === (string)$code) continue;
                        foreach (['ventaMes','ventaCalificadora','cantidadFolios'] as $field) $entry[$field] += $other[$field];
                        $entry['foliosCompartidos'] += $other['foliosCompartidos'];
                        $entry['folios'] = array_merge($entry['folios'], $other['folios']);
                        if ($other['primeraMes'] !== null && ($entry['primeraMes'] === null || $other['primeraMes'] < $entry['primeraMes'])) $entry['primeraMes'] = $other['primeraMes'];
                    }
                    $entry['newIdentity'] = 'RUT:' . $override['rut_normalizado'];
                } elseif ($clientCode !== null && $code !== $clientCode) continue;
                $last = $clients[$code]['ultimaPrevia'] ?? null;
                $days = $last && $entry['primeraMes'] ? (new DateTimeImmutable($last))->diff(new DateTimeImmutable($entry['primeraMes']))->days : null;
                $rules = $kind === 'nuevos' ? $newRules : $recoveredRules;
                $qualifies = $entry['ventaCalificadora'] >= $rules['ventaMinima'];
                $plan[$kind][] = $entry + ['usuarioId' => $id, 'clienteCodigo' => (string)$code, 'cliente' => $clients[$code]['cliente'],
                    'categoria' => $kind, 'ultimaCompra' => $last, 'dias' => $days, 'califica' => $qualifies,
                    'puntosBase' => (float)$rules['puntos'], 'puntos' => 0.0,
                    'motivo' => $qualifies ? '' : 'VENTA < $' . number_format($rules['ventaMinima'], 0, ',', '.')];
                $this->concursoTrazabilidadOverride[$id][$kind][(string)$code] = ['origen' => 'OVERRIDE_VALIDADO',
                    'overrideId' => (int)$override['id'], 'accion' => 'INCLUIR', 'tipoEvento' => $override['tipo_evento'],
                    'periodo' => $period, 'rutNormalizado' => $override['rut_normalizado']];
            }
            array_push($effective, ...array_values($plan['nuevos']), ...array_values($plan['recuperados']));
        }
        return $effective;
    }

    private function concursoVerificarInclusionSinCandidato(array $override, string $desde, string $hasta): void
    {
        try { ClienteClasificacionEfectivaService::evidencia($override); }
        catch (RuntimeException) { $this->concursoDiagnosticosOverride[] = ['overrideId' => (int)$override['id'], 'condicion' => 'EVIDENCIA_INSUFICIENTE']; return; }
        // Reconstrucción prudente: verifica el documento, pero no inventa atribuciones ni puntos.
        try {
            $stmt = $this->softland()->prepare("SELECT h.NroInt FROM [PRODIN].[softland].[iw_gsaen] h
                WHERE h.Tipo = 'F' AND h.Estado <> 'A' AND h.Folio = ? AND h.NroInt = ? AND h.CodAux = ? AND h.Fecha >= ? AND h.Fecha < ?
                AND EXISTS (SELECT 1 FROM [PRODIN].[softland].[iw_gmovi] m INNER JOIN [PRODIN].[softland].[iw_tprod] t ON t.CodProd=m.CodProd WHERE m.NroInt=h.NroInt AND m.Tipo=h.Tipo)");
            $stmt->execute([$override['folio'], $override['nroint'], $override['codaux'], $desde, $hasta]);
            $condition = $stmt->fetch(PDO::FETCH_ASSOC) ? 'SIN_ATRIBUCION_CONCURSO' : 'DOCUMENTO_NO_VERIFICABLE';
        } catch (PDOException) {
            $condition = 'VERIFICACION_NO_DISPONIBLE';
        }
        $this->concursoDiagnosticosOverride[] = ['overrideId' => (int)$override['id'], 'condicion' => $condition];
    }

    /** Atribucion compartida comun al Concurso y a Control de Clientes. */
    public function clientDocumentAttributions(array $doc, array $owners, array $types, array $shares): array
    {
        $code = $this->sharedCodeKey($doc['codigoVendedor']);
        $portionByCode = [];
        foreach ($shares as $share) {
            $portion = max(0.0,min(100.0,(float)$share['porcentaje']));
            if ($portion <= 0) continue;
            $destination = $this->sharedCodeKey($share['destino']);
            $portionByCode[$destination] = ($portionByCode[$destination] ?? 0.0) + $portion;
        }
        $totalAssigned = array_sum($portionByCode);
        if ($totalAssigned > 100.000001) throw new RuntimeException('Las participaciones de un documento superan el 100%.',409);
        $participants = $owners[$code] ?? [];
        foreach ($portionByCode as $destination=>$_) $participants += $owners[$destination] ?? [];
        $result = [];
        foreach ($participants as $id => $_) {
            $type = $types[$id][$code] ?? '';
            $factor = isset($owners[$code][$id]) ? $this->vendorCodeParticipationFactor($type,(bool)$portionByCode)
                - min(1.0,$totalAssigned/100) : 0.0;
            $labels = [];
            if ($portionByCode && isset($owners[$code][$id])) $labels['COMPARTIDA · ORIGEN'] = true;
            foreach ($portionByCode as $destination=>$portion) {
                if (isset($owners[$destination][$id])) {
                    $factor += $portion/100;
                    $labels['COMPARTIDA · RECIBIDA'] = true;
                }
            }
            if (abs($factor) < 0.000000001) continue;
            $result[$id] = ['type' => $type, 'factor' => $factor, 'labels' => $labels,
                'amount' => (float)$doc['original'] * $factor];
        }
        return $result;
    }

    public static function splitSharedClientPoints(array $participants, float $basePoints): array
    {
        $byDocument = [];
        foreach ($participants as $id => $row) {
            foreach ($row['foliosCompartidos'] as $document=>$_) $byDocument[$document][$id] = true;
        }
        $points = [];
        foreach ($participants as $id=>$_) {
            if (isset($points[$id])) continue;
            // Los folios compartidos conectan participantes del mismo evento.
            // Una venta independiente conserva su propia clasificación.
            $group = [$id=>true];
            $queue = [$id];
            while ($queue) {
                $member = array_pop($queue);
                foreach ($participants[$member]['foliosCompartidos'] as $document=>$_) {
                    foreach (array_diff_key($byDocument[$document],$group) as $other=>$_) {
                        $group[$other] = true;
                        $queue[] = $other;
                    }
                }
            }
            $points += array_fill_keys(array_keys($group),$basePoints/count($group));
        }
        return $points;
    }

    private function concursoRecoveredDaysForArea(string $area, int $defaultDays): int
    {
        return $this->normalizeAreaCode($area) === 'TRATAMIENTO_AGUA' ? 365 : $defaultDays;
    }

    public function clientesNuevosCalendarioForUser(int $userId, array $query): array
    {
        if ($userId <= 0) {
            throw new RuntimeException('Vendedor invalido.', 400);
        }

        $selectedYear = (int)($query['anio'] ?? 0);
        $maxYear = (int)date('Y') + 1;
        if ($selectedYear < 2000 || $selectedYear > $maxYear) {
            throw new RuntimeException("El ano debe estar entre 2000 y {$maxYear}.", 400);
        }

        $rawCodes = array_values(array_unique(array_filter(array_map(
            static fn(mixed $code): string => trim((string)$code),
            $this->getVendorCodes($userId)
        ))));
        $codeOptions = array_map(fn(string $code): array => [
            'codigo' => $code,
            'nombre' => $this->getVendorName($code),
        ], $rawCodes);
        $vendorCodes = $this->normalizeVendorCodes($rawCodes);
        $selectedCode = trim((string)($query['cod_vendedor'] ?? ''));
        if ($selectedCode !== '') {
            $selectedCode = Security::validate_cod_vendedor($selectedCode);
            $filteredCodes = array_values(array_intersect(
                $vendorCodes,
                $this->normalizeVendorCodes([$selectedCode])
            ));
            if (!$filteredCodes) {
                throw new RuntimeException('El codigo no pertenece al vendedor seleccionado.', 404);
            }
            $vendorCodes = $filteredCodes;
        }

        $calendar = $this->emptyNewClientsCalendar($selectedYear, $codeOptions, $selectedCode);
        if (!$vendorCodes) {
            return $calendar;
        }

        $codeTypeMap = $this->vendorCodeTypeMapFromUserId($userId);
        $sharedOriginCodes = array_values(array_filter(
            $vendorCodes,
            fn(string $code): bool => $this->vendorCodeParticipationFactor(
                $this->vendorCodeType($code, $codeTypeMap)
            ) < 1.0
        ));
        $participationExpression = $sharedOriginCodes
            ? 'CASE WHEN LTRIM(RTRIM(h.CodVendedor)) IN ('
                . implode(',', array_fill(0, count($sharedOriginCodes), '?'))
                . ') THEN 0.5 ELSE 1.0 END'
            : '1.0';

        $pool = $this->softland();
        $placeholders = implode(',', array_fill(0, count($vendorCodes), '?'));
        $rangeStart = sprintf('%04d-01-01', $selectedYear - 1);
        $rangeEnd = sprintf('%04d-01-01', $selectedYear + 1);
        $nextMonth = new DateTimeImmutable('first day of next month');
        $dataEnd = new DateTimeImmutable($rangeEnd);
        if ($dataEnd > $nextMonth) {
            $dataEnd = $nextMonth;
        }
        $dataEndText = $dataEnd->format('Y-m-d');
        $allocationJoin = '';
        if ($rangeStart < $dataEndText) {
            $calendarShares = $this->cargarAsignacionesCompartidas($vendorCodes, 1, $selectedYear,
                [$rangeStart, $dataEndText], includeRelated: true);
            $selected = array_fill_keys(array_map($this->sharedCodeKey(...), $vendorCodes), true);
            $documents = [];
            foreach ($calendarShares as $share) {
                $folio = $this->sharedFolioKey($share['folio']);
                $origin = trim((string)$share['codVendedorOrigen']);
                $month = (int)str_replace('-', '', substr((string)$share['fecha'], 0, 7));
                $percentage = (float)$share['porcentaje'];
                if (($share['tipoDocumento'] ?? 'F') !== 'F' || !ctype_digit($folio) || $origin === '' || $percentage <= 0) continue;
                $key = $this->sharedAllocationDocumentKey($share);
                $documents[$key] ??= ['folio'=>(int)$folio,'origin'=>$origin,'month'=>$month,
                    'retains'=>isset($selected[$this->sharedCodeKey($origin)]),'outgoing'=>0.0,'incoming'=>0.0];
                $documents[$key]['outgoing'] += $percentage;
                if (isset($selected[$this->sharedCodeKey($share['codVendedorDestino'])])) $documents[$key]['incoming'] += $percentage;
            }
            $values = [];
            foreach ($documents as $document) {
                if ($document['outgoing'] > 100.000001) throw new RuntimeException('Las participaciones de un documento superan el 100%.', 409);
                $factor = ($document['incoming'] + ($document['retains'] ? max(0, 100 - $document['outgoing']) : 0)) / 100;
                // Literales numéricos y hexadecimal para conservar el límite de parámetros de SQL Server.
                $values[] = sprintf("(%d,CONVERT(varchar(64),0x%s),%d,%.12F)", $document['folio'],
                    bin2hex($document['origin']), $document['month'], $factor);
            }
            if ($values) {
                $allocationJoin = 'LEFT JOIN (VALUES ' . implode(',', $values) . ') AS a(Folio,Vendedor,Periodo,Factor)
                    ON a.Folio=h.Folio AND a.Vendedor=LTRIM(RTRIM(h.CodVendedor))
                    AND a.Periodo=YEAR(h.Fecha)*100+MONTH(h.Fecha)';
                $participationExpression = "COALESCE(a.Factor, $participationExpression)";
            }
        }
        $fechaEvento = $this->ventasDiferidas?->fechaNuevoCalendario($userId,$vendorCodes,$this->clasificarFacturaDiferida(...)) ?? 'FechaPrimera';
        $stmt = $pool->prepare(
            "WITH ClientesAsignados AS (
                SELECT DISTINCT LTRIM(RTRIM(CodAux)) AS CodAux
                FROM [PRODIN].[softland].[cwtauxven]
                WHERE LTRIM(RTRIM(VenCod)) IN ($placeholders)
             ),
             PrimeraCompra AS (
                SELECT LTRIM(RTRIM(h.CodAux)) AS CodAux, MIN(CONVERT(date, h.Fecha)) AS FechaPrimera
                FROM {$this->fuenteHistoriaComercial('[PRODIN].[softland].[iw_gsaen]')} h
                INNER JOIN ClientesAsignados ca ON ca.CodAux = LTRIM(RTRIM(h.CodAux))
                WHERE h.Tipo = 'F' AND h.Estado <> 'A' AND h.Fecha < ?
                GROUP BY LTRIM(RTRIM(h.CodAux))
             ),
             PrimeraComercial AS (SELECT CodAux,$fechaEvento AS FechaPrimera FROM PrimeraCompra),
             VentasMensuales AS (
                SELECT ca.CodAux,
                       YEAR(h.Fecha) AS Anio,
                       MONTH(h.Fecha) AS Mes,
                       SUM(m.TotLinea * ($participationExpression)) AS Monto
                FROM {$this->fuenteVentaComercial('[PRODIN].[softland].[iw_gsaen]',false)} h
                INNER JOIN {$this->fuenteVentaComercial('[PRODIN].[softland].[iw_gmovi]',false)} m
                   ON m.NroInt = h.NroInt AND m.Tipo = h.Tipo
                INNER JOIN ClientesAsignados ca ON ca.CodAux = LTRIM(RTRIM(h.CodAux))
                 $allocationJoin
                WHERE h.Tipo = 'F'
                  AND h.Estado <> 'A'
                  AND h.Fecha >= ?
                  AND h.Fecha < ?
                GROUP BY ca.CodAux, YEAR(h.Fecha), MONTH(h.Fecha)
             )
             SELECT YEAR(pc.FechaPrimera) AS Anio,
                    MONTH(pc.FechaPrimera) AS Mes,
                    COUNT(*) AS Cantidad,
                    COALESCE(SUM(vm.Monto), 0) AS Monto
             FROM PrimeraComercial pc
             LEFT JOIN VentasMensuales vm
                ON vm.CodAux = pc.CodAux
               AND vm.Anio = YEAR(pc.FechaPrimera)
               AND vm.Mes = MONTH(pc.FechaPrimera)
             WHERE pc.FechaPrimera >= ?
               AND pc.FechaPrimera < ?
             GROUP BY YEAR(pc.FechaPrimera), MONTH(pc.FechaPrimera)
             ORDER BY Anio, Mes"
        );
        $stmt->execute(array_merge(
            $vendorCodes,
            [$dataEndText],
            $sharedOriginCodes,
            [$rangeStart, $dataEndText, $rangeStart, $rangeEnd]
        ));

        $years = [];
        foreach ($calendar['anios'] as $year) {
            $years[(int)$year['anio']] = $year;
        }
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $year = (int)($row['Anio'] ?? 0);
            $month = (int)($row['Mes'] ?? 0);
            if (!isset($years[$year]) || $month < 1 || $month > 12) {
                continue;
            }
            $quantity = (int)($row['Cantidad'] ?? 0);
            $amount = (int)round((float)($row['Monto'] ?? 0));
            $years[$year]['meses'][$month - 1] = [
                'mes' => $month,
                'cantidad' => $quantity,
                'monto' => $amount,
            ];
            $years[$year]['totalCantidad'] += $quantity;
            $years[$year]['totalMonto'] += $amount;
        }
        $calendar['anios'] = array_values($years);

        return $calendar;
    }

    private function completarCodigosVendedor(int $userId, array $rows): array
    {
        $resultado = [];
        $vistos = [];
        $codeTypeMap = $this->vendorCodeTypeMapFromUserId($userId);
        foreach ($rows as $row) {
            $codigo = trim((string)($row['codVendedor'] ?? ''));
            if ($codigo === '') {
                continue;
            }
            $key = mb_strtoupper($codigo);
            if (isset($vistos[$key])) {
                continue;
            }
            $vistos[$key] = true;
            $resultado[] = $row;
        }

        foreach ($this->getVendorCodes($userId) as $codigo) {
            $codigo = trim((string)$codigo);
            $key = mb_strtoupper($codigo);
            if ($codigo === '' || isset($vistos[$key])) {
                continue;
            }
            $vistos[$key] = true;
            $resultado[] = [
                'codVendedor' => $codigo,
                'nombreVendedor' => $this->getVendorName($codigo),
                'totalFolios' => 0,
                'totalVentasCobrado' => 0,
                'ventaRealLista' => 0,
                'tipoCodigo' => $this->vendorCodeType($codigo, $codeTypeMap),
                'pctDescuento' => 0,
            ];
        }

        usort(
            $resultado,
            static fn(array $a, array $b): int => ((int)($a['esAsignada'] ?? false) <=> (int)($b['esAsignada'] ?? false))
                ?: ((float)($b['totalVentasCobrado'] ?? 0) <=> (float)($a['totalVentasCobrado'] ?? 0))
                ?: strcasecmp((string)($a['codVendedor'] ?? ''), (string)($b['codVendedor'] ?? ''))
        );
        return $resultado;
    }

    private function resolveQuoteVendorField(PDO $pool): string
    {
        if ($this->quoteVendorField !== null) {
            return $this->quoteVendorField;
        }

        $stmt = $pool->prepare(
            "SELECT COLUMN_NAME
             FROM [PRODIN].INFORMATION_SCHEMA.COLUMNS
             WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?
             ORDER BY ORDINAL_POSITION"
        );
        $stmt->execute(['softland', 'nwcotiza']);
        $candidates = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $column = trim((string)($row['COLUMN_NAME'] ?? ''));
            $normalized = strtolower(preg_replace('/[^a-z0-9]/i', '', $column) ?? '');
            if ($column === '' || !preg_match('/^[a-z0-9_]+$/i', $column)) {
                continue;
            }
            if (!str_contains($normalized, 'vend') && !str_contains($normalized, 'vencod') && !str_contains($normalized, 'codven')) {
                continue;
            }
            $priority = match ($normalized) {
                'codvendedor' => 100,
                'vencod' => 90,
                'codven' => 80,
                default => 10,
            };
            $candidates[] = ['column' => $column, 'priority' => $priority];
        }

        usort($candidates, static fn(array $a, array $b): int => $b['priority'] <=> $a['priority']);
        foreach ($candidates as $candidate) {
            $column = $candidate['column'];
            $quoted = '[' . str_replace(']', ']]', $column) . ']';
            $check = $pool->query(
                "SELECT TOP 1 1
                 FROM [PRODIN].[softland].[nwcotiza] cot
                 INNER JOIN [PRODIN].[softland].[cwtvend] vend
                    ON LTRIM(RTRIM(CONVERT(varchar(50), cot.$quoted))) = LTRIM(RTRIM(vend.VenCod))
                 WHERE cot.$quoted IS NOT NULL"
            );
            if ($check && $check->fetchColumn() !== false) {
                return $this->quoteVendorField = $column;
            }
        }

        if ($candidates) {
            return $this->quoteVendorField = (string)$candidates[0]['column'];
        }

        throw new RuntimeException('No fue posible identificar el campo vendedor de nwcotiza.', 500);
    }

    private function quoteVendorSqlField(PDO $pool): array
    {
        $field = $this->resolveQuoteVendorField($pool);
        return [$field, '[' . str_replace(']', ']]', $field) . ']'];
    }

    private function cotizacionesResumenForUser(int $userId, array $query): array
    {
        $codes = $this->normalizeVendorCodes($this->getVendorCodes($userId));
        $params = $this->monthYear($query);
        if (!$codes) {
            return [
                'total' => ['cantidad' => 0, 'monto' => 0],
                'mes' => ['cantidad' => 0, 'monto' => 0],
                'campoVendedor' => null,
            ];
        }

        $pool = $this->softland();
        [$field, $quotedField] = $this->quoteVendorSqlField($pool);
        $start = new DateTimeImmutable($this->monthStart($params['anio'], $params['mes']));
        $end = $start->modify('+1 month');
        $placeholders = implode(',', array_fill(0, count($codes), '?'));
        $stmt = $pool->prepare(
            "SELECT
                COUNT(*) AS cantidadTotal,
                COALESCE(SUM(CONVERT(decimal(38, 2), cot.ctNetoAfecto)), 0) AS montoTotal,
                SUM(CASE WHEN cot.CtFem >= ? AND cot.CtFem < ? THEN 1 ELSE 0 END) AS cantidadMes,
                COALESCE(SUM(CASE WHEN cot.CtFem >= ? AND cot.CtFem < ? THEN CONVERT(decimal(38, 2), cot.ctNetoAfecto) ELSE 0 END), 0) AS montoMes
             FROM [PRODIN].[softland].[nwcotiza] cot
             WHERE LTRIM(RTRIM(CONVERT(varchar(50), cot.$quotedField))) IN ($placeholders)"
        );
        $stmt->execute(array_merge(
            [$start->format('Y-m-d'), $end->format('Y-m-d'), $start->format('Y-m-d'), $end->format('Y-m-d')],
            $codes
        ));
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

        return [
            'total' => [
                'cantidad' => (int)($row['cantidadTotal'] ?? 0),
                'monto' => (int)round((float)($row['montoTotal'] ?? 0)),
            ],
            'mes' => [
                'cantidad' => (int)($row['cantidadMes'] ?? 0),
                'monto' => (int)round((float)($row['montoMes'] ?? 0)),
            ],
            'campoVendedor' => $field,
        ];
    }

    public function cotizacionesForUser(int $userId, array $query): array
    {
        $mode = (string)($query['modo'] ?? '');
        if (!in_array($mode, ['historico', 'mensual'], true)) {
            throw new RuntimeException('Modo de cotizaciones no valido.', 400);
        }

        $codes = $this->normalizeVendorCodes($this->getVendorCodes($userId));
        if (!$codes) {
            return ['ok' => true, 'modo' => $mode, 'cantidad' => 0, 'monto' => 0, 'items' => [], 'campoVendedor' => null];
        }

        $pool = $this->softland();
        [$field, $quotedField] = $this->quoteVendorSqlField($pool);
        $placeholders = implode(',', array_fill(0, count($codes), '?'));
        $params = $codes;
        $dateSql = '';
        if ($mode === 'mensual') {
            $period = $this->monthYear($query);
            $start = new DateTimeImmutable($this->monthStart($period['anio'], $period['mes']));
            $dateSql = ' AND cot.CtFem >= ? AND cot.CtFem < ?';
            $params[] = $start->format('Y-m-d');
            $params[] = $start->modify('+1 month')->format('Y-m-d');
        }

        $stmt = $pool->prepare(
            "SELECT
                CONVERT(varchar(50), cot.CotNum) AS numero,
                CONVERT(varchar(10), cot.CtFem, 23) AS fecha,
                LTRIM(RTRIM(CONVERT(varchar(50), cot.CodAux))) AS codigoCliente,
                LTRIM(RTRIM(aux.NomAux)) AS cliente,
                CONVERT(decimal(38, 2), cot.ctNetoAfecto) AS monto,
                CONVERT(varchar(100), cot.ctEstado) AS estado,
                LTRIM(RTRIM(CONVERT(varchar(50), cot.$quotedField))) AS codigoVendedor
             FROM [PRODIN].[softland].[nwcotiza] cot
             OUTER APPLY (
                SELECT TOP 1 LTRIM(RTRIM(CONVERT(varchar(max), cliente.NomAux))) AS NomAux
                FROM [PRODIN].[softland].[cwtauxi] cliente
                WHERE LTRIM(RTRIM(cliente.CodAux)) = LTRIM(RTRIM(cot.CodAux))
             ) aux
             WHERE LTRIM(RTRIM(CONVERT(varchar(50), cot.$quotedField))) IN ($placeholders)$dateSql
             ORDER BY cot.CtFem DESC, cot.CotNum DESC"
        );
        $stmt->execute($params);
        $items = array_map(static fn(array $row): array => [
            'numero' => trim((string)($row['numero'] ?? '')),
            'fecha' => substr((string)($row['fecha'] ?? ''), 0, 10),
            'codigoCliente' => trim((string)($row['codigoCliente'] ?? '')),
            'cliente' => trim((string)($row['cliente'] ?? '')),
            'monto' => (int)round((float)($row['monto'] ?? 0)),
            'estado' => trim((string)($row['estado'] ?? '')),
            'codigoVendedor' => trim((string)($row['codigoVendedor'] ?? '')),
        ], $stmt->fetchAll(PDO::FETCH_ASSOC));

        return [
            'ok' => true,
            'modo' => $mode,
            'cantidad' => count($items),
            'monto' => (int)array_sum(array_column($items, 'monto')),
            'items' => $items,
            'campoVendedor' => $field,
        ];
    }

    private function normalizeVendorCodes(array $codes): array
    {
        $normalized = [];

        foreach ($codes as $raw) {
            $code = trim((string)$raw);
            if ($code === '') {
                continue;
            }

            $normalized[$code] = true;
        }

        return array_keys($normalized);
    }

    private function getVendorName(string $codVendedor): string
    {
        $cod = trim($codVendedor);
        if ($cod === '') {
            return '';
        }

        try {
            $row = $this->db->fetchOne(
                'SELECT u.nombre
                 FROM usuario_vendedor uv
                 INNER JOIN usuario u ON u.id = uv.usuario_id
                 WHERE TRIM(uv.cod_vendedor) = ?
                 LIMIT 1',
                [$cod]
            );
            $nombre = trim((string)($row['nombre'] ?? ''));
            return $nombre !== '' ? $nombre : $cod;
        } catch (Throwable) {
            return $cod;
        }
    }

    private function normalizeAreaCode(mixed $value): string
    {
        $text = strtoupper(trim((string)$value));
        if ($text === '') {
            return '';
        }

        $text = preg_replace('/\s+/', '_', $text) ?? $text;
        $text = preg_replace('/[^A-Z0-9_]/', '', $text) ?? $text;
        return trim($text, '_');
    }

    private function userAreaFromPayload(array $payload): string
    {
        $area = trim((string)($payload['area'] ?? ''));
        if ($area !== '') {
            return $area;
        }

        $userId = $this->currentUserIdFromPayload($payload);
        try {
            $row = $this->db->fetchOne('SELECT area FROM usuario WHERE id = ? LIMIT 1', [$userId]);
            return trim((string)($row['area'] ?? ''));
        } catch (Throwable) {
            return '';
        }
    }

    public function carteraDaysForArea(string $area): array
    {
        $diasInactividad = match ($this->normalizeAreaCode($area)) {
            'TRATAMIENTO_AGUA' => 365,
            'PRODUCTOS_QUIMICOS' => 180,
            default => 90,
        };

        return [
            'inactividad' => $diasInactividad,
            'recuperacion' => $diasInactividad,
        ];
    }

    private function inactivityDaysForArea(string $area): int
    {
        return $this->carteraDaysForArea($area)['inactividad'];
    }

    private function inClause(array $values, array &$params): string
    {
        $placeholders = [];
        foreach ($values as $value) {
            $placeholders[] = '?';
            $params[] = $value;
        }
        return implode(',', $placeholders);
    }

    private function asFloat(mixed $value): float
    {
        return is_numeric($value) ? (float)$value : 0.0;
    }

    private function lineListTotal(float $cantidad, float $precioLista): float
    {
        return $cantidad * $precioLista;
    }

    private function lineSalePrice(float $netoCobrado, float $cantidad): float
    {
        return $cantidad !== 0.0 ? $netoCobrado / $cantidad : 0.0;
    }

    private function softlandVentaTiposSql(string $alias = 'enc'): string
    {
        return sprintf("%s.Tipo IN ('F','N','D')", $alias);
    }

    private function fetchCategoriaCatalogo(): array
    {
        $catRows = $this->db->fetchAll('SELECT Cta, Categoria FROM categoriasproducto');
        $catMap = [];
        $categorias = [];

        foreach ($catRows as $row) {
            $cta = trim((string)($row['Cta'] ?? ''));
            $categoria = trim((string)($row['Categoria'] ?? ''));
            if ($cta === '' || $categoria === '') {
                continue;
            }

            $catMap[$cta] = $categoria;
            $categorias[$categoria] = true;
        }

        return [
            'mapa' => $catMap,
            'categorias' => array_keys($categorias),
        ];
    }

    private function fetchDirectCategoryTotals(array $vendCodes, int $mes, int $anio): array
    {
        $codes = array_values(array_unique(array_filter(array_map(
            static fn(mixed $code): string => trim((string)$code),
            $vendCodes
        ))));
        if (!$codes) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($codes), '?'));
        $inicioMes = $this->monthStart($anio, $mes);
        $finMes = (new DateTimeImmutable($inicioMes))->modify('+1 month')->format('Y-m-d');
        $pdo = $this->db->softland();
        $stmt = $pdo->prepare(
            "SELECT
                LTRIM(RTRIM(enc.CodVendedor)) AS codVendedor,
                LTRIM(RTRIM(t.CtaVentas)) AS ctaVentas,
                SUM(m.TotLinea) AS totalVentas
             FROM {$this->fuenteVentaComercial('[PRODIN].[softland].[iw_gsaen]',true)} enc
             INNER JOIN {$this->fuenteVentaComercial('[PRODIN].[softland].[iw_gmovi]',true)} m ON m.NroInt = enc.NroInt AND m.Tipo = enc.Tipo
             INNER JOIN {$this->fuenteVentaComercial('[PRODIN].[softland].[iw_tprod]',true)} t ON t.CodProd = m.CodProd
             WHERE LTRIM(RTRIM(enc.CodVendedor)) IN ($placeholders)
               AND enc.Estado <> 'A'
               AND enc.Tipo IN ('F','N','D')
               AND enc.Fecha >= ?
               AND enc.Fecha < ?
               AND t.CtaVentas IS NOT NULL
               AND LTRIM(RTRIM(t.CtaVentas)) <> ''
             GROUP BY LTRIM(RTRIM(enc.CodVendedor)), LTRIM(RTRIM(t.CtaVentas))
             ORDER BY codVendedor ASC, totalVentas DESC"
        );
        $stmt->execute(array_merge($codes, [$inicioMes, $finMes]));
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        $totals = [];
        foreach ($rows as $row) {
            $cod = trim((string)($row['codVendedor'] ?? ''));
            $cta = trim((string)($row['ctaVentas'] ?? ''));
            if ($cod === '' || $cta === '') {
                continue;
            }

            $totals[$cod][$cta] = ($totals[$cod][$cta] ?? 0.0) + (float)($row['totalVentas'] ?? 0);
        }

        return $totals;
    }

    private function fetchSharedFolioCategoryTotals(array $folios, int $mes, int $anio): array
    {
        $folios = array_values(array_unique(array_filter(array_map(
            static fn(mixed $folio): string => trim((string)$folio),
            $folios
        ))));
        if (!$folios) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($folios), '?'));
        $inicioMes = $this->monthStart($anio, $mes);
        $finMes = (new DateTimeImmutable($inicioMes))->modify('+1 month')->format('Y-m-d');
        $pdo = $this->db->softland();
        $stmt = $pdo->prepare(
            "SELECT
                CONVERT(varchar(20), enc.Folio) AS folio,
                LTRIM(RTRIM(t.CtaVentas)) AS ctaVentas,
                SUM(m.TotLinea) AS totalVentas
             FROM [PRODIN].[softland].[iw_gsaen] enc
             INNER JOIN [PRODIN].[softland].[iw_gmovi] m ON m.NroInt = enc.NroInt AND m.Tipo = enc.Tipo
             INNER JOIN [PRODIN].[softland].[iw_tprod] t ON t.CodProd = m.CodProd
             WHERE CONVERT(varchar(20), enc.Folio) IN ($placeholders)
               AND enc.Estado <> 'A'
               AND enc.Tipo IN ('F','N','D')
               AND enc.Fecha >= ?
               AND enc.Fecha < ?
               AND t.CtaVentas IS NOT NULL
               AND LTRIM(RTRIM(t.CtaVentas)) <> ''
             GROUP BY CONVERT(varchar(20), enc.Folio), LTRIM(RTRIM(t.CtaVentas))
             ORDER BY folio ASC, totalVentas DESC"
        );
        $stmt->execute(array_merge($folios, [$inicioMes, $finMes]));
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        $totals = [];
        foreach ($rows as $row) {
            $folio = trim((string)($row['folio'] ?? ''));
            $cta = trim((string)($row['ctaVentas'] ?? ''));
            if ($folio === '' || $cta === '') {
                continue;
            }

            $totals[$folio][$cta] = ($totals[$folio][$cta] ?? 0.0) + (float)($row['totalVentas'] ?? 0);
        }

        return $totals;
    }

    private function fetchSharedCategoryAdjustments(array $vendCodes, int $mes, int $anio): array
    {
        $codes = array_values(array_unique(array_filter(array_map(
            static fn(mixed $code): string => trim((string)$code),
            $vendCodes
        ))));
        if (!$codes) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($codes), '?'));
        $inicioMes = $this->monthStart($anio, $mes);
        $finMes = (new DateTimeImmutable($inicioMes))->modify('+1 month')->format('Y-m-d');
        $rows = $this->db->fetchAll(
            "SELECT
                CAST(fc.folio AS CHAR) AS folio,
                LTRIM(RTRIM(fc.cod_vendedor_principal)) AS codVendedorPrincipal,
                LTRIM(RTRIM(fc.cod_vendedor_compartido)) AS codVendedorCompartido,
                fc.porcentaje,
                fc.monto_neto,
                fc.monto_asignado
             FROM factura_compartida fc
             WHERE fc.rol = 'compartido'
               AND fc.fecha >= ?
               AND fc.fecha < ?
               AND (
                 LTRIM(RTRIM(fc.cod_vendedor_principal)) IN ($placeholders)
                 OR LTRIM(RTRIM(fc.cod_vendedor_compartido)) IN ($placeholders)
               )",
            array_merge([$inicioMes, $finMes], $codes, $codes)
        );

        $folios = array_values(array_unique(array_filter(array_map(
            static fn(array $row): string => trim((string)($row['folio'] ?? '')),
            $rows
        ))));
        if (!$folios) {
            return [];
        }

        $folioTotals = $this->fetchSharedFolioCategoryTotals($folios, $mes, $anio);
        $adjustments = [];

        foreach ($rows as $row) {
            $folio = trim((string)($row['folio'] ?? ''));
            if ($folio === '' || !isset($folioTotals[$folio])) {
                continue;
            }

            $factor = ((float)($row['porcentaje'] ?? 0)) / 100.0;
            if ($factor <= 0.0) {
                $montoNeto = (float)($row['monto_neto'] ?? 0);
                $montoAsignado = (float)($row['monto_asignado'] ?? 0);
                if ($montoNeto > 0.0) {
                    $factor = $montoAsignado > 0.0 ? ($montoAsignado / $montoNeto) : 0.0;
                }
            }
            $factor = max(0.0, min(1.0, $factor));
            if ($factor <= 0.0) {
                continue;
            }

            $principal = trim((string)($row['codVendedorPrincipal'] ?? ''));
            $compartido = trim((string)($row['codVendedorCompartido'] ?? ''));
            $categoriasFolio = $folioTotals[$folio];

            if ($principal !== '' && in_array($principal, $codes, true)) {
                foreach ($categoriasFolio as $cta => $total) {
                    $adjustments[$principal][$cta] = ($adjustments[$principal][$cta] ?? 0.0) - ((float)$total * $factor);
                }
            }

            if ($compartido !== '' && in_array($compartido, $codes, true)) {
                foreach ($categoriasFolio as $cta => $total) {
                    $adjustments[$compartido][$cta] = ($adjustments[$compartido][$cta] ?? 0.0) + ((float)$total * $factor);
                }
            }
        }

        return $adjustments;
    }

    private function softlandDocumentBreakdown(array $vendCodes, int $mes, int $anio): array
    {
        $codes = $this->normalizeVendorCodes($vendCodes);
        if (!$codes) {
            return [
                'F' => ['folios' => 0, 'total' => 0],
                'N' => ['folios' => 0, 'total' => 0],
                'D' => ['folios' => 0, 'total' => 0],
            ];
        }

        $placeholders = implode(',', array_fill(0, count($codes), '?'));
        $rows = $this->db->fetchAll(
            "SELECT
                enc.Tipo AS tipo,
                COUNT(DISTINCT CONCAT(LTRIM(RTRIM(enc.Tipo)), '-', CAST(enc.Folio AS VARCHAR(50)))) AS folios,
                SUM(m.TotLinea) AS total
             FROM {$this->fuenteVentaComercial('[PRODIN].[softland].[iw_gsaen]',true)} enc
             INNER JOIN {$this->fuenteVentaComercial('[PRODIN].[softland].[iw_gmovi]',true)} m ON m.NroInt = enc.NroInt AND m.Tipo = enc.Tipo
             WHERE enc.CodVendedor IN ($placeholders)
               AND enc.Estado <> 'A'
               AND MONTH(enc.Fecha) = ?
               AND YEAR(enc.Fecha) = ?
               AND {$this->softlandVentaTiposSql('enc')}
             GROUP BY enc.Tipo",
            array_merge($codes, [$mes, $anio])
        );

        $breakdown = [
            'F' => ['folios' => 0, 'total' => 0],
            'N' => ['folios' => 0, 'total' => 0],
            'D' => ['folios' => 0, 'total' => 0],
        ];

        foreach ($rows as $row) {
            $tipo = strtoupper(trim((string)($row['tipo'] ?? '')));
            if (!isset($breakdown[$tipo])) {
                continue;
            }

            $breakdown[$tipo] = [
                'folios' => (int)($row['folios'] ?? 0),
                'total' => (int)round((float)($row['total'] ?? 0)),
            ];
        }

        return $breakdown;
    }

    private function discountPercent(float $lista, float $cobrado): float
    {
        $base = abs($lista);
        if ($base <= 0.0) {
            return 0.0;
        }

        return round((1 - (abs($cobrado) / $base)) * 100, 2);
    }

    private function fetchSharedMonthRows(array $vendCodes, int $mes, int $anio, ?array $assignments = null): array
    {
        $codes = $this->normalizeVendorCodes($vendCodes);
        if (!$codes) {
            return [];
        }

        $selected = [];
        foreach ($codes as $code) {
            $selected[$this->sharedCodeKey($code)] = true;
        }
        if ($assignments === null) {
            [$assignments] = $this->sharedMonthDetailAmounts($this->fetchSharedAssignments($codes, $mes, $anio, includeRelated: true));
        }
        $rows = array_values(array_filter(
            $assignments,
            fn(array $row): bool => isset($selected[$this->sharedCodeKey($row['codVendedorDestino'] ?? '')])
        ));

        return array_map(function (array $row): array {
            $monto = (float)($row['monto_asignado'] ?? 0);
            $montoReal = (float)($row['monto_real_asignado'] ?? $monto);
            $porcentaje = (float)($row['porcentaje'] ?? 0);
            return array_replace([
                'Folio' => (int)($row['folio'] ?? 0),
                'fecha_formato' => substr((string)($row['fecha'] ?? ''), 0, 10),
                'cliente' => trim((string)($row['cliente'] ?? '')),
                'CodAux' => '',
                'CodVendedor' => trim((string)($row['codVendedorDestino'] ?? '')),
                'Tipo' => strtoupper(trim((string)($row['tipoDocumento'] ?? 'F'))),
                'monto' => (int)round($monto),
                'venta_real_folio' => (int)round($montoReal),
                'venta_lista_folio' => (int)round($montoReal),
                'TotLineaReal' => (int)round($montoReal),
                'pct_descuento' => $montoReal != 0.0 ? round((1 - ($monto / $montoReal)) * 100, 2) : 0,
                'es_compartido' => true,
                'monto_asignado' => (int)round($monto),
                'porcentaje_asignado' => $porcentaje,
            ], isset($row['detalle_monto']) ? [
                'documento_compartido' => $this->sharedAllocationDocumentKey($row),
                'monto' => $row['detalle_monto'],
                'venta_real_folio' => $row['detalle_real'],
                'venta_lista_folio' => $row['detalle_real'],
                'TotLineaReal' => $row['detalle_real'],
                'monto_asignado' => $row['detalle_monto'],
            ] : []);
        }, $rows);
    }

    private function sharedMonthDetailAmounts(array $assignments): array
    {
        $groups = $retained = [];
        foreach ($assignments as $index => $assignment) {
            if ($this->isExplicitSharedAllocation($assignment)) {
                $groups[$this->sharedAllocationDocumentKey($assignment)][$index] = $assignment;
            }
        }
        foreach ($groups as $key => $group) {
            uasort($group, fn(array $a, array $b): int =>
                [$this->sharedCodeKey($a['codVendedorDestino']), $a['id'] ?? 0]
                <=> [$this->sharedCodeKey($b['codVendedorDestino']), $b['id'] ?? 0]);
            $document = reset($group);
            $assigned = array_sum(array_column($group, 'porcentaje'));
            if ($assigned > 100.000001) throw new RuntimeException('Las participaciones de un documento superan el 100%.', 409);
            $portions = array_map(static fn(array $row): float => (float)$row['porcentaje'] / 100, $group);
            $portions['origin'] = max(0.0, 1 - $assigned / 100);
            foreach (['monto_neto' => 'detalle_monto', 'monto_real_documento' => 'detalle_real'] as $source => $target) {
                $amount = (float)$document[$source];
                $parts = $remainders = [];
                foreach ($portions as $index => $portion) {
                    $exact = abs($amount) * $portion;
                    $parts[$index] = (int)floor($exact);
                    $remainders[$index] = $exact - $parts[$index];
                }
                arsort($remainders, SORT_NUMERIC);
                $difference = (int)round(abs($amount)) - array_sum($parts);
                foreach (array_slice(array_keys($remainders), 0, $difference) as $index) $parts[$index]++;
                foreach ($parts as $index => $value) {
                    $value *= $amount < 0 ? -1 : 1;
                    if ($index === 'origin') $retained[$key][$target] = $value;
                    else $assignments[$index][$target] = $value;
                }
            }
        }
        return [$assignments, $retained];
    }

    public function sharedCodeKey(mixed $value): string
    {
        $code = mb_strtoupper(trim((string)$value));
        if ($code !== '' && preg_match('/^\d+$/', $code)) {
            return ltrim($code, '0') ?: '0';
        }
        return $code;
    }

    public function sharedFolioKey(mixed $value): string
    {
        $folio = trim((string)$value);
        if ($folio !== '' && preg_match('/^\d+$/', $folio)) {
            return ltrim($folio, '0') ?: '0';
        }
        return mb_strtoupper($folio);
    }

    private function fetchSharedAssignments(array $vendCodes, int $mes, int $anio, ?array $rango = null, bool $includeRelated = false): array
    {
        $assignments = $this->cargarAsignacionesCompartidas($vendCodes, $mes, $anio, $rango, $includeRelated);
        [$folios, $origins] = $this->referenciasCompartidas($assignments);
        if (!$folios || !$origins) return $assignments;

        return $this->valorarAsignacionesCompartidas($assignments,
            $this->documentosCompartidos($folios, $origins, $mes, $anio, $rango));
    }

    private function cargarAsignacionesCompartidas(array $vendCodes, int $mes, int $anio, ?array $rango, bool $includeRelated = false): array
    {
        $codes = $this->normalizeVendorCodes($vendCodes);
        if (!$codes) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($codes), '?'));
        $periodFilter = $rango === null ? 'fc.mes = ? AND fc.anio = ?' : 'fc.fecha >= ? AND fc.fecha < ?';
        $vendorFilter = "(TRIM(fc.cod_vendedor_principal) IN ($placeholders) OR TRIM(fc.cod_vendedor_compartido) IN ($placeholders))";
        if ($includeRelated) {
            $vendorFilter = "EXISTS (
                SELECT 1 FROM factura_compartida related
                WHERE related.folio = fc.folio AND related.anio = fc.anio AND related.mes = fc.mes
                  AND TRIM(related.cod_vendedor_principal) = TRIM(fc.cod_vendedor_principal)
                  AND related.rol = 'compartido'
                  AND (TRIM(related.cod_vendedor_principal) IN ($placeholders)
                       OR TRIM(related.cod_vendedor_compartido) IN ($placeholders))
            )";
        }
        $assignments = $this->db->fetchAll(
            "SELECT
                fc.id,
                fc.folio,
                fc.fecha,
                fc.cliente,
                fc.monto_neto,
                fc.monto_asignado,
                fc.porcentaje,
                TRIM(fc.cod_vendedor_principal) AS codVendedorOrigen,
                TRIM(fc.cod_vendedor_compartido) AS codVendedorDestino
             FROM factura_compartida fc
              WHERE $vendorFilter
               AND $periodFilter
               AND fc.rol = 'compartido'
             ORDER BY fc.fecha DESC, fc.folio DESC, fc.id DESC",
            array_merge($codes, $codes, $rango ?? [$mes, $anio])
        );
        $assignments = $this->asignacionesComerciales($assignments,$rango[0] ?? $this->monthStart($anio,$mes),
            $rango[1] ?? (new DateTimeImmutable($this->monthStart($anio,$mes)))->modify('+1 month')->format('Y-m-d'),
            $includeRelated ? null : $codes);
        if (!$includeRelated) return $assignments;
        $selected = array_fill_keys(array_map($this->sharedCodeKey(...), $codes), true);
        $documents = [];
        foreach ($assignments as $assignment) {
            if (isset($selected[$this->sharedCodeKey($assignment['codVendedorOrigen'])])
                || isset($selected[$this->sharedCodeKey($assignment['codVendedorDestino'])])) {
                $documents[$this->sharedAllocationDocumentKey($assignment)] = true;
            }
        }
        return array_values(array_filter($assignments, fn(array $assignment): bool =>
            isset($documents[$this->sharedAllocationDocumentKey($assignment)])));
    }

    private function referenciasCompartidas(array $assignments): array
    {
        $folios = [];
        $origins = [];
        foreach ($assignments as $assignment) {
            $folio = trim((string)($assignment['folio'] ?? ''));
            $origin = trim((string)($assignment['codVendedorOrigen'] ?? ''));
            if ($folio !== '') {
                $folios[$folio] = true;
            }
            foreach ($this->normalizeVendorCodes([$origin]) as $code) {
                $origins[$code] = true;
            }
        }
        return [array_keys($folios), array_keys($origins)];
    }

    private function documentosCompartidos(array $folioValues, array $originValues, int $mes, int $anio, ?array $rango): array
    {
        if (!$folioValues || !$originValues) return [];
        // SQL Server permite como máximo 2100 parámetros por consulta.
        if (count($folioValues) + count($originValues) > 2098) {
            $rows = [];
            foreach (array_chunk($originValues, 250) as $origins) {
                foreach (array_chunk($folioValues, 1800) as $folios) {
                    array_push($rows, ...$this->documentosCompartidos($folios, $origins, $mes, $anio, $rango));
                }
            }
            return $rows;
        }
        $start = $rango[0] ?? $this->monthStart($anio, $mes);
        $end = $rango[1] ?? (new DateTimeImmutable($start))->modify('+1 month')->format('Y-m-d');
        [$filtro, $params] = $this->filtroDocumentosCompartidos($folioValues, $originValues, $start, $end);
        return $this->consultarDocumentosCompartidos($filtro, $params);
    }

    private function filtroDocumentosCompartidos(array $folios, array $origenes, string $desde, string $hasta): array
    {
        $folioPlaceholders = implode(',', array_fill(0, count($folios), '?'));
        $originPlaceholders = implode(',', array_fill(0, count($origenes), '?'));
        return ["(h.Fecha >= ? AND h.Fecha < ?
            AND h.Folio IN ($folioPlaceholders) AND LTRIM(RTRIM(h.CodVendedor)) IN ($originPlaceholders))",
            [$desde, $hasta, ...$folios, ...$origenes]];
    }

    private function consultarDocumentosCompartidos(string $filtro, array $params, bool $agruparMes = false): array
    {
        $columnaMes = $agruparMes ? 'MONTH(h.Fecha) AS mesCompartido,' : '';
        $grupoMes = $agruparMes ? ', MONTH(h.Fecha)' : '';
        $saleExpression = $this->commercialAmountSql('h.Tipo', 'm.TotLinea');
        $realExpression = $this->commercialAmountSql('h.Tipo', 'm.CantFacturada * ISNULL(t.PrecioVta, 0)');
        $stmt = $this->softland()->prepare(
            "SELECT $columnaMes
                h.CodVendedor AS codigoOrigen,
                CONVERT(varchar(50), h.Folio) AS folio,
                MIN(h.Tipo) AS tipoDocumento,
                SUM(CONVERT(decimal(38, 6), $saleExpression)) AS ventaDocumento,
                SUM(CONVERT(decimal(38, 6), $realExpression)) AS ventaRealDocumento
             FROM {$this->fuenteVentaComercial('[PRODIN].[softland].[iw_gsaen]',false)} h
             INNER JOIN {$this->fuenteVentaComercial('[PRODIN].[softland].[iw_gmovi]',false)} m
                ON m.NroInt = h.NroInt AND m.Tipo = h.Tipo
             INNER JOIN {$this->fuenteVentaComercial('[PRODIN].[softland].[iw_tprod]',false)} t
                ON t.CodProd = m.CodProd
             WHERE h.Tipo IN ('F', 'N', 'D')
               AND h.Estado <> 'A'
               AND ($filtro)
             GROUP BY h.CodVendedor, h.Folio$grupoMes"
        );
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        return $rows;
    }

    private function valorarAsignacionesCompartidas(array $assignments, array $rows): array
    {
        $documents = [];
        foreach ($rows as $row) {
            $key = $this->sharedCodeKey($row['codigoOrigen'] ?? '') . '|' . $this->sharedFolioKey($row['folio'] ?? '');
            $documents[$key] = [
                'tipo' => strtoupper(trim((string)($row['tipoDocumento'] ?? ''))),
                'venta' => (float)($row['ventaDocumento'] ?? 0),
                'ventaReal' => (float)($row['ventaRealDocumento'] ?? 0),
            ];
        }

        $assignedPercentages = [];
        foreach ($assignments as &$assignment) {
            $allocationKey = $this->sharedAllocationDocumentKey($assignment);
            $percentage = (float)($assignment['porcentaje'] ?? 0);
            $assignedPercentages[$allocationKey] = ($assignedPercentages[$allocationKey] ?? 0) + max(0, $percentage);
            if ($assignedPercentages[$allocationKey] > 100.000001) {
                throw new RuntimeException('Las participaciones de un documento superan el 100%.', 409);
            }
            $key = $this->sharedCodeKey($assignment['codVendedorOrigen'] ?? '') . '|' . $this->sharedFolioKey($assignment['folio'] ?? '');
            $document = $documents[$key] ?? null;
            if (isset($assignment['nroint_diferido'])) {
                // Las NC diferidas conservan su valorización de ajuste según el saldo congelado.
                $assignment['monto_real_documento'] = ($assignment['tipoDocumento'] === 'F' ? ($document['ventaReal'] ?? null) : null)
                    ?? $assignment['monto_neto'];
                $assignment['monto_real_asignado'] = $assignment['monto_real_documento'] * (float)$assignment['porcentaje'] / 100;
                continue;
            }
            if ($document === null) {
                $assignment['monto_real_asignado'] = (float)($assignment['monto_asignado'] ?? 0);
                continue;
            }
            $percentage = max(0.0, $percentage) / 100;
            $assignment['monto_neto'] = $document['venta'];
            $assignment['monto_asignado'] = $document['venta'] * $percentage;
            $assignment['tipoDocumento'] = $document['tipo'];
            $assignment['monto_real_documento'] = $document['ventaReal'];
            $assignment['monto_real_asignado'] = $document['ventaReal'] * $percentage;
        }
        unset($assignment);

        return $assignments;
    }

    private function sharedProductCategories(array $assignments, int $mes, int $anio, ?array $rango = null, string $dimension = 'categoria'): array
    {
        $folios = [];
        $originCodes = [];
        foreach ($assignments as $assignment) {
            $folio = trim((string)($assignment['folio'] ?? ''));
            $origin = trim((string)($assignment['codVendedorOrigen'] ?? ''));
            if ($folio === '' || $origin === '') {
                continue;
            }
            $folios[$folio] = true;
            foreach ($this->normalizeVendorCodes([$origin]) as $code) {
                $originCodes[$code] = true;
            }
        }
        if (!$folios || !$originCodes) {
            return [];
        }

        $folioValues = array_keys($folios);
        $codeValues = array_keys($originCodes);
        $folioPlaceholders = implode(',', array_fill(0, count($folioValues), '?'));
        $codePlaceholders = implode(',', array_fill(0, count($codeValues), '?'));
        $start = $this->monthStart($anio, $mes);
        $until = $rango === null ? 'DATEADD(MONTH, 1, ?)' : '?';
        [$expression, $join] = $this->commercialDimension($dimension);
        $group = $dimension === 'categoria' ? 't.CtaVentas' : $expression;
        $saleExpression = $this->commercialAmountSql('h.Tipo', 'm.TotLinea');
        $stmt = $this->softland()->prepare(
            "SELECT
                h.CodVendedor AS codVendedorOrigen,
                CONVERT(varchar(50), h.Folio) AS folio,
                $expression AS cuentaCategoria,
                SUM(CONVERT(decimal(38, 6), $saleExpression)) AS ventaProducto
             FROM {$this->fuenteVentaComercial('[PRODIN].[softland].[iw_gsaen]',true)} h
             INNER JOIN {$this->fuenteVentaComercial('[PRODIN].[softland].[iw_gmovi]',true)} m
                ON m.NroInt = h.NroInt AND m.Tipo = h.Tipo
             INNER JOIN {$this->fuenteVentaComercial('[PRODIN].[softland].[iw_tprod]',true)} t
                ON t.CodProd = m.CodProd
             $join
             WHERE h.Tipo IN ('F', 'N', 'D')
               AND h.Estado <> 'A'
               AND h.Fecha >= ?
               AND h.Fecha < $until
               AND h.Folio IN ($folioPlaceholders)
               AND LTRIM(RTRIM(h.CodVendedor)) IN ($codePlaceholders)
             GROUP BY h.CodVendedor, h.Folio, $group",
        );
        $stmt->execute(array_merge($rango ?? [$start, $start], $folioValues, $codeValues));

        $products = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $key = $this->sharedCodeKey($row['codVendedorOrigen'] ?? '') . '|' . $this->sharedFolioKey($row['folio'] ?? '');
            $account = trim((string)($row['cuentaCategoria'] ?? ''));
            $products[$key][$account] = ($products[$key][$account] ?? 0.0) + (float)($row['ventaProducto'] ?? 0);
        }
        return $products;
    }

    private function roundedCategoryRows(array $grouped, float $expectedTotal): array
    {
        $rounded = [];
        $remainders = [];
        foreach ($grouped as $category => $amount) {
            if (abs((float)$amount) < 0.000001) {
                continue;
            }
            $integer = (int)round((float)$amount);
            $rounded[$category] = $integer;
            $remainders[$category] = (float)$amount - $integer;
        }

        $difference = (int)round($expectedTotal) - array_sum($rounded);
        if ($difference !== 0 && $rounded) {
            $direction = $difference > 0 ? 1 : -1;
            uasort($remainders, static fn(float $a, float $b): int => $direction > 0 ? ($b <=> $a) : ($a <=> $b));
            $categories = array_keys($remainders);
            for ($index = 0; $difference !== 0; $index++) {
                $category = $categories[$index % count($categories)];
                $rounded[$category] += $direction;
                $difference -= $direction;
            }
        }

        $rows = [];
        $total = (int)round($expectedTotal);
        foreach ($rounded as $category => $amount) {
            $rows[] = [
                'categoria' => $category,
                'total' => $amount,
                'participacion' => $total > 0 ? round(($amount / $total) * 100, 2) : 0,
            ];
        }
        usort($rows, static fn(array $a, array $b): int => $b['total'] <=> $a['total']);
        return $rows;
    }

    private function sharedCategoryDistribution(
        array $vendCodes,
        int $mes,
        int $anio,
        array $assignments,
        array $productCategories,
        array $codeTypeMap = [],
        ?array $rango = null,
        string $dimension = 'categoria',
        ?array $teamTypes = null,
        array $teamBaseCodes = []
    ): array
    {
        $codes = $this->normalizeVendorCodes($vendCodes);
        if (!$codes) {
            return [];
        }

        $categoryRows = $dimension === 'categoria' ? $this->db->fetchAll('SELECT Cta, Categoria FROM categoriasproducto') : [];
        $categoryMap = [];
        foreach ($categoryRows as $row) {
            $account = trim((string)($row['Cta'] ?? ''));
            if ($account !== '') {
                $categoryMap[$account] = trim((string)($row['Categoria'] ?? '')) ?: 'Otros';
            }
        }

        $placeholders = implode(',', array_fill(0, count($codes), '?'));
        $start = $this->monthStart($anio, $mes);
        $until = $rango === null ? 'DATEADD(MONTH, 1, ?)' : '?';
        [$expression, $join] = $this->commercialDimension($dimension);
        $group = $dimension === 'categoria' ? 't.CtaVentas' : $expression;
        $saleExpression = $this->commercialAmountSql('h.Tipo', 'm.TotLinea');
        $stmt = $this->softland()->prepare(
            "SELECT
                h.CodVendedor AS codigoVendedor,
                $expression AS cuentaCategoria,
                SUM(CONVERT(decimal(38, 6), $saleExpression)) AS total
             FROM {$this->fuenteVentaComercial('[PRODIN].[softland].[iw_gsaen]',false)} h
             INNER JOIN {$this->fuenteVentaComercial('[PRODIN].[softland].[iw_gmovi]',false)} m
                ON m.NroInt = h.NroInt AND m.Tipo = h.Tipo
             INNER JOIN {$this->fuenteVentaComercial('[PRODIN].[softland].[iw_tprod]',false)} t
                ON t.CodProd = m.CodProd
             $join
             WHERE LTRIM(RTRIM(h.CodVendedor)) IN ($placeholders)
               AND h.Tipo IN ('F', 'N', 'D')
               AND h.Estado <> 'A'
               AND h.Fecha >= ?
               AND h.Fecha < $until
             GROUP BY h.CodVendedor, $group"
        );
        $stmt->execute(array_merge($codes, $rango ?? [$start, $start]));

        $grouped = [];
        $ownTotal = 0.0;
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $account = trim((string)($row['cuentaCategoria'] ?? ''));
            $category = $categoryMap[$account] ?? ($account !== '' ? $account : 'Otros');
            $code = trim((string)($row['codigoVendedor'] ?? ''));
            if ($teamTypes === null) {
                $factor = $this->vendorCodeParticipationFactor($this->vendorCodeType($code, $codeTypeMap));
            } else {
                $key = $this->sharedCodeKey($code);
                if (mb_strtoupper($code) !== ($teamBaseCodes[$key] ?? null)) continue;
                $factor = array_sum(array_map($this->vendorCodeParticipationFactor(...), $teamTypes[$key] ?? []));
            }
            $amount = (float)($row['total'] ?? 0) * $factor;
            $grouped[$category] = ($grouped[$category] ?? 0.0) + $amount;
            $ownTotal += $amount;
        }

        $selected = [];
        foreach ($codes as $code) {
            $selected[$this->sharedCodeKey($code)] = true;
        }
        $sharedDelta = 0.0;
        $restoredDocuments = [];
        foreach ($assignments as $assignment) {
            $originKey = $this->sharedCodeKey($assignment['codVendedorOrigen'] ?? '');
            $destinationKey = $this->sharedCodeKey($assignment['codVendedorDestino'] ?? '');
            $amount = (float)($assignment['monto_asignado'] ?? 0);
            $originTypes = $teamTypes !== null ? ($teamTypes[$originKey] ?? [])
                : (isset($selected[$originKey]) ? [$this->vendorCodeType($assignment['codVendedorOrigen'], $codeTypeMap)] : []);
            $receivers = $teamTypes !== null ? count($teamTypes[$destinationKey] ?? []) : (int)isset($selected[$destinationKey]);
            $delta = $amount * $receivers;
            $explicit = $this->isExplicitSharedAllocation($assignment);
            $allocationKey = $this->sharedAllocationDocumentKey($assignment);
            foreach ($originTypes as $type) {
                $delta -= $this->sharedOutgoingAmount($amount, $type, $explicit);
                if ($explicit && !isset($restoredDocuments[$allocationKey])) {
                    $delta += (float)$assignment['monto_neto'] * (1 - $this->vendorCodeParticipationFactor($type));
                }
            }
            if ($explicit) $restoredDocuments[$allocationKey] = true;
            if (abs($delta) < 0.000001) {
                continue;
            }

            $sharedDelta += $delta;
            $documentKey = $originKey . '|' . $this->sharedFolioKey($assignment['folio'] ?? '');
            $accounts = $productCategories[$documentKey] ?? [];
            $documentTotal = array_sum($accounts);
            if (!$accounts || abs($documentTotal) < 0.000001) {
                $grouped['Otros'] = ($grouped['Otros'] ?? 0.0) + $delta;
                continue;
            }

            foreach ($accounts as $account => $lineAmount) {
                $category = $categoryMap[trim((string)$account)] ?? (trim((string)$account) !== '' ? trim((string)$account) : 'Otros');
                $grouped[$category] = ($grouped[$category] ?? 0.0) + ($delta * ((float)$lineAmount / $documentTotal));
            }
        }

        return $teamTypes === null ? $this->roundedCategoryRows($grouped, $ownTotal + $sharedDelta) : $grouped;
    }

    private function sharedSalesOriginSummary(array $vendCodes, array $assignments, array $productCategories): array
    {
        $selected = [];
        foreach ($this->normalizeVendorCodes($vendCodes) as $code) {
            $selected[$this->sharedCodeKey($code)] = true;
        }

        $grouped = [];
        foreach ($assignments as $assignment) {
            $destinationKey = $this->sharedCodeKey($assignment['codVendedorDestino'] ?? '');
            if (!isset($selected[$destinationKey])) {
                continue;
            }
            $origin = trim((string)($assignment['codVendedorOrigen'] ?? ''));
            $originKey = $this->sharedCodeKey($origin);
            $folioKey = $this->sharedFolioKey($assignment['folio'] ?? '');
            $assignedAmount = (float)($assignment['monto_asignado'] ?? 0);
            $grouped[$originKey]['codigo'] = $origin;
            $grouped[$originKey]['ventaCompartida'] = ($grouped[$originKey]['ventaCompartida'] ?? 0.0) + $assignedAmount;
            $grouped[$originKey]['folios'][$folioKey] = true;
            $realAmount = (float)($assignment['monto_real_asignado'] ?? $assignment['monto_asignado'] ?? 0);
            $grouped[$originKey]['ventaReal'] = ($grouped[$originKey]['ventaReal'] ?? 0.0) + $realAmount;
        }

        $total = array_reduce($grouped, static fn(float $sum, array $row): float => $sum + (float)($row['ventaCompartida'] ?? 0), 0.0);
        $totalReal = array_reduce($grouped, static fn(float $sum, array $row): float => $sum + (float)($row['ventaReal'] ?? 0), 0.0);
        $items = [];
        foreach ($grouped as $row) {
            $amount = (float)($row['ventaCompartida'] ?? 0);
            $code = (string)($row['codigo'] ?? '');
            $items[] = [
                'vendedorOrigen' => $this->getVendorName($code),
                'codigo' => $code,
                'folios' => count($row['folios'] ?? []),
                'ventaCompartida' => (int)round($amount),
                'ventaReal' => (int)round((float)($row['ventaReal'] ?? 0)),
                'participacion' => $total > 0 ? round(($amount / $total) * 100, 2) : 0,
            ];
        }
        usort($items, static fn(array $a, array $b): int => $b['ventaCompartida'] <=> $a['ventaCompartida']);

        return [
            'items' => $items,
            'totalVentaCompartida' => (int)round($total),
            'totalVentaReal' => (int)round($totalReal),
        ];
    }

    private function fetchSharedVendorBalances(array $vendCodes, int $mes, int $anio, ?array $rango = null): array
    {
        $codes = $this->normalizeVendorCodes($vendCodes);
        if (!$codes) {
            return [];
        }
        return $this->sharedVendorBalancesFromAssignments($codes, $this->fetchSharedAssignments($codes, $mes, $anio, $rango));
    }

    private function saldosCompartidosEvolucion(array $filasPorMes, array $vendCodes, int $anio): array
    {
        $asignaciones = $referencias = $codigos = $documentos = [];
        $lotes = [];
        $filtros = $params = [];
        foreach (range(1, 12) as $mes) {
            // Misma selección por mes que applySharedSalesToVendorRows, incluidas variantes de un código.
            $codigosBase = [];
            foreach ($filasPorMes[$mes] ?? [] as $fila) {
                $codigo = trim((string)$fila['codigoVendedor']);
                if ($codigo !== '') $codigosBase[$this->sharedCodeKey($codigo)] = $codigo;
            }
            $codigos[$mes] = $this->normalizeVendorCodes([...array_values($codigosBase), ...$vendCodes]);
            $asignaciones[$mes] = $this->cargarAsignacionesCompartidas($codigos[$mes], $mes, $anio, null);
            $referencias[$mes] = [$folios, $origenes] = $this->referenciasCompartidas($asignaciones[$mes]);
            if (!$folios || !$origenes) continue;
            if (count($folios) + count($origenes) > 2098) {
                $documentos[$mes] = $this->documentosCompartidos($folios, $origenes, $mes, $anio, null);
                continue;
            }
            $desde = $this->monthStart($anio, $mes);
            $hasta = (new DateTimeImmutable($desde))->modify('+1 month')->format('Y-m-d');
            [$filtro, $valores] = $this->filtroDocumentosCompartidos($folios, $origenes, $desde, $hasta);
            if (count($params) + count($valores) > 2100) {
                $lotes[] = [implode(' OR ', $filtros), $params];
                $filtros = $params = [];
            }
            $filtros[] = $filtro;
            array_push($params, ...$valores);
        }
        if ($filtros) $lotes[] = [implode(' OR ', $filtros), $params];
        foreach ($lotes as [$filtro, $params]) {
            foreach ($this->consultarDocumentosCompartidos($filtro, $params, true) as $fila) {
                $documentos[(int)$fila['mesCompartido']][] = $fila;
            }
        }

        $saldos = [];
        foreach ($asignaciones as $mes => $mesAsignaciones) {
            $filas = $documentos[$mes] ?? [];
            $claves = [];
            foreach ($filas as $fila) {
                $clave = $this->sharedCodeKey($fila['codigoOrigen']) . '|' . $this->sharedFolioKey($fila['folio']);
                if (isset($fila['mesCompartido'], $claves[$clave])) {
                    // Si la normalización colisiona, conservar la resolución de la consulta mensual.
                    [$folios, $origenes] = $referencias[$mes];
                    $filas = $this->documentosCompartidos($folios, $origenes, $mes, $anio, null);
                    break;
                }
                $claves[$clave] = true;
            }
            $saldos[$mes] = $this->sharedVendorBalancesFromAssignments($codigos[$mes],
                $this->valorarAsignacionesCompartidas($mesAsignaciones, $filas));
        }
        return $saldos;
    }

    private function sharedVendorBalancesFromAssignments(array $codes, array $assignments): array
    {
        $balances = [];
        $restoredDocuments = [];

        $selected = [];
        foreach ($codes as $code) {
            $selected[$this->sharedCodeKey($code)] = true;
        }
        foreach ($assignments as $assignment) {
            $saleAmount = (float)($assignment['monto_asignado'] ?? 0);
            $realAmount = (float)($assignment['monto_real_asignado'] ?? $saleAmount);
            $folioKey = $this->sharedFolioKey($assignment['folio'] ?? '');
            foreach ([
                ['direction' => 'outgoing', 'code' => $assignment['codVendedorOrigen'] ?? ''],
                ['direction' => 'incoming', 'code' => $assignment['codVendedorDestino'] ?? ''],
            ] as $side) {
                $code = trim((string)$side['code']);
                $key = $this->sharedCodeKey($code);
                if ($code === '' || !isset($selected[$key])) {
                    continue;
                }
                $direction = $side['direction'];
                $balances[$key]['codigo'] = $code;
                $balances[$key][$direction] = ($balances[$key][$direction] ?? 0.0) + $saleAmount;
                $balances[$key][$direction . '_real'] = ($balances[$key][$direction . '_real'] ?? 0.0) + $realAmount;
                $balances[$key][$direction . '_folios'][$folioKey] = true;
                if ($direction !== 'outgoing' || !$this->isExplicitSharedAllocation($assignment)) continue;
                $balances[$key]['explicit_outgoing'] = ($balances[$key]['explicit_outgoing'] ?? 0.0) + $saleAmount;
                $balances[$key]['explicit_outgoing_real'] = ($balances[$key]['explicit_outgoing_real'] ?? 0.0) + $realAmount;
                $document = $this->sharedAllocationDocumentKey($assignment);
                if (isset($restoredDocuments[$document])) continue;
                $restoredDocuments[$document] = true;
                $balances[$key]['explicit_base'] = ($balances[$key]['explicit_base'] ?? 0.0) + (float)$assignment['monto_neto'];
                $balances[$key]['explicit_base_real'] = ($balances[$key]['explicit_base_real'] ?? 0.0) + (float)$assignment['monto_real_documento'];
            }
        }
        foreach ($balances as &$balance) {
            $balance['outgoing_folios'] = count($balance['outgoing_folios'] ?? []);
            $balance['incoming_folios'] = count($balance['incoming_folios'] ?? []);
        }
        unset($balance);

        return $balances;
    }

    private function isExplicitSharedAllocation(array $assignment): bool
    {
        return isset($assignment['monto_real_documento']) && (float)($assignment['porcentaje'] ?? 0) > 0;
    }

    private function sharedAllocationDocumentKey(array $assignment): string
    {
        return implode('|', [
            $this->sharedCodeKey($assignment['codVendedorOrigen'] ?? ''),
            $this->sharedFolioKey($assignment['folio'] ?? ''),
            $assignment['tipoDocumento'] ?? 'F',
            substr((string)($assignment['fecha'] ?? ''), 0, 7),
        ]);
    }

    private function sharedOriginAdjustment(array $balance, string $type): array
    {
        $restore = 1.0 - $this->vendorCodeParticipationFactor($type);
        $explicit = (float)($balance['explicit_outgoing'] ?? 0);
        $explicitReal = (float)($balance['explicit_outgoing_real'] ?? 0);
        return [
            $restore * (float)($balance['explicit_base'] ?? 0),
            $restore * (float)($balance['explicit_base_real'] ?? 0),
            $explicit + $this->sharedOutgoingAmount(($balance['outgoing'] ?? 0) - $explicit, $type),
            $explicitReal + $this->sharedOutgoingAmount(($balance['outgoing_real'] ?? $balance['outgoing'] ?? 0) - $explicitReal, $type),
        ];
    }

    private function fetchSharedMonthlyBalances(array $vendCodes, int $anio, array $codeTypeMap = []): array
    {
        $codes = $this->normalizeVendorCodes($vendCodes);
        if (!$codes) {
            return [];
        }

        $balances = [];
        foreach (range(1, 12) as $mes) {
            $monthBalance = 0.0;
            foreach ($this->fetchSharedVendorBalances($codes, $mes, $anio) as $balance) {
                $type = $this->vendorCodeType($balance['codigo'] ?? '', $codeTypeMap);
                [$base, , $outgoing] = $this->sharedOriginAdjustment($balance, $type);
                $monthBalance += (float)($balance['incoming'] ?? 0) + $base - $outgoing;
            }
            $balances[$mes] = $monthBalance;
        }

        return $balances;
    }

    public function applySharedSalesToVendorRows(
        array $rows,
        int $mes,
        int $anio,
        array $extraCodes = [],
        array $codeTypeMap = [],
        ?array $rango = null,
        ?array $balances = null
    ): array
    {
        $byCode = [];
        foreach ($rows as $row) {
            $code = trim((string)($row['codigoVendedor'] ?? ''));
            if ($code === '') {
                continue;
            }
            $key = $this->sharedCodeKey($code);
            $type = $this->vendorCodeType($code, $codeTypeMap);
            $factor = $this->vendorCodeParticipationFactor($type);
            $byCode[$key] = [
                'codigoVendedor' => $code,
                'nombreVendedor' => trim((string)($row['nombreVendedor'] ?? $row['descripcion'] ?? '')) ?: $code,
                'venta' => (float)($row['venta'] ?? $row['neto'] ?? 0) * $factor,
                'ventaReal' => (float)($row['ventaReal'] ?? 0) * $factor,
                'ventaBaseAtribuida' => (float)($row['venta'] ?? $row['neto'] ?? 0) * $factor,
                'ventaRealBaseAtribuida' => (float)($row['ventaReal'] ?? 0) * $factor,
                'ventaCompartidaRecibida' => 0.0,
                'ventaRealCompartidaRecibida' => 0.0,
                'ventaCompartidaEntregada' => 0.0,
                'ventaRealCompartidaEntregada' => 0.0,
                'tipoCodigo' => $type,
            ];
        }
        $codes = array_values(array_unique(array_merge(
            array_column($byCode, 'codigoVendedor'),
            array_map(static fn(mixed $code): string => trim((string)$code), $extraCodes)
        )));
        foreach ($balances ?? $this->fetchSharedVendorBalances($codes, $mes, $anio, $rango) as $key => $balance) {
            $code = trim((string)($balance['codigo'] ?? $key));
            if (!isset($byCode[$key])) {
                $byCode[$key] = [
                    'codigoVendedor' => $code,
                    'nombreVendedor' => $code,
                    'venta' => 0.0,
                    'ventaReal' => 0.0,
                    'ventaBaseAtribuida' => 0.0,
                    'ventaRealBaseAtribuida' => 0.0,
                    'ventaCompartidaRecibida' => 0.0,
                    'ventaRealCompartidaRecibida' => 0.0,
                    'ventaCompartidaEntregada' => 0.0,
                    'ventaRealCompartidaEntregada' => 0.0,
                    'tipoCodigo' => $this->vendorCodeType($code, $codeTypeMap),
                ];
            }
            $type = $byCode[$key]['tipoCodigo'] ?? '';
            $incoming = (float)($balance['incoming'] ?? 0);
            $incomingReal = (float)($balance['incoming_real'] ?? $balance['incoming'] ?? 0);
            [$base, $baseReal, $outgoing, $outgoingReal] = $this->sharedOriginAdjustment($balance, $type);
            $byCode[$key]['ventaBaseAtribuida'] += $base;
            $byCode[$key]['ventaRealBaseAtribuida'] += $baseReal;
            $byCode[$key]['ventaCompartidaRecibida'] += $incoming;
            $byCode[$key]['ventaRealCompartidaRecibida'] += $incomingReal;
            $byCode[$key]['ventaCompartidaEntregada'] += $outgoing;
            $byCode[$key]['ventaRealCompartidaEntregada'] += $outgoingReal;
            $byCode[$key]['venta'] += $base + $incoming - $outgoing;
            $byCode[$key]['ventaReal'] += $baseReal + $incomingReal - $outgoingReal;
        }

        return array_values($byCode);
    }

    public function metaMensualEfectiva(int $usuarioId, int $anio, int $mes): ?float
    {
        $meta = $this->fetchMetaMes($usuarioId,$anio,$mes);
        return $meta['tipo_periodo'] === null ? null : $meta['meta_mes'];
    }

    public function metasMensualesEfectivas(array $userIds, int $anio, int $mes): array
    {
        if (!$userIds) return [];
        $in = implode(',', array_fill(0, count($userIds), '?'));
        $rows = $this->db->fetchAll(
            "SELECT vm.usuario_id, vm.meta
             FROM vendedor_meta vm
             WHERE vm.usuario_id IN ($in) AND COALESCE(vm.activo, 1) = 1
               AND ((vm.tipo_periodo = 'mensual' AND vm.fecha = ?)
                 OR (vm.tipo_periodo = 'anual' AND YEAR(vm.fecha) = ?))
             ORDER BY vm.usuario_id, CASE WHEN vm.tipo_periodo = 'mensual' THEN 0 ELSE 1 END, vm.fecha ASC, vm.id ASC",
            [...$userIds, $this->monthStart($anio, $mes), $anio]
        );
        $result = [];
        foreach ($rows as $row) $result[$row['usuario_id']] ??= (float)$row['meta'];
        return $result;
    }

    public function ventasAtribuidasPorEquipo(array $equipo, int $mes, int $anio, array $rango, bool $usarDashboardVentas = false): array
    {
        if ($usarDashboardVentas) {
            $start = $this->monthStart($anio, $mes);
            $end = (new DateTimeImmutable($start))->modify('+1 month')->format('Y-m-d');
            $periodo = $rango === [$start, $end] ? null : $rango;
            return $this->ventasDashboardPorEquipo(array_keys($equipo), $mes, $anio, $periodo);
        }
        $codes = $this->normalizeVendorCodes(array_column(array_merge([], ...$equipo),'cod_vendedor'));
        if (!$codes) return [];
        $ventas = $this->ventasBaseComercial($codes, $rango);
        $balances = $this->fetchSharedVendorBalances($codes, $mes, $anio, $rango);
        $result = [];
        foreach ($equipo as $id=>$relaciones) {
            $individual = $this->normalizeVendorCodes(array_column($relaciones,'cod_vendedor'));
            $keys = array_flip(array_map($this->sharedCodeKey(...),$individual));
            $result[$id] = $this->applySharedSalesToVendorRows(array_values(array_intersect_key($ventas,$keys)),$mes,$anio,
                $individual,$this->vendorCodeTypeMap($relaciones),$rango,array_intersect_key($balances,$keys));
        }
        return $result;
    }

    public function resumenComercialMuestras(array $equipo, array $relaciones, array $rango): array
    {
        $ventas = [];
        foreach ($this->rangosComercialesMuestras($rango) as [$mes,$anio,$periodo]) {
            foreach ($this->ventasAtribuidasPorEquipo($equipo, $mes, $anio, $periodo, true) as $id => $filas) {
                $ventas[$id] = ($ventas[$id] ?? 0.0) + round(array_sum(array_column($filas, 'venta')));
            }
        }
        $clientes = $this->clientesComercialesMuestras($relaciones, $rango);
        $resultado = [];
        foreach ($equipo as $id => $_) {
            $nuevos = $clientes[$id]['nuevos'] ?? [];
            $recuperados = $clientes[$id]['recuperados'] ?? [];
            $resultado[$id] = [
                'venta'=>$ventas[$id] ?? 0.0,
                'clientesNuevos'=>count($nuevos),
                'ventaClientesNuevos'=>array_sum(array_column($nuevos, 'ventaClp')),
                'clientesRecuperados'=>count($recuperados),
                'ventaClientesRecuperados'=>array_sum(array_column($recuperados, 'ventaClp')),
            ];
        }
        return $resultado;
    }

    private function rangosComercialesMuestras(array $rango): iterable
    {
        for ($inicio = $rango[0]; $inicio < $rango[1]; $inicio = $fin) {
            $fecha = new DateTimeImmutable($inicio);
            $fin = min($rango[1], $fecha->modify('first day of next month')->format('Y-m-d'));
            yield [(int)$fecha->format('n'), (int)$fecha->format('Y'), [$inicio,$fin]];
        }
    }

    public function clientesComercialesMuestras(array $relaciones, array $rango): array
    {
        [$documentos, $sinDetalle] = $this->documentosComercialesMuestras($relaciones, $rango);
        $periodos = [];
        foreach ($documentos as $documento) $periodos[substr($documento['fecha'],0,7)] = true;
        $eventos = [];
        foreach ($this->rangosComercialesMuestras($rango) as [$mes,$anio,$periodo]) {
            if (!isset($periodos[substr($periodo[0],0,7)])) continue;
            $clasificacion = $this->concursoClientes($relaciones, $mes, allDetails:true, rango:$periodo, anio:$anio);
            array_push($eventos, ...$clasificacion['clientes']);
        }
        $resultado = [];
        foreach ($sinDetalle as $id => $_) $resultado[$id]['ajustesSinDetalle'] = true;
        if (!$eventos) return $resultado;
        $codigos = array_merge(array_column($eventos, 'clienteCodigo'), array_column($documentos, 'clienteCodigo'));
        $identidades = $this->firstPurchasesByRut(array_values(array_unique($codigos)));
        $identidad = static fn(string $codigo): string => $identidades[$codigo]['Identidad'] ?? 'COD:'.$codigo;
        $ventas = $grupos = [];
        foreach ($documentos as $documento) {
            $codigo = $documento['clienteCodigo'];
            $ventas[$documento['usuarioId']][$codigo] = ($ventas[$documento['usuarioId']][$codigo] ?? 0.0) + $documento['venta'];
            $grupos[$documento['usuarioId']][$identidad($codigo)][$codigo] = true;
        }
        foreach ($eventos as $evento) {
            $id = $evento['usuarioId'];
            $codigo = (string)$evento['clienteCodigo'];
            $tipo = $evento['categoria'];
            $clave = $tipo === 'nuevos' ? $identidad($codigo) : $codigo;
            $codigosCliente = $tipo === 'nuevos' ? array_keys($grupos[$id][$clave] ?? []) : [$codigo];
            if (array_intersect_key($sinDetalle[$id] ?? [], array_fill_keys($codigosCliente, true))) continue;
            $venta = array_sum(array_intersect_key($ventas[$id] ?? [], array_fill_keys($codigosCliente, true)));
            if ($venta <= 0.000001) continue;
            $principal = $tipo === 'nuevos' ? (string)($identidades[$codigo]['CodAuxPrimero'] ?? $codigo) : $codigo;
            $resultado[$id][$tipo][$principal] ??= [
                'codigo'=>$principal, 'cliente'=>$evento['cliente'], 'ultimaCompra'=>$evento['ultimaCompra'],
                'venta'=>$venta, 'ventaClp'=>round($venta), 'codigos'=>array_map('strval', $codigosCliente),
            ];
        }
        return $resultado;
    }

    public function productosComercialesMuestras(array $relaciones, array $rango, array $cliente): array
    {
        [$lineas] = $this->documentosComercialesMuestras($relaciones, $rango, $cliente['codigos']);
        $productos = [];
        foreach ($lineas as $linea) {
            $codigo = $linea['productoCodigo'];
            $productos[$codigo] ??= ['codigo'=>$codigo, 'producto'=>$linea['producto'], 'cantidad'=>0.0, 'venta'=>0.0];
            $productos[$codigo]['cantidad'] += $linea['cantidad'];
            $productos[$codigo]['venta'] += $linea['venta'];
        }
        $completo = abs(array_sum(array_column($productos, 'venta')) - $cliente['venta']) < 0.000001;
        return ['productos'=>$completo ? array_values($productos) : [], 'desgloseDisponible'=>$completo];
    }

    private function documentosComercialesMuestras(array $relaciones, array $rango, array $clientes = []): array
    {
        $filas = $sinDetalle = [];
        foreach ($this->rangosComercialesMuestras($rango) as [$mes,$anio,$periodo]) {
            [$documentos,$ajustes] = $this->atribuirDocumentosMuestras($relaciones, $mes, $anio, $periodo, $clientes);
            array_push($filas, ...$documentos);
            foreach ($ajustes as $id=>$codigos) $sinDetalle[$id] = ($sinDetalle[$id] ?? []) + $codigos;
        }
        return [$filas,$sinDetalle];
    }

    private function atribuirDocumentosMuestras(array $relaciones, int $mes, int $anio, array $rango, array $clientes): array
    {
        $owners = $types = $base = [];
        foreach ($relaciones as $relacion) {
            $codigo = (string)$relacion['codigoAsociado'];
            $id = (int)$relacion['usuarioId'];
            if ($codigo === '') continue;
            $key = $this->sharedCodeKey($codigo);
            $owners[$key][$id] = true;
            $types[$id][$key] = $relacion['tipo'];
            $base[strtoupper($codigo)][$id] = true;
        }
        $codigos = array_unique(array_column($relaciones, 'codigoAsociado'));
        if (!$owners) return [[], []];
        $inicioMes = $this->monthStart($anio, $mes);
        $mesCompleto = $rango === [$inicioMes, (new DateTimeImmutable($inicioMes))->modify('+1 month')->format('Y-m-d')];
        $asignaciones = $this->fetchSharedAssignments($codigos, $mes, $anio, $mesCompleto ? null : $rango);
        $compartidas = [];
        foreach ($asignaciones as $asignacion) {
            $origen = $asignacion['codVendedorOrigen'];
            $codigos[] = $origen;
            $clave = $this->sharedCodeKey($origen).'|'.$this->sharedFolioKey($asignacion['folio']);
            $compartidas[$clave][] = $asignacion + ['destino'=>$asignacion['codVendedorDestino']];
        }
        $documentos = $this->filasDocumentoMuestras($this->normalizeVendorCodes($codigos), $rango, $clientes);
        $porFolio = [];
        foreach ($documentos as $documento) {
            $clave = $this->sharedCodeKey($documento['codigoVendedor']).'|'.$this->sharedFolioKey($documento['folio']);
            $porFolio[$clave][$documento['tipo'].'|'.$documento['NroInt']][] = $documento;
        }
        $filas = $sinDetalle = [];
        foreach ($porFolio + $compartidas as $folio => $_) {
            $docs = $porFolio[$folio] ?? [];
            $shares = $compartidas[$folio] ?? [];
            foreach ($docs as $lineas) {
                $doc = $lineas[0];
                $codigo = $this->sharedCodeKey($doc['codigoVendedor']);
                $directos = $base[strtoupper($doc['codigoVendedor'])] ?? [];
                $distribuibles = [];
                $total = array_sum(array_column($lineas, 'original'));
                foreach ($shares as $i => $share) {
                    $factor = max(0.0,min(100.0,(float)$share['porcentaje'])) / 100;
                    if (count($docs) === 1 && ($share['tipoDocumento'] ?? $doc['tipo']) === $doc['tipo']
                        && ($share['nroint_diferido'] ?? $doc['NroInt']) == $doc['NroInt']
                        && abs((float)$share['monto_asignado'] - $total * $factor) < 0.000001) {
                        $distribuibles[] = $share;
                        unset($shares[$i]);
                    }
                }
                $propietarios = $owners;
                $propietarios[$codigo] = $directos;
                foreach ($lineas as $linea) {
                    foreach ($this->clientDocumentAttributions($linea, $propietarios, $types, $distribuibles) as $id => $atribucion) {
                        $filas[] = array_replace($linea, ['usuarioId'=>$id, 'venta'=>$atribucion['amount'],
                            'cantidad'=>(float)($linea['cantidad'] ?? 0) * $atribucion['factor']]);
                    }
                }
            }
            foreach ($shares as $share) {
                if (abs((float)$share['monto_asignado']) < 0.000001) continue;
                $afectados = ($owners[$this->sharedCodeKey($share['codVendedorOrigen'])] ?? [])
                    + ($owners[$this->sharedCodeKey($share['destino'])] ?? []);
                foreach ($afectados as $id => $_) {
                    $sinDetalle[$id] ??= [];
                    foreach ($docs as $lineas) $sinDetalle[$id][$lineas[0]['clienteCodigo']] = true;
                }
            }
        }
        return [$filas, $sinDetalle];
    }

    private function filasDocumentoMuestras(array $codigos, array $rango, array $clientes): array
    {
        $porProducto = (bool)$clientes;
        $monto = $this->commercialAmountSql('h.Tipo', 'm.TotLinea');
        $cantidad = $this->commercialAmountSql('h.Tipo', 'm.CantFacturada');
        $columnas = $porProducto ? ", RTRIM(m.CodProd) AS productoCodigo, MAX(RTRIM(t.DesProd)) AS producto,
            SUM(CONVERT(decimal(38,6),$cantidad)) AS cantidad" : '';
        $grupo = $porProducto ? ', RTRIM(m.CodProd)' : '';
        $base = [];
        foreach (array_chunk($codigos, 1000) as $lote) {
            foreach (array_chunk($clientes ?: [null], 1000) as $grupoClientes) {
                $params = [];
                $in = $this->inClause($lote, $params);
                array_push($params, ...$rango);
                $filtro = $porProducto ? ' AND LTRIM(RTRIM(h.CodAux)) IN ('.$this->inClause($grupoClientes, $params).')' : '';
                $sql = "SELECT LTRIM(RTRIM(h.CodVendedor)) AS codigoVendedor, LTRIM(RTRIM(h.CodAux)) AS clienteCodigo,
                    h.Tipo AS tipo, h.NroInt, h.Folio AS folio, CONVERT(varchar(10), h.Fecha, 23) AS fecha,
                    SUM(CONVERT(decimal(38,6),$monto)) AS original $columnas
                    FROM [PRODIN].[softland].[iw_gsaen] h JOIN [PRODIN].[softland].[iw_gmovi] m ON m.NroInt=h.NroInt AND m.Tipo=h.Tipo
                    JOIN [PRODIN].[softland].[iw_tprod] t ON t.CodProd=m.CodProd
                    WHERE LTRIM(RTRIM(h.CodVendedor)) IN ($in) AND h.Fecha>=? AND h.Fecha<?
                        AND h.Tipo IN ('F','N','D') AND h.Estado<>'A' $filtro
                    GROUP BY LTRIM(RTRIM(h.CodVendedor)), LTRIM(RTRIM(h.CodAux)), h.Tipo, h.NroInt, h.Folio,
                        CONVERT(varchar(10), h.Fecha, 23) $grupo";
                $stmt = $this->softland()->prepare($this->fuenteVentaComercial($sql));
                $stmt->execute($params);
                array_push($base, ...$stmt->fetchAll(PDO::FETCH_ASSOC));
                $stmt->closeCursor();
            }
        }
        return $base;
    }

    private function ventasDashboardPorEquipo(array $ids, int $mes, int $anio, ?array $rango): array
    {
        $missing = array_diff_key(array_fill_keys($ids, []), $this->vendorRelationsByUserId);
        if ($missing) {
            $placeholders = implode(',', array_fill(0, count($missing), '?'));
            foreach ($this->db->fetchAll("SELECT usuario_id, cod_vendedor, tipo FROM usuario_vendedor WHERE usuario_id IN ($placeholders)",
                array_keys($missing)) as $relation) {
                $missing[$relation['usuario_id']][] = $relation;
            }
            $this->vendorRelationsByUserId += $missing;
        }

        $codesByUser = array_filter(array_combine($ids, array_map($this->getVendorCodes(...), $ids)));
        if (!$codesByUser) return [];
        $codes = $this->normalizeVendorCodes(array_merge(...array_values($codesByUser)));
        $sales = $this->filasVentaDashboard($codes, $mes, $anio, $rango);
        $assignments = $this->cargarAsignacionesCompartidas([...$codes, ...array_column($sales, 'codigoVendedor')], $mes, $anio, $rango);
        [$folios, $origins] = $this->referenciasCompartidas($assignments);
        $documents = $this->documentosCompartidos($folios, $origins, $mes, $anio, $rango);

        $result = [];
        foreach ($codesByUser as $id => $userCodes) {
            // El filtro de consulta conserva los ceros iniciales. La clave de atribución se aplica después.
            $requested = array_fill_keys(array_map('strtoupper', $userCodes), true);
            $rows = array_filter($sales, static fn(array $row): bool => isset($requested[strtoupper($row['codigoVendedor'])]));
            $displayCodes = [];
            foreach ($rows as $row) $displayCodes[$this->sharedCodeKey($row['codigoVendedor'])] = $row['codigoVendedor'];
            $balanceCodes = array_values(array_unique([...array_values($displayCodes), ...$userCodes]));
            $allowed = array_fill_keys(array_map('strtoupper', $balanceCodes), true);
            $shares = array_filter($assignments, static function (array $row) use ($balanceCodes, $allowed): bool {
                $sides = [(string)($row['codVendedorOrigen'] ?? ''), (string)($row['codVendedorDestino'] ?? '')];
                if (isset($row['nroint_diferido'])) return (bool)array_intersect($balanceCodes, $sides);
                return isset($allowed[strtoupper($sides[0])]) || isset($allowed[strtoupper($sides[1])]);
            });
            [$userFolios, $userOrigins] = $this->referenciasCompartidas($shares);
            $folioKeys = array_fill_keys(array_map($this->sharedFolioKey(...), $userFolios), true);
            $originKeys = array_fill_keys(array_map('strtoupper', $userOrigins), true);
            $userDocs = array_filter($documents, fn(array $row): bool => isset(
                $folioKeys[$this->sharedFolioKey($row['folio'])], $originKeys[strtoupper(trim($row['codigoOrigen']))]));
            $balances = $this->sharedVendorBalancesFromAssignments($balanceCodes, $this->valorarAsignacionesCompartidas($shares, $userDocs));
            $result[$id] = $this->applySharedSalesToVendorRows($rows, $mes, $anio, $userCodes,
                $this->vendorCodeTypeMapFromUserId($id), $rango, $balances);
        }
        return $result;
    }

    /** Venta física de Softland por fecha del documento, sin proyección diferida, compartidas ni P/C. */
    public function ventasGlobalesSoftlandPorCodigo(array $rango): array
    {
        $monto = $this->commercialAmountSql('h.Tipo','m.TotLinea');
        $stmt = $this->softland()->prepare("SELECT YEAR(h.Fecha) AS anio, MONTH(h.Fecha) AS mes,
            LTRIM(RTRIM(h.CodVendedor)) AS codigoVendedor,
            SUM(CONVERT(decimal(38,6), $monto)) AS venta, MAX(v.nombreVendedor) AS nombreVendedor
            FROM [PRODIN].[softland].[iw_gsaen] h
            JOIN [PRODIN].[softland].[iw_gmovi] m ON m.NroInt=h.NroInt AND m.Tipo=h.Tipo
            JOIN [PRODIN].[softland].[iw_tprod] t ON t.CodProd=m.CodProd
            LEFT JOIN (SELECT VenCod,MAX(CONVERT(varchar(250),VenDes)) AS nombreVendedor
                FROM [PRODIN].[softland].[cwtvend] GROUP BY VenCod) v ON v.VenCod=h.CodVendedor
            WHERE h.Tipo IN ('F','N','D') AND h.Estado<>'A' AND h.Fecha>=? AND h.Fecha<?
            GROUP BY YEAR(h.Fecha), MONTH(h.Fecha), LTRIM(RTRIM(h.CodVendedor))");
        $stmt->execute($rango);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        $porCodigo = $porMes = [];
        foreach ($rows as $row) {
            $key = $this->sharedCodeKey($row['codigoVendedor']);
            $month = sprintf('%04d-%02d', $row['anio'], $row['mes']);
            $amount = (float)$row['venta'];
            $porCodigo[$key] ??= ['codigoVendedor'=>$row['codigoVendedor'], 'nombreVendedor'=>$row['nombreVendedor'] ?? '', 'venta'=>0.0];
            $porCodigo[$key]['venta'] += $amount;
            $porMes[$month]['total'] = ($porMes[$month]['total'] ?? 0.0) + $amount;
            $porMes[$month]['porCodigo'][$key] = ($porMes[$month]['porCodigo'][$key] ?? 0.0) + $amount;
        }
        foreach ($porCodigo as &$row) $row['venta'] = round($row['venta'], 6);
        unset($row);
        return ['total'=>round(array_sum(array_column($porCodigo,'venta')), 6),'porCodigo'=>$porCodigo,'porMes'=>$porMes];
    }

    private function ventasBaseComercial(array $codes, array $rango): array
    {
        $in = implode(',',array_fill(0,count($codes),'?'));
        $monto = $this->commercialAmountSql('h.Tipo','m.TotLinea');
        $stmt = $this->softland()->prepare("SELECT LTRIM(RTRIM(h.CodVendedor)) AS codigoVendedor,SUM(CONVERT(decimal(38,6),$monto)) AS venta
            FROM [PRODIN].[softland].[iw_gsaen] h JOIN [PRODIN].[softland].[iw_gmovi] m ON m.NroInt=h.NroInt AND m.Tipo=h.Tipo
            JOIN [PRODIN].[softland].[iw_tprod] t ON t.CodProd=m.CodProd
            WHERE h.Tipo IN ('F','N','D') AND h.Estado<>'A' AND h.Fecha>=? AND h.Fecha<? AND LTRIM(RTRIM(h.CodVendedor)) IN ($in)
            GROUP BY LTRIM(RTRIM(h.CodVendedor))");
        $stmt->execute([...$rango,...$codes]);
        $ventas = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) $ventas[$this->sharedCodeKey($row['codigoVendedor'])] = $row;
        return $ventas;
    }

    public function rankingsAtribuidosPorEquipo(array $equipo, int $mes, int $anio, array $rango): array
    {
        $codes = $this->normalizeVendorCodes(array_column(array_merge([], ...$equipo),'cod_vendedor'));
        $rankings = ['cliente' => [], 'producto' => []];
        if (!$codes) return $rankings;
        $assignments = $this->fetchSharedAssignments($codes, $mes, $anio, $rango);
        $teamTypes = [];
        foreach ($equipo as $relaciones) {
            $individual = $this->normalizeVendorCodes(array_column($relaciones,'cod_vendedor'));
            $keys = array_flip(array_map($this->sharedCodeKey(...),$individual));
            $types = $this->vendorCodeTypeMap($relaciones);
            foreach ($keys as $key => $index) $teamTypes[$key][] = $this->vendorCodeType($individual[$index], $types);
        }
        $baseCodes = [];
        foreach ($codes as $code) $baseCodes[$this->sharedCodeKey($code)] = mb_strtoupper((string)$code);
        // Cuando existen alias del mismo código, respetar la selección del motor de ventas.
        if (count($baseCodes) < count($codes)) {
            $baseCodes = array_map(static fn(array $row): string => mb_strtoupper(trim((string)$row['codigoVendedor'])), $this->ventasBaseComercial($codes,$rango));
        }
        foreach (['cliente' => 'cliente', 'producto' => 'producto_categoria'] as $key => $dimension) {
            $groups = $this->sharedProductCategories($assignments, $mes, $anio, $rango, $dimension);
            $rankings[$key] = $this->sharedCategoryDistribution($codes, $mes, $anio, $assignments, $groups, [], $rango, $dimension, $teamTypes, $baseCodes);
        }
        return $rankings;
    }

    public function categoriasDeRankingComercial(): array
    {
        return array_column($this->db->fetchAll('SELECT TRIM(Cta) AS cuenta, Categoria FROM categoriasproducto'), 'Categoria', 'cuenta');
    }

    public function lineasDocumentoClasificado(array $doc): array
    {
        $net = $this->commercialAmountSql('h.Tipo','m.TotLinea');
        $stmt = $this->softland()->prepare("SELECT RTRIM(m.CodProd) AS codigo,
                COALESCE(NULLIF(LTRIM(RTRIM(CONVERT(varchar(max),m.DetProd))),''),RTRIM(t.DesProd),RTRIM(m.CodProd)) AS producto,
                CAST(m.CantFacturada AS float) AS cantidad,
                CAST(m.TotLinea AS float) / NULLIF(CAST(m.CantFacturada AS float),0) AS precioUnitario,
                CAST($net AS float) AS totalLinea
            FROM [PRODIN].[softland].[iw_gsaen] h
            JOIN [PRODIN].[softland].[iw_gmovi] m ON m.Tipo=h.Tipo AND m.NroInt=h.NroInt
            LEFT JOIN [PRODIN].[softland].[iw_tprod] t ON t.CodProd=m.CodProd
            WHERE h.Tipo=? AND h.NroInt=? AND h.CodAux=? AND h.Fecha>=? AND h.Fecha<? AND h.Estado <> 'A'
            ORDER BY m.CodProd");
        $nextDay = (new DateTimeImmutable($doc['fecha']))->modify('+1 day')->format('Y-m-d');
        $stmt->execute([$doc['tipo'],$doc['nroInt'],$doc['codigoCliente'],$doc['fecha'],$nextDay]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        return $rows;
    }

    private function commercialDimension(string $dimension): array
    {
        return match ($dimension) {
            'cliente' => ["CONCAT(RTRIM(h.CodAux), N' · ', RTRIM(CONVERT(varchar(250),c.NomAux)))", 'LEFT JOIN [PRODIN].[softland].[cwtauxi] c ON c.CodAux=h.CodAux'],
            'producto' => ["CONCAT(RTRIM(m.CodProd), N' · ', RTRIM(CONVERT(varchar(250),t.DesProd)))", ''],
            'producto_categoria' => ["CONCAT(RTRIM(m.CodProd), N' · ', RTRIM(CONVERT(varchar(250),t.DesProd)), N' · ', LTRIM(RTRIM(COALESCE(t.CtaVentas, ''))))", ''],
            default => ["LTRIM(RTRIM(COALESCE(t.CtaVentas, '')))", ''],
        };
    }

    public function detalleAtribuidoPorVendedor(array $relaciones,int $mes,int $anio,array $rango): array
    {
        $codes = $this->normalizeVendorCodes(array_column($relaciones,'cod_vendedor'));
        $tipos = $this->vendorCodeTypeMap($relaciones);
        $assignments = $this->fetchSharedAssignments($codes,$mes,$anio,$rango);
        $detail = [];
        foreach (['categoria','cliente','producto'] as $dimension) {
            $groups = $this->sharedProductCategories($assignments,$mes,$anio,$rango,$dimension);
            $detail[$dimension] = $this->sharedCategoryDistribution($codes,$mes,$anio,$assignments,$groups,$tipos,$rango,$dimension);
        }
        return $detail;
    }

    private function sortMonthSalesRows(array $rows): array
    {
        usort($rows, static function (array $a, array $b): int {
            $fechaA = (string)($a['fecha_formato'] ?? '');
            $fechaB = (string)($b['fecha_formato'] ?? '');
            if ($fechaA !== $fechaB) {
                return strcmp($fechaB, $fechaA);
            }

            return (int)($b['Folio'] ?? 0) <=> (int)($a['Folio'] ?? 0);
        });

        return $rows;
    }

    private function uniqueMonthRows(array $rows): array
    {
        $seen = [];
        $unique = [];

        foreach ($rows as $row) {
            $folio = trim((string)($row['Folio'] ?? $row['folio'] ?? ''));
            $tipo = trim((string)($row['Tipo'] ?? $row['tipo'] ?? 'F'));
            $key = $row['documento_compartido'] ?? ($tipo . '|' . $folio);
            if ($folio === '') continue;
            if (isset($seen[$key])) {
                if (isset($row['documento_compartido'])) {
                    $existing = &$unique[$seen[$key]];
                    foreach (['monto','venta_real_folio','venta_lista_folio','TotLineaReal','monto_asignado','porcentaje_asignado'] as $field) {
                        if (isset($row[$field])) $existing[$field] = ($existing[$field] ?? 0) + $row[$field];
                    }
                    $existing['pct_descuento'] = $this->discountPercent($existing['venta_lista_folio'], $existing['monto']);
                    unset($existing);
                }
                continue;
            }

            $seen[$key] = count($unique);
            $unique[] = $row;
        }

        return $unique;
    }

    private function salesRowKey(array $row): string
    {
        $tipo = strtoupper(trim((string)($row['Tipo'] ?? $row['tipo'] ?? 'F')));
        $folio = trim((string)($row['Folio'] ?? $row['folio'] ?? ''));
        return $tipo . '|' . $folio;
    }

    private function summarizeSalesRows(array $rows): array
    {
        $seen = [];
        $folios = 0;
        $totalVentas = 0.0;
        $ventaReal = 0.0;

        foreach ($rows as $row) {
            $key = $this->salesRowKey($row);
            if ($key === '|' || isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $folios++;
            $totalVentas += (float)($row['monto'] ?? $row['totalVentasCobrado'] ?? $row['monto_asignado'] ?? 0);
            $ventaReal += (float)($row['TotLineaReal'] ?? $row['venta_real_folio'] ?? $row['ventaRealLista'] ?? $row['monto_asignado'] ?? 0);
        }

        return [
            'folios' => $folios,
            'total_ventas' => (int)round($totalVentas),
            'venta_real' => (int)round($ventaReal),
            'keys' => array_keys($seen),
        ];
    }

    private function duplicateSalesRows(array $primaryRows, array $secondaryRows): array
    {
        $primary = [];
        foreach ($primaryRows as $row) {
            $primary[$this->salesRowKey($row)] = true;
        }

        $duplicates = [];
        foreach ($secondaryRows as $row) {
            $key = $this->salesRowKey($row);
            if ($key === '|' || !isset($primary[$key]) || isset($duplicates[$key])) {
                continue;
            }

            $duplicates[$key] = [
                'tipo' => strtoupper(trim((string)($row['Tipo'] ?? $row['tipo'] ?? 'F'))),
                'folio' => trim((string)($row['Folio'] ?? $row['folio'] ?? '')),
            ];
        }

        return array_values($duplicates);
    }

    private function fetchMetaMes(int $userId, int $anio, int $mes): array
    {
        $fechaMes = $this->monthStart($anio, $mes);
        $row = $this->db->fetchOne(
            "SELECT vm.id, vm.usuario_id, vm.fecha, vm.tipo_periodo, vm.meta, vm.activo, vm.observacion,
                    u.nombre AS usuario_nombre, u.email AS usuario_email, u.area AS usuario_area, u.codigo AS usuario_codigo
             FROM vendedor_meta vm
             LEFT JOIN usuario u ON u.id = vm.usuario_id
             WHERE vm.usuario_id = ?
               AND COALESCE(vm.activo, 1) = 1
               AND (
                 (vm.tipo_periodo = 'mensual' AND vm.fecha = ?)
                 OR (vm.tipo_periodo = 'anual' AND YEAR(vm.fecha) = ?)
               )
             ORDER BY CASE WHEN vm.tipo_periodo = 'mensual' THEN 0 ELSE 1 END, vm.fecha ASC, vm.id ASC
             LIMIT 1",
            [$userId, $fechaMes, $anio]
        );

        return [
            'meta_original' => (float)($row['meta'] ?? 0),
            'meta_mes' => (float)($row['meta'] ?? 0),
            'tipo_periodo' => $row['tipo_periodo'] ?? null,
            'fecha' => isset($row['fecha']) ? substr((string)$row['fecha'], 0, 10) : null,
            'prorrateada' => false,
        ];
    }

    private function filasVentaDashboard(array $vendCodes, int $mes, int $anio, ?array $rango = null, bool $corporativo = true, bool $agruparMes = false): array
    {
        $pool = $this->softland();
        $inicio = $this->monthStart($anio, $mes);
        $fechas = $rango ?? [$inicio, (new DateTimeImmutable($inicio))->modify('+1 month')->format('Y-m-d')];
        $limiteFecha = $rango === null ? 'CONVERT(date, ?, 23)' : '?';
        $saleExpression = $this->commercialAmountSql('enc.Tipo', 'm.TotLinea');
        $realExpression = $this->commercialAmountSql('enc.Tipo', 'm.CantFacturada * ISNULL(t.PrecioVta, 0)');
        $mesSelect = $agruparMes ? 'MONTH(enc.Fecha) AS mes, ' : '';
        $mesGroup = $agruparMes ? ', MONTH(enc.Fecha)' : '';
        $sql = sprintf(
            "SELECT {$mesSelect}LTRIM(RTRIM(enc.CodVendedor)) AS codigoVendedor,
                    SUM(CONVERT(decimal(38, 6), %s)) AS venta,
                    SUM(%s) AS ventaReal
             FROM [PRODIN].[softland].[iw_gsaen] enc
             INNER JOIN [PRODIN].[softland].[iw_gmovi] m
                ON m.NroInt = enc.NroInt
               AND m.Tipo = enc.Tipo
             INNER JOIN [PRODIN].[softland].[iw_tprod] t
                ON t.CodProd = m.CodProd
             WHERE enc.Tipo IN ('F', 'N', 'D')
               AND enc.Estado <> 'A'
               AND enc.CodVendedor IN (%s)
               AND enc.Fecha >= $limiteFecha AND enc.Fecha < $limiteFecha
             GROUP BY LTRIM(RTRIM(enc.CodVendedor)){$mesGroup}",
            $saleExpression,
            $realExpression,
            implode(',', array_fill(0, count($vendCodes), '?'))
        );
        $stmt = $pool->prepare($this->fuenteVentaComercial($sql, $corporativo));
        $stmt->execute(array_merge($vendCodes, $fechas));
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        return $rows;
    }

    private function filasAtribuidasDashboard(int $userId, array $codes, int $mes, int $anio, ?array $rango = null, bool $corporativo = true): array
    {
        return $this->applySharedSalesToVendorRows($this->filasVentaDashboard($codes, $mes, $anio, $rango, $corporativo),
            $mes, $anio, $codes, $this->vendorCodeTypeMapFromUserId($userId), $rango);
    }

    public function ventasMensualesAtribuidas(int $userId, int $anio, DateTimeImmutable $hasta): array
    {
        $totales = array_fill(1, 12, 0.0);
        $codes = $this->getVendorCodes($userId);
        if (!$codes) return $totales;

        $inicio = $this->monthStart($anio, 1);
        $fin = $hasta->modify('+1 day')->format('Y-m-d');
        $ultimoMes = (int)$hasta->format('n');
        $porMes = [];
        foreach ($this->filasVentaDashboard($codes, 1, $anio, [$inicio, $fin], agruparMes: true) as $row) {
            $porMes[(int)$row['mes']][] = $row;
        }
        $tipos = $this->vendorCodeTypeMapFromUserId($userId);
        for ($mes = 1; $mes <= $ultimoMes; $mes++) {
            $inicioMes = $this->monthStart($anio, $mes);
            $finMes = (new DateTimeImmutable($inicioMes))->modify('+1 month')->format('Y-m-d');
            $rango = $fin < $finMes ? [$inicioMes, $fin] : null;
            $filas = $this->applySharedSalesToVendorRows($porMes[$mes] ?? [], $mes, $anio, $codes, $tipos, $rango);
            $totales[$mes] = (float)array_sum(array_column($filas, 'venta'));
        }
        return $totales;
    }

    public function ventaMensualAtribuidaHasta(int $userId, DateTimeImmutable $hasta): float
    {
        $codes = $this->getVendorCodes($userId);
        if (!$codes) return 0.0;
        $rango = [$hasta->format('Y-m-01'), $hasta->modify('+1 day')->format('Y-m-d')];
        $filas = $this->filasAtribuidasDashboard($userId, $codes, (int)$hasta->format('n'), (int)$hasta->format('Y'), $rango);
        return (float)array_sum(array_column($filas, 'venta'));
    }

    public function resumen(array $payload, array $query): array
    {
        $userId = $this->currentUserIdFromPayload($payload);
        $vendCodes = $this->getVendorCodes($userId);
        $params = $this->monthYear($query);
        $mes = $params['mes'];
        $anio = $params['anio'];
        $meta = $this->fetchMetaMes($userId, $anio, $mes);

        if ($unavailable = $this->softlandUnavailable('el resumen del dashboard')) {
            return $unavailable;
        }

        if (!$vendCodes) {
            return [
                'ok' => true,
                'totalVentas' => 0,
                'meta' => (float)$meta['meta_mes'],
                'progreso' => 0,
                'pctDescuentoGlobal' => 0,
            ];
        }

        $rows = $this->filasAtribuidasDashboard($userId, $vendCodes, $mes, $anio);
        $ventas = array_sum(array_column($rows, 'venta'));
        $lista = array_sum(array_column($rows, 'ventaReal'));

        $metaMes = (float)$meta['meta_mes'];
        $ventaMeta = $ventas;
        if ($metaMes > 0 && $this->ventasDiferidas !== null && in_array('1',array_map($this->sharedCodeKey(...),$vendCodes),true)) {
            $ventaMeta = array_sum(array_column($this->filasAtribuidasDashboard($userId, $vendCodes, $mes, $anio, null, false), 'venta'));
        }
        $progreso = $metaMes > 0 ? (int)round(($ventaMeta / $metaMes) * 100) : 0;

        $result = [
            'ok' => true,
            'totalVentas' => (int)round($ventas),
            'meta' => (int)round($metaMes),
            'progreso' => $progreso,
            'pctDescuentoGlobal' => $lista > 0 ? round((1 - ($ventas / $lista)) * 100, 2) : 0,
        ];

        if (filter_var($query['debug'] ?? false, FILTER_VALIDATE_BOOL)) {
            $ventasPropias = $this->ventasMes($payload, [
                'mes' => $mes,
                'anio' => $anio,
            ])['ventas'] ?? [];
            $ventasAsignadas = $this->fetchSharedMonthRows($vendCodes, $mes, $anio);
            $ventasPropiasResumen = $this->summarizeSalesRows($ventasPropias);
            $ventasAsignadasResumen = $this->summarizeSalesRows($ventasAsignadas);
            $duplicados = $this->duplicateSalesRows($ventasPropias, $ventasAsignadas);
            $combined = $this->uniqueMonthRows(array_merge($ventasPropias, $ventasAsignadas));
            $combinedResumen = $this->summarizeSalesRows($combined);
            $totalSinDedupe = (int)round((float)$ventasPropiasResumen['total_ventas'] + (float)$ventasAsignadasResumen['total_ventas']);

            $tipoBreakdown = $this->softlandDocumentBreakdown($vendCodes, $mes, $anio);
            $ventasCompartidasRecibidas = 0;
            $ventasCompartidasEntregadas = 0;
            foreach ($this->fetchSharedVendorBalances($vendCodes, $mes, $anio) as $balance) {
                $ventasCompartidasRecibidas += (float)($balance['incoming'] ?? 0);
                $ventasCompartidasEntregadas += (float)($balance['outgoing'] ?? 0);
            }

            $result['debug'] = [
                'periodo' => [
                    'anio' => $anio,
                    'mes' => $mes,
                    'fecha_inicio' => $this->monthStart($anio, $mes),
                    'fecha_fin' => (new DateTimeImmutable($this->monthStart($anio, $mes)))->modify('+1 month')->format('Y-m-d'),
                ],
                'codigos_vendedor' => array_values($vendCodes),
                'documentos_por_tipo' => $tipoBreakdown,
                'ventas_softland_netas' => (int)$ventasPropiasResumen['total_ventas'],
                'ventas_compartidas_recibidas' => (int)round($ventasCompartidasRecibidas),
                'ventas_compartidas_entregadas' => (int)round($ventasCompartidasEntregadas),
                'ventas_propias_softland' => [
                    'folios' => (int)$ventasPropiasResumen['folios'],
                    'total_ventas' => (int)$ventasPropiasResumen['total_ventas'],
                    'venta_real' => (int)$ventasPropiasResumen['venta_real'],
                ],
                'ventas_asignadas' => [
                    'folios' => (int)$ventasAsignadasResumen['folios'],
                    'total_ventas' => (int)$ventasAsignadasResumen['total_ventas'],
                    'venta_real' => (int)$ventasAsignadasResumen['venta_real'],
                ],
                'total_sin_deduplicar' => $totalSinDedupe,
                'duplicados_detectados' => $duplicados,
                'total_dashboard_final' => (int)$combinedResumen['total_ventas'],
                'total_esperado_reporte' => (int)$combinedResumen['total_ventas'],
                'diferencia_vs_reporte' => 0,
            ];
        }

        return $result;
    }

    public function evolucion(array $payload, array $query): array
    {
        $userId = $this->currentUserIdFromPayload($payload);
        $vendCodes = $this->getVendorCodes($userId);
        $anio = Security::validate_mes_anio($query['mes'] ?? 1, $query['anio'] ?? null)['anio'];
        $meta = $this->fetchMetaMes($userId, $anio, 1);

        if ($unavailable = $this->softlandUnavailable('la evolución mensual')) {
            return $unavailable;
        }

        $evolucion = array_map(static fn(int $mes): array => [
            'mes' => $mes,
            'ventas' => 0,
            'meta' => (float)$meta['meta_mes'],
            'meta_mes' => (float)$meta['meta_mes'],
            'tipo_meta' => $meta['tipo_periodo'],
            'prorrateada' => $meta['prorrateada'],
        ], range(1, 12));

        if (!$vendCodes) {
            return ['ok' => true, 'evolucion' => $evolucion];
        }

        $pool = $this->softland();
        $saleExpression = $this->commercialAmountSql('enc.Tipo', 'm.TotLinea');
        $sql = sprintf(
            "SELECT MONTH(enc.Fecha) AS mes,
                    LTRIM(RTRIM(enc.CodVendedor)) AS codigoVendedor,
                    SUM(%s) AS venta
             FROM {$this->fuenteVentaComercial('[PRODIN].[softland].[iw_gsaen]',true)} enc
             INNER JOIN {$this->fuenteVentaComercial('[PRODIN].[softland].[iw_gmovi]',true)} m ON m.NroInt = enc.NroInt AND m.Tipo = enc.Tipo
             WHERE enc.CodVendedor IN (%s)
               AND enc.Fecha >= CONVERT(date, ?, 23) AND enc.Fecha < CONVERT(date, ?, 23)
               AND enc.Tipo IN ('F', 'N', 'D')
               AND enc.Estado <> 'A'
             GROUP BY MONTH(enc.Fecha), LTRIM(RTRIM(enc.CodVendedor))
             ORDER BY mes, codigoVendedor",
            $saleExpression,
            implode(',', array_fill(0, count($vendCodes), '?'))
        );
        $stmt = $pool->prepare($sql);
        $stmt->execute(array_merge($vendCodes, [$this->monthStart($anio, 1), $this->monthStart($anio + 1, 1)]));
        $rowsByMonth = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $rowMonth = (int)($row['mes'] ?? 0);
            if ($rowMonth >= 1 && $rowMonth <= 12) {
                $rowsByMonth[$rowMonth][] = $row;
            }
        }

        $codeTypeMap = $this->vendorCodeTypeMapFromUserId($userId);
        $saldosPorMes = $this->saldosCompartidosEvolucion($rowsByMonth, $vendCodes, $anio);
        foreach (range(1, 12) as $month) {
            $weightedRows = $this->applySharedSalesToVendorRows(
                $rowsByMonth[$month] ?? [],
                $month,
                $anio,
                $vendCodes,
                $codeTypeMap,
                balances: $saldosPorMes[$month]
            );
            $evolucion[$month - 1]['ventas'] = (int)round(array_sum(array_column($weightedRows, 'venta')));
        }

        return ['ok' => true, 'evolucion' => $evolucion];
    }

    public function vendedores(array $payload, array $query, bool $separarAsignadas = false): array
    {
        $userId = $this->currentUserIdFromPayload($payload);
        $vendCodes = $this->getVendorCodes($userId);
        $params = $this->monthYear($query);
        $mes = $params['mes'];
        $anio = $params['anio'];

        if ($unavailable = $this->softlandUnavailable('los vendedores')) {
            return $unavailable;
        }
        if (!$vendCodes) {
            return ['ok' => true, 'vendedores' => []];
        }

        $pool = $this->softland();
        $saleExpression = $this->commercialAmountSql('enc.Tipo', 'm.TotLinea');
        $realExpression = $this->commercialAmountSql('enc.Tipo', 'm.CantFacturada * ISNULL(t.PrecioVta, 0)');
        $sql = sprintf(
            "SELECT
                LTRIM(RTRIM(enc.CodVendedor)) AS codVendedor,
                MIN(enc.NomAux) AS nombreVendedor,
                COUNT(DISTINCT enc.Folio) AS totalFolios,
                SUM(%s) AS totalVentasCobrado,
                SUM(%s) AS ventaRealLista
             FROM {$this->fuenteVentaComercial('[PRODIN].[softland].[iw_gsaen]',true)} enc
             INNER JOIN {$this->fuenteVentaComercial('[PRODIN].[softland].[iw_gmovi]',true)} m ON m.NroInt = enc.NroInt AND m.Tipo = enc.Tipo
             INNER JOIN {$this->fuenteVentaComercial('[PRODIN].[softland].[iw_tprod]',true)} t ON t.CodProd = m.CodProd
             WHERE enc.CodVendedor IN (%s)
               AND enc.Tipo IN ('F', 'N', 'D')
               AND enc.Estado <> 'A'
               AND MONTH(enc.Fecha) = ? AND YEAR(enc.Fecha) = ?
             GROUP BY LTRIM(RTRIM(enc.CodVendedor))
             ORDER BY totalVentasCobrado DESC",
            $saleExpression,
            $realExpression,
            implode(',', array_fill(0, count($vendCodes), '?'))
        );
        $stmt = $pool->prepare($sql);
        $stmt->execute(array_merge($vendCodes, [$mes, $anio]));
        $rows = [];
        $codeTypeMap = $this->vendorCodeTypeMapFromUserId($userId);
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $codigo = trim((string)$row['codVendedor']);
            $type = $this->vendorCodeType($codigo, $codeTypeMap);
            $factor = $this->vendorCodeParticipationFactor($type);
            $ventas = (float)($row['totalVentasCobrado'] ?? 0) * $factor;
            $lista = (float)($row['ventaRealLista'] ?? 0) * $factor;
            $rows[] = [
                'codVendedor' => $codigo,
                'nombreVendedor' => $this->getVendorName($codigo),
                'totalFolios' => (int)($row['totalFolios'] ?? 0),
                'totalVentasCobrado' => $ventas,
                'ventaRealLista' => $lista,
                'tipoCodigo' => $type,
                'pctDescuento' => $lista > 0 ? round((1 - ($ventas / $lista)) * 100, 2) : 0,
            ];
        }

        $balances = $this->fetchSharedVendorBalances($vendCodes, $mes, $anio);
        $ventasAsignadas = 0.0;
        $ventaRealAsignada = 0.0;
        $foliosAsignados = 0;
        foreach ($rows as &$row) {
            $codigo = trim((string)($row['codVendedor'] ?? ''));
            $balanceKey = $this->sharedCodeKey($codigo);
            if ($codigo === '' || !isset($balances[$balanceKey])) {
                continue;
            }

            $balance = $balances[$balanceKey];
            $incoming = (float)($balance['incoming'] ?? 0);
            $incomingReal = (float)($balance['incoming_real'] ?? $incoming);
            $incomingFolios = (int)($balance['incoming_folios'] ?? 0);
            $type = $row['tipoCodigo'] ?? '';
            [$base, $baseReal, $outgoing, $outgoingReal] = $this->sharedOriginAdjustment($balance, $type);
            $outgoingFolios = (int)$this->sharedOutgoingAmount($balance['outgoing_folios'] ?? 0, $type);
            $ajuste = $base + ($separarAsignadas ? 0.0 : $incoming) - $outgoing;
            $ajusteReal = $baseReal + ($separarAsignadas ? 0.0 : $incomingReal) - $outgoingReal;
            $ajusteFolios = ($separarAsignadas ? 0 : $incomingFolios) - $outgoingFolios;
            $ventasAsignadas += $incoming;
            $ventaRealAsignada += $incomingReal;
            $foliosAsignados += $incomingFolios;

            $row['totalVentasCobrado'] = (float)($row['totalVentasCobrado'] ?? 0) + $ajuste;
            $row['ventaRealLista'] = (float)($row['ventaRealLista'] ?? 0) + $ajusteReal;
            $ventasAjustadas = (float)($row['totalVentasCobrado'] ?? 0);
            $listaAjustada = (float)($row['ventaRealLista'] ?? 0);
            $row['pctDescuento'] = $listaAjustada > 0 ? round((1 - ($ventasAjustadas / $listaAjustada)) * 100, 2) : 0;

            unset($balances[$balanceKey]);
        }
        unset($row);

        foreach ($balances as $codigo => $balance) {
            $codigo = trim((string)($balance['codigo'] ?? $codigo));
            $incoming = (float)($balance['incoming'] ?? 0);
            $incomingReal = (float)($balance['incoming_real'] ?? $incoming);
            $incomingFolios = (int)($balance['incoming_folios'] ?? 0);
            $type = $this->vendorCodeType($codigo, $codeTypeMap);
            [$base, $baseReal, $outgoing, $outgoingReal] = $this->sharedOriginAdjustment($balance, $type);
            $outgoingFolios = (int)$this->sharedOutgoingAmount($balance['outgoing_folios'] ?? 0, $type);
            $ajuste = $base + ($separarAsignadas ? 0.0 : $incoming) - $outgoing;
            $ajusteReal = $baseReal + ($separarAsignadas ? 0.0 : $incomingReal) - $outgoingReal;
            $ajusteFolios = ($separarAsignadas ? 0 : $incomingFolios) - $outgoingFolios;
            $ventasAsignadas += $incoming;
            $ventaRealAsignada += $incomingReal;
            $foliosAsignados += $incomingFolios;
            $ventas = $ajuste;
            $lista = $ajusteReal;
            $rows[] = [
                'codVendedor' => $codigo,
                'nombreVendedor' => $this->getVendorName($codigo),
                'totalFolios' => 0,
                'totalVentasCobrado' => $ventas,
                'ventaRealLista' => $lista,
                'tipoCodigo' => $type,
                'pctDescuento' => $lista > 0 ? round((1 - ($ventas / $lista)) * 100, 2) : 0,
            ];
        }

        if ($separarAsignadas && ($ventasAsignadas !== 0.0 || $foliosAsignados !== 0)) {
            $rows[] = [
                'codVendedor' => 'VENTAS COMPARTIDAS TA',
                'nombreVendedor' => 'Ventas Compartidas TA',
                'totalFolios' => $foliosAsignados,
                'totalVentasCobrado' => $ventasAsignadas,
                'ventaRealLista' => $ventaRealAsignada,
                'pctDescuento' => $ventaRealAsignada > 0 ? round((1 - ($ventasAsignadas / $ventaRealAsignada)) * 100, 2) : 0,
                'esAsignada' => true,
            ];
        }

        usort(
            $rows,
            static fn(array $a, array $b): int => ((int)($a['esAsignada'] ?? false) <=> (int)($b['esAsignada'] ?? false))
                ?: ($b['totalVentasCobrado'] <=> $a['totalVentasCobrado'])
                ?: strcasecmp((string)$a['codVendedor'], (string)$b['codVendedor'])
        );

        $totalVentas = array_reduce($rows, static fn(float $acc, array $row): float => $acc + (float)($row['totalVentasCobrado'] ?? 0), 0.0);
        $ventaReal = array_reduce($rows, static fn(float $acc, array $row): float => $acc + (float)($row['ventaRealLista'] ?? 0), 0.0);

        return [
            'ok' => true,
            'vendedores' => $rows,
            'totales' => [
                'totalVentasCobrado' => (int)round($totalVentas),
                'ventaRealLista' => (int)round($ventaReal),
                'pctDescuento' => $ventaReal > 0 ? round((1 - ($totalVentas / $ventaReal)) * 100, 2) : 0,
            ],
        ];
    }

    public function ventasCompartidasRecibidasResumen(array $payload, array $query): array
    {
        $codes = array_values(array_unique(array_filter(array_map(
            static fn(mixed $code): string => trim((string)$code),
            $this->vendorCodes($payload)
        ))));
        if (!$codes) {
            return [
                'ok' => true,
                'ventasCompartidasRecibidas' => [],
                'totales' => ['folios' => 0, 'monto' => 0],
            ];
        }

        $periodo = $this->monthYear($query);
        $selected = array_fill_keys(array_map([$this, 'sharedCodeKey'], $codes), true);
        $grouped = [];
        [$assignments] = $this->sharedMonthDetailAmounts(
            $this->fetchSharedAssignments($codes, $periodo['mes'], $periodo['anio'], includeRelated: true)
        );
        foreach ($assignments as $assignment) {
            $destinationKey = $this->sharedCodeKey($assignment['codVendedorDestino'] ?? '');
            if (!isset($selected[$destinationKey])) {
                continue;
            }
            $origin = trim((string)($assignment['codVendedorOrigen'] ?? ''));
            $originKey = $this->sharedCodeKey($origin);
            $folioKey = $this->sharedFolioKey($assignment['folio'] ?? '');
            $grouped[$originKey]['CodigoAsignador'] = $origin;
            $grouped[$originKey]['NombreAsignador'] = $this->getVendorName($origin);
            $grouped[$originKey]['folios'][$folioKey] = true;
            $grouped[$originKey]['MontoAsignado'] = ($grouped[$originKey]['MontoAsignado'] ?? 0.0)
                + (float)($assignment['detalle_monto'] ?? $assignment['monto_asignado'] ?? 0);
        }

        $rows = array_values(array_map(static fn(array $row): array => [
            'CodigoAsignador' => (string)($row['CodigoAsignador'] ?? ''),
            'NombreAsignador' => (string)($row['NombreAsignador'] ?? ''),
            'FoliosAsignados' => count($row['folios'] ?? []),
            'MontoAsignado' => (float)($row['MontoAsignado'] ?? 0),
        ], $grouped));
        usort($rows, static fn(array $a, array $b): int => ($b['MontoAsignado'] <=> $a['MontoAsignado'])
            ?: strcmp($a['CodigoAsignador'], $b['CodigoAsignador']));

        return [
            'ok' => true,
            'ventasCompartidasRecibidas' => $rows,
            'totales' => [
                'folios' => array_sum(array_column($rows, 'FoliosAsignados')),
                'monto' => array_sum(array_column($rows, 'MontoAsignado')),
            ],
        ];
    }

    public function ventasCompartidasEntregadasResumen(array $payload, array $query): array
    {
        $codes = $this->normalizeVendorCodes($this->coordinatorCodes($payload));
        if (!$codes) {
            return [
                'ok' => true,
                'ventasCompartidasEntregadas' => [],
                'totales' => ['folios' => 0, 'monto' => 0],
            ];
        }

        $periodo = $this->monthYear($query);
        $selected = array_fill_keys(array_map([$this, 'sharedCodeKey'], $codes), true);
        $rows = [];
        [$assignments] = $this->sharedMonthDetailAmounts(
            $this->fetchSharedAssignments($codes, $periodo['mes'], $periodo['anio'], includeRelated: true)
        );
        foreach ($assignments as $assignment) {
            $origin = trim((string)($assignment['codVendedorOrigen'] ?? ''));
            if (!isset($selected[$this->sharedCodeKey($origin)])) {
                continue;
            }
            $destination = trim((string)($assignment['codVendedorDestino'] ?? ''));
            $rows[] = [
                'id' => (int)($assignment['id'] ?? 0),
                'folio' => (string)($assignment['folio'] ?? ''),
                'fecha' => (string)($assignment['fecha'] ?? ''),
                'cliente' => trim((string)($assignment['cliente'] ?? '')),
                'CodigoAsignador' => $origin,
                'NombreAsignador' => $this->getVendorName($origin),
                'CodigoAsignado' => $destination,
                'NombreAsignado' => $this->getVendorName($destination),
                'porcentaje' => (float)($assignment['porcentaje'] ?? 0),
                'MontoAsignado' => (float)($assignment['detalle_monto'] ?? $assignment['monto_asignado'] ?? 0),
            ];
        }

        return [
            'ok' => true,
            'ventasCompartidasEntregadas' => $rows,
            'totales' => [
                'folios' => count($rows),
                'monto' => array_sum(array_column($rows, 'MontoAsignado')),
            ],
        ];
    }

    public function ventasMes(array $payload, array $query): array
    {
        $userId = $this->currentUserIdFromPayload($payload);
        $vendCodes = $this->getVendorCodes($userId);
        $params = $this->monthYear($query);
        $mes = $params['mes'];
        $anio = $params['anio'];
        $includeCompartidas = filter_var($query['include_compartidas'] ?? false, FILTER_VALIDATE_BOOL);

        if ($unavailable = $this->softlandUnavailable('las ventas del mes')) {
            return $unavailable;
        }
        if (!$vendCodes) {
            return ['ok' => true, 'ventas' => []];
        }

        [$assignments, $retained] = $this->sharedMonthDetailAmounts(
            $this->fetchSharedAssignments($vendCodes, $mes, $anio, includeRelated: true)
        );
        $pool = $this->softland();
        $saleExpression = $this->commercialAmountSql('enc.Tipo', 'm.TotLinea');
        $realExpression = $this->commercialAmountSql('enc.Tipo', 'm.CantFacturada * ISNULL(t.PrecioVta, 0)');
        $sql = sprintf(
            "SELECT
                enc.NroInt,
                enc.Folio,
                CONVERT(varchar(10), enc.Fecha, 120) AS fecha_formato,
                RTRIM(enc.CodAux) AS CodAux,
                RTRIM(
                    COALESCE(
                        NULLIF(LTRIM(RTRIM(CONVERT(varchar(max), enc.NomAux))), ''),
                        NULLIF(LTRIM(RTRIM(CONVERT(varchar(max), c.NomAux))), ''),
                        enc.CodAux
                    )
                ) AS cliente,
                enc.CodVendedor,
                enc.Tipo,
                SUM(%s) AS monto,
                SUM(%s) AS venta_lista_folio
             FROM {$this->fuenteVentaComercial('[PRODIN].[softland].[iw_gsaen]',true)} enc
             INNER JOIN {$this->fuenteVentaComercial('[PRODIN].[softland].[iw_gmovi]',true)} m ON m.NroInt = enc.NroInt AND m.Tipo = enc.Tipo
             LEFT JOIN {$this->fuenteVentaComercial('[PRODIN].[softland].[iw_tprod]',true)} t ON t.CodProd = m.CodProd
             LEFT JOIN [PRODIN].[softland].[cwtauxi] c ON c.CodAux = enc.CodAux
             WHERE enc.CodVendedor IN (%s)
                AND enc.Tipo IN ('F', 'N', 'D')
                AND enc.Estado <> 'A'
                AND MONTH(enc.Fecha) = ? AND YEAR(enc.Fecha) = ?
             GROUP BY enc.NroInt, enc.Folio, enc.Fecha, enc.CodAux, CONVERT(varchar(max), enc.NomAux), CONVERT(varchar(max), c.NomAux), enc.CodVendedor, enc.Tipo
             ORDER BY enc.Fecha DESC, enc.Folio DESC",
            $saleExpression,
            $realExpression,
            implode(',', array_fill(0, count($vendCodes), '?'))
        );
        $stmt = $pool->prepare($sql);
        $stmt->execute(array_merge($vendCodes, [$mes, $anio]));
        $ventas = [];
        $codeTypeMap = $this->vendorCodeTypeMapFromUserId($userId);
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $code = trim((string)($row['CodVendedor'] ?? ''));
            $type = $this->vendorCodeType($code, $codeTypeMap);
            $factor = $this->vendorCodeParticipationFactor($type);
            $monto = $this->asFloat($row['monto'] ?? 0) * $factor;
            $lista = $this->asFloat($row['venta_lista_folio'] ?? 0) * $factor;
            $allocationKey = $this->sharedAllocationDocumentKey([
                'codVendedorOrigen' => $code, 'folio' => $row['Folio'],
                'tipoDocumento' => trim((string)$row['Tipo']), 'fecha' => $row['fecha_formato'],
            ]);
            if (isset($retained[$allocationKey])) {
                $monto = $retained[$allocationKey]['detalle_monto'];
                $lista = $retained[$allocationKey]['detalle_real'];
            }
            $deferred = $this->ventasDiferidas?->documento((int)($row['NroInt'] ?? 0),(string)($row['Tipo'] ?? ''));
            $ventas[] = [
                'Folio' => (int)($row['Folio'] ?? 0),
                'fecha_formato' => (string)($row['fecha_formato'] ?? ''),
                'cliente' => trim((string)($row['cliente'] ?? '')),
                'CodAux' => trim((string)($row['CodAux'] ?? '')),
                'CodVendedor' => $code,
                'tipoCodigo' => $type,
                'Tipo' => strtoupper(trim((string)($row['Tipo'] ?? ''))),
                'monto' => (int)round($monto),
                'venta_real_folio' => (int)round($lista),
                'venta_lista_folio' => (int)round($lista),
                'TotLineaReal' => (int)round($lista),
                'pct_descuento' => $this->discountPercent($lista, $monto),
                'es_compartido' => false,
            ] + (isset($retained[$allocationKey]) ? ['documento_compartido' => $allocationKey] : []) + ($deferred ? [
                'NroInt'=>abs((int)$row['NroInt']),'fecha_original'=>$deferred['fecha_original'],
                'vendedor_original'=>$deferred['vendedor_codigo'],
                'reconocimiento_diferido'=>$this->sharedCodeKey($code) !== '1',
            ] : []);
        }

        if ($includeCompartidas) {
            $ventas = array_merge($ventas, $this->fetchSharedMonthRows($vendCodes, $mes, $anio, $assignments));
            $ventas = $this->uniqueMonthRows($ventas);
            $ventas = $this->sortMonthSalesRows($ventas);
        }

        foreach ($ventas as &$venta) unset($venta['documento_compartido']);
        unset($venta);
        return ['ok' => true, 'ventas' => $ventas];
    }

    public function guiasDespacho(array $payload, array $query): array
    {
        $userId = $this->currentUserIdFromPayload($payload);
        $vendCodes = array_values(array_unique(array_filter(array_map(
            static fn(mixed $code): string => trim((string)$code),
            $this->getVendorCodes($userId)
        ))));

        if ($unavailable = $this->softlandUnavailable('las guias de despacho')) {
            return $unavailable;
        }

        if (!$vendCodes) {
            return [
                'ok' => true,
                'periodo' => null,
                'vendedor' => null,
                'resumen' => [
                    'total_folios' => 0,
                    'total_monto' => 0,
                ],
                'guias' => [],
            ];
        }

        $periodo = $this->monthYear($query);
        $vendedorSolicitado = trim((string)($query['vendedor'] ?? $query['cod_vendedor'] ?? ''));
        if ($vendedorSolicitado !== '') {
            $vendedorSolicitado = Security::validate_cod_vendedor($vendedorSolicitado);
            if (!in_array($vendedorSolicitado, $vendCodes, true)) {
                return [
                    'ok' => true,
                    'periodo' => $periodo,
                    'vendedor' => $vendedorSolicitado,
                    'resumen' => [
                        'total_folios' => 0,
                        'total_monto' => 0,
                    ],
                    'guias' => [],
                ];
            }
            $vendCodes = [$vendedorSolicitado];
        }

        $placeholders = implode(',', array_fill(0, count($vendCodes), '?'));
        $pool = $this->softland();
        $sql = "
            SELECT
                enc.NroInt,
                enc.Folio,
                CONVERT(varchar(10), enc.Fecha, 120) AS fecha_formato,
                RTRIM(enc.CodAux) AS CodAux,
                COALESCE(
                    NULLIF(LTRIM(RTRIM(CONVERT(varchar(max), a.NomAux))), ''),
                    RTRIM(enc.CodAux)
                ) AS cliente,
                RTRIM(enc.CodVendedor) AS CodVendedor,
                COALESCE(
                    NULLIF(LTRIM(RTRIM(CONVERT(varchar(max), v.VenDes))), ''),
                    RTRIM(enc.CodVendedor)
                ) AS vendedor_nombre,
                COUNT_BIG(*) AS lineas,
                SUM(m.TotLinea) AS monto
             FROM [PRODIN].[softland].[iw_gsaen] enc
             INNER JOIN [PRODIN].[softland].[iw_gmovi] m ON m.NroInt = enc.NroInt AND m.Tipo = enc.Tipo
             LEFT JOIN [PRODIN].[softland].[cwtauxi] a ON a.CodAux = enc.CodAux
             LEFT JOIN [PRODIN].[softland].[cwtvend] v ON v.VenCod = enc.CodVendedor
             WHERE enc.Concepto = 01
               AND enc.Fecha >= CONVERT(date, ?, 23) AND enc.Fecha < CONVERT(date, ?, 23)
               AND enc.Tipo = 'S'
               AND enc.Factura = 0
               AND enc.Estado = 'V'
               AND LTRIM(RTRIM(enc.CodVendedor)) IN ($placeholders)
             GROUP BY
                enc.NroInt,
                enc.Folio,
                enc.Fecha,
                enc.CodAux,
                enc.CodVendedor,
                a.NomAux,
                v.VenDes
             ORDER BY enc.Folio ASC
        ";
        $stmt = $pool->prepare($sql);
        $inicio = $this->monthStart($periodo['anio'], $periodo['mes']);
        $limite = (new DateTimeImmutable($inicio))->modify('+1 month')->format('Y-m-d');
        $stmt->execute(array_merge([$inicio, $limite], $vendCodes));
        $rows = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $rows[] = [
                'NroInt' => (int)($row['NroInt'] ?? 0),
                'Folio' => (int)($row['Folio'] ?? 0),
                'fecha_formato' => (string)($row['fecha_formato'] ?? ''),
                'CodAux' => trim((string)($row['CodAux'] ?? '')),
                'cliente' => trim((string)($row['cliente'] ?? '')),
                'CodVendedor' => trim((string)($row['CodVendedor'] ?? '')),
                'vendedor_nombre' => trim((string)($row['vendedor_nombre'] ?? '')),
                'lineas' => (int)($row['lineas'] ?? 0),
                'monto' => (int)round((float)($row['monto'] ?? 0)),
            ];
        }

        return [
            'ok' => true,
            'periodo' => $periodo,
            'vendedor' => $vendedorSolicitado !== '' ? $vendedorSolicitado : null,
            'resumen' => [
                'total_folios' => count($rows),
                'total_monto' => array_sum(array_map(static fn(array $row): int => (int)($row['monto'] ?? 0), $rows)),
            ],
            'guias' => $rows,
        ];
    }

    public function guiasDespachoDetalle(array $payload, array $query, int $folio): array
    {
        $userId = $this->currentUserIdFromPayload($payload);
        $vendCodes = array_values(array_unique(array_filter(array_map(
            static fn(mixed $code): string => trim((string)$code),
            $this->getVendorCodes($userId)
        ))));

        if ($unavailable = $this->softlandUnavailable('el detalle de las guias de despacho')) {
            return $unavailable;
        }

        if (!$vendCodes) {
            return [
                'ok' => true,
                'guia' => null,
                'detalle' => [],
            ];
        }

        $periodo = $this->monthYear($query);
        $vendedorSolicitado = trim((string)($query['vendedor'] ?? $query['cod_vendedor'] ?? ''));
        if ($vendedorSolicitado !== '') {
            $vendedorSolicitado = Security::validate_cod_vendedor($vendedorSolicitado);
            if (!in_array($vendedorSolicitado, $vendCodes, true)) {
                throw new RuntimeException('No autorizado para esta guía', 403);
            }
            $vendCodes = [$vendedorSolicitado];
        }

        $placeholders = implode(',', array_fill(0, count($vendCodes), '?'));
        $pool = $this->softland();

        $stmtCabecera = $pool->prepare(
            "SELECT TOP 1
                h.NroInt,
                h.Folio,
                CONVERT(varchar(10), h.Fecha, 120) AS fecha_formato,
                RTRIM(h.CodAux) AS CodAux,
                COALESCE(
                    NULLIF(LTRIM(RTRIM(CONVERT(varchar(max), c.NomAux))), ''),
                    RTRIM(h.CodAux)
                ) AS cliente,
                RTRIM(h.CodVendedor) AS CodVendedor,
                COALESCE(
                    NULLIF(LTRIM(RTRIM(CONVERT(varchar(max), v.VenDes))), ''),
                    RTRIM(h.CodVendedor)
                ) AS vendedor_nombre
             FROM [PRODIN].[softland].[iw_gsaen] h
             LEFT JOIN [PRODIN].[softland].[cwtauxi] c ON c.CodAux = h.CodAux
             LEFT JOIN [PRODIN].[softland].[cwtvend] v ON v.VenCod = h.CodVendedor
             WHERE h.Concepto = 01
               AND MONTH(h.Fecha) = ?
               AND YEAR(h.Fecha) = ?
               AND h.Tipo = 'S'
               AND h.Factura = 0
               AND h.Estado = 'V'
               AND h.Folio = ?
               AND LTRIM(RTRIM(h.CodVendedor)) IN ($placeholders)
             ORDER BY h.Fecha DESC, h.NroInt DESC"
        );
        $stmtCabecera->execute(array_merge([$periodo['mes'], $periodo['anio'], $folio], $vendCodes));
        $cabecera = $stmtCabecera->fetch(PDO::FETCH_ASSOC);
        if (!$cabecera) {
            throw new RuntimeException('Guía no encontrada', 404);
        }

        $nroInt = (int)($cabecera['NroInt'] ?? 0);
        if ($nroInt <= 0) {
            throw new RuntimeException('Guía no encontrada', 404);
        }

        $stmtDetalle = $pool->prepare(
            "SELECT
                m.CodProd,
                COALESCE(
                    NULLIF(LTRIM(RTRIM(CONVERT(varchar(max), m.DetProd))), ''),
                    RTRIM(m.CodProd)
                ) AS DesProd,
                CAST(ISNULL(m.CantFacturada, 0) AS float) AS Cantidad,
                CAST(ISNULL(m.TotLinea, 0) AS float) AS TotLinea,
                CASE
                    WHEN ISNULL(m.CantFacturada, 0) <> 0
                    THEN CAST(m.TotLinea AS float) / NULLIF(CAST(m.CantFacturada AS float), 0)
                    ELSE 0
                END AS PrecioUnitario
             FROM [PRODIN].[softland].[iw_gmovi] m
             WHERE m.NroInt = ?
               AND m.Tipo = 'S'
             ORDER BY m.CodProd ASC"
        );
        $stmtDetalle->execute([$nroInt]);

        $detalle = [];
        $montoTotal = 0.0;
        while ($row = $stmtDetalle->fetch(PDO::FETCH_ASSOC)) {
            $cantidad = $this->asFloat($row['Cantidad'] ?? 0);
            $precioUnitario = $this->asFloat($row['PrecioUnitario'] ?? 0);
            $totalLinea = $this->asFloat($row['TotLinea'] ?? 0);
            $montoTotal += $totalLinea;

            $detalle[] = [
                'CodProd' => trim((string)($row['CodProd'] ?? '')),
                'DesProd' => trim((string)($row['DesProd'] ?? '')),
                'Cantidad' => $cantidad,
                'PrecioUnitario' => $precioUnitario,
                'TotLinea' => (int)round($totalLinea),
            ];
        }

        return [
            'ok' => true,
            'guia' => [
                'NroInt' => $nroInt,
                'Folio' => (int)($cabecera['Folio'] ?? $folio),
                'fecha_formato' => trim((string)($cabecera['fecha_formato'] ?? '')),
                'CodAux' => trim((string)($cabecera['CodAux'] ?? '')),
                'cliente' => trim((string)($cabecera['cliente'] ?? '')),
                'CodVendedor' => trim((string)($cabecera['CodVendedor'] ?? '')),
                'vendedor_nombre' => trim((string)($cabecera['vendedor_nombre'] ?? '')),
                'monto' => (int)round($montoTotal),
                'lineas' => count($detalle),
            ],
            'detalle' => $detalle,
        ];
    }

    public function vendedoresTodos(array $payload): array
    {
        $this->currentUserIdFromPayload($payload);
        $rows = $this->db->fetchAll(
            "SELECT u.id AS usuario_id, u.nombre, uv.cod_vendedor
             FROM usuario u
             INNER JOIN usuario_vendedor uv ON uv.usuario_id = u.id
             WHERE uv.tipo <> 'C' AND u.is_active = 1
             ORDER BY u.nombre ASC, LENGTH(TRIM(uv.cod_vendedor)) ASC, TRIM(uv.cod_vendedor) ASC"
        );

        $vendedores = [];
        $vistos = [];
        foreach ($rows as $row) {
            $usuarioId = (int)($row['usuario_id'] ?? 0);
            $cod = trim((string)($row['cod_vendedor'] ?? ''));
            if ($usuarioId <= 0 || $cod === '') {
                continue;
            }
            if (!isset($vistos[$usuarioId])) {
                $vistos[$usuarioId] = ['cod' => $cod, 'nombre' => trim((string)($row['nombre'] ?? ''))];
                $vendedores[] = $vistos[$usuarioId];
            }
        }

        usort($vendedores, static fn(array $a, array $b): int => strcasecmp($a['nombre'], $b['nombre']));
        return ['ok' => true, 'vendedores' => $vendedores];
    }

    public function detalleFolio(array $payload, int $folio): array
    {
        $this->currentUserIdFromPayload($payload);

        if ($unavailable = $this->softlandUnavailable('el detalle del folio')) {
            return $unavailable;
        }
        $pool = $this->softland();
        $params = [$folio];
        $scopeSql = '';
        $jefatura = VentasPropiasAccess::esJefatura($payload);
        if ($jefatura) {
            $codes = array_values(array_unique(array_map('trim', array_column(VentasPropiasAccess::relacionesPropias($payload), 'cod_vendedor'))));
            if (!$codes) throw new RuntimeException('Sin acceso a este documento.', 403);
            $in = implode(',', array_fill(0, count($codes), '?'));
            $filters = ["LTRIM(RTRIM(h.CodVendedor)) IN ($in)"];
            array_push($params, ...$codes);
            $shares = $this->db->fetchAll("SELECT DISTINCT DATE(fecha) AS fecha, TRIM(cod_vendedor_principal) AS origen
                FROM factura_compartida WHERE folio=? AND rol='compartido' AND TRIM(cod_vendedor_compartido) IN ($in)", [$folio,...$codes]);
            foreach ($shares as $share) {
                $filters[] = '(LTRIM(RTRIM(h.CodVendedor)) = ? AND CONVERT(date,h.Fecha) = ?)';
                array_push($params, $share['origen'], $share['fecha']);
            }
            $scopeSql = ' AND (' . implode(' OR ', $filters) . ')';
        }
        $saleExpression = $this->commercialAmountSql('h.Tipo', 'm.TotLinea');
        $realExpression = $this->commercialAmountSql('h.Tipo', 'm.CantFacturada * ISNULL(t.PrecioVta, 0)');
        $stmt = $pool->prepare(
            "SELECT
                h.Folio,
                h.Fecha,
                h.Tipo,
                h.CodVendedor,
                h.CodAux,
                h.CanCod,
                COALESCE(
                    NULLIF(LTRIM(RTRIM(CONVERT(varchar(max), h.NomAux))), ''),
                    NULLIF(LTRIM(RTRIM(CONVERT(varchar(max), c.NomAux))), ''),
                    RTRIM(h.CodAux)
                ) AS Cliente,
                RTRIM(h.CodAux) AS cod_aux,
                RTRIM(h.CodAux) AS CodAux,
                RTRIM(h.CanCod) AS cancod,
                RTRIM(h.CanCod) AS CanCod,
                m.CodProd,
                LTRIM(RTRIM(CONVERT(varchar(max), m.DetProd))) AS DesProd,
                m.CantFacturada,
                $saleExpression AS TotLinea,
                $realExpression AS neto_real,
                $saleExpression AS neto_total,
                ISNULL(t.PrecioVta, 0) AS precio_real,
                CASE
                    WHEN ISNULL(m.CantFacturada, 0) <> 0
                    THEN m.TotLinea / NULLIF(m.CantFacturada, 0)
                    ELSE 0
                END AS precio_vta,
                ISNULL(t.PrecioVta, 0) AS PrecioVta
             FROM [PRODIN].[softland].[iw_gsaen] h
             INNER JOIN [PRODIN].[softland].[iw_gmovi] m ON m.NroInt = h.NroInt AND m.Tipo = h.Tipo
             LEFT JOIN [PRODIN].[softland].[cwtauxi] c ON c.CodAux = h.CodAux
             LEFT JOIN [PRODIN].[softland].[iw_tprod] t ON t.CodProd = m.CodProd
             WHERE h.Folio = ?
               AND h.Tipo IN ('F','N','D')
               AND h.Estado <> 'A'$scopeSql
             ORDER BY m.CodProd"
        );
        $stmt->execute($params);
        $rows = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $cantidad = $this->asFloat($row['CantFacturada'] ?? 0);
            $totalCobrado = $this->asFloat($row['neto_total'] ?? 0);
            $precioLista = $this->asFloat($row['precio_real'] ?? 0);
            $totalReal = $this->commercialAmount(
                $this->lineListTotal($cantidad, $precioLista),
                $row['Tipo'] ?? ''
            );
            $precioVenta = $this->lineSalePrice($totalCobrado, $cantidad);

            $row['CantFacturada'] = $cantidad;
            $row['neto_real'] = $totalReal;
            $row['neto_total'] = $totalCobrado;
            $row['precio_real'] = $precioLista;
            $row['precio_vta'] = $precioVenta;
            $row['PrecioVta'] = $precioLista;
            $row['Tipo'] = strtoupper(trim((string)($row['Tipo'] ?? '')));
            $row['tipo'] = $row['Tipo'];
            $row['tipo_folio'] = $row['Tipo'];
            $row['dcto'] = $this->discountPercent($totalReal, $totalCobrado);
            $rows[] = $row;
        }
        if ($jefatura && !$rows) throw new RuntimeException('Sin acceso a este documento.', 403);
        return ['ok' => true, 'folio' => $folio, 'detalle' => $rows];
    }

    public function cartera(array $payload, array $query): array
    {
        return $this->carteraConClasificacionEfectiva($payload, $query);
    }

    public function carteraIndicadores(array $payload, array $query): array
    {
        $fecha = $this->monthYear($query);
        $periodo = sprintf('%04d-%02d', $fecha['anio'], $fecha['mes']);
        $overrides = $this->overridesCartera?->listar(['periodo' => $periodo, 'activo' => 1]) ?? [];
        $result = $this->carteraOptimizada($payload, $query, soloIndicadores: !$overrides, omitirContactos: true);
        if ($overrides) $result = $this->carteraEfectiva($result, $payload, $query, $overrides);
        return array_diff_key($result, array_flip(['total', 'activos', 'inactivos', 'nuevos', 'recuperados', 'activosMesActual', 'debug']));
    }

    public function carteraForUser(
        int $userId,
        array $query,
        int $diasInactividad = 180,
        int $diasRecuperacion = 180
    ): array
    {
        if ($userId <= 0) {
            throw new RuntimeException('Vendedor invalido.', 400);
        }
        if ($diasInactividad < 1 || $diasRecuperacion < 1) {
            throw new RuntimeException('Las ventanas de cartera deben ser positivas.', 400);
        }

        return $this->carteraConClasificacionEfectiva(['sub' => $userId], $query, $diasRecuperacion, $diasInactividad);
    }

    /** Punto único para /cartera y dashboardForUser(), sin alterar el motor histórico. */
    private function carteraConClasificacionEfectiva(array $payload, array $query, ?int $diasRecuperacion = null, int $diasInactividad = 90): array
    {
        $automatico = $this->carteraOptimizada($payload, $query, $diasRecuperacion, $diasInactividad);
        return $this->carteraEfectiva($automatico, $payload, $query);
    }

    /** Conserva todas las métricas y listas ajenas a clasificación. */
    private function carteraEfectiva(array $automatico, array $payload, array $query, ?array $overrides = null): array
    {
        if ($this->overridesCartera === null || !isset($automatico['nuevos'], $automatico['recuperados'])) return $automatico;
        $date = $this->monthYear($query);
        $period = sprintf('%04d-%02d', $date['anio'], $date['mes']);
        $overrides ??= $this->overridesCartera->listar(['periodo' => $period, 'activo' => 1]);
        if (!$overrides) return $automatico;
        $codes = $this->getVendorCodes($this->currentUserIdFromPayload($payload));
        $filter = trim((string)($query['cod_vendedor'] ?? ''));
        if ($filter !== '') $codes = in_array($filter, $codes, true) ? [$filter] : [];
        if (!$codes) return $automatico;
        $rutByCode = [];
        $clientCodes = array_values(array_unique(array_filter(array_merge(
            array_column($automatico['nuevos'], 'CodAux'), array_column($automatico['recuperados'], 'CodAux')))));
        // La cartera histórica no expone RUT. Solo se usa este mapa interno de lectura en bloque.
        foreach (array_chunk($clientCodes, 500) as $batch) {
            $in = implode(',', array_fill(0, count($batch), '?'));
            $stmt = $this->softland()->prepare("SELECT LTRIM(RTRIM(CodAux)) AS CodAux, RutAux FROM [PRODIN].[softland].[cwtauxi] WHERE CodAux IN ($in)");
            $stmt->execute($batch);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) $rutByCode[trim((string)$row['CodAux'])] = $row['RutAux'];
        }
        $identity = static fn(array $event): ?string => ClienteClasificacionEfectivaService::clave($period, $rutByCode[trim((string)$event['CodAux'])] ?? null);
        $plan = ClienteClasificacionEfectivaService::planificar($automatico['nuevos'], $automatico['recuperados'], $overrides, $identity,
            static function (array &$events, array $matches): void {
                // Cartera no suma importes por segmento: conserva un único cliente existente.
                foreach (array_slice($matches, 1) as $id) unset($events[$id]);
            });
        $assigned = array_fill_keys(array_map('strval', array_column($automatico['total'], 'CodAux')), true);
        $newCodes = [];
        foreach ($plan['inclusiones'] as $item) if ($item['categoria'] === 'nuevos') $newCodes[] = $item['override']['codaux'];
        foreach (array_chunk(array_values(array_unique(array_filter($newCodes))), 500) as $batch) {
            $inClients = implode(',', array_fill(0, count($batch), '?'));
            $inVendors = implode(',', array_fill(0, count($codes), '?'));
            $stmt = $this->softland()->prepare("SELECT DISTINCT LTRIM(RTRIM(CodAux)) AS CodAux FROM [PRODIN].[softland].[cwtauxven] WHERE CodAux IN ($inClients) AND VenCod IN ($inVendors)");
            $stmt->execute(array_merge($batch, $codes));
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) $assigned[trim((string)$row['CodAux'])] = true;
        }
        $vendorKeys = array_map($this->sharedCodeKey(...), $codes);
        $baseRows = array_column($automatico['total'], null, 'CodAux');
        foreach ($plan['inclusiones'] as $item) {
            $row = $item['override'];
            $kind = $item['categoria'];
            // Respeta los dos criterios históricos: nuevos por asignación, recuperados por factura del vendedor.
            if ($kind === 'nuevos' && !isset($assigned[$row['codaux']])) continue;
            if ($kind === 'recuperados' && !in_array($this->sharedCodeKey($row['codigo_vendedor_origen']), $vendorKeys, true)) continue;
            $evidence = ClienteClasificacionEfectivaService::evidencia($row);
            $base = $baseRows[$row['codaux']] ?? ['CodAux' => $row['codaux'], 'NomAux' => $row['cliente_nombre'],
                'FONAUX1' => '', 'FonAux2' => '', 'EMail' => '', 'FechaUltimaCompra' => null,
                'FechaUltimaCompraVendedor' => null, 'FechaPrimeraCompra' => null, 'FechaMinMesActual' => null,
                'FechaUltimaCompraPrevia' => null, 'DiasInactividadPrevia' => null,
                'EsActivo' => 0, 'EsInactivo' => 0, 'EsActivoMesActual' => 0];
            if ($kind === 'nuevos') {
                $event = array_replace($base, ['NomAux' => $row['cliente_nombre'], 'EsNuevo' => 1, 'EsRecuperado' => 0]);
            } else {
                $event = ['CodAux' => $row['codaux'], 'CodCliente' => $row['codaux'], 'CodVendedor' => $row['codigo_vendedor_origen'],
                    'Folio' => $row['folio'], 'NroInt' => $row['nroint'], 'NomAux' => $row['cliente_nombre'],
                    'FONAUX1' => $base['FONAUX1'], 'FonAux2' => $base['FonAux2'], 'EMail' => $base['EMail'],
                    'FechaUltimaCompra' => $evidence['fecha'], 'FechaCompra' => $evidence['fecha'],
                    'FechaUltimaCompraPrevia' => $base['FechaUltimaCompraPrevia'], 'FechaCompraAnterior' => $base['FechaUltimaCompraPrevia'],
                    'DiasInactividadPrevia' => $base['DiasInactividadPrevia'], 'DiasSinComprar' => $base['DiasInactividadPrevia'],
                    'DiasRecuperacion' => $automatico['DiasRecuperacion'], 'Area' => $this->userAreaFromPayload($payload),
                    'EsRecuperado' => 1, 'Recuperado' => true];
            }
            // Solo campos del contrato público; nunca enviar evidencia ni auditoría administrativa.
            $plan[$kind][] = $event;
        }
        $automatico['nuevos'] = array_values($plan['nuevos']);
        $automatico['recuperados'] = array_values($plan['recuperados']);
        $automatico['ClientesNuevos'] = count($automatico['nuevos']);
        $automatico['ClientesRecuperados'] = count($automatico['recuperados']);
        return $automatico;
    }

    private function clasificarClienteCartera(
        ?DateTimeImmutable $fechaPrimera,
        ?DateTimeImmutable $fechaUltimaPrevia,
        ?DateTimeImmutable $fechaPrimeraPeriodo,
        DateTimeImmutable $desde,
        DateTimeImmutable $hasta,
        ?int $diasRecuperacion
    ): array {
        $esNuevo = $fechaPrimera !== null && $fechaPrimera >= $desde && $fechaPrimera <= $hasta;
        $diasInactividad = $fechaUltimaPrevia && $fechaPrimeraPeriodo
            ? (int)$fechaUltimaPrevia->diff($fechaPrimeraPeriodo)->days
            : null;
        $esRecuperadoBase = !$esNuevo && $fechaUltimaPrevia !== null && $fechaPrimeraPeriodo !== null;
        $esRecuperado = $diasRecuperacion === null
            ? $esRecuperadoBase
            : $esRecuperadoBase && $diasInactividad !== null && $diasInactividad >= $diasRecuperacion;

        return [
            'nuevo' => $esNuevo,
            'recuperado' => $esRecuperado,
            'diasInactividad' => $diasInactividad,
        ];
    }

    private function carteraOptimizada(
        array $payload,
        array $query,
        ?int $diasRecuperacion = null,
        int $diasInactividad = 90,
        bool $soloIndicadores = false,
        bool $omitirContactos = false
    ): array
    {
        @set_time_limit(120);

        $userId = $this->currentUserIdFromPayload($payload);
        $vendCodes = array_values(array_unique(array_filter(array_map(
            static fn(mixed $value): string => trim((string)$value),
            $this->getVendorCodes($userId)
        ))));
        $codVendedorFiltro = trim((string)($query['cod_vendedor'] ?? ''));
        $codVendedorFiltroValido = null;
        if ($codVendedorFiltro !== '') {
            $codVendedorFiltro = Security::validate_cod_vendedor($codVendedorFiltro);
            if (in_array($codVendedorFiltro, $vendCodes, true)) {
                $codVendedorFiltroValido = $codVendedorFiltro;
                $vendCodes = [$codVendedorFiltro];
            } else {
                $vendCodes = [];
            }
        }
        $params = $this->monthYear($query);
        $mes = $params['mes'];
        $anio = $params['anio'];
        $areaUsuario = $this->userAreaFromPayload($payload);
        $diasCartera = $this->carteraDaysForArea($areaUsuario);
        $diasInactividad = $diasCartera['inactividad'];
        $diasRecuperacion = $diasCartera['recuperacion'];

        if ($unavailable = $this->softlandUnavailable('la cartera de clientes')) {
            return $unavailable;
        }
        if (!$vendCodes) {
            return [
                'ok' => true,
                'TotalClientes' => 0,
                'ClientesActivos' => 0,
                'ClientesInactivos' => 0,
                'ClientesNuevos' => 0,
                'ClientesRecuperados' => 0,
                'ClientesActivosMesActual' => 0,
                'DiasInactividad' => $diasInactividad,
                'DiasRecuperacion' => $diasRecuperacion,
                'total' => [], 'activos' => [], 'inactivos' => [], 'nuevos' => [], 'recuperados' => [], 'activosMesActual' => [],
            ];
        }

        $desde = new DateTimeImmutable($this->monthStart($anio, $mes));
        $hasta = new DateTimeImmutable($this->monthEnd($anio, $mes));
        $hastaExclusivo = $desde->modify('first day of next month');
        $ventanaActiva = $hasta->modify(sprintf('-%d days', $diasInactividad));

        $paramsClients = [];
        $inClients = $this->inClause($vendCodes, $paramsClients);
        $pool = $this->softland();
        [$docsOriginales,$eventosDiferidos] = $this->ventasDiferidas?->periodoCartera($desde->format('Y-m'),$userId,$vendCodes,$this->clasificarFacturaDiferida(...)) ?? [[],[]];
        $soloIndicadores = $soloIndicadores && !$docsOriginales && !$eventosDiferidos;
        $asignadosSql = "SELECT DISTINCT CodAux FROM [PRODIN].[softland].[cwtauxven] WHERE VenCod IN ($inClients)";
        $paramsPurchases = $paramsClients;
        $asignadosNormalizados = "SELECT LTRIM(RTRIM(asignados.CodAux)) FROM ($asignadosSql) asignados
                                WHERE LTRIM(RTRIM(asignados.CodAux)) NOT IN ('', '0')";
        $inPurchases = $asignadosNormalizados;
        $clientCodes = [];
        if (!$soloIndicadores) {
            $clientsStmt = $pool->prepare($asignadosSql);
            $clientsStmt->execute($paramsClients);
            $clients = $clientsStmt->fetchAll(PDO::FETCH_ASSOC);
            $clientCodes = array_values(array_filter(array_map(static function (array $row): string {
                return trim((string)($row['CodAux'] ?? ''));
            }, $clients)));
            $clientCodes = array_values(array_unique([...$clientCodes,...array_column($eventosDiferidos,'codaux')]));
            if (!$clientCodes) {
                $empty = [
                    'ok' => true,
                    'TotalClientes' => 0,
                    'ClientesActivos' => 0,
                    'ClientesInactivos' => 0,
                    'ClientesNuevos' => 0,
                    'ClientesRecuperados' => 0,
                    'ClientesActivosMesActual' => 0,
                    'DiasInactividad' => $diasInactividad,
                    'DiasRecuperacion' => $diasRecuperacion,
                    'total' => [], 'activos' => [], 'inactivos' => [], 'nuevos' => [], 'recuperados' => [], 'activosMesActual' => [],
                ];
                if (filter_var($query['debug'] ?? false, FILTER_VALIDATE_BOOL)) {
                    $empty['debug'] = [
                        'usuario_id' => $userId,
                        'codigos_usuario_vendedor_exactos' => $vendCodes,
                        'cod_vendedor_filtro' => $codVendedorFiltroValido,
                        'clientes_devueltos_por_cwtauxven' => [],
                    ];
                }
                return $empty;
            }
            $paramsPurchases = [];
            $inPurchases = $this->inClause($clientCodes, $paramsPurchases);
        }
        $inCurrentVendors = implode(',', array_fill(0, count($vendCodes), '?'));
        $fechaDesde = $desde->format('Y-m-d');
        $fechaHasta = $hasta->format('Y-m-d');
        $fechaActivaDesde = $ventanaActiva->format('Y-m-d');

        $datosContacto = ",
                    MAX(NULLIF(LTRIM(RTRIM(CONVERT(varchar(max), a.NomAux))), '')) AS NomAux,
                    MAX(NULLIF(LTRIM(RTRIM(CONVERT(varchar(max), a.FonAux1))), '')) AS FONAux1,
                    MAX(NULLIF(LTRIM(RTRIM(CONVERT(varchar(max), a.FonAux2))), '')) AS FonAux2,
                    MAX(NULLIF(LTRIM(RTRIM(CONVERT(varchar(max), a.EMail))), '')) AS EMail";
        $columnasDetalle = $soloIndicadores ? '' : ",
                    MAX(CONVERT(date, h.Fecha)) AS FechaUltima,
                    MIN(CASE WHEN h.Fecha >= ? AND h.Fecha <= ? THEN CONVERT(date, h.Fecha) END) AS FechaMinMesActual,
                    MAX(CASE WHEN h.Fecha < ? THEN CONVERT(date, h.Fecha) END) AS FechaUltimaPrevia,
                    MAX(CASE WHEN LTRIM(RTRIM(h.CodVendedor)) IN ($inCurrentVendors) THEN CONVERT(date, h.Fecha) END) AS FechaUltimaVendedor"
                    . ($omitirContactos ? '' : $datosContacto);
        // Los indicadores solo necesitan que el cliente exista en el maestro.
        $maestro = '[PRODIN].[softland].[cwtauxi] a';
        $joinMaestro = $omitirContactos ? '' : "INNER JOIN $maestro ON a.CodAux = h.CodAux";
        $existeEnMaestro = $omitirContactos ? "AND EXISTS (SELECT 1 FROM $maestro WHERE a.CodAux = h.CodAux)" : '';
        $comprasSql = "SELECT h.CodAux,
                    MIN(CONVERT(date, h.Fecha)) AS FechaPrimera,
                    MAX(CASE WHEN h.Fecha >= ? AND h.Fecha <= ? AND LTRIM(RTRIM(h.CodVendedor)) IN ($inCurrentVendors) THEN 1 ELSE 0 END) AS TieneMesActual,
                    MAX(CASE WHEN h.Fecha >= ? AND LTRIM(RTRIM(h.CodVendedor)) IN ($inCurrentVendors) THEN 1 ELSE 0 END) AS EsActivo$columnasDetalle
             FROM {$this->fuenteHistoriaComercial('[PRODIN].[softland].[iw_gsaen]')} h
             $joinMaestro
             WHERE h.CodAux IN ($inPurchases)
               $existeEnMaestro
               AND h.Tipo = 'F'
               AND h.Estado <> 'A'
               AND h.Fecha <= ?
             GROUP BY h.CodAux";
        $paramsCompras = [$fechaDesde, $fechaHasta, ...$vendCodes, $fechaActivaDesde, ...$vendCodes,
            ...($soloIndicadores ? [] : [$fechaDesde, $fechaHasta, $fechaDesde, ...$vendCodes]),
            ...$paramsPurchases, $fechaHasta];
        $stmt = $pool->prepare($soloIndicadores
            ? "SELECT COUNT(*) AS TotalClientes, COALESCE(SUM(EsActivo), 0) AS ClientesActivos,
                      COALESCE(SUM(TieneMesActual), 0) AS ClientesActivosMesActual,
                      COUNT(CASE WHEN FechaPrimera BETWEEN ? AND ? THEN 1 END) AS ClientesNuevos
               FROM ($comprasSql) compras WHERE LTRIM(RTRIM(compras.CodAux)) <> ''"
            : "$comprasSql ORDER BY h.CodAux ASC");
        $stmt->execute($soloIndicadores ? [$fechaDesde, $fechaHasta, ...$paramsCompras] : $paramsCompras);

        $indicadores = [];
        if ($soloIndicadores) {
            $indicadores = array_map('intval', $stmt->fetch(PDO::FETCH_ASSOC) ?: []);
            $indicadores['ClientesInactivos'] = $indicadores['TotalClientes'] - $indicadores['ClientesActivos'];
            $stmt->closeCursor();
        }

        $rows = [];
        while (!$soloIndicadores && ($row = $stmt->fetch(PDO::FETCH_ASSOC))) {
            $codAux = trim((string)($row['CodAux'] ?? ''));
            if ($codAux === '') {
                continue;
            }

            $fechaUltima = !empty($row['FechaUltima']) ? new DateTimeImmutable((string)$row['FechaUltima']) : null;
            $fechaPrimera = !empty($row['FechaPrimera']) ? new DateTimeImmutable((string)$row['FechaPrimera']) : null;
            $fechaMinMes = !empty($row['FechaMinMesActual']) ? new DateTimeImmutable((string)$row['FechaMinMesActual']) : null;
            $fechaUltimaPrevia = !empty($row['FechaUltimaPrevia']) ? new DateTimeImmutable((string)$row['FechaUltimaPrevia']) : null;

            $esActivo = (bool)($row['EsActivo'] ?? 0);
            $esInactivo = !$esActivo;
            $clasificacion = $this->clasificarClienteCartera(
                $fechaPrimera,
                $fechaUltimaPrevia,
                $fechaMinMes,
                $desde,
                $hasta,
                $diasRecuperacion
            );
            $esNuevo = $clasificacion['nuevo'];
            $esRecuperado = $clasificacion['recuperado'];
            $diasInactividadPrevia = $clasificacion['diasInactividad'];
            $esActivoMesActual = (bool)($row['TieneMesActual'] ?? 0);

            $rows[] = [
                'CodAux' => $codAux,
                'NomAux' => trim((string)($row['NomAux'] ?? '')),
                'FONAUX1' => trim((string)($row['FONAux1'] ?? '')),
                'FonAux2' => trim((string)($row['FonAux2'] ?? '')),
                'EMail' => trim((string)($row['EMail'] ?? '')),
                'FechaUltimaCompra' => $fechaUltima?->format('Y-m-d'),
                'FechaUltimaCompraVendedor' => !empty($row['FechaUltimaVendedor']) ? (new DateTimeImmutable((string)$row['FechaUltimaVendedor']))->format('Y-m-d') : null,
                'FechaPrimeraCompra' => $fechaPrimera?->format('Y-m-d'),
                'FechaMinMesActual' => $fechaMinMes?->format('Y-m-d'),
                'FechaUltimaCompraPrevia' => $fechaUltimaPrevia?->format('Y-m-d'),
                'DiasInactividadPrevia' => $diasInactividadPrevia,
                'EsActivo' => $esActivo ? 1 : 0,
                'EsInactivo' => $esInactivo ? 1 : 0,
                'EsNuevo' => $esNuevo ? 1 : 0,
                'EsRecuperado' => $esRecuperado ? 1 : 0,
                'EsActivoMesActual' => $esActivoMesActual ? 1 : 0,
            ];
        }

        $paramsRecovered = [];
        $inRecoveredVendors = $this->inClause($vendCodes, $paramsRecovered);
        $contactos = $omitirContactos ? '' : $datosContacto;
        $joinContactos = $omitirContactos ? '' : 'LEFT JOIN [PRODIN].[softland].[cwtauxi] a ON a.CodAux = h.CodAux';
        $columnasContacto = $omitirContactos ? '' : ', ca.NomAux, ca.FONAux1, ca.FonAux2, ca.EMail';
        $salidaContacto = $omitirContactos ? '' : ', NomAux, FONAux1, FonAux2, EMail';
        $diferidos = $soloIndicadores ? $this->ventasDiferidas?->idsFacturasDiferidas() ?? [] : [];
        $excluirDiferidos = $diferidos ? 'AND ABS(NroInt) NOT IN ('.implode(',', $diferidos).')' : '';
        // Excluir las facturas diferidas tras elegir rn = 1 evita promover otra compra del mismo cliente.
        $salidaRecuperados = $soloIndicadores
            ? "SELECT COUNT(*) AS ClientesRecuperados FROM Recuperaciones
               WHERE rn = 1 $excluirDiferidos AND EXISTS ($asignadosNormalizados)"
            : "SELECT CodCliente, CodCliente AS CodAux, CodVendedor, Folio, NroInt, FechaCompra,
                      FechaCompraAnterior, DiasSinComprar$salidaContacto
               FROM Recuperaciones WHERE rn = 1 ORDER BY CodVendedor, DiasSinComprar DESC, CodCliente";
        $recoveredStmt = $pool->prepare(
            "WITH ComprasActuales AS (
                SELECT
                    LTRIM(RTRIM(h.CodAux)) AS CodCliente,
                    LTRIM(RTRIM(h.CodVendedor)) AS CodVendedor,
                    h.Folio,
                    h.NroInt,
                    CAST(h.Fecha AS date) AS FechaCompra$contactos
                FROM {$this->fuenteHistoriaComercial('[PRODIN].[softland].[iw_gsaen]')} h
                $joinContactos
                WHERE h.Tipo = 'F'
                  AND h.Estado <> 'A'
                  AND h.Fecha >= ?
                  AND h.Fecha < ?
                  AND LTRIM(RTRIM(h.CodVendedor)) IN ($inRecoveredVendors)
                GROUP BY
                    LTRIM(RTRIM(h.CodAux)),
                    LTRIM(RTRIM(h.CodVendedor)),
                    h.Folio,
                    h.NroInt,
                    CAST(h.Fecha AS date)
             ),
             Recuperaciones AS (
                SELECT
                    ca.CodCliente,
                    ca.CodVendedor,
                    ca.Folio,
                    ca.NroInt,
                    ca.FechaCompra,
                    prev.FechaCompraAnterior,
                    DATEDIFF(DAY, prev.FechaCompraAnterior, ca.FechaCompra) AS DiasSinComprar$columnasContacto,
                    ROW_NUMBER() OVER (
                        PARTITION BY ca.CodCliente
                        ORDER BY ca.FechaCompra ASC, ca.NroInt ASC, ca.Folio ASC
                    ) AS rn
                FROM ComprasActuales ca
                OUTER APPLY (
                    SELECT TOP 1 CAST(hPrev.Fecha AS date) AS FechaCompraAnterior
                    FROM {$this->fuenteHistoriaComercial('[PRODIN].[softland].[iw_gsaen]')} hPrev
                    WHERE LTRIM(RTRIM(hPrev.CodAux)) = ca.CodCliente
                      AND hPrev.Tipo = 'F'
                      AND hPrev.Estado <> 'A'
                      AND hPrev.Fecha < ca.FechaCompra
                    ORDER BY hPrev.Fecha DESC, hPrev.NroInt DESC, hPrev.Folio DESC
                ) prev
                WHERE prev.FechaCompraAnterior IS NOT NULL
                  AND DATEDIFF(DAY, prev.FechaCompraAnterior, ca.FechaCompra) > ?
             )
             $salidaRecuperados"
        );
        $recoveredStmt->execute(array_merge(
            [$desde->format('Y-m-d'), $hastaExclusivo->format('Y-m-d')],
            $paramsRecovered,
            [$diasRecuperacion],
            $soloIndicadores ? $paramsClients : []
        ));
        if ($soloIndicadores) {
            return ['ok' => true, 'DiasInactividad' => $diasInactividad, 'DiasRecuperacion' => $diasRecuperacion,
                'ClientesRecuperados' => (int)$recoveredStmt->fetchColumn()] + $indicadores;
        }

        $recuperados = [];
        while ($row = $recoveredStmt->fetch(PDO::FETCH_ASSOC)) {
            if ($this->ventasDiferidas?->documento((int)($row['NroInt'] ?? 0),'F') !== null) continue;
            $fechaCompra = !empty($row['FechaCompra']) ? new DateTimeImmutable((string)$row['FechaCompra']) : null;
            $fechaAnterior = !empty($row['FechaCompraAnterior']) ? new DateTimeImmutable((string)$row['FechaCompraAnterior']) : null;
            $diasSinComprar = is_numeric($row['DiasSinComprar'] ?? null) ? (int)$row['DiasSinComprar'] : null;

            $recuperados[] = [
                'CodAux' => trim((string)($row['CodAux'] ?? '')),
                'CodCliente' => trim((string)($row['CodCliente'] ?? '')),
                'CodVendedor' => trim((string)($row['CodVendedor'] ?? '')),
                'Folio' => trim((string)($row['Folio'] ?? '')),
                'NroInt' => trim((string)($row['NroInt'] ?? '')),
                'NomAux' => trim((string)($row['NomAux'] ?? '')),
                'FONAUX1' => trim((string)($row['FONAux1'] ?? '')),
                'FonAux2' => trim((string)($row['FonAux2'] ?? '')),
                'EMail' => trim((string)($row['EMail'] ?? '')),
                'FechaUltimaCompra' => $fechaCompra?->format('Y-m-d'),
                'FechaCompra' => $fechaCompra?->format('Y-m-d'),
                'FechaUltimaCompraPrevia' => $fechaAnterior?->format('Y-m-d'),
                'FechaCompraAnterior' => $fechaAnterior?->format('Y-m-d'),
                'DiasInactividadPrevia' => $diasSinComprar,
                'DiasSinComprar' => $diasSinComprar,
                'DiasRecuperacion' => $diasRecuperacion,
                'Area' => $areaUsuario,
                'EsRecuperado' => 1,
                'Recuperado' => true,
            ];
        }

        if ($this->ventasDiferidas !== null) {
            [$rows,$recuperados] = $this->aplicarDiferidasCartera($rows,$recuperados,$docsOriginales,$eventosDiferidos,$diasRecuperacion,$areaUsuario);
        }
        if ($omitirContactos) {
            $activos = array_sum(array_column($rows, 'EsActivo'));
            $nuevos = array_values(array_filter($rows, static fn(array $row): bool => (int)$row['EsNuevo'] === 1));
            // Los ajustes manuales solo usan las listas de nuevos y recuperados y los códigos asignados.
            return ['ok' => true, 'TotalClientes' => count($rows), 'ClientesActivos' => $activos,
                'ClientesInactivos' => count($rows) - $activos, 'ClientesNuevos' => count($nuevos),
                'ClientesRecuperados' => count($recuperados), 'ClientesActivosMesActual' => array_sum(array_column($rows, 'EsActivoMesActual')),
                'DiasInactividad' => $diasInactividad, 'DiasRecuperacion' => $diasRecuperacion,
                'total' => $rows, 'nuevos' => $nuevos, 'recuperados' => $recuperados];
        }
        $recuperadosPorCliente = array_fill_keys(array_map(
            static fn(array $r): string => trim((string)($r['CodAux'] ?? '')),
            $recuperados
        ), true);
        foreach ($rows as &$row) {
            $row['EsRecuperado'] = isset($recuperadosPorCliente[trim((string)($row['CodAux'] ?? ''))]) ? 1 : 0;
        }
        unset($row);

        $total = $rows;
        $fechaActividadVendedor = static fn(array $r): array => array_replace($r, ['FechaUltimaCompra' => $r['FechaUltimaCompraVendedor']]);
        $activos = array_map($fechaActividadVendedor, array_values(array_filter($rows, static fn(array $r): bool => (int)($r['EsActivo'] ?? 0) === 1)));
        $inactivos = array_map($fechaActividadVendedor, array_values(array_filter($rows, static fn(array $r): bool => (int)($r['EsInactivo'] ?? 0) === 1)));
        $nuevos = array_values(array_filter($rows, static fn(array $r): bool => (int)($r['EsNuevo'] ?? 0) === 1));
        $activosMesActual = array_values(array_filter($rows, static fn(array $r): bool => (int)($r['EsActivoMesActual'] ?? 0) === 1));

        $result = [
            'ok' => true,
            'TotalClientes' => count($total),
            'ClientesActivos' => count($activos),
            'ClientesInactivos' => count($inactivos),
            'ClientesNuevos' => count($nuevos),
            'ClientesRecuperados' => count($recuperados),
            'ClientesActivosMesActual' => count($activosMesActual),
            'DiasInactividad' => $diasInactividad,
            'DiasRecuperacion' => $diasRecuperacion,
            'total' => $total,
            'activos' => $activos,
            'inactivos' => $inactivos,
            'nuevos' => $nuevos,
            'recuperados' => $recuperados,
            'activosMesActual' => $activosMesActual,
        ];

        if (filter_var($query['debug'] ?? false, FILTER_VALIDATE_BOOL)) {
            $result['debug'] = [
                'usuario_id' => $userId,
                'codigos_usuario_vendedor_exactos' => array_values($vendCodes),
                'cod_vendedor_filtro' => $codVendedorFiltroValido,
                'clientes_devueltos_por_cwtauxven' => array_values(array_unique($clientCodes)),
            ];
        }

        return $result;
    }

    private function aplicarDiferidasCartera(array $rows, array $recuperados, array $originales, array $eventos, int $dias, string $area): array
    {
        $originalesPorCodigo = [];
        foreach ($originales as $doc) $originalesPorCodigo[$doc['codaux'].'|'.$doc['fecha_original']] = true;
        $base = array_column($rows,null,'CodAux');
        foreach ($base as &$row) {
            if (isset($originalesPorCodigo[$row['CodAux'].'|'.$row['FechaPrimeraCompra']])) $row['EsNuevo'] = 0;
        }
        unset($row);
        if (!$eventos) return [array_values($base),$recuperados];

        $ids = array_column($eventos,'nroint');
        $in = implode(',',array_fill(0,count($ids),'?'));
        $stmt = $this->softland()->prepare("SELECT NroInt FROM [PRODIN].[softland].[iw_gsaen]
            WHERE Tipo='F' AND Estado<>'A' AND NroInt IN ($in)");
        $stmt->execute($ids);
        $vigentes = array_fill_keys(array_column($stmt->fetchAll(PDO::FETCH_ASSOC),'NroInt'),true);
        $recuperados = array_column($recuperados,null,'CodAux');
        foreach ($eventos as $doc) {
            if (!isset($vigentes[$doc['nroint']])) continue;
            $code = $doc['codaux'];
            $fecha = VentaDiferidaAtribucion::fechaReconocimiento($doc);
            $saved = $doc['clasificacion'];
            $base[$code] ??= ['CodAux'=>$code,'NomAux'=>$doc['cliente'],'FONAUX1'=>'','FonAux2'=>'','EMail'=>'',
                'FechaUltimaCompra'=>$doc['fecha_original'],'FechaPrimeraCompra'=>null,'FechaUltimaCompraPrevia'=>null,
                'DiasInactividadPrevia'=>null,'EsNuevo'=>0,'EsRecuperado'=>0];
            $base[$code]['FechaUltimaCompraVendedor'] = max((string)($base[$code]['FechaUltimaCompraVendedor'] ?? ''),$fecha);
            $base[$code]['FechaMinMesActual'] ??= $fecha;
            $base[$code]['EsActivoMesActual'] = $base[$code]['EsActivo'] = 1;
            $base[$code]['EsInactivo'] = 0;
            if ($saved['cartera'] === 'nuevos') {
                $base[$code]['EsNuevo'] = 1;
                $base[$code]['FechaPrimeraCompra'] = $doc['fecha_original'];
                continue;
            }
            $recuperados[$code] = array_replace($base[$code],['CodCliente'=>$code,'CodVendedor'=>$doc['vendedor_codigo'],
                'Folio'=>(string)$doc['folio'],'NroInt'=>(string)$doc['nroint'],'FechaCompra'=>$fecha,'FechaOriginal'=>$doc['fecha_original'],
                'FechaCompraAnterior'=>$saved['ultima_compra'],'FechaUltimaCompraPrevia'=>$saved['ultima_compra'],
                'DiasInactividadPrevia'=>$saved['dias'],'DiasSinComprar'=>$saved['dias'],'DiasRecuperacion'=>$dias,
                'Area'=>$area,'EsRecuperado'=>1,'Recuperado'=>true]);
        }
        return [array_values($base),array_values($recuperados)];
    }

    public function compartirLista(array $payload, array $query): array
    {
        $codigosCoord = $this->coordinatorCodes($payload);
        if (!$codigosCoord) {
            throw new RuntimeException('No autorizado para compartir', 403);
        }

        $periodoSolicitado = $this->monthYear($query);
        $mes = $periodoSolicitado['mes'];
        $anio = $periodoSolicitado['anio'];

        $placeholders = implode(',', array_fill(0, count($codigosCoord), '?'));
        $foliosYaAsignados = $this->db->fetchAll(
            "SELECT DISTINCT folio
             FROM factura_compartida
             WHERE cod_vendedor_principal IN ($placeholders)
               AND rol = 'compartido'",
            $codigosCoord
        );
        $exclude = array_map(static fn(array $row): int => (int)$row['folio'], $foliosYaAsignados);
        $excludeSql = $exclude ? ' AND h.Folio NOT IN (' . implode(',', array_map('intval', $exclude)) . ')' : '';

        $softland = $this->db->softland();
        $saleExpression = $this->commercialAmountSql('h.Tipo', 'm.TotLinea');
        $sql = "
            SELECT TOP 200
                h.Folio,
                CONVERT(varchar(10), h.Fecha, 103) AS fecha_formato,
                COALESCE(NULLIF(LTRIM(RTRIM(c.NomAux)), ''), NULLIF(LTRIM(RTRIM(h.CodAux)), '')) AS cliente,
                ROUND(SUM($saleExpression), 0) AS monto,
                h.CodVendedor
            FROM [PRODIN].[softland].[iw_gsaen] h
            LEFT JOIN [PRODIN].[softland].[cwtauxi] c ON c.CodAux = h.CodAux
            INNER JOIN [PRODIN].[softland].[iw_gmovi] m ON m.NroInt = h.NroInt AND m.Tipo = h.Tipo
            WHERE h.CodVendedor IN ($placeholders)
              AND MONTH(h.Fecha) = ?
              AND YEAR(h.Fecha) = ?
              AND h.Tipo IN ('F','N','D')
              AND h.Estado <> 'A'
              $excludeSql
            GROUP BY h.Folio, h.Fecha, h.CodAux, c.NomAux, h.CodVendedor
            ORDER BY h.Fecha DESC
        ";

        $loadFolios = static function (PDO $softland, string $sql, array $params): array {
            $stmt = $softland->prepare($sql);
            $stmt->execute($params);
            return array_map(static function (array $row): array {
                return [
                    'Folio' => (int)($row['Folio'] ?? 0),
                    'fecha_formato' => trim((string)($row['fecha_formato'] ?? '')),
                    'cliente' => trim((string)($row['cliente'] ?? '')),
                    'monto' => (int)round((float)($row['monto'] ?? 0)),
                    'CodVendedor' => trim((string)($row['CodVendedor'] ?? '')),
                ];
            }, $stmt->fetchAll(PDO::FETCH_ASSOC));
        };
        $folios = $loadFolios($softland, $sql, array_merge($codigosCoord, [$mes, $anio]));

        return [
            'ok' => true,
            'periodo_solicitado' => $periodoSolicitado,
            'folios' => $folios,
        ];
    }

    public function compartidos(array $payload, array $query): array
    {
        $codes = $this->normalizeVendorCodes($this->vendorCodes($payload));
        if (!$codes) {
            return [];
        }

        $periodo = $this->monthYear($query);
        $mes = $periodo['mes'];
        $anio = $periodo['anio'];
        $placeholders = implode(',', array_fill(0, count($codes), '?'));
        $rows = $this->db->fetchAll(
            "SELECT fc.id, fc.folio, fc.fecha, fc.mes, fc.anio,
                    COALESCE(
                      NULLIF(TRIM(fc.cliente), ''),
                      CAST(fc.folio AS CHAR)
                    ) AS cliente,
                    fc.monto_neto, fc.monto_asignado, fc.porcentaje,
                    fc.cod_vendedor_principal, fc.cod_vendedor_compartido, fc.nombre_vendedor_compartido,
                    fc.monto_asignado AS monto, COALESCE(u.nombre, fc.cod_vendedor_principal) AS coordinador
             FROM factura_compartida fc
             LEFT JOIN usuario_vendedor uv ON uv.cod_vendedor = fc.cod_vendedor_principal
             LEFT JOIN usuario u ON u.id = uv.usuario_id
                         WHERE TRIM(fc.cod_vendedor_compartido) IN ($placeholders)
               AND fc.mes = ?
               AND fc.anio = ?
               AND fc.rol = 'compartido'
             ORDER BY fc.fecha DESC",
            array_merge($codes, [$mes, $anio])
        );

        $hydratedById = [];
        foreach ($this->fetchSharedAssignments($codes, $mes, $anio) as $assignment) {
            $hydratedById[(int)($assignment['id'] ?? 0)] = $assignment;
        }

        return array_map(static function (array $row) use ($hydratedById): array {
            $hydrated = $hydratedById[(int)($row['id'] ?? 0)] ?? [];
            $montoNeto = (float)($hydrated['monto_neto'] ?? $row['monto_neto'] ?? 0);
            $montoAsignado = (float)($hydrated['monto_asignado'] ?? $row['monto_asignado'] ?? 0);
            return [
                'id' => (int)($row['id'] ?? 0),
                'folio' => (string)($row['folio'] ?? ''),
                'fecha' => (string)($row['fecha'] ?? ''),
                'cliente' => trim((string)($row['cliente'] ?? '')),
                'monto_neto' => $montoNeto,
                'monto_asignado' => $montoAsignado,
                'porcentaje' => (float)($row['porcentaje'] ?? 0),
                'cod_vendedor_principal' => trim((string)($row['cod_vendedor_principal'] ?? '')),
                'cod_vendedor_compartido' => trim((string)($row['cod_vendedor_compartido'] ?? '')),
                'nombre_vendedor_compartido' => trim((string)($row['nombre_vendedor_compartido'] ?? '')),
                'monto' => $montoAsignado,
                'coordinador' => trim((string)($row['coordinador'] ?? '')),
                'tipo' => strtoupper(trim((string)($hydrated['tipoDocumento'] ?? ''))),
            ];
        }, $rows);
    }

    public function asignados(array $payload, array $query): array
    {
        $coordinatorCodes = $this->normalizeVendorCodes($this->coordinatorCodes($payload));
        $vendorCodes = $this->normalizeVendorCodes($this->vendorCodes($payload));

        $conditions = [];
        $params = [];

        if ($coordinatorCodes) {
            $conditions[] = 'TRIM(fc.cod_vendedor_principal) IN (' . implode(',', array_fill(0, count($coordinatorCodes), '?')) . ')';
            $params = array_merge($params, $coordinatorCodes);
        }

        if ($vendorCodes) {
            $conditions[] = 'TRIM(fc.cod_vendedor_compartido) IN (' . implode(',', array_fill(0, count($vendorCodes), '?')) . ')';
            $params = array_merge($params, $vendorCodes);
        }

        if (!$conditions) {
            return ['ok' => true, 'asignados' => [], 'periodo_solicitado' => null, 'periodo_utilizado' => null];
        }

        $periodoSolicitado = $this->monthYear($query);
        $sql = "
            SELECT fc.id, fc.folio, fc.fecha,
                   COALESCE(
                     NULLIF(TRIM(fc.cliente), ''),
                     CAST(fc.folio AS CHAR)
                   ) AS cliente,
                   fc.monto_neto, fc.monto_asignado, fc.porcentaje,
                   fc.cod_vendedor_principal, fc.cod_vendedor_compartido, fc.nombre_vendedor_compartido,
                   fc.monto_asignado AS monto,
                   COALESCE(
                     u_comp.nombre,
                     fc.nombre_vendedor_compartido,
                     fc.cod_vendedor_compartido,
                     COALESCE(u_principal.nombre, fc.cod_vendedor_principal)
                   ) AS vendedor
            FROM factura_compartida fc
            LEFT JOIN usuario_vendedor uv_comp ON TRIM(uv_comp.cod_vendedor) = TRIM(fc.cod_vendedor_compartido)
            LEFT JOIN usuario u_comp ON u_comp.id = uv_comp.usuario_id
            LEFT JOIN usuario_vendedor uv_principal ON TRIM(uv_principal.cod_vendedor) = TRIM(fc.cod_vendedor_principal)
            LEFT JOIN usuario u_principal ON u_principal.id = uv_principal.usuario_id
            WHERE (" . implode(' OR ', $conditions) . ")
              AND fc.rol = 'compartido'
              AND fc.mes = ?
              AND fc.anio = ?
        ";
        $sql .= ' ORDER BY fc.fecha DESC';

        $params[] = $periodoSolicitado['mes'];
        $params[] = $periodoSolicitado['anio'];
        $rows = $this->db->fetchAll($sql, $params);

        $allCodes = array_values(array_unique(array_merge($coordinatorCodes, $vendorCodes)));
        $hydratedById = [];
        foreach ($this->fetchSharedAssignments(
            $allCodes,
            $periodoSolicitado['mes'],
            $periodoSolicitado['anio']
        ) as $assignment) {
            $hydratedById[(int)($assignment['id'] ?? 0)] = $assignment;
        }
        foreach ($rows as &$row) {
            $hydrated = $hydratedById[(int)($row['id'] ?? 0)] ?? null;
            if ($hydrated === null) {
                continue;
            }
            $row['monto_neto'] = (float)($hydrated['monto_neto'] ?? $row['monto_neto'] ?? 0);
            $row['monto_asignado'] = (float)($hydrated['monto_asignado'] ?? $row['monto_asignado'] ?? 0);
            $row['monto'] = $row['monto_asignado'];
            $row['tipo'] = strtoupper(trim((string)($hydrated['tipoDocumento'] ?? '')));
        }
        unset($row);

        return [
            'ok' => true,
            'periodo_solicitado' => $periodoSolicitado,
            'asignados' => $rows,
        ];
    }

    public function categoriasVendedor(array $payload, array $query): array
    {
        $userId = $this->currentUserIdFromPayload($payload);
        $codes = array_values(array_unique(array_filter(array_map(
            static fn(mixed $code): string => trim((string)$code),
            $this->getVendorCodes($userId)
        ))));
        if (!$codes) {
            return ['vendedores' => [], 'todasLasCategorias' => []];
        }

        $periodo = $this->monthYear($query);
        $mes = $periodo['mes'];
        $anio = $periodo['anio'];
        $catRows = $this->db->fetchAll('SELECT Cta, Categoria FROM categoriasproducto');
        $catMap = [];
        foreach ($catRows as $row) {
            $category = trim((string)($row['Categoria'] ?? ''));
            if ($category !== '') {
                $catMap[$category] = true;
            }
        }

        $assignments = $this->fetchSharedAssignments($codes, $mes, $anio);
        $productCategories = $this->sharedProductCategories($assignments, $mes, $anio);
        $codeTypeMap = $this->vendorCodeTypeMapFromUserId($userId);
        $resultado = [];
        foreach ($codes as $cod) {
            $categorias = $this->sharedCategoryDistribution(
                [$cod],
                $mes,
                $anio,
                $assignments,
                $productCategories,
                $codeTypeMap
            );
            $resultado[] = ['codVendedor' => $cod, 'categorias' => $categorias];
            foreach ($categorias as $category) {
                $name = trim((string)($category['categoria'] ?? ''));
                if ($name !== '') {
                    $catMap[$name] = true;
                }
            }
        }

        return [
            'vendedores' => $resultado,
            'todasLasCategorias' => array_keys($catMap),
        ];
    }

    public function clientesResumen(array $payload, array $query): array
    {
        $codes = $this->vendorCodes($payload);
        if (!$codes) {
            return [];
        }

        $periodo = $this->monthYear($query);
        $mes = $periodo['mes'];
        $anio = $periodo['anio'];

        $softland = $this->db->softland();
        $resultado = [];
        foreach ($codes as $cod) {
            $stmt = $softland->prepare("
                SELECT
                  ? AS CodVendedor,
                  (SELECT COUNT(DISTINCT CodAux)
                   FROM {$this->fuenteVentaComercial('[PRODIN].[softland].[iw_gsaen]',false)} ventas_hist
                   WHERE CodVendedor = ?
                     AND Tipo IN ('F','N','D')
                     AND Estado <> 'A') AS TotalClientesHist,
                  (SELECT COUNT(DISTINCT CodAux)
                   FROM {$this->fuenteVentaComercial('[PRODIN].[softland].[iw_gsaen]',false)} ventas_periodo
                   WHERE CodVendedor = ?
                     AND Tipo IN ('F','N','D')
                     AND Estado <> 'A'
                     AND Fecha >= ?
                     AND Fecha < DATEADD(MONTH, 1, ?)) AS TotalClientesPeriodo
            ");
            $stmt->execute([$cod, $cod, $cod, $this->monthStart($anio, $mes), $this->monthStart($anio, $mes)]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                $resultado[] = [
                    'codVendedor' => (string)$row['CodVendedor'],
                    'totalClientesHist' => (int)($row['TotalClientesHist'] ?? 0),
                    'totalClientesPeriodo' => (int)($row['TotalClientesPeriodo'] ?? 0),
                ];
            }
        }

        return $resultado;
    }
}


