-- Aplicar después de los catálogos y de 002. Alternativa aditiva a 003, 004 y 005.
-- La comprobación de la columna funciona en MySQL y MariaDB.
SET @dev_calidad_ddl = IF(EXISTS (
    SELECT 1 FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='devolucion_recepcion_item'
      AND COLUMN_NAME='requiere_control_calidad'
), 'DO 0',
   'ALTER TABLE devolucion_recepcion_item ADD COLUMN requiere_control_calidad TINYINT(1) NOT NULL DEFAULT 0 CHECK (requiere_control_calidad IN (0, 1))');
PREPARE dev_calidad FROM @dev_calidad_ddl;
EXECUTE dev_calidad;
DEALLOCATE PREPARE dev_calidad;

-- Los dictámenes registran cobertura documental y cantidad física por separado.
-- Recepción nula identifica únicamente evaluaciones históricas anteriores a este modelo.
CREATE TABLE IF NOT EXISTS devolucion_calidad_evaluacion (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  devolucion_item_id BIGINT UNSIGNED NOT NULL,
  recepcion_item_id BIGINT UNSIGNED NULL,
  cantidad_documental_controlada DECIMAL(15,4) NOT NULL CHECK (cantidad_documental_controlada > 0),
  cantidad_efectiva DECIMAL(15,4) NOT NULL CHECK (cantidad_efectiva >= 0),
  resultado ENUM('CONFORME','NO_CONFORME','OBSERVADO') NOT NULL,
  fecha_evaluacion DATE NOT NULL,
  registrado_por_usuario_id BIGINT NOT NULL,
  dictamen TEXT NOT NULL CHECK (CHAR_LENGTH(TRIM(dictamen)) > 0),
  creado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_dev_calidad_item (devolucion_item_id, id),
  KEY idx_dev_calidad_recepcion (recepcion_item_id, id),
  KEY idx_dev_calidad_usuario (registrado_por_usuario_id),
  CONSTRAINT fk_dev_calidad_item FOREIGN KEY (devolucion_item_id) REFERENCES devolucion_item(id),
  CONSTRAINT fk_dev_calidad_recepcion FOREIGN KEY (recepcion_item_id) REFERENCES devolucion_recepcion_item(id),
  CONSTRAINT fk_dev_calidad_usuario FOREIGN KEY (registrado_por_usuario_id) REFERENCES usuario(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

START TRANSACTION;

INSERT INTO menu (codigo, nombre, grupo, url, icono, orden, activo)
SELECT a.codigo, 'Devoluciones', a.grupo, a.url, 'receipt',
       COALESCE((SELECT MAX(m.orden) + 1 FROM menu m WHERE m.grupo=a.grupo), 1), 1
FROM (
    SELECT 'facturacion_devoluciones' AS codigo, 'Facturación' AS grupo, '/src/modulo/facturacion/devoluciones/index.html' AS url
    UNION ALL SELECT 'ventas_devoluciones', 'Ventas', '/src/modulo/ventas/devoluciones/index.html'
    UNION ALL SELECT 'bodega_devoluciones', 'Bodega', '/src/modulo/bodega/devoluciones/index.html'
    UNION ALL SELECT 'laboratorio_devoluciones', 'Laboratorio', '/src/modulo/laboratorio/devoluciones/index.html'
) AS a
WHERE NOT EXISTS (SELECT 1 FROM menu m WHERE m.codigo=a.codigo OR m.url=a.url);

INSERT INTO perfil_menu (perfil_id, menu_id, activo)
SELECT p.id, m.id, 1
FROM perfil p
JOIN menu m ON (m.codigo='facturacion_devoluciones' AND p.codigo IN ('facturacion','gerencia','administracion','admin'))
            OR (p.codigo IN ('ventas','bodega','laboratorio') AND m.codigo=CONCAT(p.codigo,'_devoluciones'))
WHERE p.activo=1
  AND NOT EXISTS (SELECT 1 FROM perfil_menu pm WHERE pm.perfil_id=p.id AND pm.menu_id=m.id);

COMMIT;
