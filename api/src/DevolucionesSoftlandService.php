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
        $tipoErp = match ($tipo) { 'FACTURA' => 'F', 'GUIA' => 'S', 'NOTA_CREDITO' => 'N', 'GUIA_ENTRADA' => 'E' };
        $campoBodega = $this->columna('iw_gsaen', ['CodBode', 'CodBodega', 'Bodega']);
        if ($bodega !== null && $campoBodega === null) {
            throw new RuntimeException('Softland no expone un campo de bodega verificable.', 503);
        }
        $expBodega = $campoBodega ? "LTRIM(RTRIM(CONVERT(varchar(30),h.$campoBodega)))" : 'NULL';
        $sql = "SELECT TOP (1) h.Tipo AS tipo_softland, LTRIM(RTRIM(CONVERT(varchar(50),h.Folio))) AS folio_origen,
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
        $doc = $this->select($sql . ' ORDER BY h.Fecha DESC, h.NroInt DESC', $params)[0] ?? null;
        if (!$doc) throw new RuntimeException('Documento no encontrado en Softland.', 404);
        $doc['tipo_documento_origen'] = $tipo;
        if (!in_array($tipo, ['FACTURA', 'GUIA'], true)) return $doc;

        $linea = $this->columna('iw_gmovi', ['Linea', 'NumLinea', 'NroLinea', 'NroLin', 'MovCorr', 'Secuencia', 'Correlativo']);
        if ($linea === null) {
            throw new RuntimeException('Softland no expone un identificador de línea verificable.', 503);
        }
        $unidad = $this->columna('iw_gmovi', ['CodUMed', 'Unidad']);
        $unidadProd = $this->columna('iw_tprod', ['CodUMed', 'Unidad']);
        $expUnidad = $unidad ? "RTRIM(m.$unidad)" : ($unidadProd ? "RTRIM(p.$unidadProd)" : 'NULL');
        $cantidad = $tipo === 'FACTURA' ? 'm.CantFacturada' : 'COALESCE(NULLIF(m.CantDespachada,0),m.CantFacturada)';
        $doc['lineas'] = $this->select("SELECT m.$linea AS linea_origen, RTRIM(m.CodProd) AS codigo_producto,
                COALESCE(NULLIF(LTRIM(RTRIM(CONVERT(nvarchar(250),m.DetProd))),''),RTRIM(m.CodProd)) AS descripcion_producto,
                $expUnidad AS unidad, CAST($cantidad AS decimal(15,4)) AS cantidad_documento
            FROM [PRODIN].[softland].[iw_gmovi] m
            LEFT JOIN [PRODIN].[softland].[iw_tprod] p ON p.CodProd=m.CodProd
            WHERE m.Tipo=? AND m.NroInt=? AND ($cantidad>0 OR $cantidad IS NULL) ORDER BY m.$linea", [$tipoErp, $doc['nroint_origen']]);
        return $doc;
    }
}
