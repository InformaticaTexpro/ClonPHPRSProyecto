CREATE TABLE IF NOT EXISTS control_guia_sii_carga (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    anio SMALLINT UNSIGNED NOT NULL,
    mes TINYINT UNSIGNED NOT NULL,
    fecha_captura DATE NOT NULL,
    usuario_id BIGINT NOT NULL,
    nombre_archivo VARCHAR(255) NOT NULL,
    hash_archivo CHAR(64) NOT NULL,
    cantidad_registros INT UNSIGNED NOT NULL,
    vigente TINYINT(1) NOT NULL DEFAULT 1,
    periodo_vigente INT AS (CASE WHEN vigente = 1 THEN anio * 100 + mes END) STORED,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_control_guia_vigente (periodo_vigente),
    UNIQUE KEY uq_control_guia_archivo (anio, mes, hash_archivo),
    CONSTRAINT fk_control_guia_usuario FOREIGN KEY (usuario_id) REFERENCES usuario(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS control_guia_sii_detalle (
    carga_id BIGINT UNSIGNED NOT NULL,
    folio BIGINT UNSIGNED NOT NULL,
    fecha_documento DATE NOT NULL,
    monto_neto BIGINT NOT NULL,
    anulada TINYINT(1) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (carga_id, folio),
    KEY idx_control_guia_fecha (carga_id, fecha_documento),
    CONSTRAINT fk_control_guia_carga FOREIGN KEY (carga_id) REFERENCES control_guia_sii_carga(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO menu (codigo, nombre, grupo, url, icono, orden, activo)
VALUES ('facturacion_control_guias','Control de Guías','Facturación',
        '/src/modulo/facturacion/control-guias/index.html','receipt',3,1)
ON DUPLICATE KEY UPDATE nombre=VALUES(nombre), grupo=VALUES(grupo), url=VALUES(url), icono=VALUES(icono), orden=VALUES(orden), activo=VALUES(activo);

INSERT INTO perfil_menu (perfil_id, menu_id, activo)
SELECT p.id, m.id, 1 FROM perfil p
JOIN menu m ON m.codigo='facturacion_control_guias'
WHERE p.codigo IN ('facturacion','administracion','admin')
ON DUPLICATE KEY UPDATE activo=VALUES(activo);
