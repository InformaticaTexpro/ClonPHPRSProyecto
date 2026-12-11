INSERT INTO menu (codigo, nombre, grupo, url, icono, orden, activo)
VALUES ('ventas_notas_venta', 'Notas de Venta', 'Ventas', '/src/modulo/ventas/notas-venta/index.html', 'receipt', 9, 1)
ON DUPLICATE KEY UPDATE nombre=VALUES(nombre), grupo=VALUES(grupo), url=VALUES(url),
    icono=VALUES(icono), orden=VALUES(orden), activo=VALUES(activo);

UPDATE menu SET orden=10 WHERE codigo='ventas_devoluciones' AND orden<=9;

INSERT INTO perfil_menu (perfil_id, menu_id, activo)
SELECT p.id, m.id, 1
FROM perfil p
JOIN menu m ON m.codigo='ventas_notas_venta'
WHERE p.codigo IN ('ventas','gerencia','administracion','admin')
ON DUPLICATE KEY UPDATE activo=VALUES(activo);
