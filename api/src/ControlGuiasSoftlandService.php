<?php
declare(strict_types=1);

final class ControlGuiasSoftlandUnavailable extends RuntimeException {}

final class ControlGuiasSoftlandService
{
    public function __construct(private Database $db) {}

    public function listar(string $desde, string $limite): array
    {
        try {
            $stmt = $this->db->softland()->prepare("SELECT g.Folio AS folio,
    CONVERT(varchar(10), g.Fecha, 23) AS fecha, g.Estado AS estado, g.SubTotal AS monto
FROM [PRODIN].[softland].[iw_gsaen] g
WHERE LTRIM(RTRIM(g.Tipo)) = 'S'
  AND g.Fecha >= ? AND g.Fecha < ?
  AND EXISTS (
      SELECT 1 FROM [PRODIN].[softland].[dte_doccab] d
      WHERE d.Folio = g.Folio AND d.TipoDTE = 52
        AND CAST(d.FchEmis AS date) = CAST(g.Fecha AS date)
  )
ORDER BY g.Folio ASC");
            $stmt->execute([$desde, $limite]);
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (RuntimeException $error) {
            throw new ControlGuiasSoftlandUnavailable(
                'No fue posible consultar Softland. El control no puede ejecutarse porque falta una de las fuentes.', 503, $error
            );
        }
    }
}
