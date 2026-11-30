<?php
declare(strict_types=1);

final class DevolucionesAccess
{
    public static function permite(array $actor): bool
    {
        $config = strtolower(trim((string)env('DEVOLUCIONES_ALLOWED_PROFILES', '')));
        if ($config === '' || !empty($actor['is_admin'])) return true;

        $permitidos = array_map('trim', explode(',', $config));
        foreach ($actor['perfiles'] ?? [] as $perfil) {
            $codigo = strtolower(trim((string)($perfil['codigo'] ?? '')));
            if ($codigo !== '' && ($perfil['activo'] ?? true) && in_array($codigo, $permitidos, true)) return true;
        }
        return false;
    }

    public static function esMenu(array $menu): bool
    {
        return str_ends_with(strtolower((string)($menu['codigo'] ?? '')), '_devoluciones')
            || preg_match('#/src/modulo/[^/]+/devoluciones(?:/|$)#i', (string)($menu['url'] ?? '')) === 1;
    }
}
