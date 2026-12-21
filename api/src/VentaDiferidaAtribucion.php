<?php
declare(strict_types=1);
require_once __DIR__ . '/VentaDiferidaNotasCredito.php';

/** Proyección comercial. Las consultas fiscales e históricas usan directamente Softland. */
final class VentaDiferidaAtribucion
{
    public const CORPORATIVO = '01';
    private ?array $documentos = null;
    private ?array $vigentes = null;
    private array $fuentes = [];
    private array $clasificacionesVigentes = [];
    private ?VentaDiferidaNotasCredito $creditos = null;

    public function __construct(private Database $db) {}

    private function documentos(): array
    {
        return $this->documentos ??= array_column($this->db->fetchAll(
            'SELECT d.tipo,d.nroint,d.folio,d.fecha_original,d.codaux,d.rut_cliente,d.cliente,d.vendedor_codigo,d.estado,d.activado_en,d.periodo_reconocimiento,d.monto,
                d.lineas_json,d.clasificaciones_json,d.compartidas_json,l.lineas_json AS lineas_liquidadas,l.notas_json
                FROM venta_reconocimiento_diferido d LEFT JOIN venta_diferida_liquidacion_nc l ON l.venta_id=d.id'
        ),null,'nroint');
    }

    public static function fechaReconocimiento(array $doc): string
    {
        $fechaAccion = substr($doc['activado_en'],0,10);
        $periodo = $doc['periodo_reconocimiento'];
        // Conservar el día histórico para activaciones dentro de su propio mes.
        return substr($fechaAccion,0,7) === substr($periodo,0,7) ? $fechaAccion : $periodo;
    }

    private function notas(array $doc): array
    {
        $this->creditos ??= new VentaDiferidaNotasCredito($this->db);
        $notes = $this->creditos->cargar(array_keys($this->documentos()))[$doc['nroint']] ?? [];
        VentaDiferidaNotasCredito::verificar($notes);
        return $notes;
    }

    /** Devuelve el propietario calculado con el instante de emisión, conservando la fecha contable. */
    private function creditosProyectados(array $doc): array
    {
        $consumidas = json_decode($doc['notas_json'] ?? '[]',true,512,JSON_THROW_ON_ERROR);
        $rows = [];
        foreach ($this->notas($doc) as $nc) {
            $antes = $doc['estado'] !== 'ACTIVADA' || VentaDiferidaNotasCredito::antes($nc,$doc['activado_en']);
            if ($doc['estado'] === 'ACTIVADA' && $antes && !in_array($nc['nroint'],$consumidas,true)) {
                throw new RuntimeException('Hay una NC anterior a la activación que no integra su saldo registrado. Requiere revisión.',409);
            }
            $rows[] = $nc + ['corporativo'=>$antes];
        }
        return $rows;
    }

    private function totalmenteAcreditada(array $doc): bool
    {
        return round(array_sum(array_column($this->notas($doc),'monto')),4) >= (float)$doc['monto'];
    }

    public function historia(string $sql): string
    {
        $invalidas = array_filter($this->documentos(),$this->totalmenteAcreditada(...));
        if (!$invalidas) return $sql;
        $table = '[PRODIN].[softland].[iw_gsaen]';
        $ids = implode(',',array_map('intval',array_keys($invalidas)));
        return str_replace($table,"(SELECT * FROM $table WHERE NOT (Tipo='F' AND NroInt IN ($ids)))",$sql);
    }

    private static function texto(mixed $value): string
    {
        return "'" . str_replace("'","''",(string)$value) . "'";
    }

    private static function numero(mixed $value): string
    {
        return number_format((float)$value,6,'.','');
    }

