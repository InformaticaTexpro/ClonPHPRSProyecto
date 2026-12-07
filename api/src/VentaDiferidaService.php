<?php
declare(strict_types=1);

require_once __DIR__ . '/ConcursoCierreStore.php';
require_once __DIR__ . '/VentaDiferidaNotasCredito.php';

final class VentaDiferidaService
{
    public const MENU = 'rrhh_ventas_diferidas';
    private const ZONA = 'America/Santiago';

    public function __construct(
        private Database $db,
        private AnalyticsService $analytics,
        private ?Closure $clock = null
    ) {}

    public static function permite(array $actor): bool
    {
        if (in_array($actor['is_admin'] ?? null, [true, 1, '1'], true)) return true;
        foreach (array_merge($actor['menus'] ?? [], $actor['menus_directos'] ?? []) as $menu) {
            if (($menu['codigo'] ?? '') === self::MENU && in_array($menu['activo'] ?? true, [true, 1, '1'], true)) return true;
        }
        return false;
    }

    public static function autorizar(array $actor): int
    {
        $id = (int)($actor['sub'] ?? $actor['id'] ?? 0);
        if ($id < 1) throw new RuntimeException('Sesión requerida.', 401);
        if (!self::permite($actor)) throw new RuntimeException('Sin acceso a Ventas Diferidas.', 403);
        return $id;
    }

    public function route(array $actor, string $method, string $path, array $query, array $body): array
    {
        $id = self::autorizar($actor);
        if ($method === 'GET' && $path === '/ventas-diferidas') return $this->listar($query);
        if ($method === 'GET' && $path === '/ventas-diferidas/facturas') {
            return ['ok'=>true, 'facturas'=>$this->facturas($this->numero($query['folio'] ?? null))];
        }
        if ($method === 'POST' && $path === '/ventas-diferidas') return $this->registrar($id,$body);
        if ($method === 'PATCH' && preg_match('#^/ventas-diferidas/(\d+)/activar$#D',$path,$matches)) {
            return $this->activar($id,$this->numero($matches[1]),$body);
        }
        throw new RuntimeException('Ruta de Ventas Diferidas no encontrada.',404);
    }

