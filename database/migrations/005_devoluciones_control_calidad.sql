-- La medición se solicita por partida de recepción.
ALTER TABLE devolucion_recepcion_item
  ADD COLUMN IF NOT EXISTS requiere_control_calidad TINYINT(1) NOT NULL DEFAULT 0 CHECK (requiere_control_calidad IN (0, 1));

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
