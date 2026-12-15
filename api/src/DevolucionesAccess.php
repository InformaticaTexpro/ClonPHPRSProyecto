<?php
declare(strict_types=1);

final class DevolucionesAccess
{
    public static function esAreaFacturacion(array $actor): bool
    {
        return in_array(mb_strtolower(trim((string)($actor['area'] ?? ''))), ['facturacion', 'facturación'], true);
    }

    public static function habilitada(): bool
    {
        return false;
    }

    public static function esMenu(array $menu): bool
    {
        return str_ends_with(strtolower((string)($menu['codigo'] ?? '')), '_devoluciones')
            || preg_match('#/src/modulo/[^/]+/devoluciones(?:/|$)#i', (string)($menu['url'] ?? '')) === 1;
    }
}
