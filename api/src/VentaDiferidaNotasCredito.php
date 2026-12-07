<?php
declare(strict_types=1);

/** Única lectura de referencias fiscales y conciliación comercial de NC. */
final class VentaDiferidaNotasCredito
{
    public const SIN_PRODUCTO = '__NC_SIN_DESGLOSE__';
    private array $porFactura = [];

    public function __construct(private Database $db) {}

    public function cargar(array $facturas): array
    {
        $ids = array_values(array_diff(array_unique(array_map('intval',$facturas)),array_keys($this->porFactura)));
        foreach (array_chunk($ids,300) as $batch) $this->cargarLote($batch);
        return array_intersect_key($this->porFactura,array_fill_keys($facturas,true));
    }

    private function cargarLote(array $batch): void
    {
        $in = implode(',',array_fill(0,count($batch),'?'));
        $stmt = $this->db->softland()->prepare("WITH Vinculos AS (
            SELECT n.NroInt AS nota,f.NroInt AS factura
            FROM [PRODIN].[softland].[iw_gsaen] n JOIN [PRODIN].[softland].[iw_gsaen] f
                ON f.Tipo='F' AND n.TipoDctoRefAut='F' AND f.NroInt=n.NroIntDctoRefAut
            WHERE n.Tipo='N' AND n.CodAux=f.CodAux
            UNION
            SELECT r.NroIntRef,r.NroInt FROM [PRODIN].[softland].[IW_vsnpDocRefFacturaBatch] r
            WHERE r.TipoRef='N' AND r.Tipo='F'
            UNION
            SELECT r.NroInt,f.NroInt FROM [PRODIN].[softland].[IW_GSaEn_RefDTE] r
            JOIN [PRODIN].[softland].[iw_gsaen] n ON n.Tipo=r.Tipo AND n.NroInt=r.NroInt
            JOIN [PRODIN].[softland].[iw_gsaen] f ON f.Tipo='F' AND f.CodAux=n.CodAux
                AND f.Folio=TRY_CONVERT(bigint,r.FolioRef)
                AND (f.DTE_SiiTDoc=TRY_CONVERT(int,r.CodRefSII)
                    OR (COALESCE(f.DTE_SiiTDoc,0)=0 AND f.SubTipoDocto='T' AND r.CodRefSII='33'))
                AND CONVERT(date,f.Fecha)=CONVERT(date,r.FechaRef)
            WHERE r.Tipo='N' AND r.CodRefSII IN ('33','34')
        ), Notas AS (SELECT DISTINCT nota FROM Vinculos WHERE factura IN ($in))
        SELECT v.factura,n.NroInt AS nroint,n.Folio AS folio,n.CodVendedor AS codigo_nota,
            CONVERT(varchar(10),n.Fecha,23) AS fecha,
            CONVERT(varchar(19),n.FechaGenDTE,120) AS emitida_en,
            CONVERT(varchar(19),n.FecHoraCreacion,120) AS creada_en,
            m.CodProd,m.TotLinea,m.CantFacturada
        FROM Notas x JOIN Vinculos v ON v.nota=x.nota
        JOIN [PRODIN].[softland].[iw_gsaen] n ON n.Tipo='N' AND n.NroInt=x.nota AND n.Estado<>'A'
        JOIN [PRODIN].[softland].[iw_gmovi] m ON m.Tipo=n.Tipo AND m.NroInt=n.NroInt
        ORDER BY n.Fecha,n.NroInt,m.Linea");
        $stmt->execute($batch);
        foreach ($batch as $id) $this->porFactura[$id] = [];
        $notes = [];
        $links = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $id = (int)$row['nroint'];
            $f = (int)$row['factura'];
            $links[$id][$f] = true;
            $issued = $row['emitida_en'] >= '2000-01-01' ? $row['emitida_en'] : $row['creada_en'];
            if ($issued < '2000-01-01') $issued = null;
            $notes[$id][$f] ??= ['nroint'=>$id,'folio'=>(int)$row['folio'],'fecha'=>$row['fecha'],'codigo_nota'=>trim((string)$row['codigo_nota']),
                'emitida_en'=>$issued,'monto'=>0.0,'lineas'=>[]];
            $line = ['CodProd'=>trim((string)$row['CodProd']),'TotLinea'=>abs((float)$row['TotLinea']),
                'CantFacturada'=>abs((float)$row['CantFacturada'])];
            $notes[$id][$f]['monto'] += $line['TotLinea'];
            $notes[$id][$f]['lineas'][] = $line;
        }
        foreach ($notes as $id=>$related) foreach ($related as $f=>$note) {
            if (!in_array($f,$batch,true) || $note['monto'] <= 0) continue;
            if (count($links[$id]) !== 1) {
                $note['conflicto'] = true;
            }
            $this->porFactura[$f][] = $note;
        }
    }

    public static function antes(array $nc, string $activado): bool
    {
        if (!empty($nc['emitida_en'])) return $nc['emitida_en'] <= $activado;
        if ($nc['fecha'] !== substr($activado,0,10)) return $nc['fecha'] < substr($activado,0,10);
        throw new RuntimeException('NC y activación del mismo día sin hora de emisión verificable.',409);
    }

    public static function verificar(array $notas): void
    {
        foreach ($notas as $nc) {
            if (!empty($nc['conflicto'])) throw new RuntimeException('Una nota de crédito referencia varias facturas sin reparto verificable.',409);
        }
    }

    public static function liquidar(float $monto, array $lineasFactura, array $notas): array
    {
        $productos = [];
        foreach ($lineasFactura as $line) {
            $code = trim((string)$line['CodProd']);
            $productos[$code] ??= ['CodProd'=>$code,'TotLinea'=>0.0,'CantFacturada'=>0.0];
            $productos[$code]['TotLinea'] += abs((float)$line['TotLinea']);
            $productos[$code]['CantFacturada'] += (float)$line['CantFacturada'];
        }
        $sinDesglose = 0.0;
        foreach ($notas as $nc) foreach ($nc['lineas'] as $line) {
            $code = $line['CodProd'];
            if ($code === '' || !isset($productos[$code])) {
                $sinDesglose += $line['TotLinea'];
                continue;
            }
            $matched = min($productos[$code]['TotLinea'],$line['TotLinea']);
            $productos[$code]['TotLinea'] -= $matched;
            $productos[$code]['CantFacturada'] = max(0,$productos[$code]['CantFacturada']-$line['CantFacturada']);
            $sinDesglose += $line['TotLinea']-$matched;
        }
        // Mantener el ajuste monetario, sin repartirlo entre productos sin evidencia.
        if ($sinDesglose > 0) $productos[] = ['CodProd'=>self::SIN_PRODUCTO,'TotLinea'=>-$sinDesglose,'CantFacturada'=>0];
        return ['saldo'=>max(0,round($monto-array_sum(array_column($notas,'monto')),4)),
            'lineas'=>array_values($productos),'sin_desglose'=>$sinDesglose,'notas'=>array_column($notas,'nroint')];
    }
}
