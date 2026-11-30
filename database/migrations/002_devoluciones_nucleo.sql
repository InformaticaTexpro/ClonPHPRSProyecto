-- Núcleo de Devoluciones. Requiere los catálogos de 001 y usuario.id BIGINT signed.

CREATE TABLE IF NOT EXISTS devolucion_correlativo (
  anio SMALLINT UNSIGNED PRIMARY KEY,
  ultimo_numero INT UNSIGNED NOT NULL DEFAULT 0 CHECK (ultimo_numero <= 999999),
  actualizado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS devolucion (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  numero CHAR(15) NOT NULL UNIQUE,
  fecha DATE NOT NULL,
  creado_por_usuario_id BIGINT NOT NULL,
  ejecutivo_usuario_id BIGINT NULL,
  responsable_usuario_id BIGINT NULL,
  tipo_documento_origen VARCHAR(10) NOT NULL CHECK (tipo_documento_origen IN ('FACTURA','GUIA')),
  tipo_softland VARCHAR(10) NULL,
  folio_origen VARCHAR(50) NOT NULL,
  nroint_origen BIGINT UNSIGNED NULL,
  fecha_documento_origen DATE NULL,
  bodega_origen VARCHAR(30) NULL,
  rut_cliente VARCHAR(30) NULL,
  codaux_cliente VARCHAR(30) NULL,
  cliente_nombre VARCHAR(255) NULL,
  codigo_vendedor VARCHAR(30) NULL,
  vendedor_nombre VARCHAR(255) NULL,
  estado_comercial VARCHAR(30) NOT NULL DEFAULT 'BORRADOR' CHECK (estado_comercial IN ('BORRADOR', 'PENDIENTE_RESPALDO', 'EN_REVISION', 'AUTORIZADA', 'RECHAZADA', 'RESUELTA', 'CERRADA', 'ANULADA')),
  estado_fisico VARCHAR(30) NOT NULL DEFAULT 'NO_RECIBIDO' CHECK (estado_fisico IN ('NO_RECIBIDO', 'RECEPCION_PARCIAL', 'RECIBIDO', 'DERIVADO', 'CERRADO')),
  observaciones TEXT NULL,
  autorizado_por_usuario_id BIGINT NULL,
  autorizado_en DATETIME NULL,
  rechazado_por_usuario_id BIGINT NULL,
  rechazado_en DATETIME NULL,
  cerrado_por_usuario_id BIGINT NULL,
  cerrado_en DATETIME NULL,
  motivo_rechazo TEXT NULL,
  creado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  actualizado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY (tipo_documento_origen, folio_origen, bodega_origen),
  KEY (tipo_softland, nroint_origen),
  KEY (estado_comercial, estado_fisico, id),
  KEY (codigo_vendedor, id),
  FOREIGN KEY (creado_por_usuario_id) REFERENCES usuario(id),
  FOREIGN KEY (autorizado_por_usuario_id) REFERENCES usuario(id),
  FOREIGN KEY (rechazado_por_usuario_id) REFERENCES usuario(id),
  FOREIGN KEY (cerrado_por_usuario_id) REFERENCES usuario(id),
  FOREIGN KEY (ejecutivo_usuario_id) REFERENCES usuario(id),
  FOREIGN KEY (responsable_usuario_id) REFERENCES usuario(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS devolucion_item (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  devolucion_id BIGINT UNSIGNED NOT NULL,
  secuencia INT UNSIGNED NOT NULL CHECK (secuencia > 0),
  linea_origen INT UNSIGNED NULL,
  codigo_producto VARCHAR(50) NOT NULL,
  descripcion_producto VARCHAR(250) NOT NULL,
  unidad VARCHAR(30) NULL,
  cantidad_documento DECIMAL(15,4) NULL CHECK (cantidad_documento >= 0),
  cantidad_solicitada DECIMAL(15,4) NOT NULL CHECK (cantidad_solicitada > 0),
  cantidad_recibida DECIMAL(15,4) NOT NULL DEFAULT 0 CHECK (cantidad_recibida >= 0 AND cantidad_recibida <= cantidad_solicitada),
  lote VARCHAR(80) NULL,
  motivo_id INT UNSIGNED NOT NULL,
  origen_responsabilidad_id INT UNSIGNED NULL,
  destino_fisico_id INT UNSIGNED NULL,
  requiere_calidad TINYINT(1) NOT NULL DEFAULT 0 CHECK (requiere_calidad IN (0, 1)),
  estado VARCHAR(30) NOT NULL DEFAULT 'PENDIENTE' CHECK (estado IN ('PENDIENTE', 'EN_REVISION', 'ACEPTADO', 'RECHAZADO', 'RECIBIDO_PARCIAL', 'RECIBIDO', 'CERRADO')),
  observaciones TEXT NULL,
  creado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  actualizado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE (devolucion_id, secuencia),
  UNIQUE (devolucion_id, linea_origen),
  FOREIGN KEY (devolucion_id) REFERENCES devolucion(id),
  FOREIGN KEY (motivo_id) REFERENCES devolucion_motivo(id),
  FOREIGN KEY (origen_responsabilidad_id) REFERENCES devolucion_origen_responsabilidad(id),
  FOREIGN KEY (destino_fisico_id) REFERENCES devolucion_destino_fisico(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS devolucion_resolucion (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  devolucion_id BIGINT UNSIGNED NOT NULL,
  secuencia INT UNSIGNED NOT NULL CHECK (secuencia > 0),
  resolucion_tipo_id INT UNSIGNED NOT NULL,
  alcance VARCHAR(20) NOT NULL CHECK (alcance IN ('ITEMS','DOCUMENTO_COMPLETO')),
  documento_tipo VARCHAR(30) NULL,
  documento_folio VARCHAR(50) NULL,
  documento_nroint BIGINT UNSIGNED NULL,
  estado_guia_final VARCHAR(40) NULL,
  fuente_documento VARCHAR(10) NOT NULL CHECK (fuente_documento IN ('SOFTLAND','MANUAL')),
  observacion TEXT NULL,
  registrado_por_usuario_id BIGINT NOT NULL,
  registrado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  estado VARCHAR(10) NOT NULL DEFAULT 'ACTIVA' CHECK (estado IN ('ACTIVA','ANULADA')),
  creado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  actualizado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CHECK ((alcance = 'ITEMS' AND estado_guia_final IS NULL) OR
    (alcance = 'DOCUMENTO_COMPLETO' AND estado_guia_final IS NOT NULL
      AND documento_tipo IS NULL AND documento_folio IS NULL AND documento_nroint IS NULL)),
  UNIQUE (devolucion_id, secuencia),
  KEY (devolucion_id, estado),
  FOREIGN KEY (devolucion_id) REFERENCES devolucion(id),
  FOREIGN KEY (resolucion_tipo_id) REFERENCES devolucion_resolucion_tipo(id),
  FOREIGN KEY (registrado_por_usuario_id) REFERENCES usuario(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS devolucion_resolucion_item (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  resolucion_id BIGINT UNSIGNED NOT NULL,
  devolucion_item_id BIGINT UNSIGNED NOT NULL,
  secuencia INT UNSIGNED NOT NULL CHECK (secuencia > 0),
  cantidad DECIMAL(15,4) NOT NULL CHECK (cantidad > 0),
  creado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE (resolucion_id, secuencia),
  UNIQUE (resolucion_id, devolucion_item_id),
  FOREIGN KEY (resolucion_id) REFERENCES devolucion_resolucion(id),
  FOREIGN KEY (devolucion_item_id) REFERENCES devolucion_item(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS devolucion_respaldo (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  devolucion_id BIGINT UNSIGNED NOT NULL,
  codigo_vendedor VARCHAR(30) NULL,
  vendedor_usuario_id BIGINT NULL,
  solicitado_por_usuario_id BIGINT NOT NULL,
  motivo_solicitud TEXT NOT NULL,
  estado VARCHAR(30) NOT NULL DEFAULT 'PENDIENTE' CHECK (estado IN ('PENDIENTE', 'RECIBIDO', 'VALIDADO', 'RECHAZADO', 'CANCELADO')),
  solicitado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  fecha_limite DATE NULL,
  respondido_por_usuario_id BIGINT NULL,
  respondido_en DATETIME NULL,
  respuesta TEXT NULL,
  observaciones TEXT NULL,
  creado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  actualizado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY (devolucion_id, estado),
  KEY (vendedor_usuario_id, estado),
  FOREIGN KEY (devolucion_id) REFERENCES devolucion(id),
  FOREIGN KEY (vendedor_usuario_id) REFERENCES usuario(id),
  FOREIGN KEY (solicitado_por_usuario_id) REFERENCES usuario(id),
  FOREIGN KEY (respondido_por_usuario_id) REFERENCES usuario(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS devolucion_recepcion (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  devolucion_id BIGINT UNSIGNED NOT NULL,
  secuencia INT UNSIGNED NOT NULL CHECK (secuencia > 0),
  fecha_recepcion DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  recibido_por_usuario_id BIGINT NOT NULL,
  persona_entrega VARCHAR(150) NULL,
  relacion_entrega VARCHAR(50) NULL,
  estado VARCHAR(30) NOT NULL DEFAULT 'PARCIAL' CHECK (estado IN ('PARCIAL', 'COMPLETA', 'RECHAZADA', 'ANULADA')),
  observaciones TEXT NULL,
  creado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  actualizado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE (devolucion_id, secuencia),
  FOREIGN KEY (devolucion_id) REFERENCES devolucion(id),
  FOREIGN KEY (recibido_por_usuario_id) REFERENCES usuario(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS devolucion_recepcion_item (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  recepcion_id BIGINT UNSIGNED NOT NULL,
  devolucion_item_id BIGINT UNSIGNED NOT NULL,
  secuencia INT UNSIGNED NOT NULL CHECK (secuencia > 0),
  cantidad DECIMAL(15,4) NOT NULL CHECK (cantidad > 0),
  lote VARCHAR(80) NULL,
  observaciones TEXT NULL,
  creado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE (recepcion_id, secuencia),
  UNIQUE (recepcion_id, devolucion_item_id),
  FOREIGN KEY (recepcion_id) REFERENCES devolucion_recepcion(id),
  FOREIGN KEY (devolucion_item_id) REFERENCES devolucion_item(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS devolucion_movimiento (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  devolucion_id BIGINT UNSIGNED NOT NULL,
  secuencia INT UNSIGNED NOT NULL CHECK (secuencia > 0),
  destino_fisico_id INT UNSIGNED NOT NULL,
  bodega_destino VARCHAR(30) NULL,
  documento_tipo VARCHAR(30) NULL,
  documento_folio VARCHAR(50) NULL,
  documento_nroint BIGINT UNSIGNED NULL,
  fecha_documento DATE NULL,
  fuente_documento VARCHAR(10) NOT NULL CHECK (fuente_documento IN ('SOFTLAND','MANUAL')),
  estado VARCHAR(30) NOT NULL DEFAULT 'REGISTRADO' CHECK (estado IN ('REGISTRADO', 'ANULADO')),
  registrado_por_usuario_id BIGINT NOT NULL,
  observaciones TEXT NULL,
  creado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  actualizado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE (devolucion_id, secuencia),
  KEY (destino_fisico_id),
  KEY (documento_tipo, documento_folio, bodega_destino),
  KEY (estado),
  FOREIGN KEY (devolucion_id) REFERENCES devolucion(id),
  FOREIGN KEY (destino_fisico_id) REFERENCES devolucion_destino_fisico(id),
  FOREIGN KEY (registrado_por_usuario_id) REFERENCES usuario(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS devolucion_movimiento_item (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  movimiento_id BIGINT UNSIGNED NOT NULL,
  devolucion_item_id BIGINT UNSIGNED NOT NULL,
  secuencia INT UNSIGNED NOT NULL CHECK (secuencia > 0),
  cantidad DECIMAL(15,4) NOT NULL CHECK (cantidad > 0),
  lote VARCHAR(80) NULL,
  observaciones TEXT NULL,
  creado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE (movimiento_id, secuencia),
  UNIQUE (movimiento_id, devolucion_item_id),
  FOREIGN KEY (movimiento_id) REFERENCES devolucion_movimiento(id),
  FOREIGN KEY (devolucion_item_id) REFERENCES devolucion_item(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS devolucion_adjunto (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  devolucion_id BIGINT UNSIGNED NOT NULL,
  devolucion_item_id BIGINT UNSIGNED NULL,
  respaldo_id BIGINT UNSIGNED NULL,
  recepcion_id BIGINT UNSIGNED NULL,
  contexto VARCHAR(30) NOT NULL,
  nombre_original VARCHAR(255) NOT NULL,
  nombre_almacenado VARCHAR(255) NOT NULL UNIQUE,
  ruta VARCHAR(500) NOT NULL,
  mime_type VARCHAR(100) NOT NULL,
  tamano_bytes BIGINT UNSIGNED NOT NULL CHECK (tamano_bytes > 0),
  sha256 CHAR(64) NULL,
  usuario_id BIGINT NOT NULL,
  creado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (devolucion_id) REFERENCES devolucion(id),
  FOREIGN KEY (devolucion_item_id) REFERENCES devolucion_item(id) ON DELETE SET NULL,
  FOREIGN KEY (respaldo_id) REFERENCES devolucion_respaldo(id),
  FOREIGN KEY (recepcion_id) REFERENCES devolucion_recepcion(id),
  FOREIGN KEY (usuario_id) REFERENCES usuario(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS devolucion_historial (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  devolucion_id BIGINT UNSIGNED NOT NULL,
  devolucion_item_id BIGINT UNSIGNED NULL,
  usuario_id BIGINT NULL,
  usuario_nombre VARCHAR(150) NOT NULL DEFAULT 'SISTEMA',
  area VARCHAR(50) NOT NULL,
  accion VARCHAR(60) NOT NULL,
  estado_comercial_anterior VARCHAR(30) NULL,
  estado_comercial_nuevo VARCHAR(30) NULL,
  estado_fisico_anterior VARCHAR(30) NULL,
  estado_fisico_nuevo VARCHAR(30) NULL,
  comentario TEXT NULL,
  detalle_json JSON NULL,
  ip VARCHAR(45) NULL,
  creado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY (devolucion_id, id),
  FOREIGN KEY (devolucion_id) REFERENCES devolucion(id),
  FOREIGN KEY (devolucion_item_id) REFERENCES devolucion_item(id) ON DELETE SET NULL,
  FOREIGN KEY (usuario_id) REFERENCES usuario(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS devolucion_email_log (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  devolucion_id BIGINT UNSIGNED NOT NULL,
  evento VARCHAR(60) NOT NULL,
  destinatario_usuario_id BIGINT NULL,
  destinatario_email VARCHAR(254) NULL,
  asunto VARCHAR(255) NOT NULL,
  mensaje_resumen TEXT NULL,
  estado VARCHAR(30) NOT NULL DEFAULT 'PENDIENTE' CHECK (estado IN ('PENDIENTE', 'ENVIADO', 'ERROR')),
  error_mensaje TEXT NULL,
  enviado_en DATETIME NULL,
  creado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY (devolucion_id, evento),
  KEY (estado, creado_en),
  FOREIGN KEY (devolucion_id) REFERENCES devolucion(id),
  FOREIGN KEY (destinatario_usuario_id) REFERENCES usuario(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
