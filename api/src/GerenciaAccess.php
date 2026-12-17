<?php
declare(strict_types=1);

final class GerenciaAccess
{
    public const VENTAS_VENDEDOR = 'gerencia_ventas_vendedor';

    public static function tieneAccesoGeneral(array $actor): bool
    {
        if ((bool)($actor['is_admin'] ?? false)) {
            return true;
        }

        $area = mb_strtolower(trim((string)($actor['area'] ?? '')));
        $area = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $area) ?: $area;
        $area = preg_replace('/\s+/', '-', $area) ?? $area;
        $area = preg_replace('/[^a-z0-9-]/', '', $area) ?? $area;
        return in_array(trim($area, '-'), ['admin', 'administracion', 'gerencia'], true);
    }
}
