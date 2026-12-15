<?php
declare(strict_types=1);

require_once __DIR__ . '/JefaturaComercialScopeService.php';
require_once __DIR__ . '/JefaturaClientesClasificados.php';

final class JefaturaComercialService
{
    private const DASHBOARD = 'jefatura_comercial';
    private const VENTAS = 'jefatura_comercial_ventas_vendedor';
    private const HISTORIAL = 'jefatura_comercial_historial';
    private const NOTAS_VENTA = 'jefatura_comercial_notas_venta';
    private JefaturaClientesClasificados $clasificados;

    public function __construct(
        private JefaturaComercialScopeService $scope,
        private AnalyticsService $analytics,
        private VentasService $ventas,
        private GerenciaService $gerencia,
        private CobranzaService $cobranza,
        private NotasVentaService $notasVenta
    ) {
        $this->clasificados = new JefaturaClientesClasificados();
    }

    public function route(array $actor,string $method,string $path,array $query): array
    {
        if ($method !== 'GET') throw new RuntimeException('Ruta de Jefatura Comercial no encontrada.',404);
        $id = (int)($actor['sub'] ?? $actor['id'] ?? 0);
        if ($id <= 0) throw new RuntimeException('Sesión requerida.',401);
        $esAdmin = in_array($actor['is_admin'] ?? null, [1, '1', true], true);
        $perfil = array_filter($actor['perfiles'] ?? [],static fn(array $p): bool => $p['codigo']==='jefe_comercial' && ($p['activo'] ?? true));
        $menus = array_column(array_filter($actor['menus'] ?? [],static fn(array $m): bool => $m['activo'] ?? true),'codigo');
        $idDetalle = null;
        $permiso = match (true) {
            $path === '/contexto' => null,
            in_array($path, ['/dashboard', '/dashboard/analitica', '/clientes-clasificados'], true),
            preg_match('#^/clientes-clasificados/([a-f0-9]{64})/documentos(?:/([FND])/([1-9][0-9]*)/productos)?$#D',$path,$classified) === 1 => self::DASHBOARD,
            $path === '/ventas-vendedor' => self::VENTAS,
            in_array($path, ['/vendedores-principales', '/ventas-vendedor/guias-pendientes', '/ventas-vendedor/muestras-detalle',
                '/ventas-vendedor/clientes-nuevos', '/ventas-vendedor/cotizaciones', '/ventas-vendedor/historico-mensual'], true) => self::VENTAS,
            preg_match('#^/ventas-vendedor/(\d+)$#',$path,$match) === 1 => self::VENTAS,
            in_array($path,['/clientes','/cliente-info','/historial-cliente'],true) => self::HISTORIAL,
            preg_match('#^/notas-venta(/contexto|/filtros|/resumen|/clientes|/detalle/[0-9]+)?$#D', $path, $notaRuta) === 1 => self::NOTAS_VENTA,
            default => throw new RuntimeException('Ruta de Jefatura Comercial no encontrada.',404),
        };
        if (!$esAdmin && (!$perfil || ($permiso === null ? !array_intersect([self::DASHBOARD,self::VENTAS,self::HISTORIAL,self::NOTAS_VENTA],$menus) : !in_array($permiso,$menus,true)))) {
            throw new RuntimeException('Sin acceso a Jefatura Comercial.',403);
        }
        $this->verificarConexionCliente();
        if ($permiso === self::NOTAS_VENTA) {
            return $this->notasVentaSupervisadas($id, $notaRuta[1] ?? '/', $query);
        }
        $periodo = array_key_exists('desde',$query) || array_key_exists('hasta',$query)
            ? $this->periodo($query,$permiso === self::DASHBOARD || $path === '/contexto') : null;
        $team = array_column($this->scope->supervisedUsers($id),null,'id');
        if ($path === '/contexto') {
            $vendors = array_map(fn(array $user): array => ['codigos' => $this->relaciones($user)] + $user, array_values($team));
            return ['ok' => true, 'vendedores' => $vendors, 'periodo' => $this->periodo([],true)];
        }
        if ($path === '/vendedores-principales') {
            return ['ok' => true, 'vendedores' => $this->vendedoresPrincipales($team)];
        }
        if ($permiso === self::HISTORIAL) {
            if ($path === '/historial-cliente') $query = ($periodo ?? $this->periodo($query))+$query;
            $codes = array_column(array_merge([], ...array_map($this->relaciones(...),array_values($team))), 'cod_vendedor');
            return $this->ventas->historialCarteraSupervisada($path,$query,array_values(array_unique($codes)));
        }
        $requestedVendor = $query['vendedorId'] ?? $query['vendedor_usuario_id'] ?? null;
        if ($permiso === self::DASHBOARD) {
            foreach (['vendedorId', 'vendedor_usuario_id'] as $key) {
                if (!isset($query[$key])) continue;
                $vendorId = filter_var($query[$key], FILTER_VALIDATE_INT);
                if (!$vendorId || !isset($team[$vendorId])) {
                    throw new RuntimeException('Vendedor fuera del equipo supervisado.',403);
                }
            }
        }
        if ($permiso === self::VENTAS && isset($query['vendedorId'], $query['vendedor_usuario_id'])
            && filter_var($query['vendedorId'], FILTER_VALIDATE_INT) !== filter_var($query['vendedor_usuario_id'], FILTER_VALIDATE_INT)) {
            throw new RuntimeException('Vendedor fuera del equipo supervisado.',403);
        }
        if ($permiso === self::VENTAS && !isset($match[1])
            && ($path !== '/ventas-vendedor' || $requestedVendor !== null)) {
            $vendorId = filter_var($requestedVendor, FILTER_VALIDATE_INT);
            if (!$vendorId || !isset($team[$vendorId])) {
                throw new RuntimeException('Vendedor fuera del equipo supervisado.',403);
            }
            $relations = $this->relaciones($team[$vendorId]);
            $section = substr($path, strlen('/ventas-vendedor/'));
            if ($section === 'historico-mensual') {
                return $this->analytics->conRelacionesComerciales($vendorId, $relations,
                    fn(): array => $this->historicoMensual($vendorId));
            }
            return $this->gerencia->conRelacionesComerciales($vendorId, $relations,
                fn(): array => $this->analytics->conRelacionesComerciales($vendorId, $relations,
                    fn(): array => $this->gerencia->detalleComercialVendedor($vendorId, $section, $query)));
        }
        if (isset($match[1])) {
            $idDetalle = (int)$match[1];
            if (!isset($team[$idDetalle]) || ($requestedVendor !== null && filter_var($requestedVendor, FILTER_VALIDATE_INT) !== $idDetalle)) {
                throw new RuntimeException('Vendedor fuera del equipo supervisado.',403);
            }
            $team = [$idDetalle=>$team[$idDetalle]];
        }
        $periodo ??= $this->periodo($query,$permiso === self::DASHBOARD);
        $equipo = array_map($this->relaciones(...), $team);
        if ($path === '/dashboard/analitica') {
            return ['ok'=>true,'periodo'=>$periodo] + $this->analitica($id, $team, $equipo, $periodo);
        }
        if ($path === '/clientes-clasificados' || !empty($classified)) {
            return $this->detalleClasificado($id, $equipo, $periodo, $query, $classified ?? []);
        }
        $dashboard = $permiso === self::DASHBOARD;
        $report = $this->informe($team,$periodo,$idDetalle,$dashboard || ($query['mensual']??'')==='1',$dashboard);
        if ($dashboard) {
            $this->verificarConexionCliente();
            $report['empresa'] = $this->empresaSoftland($id,$team,$periodo,$report['total']['venta']);
            $this->verificarConexionCliente();
            $report['detalleCumplimiento'] = ['cumplen'=>[],'noCumplen'=>[]];
            foreach ($report['vendedores'] as $vendor) {
                if ($vendor['cumplimiento'] === null) continue;
                $principal = array_filter($vendor['codigos'],static fn(array $r): bool => strtoupper(trim($r['tipo']))==='P');
                $row = array_intersect_key($vendor,array_flip(['nombre','venta','meta','cumplimiento']));
                $row['codigoPrincipal'] = (reset($principal) ?: ($vendor['codigos'][0] ?? []))['cod_vendedor'] ?? null;
                $row['faltaMeta'] = max(0,$vendor['meta']-$vendor['venta']);
                $report['detalleCumplimiento'][$vendor['cumplimiento']>=100 ? 'cumplen' : 'noCumplen'][] = $row;
            }
        }
        return ['ok'=>true,'periodo'=>$periodo]+$report;
    }

