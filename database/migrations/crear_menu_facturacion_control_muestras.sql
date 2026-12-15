INSERT INTO menu (codigo, nombre, grupo, url, icono, orden, activo)
SELECT 'facturacion_control_muestras', 'Control de Muestras', 'Facturación',
       '/src/modulo/gerencia/comercial/control-muestras/index.html', 'flask',
       COALESCE((SELECT orden FROM menu WHERE codigo = 'facturacion'), 1), 1
ON DUPLICATE KEY UPDATE
  nombre = VALUES(nombre), grupo = VALUES(grupo), url = VALUES(url),
  icono = VALUES(icono), orden = VALUES(orden), activo = VALUES(activo);

INSERT INTO menu (codigo, nombre, grupo, url, icono, orden, activo)
SELECT 'facturacion_devoluciones', 'Devoluciones', 'Facturación',
       '/src/modulo/facturacion/devoluciones/index.html', 'receipt',
       COALESCE((SELECT orden + 1 FROM menu WHERE codigo = 'facturacion'), 2), 1
ON DUPLICATE KEY UPDATE
  nombre = VALUES(nombre), grupo = VALUES(grupo), url = VALUES(url),
  icono = VALUES(icono), orden = VALUES(orden), activo = VALUES(activo);

INSERT INTO perfil_menu (perfil_id, menu_id, activo)
SELECT p.id, m.id, 1
FROM perfil p
JOIN menu m ON m.codigo = 'facturacion_control_muestras'
WHERE p.codigo IN ('facturacion', 'administracion', 'admin')
ON DUPLICATE KEY UPDATE activo = VALUES(activo);
