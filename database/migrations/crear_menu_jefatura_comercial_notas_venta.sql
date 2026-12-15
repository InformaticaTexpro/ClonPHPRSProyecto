INSERT INTO menu (codigo, nombre, grupo, url, icono, orden, activo)
VALUES ('jefatura_comercial_notas_venta', 'Notas de Ventas', 'Jefatura Comercial',
        '/src/modulo/jefatura-comercial/notas-venta/index.php', 'receipt', 5, 1)
ON DUPLICATE KEY UPDATE nombre=VALUES(nombre), grupo=VALUES(grupo), url=VALUES(url),
    icono=VALUES(icono), orden=VALUES(orden), activo=VALUES(activo);

INSERT INTO perfil_menu (perfil_id, menu_id, activo)
SELECT p.id, m.id, 1 FROM perfil p
JOIN menu m ON m.codigo='jefatura_comercial_notas_venta'
WHERE p.codigo='jefe_comercial'
ON DUPLICATE KEY UPDATE activo=VALUES(activo);
