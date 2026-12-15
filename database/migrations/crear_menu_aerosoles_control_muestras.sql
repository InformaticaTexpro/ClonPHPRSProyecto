INSERT INTO perfil (codigo, nombre, descripcion, area, es_base, activo)
VALUES ('aerosoles', 'Aerosoles', 'Perfil base de Aerosoles', 'aerosoles', 1, 1)
ON DUPLICATE KEY UPDATE nombre = VALUES(nombre), area = VALUES(area), es_base = VALUES(es_base), activo = VALUES(activo);

INSERT INTO area (codigo, nombre, descripcion, perfil_base_id, activo)
SELECT 'aerosoles', 'Aerosoles', 'Área de Aerosoles', id, 1
FROM perfil WHERE codigo = 'aerosoles'
ON DUPLICATE KEY UPDATE nombre = VALUES(nombre), perfil_base_id = VALUES(perfil_base_id), activo = VALUES(activo);

INSERT INTO menu (codigo, nombre, grupo, url, icono, orden, activo)
VALUES ('aerosoles_control_muestras', 'Control de Muestras', 'Aerosoles',
        '/src/modulo/gerencia/comercial/control-muestras/index.html', 'flask', 1, 1)
ON DUPLICATE KEY UPDATE nombre = VALUES(nombre), grupo = VALUES(grupo), url = VALUES(url),
    icono = VALUES(icono), orden = VALUES(orden), activo = VALUES(activo);

INSERT INTO perfil_menu (perfil_id, menu_id, activo)
SELECT p.id, m.id, 1
FROM perfil p JOIN menu m ON m.codigo = 'aerosoles_control_muestras'
WHERE p.codigo = 'aerosoles'
ON DUPLICATE KEY UPDATE activo = VALUES(activo);
