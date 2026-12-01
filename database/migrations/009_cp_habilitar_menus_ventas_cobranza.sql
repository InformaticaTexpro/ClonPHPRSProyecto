-- Politica vigente de acceso C&P en produccion.
-- Activa exclusivamente:
--   Ventas    -> ventas_clientes_prospectos
--   Cobranzas -> cobranza_clientes_prospectos
-- No modifica los cruces ni los permisos de Administracion/Admin.

INSERT INTO perfil_menu (perfil_id, menu_id, activo)
SELECT p.id, m.id, 1
FROM perfil p
JOIN menu m
WHERE
    (p.codigo = 'ventas'   AND m.codigo = 'ventas_clientes_prospectos')
 OR (p.codigo = 'cobranza' AND m.codigo = 'cobranza_clientes_prospectos')
ON DUPLICATE KEY UPDATE activo = VALUES(activo);