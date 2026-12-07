<?php
declare(strict_types=1);
require_once __DIR__ . '/VentasPropiasAccess.php';

final class ClienteProspectosAccess
{
    public static function exigirModuloDisponible(array $user): void
    {
        if (VentasPropiasAccess::esJefatura($user)) {
            throw new RuntimeException('Solicitudes C&P no está habilitado para Jefatura Comercial.', 403);
        }
    }

    public static function authorize(array $user, string $level): int
    {
        $id = (int)($user['sub'] ?? $user['id'] ?? 0);
        if ($id <= 0) throw new RuntimeException('Sesión requerida.', 401);
        self::exigirModuloDisponible($user);

        if ($level === 'admin' || $level === 'gestion') {
            $profiles = array_map(static fn($profile) => strtolower((string)(is_array($profile) ? ($profile['codigo'] ?? '') : $profile)), $user['perfiles'] ?? []);
            if (!empty($user['is_admin']) || array_intersect($profiles, ['administracion', 'admin'])) return $id;
        }

        if ($level !== 'admin') {
            // require_current_user() reconstruye los menús activos de perfil_menu y usuario_menu.
            $code = $level === 'gestion' ? 'cobranza_clientes_prospectos' : 'ventas_clientes_prospectos';
            foreach ($user['menus'] ?? [] as $menu) {
                if (($menu['codigo'] ?? '') === $code && (!isset($menu['activo']) || $menu['activo'])) return $id;
            }
        }

        throw new RuntimeException('No tiene permiso para esta operación.', 403);
    }
}
