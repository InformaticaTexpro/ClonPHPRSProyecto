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
        $loopback = ['localhost', '127.0.0.1', '::1'];
        $frontend = parse_url((string)env('FRONTEND_URL', ''));
        return env('APP_ENV') === 'local'
            && env('NODE_ENV') === 'development'
            && in_array(strtolower((string)env('DB_HOST', '')), $loopback, true)
            && in_array($frontend['scheme'] ?? '', ['http', 'https'], true)
            && in_array(strtolower(trim($frontend['host'] ?? '', '[]')), $loopback, true);
    }

    public static function esMenu(array $menu): bool
    {
        return str_ends_with(strtolower((string)($menu['codigo'] ?? '')), '_devoluciones')
            || preg_match('#/src/modulo/[^/]+/devoluciones(?:/|$)#i', (string)($menu['url'] ?? '')) === 1;
    }
}
