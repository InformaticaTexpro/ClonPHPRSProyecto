<?php
declare(strict_types=1);

final class ControlMuestrasAccess
{
    public const PATH = '/comercial/control-muestras';
    private const URL = '/src/modulo/gerencia/comercial/control-muestras/index.html';
    private const GERENCIA = 'gerencia_control_muestras';
    private const ALIAS = [
        self::GERENCIA => true,
        'facturacion_control_muestras' => false,
        'aerosoles_control_muestras' => false,
    ];

    public static function resolver(Database $db, array $usuario, mixed $origen): array
    {
        if ((int)($usuario['is_admin'] ?? 0) === 1) {
            return ['vistaBase'=>true, 'detalleComercial'=>true];
        }
        $accesos = [];
        $gerencia = false;
        foreach (array_merge($usuario['menus'] ?? [], $usuario['menus_directos'] ?? []) as $menu) {
            if (!(bool)($menu['activo'] ?? true)) continue;
            $codigo = strtolower(trim((string)($menu['codigo'] ?? '')));
            $gerencia = $gerencia || $codigo === 'gerencia';
            if (array_key_exists($codigo, self::ALIAS) || ($codigo !== '' && ($menu['url'] ?? '') === self::URL)) {
                $accesos[$codigo] = self::ALIAS[$codigo] ?? false;
            }
        }
        if ($gerencia && !isset($accesos[self::GERENCIA])
            && !$db->fetchOne('SELECT id FROM menu WHERE codigo = ? AND activo = 1', [self::GERENCIA])) {
            $accesos[self::GERENCIA] = true;
        }
        if (!$accesos || ($origen !== null && (!is_string($origen) || !array_key_exists($origen, $accesos)))) {
            throw new RuntimeException('Sin permiso para acceder a Control de Muestras.', 403);
        }
        return ['vistaBase'=>true, 'detalleComercial'=>$origen === null ? in_array(true, $accesos, true) : $accesos[$origen]];
    }
}
