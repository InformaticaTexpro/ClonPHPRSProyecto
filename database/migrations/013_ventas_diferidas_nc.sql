ALTER TABLE venta_reconocimiento_diferido
    MODIFY estado ENUM('PENDIENTE','ACTIVADA','CANCELADA_NC') NOT NULL DEFAULT 'PENDIENTE';

CREATE TABLE IF NOT EXISTS venta_diferida_liquidacion_nc (
    venta_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    saldo DECIMAL(18,4) NOT NULL,
    lineas_json JSON NOT NULL,
    notas_json JSON NOT NULL,
    sin_desglose DECIMAL(18,4) NOT NULL DEFAULT 0,
    decidido_por BIGINT NOT NULL,
    decidido_en DATETIME NOT NULL,
    CONSTRAINT fk_venta_diferida_liquidacion FOREIGN KEY (venta_id) REFERENCES venta_reconocimiento_diferido(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