    public function sql(string $sql, bool $corporativo = true): string
    {
        $docs = $this->documentos();
        if (!$docs) return $sql;
        $key = (int)$corporativo;
        if (isset($this->fuentes[$key])) return strtr($sql,$this->fuentes[$key]);
        $table = '[PRODIN].[softland].[iw_gsaen]';
        $lines = '[PRODIN].[softland].[iw_gmovi]';
        $products = '[PRODIN].[softland].[iw_tprod]';
        $ids = implode(',',array_map('intval',array_keys($docs)));
        $creditIds = [];
        foreach ($docs as $doc) foreach ($this->notas($doc) as $nc) $creditIds[] = $nc['nroint'];
        $excluded = "NOT (Tipo='F' AND NroInt IN ($ids))";
        if ($creditIds) $excluded .= " AND NOT (Tipo='N' AND NroInt IN (".implode(',',$creditIds)."))";
        $headers = ["SELECT Tipo,NroInt,Folio,Fecha,Estado,CodVendedor,CodAux,CONVERT(nvarchar(255),NomAux) AS NomAux,CanCod FROM $table
            WHERE $excluded"];
        $movements = ["SELECT Tipo,NroInt,CodProd,TotLinea,CantFacturada FROM $lines WHERE $excluded"];
        $neutral = self::texto(VentaDiferidaNotasCredito::SIN_PRODUCTO);
        foreach ($docs as $doc) {
            $sameMonth = $doc['estado'] === 'ACTIVADA' && substr($doc['periodo_reconocimiento'],0,7) === substr($doc['fecha_original'],0,7);
            $nroint = (int)$doc['nroint'];
            $original = json_decode($doc['lineas_json'],true,512,JSON_THROW_ON_ERROR);
            $proyecciones = [];
            $credits = $this->creditosProyectados($doc);
            if ($corporativo && (!$sameMonth || in_array(true,array_column($credits,'corporativo'),true))) {
                $proyecciones[] = ['F',$nroint,$nroint,$doc['folio'],$doc['fecha_original'],self::CORPORATIVO,$original];
            }
            if ($doc['estado'] === 'ACTIVADA') {
                $liquidadas = json_decode($doc['lineas_liquidadas'] ?? $doc['lineas_json'],true,512,JSON_THROW_ON_ERROR);
                $proyecciones[] = ['F',$nroint,-$nroint,$doc['folio'],self::fechaReconocimiento($doc),$doc['vendedor_codigo'],$liquidadas];
            }
            $productos = array_column($original,'CodProd');
            foreach ($credits as $nc) {
                if ($nc['corporativo'] && !$corporativo) continue;
                $items = [];
                foreach ($nc['lineas'] as $line) {
                    if ($line['CodProd'] === '' || !in_array($line['CodProd'],$productos,true)) {
                        $line['CodProd'] = VentaDiferidaNotasCredito::SIN_PRODUCTO;
                        $line['CantFacturada'] = 0;
                    }
                    $items[] = $line;
                }
                $proyecciones[] = ['N',$nc['nroint'],$nc['nroint'],$nc['folio'],$nc['fecha'],
                    $nc['corporativo'] ? self::CORPORATIVO : $doc['vendedor_codigo'],$items];
            }
            foreach ($proyecciones as [$type,$real,$joinId,$folio,$date,$vendor,$items]) {
                $headers[] = "SELECT '$type',$joinId,".(int)$folio.','.self::texto($date).",h.Estado,"
                    .self::texto($vendor).','.self::texto($doc['codaux']).','.self::texto($doc['cliente'])
                    .",h.CanCod FROM $table h WHERE h.Tipo='$type' AND h.NroInt=$real AND h.Estado<>'A'";
                foreach ($items as $line) {
                    $movements[] = "SELECT '$type',$joinId,".self::texto($line['CodProd']).','
                        .self::numero($line['TotLinea']).','.self::numero($line['CantFacturada']);
                }
            }
        }
        // strtr no vuelve a sustituir las tablas fiscales usadas dentro de la proyección.
        $this->fuentes[$key] = [$table=>'('.implode(' UNION ALL ',$headers).')',$lines=>'('.implode(' UNION ALL ',$movements).')',
            $products=>"(SELECT CodProd,DesProd,CtaVentas,PrecioVta FROM $products UNION ALL SELECT $neutral,'Ajuste NC sin desglose',NULL,0)"];
        return strtr($sql,$this->fuentes[$key]);
    }

    public function documento(int $nroint, string $tipo): ?array
    {
        return $tipo === 'F' ? ($this->documentos()[abs($nroint)] ?? null) : null;
    }

    public function idsFacturasDiferidas(): array
    {
        return array_map('intval', array_keys($this->documentos()));
    }

    private function clasificaciones(array $doc, Closure $recalcular): array
    {
        $classifications = json_decode($doc['clasificaciones_json'],true,512,JSON_THROW_ON_ERROR);
        foreach ($this->documentos() as $anterior) {
            $mismoCliente = $anterior['codaux'] === $doc['codaux']
                || ($doc['rut_cliente'] !== '' && $anterior['rut_cliente'] === $doc['rut_cliente']);
            if ($mismoCliente && $anterior['nroint'] !== $doc['nroint'] && $anterior['fecha_original'] <= $doc['fecha_original']
                && $this->totalmenteAcreditada($anterior)) {
                return $this->clasificacionesVigentes[$doc['nroint']] ??= $recalcular($doc,[]);
            }
        }
        return $classifications;
    }

    public function clasificacion(array $doc, int $userId, Closure $recalcular): ?array
    {
        if ($this->totalmenteAcreditada($doc)) return null;
        return $this->clasificaciones($doc,$recalcular)[$userId] ?? null;
    }

    public function periodoCartera(string $mes, int $userId, array $codes, Closure $recalcular): array
    {
        $originales = $activadas = [];
        foreach ($this->documentos() as $doc) {
            if (substr($doc['fecha_original'],0,7) === $mes) $originales[] = $doc;
            if ($doc['estado'] !== 'ACTIVADA' || substr($doc['periodo_reconocimiento'],0,7) !== $mes) continue;
            $participants = [$doc['vendedor_codigo'],...array_column(json_decode($doc['compartidas_json'],true,512,JSON_THROW_ON_ERROR),'codVendedorDestino')];
            if (!array_intersect($codes,$participants)) continue;
            $saved = $this->clasificacion($doc,$userId,$recalcular);
            if ($saved && $saved['cartera'] !== 'ninguno') $activadas[] = $doc + ['clasificacion'=>$saved];
        }
        return [$originales,$activadas];
    }

    public function fechaNuevoCalendario(int $userId, array $codes, Closure $recalcular): string
    {
        $cases = [];
        foreach ($this->documentos() as $doc) {
            if ($this->totalmenteAcreditada($doc)) continue;
            $classifications = $this->clasificaciones($doc,$recalcular);
            if (!in_array('nuevos',array_column($classifications,'cartera'),true)) continue;
            $shareCodes = array_column(json_decode($doc['compartidas_json'],true,512,JSON_THROW_ON_ERROR),'codVendedorDestino');
            $reconocido = $doc['estado'] === 'ACTIVADA' && ($classifications[$userId]['cartera'] ?? '') === 'nuevos'
                && array_intersect($codes,[$doc['vendedor_codigo'],...$shareCodes]) && isset($this->vigentes()[$doc['nroint']]);
            $fecha = $reconocido ? self::texto(self::fechaReconocimiento($doc)) : 'NULL';
            $cases[] = 'WHEN CodAux='.self::texto($doc['codaux']).' AND FechaPrimera='.self::texto($doc['fecha_original'])." THEN $fecha";
        }
        return $cases ? 'CASE '.implode(' ',$cases).' ELSE FechaPrimera END' : 'FechaPrimera';
    }

    private function claveCompartida(array $row): string
    {
        $code = strtoupper(trim((string)($row['codVendedorOrigen'] ?? $row['origen'] ?? '')));
        if (ctype_digit($code)) $code = ltrim($code,'0');
        return substr((string)$row['fecha'],0,7).'|'.(int)$row['folio'].'|'.$code;
    }

    private function vigentes(): array
    {
        if ($this->vigentes !== null) return $this->vigentes;
        $ids = array_keys($this->documentos());
        if (!$ids) return $this->vigentes = [];
        $in = implode(',',array_fill(0,count($ids),'?'));
        $stmt = $this->db->softland()->prepare("SELECT NroInt FROM [PRODIN].[softland].[iw_gsaen]
            WHERE Tipo='F' AND Estado<>'A' AND NroInt IN ($in)");
        $stmt->execute($ids);
        return $this->vigentes = array_fill_keys(array_column($stmt->fetchAll(PDO::FETCH_ASSOC),'NroInt'),true);
    }

    /** Traslada las asignaciones congeladas junto con la factura, una sola vez. */
    public function asignaciones(array $rows, ?string $desde, string $hasta, ?array $codes = null): array
    {
        $movidas = [];
        $originales = [];
        foreach ($this->documentos() as $doc) {
            $originales[$this->claveCompartida(['fecha'=>$doc['fecha_original'],'folio'=>$doc['folio'],'codVendedorOrigen'=>$doc['vendedor_codigo']])] = true;
            $credits = $this->creditosProyectados($doc);
            foreach ($credits as $nc) {
                $originales[$this->claveCompartida(['fecha'=>$nc['fecha'],'folio'=>$nc['folio'],'codVendedorOrigen'=>$nc['codigo_nota']])] = true;
            }
            if ($doc['estado'] !== 'ACTIVADA' || !isset($this->vigentes()[$doc['nroint']])) continue;
            $netLines = json_decode($doc['lineas_liquidadas'] ?? $doc['lineas_json'],true,512,JSON_THROW_ON_ERROR);
            $amount = array_sum(array_column($netLines,'TotLinea'));
            $reconocimientos = [[self::fechaReconocimiento($doc),$doc['folio'],-(int)$doc['nroint'],'F',$amount]];
            foreach ($credits as $nc) {
                if (!$nc['corporativo']) $reconocimientos[] = [$nc['fecha'],$nc['folio'],$nc['nroint'],'N',-$nc['monto']];
            }
            foreach (json_decode($doc['compartidas_json'],true,512,JSON_THROW_ON_ERROR) as $row) {
                if ($codes !== null && !array_intersect($codes,[$row['codVendedorOrigen'],$row['codVendedorDestino']])) continue;
                foreach ($reconocimientos as [$date,$folio,$nroint,$tipo,$monto]) {
                    if (($desde !== null && $date < $desde) || $date >= $hasta) continue;
                    $movidas[] = array_replace($row,['fecha'=>$date,'folio'=>$folio,'nroint_diferido'=>$nroint,'tipoDocumento'=>$tipo,
                        'monto_neto'=>$monto,'monto_asignado'=>$monto*(float)$row['porcentaje']/100]);
                }
            }
        }
        return [...array_values(array_filter($rows,fn($row) => !isset($originales[$this->claveCompartida($row)]))),...$movidas];
    }
}
