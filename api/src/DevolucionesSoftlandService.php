<?php
declare(strict_types=1);

/** Consultas de solo lectura al ERP. */
final class DevolucionesSoftlandService
{
    private ?array $columnas = null;

    public function __construct(private Database $db) {}

    private function select(string $sql, array $parametros = []): array
    {
        try {
            $stmt = $this->db->softland()->prepare($sql);
            $stmt->execute($parametros);
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable) {
            throw new RuntimeException('No se pudo consultar Softland en modo lectura.', 503);
        }
    }

    private function columna(string $tabla, array $candidatas): ?string
    {
        if ($this->columnas === null) {
            $columnas = [];
            foreach ($this->select("SELECT TABLE_NAME AS tabla, COLUMN_NAME AS columna
                FROM [PRODIN].INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = 'softland'
                AND TABLE_NAME IN ('iw_gsaen', 'iw_gmovi', 'iw_tprod')") as $fila) {
                $columnas[strtolower($fila['tabla'])][strtolower($fila['columna'])] = true;
            }
            $this->columnas = $columnas;
        }
        foreach ($candidatas as $nombre) {
            if (isset($this->columnas[$tabla][strtolower($nombre)])) {
                return "[$nombre]";
            }
        }
        return null;
    }

    public function documento(string $tipo, string $folio, ?string $bodega, ?int $nroInt = null): array
    {
        return $this->cabeceras($tipo,$folio,$bodega,$nroInt,false)[0];
    }

    public function coincidenciasOrigen(string $tipo, string $folio): array
    {
        if (!in_array($tipo,['FACTURA','GUIA'],true) || !ctype_digit($folio)) {
            throw new RuntimeException('Ingrese un folio numérico de factura o guía.',422);
        }
        return $this->cabeceras($tipo,$folio,null,null,true);
    }

    public function coincidenciasAdministrativas(string $tipo,string $folio): array
    {
        if (!in_array($tipo,['NOTA_CREDITO','GUIA_ENTRADA'],true) || !ctype_digit($folio)) {
            throw new RuntimeException('Ingrese un folio numérico de nota de crédito o guía de entrada.',422);
        }
        return $this->cabeceras($tipo,$folio,null,null,true);
    }

    public function vinculoNotaCredito(int $nota,int $origen,string $tipoOrigen,?string $factura): bool
    {
        // Mismas fuentes fiscales que VentaDiferidaNotasCredito, sobre una sola NC y sin montos.
        $vinculos = $this->select("WITH Nota AS (
            SELECT NroInt,CodAux,TipoDctoRefAut,NroIntDctoRefAut FROM [PRODIN].[softland].[iw_gsaen]
            WHERE Tipo='N' AND Estado<>'A' AND NroInt=?
        )
            SELECT f.NroInt AS factura FROM Nota n
            JOIN [PRODIN].[softland].[iw_gsaen] f ON f.Tipo='F' AND f.Estado<>'A' AND f.CodAux=n.CodAux
                AND n.TipoDctoRefAut='F' AND f.NroInt=n.NroIntDctoRefAut
            UNION
            SELECT f.NroInt FROM Nota n JOIN [PRODIN].[softland].[IW_vsnpDocRefFacturaBatch] r
                ON r.NroIntRef=n.NroInt AND r.TipoRef='N' AND r.Tipo='F'
            JOIN [PRODIN].[softland].[iw_gsaen] f ON f.Tipo='F' AND f.Estado<>'A' AND f.CodAux=n.CodAux AND f.NroInt=r.NroInt
            UNION
            SELECT f.NroInt FROM Nota n JOIN [PRODIN].[softland].[IW_GSaEn_RefDTE] r
                ON r.NroInt=n.NroInt AND r.Tipo='N' AND r.CodRefSII IN ('33','34')
            JOIN [PRODIN].[softland].[iw_gsaen] f ON f.Tipo='F' AND f.Estado<>'A' AND f.CodAux=n.CodAux
                AND f.Folio=TRY_CONVERT(bigint,r.FolioRef) AND CONVERT(date,f.Fecha)=CONVERT(date,r.FechaRef)
                AND (f.DTE_SiiTDoc=TRY_CONVERT(int,r.CodRefSII)
                    OR (COALESCE(f.DTE_SiiTDoc,0)=0 AND f.SubTipoDocto='T' AND r.CodRefSII='33'))",[$nota]);
        if (count($vinculos)!==1) return false;
        $identidad = (int)$vinculos[0]['factura'];
        if ($tipoOrigen==='FACTURA') return $identidad===$origen;
        if ($tipoOrigen!=='GUIA' || $factura===null || !ctype_digit($factura)) return false;
        return (bool)$this->select("SELECT TOP (1) 1 verificado FROM [PRODIN].[softland].[iw_gsaen] f
            JOIN [PRODIN].[softland].[iw_gsaen] g ON g.Tipo='S' AND g.Estado<>'A' AND g.CodAux=f.CodAux
                AND f.TipoDctoRefAut='S' AND g.NroInt=f.NroIntDctoRefAut
            WHERE f.Tipo='F' AND f.Estado<>'A' AND f.NroInt=? AND f.Folio=? AND g.NroInt=?",[$identidad,$factura,$origen]);
    }

    public function catalogoRecepcion(string $tipo,string $consulta): array
    {
        if ($tipo === 'clientes') {
            $rut = preg_replace('/[^0-9Kk]/','',$consulta);
            return $this->select("SELECT TOP (15) RTRIM(CodAux) codigo,RTRIM(NomAux) nombre,RTRIM(RutAux) rut
                FROM [PRODIN].[softland].[cwtauxi] WHERE ClaCli='S' AND
                (CHARINDEX(?,NomAux)>0 OR (?<>'' AND REPLACE(REPLACE(RutAux,'.',''),'-','')=?)) ORDER BY NomAux,CodAux",
                [$consulta,$rut,$rut]);
        }
        $unidad = $this->columna('iw_tprod',['CodUMed','Unidad']);
        $um = $unidad ? "RTRIM($unidad)" : 'NULL';
        return $this->select("SELECT TOP (15) RTRIM(CodProd) codigo,RTRIM(DesProd) nombre,$um unidad
            FROM [PRODIN].[softland].[iw_tprod] WHERE CHARINDEX(?,CodProd)>0 OR CHARINDEX(?,DesProd)>0 ORDER BY DesProd,CodProd",
            [$consulta,$consulta]);
    }

    private function cabeceras(string $tipo,string $folio,?string $bodega,?int $nroInt,bool $todas): array
    {
        $tipoErp = match ($tipo) { 'FACTURA' => 'F', 'GUIA' => 'S', 'NOTA_CREDITO' => 'N', 'GUIA_ENTRADA' => 'E' };
        $campoBodega = $this->columna('iw_gsaen', ['CodBode', 'CodBodega', 'Bodega']);
        if ($bodega !== null && $campoBodega === null) {
            throw new RuntimeException('Softland no expone un campo de bodega verificable.', 503);
        }
        $expBodega = $campoBodega ? "LTRIM(RTRIM(CONVERT(varchar(30),h.$campoBodega)))" : 'NULL';
        $tope = $todas ? '' : 'TOP (1)';
        $sql = "SELECT $tope h.Tipo AS tipo_softland, LTRIM(RTRIM(CONVERT(varchar(50),h.Folio))) AS folio_origen,
                    h.NroInt AS nroint_origen, CONVERT(varchar(10),h.Fecha,120) AS fecha_documento_origen,
                    $expBodega AS bodega_origen, RTRIM(c.RutAux) AS rut_cliente, RTRIM(h.CodAux) AS codaux_cliente,
                    LTRIM(RTRIM(CONVERT(nvarchar(255),c.NomAux))) AS cliente_nombre,
                    RTRIM(h.CodVendedor) AS codigo_vendedor,
                    LTRIM(RTRIM(CONVERT(nvarchar(255),v.VenDes))) AS vendedor_nombre
                FROM [PRODIN].[softland].[iw_gsaen] h
                LEFT JOIN [PRODIN].[softland].[cwtauxi] c ON c.CodAux=h.CodAux
                LEFT JOIN [PRODIN].[softland].[cwtvend] v ON v.VenCod=h.CodVendedor
                WHERE h.Tipo=? AND h.Folio=? AND h.Estado<>'A'";
        $params = [$tipoErp, $folio];
        if ($tipo === 'GUIA') $sql .= " AND h.Concepto='01'";
        if ($bodega !== null) {
            $sql .= " AND $expBodega=?";
            $params[] = $bodega;
        }
        if ($nroInt !== null) {
            $sql .= ' AND h.NroInt=?';
            $params[] = $nroInt;
        }
        $docs = $this->select($sql . ' ORDER BY h.Fecha DESC, h.NroInt DESC', $params);
        if ($todas) return $docs;
        if (!$docs) throw new RuntimeException('Documento no encontrado en Softland.', 404);
        $doc = $docs[0] + ['tipo_documento_origen'=>$tipo];
        $linea = $this->columna('iw_gmovi', ['Linea', 'NumLinea', 'NroLinea', 'NroLin', 'MovCorr', 'Secuencia', 'Correlativo']);
        if ($linea === null) {
            throw new RuntimeException('Softland no expone un identificador de línea verificable.', 503);
        }
        $unidad = $this->columna('iw_gmovi', ['CodUMed', 'Unidad']);
        $unidadProd = $this->columna('iw_tprod', ['CodUMed', 'Unidad']);
        $expUnidad = $unidad ? "RTRIM(m.$unidad)" : ($unidadProd ? "RTRIM(p.$unidadProd)" : 'NULL');
        $cantidad = match($tipo) {
            'FACTURA'=>'m.CantFacturada','GUIA'=>'COALESCE(NULLIF(m.CantDespachada,0),m.CantFacturada)',
            'GUIA_ENTRADA'=>'m.CantIngresada','NOTA_CREDITO'=>'ABS(m.CantFacturada)',
        };
        $doc['lineas'] = $this->select("SELECT m.$linea AS linea_origen, RTRIM(m.CodProd) AS codigo_producto,
                COALESCE(NULLIF(LTRIM(RTRIM(CONVERT(nvarchar(250),m.DetProd))),''),RTRIM(m.CodProd)) AS descripcion_producto,
                $expUnidad AS unidad, CAST($cantidad AS decimal(15,4)) AS cantidad_documento
            FROM [PRODIN].[softland].[iw_gmovi] m
            LEFT JOIN [PRODIN].[softland].[iw_tprod] p ON p.CodProd=m.CodProd
            WHERE m.Tipo=? AND m.NroInt=? AND ($cantidad>0 OR $cantidad IS NULL) ORDER BY m.$linea", [$tipoErp, $doc['nroint_origen']]);
        foreach ($doc['lineas'] as &$detalle) {
            $valor = $detalle['cantidad_documento'];
            // El controlador ODBC entrega fracciones decimales sin cero inicial.
            if (is_string($valor) && preg_match('/^\.\d{1,4}$/D',$valor)) $detalle['cantidad_documento'] = '0'.$valor;
        }
        unset($detalle);
        return [$doc];
    }
}
