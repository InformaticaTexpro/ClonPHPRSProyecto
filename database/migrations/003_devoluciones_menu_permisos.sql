-- Menú único para las áreas que participan en el expediente.
START TRANSACTION;

INSERT INTO menu (codigo, nombre, grupo, url, icono, orden, activo)
SELECT 'facturacion_devoluciones', 'Devoluciones', 'Facturación',
       '/src/modulo/facturacion/devoluciones/index.html', 'receipt',
       COALESCE((SELECT base.orden + 1 FROM menu base WHERE base.codigo='facturacion'), 2), 1
ON DUPLICATE KEY UPDATE nombre=VALUES(nombre), grupo=VALUES(grupo), url=VALUES(url),
    icono=VALUES(icono), orden=VALUES(orden), activo=VALUES(activo);

INSERT INTO perfil_menu (perfil_id, menu_id, activo)
SELECT p.id, m.id, 1 FROM perfil p JOIN menu m ON m.codigo='facturacion_devoluciones'
WHERE p.activo=1 AND p.codigo IN ('facturacion','ventas','bodega','gerencia','administracion','admin','laboratorio')
ON DUPLICATE KEY UPDATE activo=VALUES(activo);

COMMIT;
