-- Accesos al mismo expediente desde los módulos que lo gestionan.
START TRANSACTION;

INSERT INTO menu (codigo, nombre, grupo, url, icono, orden, activo)
SELECT a.codigo, 'Devoluciones', a.grupo, a.url, 'receipt',
       COALESCE((SELECT MAX(m.orden) + 1 FROM menu m WHERE m.grupo=a.grupo AND m.codigo<>a.codigo), 1), 1
FROM (
    SELECT 'ventas_devoluciones' AS codigo, 'Ventas' AS grupo, '/src/modulo/ventas/devoluciones/index.html' AS url
    UNION ALL SELECT 'bodega_devoluciones', 'Bodega', '/src/modulo/bodega/devoluciones/index.html'
    UNION ALL SELECT 'laboratorio_devoluciones', 'Laboratorio', '/src/modulo/laboratorio/devoluciones/index.html'
) a
ON DUPLICATE KEY UPDATE nombre=VALUES(nombre), grupo=VALUES(grupo), url=VALUES(url),
    icono=VALUES(icono), orden=VALUES(orden), activo=VALUES(activo);

INSERT INTO perfil_menu (perfil_id, menu_id, activo)
SELECT p.id, m.id, 1 FROM perfil p
JOIN menu m ON (m.codigo='facturacion_devoluciones' AND p.codigo IN ('facturacion','gerencia','administracion','admin'))
            OR (p.codigo IN ('ventas','bodega','laboratorio') AND m.codigo=CONCAT(p.codigo,'_devoluciones'))
WHERE p.activo=1
ON DUPLICATE KEY UPDATE activo=VALUES(activo);

DELETE pm FROM perfil_menu pm
JOIN perfil p ON p.id=pm.perfil_id
JOIN menu m ON m.id=pm.menu_id
WHERE m.codigo='facturacion_devoluciones' AND p.codigo IN ('ventas','bodega','laboratorio');

COMMIT;
