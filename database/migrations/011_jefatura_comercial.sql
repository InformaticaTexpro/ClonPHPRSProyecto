CREATE TABLE IF NOT EXISTS jefatura_comercial_supervision (
    id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    supervisor_usuario_id BIGINT NOT NULL,
    vendedor_usuario_id BIGINT NOT NULL,
    activo TINYINT(1) NOT NULL DEFAULT 1,
    creado_por BIGINT NULL,
    creado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    actualizado_por BIGINT NULL,
    actualizado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_jefatura_equipo (supervisor_usuario_id, vendedor_usuario_id),
    KEY idx_jefatura_supervisor_activo (supervisor_usuario_id, activo),
    KEY idx_jefatura_vendedor_activo (vendedor_usuario_id, activo),
    CONSTRAINT fk_jefatura_supervisor FOREIGN KEY (supervisor_usuario_id) REFERENCES usuario(id),
    CONSTRAINT fk_jefatura_vendedor FOREIGN KEY (vendedor_usuario_id) REFERENCES usuario(id),
    CONSTRAINT fk_jefatura_creador FOREIGN KEY (creado_por) REFERENCES usuario(id) ON DELETE SET NULL,
    CONSTRAINT fk_jefatura_actualizador FOREIGN KEY (actualizado_por) REFERENCES usuario(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

START TRANSACTION;
INSERT INTO area (codigo,nombre,descripcion,activo)
VALUES ('jefatura_comercial','Jefatura Comercial','Supervisión comercial de vendedores asignados',1)
ON DUPLICATE KEY UPDATE nombre=VALUES(nombre), descripcion=VALUES(descripcion), activo=VALUES(activo);

INSERT INTO perfil (codigo,nombre,descripcion,es_base,activo)
VALUES ('jefe_comercial','Jefe Comercial','Supervisión comercial de vendedores asignados',0,1)
ON DUPLICATE KEY UPDATE nombre=VALUES(nombre), descripcion=VALUES(descripcion),
    es_base=VALUES(es_base), activo=VALUES(activo);

INSERT INTO menu (codigo,nombre,url,icono,grupo,orden,activo)
VALUES
    ('jefatura_comercial','Dashboard Comercial','/src/modulo/jefatura-comercial/dashboard/index.html','dashboard','Jefatura Comercial',1,1),
    ('jefatura_comercial_ventas_vendedor','Ventas por Vendedor','/src/modulo/jefatura-comercial/ventas-vendedor/index.html','chart','Jefatura Comercial',2,1),
    ('jefatura_comercial_historial','Historial Cliente','/src/modulo/jefatura-comercial/historial/index.html','users','Jefatura Comercial',3,1)
ON DUPLICATE KEY UPDATE nombre=VALUES(nombre), grupo=VALUES(grupo), url=VALUES(url),
    icono=VALUES(icono), orden=VALUES(orden), activo=VALUES(activo);

INSERT INTO perfil_menu (perfil_id,menu_id,activo)
SELECT p.id,m.id,1 FROM perfil p CROSS JOIN menu m
WHERE p.codigo='jefe_comercial' AND m.codigo IN ('jefatura_comercial','jefatura_comercial_ventas_vendedor','jefatura_comercial_historial')
ON DUPLICATE KEY UPDATE activo=VALUES(activo);
COMMIT;
