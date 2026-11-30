-- Catálogos iniciales de Devoluciones. Aplicar antes del núcleo.

CREATE TABLE IF NOT EXISTS devolucion_motivo (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  codigo VARCHAR(30) NOT NULL UNIQUE,
  nombre VARCHAR(150) NOT NULL,
  descripcion VARCHAR(500) NULL,
  requiere_calidad_default TINYINT(1) NOT NULL DEFAULT 0 CHECK (requiere_calidad_default IN (0, 1)),
  activo TINYINT(1) NOT NULL DEFAULT 1 CHECK (activo IN (0, 1)),
  orden INT UNSIGNED NOT NULL DEFAULT 0,
  creado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  actualizado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY (activo, orden)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT INTO devolucion_motivo (codigo, nombre, requiere_calidad_default, orden) VALUES
  ('DEV01', 'Producto no corresponde', 0, 10),
  ('DEV02', 'Error administrativo', 0, 20),
  ('DEV03', 'Cliente desiste de compra', 0, 30),
  ('DEV04', 'Cantidad no corresponde', 0, 40),
  ('DEV05', 'Error en lo solicitado', 0, 50),
  ('DEV06', 'Producto en mal estado', 1, 60)
ON DUPLICATE KEY UPDATE nombre=VALUES(nombre), requiere_calidad_default=VALUES(requiere_calidad_default), orden=VALUES(orden);

CREATE TABLE IF NOT EXISTS devolucion_origen_responsabilidad (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  codigo VARCHAR(30) NOT NULL UNIQUE,
  nombre VARCHAR(150) NOT NULL,
  descripcion VARCHAR(500) NULL,
  activo TINYINT(1) NOT NULL DEFAULT 1 CHECK (activo IN (0, 1)),
  orden INT UNSIGNED NOT NULL DEFAULT 0,
  creado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  actualizado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY (activo, orden)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT INTO devolucion_origen_responsabilidad (codigo, nombre, orden) VALUES
  ('TEXPRO', 'Texpro', 10),
  ('CLIENTE', 'Cliente', 20),
  ('TRANSPORTE', 'Transporte', 30),
  ('NO_DETERMINADO', 'No determinado', 40)
ON DUPLICATE KEY UPDATE nombre=VALUES(nombre), orden=VALUES(orden);

CREATE TABLE IF NOT EXISTS devolucion_resolucion_tipo (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  codigo VARCHAR(30) NOT NULL UNIQUE,
  nombre VARCHAR(150) NOT NULL,
  descripcion VARCHAR(500) NULL,
  requiere_documento TINYINT(1) NOT NULL DEFAULT 0 CHECK (requiere_documento IN (0, 1)),
  aplica_factura TINYINT(1) NOT NULL DEFAULT 1 CHECK (aplica_factura IN (0, 1)),
  aplica_guia TINYINT(1) NOT NULL DEFAULT 1 CHECK (aplica_guia IN (0, 1)),
  activo TINYINT(1) NOT NULL DEFAULT 1 CHECK (activo IN (0, 1)),
  orden INT UNSIGNED NOT NULL DEFAULT 0,
  creado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  actualizado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY (activo, orden)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT INTO devolucion_resolucion_tipo (codigo, nombre, requiere_documento, aplica_factura, aplica_guia, orden) VALUES
  ('NOTA_CREDITO', 'Nota de crédito', 1, 1, 0, 10),
  ('ANULAR_GUIA', 'Anulación de guía', 0, 0, 1, 20),
  ('REENVIO', 'Reenvío', 1, 1, 1, 30),
  ('SIN_MODIFICACION', 'Sin modificación', 0, 1, 1, 40),
  ('OTRA', 'Otra resolución', 0, 1, 1, 50)
ON DUPLICATE KEY UPDATE nombre=VALUES(nombre), requiere_documento=VALUES(requiere_documento), aplica_factura=VALUES(aplica_factura), aplica_guia=VALUES(aplica_guia), orden=VALUES(orden);

CREATE TABLE IF NOT EXISTS devolucion_destino_fisico (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  codigo VARCHAR(30) NOT NULL UNIQUE,
  nombre VARCHAR(150) NOT NULL,
  descripcion VARCHAR(500) NULL,
  bloquea_venta TINYINT(1) NOT NULL DEFAULT 0 CHECK (bloquea_venta IN (0, 1)),
  requiere_calidad TINYINT(1) NOT NULL DEFAULT 0 CHECK (requiere_calidad IN (0, 1)),
  activo TINYINT(1) NOT NULL DEFAULT 1 CHECK (activo IN (0, 1)),
  orden INT UNSIGNED NOT NULL DEFAULT 0,
  creado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  actualizado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY (activo, orden)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT INTO devolucion_destino_fisico (codigo, nombre, bloquea_venta, requiere_calidad, orden) VALUES
  ('BOD102', 'Bodega 102', 0, 0, 10),
  ('PNC', 'Producto No Conforme', 1, 1, 20),
  ('REPROCESO', 'Reproceso', 1, 1, 30),
  ('DISPOSICION', 'Disposición', 1, 1, 40),
  ('OTRO', 'Otro destino', 1, 0, 50)
ON DUPLICATE KEY UPDATE nombre=VALUES(nombre), bloquea_venta=VALUES(bloquea_venta), requiere_calidad=VALUES(requiere_calidad), orden=VALUES(orden);
