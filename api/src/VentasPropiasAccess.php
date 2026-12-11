<?php
declare(strict_types=1);

final class VentasPropiasAccess
{
    public const DASHBOARD = 'ventas_dashboard';
    public const ASIGNADAS = 'ventas_asignadas';
    public const HISTORIAL = 'historial_cliente';
    public const SOLICITUDES = 'ventas_clientes_prospectos';
    public const COTIZACIONES = 'ventas_cotizaciones';
    public const NOTAS_VENTA = 'ventas_notas_venta';
    public const DEVOLUCIONES = 'ventas_devoluciones';

    private static array $scope = [];

    public static function esJefatura(array $actor): bool
    {
        $area = preg_replace('/[^a-z]+/', '_', strtolower(trim((string)($actor['area'] ?? ''))));
        if ($area === 'jefatura_comercial') return true;
        foreach ($actor['perfiles'] ?? [] as $profile) {
            if (in_array($profile['codigo'] ?? '', ['jefe_comercial','jefatura_comercial'], true) && ($profile['activo'] ?? true)) return true;
        }
        return false;
    }

    public static function relacionesPropias(array $actor): array
    {
        return array_values(array_filter($actor['vendedores'] ?? [], static fn(array $row): bool =>
            trim((string)($row['cod_vendedor'] ?? '')) !== '' && in_array(strtoupper(trim((string)($row['tipo'] ?? ''))), ['P','C'], true)));
    }

    public static function tieneCodigoPrincipal(array $actor): bool
    {
        foreach (self::relacionesPropias($actor) as $row) {
            if (strtoupper(trim((string)$row['tipo'])) === 'P') return true;
        }
        return false;
    }

    public static function tienePermisoVentas(array $actor, ?array $permisos = null): bool
    {
        $jefatura = self::esJefatura($actor);
        foreach (array_merge($actor['menus'] ?? [], $actor['menus_directos'] ?? []) as $menu) {
            if (!($menu['activo'] ?? true)) continue;
            $codigo = $menu['codigo'] ?? '';
            if ($jefatura && $codigo === self::SOLICITUDES) continue;
            if ($permisos === null ? self::esMenuVentas($menu) : in_array($codigo, $permisos, true)) return true;
        }
        return false;
    }

    public static function ventasHabilitadas(array $actor, ?array $permisos = null): bool
    {
        return self::tieneCodigoPrincipal($actor) && self::tienePermisoVentas($actor, $permisos);
    }

    public static function esMenuVentas(array $menu): bool
    {
        return str_starts_with((string)($menu['url'] ?? ''), '/src/modulo/ventas/')
            || str_starts_with((string)($menu['codigo'] ?? ''), 'ventas_')
            || in_array($menu['codigo'] ?? '', ['historial_cliente','ventas'], true)
            || strcasecmp(trim((string)($menu['grupo'] ?? '')), 'ventas') === 0;
    }

    public static function ajustarActor(array $actor): array
    {
        if (!self::esJefatura($actor)) return $actor;
        $actor['vendedores'] = self::relacionesPropias($actor);
        if (self::ventasHabilitadas($actor)) return $actor;
        foreach (['menus','menus_directos'] as $key) {
            $actor[$key] = array_values(array_filter($actor[$key] ?? [], static fn(array $menu): bool => !self::esMenuVentas($menu)));
        }
        $actor['perfiles'] = array_values(array_filter($actor['perfiles'] ?? [],
            static fn(array $profile): bool => ($profile['codigo'] ?? '') !== 'ventas'));
        return $actor;
    }

    public static function autorizar(array $actor, array $permisos): array
    {
        if (!self::esJefatura($actor)) return $actor;
        $id = (int)($actor['sub'] ?? $actor['id'] ?? 0);
        unset(self::$scope[$id]);
        if (!self::ventasHabilitadas($actor, $permisos)) throw new RuntimeException('Sin acceso a Ventas propias.', 403);
        $actor['vendedores'] = self::$scope[$id] = self::relacionesPropias($actor);
        return $actor;
    }

    public static function scope(int $userId): ?array
    {
        return self::$scope[$userId] ?? null;
    }
}
