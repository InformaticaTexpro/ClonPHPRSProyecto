CREATE TABLE IF NOT EXISTS venta_reconocimiento_diferido (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    tipo CHAR(1) NOT NULL,
    nroint BIGINT NOT NULL,
    folio BIGINT NOT NULL,
    fecha_original DATE NOT NULL,
    codaux VARCHAR(30) NOT NULL,
    rut_cliente VARCHAR(30) NOT NULL DEFAULT '',
    cliente VARCHAR(255) NOT NULL,
    vendedor_codigo VARCHAR(30) NOT NULL,
    vendedor_nombre VARCHAR(255) NOT NULL,
    monto DECIMAL(18,4) NOT NULL,
    lineas_json JSON NOT NULL,
    compartidas_json JSON NOT NULL,
    clasificaciones_json JSON NOT NULL,
    estado ENUM('PENDIENTE','ACTIVADA') NOT NULL DEFAULT 'PENDIENTE',
    motivo VARCHAR(1000) NOT NULL,
    creado_por BIGINT NOT NULL,
    creado_en DATETIME NOT NULL,
    activado_por BIGINT NULL,
    activado_en DATETIME NULL,
    UNIQUE KEY uq_venta_diferida_documento (tipo, nroint),
    KEY idx_venta_diferida_folio (folio),
    KEY idx_venta_diferida_fecha (fecha_original),
    KEY idx_venta_diferida_activacion (estado, activado_en)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO menu (codigo,nombre,url,icono,grupo,orden,activo)
VALUES ('rrhh_ventas_diferidas','Ventas Diferidas','/src/modulo/rrhh/ventas-diferidas/index.php','receipt','RRHH',8,1)
ON DUPLICATE KEY UPDATE nombre=VALUES(nombre),url=VALUES(url),icono=VALUES(icono),grupo=VALUES(grupo),orden=VALUES(orden),activo=VALUES(activo);

INSERT INTO perfil_menu (perfil_id,menu_id,activo)
SELECT p.id,m.id,1 FROM perfil p JOIN menu m ON m.codigo='rrhh_ventas_diferidas'
WHERE p.codigo='rrhh'
ON DUPLICATE KEY UPDATE activo=VALUES(activo);
