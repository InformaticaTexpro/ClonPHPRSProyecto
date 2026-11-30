-- Alternativa aditiva a 001. Crea los catálogos ausentes y conserva cada código existente.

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

INSERT INTO devolucion_motivo (codigo, nombre, requiere_calidad_default, orden)
SELECT codigo, nombre, requiere_calidad_default, orden
FROM (
  SELECT 'DEV01' AS codigo, 'Producto no corresponde' AS nombre, 0 AS requiere_calidad_default, 10 AS orden
  UNION ALL SELECT 'DEV02', 'Error administrativo', 0, 20
  UNION ALL SELECT 'DEV03', 'Cliente desiste de compra', 0, 30
  UNION ALL SELECT 'DEV04', 'Cantidad no corresponde', 0, 40
  UNION ALL SELECT 'DEV05', 'Error en lo solicitado', 0, 50
  UNION ALL SELECT 'DEV06', 'Producto en mal estado', 1, 60
) AS semilla
WHERE NOT EXISTS (SELECT 1 FROM devolucion_motivo existente WHERE existente.codigo=semilla.codigo);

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

INSERT INTO devolucion_origen_responsabilidad (codigo, nombre, orden)
SELECT codigo, nombre, orden
FROM (
  SELECT 'TEXPRO' AS codigo, 'Texpro' AS nombre, 10 AS orden
  UNION ALL SELECT 'CLIENTE', 'Cliente', 20
  UNION ALL SELECT 'TRANSPORTE', 'Transporte', 30
  UNION ALL SELECT 'NO_DETERMINADO', 'No determinado', 40
) AS semilla
WHERE NOT EXISTS (SELECT 1 FROM devolucion_origen_responsabilidad existente WHERE existente.codigo=semilla.codigo);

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

INSERT INTO devolucion_resolucion_tipo (codigo, nombre, requiere_documento, aplica_factura, aplica_guia, orden)
SELECT codigo, nombre, requiere_documento, aplica_factura, aplica_guia, orden
FROM (
  SELECT 'NOTA_CREDITO' AS codigo, 'Nota de crédito' AS nombre, 1 AS requiere_documento, 1 AS aplica_factura, 0 AS aplica_guia, 10 AS orden
  UNION ALL SELECT 'ANULAR_GUIA', 'Anulación de guía', 0, 0, 1, 20
  UNION ALL SELECT 'REENVIO', 'Reenvío', 1, 1, 1, 30
  UNION ALL SELECT 'SIN_MODIFICACION', 'Sin modificación', 0, 1, 1, 40
  UNION ALL SELECT 'OTRA', 'Otra resolución', 0, 1, 1, 50
) AS semilla
WHERE NOT EXISTS (SELECT 1 FROM devolucion_resolucion_tipo existente WHERE existente.codigo=semilla.codigo);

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

INSERT INTO devolucion_destino_fisico (codigo, nombre, bloquea_venta, requiere_calidad, orden)
SELECT codigo, nombre, bloquea_venta, requiere_calidad, orden
FROM (
  SELECT 'BOD102' AS codigo, 'Bodega 102' AS nombre, 0 AS bloquea_venta, 0 AS requiere_calidad, 10 AS orden
  UNION ALL SELECT 'PNC', 'Producto No Conforme', 1, 1, 20
  UNION ALL SELECT 'REPROCESO', 'Reproceso', 1, 1, 30
  UNION ALL SELECT 'DISPOSICION', 'Disposición', 1, 1, 40
  UNION ALL SELECT 'OTRO', 'Otro destino', 1, 0, 50
) AS semilla
WHERE NOT EXISTS (SELECT 1 FROM devolucion_destino_fisico existente WHERE existente.codigo=semilla.codigo);
