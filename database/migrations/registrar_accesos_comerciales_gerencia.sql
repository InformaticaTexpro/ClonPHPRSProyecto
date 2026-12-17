-- Registrar únicamente los dos submenús que antes derivaban de Gerencia.
START TRANSACTION;

INSERT INTO menu (codigo, nombre, grupo, url, icono, orden, activo)
VALUES
  ('gerencia_ventas_vendedor', 'Ventas por Vendedor', 'Gerencia',
   '/src/modulo/gerencia/comercial/ventas-vendedor/index.html', 'chart', 3, 1),
  ('gerencia_control_muestras', 'Control de Muestras', 'Gerencia',
   '/src/modulo/gerencia/comercial/control-muestras/index.html', 'flask', 4, 1)
ON DUPLICATE KEY UPDATE codigo = menu.codigo;

-- Solo Muestras tenía autorización derivada del permiso general de Gerencia.
-- Ventas por Vendedor conserva su autorización por área, administración o permiso específico.
INSERT INTO perfil_menu (perfil_id, menu_id, activo)
SELECT origen.perfil_id, destino.id, 1
FROM perfil_menu origen
JOIN perfil p ON p.id = origen.perfil_id AND p.activo = 1
JOIN menu general ON general.id = origen.menu_id AND general.codigo = 'gerencia' AND general.activo = 1
JOIN menu destino ON destino.codigo = 'gerencia_control_muestras' AND destino.activo = 1
LEFT JOIN perfil_menu existente ON existente.perfil_id = origen.perfil_id AND existente.menu_id = destino.id
WHERE origen.activo = 1 AND existente.menu_id IS NULL;

INSERT INTO usuario_menu (usuario_id, menu_id, activo)
SELECT origen.usuario_id, destino.id, 1
FROM usuario_menu origen
JOIN usuario u ON u.id = origen.usuario_id AND u.is_active = 1
JOIN menu general ON general.id = origen.menu_id AND general.codigo = 'gerencia' AND general.activo = 1
JOIN menu destino ON destino.codigo = 'gerencia_control_muestras' AND destino.activo = 1
LEFT JOIN usuario_menu existente ON existente.usuario_id = origen.usuario_id AND existente.menu_id = destino.id
WHERE origen.activo = 1 AND existente.menu_id IS NULL;

COMMIT;