    private function verificarConexionCliente(): void
    {
        // El entorno HTTP puede informar la desconexión recién al emitir la respuesta.
        if (connection_aborted()) throw new RuntimeException('El cliente cerró la solicitud.', 499);
    }

    private function vendedoresPrincipales(array $team): array
    {
        $vendors = [];
        foreach ($team as $user) {
            $relations = $this->relaciones($user);
            if (!$relations) continue;
            $principal = array_filter($relations, static fn(array $code): bool => strtoupper(trim($code['tipo'])) === 'P');
            $vendors[] = ['usuarioId' => (int)$user['id'], 'nombre' => $user['nombre'],
                'codigoPrincipal' => (reset($principal) ?: $relations[0])['cod_vendedor']];
        }
        return $vendors;
    }

    private function notasVentaSupervisadas(int $supervisor, string $path, array $query): array
    {
        $team = array_column($this->scope->supervisedUsers($supervisor), null, 'id');
        if ($path === '/contexto') {
            return ['ok' => true, 'vendedores' => $this->vendedoresPrincipales($team)];
        }
        $vendor = $query['vendedorId'] ?? null;
        if ($vendor !== 'todos') {
            $vendorId = is_int($vendor) || is_string($vendor)
                ? filter_var($vendor, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false;
            if ($vendorId === false) {
                throw new RuntimeException('Seleccione un vendedor válido.', 422);
            }
            if (!isset($team[$vendorId])) {
                throw new RuntimeException('Vendedor fuera del equipo supervisado.', 403);
            }
            $team = [$team[$vendorId]];
        }
        unset($query['vendedor']);
        $relations = array_merge([], ...array_map($this->relaciones(...), array_values($team)));
        $codes = array_values(array_unique(array_column($relations, 'cod_vendedor')));
        return $this->notasVenta->consultarConCodigos($path, $query, $codes);
    }

    private function relaciones(array $user): array
    {
        return array_values(array_filter($user['codigos'],static fn(array $row): bool => in_array(strtoupper(trim($row['tipo'])),['P','C'],true)));
    }

    private function historicoMensual(int $vendorId): array
    {
        $hoy = new DateTimeImmutable('today', new DateTimeZone('America/Santiago'));
        $actual = (int)$hoy->format('Y');
        $anterior = $actual - 1;
        $anios = range($actual - 2, $actual);
        $ventas = $totales = [];
        foreach ($anios as $anio) {
            $corte = $anio === $actual ? $hoy : $hoy->setDate($anio, 12, 31);
            $ventas[$anio] = $this->analytics->ventasMensualesAtribuidas($vendorId, $anio, $corte);
            $totales[$anio] = array_sum($ventas[$anio]);
        }
        $numeroMes = (int)$hoy->format('n');
        $mesHomologo = $hoy->setDate($anterior, $numeroMes, 1);
        $diaHomologo = min((int)$hoy->format('j'), (int)$mesHomologo->format('t'));
        $corteHomologo = $mesHomologo->setDate($anterior, $numeroMes, $diaHomologo);
        $comparable = array_sum(array_slice($ventas[$anterior], 0, $numeroMes - 1));
        $comparable += $diaHomologo === (int)$mesHomologo->format('t')
            ? $ventas[$anterior][$numeroMes]
            : $this->analytics->ventaMensualAtribuidaHasta($vendorId, $corteHomologo);
        $variacion = static fn(float $venta, float $base): ?float => $base == 0.0 ? null : ($venta - $base) / $base * 100;
        $meses = [];
        foreach (['Ene','Feb','Mar','Abr','May','Jun','Jul','Ago','Sep','Oct','Nov','Dic'] as $indice=>$nombre) {
            $mes = $indice + 1;
            $fila = ['mes'=>$mes, 'nombre'=>$nombre];
            foreach ($anios as $anio) $fila[$anio] = $ventas[$anio][$mes];
            $meses[] = $fila;
        }
        $variaciones = [
            $actual.'_vs_'.$anterior => $variacion($totales[$actual], $comparable),
            $anterior.'_vs_'.($actual - 2) => $variacion($totales[$anterior], $totales[$actual - 2]),
        ];
        return ['ok'=>true, 'vendedorId'=>$vendorId, 'corte'=>$hoy->format('Y-m-d'),
            'corteHomologo'=>$corteHomologo->format('Y-m-d')] + compact('anios', 'meses', 'totales', 'variaciones');
    }

    private function periodo(array $query, bool $mesActual = false): array
    {
        $hoy = new DateTimeImmutable('today',new DateTimeZone('America/Santiago'));
        $desde = $query['desde'] ?? $hoy->format($mesActual ? 'Y-m-01' : 'Y-01-01');
        $hasta = $query['hasta'] ?? $hoy->format('Y-m-d');
        foreach ([$desde,$hasta] as $value) {
            $date = is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/D',$value) ? DateTimeImmutable::createFromFormat('!Y-m-d',$value) : false;
            if (!$date || $date->format('Y-m-d') !== $value || $value >= '9999-12-31' || $value < '0001-01-01') {
                throw new RuntimeException('Fecha inválida. Use AAAA-MM-DD.',422);
            }
        }
        if ($desde > $hasta) throw new RuntimeException('Desde debe ser anterior o igual a Hasta.',422);
        $limite = (new DateTimeImmutable($desde))->modify('first day of this month')->modify('+12 months');
        if (new DateTimeImmutable($hasta) >= $limite) throw new RuntimeException('El período seleccionado no puede superar un año.',422);
        return compact('desde','hasta');
    }

    private function mesesDelPeriodo(array $periodo): iterable
    {
        $desde = new DateTimeImmutable($periodo['desde']);
        $fin = (new DateTimeImmutable($periodo['hasta']))->modify('+1 day');
        for ($inicio = $desde->modify('first day of this month'); $inicio < $fin; $inicio = $siguiente) {
            $siguiente = $inicio->modify('+1 month');
            yield [
                'key' => $inicio->format('Y-m'), 'mes' => (int)$inicio->format('n'), 'anio' => (int)$inicio->format('Y'),
                'rango' => [max($inicio,$desde)->format('Y-m-d'),min($siguiente,$fin)->format('Y-m-d')],
                'parcial' => $inicio < $desde || $siguiente > $fin,
            ];
        }
    }

    private function empresaSoftland(int $supervisor, array $team, array $periodo, float $ventaEquipoAtribuida): array
    {
        $rango = [$periodo['desde'], (new DateTimeImmutable($periodo['hasta']))->modify('+1 day')->format('Y-m-d')];
        $empresa = $this->analytics->ventasGlobalesSoftlandPorCodigo($rango);
        $users = $teamCodes = [];
        foreach ($this->scope->identidadesComerciales() as $identity) {
            $key = $this->analytics->sharedCodeKey($identity['codigo']);
            if (isset($team[$identity['usuarioId']])) $teamCodes[$key] = true;
            $other = $identity['supervisorId'] !== null && (int)$identity['supervisorId'] !== $supervisor;
            if (isset($users[$key]) && (!$other || $users[$key]['estadoAsignacion'] === 'ASIGNADO_OTRO_JEFE')) continue;
            $users[$key] = ['usuarioId'=>(int)$identity['usuarioId'],'nombreVendedor'=>$identity['nombre'],
                'usuarioGicotex'=>true,'estadoAsignacion'=>$other?'ASIGNADO_OTRO_JEFE':'NO_ASIGNADO'];
        }

        $outside = [];
        foreach (array_diff_key($empresa['porCodigo'], $teamCodes) as $key=>$row) {
            if ($row['venta'] == 0) continue;
            $outside[] = ['codigo'=>(string)$row['codigoVendedor'],'venta'=>$row['venta']]
                + ($users[$key] ?? ['usuarioId'=>null,'nombreVendedor'=>trim((string)($row['nombreVendedor'] ?? '')),
                    'usuarioGicotex'=>false,'estadoAsignacion'=>'SIN_USUARIO_GICOTEX']);
        }
        usort($outside, static fn(array $a, array $b): int => ($b['venta'] <=> $a['venta']) ?: strcmp($a['codigo'], $b['codigo']));
        $venta = $empresa['total'];
        $ventaFisicaEquipo = round(array_sum(array_column(array_intersect_key($empresa['porCodigo'], $teamCodes), 'venta')), 6);
        $ventaFisicaFuera = round((float)array_sum(array_column($outside, 'venta')), 6);
        // Se conserva la precisión física para conciliar antes de formatear los KPI en pesos enteros.
        // El KPI atribuido usa el período comercial del vendedor.
        $conciliacion = [];
        foreach ($this->mesesDelPeriodo($periodo) as ['key'=>$month]) {
            $physical = $empresa['porMes'][$month] ?? ['total'=>0.0, 'porCodigo'=>[]];
            $equipo = round(array_sum(array_intersect_key($physical['porCodigo'], $teamCodes)), 6);
            $fuera = round(array_sum(array_diff_key($physical['porCodigo'], $teamCodes)), 6);
            $total = round($physical['total'], 6);
            if (abs(round($total - $equipo - $fuera, 6)) > 0.01) {
                throw new RuntimeException("Error de conciliación física Softland en $month.", 500);
            }
            $conciliacion[$month] = ['ventaEmpresa'=>$total, 'ventaFisicaEquipo'=>$equipo, 'ventaFisicaFueraEquipo'=>$fuera];
        }
        // Las NC pueden dejar un grupo con saldo físico negativo. Se conserva el neto y se acota el indicador porcentual.
        $cobertura = $venta <= 0 ? null : round(100 * min(1.0, max(0.0, $ventaFisicaEquipo / $venta)), 2);
        return ['ventaEmpresa'=>$venta,'ventaEquipoAtribuida'=>$ventaEquipoAtribuida,'ventaFisicaEquipo'=>$ventaFisicaEquipo,
            'coberturaFisicaEquipo'=>$cobertura,
            'codigosGlobales'=>count($empresa['porCodigo']),'codigosEquipo'=>count($teamCodes),
            'codigosFueraEquipo'=>$outside,'ventaFisicaFueraEquipo'=>$ventaFisicaFuera,
            'conciliacionFisicaMensual'=>$conciliacion];
    }

    private function informe(array $team,array $periodo,?int $individual,bool $monthly,bool $dashboard = false): array
    {
        $meses = $filas = [];
        $detail = ['categoria'=>[],'cliente'=>[],'producto'=>[]];
        $equipo = array_map($this->relaciones(...),$team);
        $campos = ['venta','ventaBaseAtribuida','ventaCompartidaRecibida','ventaCompartidaEntregada'];
        $cero = array_fill_keys($campos,0.0);
        foreach ($team as $id=>$user) $filas[$id] = ['codigos' => $equipo[$id]]+$user+['meta'=>null,'meses'=>[]]+$cero;
        foreach ($this->mesesDelPeriodo($periodo) as ['key'=>$key,'mes'=>$mes,'anio'=>$anio,'rango'=>$rango,'parcial'=>$parcial]) {
            $this->verificarConexionCliente();
            $ventas = $this->analytics->ventasAtribuidasPorEquipo($equipo,$mes,$anio,$rango,$dashboard);
            $this->verificarConexionCliente();
            $metas = $this->analytics->metasMensualesEfectivas(array_keys($team), $anio, $mes);
            $metaEquipo = null; $ventaEquipo = 0.0;
            foreach ($team as $id=>$user) {
                $meta = $metas[$id] ?? null;
                $valores = $cero;
                foreach ($campos as $campo) {
                    $valores[$campo] = array_sum(array_column($ventas[$id]??[],$campo));
                    if ($dashboard && $campo === 'venta') $valores[$campo] = round($valores[$campo]);
                    $filas[$id][$campo] += $valores[$campo];
                }
                if ($meta !== null) {
                    $filas[$id]['meta'] = ($filas[$id]['meta']??0)+$meta;
                    $metaEquipo = ($metaEquipo??0)+$meta;
                }
                $ventaEquipo += $valores['venta'];
                if ($monthly || $individual !== null) $filas[$id]['meses'][$key] = $valores+['meta'=>$meta,'cumplimiento'=>$this->cumplimiento($valores['venta'],$meta)];
            }
            if ($monthly || $individual !== null) $meses[$key] = ['mes'=>$key,'parcial'=>$parcial,
                'venta'=>$ventaEquipo,'meta'=>$metaEquipo,'cumplimiento'=>$this->cumplimiento($ventaEquipo,$metaEquipo)];
        }
        if ($individual !== null) {
            $desde = new DateTimeImmutable($periodo['desde']);
            $range = [$periodo['desde'],(new DateTimeImmutable($periodo['hasta']))->modify('+1 day')->format('Y-m-d')];
            foreach ($this->analytics->detalleAtribuidoPorVendedor($equipo[$individual],(int)$desde->format('n'),(int)$desde->format('Y'),$range) as $type=>$rows) {
                $detail[$type] = array_column($rows,'total','categoria');
            }
        }
        $total = ['meta'=>null,'venta'=>0.0,'vendedores'=>count($filas),'conMeta'=>0,'sinMeta'=>0,'cumplen'=>0,'noCumplen'=>0];
        foreach ($filas as &$fila) {
            $fila['cumplimiento'] = $this->cumplimiento($fila['venta'],$fila['meta']);
            $total['venta'] += $fila['venta'];
            if ($fila['meta'] !== null) $total['meta'] = ($total['meta']??0)+$fila['meta'];
            if ($fila['cumplimiento'] === null) $total['sinMeta']++;
            else { $total['conMeta']++; $total[$fila['cumplimiento']>=100?'cumplen':'noCumplen']++; }
        }
        unset($fila);
        $total['cumplimiento']=$this->cumplimiento($total['venta'],$total['meta']);
        usort($filas,static fn(array $a,array $b): int => (($b['cumplimiento']??-INF)<=>($a['cumplimiento']??-INF)) ?: ($b['venta']<=>$a['venta']) ?: strcmp($a['nombre'],$b['nombre']));
        foreach ($detail as $type=>&$values) { arsort($values,SORT_NUMERIC); if($type!=='categoria')$values=array_slice($values,0,10,true); }
        unset($values);
        return ['vendedores'=>$filas,'meses'=>array_values($meses),'total'=>$total,'detalle'=>$detail];
    }

    private function analitica(int $actor, array $team, array $equipo, array $periodo): array
    {
        $rankings = ['cliente'=>[],'producto'=>[]];
        foreach ($this->mesesDelPeriodo($periodo) as ['mes'=>$mes,'anio'=>$anio,'rango'=>$rango]) {
            $this->verificarConexionCliente();
            foreach ($this->analytics->rankingsAtribuidosPorEquipo($equipo, $mes, $anio, $rango) as $type=>$items) {
                foreach ($items as $name=>$amount) $rankings[$type][$name] = ($rankings[$type][$name] ?? 0.0) + $amount;
            }
        }
        $this->verificarConexionCliente();
        $eventos = $this->cobranza->eventosClasificadosParaEquipo($periodo, $equipo);
        $this->verificarConexionCliente();
        $data = $this->clasificados->construir($eventos,$team,$this->mesesDelPeriodo($periodo));
        $this->verificarConexionCliente();
        $snapshot = $this->clasificados->guardar($data['detalle'], $this->scopeClasificacion($actor,$equipo,$periodo));
        unset($data['detalle']);
        return ['rankings'=>$this->rankingsEquipo($rankings, array_sum($rankings['cliente'])),
            'clientes'=>$data['clientes'], 'clasificacion'=>['snapshot'=>$snapshot] + $data];
    }

    private function scopeClasificacion(int $actor, array $equipo, array $periodo): string
    {
        return hash('sha256', serialize([$actor,$equipo,$periodo]));
    }

    private function detalleClasificado(int $actor, array $equipo, array $periodo, array $query, array $path): array
    {
        $vendor = filter_var($query['vendedorId'] ?? null, FILTER_VALIDATE_INT);
        if (!$vendor || empty($equipo[$vendor])) throw new RuntimeException('Vendedor fuera del equipo supervisado.',403);
        $kind = $query['clasificacion'] ?? '';
        if (!in_array($kind, JefaturaClientesClasificados::CLASES, true)) throw new RuntimeException('Clasificación inválida.',400);
        $token = is_string($query['snapshot'] ?? null) ? $query['snapshot'] : '';
        $snapshot = $this->clasificados->cargar($token, $this->scopeClasificacion($actor,$equipo,$periodo));
        $clients = $snapshot[$kind][$vendor] ?? [];
        if (!$path) {
            $list = [];
            foreach ($clients as $client) {
                $documents = $client['documentos'];
                unset($client['documentos']);
                $list[] = $client + ['ventaAtribuida'=>array_sum(array_column($documents,'ventaAtribuida')), 'documentos'=>count($documents)];
            }
            usort($list, static fn(array $a,array $b): int => ($b['ventaAtribuida'] <=> $a['ventaAtribuida']) ?: strcasecmp($a['cliente'],$b['cliente']));
            return ['ok'=>true,'clientes'=>$list];
        }
        $client = $clients[$path[1]] ?? null;
        if (!$client) throw new RuntimeException('Cliente fuera de la clasificación del vendedor.',403);
        if (!isset($path[2])) {
            $docs = array_values($client['documentos']);
            usort($docs,static fn(array $a,array $b): int => strcmp($b['fecha'],$a['fecha']) ?: strcmp($b['folio'],$a['folio']));
            return ['ok'=>true,'documentos'=>$docs];
        }
        $doc = $client['documentos'][$path[2] . ':' . $path[3]] ?? null;
        if (!$doc) throw new RuntimeException('Documento fuera de la clasificación del cliente.',403);
        $this->verificarConexionCliente();
        $lines = $this->analytics->lineasDocumentoClasificado($doc);
        if (!$lines) throw new RuntimeException('El documento ya no está disponible para esta clasificación.',403);
        return ['ok'=>true,'documento'=>$doc,'productos'=>$lines];
    }

    private function rankingsEquipo(array $rankings, float $total): array
    {
        $categories = $rankings['producto'] ? $this->analytics->categoriasDeRankingComercial() : [];
        $result = [];
        foreach ($rankings as $type => $items) {
            $result[$type] = ['universo' => array_sum($items), 'top' => []];
            $items = array_filter($items, static fn(float $amount): bool => abs($amount) >= 0.000001);
            arsort($items, SORT_NUMERIC);
            foreach (array_slice($items, 0, 10, true) as $key => $amount) {
                $parts = explode(' · ', $key, $type === 'cliente' ? 2 : PHP_INT_MAX);
                $code = count($parts) > 1 ? array_shift($parts) : null;
                $account = $type === 'producto' && count($parts) > 1 ? array_pop($parts) : '';
                $name = trim(implode(' · ', $parts));
                $result[$type]['top'][] = ['codigo' => $code, 'nombre' => $name ?: $code, 'categoria' => $categories[$account] ?? null,
                    'venta' => $amount, 'participacion' => abs($total) >= 0.000001 ? $amount / $total * 100 : null];
            }
        }
        return $result;
    }

    private function cumplimiento(float $venta,?float $meta): ?float { return $meta>0 ? $venta/$meta*100 : null; }
}