    private function numero(mixed $value): int
    {
        $value = filter_var($value,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if ($value === false) throw new RuntimeException('Identificador inválido.',422);
        return $value;
    }

    private function ahora(): DateTimeImmutable
    {
        $zone = new DateTimeZone(self::ZONA);
        return ($this->clock ? ($this->clock)() : new DateTimeImmutable('now',$zone))->setTimezone($zone);
    }

    private function listar(array $query): array
    {
        $estado = $query['estado'] ?? 'PENDIENTE';
        if (!in_array($estado,['PENDIENTE','ACTIVADA','CANCELADA_NC'],true)) throw new RuntimeException('Estado inválido.',422);
        $page = max(1,min(100000,(int)($query['pagina'] ?? 1)));
        $offset = ($page-1)*50;
        $columns = 'd.id,d.tipo,d.nroint,d.folio,d.fecha_original,d.codaux,d.rut_cliente,d.cliente,d.vendedor_codigo,d.vendedor_nombre,
            d.monto,d.estado,d.motivo,d.creado_en,d.activado_en,d.periodo_reconocimiento,d.clasificaciones_json,d.creado_por,d.activado_por,
            u.nombre AS registrado_por_nombre,a.nombre AS activado_por_nombre,
            l.saldo,l.sin_desglose,l.decidido_en,l.decidido_por';
        $rows = $this->db->fetchAll("SELECT $columns FROM venta_reconocimiento_diferido d
            LEFT JOIN usuario u ON u.id=d.creado_por LEFT JOIN usuario a ON a.id=d.activado_por
            LEFT JOIN venta_diferida_liquidacion_nc l ON l.venta_id=d.id WHERE d.estado=?
            ORDER BY d.id DESC LIMIT 50 OFFSET $offset",[$estado]);
        foreach ($rows as &$row) {
            $row['clasificaciones'] = array_values(json_decode($row['clasificaciones_json'],true,512,JSON_THROW_ON_ERROR));
            unset($row['clasificaciones_json']);
        }
        return ['ok'=>true,'ventas'=>$rows,'pagina'=>$page,'mes_actual'=>$this->ahora()->format('Y-m'),
            'total'=>(int)$this->db->fetchOne('SELECT COUNT(*) AS total FROM venta_reconocimiento_diferido WHERE estado=?',[$estado])['total']];
    }

    private function softland(string $sql, array $params): array
    {
        $stmt = $this->db->softland()->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private function facturas(int $folio): array
    {
        return $this->softland("SELECT h.Tipo AS tipo,h.NroInt AS nroint,h.Folio AS folio,
            CONVERT(varchar(10), h.Fecha, 23) AS fecha_original,RTRIM(h.CodAux) AS codaux,
            RTRIM(COALESCE(c.RutAux,'')) AS rut_cliente,
            COALESCE(NULLIF(RTRIM(CONVERT(varchar(250),c.NomAux)),''),RTRIM(CONVERT(varchar(250),h.NomAux))) AS cliente,
            RTRIM(h.CodVendedor) AS vendedor_codigo,
            COALESCE(NULLIF(RTRIM(v.VenDes),''),RTRIM(h.CodVendedor)) AS vendedor_nombre,
            SUM(ABS(COALESCE(m.TotLinea,0))) AS monto
            FROM [PRODIN].[softland].[iw_gsaen] h
            JOIN [PRODIN].[softland].[iw_gmovi] m ON m.Tipo=h.Tipo AND m.NroInt=h.NroInt
            LEFT JOIN [PRODIN].[softland].[cwtauxi] c ON c.CodAux=h.CodAux
            LEFT JOIN [PRODIN].[softland].[cwtvend] v ON v.VenCod=h.CodVendedor
            WHERE h.Tipo='F' AND h.Folio=? AND h.Estado<>'A'
            GROUP BY h.Tipo,h.NroInt,h.Folio,h.Fecha,h.CodAux,c.RutAux,CONVERT(varchar(250),c.NomAux),
                CONVERT(varchar(250),h.NomAux),h.CodVendedor,v.VenDes ORDER BY h.NroInt",[$folio]);
    }

    private function registrar(int $actor, array $body): array
    {
        $folio = $this->numero($body['folio'] ?? null);
        $nroint = $this->numero($body['nroint'] ?? null);
        $motivo = is_string($body['motivo'] ?? null) ? trim($body['motivo']) : '';
        if ($motivo === '' || mb_strlen($motivo)>1000) throw new RuntimeException('Indique un motivo de hasta 1000 caracteres.',422);
        $factura = array_column($this->facturas($folio),null,'nroint')[$nroint] ?? null;
        if (!$factura) throw new RuntimeException('Factura vigente no encontrada.',404);
        $now = $this->ahora();
        if (trim((string)$factura['cliente']) === '' || trim((string)$factura['codaux']) === '' || (float)$factura['monto'] <= 0
            || trim((string)$factura['vendedor_codigo']) === '' || ltrim((string)$factura['vendedor_codigo'],'0') === '1'
            || $factura['fecha_original'] > $now->format('Y-m-d')) {
            throw new RuntimeException('La factura no tiene cliente, vendedor, fecha o monto comercial válido.',422);
        }
        $lineas = $this->softland("SELECT m.CodProd,m.TotLinea,m.CantFacturada,p.PrecioVta,p.CtaVentas,p.DesProd
            FROM [PRODIN].[softland].[iw_gmovi] m LEFT JOIN [PRODIN].[softland].[iw_tprod] p ON p.CodProd=m.CodProd
            WHERE m.Tipo='F' AND m.NroInt=? ORDER BY m.CodProd",[$nroint]);
        $desde = substr($factura['fecha_original'],0,7).'-01';
        $hasta = (new DateTimeImmutable($desde))->modify('+1 month')->format('Y-m-d');
        $compartidas = $this->db->fetchAll("SELECT id,folio,fecha,cliente,monto_neto,monto_asignado,porcentaje,
            TRIM(cod_vendedor_principal) AS codVendedorOrigen,TRIM(cod_vendedor_compartido) AS codVendedorDestino
            FROM factura_compartida WHERE folio=? AND TRIM(cod_vendedor_principal)=? AND fecha>=? AND fecha<? AND rol='compartido'",
            [$folio,$factura['vendedor_codigo'],$desde,$hasta]);
        if ($compartidas && count($this->facturas($folio)) > 1) {
            throw new RuntimeException('El folio compartido corresponde a más de un documento. Revise las asignaciones.',409);
        }
        $clasificaciones = $this->analytics->clasificarFacturaDiferida($factura,array_column($compartidas,'codVendedorDestino'));
        try {
            $this->conMesAbierto($factura['fecha_original'],fn() => $this->db->execute("INSERT INTO venta_reconocimiento_diferido
                (tipo,nroint,folio,fecha_original,codaux,rut_cliente,cliente,vendedor_codigo,vendedor_nombre,monto,lineas_json,
                compartidas_json,clasificaciones_json,estado,motivo,creado_por,creado_en)
                VALUES ('F',?,?,?,?,?,?,?,?,?,?,?,?,'PENDIENTE',?,?,?)",[
                $nroint,$folio,$factura['fecha_original'],$factura['codaux'],$factura['rut_cliente'],$factura['cliente'],
                $factura['vendedor_codigo'],$factura['vendedor_nombre'],$factura['monto'],json_encode($lineas,JSON_THROW_ON_ERROR),
                json_encode($compartidas,JSON_THROW_ON_ERROR),json_encode($clasificaciones,JSON_THROW_ON_ERROR),$motivo,$actor,$now->format('Y-m-d H:i:s')
            ]));
        } catch (PDOException $e) {
            if ($this->porDocumento($nroint)) throw new RuntimeException('La factura ya se registró como diferida.',409);
            throw $e;
        }
        return ['ok'=>true,'venta'=>$this->porDocumento($nroint)];
    }

    private function porDocumento(int $nroint): ?array
    {
        return $this->db->fetchOne("SELECT * FROM venta_reconocimiento_diferido WHERE tipo='F' AND nroint=?",[$nroint]);
    }

    private function conMesAbierto(string $fecha, Closure $operation): mixed
    {
        $mes = (int)substr($fecha,5,2);
        if (substr($fecha,0,4) !== '2026' || $mes < 10) return $operation();
        $store = new ConcursoCierreStore();
        return $store->locked(static function () use ($store,$mes,$operation) {
            if (($store->load($mes)['estado'] ?? null) === 'CERRADO') {
                throw new RuntimeException('El período tiene un cierre oficial. La operación requiere revisión de ese cierre.',409);
            }
            return $operation();
        });
    }

    private function validarReintento(array $venta, ?string $periodo): void
    {
        if ($periodo !== null && $venta['periodo_reconocimiento'] !== $periodo) {
            throw new RuntimeException('La factura ya está activada en otro período de reconocimiento.',409);
        }
    }

    private function activar(int $actor, int $id, array $body): array
    {
        $explicito = array_key_exists('periodo_reconocimiento',$body);
        $mes = $body['periodo_reconocimiento'] ?? null;
        if ($explicito && (!is_string($mes) || !preg_match('/^[1-9][0-9]{3}-(0[1-9]|1[0-2])$/D',$mes))) {
            throw new RuntimeException('Indique el período de reconocimiento en formato AAAA-MM.',422);
        }
        $periodoSolicitado = $explicito ? $mes.'-01' : null;
        $venta = $this->db->fetchOne('SELECT * FROM venta_reconocimiento_diferido WHERE id=?',[$id]);
        if (!$venta) throw new RuntimeException('Venta diferida no encontrada.',404);
        if ($venta['estado'] === 'ACTIVADA') {
            $this->validarReintento($venta,$periodoSolicitado);
            return ['ok'=>true,'venta'=>$venta];
        }
        if ($venta['estado'] === 'CANCELADA_NC') throw new RuntimeException('La factura quedó cancelada por nota de crédito.',409);
        $mesActual = $this->ahora()->format('Y-m');
        $periodo = $periodoSolicitado ?? $mesActual.'-01';
        if ($periodo < substr($venta['fecha_original'],0,7).'-01' || $periodo > $mesActual.'-01') {
            throw new RuntimeException('El período debe estar entre el mes de la factura y el mes actual.',422);
        }
        $vigente = array_column($this->facturas((int)$venta['folio']),null,'nroint')[(int)$venta['nroint']] ?? null;
        if (!$vigente || $vigente['vendedor_codigo'] !== $venta['vendedor_codigo'] || $vigente['codaux'] !== $venta['codaux']
            || $vigente['fecha_original'] !== $venta['fecha_original']
            || round((float)$vigente['monto'],4) !== round((float)$venta['monto'],4)) {
            throw new RuntimeException('El documento original cambió o ya no está vigente. Revise la factura antes de activar.',409);
        }
        // Compare-and-set. Dos solicitudes no pueden cambiar ni duplicar la primera activación.
        $this->conMesAbierto($periodo,function () use ($periodo,$explicito,$mesActual,$venta,$actor,$id) {
            $now = $this->ahora()->format('Y-m-d H:i:s');
            if (!$explicito && substr($now,0,7) !== $mesActual) throw new RuntimeException('Cambió el mes durante la activación. Vuelva a intentarlo.',409);
            if ($now < $venta['creado_en']) throw new RuntimeException('La activación no puede ser anterior al registro.',409);
            $notas = (new VentaDiferidaNotasCredito($this->db))->cargar([(int)$venta['nroint']])[$venta['nroint']];
            VentaDiferidaNotasCredito::verificar($notas);
            $previas = array_values(array_filter($notas,static fn($nc)=>VentaDiferidaNotasCredito::antes($nc,$now)));
            $liq = VentaDiferidaNotasCredito::liquidar((float)$venta['monto'],json_decode($venta['lineas_json'],true,512,JSON_THROW_ON_ERROR),$previas);
            $activa = $liq['saldo'] > 0;
            $pdo = $this->db->mysql();
            $autonoma = !$pdo->inTransaction();
            if ($autonoma) $pdo->beginTransaction();
            try {
                $changed = $this->db->execute("UPDATE venta_reconocimiento_diferido SET estado=?,activado_en=?,activado_por=?,periodo_reconocimiento=?
                    WHERE id=? AND estado='PENDIENTE'",
                    [$activa?'ACTIVADA':'CANCELADA_NC',$activa?$now:null,$activa?$actor:null,$activa?$periodo:null,$id]);
                if ($changed) {
                    $this->db->execute('INSERT INTO venta_diferida_liquidacion_nc
                        (venta_id,saldo,lineas_json,notas_json,sin_desglose,decidido_por,decidido_en) VALUES (?,?,?,?,?,?,?)',
                        [$id,$liq['saldo'],json_encode($liq['lineas'],JSON_THROW_ON_ERROR),json_encode($liq['notas'],JSON_THROW_ON_ERROR),
                            $liq['sin_desglose'],$actor,$now]);
                }
                if ($autonoma) $pdo->commit();
            } catch (Throwable $e) {
                if ($autonoma && $pdo->inTransaction()) $pdo->rollBack();
                throw $e;
            }
        });
        $venta = $this->db->fetchOne('SELECT * FROM venta_reconocimiento_diferido WHERE id=?',[$id]);
        if ($venta['estado'] === 'CANCELADA_NC') throw new RuntimeException('Saldo comercial cero. Factura cancelada por nota de crédito.',409);
        $this->validarReintento($venta,$periodoSolicitado);
        return ['ok'=>true,'venta'=>$venta];
    }
}
