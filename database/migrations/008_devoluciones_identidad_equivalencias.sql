-- 008 / Identidad documental y equivalencias
-- Identidad canonica por linea, separada entre Softland y simulaciones, y equivalencias justificadas.
-- Los datos provisionales permanecen en cabeceras/lineas del expediente hasta identificar el documento.
-- Identidad Softland: tipo ERP observado, NroInt y linea. El folio se usa como referencia visible.
-- Ejecutar con el cliente MariaDB/MySQL que interpreta DELIMITER y se detiene ante errores.
-- Mantener el modulo sin escrituras durante la migracion. DDL puede confirmar implicitamente.
-- Ante SIGNAL o error, inspeccionar la diferencia antes de reanudar. No usar --force.

DELIMITER $$
BEGIN NOT ATOMIC
  IF DATABASE() IS NULL OR NOT (
      (
        BINARY DATABASE() IN ('bdtexpro_vps_test_20261205','bdtexpro_vps_test_20261205_devs8_20261221')
        AND NOT (BINARY @@hostname <=> BINARY 'gicotex.vhn.cl')
      )
      OR (
        BINARY DATABASE() = BINARY 'gicotex_pr51_ensayo'
        AND (BINARY @@hostname <=> BINARY 'gicotex.vhn.cl')
        AND (BINARY @gicotex_autorizacion_corte <=> BINARY 'PR51_ENSAYO')
      )
      OR (
        BINARY DATABASE() = BINARY 'texprocl_bdtexpro'
        AND (BINARY @@hostname <=> BINARY 'gicotex.vhn.cl')
        AND (BINARY @gicotex_autorizacion_corte <=> BINARY 'PR51_PRODUCCION')
      )
    )
    OR NOT (BINARY @gicotex_host_local <=> BINARY @@hostname) OR @@port <> 3306
    OR NOT (IS_USED_LOCK('gicotex.devoluciones.corte') <=> CONNECTION_ID())
    OR @@SESSION.foreign_key_checks <> 1 OR @@SESSION.check_constraint_checks <> 1 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Corte no autorizado: esquema, servidor, autorizacion, bloqueo o integridad incompatibles';
  END IF;
  IF EXISTS (
    SELECT 1 FROM (
      SELECT 'usuario' AS tabla, 'bigint(20)' AS tipo
      UNION ALL
      SELECT 'devolucion_item', 'bigint(20) unsigned'
    ) e LEFT JOIN information_schema.TABLES t
      ON t.TABLE_SCHEMA = DATABASE() AND t.TABLE_NAME = e.tabla
    LEFT JOIN information_schema.COLUMNS c ON c.TABLE_SCHEMA = t.TABLE_SCHEMA
      AND c.TABLE_NAME = t.TABLE_NAME AND c.COLUMN_NAME = 'id'
    WHERE t.TABLE_NAME IS NULL OR t.ENGINE <> 'InnoDB' OR t.TABLE_TYPE <> 'BASE TABLE'
      OR c.COLUMN_NAME IS NULL OR c.IS_NULLABLE <> 'NO' OR BINARY c.COLUMN_TYPE <> BINARY e.tipo
      OR NOT EXISTS (SELECT 1 FROM information_schema.STATISTICS s
        WHERE s.TABLE_SCHEMA = DATABASE() AND s.TABLE_NAME = e.tabla AND s.INDEX_NAME = 'PRIMARY'
        GROUP BY s.INDEX_NAME HAVING COUNT(*) = 1 AND MAX(s.COLUMN_NAME) = 'id')
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Dependencias incompatibles: verificar PK y tipos de las tablas padre';
  END IF;

  CREATE TABLE IF NOT EXISTS devolucion_documento_linea (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    fuente ENUM('SOFTLAND','SIMULADO') NOT NULL,
    tipo_documento ENUM('FACTURA','GUIA','NOTA_CREDITO','INVENTARIO') NOT NULL,
    tipo_erp VARCHAR(30) NOT NULL,
    nroint BIGINT UNSIGNED NOT NULL,
    linea VARCHAR(50) NOT NULL,
    folio VARCHAR(50) NOT NULL,
    cantidad_documental DECIMAL(15,4) NOT NULL,
    unidad VARCHAR(30) NOT NULL,
    consultado_en DATETIME NOT NULL,
    consultado_por_usuario_id BIGINT NOT NULL,
    operacion_inventario ENUM('INGRESO','TRASLADO','CONSUMO_INTERNO') NULL DEFAULT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_dev_doc_identidad (fuente, tipo_erp, nroint, linea),
    KEY ix_dev_doc_folio (tipo_documento, folio),
    KEY ix_dev_doc_consultado_por (consultado_por_usuario_id),
    CONSTRAINT fk_dev_doc_consultado_por FOREIGN KEY (consultado_por_usuario_id) REFERENCES usuario(id),
    CONSTRAINT ck_dev_doc_cantidad CHECK (cantidad_documental > 0),
    CONSTRAINT ck_dev_doc_identidad CHECK (nroint > 0 AND CHAR_LENGTH(TRIM(tipo_erp)) > 0 AND CHAR_LENGTH(TRIM(linea)) > 0),
    CONSTRAINT ck_dev_doc_datos CHECK (CHAR_LENGTH(TRIM(folio)) > 0 AND CHAR_LENGTH(TRIM(unidad)) > 0),
    CONSTRAINT ck_dev_doc_operacion CHECK (tipo_documento = 'INVENTARIO' OR operacion_inventario IS NULL)
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

  IF NOT EXISTS (SELECT 1 FROM information_schema.TABLES
      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_documento_linea'
        AND ENGINE = 'InnoDB' AND TABLE_TYPE = 'BASE TABLE' AND TABLE_COLLATION = 'utf8mb4_general_ci') THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Estructura, motor o cotejo incompatible: devolucion_documento_linea';
  END IF;
  IF (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_documento_linea') <> 12 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cantidad de columnas incompatible: devolucion_documento_linea';
  END IF;
  IF (SELECT COUNT(DISTINCT INDEX_NAME) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_documento_linea') <> 4
    OR (SELECT COUNT(*) FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_documento_linea') <> 1
    OR (SELECT COUNT(*) FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_documento_linea') <> 4 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cantidad de restricciones o indices incompatible: devolucion_documento_linea';
  END IF;
  IF EXISTS (
    SELECT 1 FROM (
      SELECT 'id' AS nombre, 'bigint(20) unsigned' AS tipo, 'NO' AS nulo, '' AS pred, 'auto_increment' AS extra, '' AS cotejo, NULL AS nulo_previo, NULL AS pred_previo
      UNION ALL
      SELECT 'fuente', 'enum(''SOFTLAND'',''SIMULADO'')', 'NO', '', '', 'utf8mb4_general_ci', NULL, NULL
      UNION ALL
      SELECT 'tipo_documento', 'enum(''FACTURA'',''GUIA'',''NOTA_CREDITO'',''INVENTARIO'')', 'NO', '', '', 'utf8mb4_general_ci', NULL, NULL
      UNION ALL
      SELECT 'tipo_erp', 'varchar(30)', 'NO', '', '', 'utf8mb4_general_ci', NULL, NULL
      UNION ALL
      SELECT 'nroint', 'bigint(20) unsigned', 'NO', '', '', '', NULL, NULL
      UNION ALL
      SELECT 'linea', 'varchar(50)', 'NO', '', '', 'utf8mb4_general_ci', NULL, NULL
      UNION ALL
      SELECT 'folio', 'varchar(50)', 'NO', '', '', 'utf8mb4_general_ci', NULL, NULL
      UNION ALL
      SELECT 'cantidad_documental', 'decimal(15,4)', 'NO', '', '', '', NULL, NULL
      UNION ALL
      SELECT 'unidad', 'varchar(30)', 'NO', '', '', 'utf8mb4_general_ci', NULL, NULL
      UNION ALL
      SELECT 'consultado_en', 'datetime', 'NO', '', '', '', NULL, NULL
      UNION ALL
      SELECT 'consultado_por_usuario_id', 'bigint(20)', 'NO', '', '', '', NULL, NULL
      UNION ALL
      SELECT 'operacion_inventario', 'enum(''INGRESO'',''TRASLADO'',''CONSUMO_INTERNO'')', 'YES', 'NULL', '', 'utf8mb4_general_ci', NULL, NULL
    ) e
    LEFT JOIN information_schema.COLUMNS c
      ON c.TABLE_SCHEMA = DATABASE() AND c.TABLE_NAME = 'devolucion_documento_linea' AND c.COLUMN_NAME = e.nombre
    WHERE c.COLUMN_NAME IS NULL OR (c.COLUMN_NAME IS NOT NULL AND NOT (
      BINARY c.COLUMN_TYPE = BINARY e.tipo AND COALESCE(c.COLLATION_NAME, '') = e.cotejo AND c.EXTRA = e.extra
      AND ((c.IS_NULLABLE = e.nulo AND BINARY COALESCE(c.COLUMN_DEFAULT, '') = BINARY e.pred)
        OR (e.nulo_previo IS NOT NULL AND c.IS_NULLABLE = e.nulo_previo
            AND BINARY COALESCE(c.COLUMN_DEFAULT, '') = BINARY e.pred_previo))))
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Definicion de columnas incompatible: devolucion_documento_linea';
  END IF;
  IF EXISTS (
    SELECT 1 FROM (
      SELECT 'PRIMARY' AS nombre, '0' AS no_unico, 'id' AS cols
      UNION ALL
      SELECT 'uq_dev_doc_identidad', '0', 'fuente,tipo_erp,nroint,linea'
      UNION ALL
      SELECT 'ix_dev_doc_folio', '1', 'tipo_documento,folio'
      UNION ALL
      SELECT 'ix_dev_doc_consultado_por', '1', 'consultado_por_usuario_id'
    ) e LEFT JOIN (
      SELECT INDEX_NAME, NON_UNIQUE,
             GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX SEPARATOR ',') AS cols,
             SUM(SUB_PART IS NOT NULL OR `COLLATION` <> 'A') AS variantes,
             MIN(INDEX_TYPE) AS tipo
      FROM information_schema.STATISTICS
      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_documento_linea'
      GROUP BY INDEX_NAME, NON_UNIQUE
    ) i ON i.INDEX_NAME = e.nombre
    WHERE i.INDEX_NAME IS NULL OR (i.INDEX_NAME IS NOT NULL AND NOT (
      i.NON_UNIQUE = e.no_unico AND i.cols = e.cols AND i.variantes = 0 AND i.tipo = 'BTREE'))
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Indice incompatible: devolucion_documento_linea';
  END IF;
  IF EXISTS (
    SELECT 1 FROM (
      SELECT 'fk_dev_doc_consultado_por' AS nombre, 'consultado_por_usuario_id' AS columna, 'usuario' AS padre
    ) e LEFT JOIN (
      SELECT f.CONSTRAINT_NAME, COUNT(*) AS partes,
             MIN(k.COLUMN_NAME) AS columna, MIN(k.REFERENCED_TABLE_NAME) AS padre,
             MIN(k.REFERENCED_COLUMN_NAME) AS clave, MIN(k.REFERENCED_TABLE_SCHEMA) AS esquema,
             MIN(f.UPDATE_RULE) AS al_actualizar, MIN(f.DELETE_RULE) AS al_borrar
      FROM information_schema.REFERENTIAL_CONSTRAINTS f JOIN information_schema.KEY_COLUMN_USAGE k
        ON k.CONSTRAINT_SCHEMA = f.CONSTRAINT_SCHEMA AND k.TABLE_NAME = f.TABLE_NAME
        AND k.CONSTRAINT_NAME = f.CONSTRAINT_NAME
      WHERE f.CONSTRAINT_SCHEMA = DATABASE() AND f.TABLE_NAME = 'devolucion_documento_linea'
      GROUP BY f.CONSTRAINT_NAME
    ) f ON f.CONSTRAINT_NAME = e.nombre
    WHERE f.CONSTRAINT_NAME IS NULL OR (f.CONSTRAINT_NAME IS NOT NULL AND NOT (
      f.partes = 1 AND f.columna = e.columna AND f.padre = e.padre AND f.clave = 'id'
      AND f.esquema = DATABASE() AND f.al_actualizar = 'RESTRICT' AND f.al_borrar = 'RESTRICT'))
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Clave foranea incompatible: devolucion_documento_linea';
  END IF;
  IF EXISTS (
    SELECT 1 FROM (
      SELECT 'ck_dev_doc_cantidad' AS nombre, 'cantidad_documental>0' AS expresion, NULL AS alterna1, NULL AS alterna2, NULL AS alterna3
      UNION ALL
      SELECT 'ck_dev_doc_identidad', 'nroint>0andchar_length(trim(tipo_erp))>0andchar_length(trim(linea))>0', NULL, NULL, NULL
      UNION ALL
      SELECT 'ck_dev_doc_datos', 'char_length(trim(folio))>0andchar_length(trim(unidad))>0', NULL, NULL, NULL
      UNION ALL
      SELECT 'ck_dev_doc_operacion', 'tipo_documento=''inventario''oroperacion_inventarioisnull', NULL, NULL, NULL
    ) e LEFT JOIN information_schema.CHECK_CONSTRAINTS c
      ON c.CONSTRAINT_SCHEMA = DATABASE() AND c.TABLE_NAME = 'devolucion_documento_linea' AND c.CONSTRAINT_NAME = e.nombre
    WHERE c.CONSTRAINT_NAME IS NULL OR (c.CONSTRAINT_NAME IS NOT NULL AND NOT (
      LOWER(REGEXP_REPLACE(c.CHECK_CLAUSE, CONCAT(CHAR(39), '[^', CHAR(39), ']*', CHAR(39), '(*SKIP)(*F)|[[:space:]`]'), '')) IN (e.expresion, CONCAT('(', e.expresion, ')'),
        COALESCE(e.alterna1,e.expresion), COALESCE(e.alterna2,e.expresion), COALESCE(e.alterna3,e.expresion))))
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'CHECK incompatible: devolucion_documento_linea';
  END IF;

  CREATE TABLE IF NOT EXISTS devolucion_equivalencia (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    devolucion_item_id BIGINT UNSIGNED NOT NULL,
    unidad_origen VARCHAR(30) NOT NULL,
    unidad_destino VARCHAR(30) NOT NULL,
    numerador DECIMAL(18,8) NOT NULL,
    denominador DECIMAL(18,8) NOT NULL,
    justificacion TEXT NOT NULL,
    registrado_por_usuario_id BIGINT NOT NULL,
    creado_en DATETIME NOT NULL DEFAULT current_timestamp(),
    PRIMARY KEY (id),
    KEY ix_dev_eq_unidades (devolucion_item_id, unidad_origen, unidad_destino),
    KEY ix_dev_eq_registrado_por (registrado_por_usuario_id),
    CONSTRAINT fk_dev_eq_devolucion_item FOREIGN KEY (devolucion_item_id) REFERENCES devolucion_item(id),
    CONSTRAINT fk_dev_eq_registrado_por FOREIGN KEY (registrado_por_usuario_id) REFERENCES usuario(id),
    CONSTRAINT ck_dev_eq_factor CHECK (numerador > 0 AND denominador > 0),
    CONSTRAINT ck_dev_eq_unidades CHECK (CHAR_LENGTH(TRIM(unidad_origen)) > 0 AND CHAR_LENGTH(TRIM(unidad_destino)) > 0 AND TRIM(unidad_origen) <> TRIM(unidad_destino)),
    CONSTRAINT ck_dev_eq_justificacion CHECK (CHAR_LENGTH(TRIM(justificacion)) > 0)
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

  IF NOT EXISTS (SELECT 1 FROM information_schema.TABLES
      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_equivalencia'
        AND ENGINE = 'InnoDB' AND TABLE_TYPE = 'BASE TABLE' AND TABLE_COLLATION = 'utf8mb4_general_ci') THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Estructura, motor o cotejo incompatible: devolucion_equivalencia';
  END IF;
  IF (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_equivalencia') <> 9 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cantidad de columnas incompatible: devolucion_equivalencia';
  END IF;
  IF (SELECT COUNT(DISTINCT INDEX_NAME) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_equivalencia') <> 3
    OR (SELECT COUNT(*) FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_equivalencia') <> 2
    OR (SELECT COUNT(*) FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_equivalencia') <> 3 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cantidad de restricciones o indices incompatible: devolucion_equivalencia';
  END IF;
  IF EXISTS (
    SELECT 1 FROM (
      SELECT 'id' AS nombre, 'bigint(20) unsigned' AS tipo, 'NO' AS nulo, '' AS pred, 'auto_increment' AS extra, '' AS cotejo, NULL AS nulo_previo, NULL AS pred_previo
      UNION ALL
      SELECT 'devolucion_item_id', 'bigint(20) unsigned', 'NO', '', '', '', NULL, NULL
      UNION ALL
      SELECT 'unidad_origen', 'varchar(30)', 'NO', '', '', 'utf8mb4_general_ci', NULL, NULL
      UNION ALL
      SELECT 'unidad_destino', 'varchar(30)', 'NO', '', '', 'utf8mb4_general_ci', NULL, NULL
      UNION ALL
      SELECT 'numerador', 'decimal(18,8)', 'NO', '', '', '', NULL, NULL
      UNION ALL
      SELECT 'denominador', 'decimal(18,8)', 'NO', '', '', '', NULL, NULL
      UNION ALL
      SELECT 'justificacion', 'text', 'NO', '', '', 'utf8mb4_general_ci', NULL, NULL
      UNION ALL
      SELECT 'registrado_por_usuario_id', 'bigint(20)', 'NO', '', '', '', NULL, NULL
      UNION ALL
      SELECT 'creado_en', 'datetime', 'NO', 'current_timestamp()', '', '', NULL, NULL
    ) e
    LEFT JOIN information_schema.COLUMNS c
      ON c.TABLE_SCHEMA = DATABASE() AND c.TABLE_NAME = 'devolucion_equivalencia' AND c.COLUMN_NAME = e.nombre
    WHERE c.COLUMN_NAME IS NULL OR (c.COLUMN_NAME IS NOT NULL AND NOT (
      BINARY c.COLUMN_TYPE = BINARY e.tipo AND COALESCE(c.COLLATION_NAME, '') = e.cotejo AND c.EXTRA = e.extra
      AND ((c.IS_NULLABLE = e.nulo AND BINARY COALESCE(c.COLUMN_DEFAULT, '') = BINARY e.pred)
        OR (e.nulo_previo IS NOT NULL AND c.IS_NULLABLE = e.nulo_previo
            AND BINARY COALESCE(c.COLUMN_DEFAULT, '') = BINARY e.pred_previo))))
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Definicion de columnas incompatible: devolucion_equivalencia';
  END IF;
  IF EXISTS (
    SELECT 1 FROM (
      SELECT 'PRIMARY' AS nombre, '0' AS no_unico, 'id' AS cols
      UNION ALL
      SELECT 'ix_dev_eq_unidades', '1', 'devolucion_item_id,unidad_origen,unidad_destino'
      UNION ALL
      SELECT 'ix_dev_eq_registrado_por', '1', 'registrado_por_usuario_id'
    ) e LEFT JOIN (
      SELECT INDEX_NAME, NON_UNIQUE,
             GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX SEPARATOR ',') AS cols,
             SUM(SUB_PART IS NOT NULL OR `COLLATION` <> 'A') AS variantes,
             MIN(INDEX_TYPE) AS tipo
      FROM information_schema.STATISTICS
      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_equivalencia'
      GROUP BY INDEX_NAME, NON_UNIQUE
    ) i ON i.INDEX_NAME = e.nombre
    WHERE i.INDEX_NAME IS NULL OR (i.INDEX_NAME IS NOT NULL AND NOT (
      i.NON_UNIQUE = e.no_unico AND i.cols = e.cols AND i.variantes = 0 AND i.tipo = 'BTREE'))
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Indice incompatible: devolucion_equivalencia';
  END IF;
  IF EXISTS (
    SELECT 1 FROM (
      SELECT 'fk_dev_eq_devolucion_item' AS nombre, 'devolucion_item_id' AS columna, 'devolucion_item' AS padre
      UNION ALL
      SELECT 'fk_dev_eq_registrado_por', 'registrado_por_usuario_id', 'usuario'
    ) e LEFT JOIN (
      SELECT f.CONSTRAINT_NAME, COUNT(*) AS partes,
             MIN(k.COLUMN_NAME) AS columna, MIN(k.REFERENCED_TABLE_NAME) AS padre,
             MIN(k.REFERENCED_COLUMN_NAME) AS clave, MIN(k.REFERENCED_TABLE_SCHEMA) AS esquema,
             MIN(f.UPDATE_RULE) AS al_actualizar, MIN(f.DELETE_RULE) AS al_borrar
      FROM information_schema.REFERENTIAL_CONSTRAINTS f JOIN information_schema.KEY_COLUMN_USAGE k
        ON k.CONSTRAINT_SCHEMA = f.CONSTRAINT_SCHEMA AND k.TABLE_NAME = f.TABLE_NAME
        AND k.CONSTRAINT_NAME = f.CONSTRAINT_NAME
      WHERE f.CONSTRAINT_SCHEMA = DATABASE() AND f.TABLE_NAME = 'devolucion_equivalencia'
      GROUP BY f.CONSTRAINT_NAME
    ) f ON f.CONSTRAINT_NAME = e.nombre
    WHERE f.CONSTRAINT_NAME IS NULL OR (f.CONSTRAINT_NAME IS NOT NULL AND NOT (
      f.partes = 1 AND f.columna = e.columna AND f.padre = e.padre AND f.clave = 'id'
      AND f.esquema = DATABASE() AND f.al_actualizar = 'RESTRICT' AND f.al_borrar = 'RESTRICT'))
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Clave foranea incompatible: devolucion_equivalencia';
  END IF;
  IF EXISTS (
    SELECT 1 FROM (
      SELECT 'ck_dev_eq_factor' AS nombre, 'numerador>0anddenominador>0' AS expresion, NULL AS alterna1, NULL AS alterna2, NULL AS alterna3
      UNION ALL
      SELECT 'ck_dev_eq_unidades', 'char_length(trim(unidad_origen))>0andchar_length(trim(unidad_destino))>0andtrim(unidad_origen)<>trim(unidad_destino)', NULL, NULL, NULL
      UNION ALL
      SELECT 'ck_dev_eq_justificacion', 'char_length(trim(justificacion))>0', NULL, NULL, NULL
    ) e LEFT JOIN information_schema.CHECK_CONSTRAINTS c
      ON c.CONSTRAINT_SCHEMA = DATABASE() AND c.TABLE_NAME = 'devolucion_equivalencia' AND c.CONSTRAINT_NAME = e.nombre
    WHERE c.CONSTRAINT_NAME IS NULL OR (c.CONSTRAINT_NAME IS NOT NULL AND NOT (
      LOWER(REGEXP_REPLACE(c.CHECK_CLAUSE, CONCAT(CHAR(39), '[^', CHAR(39), ']*', CHAR(39), '(*SKIP)(*F)|[[:space:]`]'), '')) IN (e.expresion, CONCAT('(', e.expresion, ')'),
        COALESCE(e.alterna1,e.expresion), COALESCE(e.alterna2,e.expresion), COALESCE(e.alterna3,e.expresion))))
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'CHECK incompatible: devolucion_equivalencia';
  END IF;

END$$
DELIMITER ;
