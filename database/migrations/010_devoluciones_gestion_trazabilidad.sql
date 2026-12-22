-- 010 / Gestion y trazabilidad
-- Adaptar solo etiquetas tecnicas de filas preexistentes. Los hechos, montos e identidades se conservan.
-- Una NC manual queda PENDIENTE de verificacion por 009. Una respuesta RECIBIDO conserva su estado.
-- No deducir unidad, origen, recepcion concluida, clasificacion, verificacion ni cierre.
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
      SELECT 'devolucion', 'bigint(20) unsigned'
      UNION ALL
      SELECT 'devolucion_respaldo', 'bigint(20) unsigned'
      UNION ALL
      SELECT 'devolucion_adjunto', 'bigint(20) unsigned'
      UNION ALL
      SELECT 'devolucion_historial', 'bigint(20) unsigned'
      UNION ALL
      SELECT 'devolucion_email_log', 'bigint(20) unsigned'
      UNION ALL
      SELECT 'devolucion_calidad_evaluacion', 'bigint(20) unsigned'
      UNION ALL
      SELECT 'devolucion_resolucion', 'bigint(20) unsigned'
      UNION ALL
      SELECT 'devolucion_movimiento', 'bigint(20) unsigned'
      UNION ALL
      SELECT 'devolucion_clasificacion', 'bigint(20) unsigned'
      UNION ALL
      SELECT 'devolucion_documento_imputacion', 'bigint(20) unsigned'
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
  IF @gicotex_corte_exp IS NULL OR @gicotex_corte_aviso IS NULL OR @gicotex_corte_exp < 0 OR @gicotex_corte_aviso < 0 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Informar el mismo corte historico respaldado al ejecutar o reanudar 010';
  END IF;
  IF NOT EXISTS (SELECT 1 FROM information_schema.TABLES
      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_clasificacion'
        AND ENGINE = 'InnoDB' AND TABLE_TYPE = 'BASE TABLE' AND TABLE_COLLATION = 'utf8mb4_general_ci') THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Estructura, motor o cotejo incompatible: devolucion_clasificacion';
  END IF;
  IF EXISTS (
    SELECT 1 FROM (
      SELECT 'id' AS nombre, 'bigint(20) unsigned' AS tipo, 'NO' AS nulo, '' AS pred, 'auto_increment' AS extra, '' AS cotejo, NULL AS nulo_previo, NULL AS pred_previo
      UNION ALL
      SELECT 'recepcion_item_id', 'bigint(20) unsigned', 'NO', '', '', '', NULL, NULL
      UNION ALL
      SELECT 'evaluacion_id', 'bigint(20) unsigned', 'YES', 'NULL', '', '', NULL, NULL
      UNION ALL
      SELECT 'destino_fisico_id', 'int(10) unsigned', 'NO', '', '', '', NULL, NULL
      UNION ALL
      SELECT 'cantidad', 'decimal(15,4)', 'NO', '', '', '', NULL, NULL
      UNION ALL
      SELECT 'unidad', 'varchar(30)', 'NO', '', '', 'utf8mb4_general_ci', NULL, NULL
      UNION ALL
      SELECT 'equivalencia_id', 'bigint(20) unsigned', 'YES', 'NULL', '', '', NULL, NULL
      UNION ALL
      SELECT 'registrado_por_usuario_id', 'bigint(20)', 'NO', '', '', '', NULL, NULL
      UNION ALL
      SELECT 'creado_en', 'datetime', 'NO', 'current_timestamp()', '', '', NULL, NULL
      UNION ALL
      SELECT 'estado', 'enum(''VIGENTE'',''ANULADA'')', 'NO', '''VIGENTE''', '', 'utf8mb4_general_ci', NULL, NULL
      UNION ALL
      SELECT 'reemplaza_id', 'bigint(20) unsigned', 'YES', 'NULL', '', '', NULL, NULL
    ) e
    LEFT JOIN information_schema.COLUMNS c
      ON c.TABLE_SCHEMA = DATABASE() AND c.TABLE_NAME = 'devolucion_clasificacion' AND c.COLUMN_NAME = e.nombre
    WHERE c.COLUMN_NAME IS NULL OR (c.COLUMN_NAME IS NOT NULL AND NOT (
      BINARY c.COLUMN_TYPE = BINARY e.tipo AND COALESCE(c.COLLATION_NAME, '') = e.cotejo AND c.EXTRA = e.extra
      AND ((c.IS_NULLABLE = e.nulo AND BINARY COALESCE(c.COLUMN_DEFAULT, '') = BINARY e.pred)
        OR (e.nulo_previo IS NOT NULL AND c.IS_NULLABLE = e.nulo_previo
            AND BINARY COALESCE(c.COLUMN_DEFAULT, '') = BINARY e.pred_previo))))
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Definicion de columnas incompatible: devolucion_clasificacion';
  END IF;
  IF EXISTS (
    SELECT 1 FROM (
      SELECT 'PRIMARY' AS nombre, '0' AS no_unico, 'id' AS cols
      UNION ALL
      SELECT 'ix_dev_clas_partida_estado', '1', 'recepcion_item_id,estado'
      UNION ALL
      SELECT 'ix_dev_clas_evaluacion_estado', '1', 'evaluacion_id,estado'
      UNION ALL
      SELECT 'ix_dev_clas_destino_fisico', '1', 'destino_fisico_id'
      UNION ALL
      SELECT 'ix_dev_clas_equivalencia', '1', 'equivalencia_id'
      UNION ALL
      SELECT 'ix_dev_clas_registrado_por', '1', 'registrado_por_usuario_id'
      UNION ALL
      SELECT 'ix_dev_clas_reemplaza', '1', 'reemplaza_id'
    ) e LEFT JOIN (
      SELECT INDEX_NAME, NON_UNIQUE,
             GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX SEPARATOR ',') AS cols,
             SUM(SUB_PART IS NOT NULL OR `COLLATION` <> 'A') AS variantes,
             MIN(INDEX_TYPE) AS tipo
      FROM information_schema.STATISTICS
      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_clasificacion'
      GROUP BY INDEX_NAME, NON_UNIQUE
    ) i ON i.INDEX_NAME = e.nombre
    WHERE i.INDEX_NAME IS NULL OR (i.INDEX_NAME IS NOT NULL AND NOT (
      i.NON_UNIQUE = e.no_unico AND i.cols = e.cols AND i.variantes = 0 AND i.tipo = 'BTREE'))
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Indice incompatible: devolucion_clasificacion';
  END IF;
  IF EXISTS (
    SELECT 1 FROM (
      SELECT 'fk_dev_clas_recepcion_item' AS nombre, 'recepcion_item_id' AS columna, 'devolucion_recepcion_item' AS padre
      UNION ALL
      SELECT 'fk_dev_clas_evaluacion', 'evaluacion_id', 'devolucion_calidad_evaluacion'
      UNION ALL
      SELECT 'fk_dev_clas_destino_fisico', 'destino_fisico_id', 'devolucion_destino_fisico'
      UNION ALL
      SELECT 'fk_dev_clas_equivalencia', 'equivalencia_id', 'devolucion_equivalencia'
      UNION ALL
      SELECT 'fk_dev_clas_registrado_por', 'registrado_por_usuario_id', 'usuario'
      UNION ALL
      SELECT 'fk_dev_clas_reemplaza', 'reemplaza_id', 'devolucion_clasificacion'
    ) e LEFT JOIN (
      SELECT f.CONSTRAINT_NAME, COUNT(*) AS partes,
             MIN(k.COLUMN_NAME) AS columna, MIN(k.REFERENCED_TABLE_NAME) AS padre,
             MIN(k.REFERENCED_COLUMN_NAME) AS clave, MIN(k.REFERENCED_TABLE_SCHEMA) AS esquema,
             MIN(f.UPDATE_RULE) AS al_actualizar, MIN(f.DELETE_RULE) AS al_borrar
      FROM information_schema.REFERENTIAL_CONSTRAINTS f JOIN information_schema.KEY_COLUMN_USAGE k
        ON k.CONSTRAINT_SCHEMA = f.CONSTRAINT_SCHEMA AND k.TABLE_NAME = f.TABLE_NAME
        AND k.CONSTRAINT_NAME = f.CONSTRAINT_NAME
      WHERE f.CONSTRAINT_SCHEMA = DATABASE() AND f.TABLE_NAME = 'devolucion_clasificacion'
      GROUP BY f.CONSTRAINT_NAME
    ) f ON f.CONSTRAINT_NAME = e.nombre
    WHERE f.CONSTRAINT_NAME IS NULL OR (f.CONSTRAINT_NAME IS NOT NULL AND NOT (
      f.partes = 1 AND f.columna = e.columna AND f.padre = e.padre AND f.clave = 'id'
      AND f.esquema = DATABASE() AND f.al_actualizar = 'RESTRICT' AND f.al_borrar = 'RESTRICT'))
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Clave foranea incompatible: devolucion_clasificacion';
  END IF;
  IF EXISTS (
    SELECT 1 FROM (
      SELECT 'ck_dev_clas_cantidad' AS nombre, 'cantidad>0andchar_length(trim(unidad))>0' AS expresion, NULL AS alterna1, NULL AS alterna2, NULL AS alterna3
    ) e LEFT JOIN information_schema.CHECK_CONSTRAINTS c
      ON c.CONSTRAINT_SCHEMA = DATABASE() AND c.TABLE_NAME = 'devolucion_clasificacion' AND c.CONSTRAINT_NAME = e.nombre
    WHERE c.CONSTRAINT_NAME IS NULL OR (c.CONSTRAINT_NAME IS NOT NULL AND NOT (
      LOWER(REGEXP_REPLACE(c.CHECK_CLAUSE, CONCAT(CHAR(39), '[^', CHAR(39), ']*', CHAR(39), '(*SKIP)(*F)|[[:space:]`]'), '')) IN (e.expresion, CONCAT('(', e.expresion, ')'),
        COALESCE(e.alterna1,e.expresion), COALESCE(e.alterna2,e.expresion), COALESCE(e.alterna3,e.expresion))))
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'CHECK incompatible: devolucion_clasificacion';
  END IF;
  IF NOT EXISTS (SELECT 1 FROM information_schema.TABLES
      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_documento_imputacion'
        AND ENGINE = 'InnoDB' AND TABLE_TYPE = 'BASE TABLE' AND TABLE_COLLATION = 'utf8mb4_general_ci') THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Estructura, motor o cotejo incompatible: devolucion_documento_imputacion';
  END IF;
  IF EXISTS (
    SELECT 1 FROM (
      SELECT 'id' AS nombre, 'bigint(20) unsigned' AS tipo, 'NO' AS nulo, '' AS pred, 'auto_increment' AS extra, '' AS cotejo, NULL AS nulo_previo, NULL AS pred_previo
      UNION ALL
      SELECT 'resolucion_item_id', 'bigint(20) unsigned', 'YES', 'NULL', '', '', NULL, NULL
      UNION ALL
      SELECT 'documento_linea_id', 'bigint(20) unsigned', 'NO', '', '', '', NULL, NULL
      UNION ALL
      SELECT 'cantidad_operacion', 'decimal(15,4)', 'NO', '', '', '', NULL, NULL
      UNION ALL
      SELECT 'cantidad_documento', 'decimal(15,4)', 'NO', '', '', '', NULL, NULL
      UNION ALL
      SELECT 'equivalencia_id', 'bigint(20) unsigned', 'YES', 'NULL', '', '', NULL, NULL
      UNION ALL
      SELECT 'creado_en', 'datetime', 'NO', 'current_timestamp()', '', '', NULL, NULL
      UNION ALL
      SELECT 'movimiento_item_id', 'bigint(20) unsigned', 'YES', 'NULL', '', '', NULL, NULL
      UNION ALL
      SELECT 'devolucion_item_id', 'bigint(20) unsigned', 'YES', 'NULL', '', '', NULL, NULL
      UNION ALL
      SELECT 'imputacion_origen_id', 'bigint(20) unsigned', 'YES', 'NULL', '', '', NULL, NULL
    ) e
    LEFT JOIN information_schema.COLUMNS c
      ON c.TABLE_SCHEMA = DATABASE() AND c.TABLE_NAME = 'devolucion_documento_imputacion' AND c.COLUMN_NAME = e.nombre
    WHERE c.COLUMN_NAME IS NULL OR (c.COLUMN_NAME IS NOT NULL AND NOT (
      BINARY c.COLUMN_TYPE = BINARY e.tipo AND COALESCE(c.COLLATION_NAME, '') = e.cotejo AND c.EXTRA = e.extra
      AND ((c.IS_NULLABLE = e.nulo AND BINARY COALESCE(c.COLUMN_DEFAULT, '') = BINARY e.pred)
        OR (e.nulo_previo IS NOT NULL AND c.IS_NULLABLE = e.nulo_previo
            AND BINARY COALESCE(c.COLUMN_DEFAULT, '') = BINARY e.pred_previo))))
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Definicion de columnas incompatible: devolucion_documento_imputacion';
  END IF;
  IF EXISTS (
    SELECT 1 FROM (
      SELECT 'PRIMARY' AS nombre, '0' AS no_unico, 'id' AS cols
      UNION ALL
      SELECT 'uq_dev_imp_origen', '0', 'devolucion_item_id,documento_linea_id'
      UNION ALL
      SELECT 'uq_dev_imp_resolucion', '0', 'resolucion_item_id,documento_linea_id,imputacion_origen_id'
      UNION ALL
      SELECT 'uq_dev_imp_movimiento', '0', 'movimiento_item_id,documento_linea_id'
      UNION ALL
      SELECT 'ix_dev_imp_documento_linea', '1', 'documento_linea_id'
      UNION ALL
      SELECT 'ix_dev_imp_equivalencia', '1', 'equivalencia_id'
      UNION ALL
      SELECT 'ix_dev_imp_imputacion_origen', '1', 'imputacion_origen_id'
    ) e LEFT JOIN (
      SELECT INDEX_NAME, NON_UNIQUE,
             GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX SEPARATOR ',') AS cols,
             SUM(SUB_PART IS NOT NULL OR `COLLATION` <> 'A') AS variantes,
             MIN(INDEX_TYPE) AS tipo
      FROM information_schema.STATISTICS
      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_documento_imputacion'
      GROUP BY INDEX_NAME, NON_UNIQUE
    ) i ON i.INDEX_NAME = e.nombre
    WHERE i.INDEX_NAME IS NULL OR (i.INDEX_NAME IS NOT NULL AND NOT (
      i.NON_UNIQUE = e.no_unico AND i.cols = e.cols AND i.variantes = 0 AND i.tipo = 'BTREE'))
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Indice incompatible: devolucion_documento_imputacion';
  END IF;
  IF EXISTS (
    SELECT 1 FROM (
      SELECT 'fk_dev_imp_resolucion_item' AS nombre, 'resolucion_item_id' AS columna, 'devolucion_resolucion_item' AS padre
      UNION ALL
      SELECT 'fk_dev_imp_documento_linea', 'documento_linea_id', 'devolucion_documento_linea'
      UNION ALL
      SELECT 'fk_dev_imp_equivalencia', 'equivalencia_id', 'devolucion_equivalencia'
      UNION ALL
      SELECT 'fk_dev_imp_movimiento_item', 'movimiento_item_id', 'devolucion_movimiento_item'
      UNION ALL
      SELECT 'fk_dev_imp_devolucion_item', 'devolucion_item_id', 'devolucion_item'
      UNION ALL
      SELECT 'fk_dev_imp_imputacion_origen', 'imputacion_origen_id', 'devolucion_documento_imputacion'
    ) e LEFT JOIN (
      SELECT f.CONSTRAINT_NAME, COUNT(*) AS partes,
             MIN(k.COLUMN_NAME) AS columna, MIN(k.REFERENCED_TABLE_NAME) AS padre,
             MIN(k.REFERENCED_COLUMN_NAME) AS clave, MIN(k.REFERENCED_TABLE_SCHEMA) AS esquema,
             MIN(f.UPDATE_RULE) AS al_actualizar, MIN(f.DELETE_RULE) AS al_borrar
      FROM information_schema.REFERENTIAL_CONSTRAINTS f JOIN information_schema.KEY_COLUMN_USAGE k
        ON k.CONSTRAINT_SCHEMA = f.CONSTRAINT_SCHEMA AND k.TABLE_NAME = f.TABLE_NAME
        AND k.CONSTRAINT_NAME = f.CONSTRAINT_NAME
      WHERE f.CONSTRAINT_SCHEMA = DATABASE() AND f.TABLE_NAME = 'devolucion_documento_imputacion'
      GROUP BY f.CONSTRAINT_NAME
    ) f ON f.CONSTRAINT_NAME = e.nombre
    WHERE f.CONSTRAINT_NAME IS NULL OR (f.CONSTRAINT_NAME IS NOT NULL AND NOT (
      f.partes = 1 AND f.columna = e.columna AND f.padre = e.padre AND f.clave = 'id'
      AND f.esquema = DATABASE() AND f.al_actualizar = 'RESTRICT' AND f.al_borrar = 'RESTRICT'))
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Clave foranea incompatible: devolucion_documento_imputacion';
  END IF;
  IF EXISTS (
    SELECT 1 FROM (
      SELECT 'ck_dev_imp_cantidad' AS nombre, 'cantidad_operacion>0andcantidad_documento>0' AS expresion, NULL AS alterna1, NULL AS alterna2, NULL AS alterna3
      UNION ALL
      SELECT 'ck_dev_imp_operacion', '(devolucion_item_idisnotnull)+(resolucion_item_idisnotnull)+(movimiento_item_idisnotnull)=1', NULL, NULL, NULL
      UNION ALL
      SELECT 'ck_dev_imp_enlace', '(resolucion_item_idisnull)=(imputacion_origen_idisnull)', 'resolucion_item_idisnull=(imputacion_origen_idisnull)', '(resolucion_item_idisnull)=imputacion_origen_idisnull', 'resolucion_item_idisnull=imputacion_origen_idisnull'
    ) e LEFT JOIN information_schema.CHECK_CONSTRAINTS c
      ON c.CONSTRAINT_SCHEMA = DATABASE() AND c.TABLE_NAME = 'devolucion_documento_imputacion' AND c.CONSTRAINT_NAME = e.nombre
    WHERE c.CONSTRAINT_NAME IS NULL OR (c.CONSTRAINT_NAME IS NOT NULL AND NOT (
      LOWER(REGEXP_REPLACE(c.CHECK_CLAUSE, CONCAT(CHAR(39), '[^', CHAR(39), ']*', CHAR(39), '(*SKIP)(*F)|[[:space:]`]'), '')) IN (e.expresion, CONCAT('(', e.expresion, ')'),
        COALESCE(e.alterna1,e.expresion), COALESCE(e.alterna2,e.expresion), COALESCE(e.alterna3,e.expresion))))
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'CHECK incompatible: devolucion_documento_imputacion';
  END IF;
  IF EXISTS (
    SELECT 1 FROM (
      SELECT 'recepcion_finalizada_en' AS nombre, 'datetime' AS tipo, 'YES' AS nulo, 'NULL' AS pred, '' AS extra, '' AS cotejo, NULL AS nulo_previo, NULL AS pred_previo
      UNION ALL
      SELECT 'recepcion_finalizada_por_usuario_id', 'bigint(20)', 'YES', 'NULL', '', '', NULL, NULL
    ) e
    LEFT JOIN information_schema.COLUMNS c
      ON c.TABLE_SCHEMA = DATABASE() AND c.TABLE_NAME = 'devolucion' AND c.COLUMN_NAME = e.nombre
    WHERE c.COLUMN_NAME IS NULL OR (c.COLUMN_NAME IS NOT NULL AND NOT (
      BINARY c.COLUMN_TYPE = BINARY e.tipo AND COALESCE(c.COLLATION_NAME, '') = e.cotejo AND c.EXTRA = e.extra
      AND ((c.IS_NULLABLE = e.nulo AND BINARY COALESCE(c.COLUMN_DEFAULT, '') = BINARY e.pred)
        OR (e.nulo_previo IS NOT NULL AND c.IS_NULLABLE = e.nulo_previo
            AND BINARY COALESCE(c.COLUMN_DEFAULT, '') = BINARY e.pred_previo))))
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Definicion de columnas incompatible: devolucion';
  END IF;
  IF EXISTS (
    SELECT 1 FROM (
      SELECT 'ix_dev_recepcion_finalizada_por' AS nombre, '1' AS no_unico, 'recepcion_finalizada_por_usuario_id' AS cols
    ) e LEFT JOIN (
      SELECT INDEX_NAME, NON_UNIQUE,
             GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX SEPARATOR ',') AS cols,
             SUM(SUB_PART IS NOT NULL OR `COLLATION` <> 'A') AS variantes,
             MIN(INDEX_TYPE) AS tipo
      FROM information_schema.STATISTICS
      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion'
      GROUP BY INDEX_NAME, NON_UNIQUE
    ) i ON i.INDEX_NAME = e.nombre
    WHERE i.INDEX_NAME IS NULL OR (i.INDEX_NAME IS NOT NULL AND NOT (
      i.NON_UNIQUE = e.no_unico AND i.cols = e.cols AND i.variantes = 0 AND i.tipo = 'BTREE'))
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Indice incompatible: devolucion';
  END IF;
  IF EXISTS (
    SELECT 1 FROM (
      SELECT 'fk_dev_recepcion_finalizada_por' AS nombre, 'recepcion_finalizada_por_usuario_id' AS columna, 'usuario' AS padre
    ) e LEFT JOIN (
      SELECT f.CONSTRAINT_NAME, COUNT(*) AS partes,
             MIN(k.COLUMN_NAME) AS columna, MIN(k.REFERENCED_TABLE_NAME) AS padre,
             MIN(k.REFERENCED_COLUMN_NAME) AS clave, MIN(k.REFERENCED_TABLE_SCHEMA) AS esquema,
             MIN(f.UPDATE_RULE) AS al_actualizar, MIN(f.DELETE_RULE) AS al_borrar
      FROM information_schema.REFERENTIAL_CONSTRAINTS f JOIN information_schema.KEY_COLUMN_USAGE k
        ON k.CONSTRAINT_SCHEMA = f.CONSTRAINT_SCHEMA AND k.TABLE_NAME = f.TABLE_NAME
        AND k.CONSTRAINT_NAME = f.CONSTRAINT_NAME
      WHERE f.CONSTRAINT_SCHEMA = DATABASE() AND f.TABLE_NAME = 'devolucion'
      GROUP BY f.CONSTRAINT_NAME
    ) f ON f.CONSTRAINT_NAME = e.nombre
    WHERE f.CONSTRAINT_NAME IS NULL OR (f.CONSTRAINT_NAME IS NOT NULL AND NOT (
      f.partes = 1 AND f.columna = e.columna AND f.padre = e.padre AND f.clave = 'id'
      AND f.esquema = DATABASE() AND f.al_actualizar = 'RESTRICT' AND f.al_borrar = 'RESTRICT'))
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Clave foranea incompatible: devolucion';
  END IF;
  IF EXISTS (
    SELECT 1 FROM (
      SELECT 'ck_dev_recepcion_finalizada' AS nombre, '(recepcion_finalizada_enisnull)=(recepcion_finalizada_por_usuario_idisnull)' AS expresion, 'recepcion_finalizada_enisnull=(recepcion_finalizada_por_usuario_idisnull)' AS alterna1, '(recepcion_finalizada_enisnull)=recepcion_finalizada_por_usuario_idisnull' AS alterna2, 'recepcion_finalizada_enisnull=recepcion_finalizada_por_usuario_idisnull' AS alterna3
    ) e LEFT JOIN information_schema.CHECK_CONSTRAINTS c
      ON c.CONSTRAINT_SCHEMA = DATABASE() AND c.TABLE_NAME = 'devolucion' AND c.CONSTRAINT_NAME = e.nombre
    WHERE c.CONSTRAINT_NAME IS NULL OR (c.CONSTRAINT_NAME IS NOT NULL AND NOT (
      LOWER(REGEXP_REPLACE(c.CHECK_CLAUSE, CONCAT(CHAR(39), '[^', CHAR(39), ']*', CHAR(39), '(*SKIP)(*F)|[[:space:]`]'), '')) IN (e.expresion, CONCAT('(', e.expresion, ')'),
        COALESCE(e.alterna1,e.expresion), COALESCE(e.alterna2,e.expresion), COALESCE(e.alterna3,e.expresion))))
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'CHECK incompatible: devolucion';
  END IF;

  IF EXISTS (
    SELECT 1 FROM (
      SELECT 'cantidad_no_recibida' AS nombre, 'decimal(15,4)' AS tipo, 'NO' AS nulo, '0.0000' AS pred, '' AS extra, '' AS cotejo, NULL AS nulo_previo, NULL AS pred_previo
      UNION ALL
      SELECT 'motivo_no_recibida', 'text', 'YES', 'NULL', '', 'utf8mb4_general_ci', NULL, NULL
      UNION ALL
      SELECT 'no_recibida_por_usuario_id', 'bigint(20)', 'YES', 'NULL', '', '', NULL, NULL
    ) e
    LEFT JOIN information_schema.COLUMNS c
      ON c.TABLE_SCHEMA = DATABASE() AND c.TABLE_NAME = 'devolucion_item' AND c.COLUMN_NAME = e.nombre
    WHERE c.COLUMN_NAME IS NULL OR (c.COLUMN_NAME IS NOT NULL AND NOT (
      BINARY c.COLUMN_TYPE = BINARY e.tipo AND COALESCE(c.COLLATION_NAME, '') = e.cotejo AND c.EXTRA = e.extra
      AND ((c.IS_NULLABLE = e.nulo AND BINARY COALESCE(c.COLUMN_DEFAULT, '') = BINARY e.pred)
        OR (e.nulo_previo IS NOT NULL AND c.IS_NULLABLE = e.nulo_previo
            AND BINARY COALESCE(c.COLUMN_DEFAULT, '') = BINARY e.pred_previo))))
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Definicion de columnas incompatible: devolucion_item';
  END IF;
  IF EXISTS (
    SELECT 1 FROM (
      SELECT 'ix_dev_item_no_recibida_por' AS nombre, '1' AS no_unico, 'no_recibida_por_usuario_id' AS cols
    ) e LEFT JOIN (
      SELECT INDEX_NAME, NON_UNIQUE,
             GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX SEPARATOR ',') AS cols,
             SUM(SUB_PART IS NOT NULL OR `COLLATION` <> 'A') AS variantes,
             MIN(INDEX_TYPE) AS tipo
      FROM information_schema.STATISTICS
      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_item'
      GROUP BY INDEX_NAME, NON_UNIQUE
    ) i ON i.INDEX_NAME = e.nombre
    WHERE i.INDEX_NAME IS NULL OR (i.INDEX_NAME IS NOT NULL AND NOT (
      i.NON_UNIQUE = e.no_unico AND i.cols = e.cols AND i.variantes = 0 AND i.tipo = 'BTREE'))
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Indice incompatible: devolucion_item';
  END IF;
  IF EXISTS (
    SELECT 1 FROM (
      SELECT 'fk_dev_item_no_recibida_por' AS nombre, 'no_recibida_por_usuario_id' AS columna, 'usuario' AS padre
    ) e LEFT JOIN (
      SELECT f.CONSTRAINT_NAME, COUNT(*) AS partes,
             MIN(k.COLUMN_NAME) AS columna, MIN(k.REFERENCED_TABLE_NAME) AS padre,
             MIN(k.REFERENCED_COLUMN_NAME) AS clave, MIN(k.REFERENCED_TABLE_SCHEMA) AS esquema,
             MIN(f.UPDATE_RULE) AS al_actualizar, MIN(f.DELETE_RULE) AS al_borrar
      FROM information_schema.REFERENTIAL_CONSTRAINTS f JOIN information_schema.KEY_COLUMN_USAGE k
        ON k.CONSTRAINT_SCHEMA = f.CONSTRAINT_SCHEMA AND k.TABLE_NAME = f.TABLE_NAME
        AND k.CONSTRAINT_NAME = f.CONSTRAINT_NAME
      WHERE f.CONSTRAINT_SCHEMA = DATABASE() AND f.TABLE_NAME = 'devolucion_item'
      GROUP BY f.CONSTRAINT_NAME
    ) f ON f.CONSTRAINT_NAME = e.nombre
    WHERE f.CONSTRAINT_NAME IS NULL OR (f.CONSTRAINT_NAME IS NOT NULL AND NOT (
      f.partes = 1 AND f.columna = e.columna AND f.padre = e.padre AND f.clave = 'id'
      AND f.esquema = DATABASE() AND f.al_actualizar = 'RESTRICT' AND f.al_borrar = 'RESTRICT'))
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Clave foranea incompatible: devolucion_item';
  END IF;
  IF EXISTS (
    SELECT 1 FROM (
      SELECT 'ck_dev_item_no_recibida_cantidad' AS nombre, 'cantidad_no_recibida>=0' AS expresion, NULL AS alterna1, NULL AS alterna2, NULL AS alterna3
      UNION ALL
      SELECT 'ck_dev_item_no_recibida_motivo', 'cantidad_no_recibida=0orchar_length(trim(coalesce(motivo_no_recibida,'''')))>0andno_recibida_por_usuario_idisnotnull', NULL, NULL, NULL
    ) e LEFT JOIN information_schema.CHECK_CONSTRAINTS c
      ON c.CONSTRAINT_SCHEMA = DATABASE() AND c.TABLE_NAME = 'devolucion_item' AND c.CONSTRAINT_NAME = e.nombre
    WHERE c.CONSTRAINT_NAME IS NULL OR (c.CONSTRAINT_NAME IS NOT NULL AND NOT (
      LOWER(REGEXP_REPLACE(c.CHECK_CLAUSE, CONCAT(CHAR(39), '[^', CHAR(39), ']*', CHAR(39), '(*SKIP)(*F)|[[:space:]`]'), '')) IN (e.expresion, CONCAT('(', e.expresion, ')'),
        COALESCE(e.alterna1,e.expresion), COALESCE(e.alterna2,e.expresion), COALESCE(e.alterna3,e.expresion))))
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'CHECK incompatible: devolucion_item';
  END IF;

  IF EXISTS (
    SELECT 1 FROM (
      SELECT 'condicion_fisica' AS nombre, 'enum(''SELLADO_APTO'',''ABIERTO'',''DANADO'',''EN_DUDA'')' AS tipo, 'YES' AS nulo, 'NULL' AS pred, '' AS extra, 'utf8mb4_general_ci' AS cotejo, NULL AS nulo_previo, NULL AS pred_previo
      UNION ALL
      SELECT 'unidad_recibida', 'varchar(30)', 'YES', 'NULL', '', 'utf8mb4_general_ci', NULL, NULL
      UNION ALL
      SELECT 'equivalencia_id', 'bigint(20) unsigned', 'YES', 'NULL', '', '', NULL, NULL
      UNION ALL
      SELECT 'destino_inicial_id', 'int(10) unsigned', 'YES', 'NULL', '', '', NULL, NULL
      UNION ALL
      SELECT 'motivo_diferencia', 'text', 'YES', 'NULL', '', 'utf8mb4_general_ci', NULL, NULL
    ) e
    LEFT JOIN information_schema.COLUMNS c
      ON c.TABLE_SCHEMA = DATABASE() AND c.TABLE_NAME = 'devolucion_recepcion_item' AND c.COLUMN_NAME = e.nombre
    WHERE c.COLUMN_NAME IS NULL OR (c.COLUMN_NAME IS NOT NULL AND NOT (
      BINARY c.COLUMN_TYPE = BINARY e.tipo AND COALESCE(c.COLLATION_NAME, '') = e.cotejo AND c.EXTRA = e.extra
      AND ((c.IS_NULLABLE = e.nulo AND BINARY COALESCE(c.COLUMN_DEFAULT, '') = BINARY e.pred)
        OR (e.nulo_previo IS NOT NULL AND c.IS_NULLABLE = e.nulo_previo
            AND BINARY COALESCE(c.COLUMN_DEFAULT, '') = BINARY e.pred_previo))))
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Definicion de columnas incompatible: devolucion_recepcion_item';
  END IF;
  IF EXISTS (
    SELECT 1 FROM (
      SELECT 'ix_dev_ri_equivalencia' AS nombre, '1' AS no_unico, 'equivalencia_id' AS cols
      UNION ALL
      SELECT 'ix_dev_ri_destino_inicial', '1', 'destino_inicial_id'
    ) e LEFT JOIN (
      SELECT INDEX_NAME, NON_UNIQUE,
             GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX SEPARATOR ',') AS cols,
             SUM(SUB_PART IS NOT NULL OR `COLLATION` <> 'A') AS variantes,
             MIN(INDEX_TYPE) AS tipo
      FROM information_schema.STATISTICS
      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_recepcion_item'
      GROUP BY INDEX_NAME, NON_UNIQUE
    ) i ON i.INDEX_NAME = e.nombre
    WHERE i.INDEX_NAME IS NULL OR (i.INDEX_NAME IS NOT NULL AND NOT (
      i.NON_UNIQUE = e.no_unico AND i.cols = e.cols AND i.variantes = 0 AND i.tipo = 'BTREE'))
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Indice incompatible: devolucion_recepcion_item';
  END IF;
  IF EXISTS (
    SELECT 1 FROM (
      SELECT 'fk_dev_ri_equivalencia' AS nombre, 'equivalencia_id' AS columna, 'devolucion_equivalencia' AS padre
      UNION ALL
      SELECT 'fk_dev_ri_destino_inicial', 'destino_inicial_id', 'devolucion_destino_fisico'
    ) e LEFT JOIN (
      SELECT f.CONSTRAINT_NAME, COUNT(*) AS partes,
             MIN(k.COLUMN_NAME) AS columna, MIN(k.REFERENCED_TABLE_NAME) AS padre,
             MIN(k.REFERENCED_COLUMN_NAME) AS clave, MIN(k.REFERENCED_TABLE_SCHEMA) AS esquema,
             MIN(f.UPDATE_RULE) AS al_actualizar, MIN(f.DELETE_RULE) AS al_borrar
      FROM information_schema.REFERENTIAL_CONSTRAINTS f JOIN information_schema.KEY_COLUMN_USAGE k
        ON k.CONSTRAINT_SCHEMA = f.CONSTRAINT_SCHEMA AND k.TABLE_NAME = f.TABLE_NAME
        AND k.CONSTRAINT_NAME = f.CONSTRAINT_NAME
      WHERE f.CONSTRAINT_SCHEMA = DATABASE() AND f.TABLE_NAME = 'devolucion_recepcion_item'
      GROUP BY f.CONSTRAINT_NAME
    ) f ON f.CONSTRAINT_NAME = e.nombre
    WHERE f.CONSTRAINT_NAME IS NULL OR (f.CONSTRAINT_NAME IS NOT NULL AND NOT (
      f.partes = 1 AND f.columna = e.columna AND f.padre = e.padre AND f.clave = 'id'
      AND f.esquema = DATABASE() AND f.al_actualizar = 'RESTRICT' AND f.al_borrar = 'RESTRICT'))
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Clave foranea incompatible: devolucion_recepcion_item';
  END IF;

  IF EXISTS (
    SELECT 1 FROM (
      SELECT 'unidad_efectiva' AS nombre, 'varchar(30)' AS tipo, 'YES' AS nulo, 'NULL' AS pred, '' AS extra, 'utf8mb4_general_ci' AS cotejo, NULL AS nulo_previo, NULL AS pred_previo
      UNION ALL
      SELECT 'equivalencia_id', 'bigint(20) unsigned', 'YES', 'NULL', '', '', NULL, NULL
    ) e
    LEFT JOIN information_schema.COLUMNS c
      ON c.TABLE_SCHEMA = DATABASE() AND c.TABLE_NAME = 'devolucion_calidad_evaluacion' AND c.COLUMN_NAME = e.nombre
    WHERE c.COLUMN_NAME IS NULL OR (c.COLUMN_NAME IS NOT NULL AND NOT (
      BINARY c.COLUMN_TYPE = BINARY e.tipo AND COALESCE(c.COLLATION_NAME, '') = e.cotejo AND c.EXTRA = e.extra
      AND ((c.IS_NULLABLE = e.nulo AND BINARY COALESCE(c.COLUMN_DEFAULT, '') = BINARY e.pred)
        OR (e.nulo_previo IS NOT NULL AND c.IS_NULLABLE = e.nulo_previo
            AND BINARY COALESCE(c.COLUMN_DEFAULT, '') = BINARY e.pred_previo))))
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Definicion de columnas incompatible: devolucion_calidad_evaluacion';
  END IF;
  IF EXISTS (
    SELECT 1 FROM (
      SELECT 'ix_dev_cal_equivalencia' AS nombre, '1' AS no_unico, 'equivalencia_id' AS cols
    ) e LEFT JOIN (
      SELECT INDEX_NAME, NON_UNIQUE,
             GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX SEPARATOR ',') AS cols,
             SUM(SUB_PART IS NOT NULL OR `COLLATION` <> 'A') AS variantes,
             MIN(INDEX_TYPE) AS tipo
      FROM information_schema.STATISTICS
      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_calidad_evaluacion'
      GROUP BY INDEX_NAME, NON_UNIQUE
    ) i ON i.INDEX_NAME = e.nombre
    WHERE i.INDEX_NAME IS NULL OR (i.INDEX_NAME IS NOT NULL AND NOT (
      i.NON_UNIQUE = e.no_unico AND i.cols = e.cols AND i.variantes = 0 AND i.tipo = 'BTREE'))
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Indice incompatible: devolucion_calidad_evaluacion';
  END IF;
  IF EXISTS (
    SELECT 1 FROM (
      SELECT 'fk_dev_cal_equivalencia' AS nombre, 'equivalencia_id' AS columna, 'devolucion_equivalencia' AS padre
    ) e LEFT JOIN (
      SELECT f.CONSTRAINT_NAME, COUNT(*) AS partes,
             MIN(k.COLUMN_NAME) AS columna, MIN(k.REFERENCED_TABLE_NAME) AS padre,
             MIN(k.REFERENCED_COLUMN_NAME) AS clave, MIN(k.REFERENCED_TABLE_SCHEMA) AS esquema,
             MIN(f.UPDATE_RULE) AS al_actualizar, MIN(f.DELETE_RULE) AS al_borrar
      FROM information_schema.REFERENTIAL_CONSTRAINTS f JOIN information_schema.KEY_COLUMN_USAGE k
        ON k.CONSTRAINT_SCHEMA = f.CONSTRAINT_SCHEMA AND k.TABLE_NAME = f.TABLE_NAME
        AND k.CONSTRAINT_NAME = f.CONSTRAINT_NAME
      WHERE f.CONSTRAINT_SCHEMA = DATABASE() AND f.TABLE_NAME = 'devolucion_calidad_evaluacion'
      GROUP BY f.CONSTRAINT_NAME
    ) f ON f.CONSTRAINT_NAME = e.nombre
    WHERE f.CONSTRAINT_NAME IS NULL OR (f.CONSTRAINT_NAME IS NOT NULL AND NOT (
      f.partes = 1 AND f.columna = e.columna AND f.padre = e.padre AND f.clave = 'id'
      AND f.esquema = DATABASE() AND f.al_actualizar = 'RESTRICT' AND f.al_borrar = 'RESTRICT'))
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Clave foranea incompatible: devolucion_calidad_evaluacion';
  END IF;

  IF EXISTS (
    SELECT 1 FROM (
      SELECT 'tipo_operacion' AS nombre, 'enum(''INGRESO'',''TRASLADO'',''CONSUMO_INTERNO'')' AS tipo, 'YES' AS nulo, 'NULL' AS pred, '' AS extra, 'utf8mb4_general_ci' AS cotejo, NULL AS nulo_previo, NULL AS pred_previo
      UNION ALL
      SELECT 'origen_fisico_id', 'int(10) unsigned', 'YES', 'NULL', '', '', NULL, NULL
      UNION ALL
      SELECT 'estado_verificacion', 'enum(''PENDIENTE'',''VERIFICADO'',''OBSERVADO'',''SIMULADO'')', 'NO', '''PENDIENTE''', '', 'utf8mb4_general_ci', NULL, NULL
      UNION ALL
      SELECT 'verificado_en', 'datetime', 'YES', 'NULL', '', '', NULL, NULL
      UNION ALL
      SELECT 'verificado_por_usuario_id', 'bigint(20)', 'YES', 'NULL', '', '', NULL, NULL
      UNION ALL
      SELECT 'confirmado_en', 'datetime', 'YES', 'NULL', '', '', NULL, NULL
      UNION ALL
      SELECT 'confirmado_por_usuario_id', 'bigint(20)', 'YES', 'NULL', '', '', NULL, NULL
      UNION ALL
      SELECT 'revierte_movimiento_id', 'bigint(20) unsigned', 'YES', 'NULL', '', '', NULL, NULL
    ) e
    LEFT JOIN information_schema.COLUMNS c
      ON c.TABLE_SCHEMA = DATABASE() AND c.TABLE_NAME = 'devolucion_movimiento' AND c.COLUMN_NAME = e.nombre
    WHERE c.COLUMN_NAME IS NULL OR (c.COLUMN_NAME IS NOT NULL AND NOT (
      BINARY c.COLUMN_TYPE = BINARY e.tipo AND COALESCE(c.COLLATION_NAME, '') = e.cotejo AND c.EXTRA = e.extra
      AND ((c.IS_NULLABLE = e.nulo AND BINARY COALESCE(c.COLUMN_DEFAULT, '') = BINARY e.pred)
        OR (e.nulo_previo IS NOT NULL AND c.IS_NULLABLE = e.nulo_previo
            AND BINARY COALESCE(c.COLUMN_DEFAULT, '') = BINARY e.pred_previo))))
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Definicion de columnas incompatible: devolucion_movimiento';
  END IF;
  IF EXISTS (
    SELECT 1 FROM (
      SELECT 'ix_dev_mov_origen_fisico' AS nombre, '1' AS no_unico, 'origen_fisico_id' AS cols
      UNION ALL
      SELECT 'ix_dev_mov_verificado_por', '1', 'verificado_por_usuario_id'
      UNION ALL
      SELECT 'ix_dev_mov_confirmado_por', '1', 'confirmado_por_usuario_id'
      UNION ALL
      SELECT 'ix_dev_mov_revierte_movimiento', '1', 'revierte_movimiento_id'
    ) e LEFT JOIN (
      SELECT INDEX_NAME, NON_UNIQUE,
             GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX SEPARATOR ',') AS cols,
             SUM(SUB_PART IS NOT NULL OR `COLLATION` <> 'A') AS variantes,
             MIN(INDEX_TYPE) AS tipo
      FROM information_schema.STATISTICS
      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_movimiento'
      GROUP BY INDEX_NAME, NON_UNIQUE
    ) i ON i.INDEX_NAME = e.nombre
    WHERE i.INDEX_NAME IS NULL OR (i.INDEX_NAME IS NOT NULL AND NOT (
      i.NON_UNIQUE = e.no_unico AND i.cols = e.cols AND i.variantes = 0 AND i.tipo = 'BTREE'))
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Indice incompatible: devolucion_movimiento';
  END IF;
  IF EXISTS (
    SELECT 1 FROM (
      SELECT 'fk_dev_mov_origen_fisico' AS nombre, 'origen_fisico_id' AS columna, 'devolucion_destino_fisico' AS padre
      UNION ALL
      SELECT 'fk_dev_mov_verificado_por', 'verificado_por_usuario_id', 'usuario'
      UNION ALL
      SELECT 'fk_dev_mov_confirmado_por', 'confirmado_por_usuario_id', 'usuario'
      UNION ALL
      SELECT 'fk_dev_mov_revierte_movimiento', 'revierte_movimiento_id', 'devolucion_movimiento'
    ) e LEFT JOIN (
      SELECT f.CONSTRAINT_NAME, COUNT(*) AS partes,
             MIN(k.COLUMN_NAME) AS columna, MIN(k.REFERENCED_TABLE_NAME) AS padre,
             MIN(k.REFERENCED_COLUMN_NAME) AS clave, MIN(k.REFERENCED_TABLE_SCHEMA) AS esquema,
             MIN(f.UPDATE_RULE) AS al_actualizar, MIN(f.DELETE_RULE) AS al_borrar
      FROM information_schema.REFERENTIAL_CONSTRAINTS f JOIN information_schema.KEY_COLUMN_USAGE k
        ON k.CONSTRAINT_SCHEMA = f.CONSTRAINT_SCHEMA AND k.TABLE_NAME = f.TABLE_NAME
        AND k.CONSTRAINT_NAME = f.CONSTRAINT_NAME
      WHERE f.CONSTRAINT_SCHEMA = DATABASE() AND f.TABLE_NAME = 'devolucion_movimiento'
      GROUP BY f.CONSTRAINT_NAME
    ) f ON f.CONSTRAINT_NAME = e.nombre
    WHERE f.CONSTRAINT_NAME IS NULL OR (f.CONSTRAINT_NAME IS NOT NULL AND NOT (
      f.partes = 1 AND f.columna = e.columna AND f.padre = e.padre AND f.clave = 'id'
      AND f.esquema = DATABASE() AND f.al_actualizar = 'RESTRICT' AND f.al_borrar = 'RESTRICT'))
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Clave foranea incompatible: devolucion_movimiento';
  END IF;
  IF EXISTS (
    SELECT 1 FROM (
      SELECT 'ck_dev_mov_verif_actor' AS nombre, '(verificado_enisnull)=(verificado_por_usuario_idisnull)' AS expresion, 'verificado_enisnull=(verificado_por_usuario_idisnull)' AS alterna1, '(verificado_enisnull)=verificado_por_usuario_idisnull' AS alterna2, 'verificado_enisnull=verificado_por_usuario_idisnull' AS alterna3
      UNION ALL
      SELECT 'ck_dev_mov_verif_fecha', '(estado_verificacion=''verificado'')=(verificado_enisnotnull)', 'estado_verificacion=''verificado''=(verificado_enisnotnull)', '(estado_verificacion=''verificado'')=verificado_enisnotnull', 'estado_verificacion=''verificado''=verificado_enisnotnull'
      UNION ALL
      SELECT 'ck_dev_mov_confirma', '(confirmado_enisnull)=(confirmado_por_usuario_idisnull)', 'confirmado_enisnull=(confirmado_por_usuario_idisnull)', '(confirmado_enisnull)=confirmado_por_usuario_idisnull', 'confirmado_enisnull=confirmado_por_usuario_idisnull'
      UNION ALL
      SELECT 'ck_dev_mov_forma', 'casetipo_operacionwhen''ingreso''thenorigen_fisico_idisnullanddestino_fisico_idisnotnullwhen''traslado''thenorigen_fisico_idisnotnullanddestino_fisico_idisnotnullandorigen_fisico_id<>destino_fisico_idwhen''consumo_interno''thenorigen_fisico_idisnotnullanddestino_fisico_idisnullelsetrueend', 'casetipo_operacionwhen''ingreso''thenorigen_fisico_idisnullanddestino_fisico_idisnotnullwhen''traslado''thenorigen_fisico_idisnotnullanddestino_fisico_idisnotnullandorigen_fisico_id<>destino_fisico_idwhen''consumo_interno''thenorigen_fisico_idisnotnullanddestino_fisico_idisnullelse1end', NULL, NULL
      UNION ALL
      SELECT 'ck_dev_mov_documento', 'tipo_operacionisnullorchar_length(trim(coalesce(documento_folio,'''')))>0andfecha_documentoisnotnull', NULL, NULL, NULL
    ) e LEFT JOIN information_schema.CHECK_CONSTRAINTS c
      ON c.CONSTRAINT_SCHEMA = DATABASE() AND c.TABLE_NAME = 'devolucion_movimiento' AND c.CONSTRAINT_NAME = e.nombre
    WHERE c.CONSTRAINT_NAME IS NULL OR (c.CONSTRAINT_NAME IS NOT NULL AND NOT (
      LOWER(REGEXP_REPLACE(c.CHECK_CLAUSE, CONCAT(CHAR(39), '[^', CHAR(39), ']*', CHAR(39), '(*SKIP)(*F)|[[:space:]`]'), '')) IN (e.expresion, CONCAT('(', e.expresion, ')'),
        COALESCE(e.alterna1,e.expresion), COALESCE(e.alterna2,e.expresion), COALESCE(e.alterna3,e.expresion))))
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'CHECK incompatible: devolucion_movimiento';
  END IF;

  IF EXISTS (
    SELECT 1 FROM (
      SELECT 'unidad' AS nombre, 'varchar(30)' AS tipo, 'YES' AS nulo, 'NULL' AS pred, '' AS extra, 'utf8mb4_general_ci' AS cotejo, NULL AS nulo_previo, NULL AS pred_previo
      UNION ALL
      SELECT 'equivalencia_id', 'bigint(20) unsigned', 'YES', 'NULL', '', '', NULL, NULL
    ) e
    LEFT JOIN information_schema.COLUMNS c
      ON c.TABLE_SCHEMA = DATABASE() AND c.TABLE_NAME = 'devolucion_movimiento_item' AND c.COLUMN_NAME = e.nombre
    WHERE c.COLUMN_NAME IS NULL OR (c.COLUMN_NAME IS NOT NULL AND NOT (
      BINARY c.COLUMN_TYPE = BINARY e.tipo AND COALESCE(c.COLLATION_NAME, '') = e.cotejo AND c.EXTRA = e.extra
      AND ((c.IS_NULLABLE = e.nulo AND BINARY COALESCE(c.COLUMN_DEFAULT, '') = BINARY e.pred)
        OR (e.nulo_previo IS NOT NULL AND c.IS_NULLABLE = e.nulo_previo
            AND BINARY COALESCE(c.COLUMN_DEFAULT, '') = BINARY e.pred_previo))))
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Definicion de columnas incompatible: devolucion_movimiento_item';
  END IF;
  IF EXISTS (
    SELECT 1 FROM (
      SELECT 'ix_dev_mi_equivalencia' AS nombre, '1' AS no_unico, 'equivalencia_id' AS cols
    ) e LEFT JOIN (
      SELECT INDEX_NAME, NON_UNIQUE,
             GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX SEPARATOR ',') AS cols,
             SUM(SUB_PART IS NOT NULL OR `COLLATION` <> 'A') AS variantes,
             MIN(INDEX_TYPE) AS tipo
      FROM information_schema.STATISTICS
      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_movimiento_item'
      GROUP BY INDEX_NAME, NON_UNIQUE
    ) i ON i.INDEX_NAME = e.nombre
    WHERE i.INDEX_NAME IS NULL OR (i.INDEX_NAME IS NOT NULL AND NOT (
      i.NON_UNIQUE = e.no_unico AND i.cols = e.cols AND i.variantes = 0 AND i.tipo = 'BTREE'))
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Indice incompatible: devolucion_movimiento_item';
  END IF;
  IF EXISTS (
    SELECT 1 FROM (
      SELECT 'fk_dev_mi_equivalencia' AS nombre, 'equivalencia_id' AS columna, 'devolucion_equivalencia' AS padre
    ) e LEFT JOIN (
      SELECT f.CONSTRAINT_NAME, COUNT(*) AS partes,
             MIN(k.COLUMN_NAME) AS columna, MIN(k.REFERENCED_TABLE_NAME) AS padre,
             MIN(k.REFERENCED_COLUMN_NAME) AS clave, MIN(k.REFERENCED_TABLE_SCHEMA) AS esquema,
             MIN(f.UPDATE_RULE) AS al_actualizar, MIN(f.DELETE_RULE) AS al_borrar
      FROM information_schema.REFERENTIAL_CONSTRAINTS f JOIN information_schema.KEY_COLUMN_USAGE k
        ON k.CONSTRAINT_SCHEMA = f.CONSTRAINT_SCHEMA AND k.TABLE_NAME = f.TABLE_NAME
        AND k.CONSTRAINT_NAME = f.CONSTRAINT_NAME
      WHERE f.CONSTRAINT_SCHEMA = DATABASE() AND f.TABLE_NAME = 'devolucion_movimiento_item'
      GROUP BY f.CONSTRAINT_NAME
    ) f ON f.CONSTRAINT_NAME = e.nombre
    WHERE f.CONSTRAINT_NAME IS NULL OR (f.CONSTRAINT_NAME IS NOT NULL AND NOT (
      f.partes = 1 AND f.columna = e.columna AND f.padre = e.padre AND f.clave = 'id'
      AND f.esquema = DATABASE() AND f.al_actualizar = 'RESTRICT' AND f.al_borrar = 'RESTRICT'))
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Clave foranea incompatible: devolucion_movimiento_item';
  END IF;

  IF EXISTS (
    SELECT 1 FROM (
      SELECT 'estado_verificacion' AS nombre, 'enum(''PENDIENTE'',''VERIFICADO'',''OBSERVADO'',''SIMULADO'',''NO_APLICA'')' AS tipo, 'NO' AS nulo, '''PENDIENTE''' AS pred, '' AS extra, 'utf8mb4_general_ci' AS cotejo, NULL AS nulo_previo, NULL AS pred_previo
      UNION ALL
      SELECT 'verificado_en', 'datetime', 'YES', 'NULL', '', '', NULL, NULL
      UNION ALL
      SELECT 'verificado_por_usuario_id', 'bigint(20)', 'YES', 'NULL', '', '', NULL, NULL
    ) e
    LEFT JOIN information_schema.COLUMNS c
      ON c.TABLE_SCHEMA = DATABASE() AND c.TABLE_NAME = 'devolucion_resolucion' AND c.COLUMN_NAME = e.nombre
    WHERE c.COLUMN_NAME IS NULL OR (c.COLUMN_NAME IS NOT NULL AND NOT (
      BINARY c.COLUMN_TYPE = BINARY e.tipo AND COALESCE(c.COLLATION_NAME, '') = e.cotejo AND c.EXTRA = e.extra
      AND ((c.IS_NULLABLE = e.nulo AND BINARY COALESCE(c.COLUMN_DEFAULT, '') = BINARY e.pred)
        OR (e.nulo_previo IS NOT NULL AND c.IS_NULLABLE = e.nulo_previo
            AND BINARY COALESCE(c.COLUMN_DEFAULT, '') = BINARY e.pred_previo))))
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Definicion de columnas incompatible: devolucion_resolucion';
  END IF;
  IF EXISTS (
    SELECT 1 FROM (
      SELECT 'ix_dev_res_verificado_por' AS nombre, '1' AS no_unico, 'verificado_por_usuario_id' AS cols
    ) e LEFT JOIN (
      SELECT INDEX_NAME, NON_UNIQUE,
             GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX SEPARATOR ',') AS cols,
             SUM(SUB_PART IS NOT NULL OR `COLLATION` <> 'A') AS variantes,
             MIN(INDEX_TYPE) AS tipo
      FROM information_schema.STATISTICS
      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_resolucion'
      GROUP BY INDEX_NAME, NON_UNIQUE
    ) i ON i.INDEX_NAME = e.nombre
    WHERE i.INDEX_NAME IS NULL OR (i.INDEX_NAME IS NOT NULL AND NOT (
      i.NON_UNIQUE = e.no_unico AND i.cols = e.cols AND i.variantes = 0 AND i.tipo = 'BTREE'))
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Indice incompatible: devolucion_resolucion';
  END IF;
  IF EXISTS (
    SELECT 1 FROM (
      SELECT 'fk_dev_res_verificado_por' AS nombre, 'verificado_por_usuario_id' AS columna, 'usuario' AS padre
    ) e LEFT JOIN (
      SELECT f.CONSTRAINT_NAME, COUNT(*) AS partes,
             MIN(k.COLUMN_NAME) AS columna, MIN(k.REFERENCED_TABLE_NAME) AS padre,
             MIN(k.REFERENCED_COLUMN_NAME) AS clave, MIN(k.REFERENCED_TABLE_SCHEMA) AS esquema,
             MIN(f.UPDATE_RULE) AS al_actualizar, MIN(f.DELETE_RULE) AS al_borrar
      FROM information_schema.REFERENTIAL_CONSTRAINTS f JOIN information_schema.KEY_COLUMN_USAGE k
        ON k.CONSTRAINT_SCHEMA = f.CONSTRAINT_SCHEMA AND k.TABLE_NAME = f.TABLE_NAME
        AND k.CONSTRAINT_NAME = f.CONSTRAINT_NAME
      WHERE f.CONSTRAINT_SCHEMA = DATABASE() AND f.TABLE_NAME = 'devolucion_resolucion'
      GROUP BY f.CONSTRAINT_NAME
    ) f ON f.CONSTRAINT_NAME = e.nombre
    WHERE f.CONSTRAINT_NAME IS NULL OR (f.CONSTRAINT_NAME IS NOT NULL AND NOT (
      f.partes = 1 AND f.columna = e.columna AND f.padre = e.padre AND f.clave = 'id'
      AND f.esquema = DATABASE() AND f.al_actualizar = 'RESTRICT' AND f.al_borrar = 'RESTRICT'))
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Clave foranea incompatible: devolucion_resolucion';
  END IF;
  IF EXISTS (
    SELECT 1 FROM (
      SELECT 'ck_dev_res_verif_actor' AS nombre, '(verificado_enisnull)=(verificado_por_usuario_idisnull)' AS expresion, 'verificado_enisnull=(verificado_por_usuario_idisnull)' AS alterna1, '(verificado_enisnull)=verificado_por_usuario_idisnull' AS alterna2, 'verificado_enisnull=verificado_por_usuario_idisnull' AS alterna3
      UNION ALL
      SELECT 'ck_dev_res_verif_fecha', '(estado_verificacion=''verificado'')=(verificado_enisnotnull)', 'estado_verificacion=''verificado''=(verificado_enisnotnull)', '(estado_verificacion=''verificado'')=verificado_enisnotnull', 'estado_verificacion=''verificado''=verificado_enisnotnull'
    ) e LEFT JOIN information_schema.CHECK_CONSTRAINTS c
      ON c.CONSTRAINT_SCHEMA = DATABASE() AND c.TABLE_NAME = 'devolucion_resolucion' AND c.CONSTRAINT_NAME = e.nombre
    WHERE c.CONSTRAINT_NAME IS NULL OR (c.CONSTRAINT_NAME IS NOT NULL AND NOT (
      LOWER(REGEXP_REPLACE(c.CHECK_CLAUSE, CONCAT(CHAR(39), '[^', CHAR(39), ']*', CHAR(39), '(*SKIP)(*F)|[[:space:]`]'), '')) IN (e.expresion, CONCAT('(', e.expresion, ')'),
        COALESCE(e.alterna1,e.expresion), COALESCE(e.alterna2,e.expresion), COALESCE(e.alterna3,e.expresion))))
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'CHECK incompatible: devolucion_resolucion';
  END IF;

  IF EXISTS (
    SELECT 1 FROM (
      SELECT 'justificacion_sin_nc' AS nombre, 'text' AS tipo, 'YES' AS nulo, 'NULL' AS pred, '' AS extra, 'utf8mb4_general_ci' AS cotejo, NULL AS nulo_previo, NULL AS pred_previo
    ) e
    LEFT JOIN information_schema.COLUMNS c
      ON c.TABLE_SCHEMA = DATABASE() AND c.TABLE_NAME = 'devolucion_resolucion_item' AND c.COLUMN_NAME = e.nombre
    WHERE c.COLUMN_NAME IS NULL OR (c.COLUMN_NAME IS NOT NULL AND NOT (
      BINARY c.COLUMN_TYPE = BINARY e.tipo AND COALESCE(c.COLLATION_NAME, '') = e.cotejo AND c.EXTRA = e.extra
      AND ((c.IS_NULLABLE = e.nulo AND BINARY COALESCE(c.COLUMN_DEFAULT, '') = BINARY e.pred)
        OR (e.nulo_previo IS NOT NULL AND c.IS_NULLABLE = e.nulo_previo
            AND BINARY COALESCE(c.COLUMN_DEFAULT, '') = BINARY e.pred_previo))))
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Definicion de columnas incompatible: devolucion_resolucion_item';
  END IF;
  IF EXISTS (
    SELECT 1 FROM (
      SELECT 'ck_dev_res_alcance_doc' AS nombre, '(alcance=''items''andestado_guia_finalisnull)or(alcance=''documento_completo''andestado_guia_finalisnotnullanddocumento_tipoisnullanddocumento_folioisnullanddocumento_nrointisnull)' AS expresion, 'alcance=''items''andestado_guia_finalisnulloralcance=''documento_completo''andestado_guia_finalisnotnullanddocumento_tipoisnullanddocumento_folioisnullanddocumento_nrointisnull' AS alterna1, '(alcance=''items''andestado_guia_finalisnull)oralcance=''documento_completo''andestado_guia_finalisnotnullanddocumento_tipoisnullanddocumento_folioisnullanddocumento_nrointisnull' AS alterna2, 'alcance=''items''andestado_guia_finalisnullor(alcance=''documento_completo''andestado_guia_finalisnotnullanddocumento_tipoisnullanddocumento_folioisnullanddocumento_nrointisnull)' AS alterna3
    ) e LEFT JOIN information_schema.CHECK_CONSTRAINTS c
      ON c.CONSTRAINT_SCHEMA = DATABASE() AND c.TABLE_NAME = 'devolucion_resolucion' AND c.CONSTRAINT_NAME = e.nombre
    WHERE (c.CONSTRAINT_NAME IS NOT NULL AND NOT (
      LOWER(REGEXP_REPLACE(c.CHECK_CLAUSE, CONCAT(CHAR(39), '[^', CHAR(39), ']*', CHAR(39), '(*SKIP)(*F)|[[:space:]`]'), '')) IN (e.expresion, CONCAT('(', e.expresion, ')'),
        COALESCE(e.alterna1,e.expresion), COALESCE(e.alterna2,e.expresion), COALESCE(e.alterna3,e.expresion))))
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'CHECK de alcance incompatible';
  END IF;
  IF NOT EXISTS (SELECT 1 FROM information_schema.CHECK_CONSTRAINTS
      WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_resolucion'
        AND LOWER(REGEXP_REPLACE(CHECK_CLAUSE, CONCAT(CHAR(39), '[^', CHAR(39), ']*', CHAR(39), '(*SKIP)(*F)|[[:space:]`]'), '')) IN ('(alcance=''items''andestado_guia_finalisnull)or(alcance=''documento_completo''andestado_guia_finalisnotnullanddocumento_tipoisnullanddocumento_folioisnullanddocumento_nrointisnull)', '((alcance=''items''andestado_guia_finalisnull)or(alcance=''documento_completo''andestado_guia_finalisnotnullanddocumento_tipoisnullanddocumento_folioisnullanddocumento_nrointisnull))', 'alcance=''items''andestado_guia_finalisnulloralcance=''documento_completo''andestado_guia_finalisnotnullanddocumento_tipoisnullanddocumento_folioisnullanddocumento_nrointisnull', '(alcance=''items''andestado_guia_finalisnulloralcance=''documento_completo''andestado_guia_finalisnotnullanddocumento_tipoisnullanddocumento_folioisnullanddocumento_nrointisnull)', '(alcance=''items''andestado_guia_finalisnull)oralcance=''documento_completo''andestado_guia_finalisnotnullanddocumento_tipoisnullanddocumento_folioisnullanddocumento_nrointisnull', '((alcance=''items''andestado_guia_finalisnull)oralcance=''documento_completo''andestado_guia_finalisnotnullanddocumento_tipoisnullanddocumento_folioisnullanddocumento_nrointisnull)', 'alcance=''items''andestado_guia_finalisnullor(alcance=''documento_completo''andestado_guia_finalisnotnullanddocumento_tipoisnullanddocumento_folioisnullanddocumento_nrointisnull)', '(alcance=''items''andestado_guia_finalisnullor(alcance=''documento_completo''andestado_guia_finalisnotnullanddocumento_tipoisnullanddocumento_folioisnullanddocumento_nrointisnull))')) OR NOT EXISTS (SELECT 1 FROM devolucion_destino_fisico WHERE codigo='BOD101' AND activo=1 AND bloquea_venta=1 AND requiere_calidad=1) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Completar restauracion CHECK y destino BOD101 de 009 antes de 010';
  END IF;
  IF EXISTS (
    SELECT 1 FROM (
      SELECT 'tipo_documento_origen' AS nombre, 'varchar(10)' AS tipo, 'YES' AS nulo, 'NULL' AS pred, '' AS extra, 'utf8mb4_general_ci' AS cotejo, 'NO' AS nulo_previo, '' AS pred_previo
    ) e
    LEFT JOIN information_schema.COLUMNS c
      ON c.TABLE_SCHEMA = DATABASE() AND c.TABLE_NAME = 'devolucion' AND c.COLUMN_NAME = e.nombre
    WHERE c.COLUMN_NAME IS NULL OR (c.COLUMN_NAME IS NOT NULL AND NOT (
      BINARY c.COLUMN_TYPE = BINARY e.tipo AND COALESCE(c.COLLATION_NAME, '') = e.cotejo AND c.EXTRA = e.extra
      AND ((c.IS_NULLABLE = e.nulo AND BINARY COALESCE(c.COLUMN_DEFAULT, '') = BINARY e.pred)
        OR (e.nulo_previo IS NOT NULL AND c.IS_NULLABLE = e.nulo_previo
            AND BINARY COALESCE(c.COLUMN_DEFAULT, '') = BINARY e.pred_previo))))
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Columna base incompatible: devolucion.tipo_documento_origen';
  END IF;
  IF (NOT (EXISTS (SELECT 1 FROM information_schema.CHECK_CONSTRAINTS
      WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion' AND CONSTRAINT_NAME = 'tipo_documento_origen'
        AND LOWER(REGEXP_REPLACE(CHECK_CLAUSE, CONCAT(CHAR(39), '[^', CHAR(39), ']*', CHAR(39), '(*SKIP)(*F)|[[:space:]`]'), '')) IN ('tipo_documento_origenin(''factura'',''guia'')', '(tipo_documento_origenin(''factura'',''guia''))')) AND NOT EXISTS (SELECT 1 FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion' AND CONSTRAINT_NAME = 'ck_dev_tipo_origen') AND NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS
      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion' AND COLUMN_NAME = 'tipo_documento_origen' AND IS_NULLABLE = 'YES'))
    AND NOT (EXISTS (SELECT 1 FROM information_schema.CHECK_CONSTRAINTS
      WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion' AND CONSTRAINT_NAME = 'ck_dev_tipo_origen'
        AND LOWER(REGEXP_REPLACE(CHECK_CLAUSE, CONCAT(CHAR(39), '[^', CHAR(39), ']*', CHAR(39), '(*SKIP)(*F)|[[:space:]`]'), '')) IN ('tipo_documento_origenin(''factura'',''guia'')', '(tipo_documento_origenin(''factura'',''guia''))')) AND NOT EXISTS (SELECT 1 FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion' AND CONSTRAINT_NAME = 'tipo_documento_origen') AND EXISTS (SELECT 1 FROM information_schema.COLUMNS
      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion' AND COLUMN_NAME = 'tipo_documento_origen' AND IS_NULLABLE = 'YES'))) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'CHECK o nulabilidad incompatible: devolucion.tipo_documento_origen';
  END IF;
  IF EXISTS (
    SELECT 1 FROM (
      SELECT 'cantidad_solicitada' AS nombre, 'decimal(15,4)' AS tipo, 'YES' AS nulo, 'NULL' AS pred, '' AS extra, '' AS cotejo, 'NO' AS nulo_previo, '' AS pred_previo
    ) e
    LEFT JOIN information_schema.COLUMNS c
      ON c.TABLE_SCHEMA = DATABASE() AND c.TABLE_NAME = 'devolucion_item' AND c.COLUMN_NAME = e.nombre
    WHERE c.COLUMN_NAME IS NULL OR (c.COLUMN_NAME IS NOT NULL AND NOT (
      BINARY c.COLUMN_TYPE = BINARY e.tipo AND COALESCE(c.COLLATION_NAME, '') = e.cotejo AND c.EXTRA = e.extra
      AND ((c.IS_NULLABLE = e.nulo AND BINARY COALESCE(c.COLUMN_DEFAULT, '') = BINARY e.pred)
        OR (e.nulo_previo IS NOT NULL AND c.IS_NULLABLE = e.nulo_previo
            AND BINARY COALESCE(c.COLUMN_DEFAULT, '') = BINARY e.pred_previo))))
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Columna base incompatible: devolucion_item.cantidad_solicitada';
  END IF;
  IF (NOT (EXISTS (SELECT 1 FROM information_schema.CHECK_CONSTRAINTS
      WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_item' AND CONSTRAINT_NAME = 'cantidad_solicitada'
        AND LOWER(REGEXP_REPLACE(CHECK_CLAUSE, CONCAT(CHAR(39), '[^', CHAR(39), ']*', CHAR(39), '(*SKIP)(*F)|[[:space:]`]'), '')) IN ('cantidad_solicitada>0', '(cantidad_solicitada>0)')) AND NOT EXISTS (SELECT 1 FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_item' AND CONSTRAINT_NAME = 'ck_dev_item_solicitada_pos') AND NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS
      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_item' AND COLUMN_NAME = 'cantidad_solicitada' AND IS_NULLABLE = 'YES'))
    AND NOT (EXISTS (SELECT 1 FROM information_schema.CHECK_CONSTRAINTS
      WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_item' AND CONSTRAINT_NAME = 'ck_dev_item_solicitada_pos'
        AND LOWER(REGEXP_REPLACE(CHECK_CLAUSE, CONCAT(CHAR(39), '[^', CHAR(39), ']*', CHAR(39), '(*SKIP)(*F)|[[:space:]`]'), '')) IN ('cantidad_solicitada>0', '(cantidad_solicitada>0)')) AND NOT EXISTS (SELECT 1 FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_item' AND CONSTRAINT_NAME = 'cantidad_solicitada') AND EXISTS (SELECT 1 FROM information_schema.COLUMNS
      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_item' AND COLUMN_NAME = 'cantidad_solicitada' AND IS_NULLABLE = 'YES'))) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'CHECK o nulabilidad incompatible: devolucion_item.cantidad_solicitada';
  END IF;
  IF EXISTS (
    SELECT 1 FROM (
      SELECT 'cantidad_recibida' AS nombre, 'decimal(15,4)' AS tipo, 'YES' AS nulo, '0.0000' AS pred, '' AS extra, '' AS cotejo, 'NO' AS nulo_previo, '0.0000' AS pred_previo
    ) e
    LEFT JOIN information_schema.COLUMNS c
      ON c.TABLE_SCHEMA = DATABASE() AND c.TABLE_NAME = 'devolucion_item' AND c.COLUMN_NAME = e.nombre
    WHERE c.COLUMN_NAME IS NULL OR (c.COLUMN_NAME IS NOT NULL AND NOT (
      BINARY c.COLUMN_TYPE = BINARY e.tipo AND COALESCE(c.COLLATION_NAME, '') = e.cotejo AND c.EXTRA = e.extra
      AND ((c.IS_NULLABLE = e.nulo AND BINARY COALESCE(c.COLUMN_DEFAULT, '') = BINARY e.pred)
        OR (e.nulo_previo IS NOT NULL AND c.IS_NULLABLE = e.nulo_previo
            AND BINARY COALESCE(c.COLUMN_DEFAULT, '') = BINARY e.pred_previo))))
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Columna base incompatible: devolucion_item.cantidad_recibida';
  END IF;
  IF (NOT (EXISTS (SELECT 1 FROM information_schema.CHECK_CONSTRAINTS
      WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_item' AND CONSTRAINT_NAME = 'cantidad_recibida'
        AND LOWER(REGEXP_REPLACE(CHECK_CLAUSE, CONCAT(CHAR(39), '[^', CHAR(39), ']*', CHAR(39), '(*SKIP)(*F)|[[:space:]`]'), '')) IN ('cantidad_recibida>=0andcantidad_recibida<=cantidad_solicitada', '(cantidad_recibida>=0andcantidad_recibida<=cantidad_solicitada)')) AND NOT EXISTS (SELECT 1 FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_item' AND CONSTRAINT_NAME = 'ck_dev_item_recibida_no_neg') AND (SELECT COLUMN_DEFAULT FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='devolucion_item' AND COLUMN_NAME='cantidad_recibida') = '0.0000')
    AND NOT (EXISTS (SELECT 1 FROM information_schema.CHECK_CONSTRAINTS
      WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_item' AND CONSTRAINT_NAME = 'ck_dev_item_recibida_no_neg'
        AND LOWER(REGEXP_REPLACE(CHECK_CLAUSE, CONCAT(CHAR(39), '[^', CHAR(39), ']*', CHAR(39), '(*SKIP)(*F)|[[:space:]`]'), '')) IN ('cantidad_recibida>=0', '(cantidad_recibida>=0)')) AND NOT EXISTS (SELECT 1 FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_item' AND CONSTRAINT_NAME = 'cantidad_recibida') AND EXISTS (SELECT 1 FROM information_schema.COLUMNS
      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_item' AND COLUMN_NAME = 'cantidad_recibida' AND IS_NULLABLE = 'YES'))) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'CHECK o nulabilidad incompatible: devolucion_item.cantidad_recibida';
  END IF;
  IF EXISTS (
    SELECT 1 FROM (
      SELECT 'folio_origen' AS nombre, 'varchar(50)' AS tipo, 'YES' AS nulo, 'NULL' AS pred, '' AS extra, 'utf8mb4_general_ci' AS cotejo, NULL AS nulo_previo, NULL AS pred_previo
    ) e
    LEFT JOIN information_schema.COLUMNS c
      ON c.TABLE_SCHEMA = DATABASE() AND c.TABLE_NAME = 'devolucion' AND c.COLUMN_NAME = e.nombre
    WHERE c.COLUMN_NAME IS NULL OR (c.COLUMN_NAME IS NOT NULL AND NOT (
      BINARY c.COLUMN_TYPE = BINARY e.tipo AND COALESCE(c.COLLATION_NAME, '') = e.cotejo AND c.EXTRA = e.extra
      AND ((c.IS_NULLABLE = e.nulo AND BINARY COALESCE(c.COLUMN_DEFAULT, '') = BINARY e.pred)
        OR (e.nulo_previo IS NOT NULL AND c.IS_NULLABLE = e.nulo_previo
            AND BINARY COALESCE(c.COLUMN_DEFAULT, '') = BINARY e.pred_previo))))
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Completar 009: devolucion';
  END IF;
  IF EXISTS (
    SELECT 1 FROM (
      SELECT 'codigo_producto' AS nombre, 'varchar(50)' AS tipo, 'YES' AS nulo, 'NULL' AS pred, '' AS extra, 'utf8mb4_general_ci' AS cotejo, NULL AS nulo_previo, NULL AS pred_previo
      UNION ALL
      SELECT 'motivo_id', 'int(10) unsigned', 'YES', 'NULL', '', '', NULL, NULL
    ) e
    LEFT JOIN information_schema.COLUMNS c
      ON c.TABLE_SCHEMA = DATABASE() AND c.TABLE_NAME = 'devolucion_item' AND c.COLUMN_NAME = e.nombre
    WHERE c.COLUMN_NAME IS NULL OR (c.COLUMN_NAME IS NOT NULL AND NOT (
      BINARY c.COLUMN_TYPE = BINARY e.tipo AND COALESCE(c.COLLATION_NAME, '') = e.cotejo AND c.EXTRA = e.extra
      AND ((c.IS_NULLABLE = e.nulo AND BINARY COALESCE(c.COLUMN_DEFAULT, '') = BINARY e.pred)
        OR (e.nulo_previo IS NOT NULL AND c.IS_NULLABLE = e.nulo_previo
            AND BINARY COALESCE(c.COLUMN_DEFAULT, '') = BINARY e.pred_previo))))
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Completar 009: devolucion_item';
  END IF;
  IF EXISTS (
    SELECT 1 FROM (
      SELECT 'destino_fisico_id' AS nombre, 'int(10) unsigned' AS tipo, 'YES' AS nulo, 'NULL' AS pred, '' AS extra, '' AS cotejo, NULL AS nulo_previo, NULL AS pred_previo
    ) e
    LEFT JOIN information_schema.COLUMNS c
      ON c.TABLE_SCHEMA = DATABASE() AND c.TABLE_NAME = 'devolucion_movimiento' AND c.COLUMN_NAME = e.nombre
    WHERE c.COLUMN_NAME IS NULL OR (c.COLUMN_NAME IS NOT NULL AND NOT (
      BINARY c.COLUMN_TYPE = BINARY e.tipo AND COALESCE(c.COLLATION_NAME, '') = e.cotejo AND c.EXTRA = e.extra
      AND ((c.IS_NULLABLE = e.nulo AND BINARY COALESCE(c.COLUMN_DEFAULT, '') = BINARY e.pred)
        OR (e.nulo_previo IS NOT NULL AND c.IS_NULLABLE = e.nulo_previo
            AND BINARY COALESCE(c.COLUMN_DEFAULT, '') = BINARY e.pred_previo))))
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Completar 009: devolucion_movimiento';
  END IF;
  IF EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND IS_NULLABLE='NO' AND ((TABLE_NAME='devolucion' AND COLUMN_NAME='tipo_documento_origen') OR (TABLE_NAME='devolucion_item' AND COLUMN_NAME IN ('cantidad_solicitada','cantidad_recibida')))) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Completar cambios de nulabilidad de 009';
  END IF;

  IF NOT EXISTS (SELECT 1 FROM information_schema.TABLES
      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion'
        AND ENGINE = 'InnoDB' AND TABLE_TYPE = 'BASE TABLE' AND TABLE_COLLATION = 'utf8mb4_general_ci') THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Estructura, motor o cotejo incompatible: devolucion';
  END IF;
  IF EXISTS (
    SELECT 1 FROM (
      SELECT 'origen_registro' AS nombre, 'enum(''LEGADO'',''NUEVO'')' AS tipo, 'YES' AS nulo, 'NULL' AS pred, '' AS extra, 'utf8mb4_general_ci' AS cotejo, 'NO' AS nulo_previo, '''NUEVO''' AS pred_previo
      UNION ALL
      SELECT 'retiro_coordinado_en', 'datetime', 'YES', 'NULL', '', '', NULL, NULL
      UNION ALL
      SELECT 'retiro_responsable_tipo', 'enum(''DESPACHO'',''VENDEDOR'')', 'YES', 'NULL', '', 'utf8mb4_general_ci', NULL, NULL
      UNION ALL
      SELECT 'retiro_responsable_usuario_id', 'bigint(20)', 'YES', 'NULL', '', '', NULL, NULL
      UNION ALL
      SELECT 'retiro_observacion', 'text', 'YES', 'NULL', '', 'utf8mb4_general_ci', NULL, NULL
    ) e
    LEFT JOIN information_schema.COLUMNS c
      ON c.TABLE_SCHEMA = DATABASE() AND c.TABLE_NAME = 'devolucion' AND c.COLUMN_NAME = e.nombre
    WHERE (c.COLUMN_NAME IS NOT NULL AND NOT (
      BINARY c.COLUMN_TYPE = BINARY e.tipo AND COALESCE(c.COLLATION_NAME, '') = e.cotejo AND c.EXTRA = e.extra
      AND ((c.IS_NULLABLE = e.nulo AND BINARY COALESCE(c.COLUMN_DEFAULT, '') = BINARY e.pred)
        OR (e.nulo_previo IS NOT NULL AND c.IS_NULLABLE = e.nulo_previo
            AND BINARY COALESCE(c.COLUMN_DEFAULT, '') = BINARY e.pred_previo))))
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Definicion de columnas incompatible: devolucion';
  END IF;
  IF EXISTS (
    SELECT 1 FROM (
      SELECT 'ix_dev_retiro_responsable' AS nombre, '1' AS no_unico, 'retiro_responsable_usuario_id' AS cols
    ) e LEFT JOIN (
      SELECT INDEX_NAME, NON_UNIQUE,
             GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX SEPARATOR ',') AS cols,
             SUM(SUB_PART IS NOT NULL OR `COLLATION` <> 'A') AS variantes,
             MIN(INDEX_TYPE) AS tipo
      FROM information_schema.STATISTICS
      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion'
      GROUP BY INDEX_NAME, NON_UNIQUE
    ) i ON i.INDEX_NAME = e.nombre
    WHERE (i.INDEX_NAME IS NOT NULL AND NOT (
      i.NON_UNIQUE = e.no_unico AND i.cols = e.cols AND i.variantes = 0 AND i.tipo = 'BTREE'))
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Indice incompatible: devolucion';
  END IF;
  IF EXISTS (
    SELECT 1 FROM (
      SELECT 'fk_dev_retiro_responsable' AS nombre, 'retiro_responsable_usuario_id' AS columna, 'usuario' AS padre
    ) e LEFT JOIN (
      SELECT f.CONSTRAINT_NAME, COUNT(*) AS partes,
             MIN(k.COLUMN_NAME) AS columna, MIN(k.REFERENCED_TABLE_NAME) AS padre,
             MIN(k.REFERENCED_COLUMN_NAME) AS clave, MIN(k.REFERENCED_TABLE_SCHEMA) AS esquema,
             MIN(f.UPDATE_RULE) AS al_actualizar, MIN(f.DELETE_RULE) AS al_borrar
      FROM information_schema.REFERENTIAL_CONSTRAINTS f JOIN information_schema.KEY_COLUMN_USAGE k
        ON k.CONSTRAINT_SCHEMA = f.CONSTRAINT_SCHEMA AND k.TABLE_NAME = f.TABLE_NAME
        AND k.CONSTRAINT_NAME = f.CONSTRAINT_NAME
      WHERE f.CONSTRAINT_SCHEMA = DATABASE() AND f.TABLE_NAME = 'devolucion'
      GROUP BY f.CONSTRAINT_NAME
    ) f ON f.CONSTRAINT_NAME = e.nombre
    WHERE (f.CONSTRAINT_NAME IS NOT NULL AND NOT (
      f.partes = 1 AND f.columna = e.columna AND f.padre = e.padre AND f.clave = 'id'
      AND f.esquema = DATABASE() AND f.al_actualizar = 'RESTRICT' AND f.al_borrar = 'RESTRICT'))
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Clave foranea incompatible: devolucion';
  END IF;

  IF NOT EXISTS (SELECT 1 FROM information_schema.TABLES
      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_respaldo'
        AND ENGINE = 'InnoDB' AND TABLE_TYPE = 'BASE TABLE' AND TABLE_COLLATION = 'utf8mb4_general_ci') THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Estructura, motor o cotejo incompatible: devolucion_respaldo';
  END IF;
  IF EXISTS (
    SELECT 1 FROM (
      SELECT 'aclaracion_de_id' AS nombre, 'bigint(20) unsigned' AS tipo, 'YES' AS nulo, 'NULL' AS pred, '' AS extra, '' AS cotejo, NULL AS nulo_previo, NULL AS pred_previo
      UNION ALL
      SELECT 'motivo_reasignacion', 'text', 'YES', 'NULL', '', 'utf8mb4_general_ci', NULL, NULL
      UNION ALL
      SELECT 'resultado_respuesta', 'enum(''CONFIRMACION'',''DIFERENCIAS'')', 'YES', 'NULL', '', 'utf8mb4_general_ci', NULL, NULL
      UNION ALL
      SELECT 'gestionado_por_usuario_id', 'bigint(20)', 'YES', 'NULL', '', '', NULL, NULL
      UNION ALL
      SELECT 'gestionado_en', 'datetime', 'YES', 'NULL', '', '', NULL, NULL
    ) e
    LEFT JOIN information_schema.COLUMNS c
      ON c.TABLE_SCHEMA = DATABASE() AND c.TABLE_NAME = 'devolucion_respaldo' AND c.COLUMN_NAME = e.nombre
    WHERE (c.COLUMN_NAME IS NOT NULL AND NOT (
      BINARY c.COLUMN_TYPE = BINARY e.tipo AND COALESCE(c.COLLATION_NAME, '') = e.cotejo AND c.EXTRA = e.extra
      AND ((c.IS_NULLABLE = e.nulo AND BINARY COALESCE(c.COLUMN_DEFAULT, '') = BINARY e.pred)
        OR (e.nulo_previo IS NOT NULL AND c.IS_NULLABLE = e.nulo_previo
            AND BINARY COALESCE(c.COLUMN_DEFAULT, '') = BINARY e.pred_previo))))
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Definicion de columnas incompatible: devolucion_respaldo';
  END IF;
  IF EXISTS (
    SELECT 1 FROM (
      SELECT 'ix_dev_rsp_aclaracion_de' AS nombre, '1' AS no_unico, 'aclaracion_de_id' AS cols
      UNION ALL
      SELECT 'ix_dev_rsp_gestionado_por', '1', 'gestionado_por_usuario_id'
    ) e LEFT JOIN (
      SELECT INDEX_NAME, NON_UNIQUE,
             GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX SEPARATOR ',') AS cols,
             SUM(SUB_PART IS NOT NULL OR `COLLATION` <> 'A') AS variantes,
             MIN(INDEX_TYPE) AS tipo
      FROM information_schema.STATISTICS
      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_respaldo'
      GROUP BY INDEX_NAME, NON_UNIQUE
    ) i ON i.INDEX_NAME = e.nombre
    WHERE (i.INDEX_NAME IS NOT NULL AND NOT (
      i.NON_UNIQUE = e.no_unico AND i.cols = e.cols AND i.variantes = 0 AND i.tipo = 'BTREE'))
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Indice incompatible: devolucion_respaldo';
  END IF;
  IF EXISTS (
    SELECT 1 FROM (
      SELECT 'fk_dev_rsp_aclaracion_de' AS nombre, 'aclaracion_de_id' AS columna, 'devolucion_respaldo' AS padre
      UNION ALL
      SELECT 'fk_dev_rsp_gestionado_por', 'gestionado_por_usuario_id', 'usuario'
    ) e LEFT JOIN (
      SELECT f.CONSTRAINT_NAME, COUNT(*) AS partes,
             MIN(k.COLUMN_NAME) AS columna, MIN(k.REFERENCED_TABLE_NAME) AS padre,
             MIN(k.REFERENCED_COLUMN_NAME) AS clave, MIN(k.REFERENCED_TABLE_SCHEMA) AS esquema,
             MIN(f.UPDATE_RULE) AS al_actualizar, MIN(f.DELETE_RULE) AS al_borrar
      FROM information_schema.REFERENTIAL_CONSTRAINTS f JOIN information_schema.KEY_COLUMN_USAGE k
        ON k.CONSTRAINT_SCHEMA = f.CONSTRAINT_SCHEMA AND k.TABLE_NAME = f.TABLE_NAME
        AND k.CONSTRAINT_NAME = f.CONSTRAINT_NAME
      WHERE f.CONSTRAINT_SCHEMA = DATABASE() AND f.TABLE_NAME = 'devolucion_respaldo'
      GROUP BY f.CONSTRAINT_NAME
    ) f ON f.CONSTRAINT_NAME = e.nombre
    WHERE (f.CONSTRAINT_NAME IS NOT NULL AND NOT (
      f.partes = 1 AND f.columna = e.columna AND f.padre = e.padre AND f.clave = 'id'
      AND f.esquema = DATABASE() AND f.al_actualizar = 'RESTRICT' AND f.al_borrar = 'RESTRICT'))
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Clave foranea incompatible: devolucion_respaldo';
  END IF;
  IF EXISTS (
    SELECT 1 FROM (
      SELECT 'ck_dev_rsp_gestion' AS nombre, '(gestionado_enisnull)=(gestionado_por_usuario_idisnull)' AS expresion, 'gestionado_enisnull=(gestionado_por_usuario_idisnull)' AS alterna1, '(gestionado_enisnull)=gestionado_por_usuario_idisnull' AS alterna2, 'gestionado_enisnull=gestionado_por_usuario_idisnull' AS alterna3
    ) e LEFT JOIN information_schema.CHECK_CONSTRAINTS c
      ON c.CONSTRAINT_SCHEMA = DATABASE() AND c.TABLE_NAME = 'devolucion_respaldo' AND c.CONSTRAINT_NAME = e.nombre
    WHERE (c.CONSTRAINT_NAME IS NOT NULL AND NOT (
      LOWER(REGEXP_REPLACE(c.CHECK_CLAUSE, CONCAT(CHAR(39), '[^', CHAR(39), ']*', CHAR(39), '(*SKIP)(*F)|[[:space:]`]'), '')) IN (e.expresion, CONCAT('(', e.expresion, ')'),
        COALESCE(e.alterna1,e.expresion), COALESCE(e.alterna2,e.expresion), COALESCE(e.alterna3,e.expresion))))
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'CHECK incompatible: devolucion_respaldo';
  END IF;

  IF NOT EXISTS (SELECT 1 FROM information_schema.TABLES
      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_adjunto'
        AND ENGINE = 'InnoDB' AND TABLE_TYPE = 'BASE TABLE' AND TABLE_COLLATION = 'utf8mb4_general_ci') THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Estructura, motor o cotejo incompatible: devolucion_adjunto';
  END IF;
  IF EXISTS (
    SELECT 1 FROM (
      SELECT 'categoria_acceso' AS nombre, 'enum(''COMERCIAL'',''NC'',''RECEPCION'',''TECNICO'',''INVENTARIO'',''VALIDACION'')' AS tipo, 'YES' AS nulo, 'NULL' AS pred, '' AS extra, 'utf8mb4_general_ci' AS cotejo, NULL AS nulo_previo, NULL AS pred_previo
      UNION ALL
      SELECT 'evaluacion_id', 'bigint(20) unsigned', 'YES', 'NULL', '', '', NULL, NULL
      UNION ALL
      SELECT 'movimiento_id', 'bigint(20) unsigned', 'YES', 'NULL', '', '', NULL, NULL
      UNION ALL
      SELECT 'resolucion_id', 'bigint(20) unsigned', 'YES', 'NULL', '', '', NULL, NULL
    ) e
    LEFT JOIN information_schema.COLUMNS c
      ON c.TABLE_SCHEMA = DATABASE() AND c.TABLE_NAME = 'devolucion_adjunto' AND c.COLUMN_NAME = e.nombre
    WHERE (c.COLUMN_NAME IS NOT NULL AND NOT (
      BINARY c.COLUMN_TYPE = BINARY e.tipo AND COALESCE(c.COLLATION_NAME, '') = e.cotejo AND c.EXTRA = e.extra
      AND ((c.IS_NULLABLE = e.nulo AND BINARY COALESCE(c.COLUMN_DEFAULT, '') = BINARY e.pred)
        OR (e.nulo_previo IS NOT NULL AND c.IS_NULLABLE = e.nulo_previo
            AND BINARY COALESCE(c.COLUMN_DEFAULT, '') = BINARY e.pred_previo))))
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Definicion de columnas incompatible: devolucion_adjunto';
  END IF;
  IF EXISTS (
    SELECT 1 FROM (
      SELECT 'ix_dev_adj_evaluacion' AS nombre, '1' AS no_unico, 'evaluacion_id' AS cols
      UNION ALL
      SELECT 'ix_dev_adj_movimiento', '1', 'movimiento_id'
      UNION ALL
      SELECT 'ix_dev_adj_resolucion', '1', 'resolucion_id'
    ) e LEFT JOIN (
      SELECT INDEX_NAME, NON_UNIQUE,
             GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX SEPARATOR ',') AS cols,
             SUM(SUB_PART IS NOT NULL OR `COLLATION` <> 'A') AS variantes,
             MIN(INDEX_TYPE) AS tipo
      FROM information_schema.STATISTICS
      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_adjunto'
      GROUP BY INDEX_NAME, NON_UNIQUE
    ) i ON i.INDEX_NAME = e.nombre
    WHERE (i.INDEX_NAME IS NOT NULL AND NOT (
      i.NON_UNIQUE = e.no_unico AND i.cols = e.cols AND i.variantes = 0 AND i.tipo = 'BTREE'))
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Indice incompatible: devolucion_adjunto';
  END IF;
  IF EXISTS (
    SELECT 1 FROM (
      SELECT 'fk_dev_adj_evaluacion' AS nombre, 'evaluacion_id' AS columna, 'devolucion_calidad_evaluacion' AS padre
      UNION ALL
      SELECT 'fk_dev_adj_movimiento', 'movimiento_id', 'devolucion_movimiento'
      UNION ALL
      SELECT 'fk_dev_adj_resolucion', 'resolucion_id', 'devolucion_resolucion'
    ) e LEFT JOIN (
      SELECT f.CONSTRAINT_NAME, COUNT(*) AS partes,
             MIN(k.COLUMN_NAME) AS columna, MIN(k.REFERENCED_TABLE_NAME) AS padre,
             MIN(k.REFERENCED_COLUMN_NAME) AS clave, MIN(k.REFERENCED_TABLE_SCHEMA) AS esquema,
             MIN(f.UPDATE_RULE) AS al_actualizar, MIN(f.DELETE_RULE) AS al_borrar
      FROM information_schema.REFERENTIAL_CONSTRAINTS f JOIN information_schema.KEY_COLUMN_USAGE k
        ON k.CONSTRAINT_SCHEMA = f.CONSTRAINT_SCHEMA AND k.TABLE_NAME = f.TABLE_NAME
        AND k.CONSTRAINT_NAME = f.CONSTRAINT_NAME
      WHERE f.CONSTRAINT_SCHEMA = DATABASE() AND f.TABLE_NAME = 'devolucion_adjunto'
      GROUP BY f.CONSTRAINT_NAME
    ) f ON f.CONSTRAINT_NAME = e.nombre
    WHERE (f.CONSTRAINT_NAME IS NOT NULL AND NOT (
      f.partes = 1 AND f.columna = e.columna AND f.padre = e.padre AND f.clave = 'id'
      AND f.esquema = DATABASE() AND f.al_actualizar = 'RESTRICT' AND f.al_borrar = 'RESTRICT'))
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Clave foranea incompatible: devolucion_adjunto';
  END IF;

  IF NOT EXISTS (SELECT 1 FROM information_schema.TABLES
      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_historial'
        AND ENGINE = 'InnoDB' AND TABLE_TYPE = 'BASE TABLE' AND TABLE_COLLATION = 'utf8mb4_general_ci') THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Estructura, motor o cotejo incompatible: devolucion_historial';
  END IF;
  IF EXISTS (
    SELECT 1 FROM (
      SELECT 'clave_operacion' AS nombre, 'char(36)' AS tipo, 'YES' AS nulo, 'NULL' AS pred, '' AS extra, 'ascii_bin' AS cotejo, NULL AS nulo_previo, NULL AS pred_previo
      UNION ALL
      SELECT 'huella_solicitud', 'binary(32)', 'YES', 'NULL', '', '', NULL, NULL
    ) e
    LEFT JOIN information_schema.COLUMNS c
      ON c.TABLE_SCHEMA = DATABASE() AND c.TABLE_NAME = 'devolucion_historial' AND c.COLUMN_NAME = e.nombre
    WHERE (c.COLUMN_NAME IS NOT NULL AND NOT (
      BINARY c.COLUMN_TYPE = BINARY e.tipo AND COALESCE(c.COLLATION_NAME, '') = e.cotejo AND c.EXTRA = e.extra
      AND ((c.IS_NULLABLE = e.nulo AND BINARY COALESCE(c.COLUMN_DEFAULT, '') = BINARY e.pred)
        OR (e.nulo_previo IS NOT NULL AND c.IS_NULLABLE = e.nulo_previo
            AND BINARY COALESCE(c.COLUMN_DEFAULT, '') = BINARY e.pred_previo))))
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Definicion de columnas incompatible: devolucion_historial';
  END IF;
  IF EXISTS (
    SELECT 1 FROM (
      SELECT 'uq_dev_hist_operacion' AS nombre, '0' AS no_unico, 'clave_operacion' AS cols
    ) e LEFT JOIN (
      SELECT INDEX_NAME, NON_UNIQUE,
             GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX SEPARATOR ',') AS cols,
             SUM(SUB_PART IS NOT NULL OR `COLLATION` <> 'A') AS variantes,
             MIN(INDEX_TYPE) AS tipo
      FROM information_schema.STATISTICS
      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_historial'
      GROUP BY INDEX_NAME, NON_UNIQUE
    ) i ON i.INDEX_NAME = e.nombre
    WHERE (i.INDEX_NAME IS NOT NULL AND NOT (
      i.NON_UNIQUE = e.no_unico AND i.cols = e.cols AND i.variantes = 0 AND i.tipo = 'BTREE'))
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Indice incompatible: devolucion_historial';
  END IF;
  IF EXISTS (
    SELECT 1 FROM (
      SELECT 'ck_dev_hist_operacion' AS nombre, '(clave_operacionisnull)=(huella_solicitudisnull)' AS expresion, 'clave_operacionisnull=(huella_solicitudisnull)' AS alterna1, '(clave_operacionisnull)=huella_solicitudisnull' AS alterna2, 'clave_operacionisnull=huella_solicitudisnull' AS alterna3
    ) e LEFT JOIN information_schema.CHECK_CONSTRAINTS c
      ON c.CONSTRAINT_SCHEMA = DATABASE() AND c.TABLE_NAME = 'devolucion_historial' AND c.CONSTRAINT_NAME = e.nombre
    WHERE (c.CONSTRAINT_NAME IS NOT NULL AND NOT (
      LOWER(REGEXP_REPLACE(c.CHECK_CLAUSE, CONCAT(CHAR(39), '[^', CHAR(39), ']*', CHAR(39), '(*SKIP)(*F)|[[:space:]`]'), '')) IN (e.expresion, CONCAT('(', e.expresion, ')'),
        COALESCE(e.alterna1,e.expresion), COALESCE(e.alterna2,e.expresion), COALESCE(e.alterna3,e.expresion))))
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'CHECK incompatible: devolucion_historial';
  END IF;

  IF NOT EXISTS (SELECT 1 FROM information_schema.TABLES
      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_email_log'
        AND ENGINE = 'InnoDB' AND TABLE_TYPE = 'BASE TABLE' AND TABLE_COLLATION = 'utf8mb4_general_ci') THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Estructura, motor o cotejo incompatible: devolucion_email_log';
  END IF;
  IF EXISTS (
    SELECT 1 FROM (
      SELECT 'historial_id' AS nombre, 'bigint(20) unsigned' AS tipo, 'YES' AS nulo, 'NULL' AS pred, '' AS extra, '' AS cotejo, NULL AS nulo_previo, NULL AS pred_previo
      UNION ALL
      SELECT 'exclusion_despacho', 'enum(''HISTORICO'',''PRUEBA'',''ENVIO_DESACTIVADO'')', 'YES', 'NULL', '', 'utf8mb4_general_ci', 'NO', '''ENVIO_DESACTIVADO'''
    ) e
    LEFT JOIN information_schema.COLUMNS c
      ON c.TABLE_SCHEMA = DATABASE() AND c.TABLE_NAME = 'devolucion_email_log' AND c.COLUMN_NAME = e.nombre
    WHERE (c.COLUMN_NAME IS NOT NULL AND NOT (
      BINARY c.COLUMN_TYPE = BINARY e.tipo AND COALESCE(c.COLLATION_NAME, '') = e.cotejo AND c.EXTRA = e.extra
      AND ((c.IS_NULLABLE = e.nulo AND BINARY COALESCE(c.COLUMN_DEFAULT, '') = BINARY e.pred)
        OR (e.nulo_previo IS NOT NULL AND c.IS_NULLABLE = e.nulo_previo
            AND BINARY COALESCE(c.COLUMN_DEFAULT, '') = BINARY e.pred_previo))))
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Definicion de columnas incompatible: devolucion_email_log';
  END IF;
  IF EXISTS (
    SELECT 1 FROM (
      SELECT 'uq_dev_mail_evento_destinatario' AS nombre, '0' AS no_unico, 'historial_id,evento,destinatario_usuario_id' AS cols
    ) e LEFT JOIN (
      SELECT INDEX_NAME, NON_UNIQUE,
             GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX SEPARATOR ',') AS cols,
             SUM(SUB_PART IS NOT NULL OR `COLLATION` <> 'A') AS variantes,
             MIN(INDEX_TYPE) AS tipo
      FROM information_schema.STATISTICS
      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_email_log'
      GROUP BY INDEX_NAME, NON_UNIQUE
    ) i ON i.INDEX_NAME = e.nombre
    WHERE (i.INDEX_NAME IS NOT NULL AND NOT (
      i.NON_UNIQUE = e.no_unico AND i.cols = e.cols AND i.variantes = 0 AND i.tipo = 'BTREE'))
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Indice incompatible: devolucion_email_log';
  END IF;
  IF EXISTS (
    SELECT 1 FROM (
      SELECT 'fk_dev_mail_historial' AS nombre, 'historial_id' AS columna, 'devolucion_historial' AS padre
    ) e LEFT JOIN (
      SELECT f.CONSTRAINT_NAME, COUNT(*) AS partes,
             MIN(k.COLUMN_NAME) AS columna, MIN(k.REFERENCED_TABLE_NAME) AS padre,
             MIN(k.REFERENCED_COLUMN_NAME) AS clave, MIN(k.REFERENCED_TABLE_SCHEMA) AS esquema,
             MIN(f.UPDATE_RULE) AS al_actualizar, MIN(f.DELETE_RULE) AS al_borrar
      FROM information_schema.REFERENTIAL_CONSTRAINTS f JOIN information_schema.KEY_COLUMN_USAGE k
        ON k.CONSTRAINT_SCHEMA = f.CONSTRAINT_SCHEMA AND k.TABLE_NAME = f.TABLE_NAME
        AND k.CONSTRAINT_NAME = f.CONSTRAINT_NAME
      WHERE f.CONSTRAINT_SCHEMA = DATABASE() AND f.TABLE_NAME = 'devolucion_email_log'
      GROUP BY f.CONSTRAINT_NAME
    ) f ON f.CONSTRAINT_NAME = e.nombre
    WHERE (f.CONSTRAINT_NAME IS NOT NULL AND NOT (
      f.partes = 1 AND f.columna = e.columna AND f.padre = e.padre AND f.clave = 'id'
      AND f.esquema = DATABASE() AND f.al_actualizar = 'RESTRICT' AND f.al_borrar = 'RESTRICT'))
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Clave foranea incompatible: devolucion_email_log';
  END IF;

  ALTER TABLE devolucion
    ADD COLUMN IF NOT EXISTS origen_registro ENUM('LEGADO','NUEVO') NULL DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS retiro_coordinado_en DATETIME NULL DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS retiro_responsable_tipo ENUM('DESPACHO','VENDEDOR') NULL DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS retiro_responsable_usuario_id BIGINT NULL DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS retiro_observacion TEXT NULL DEFAULT NULL;
  IF NOT EXISTS (SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion' AND INDEX_NAME = 'ix_dev_retiro_responsable') THEN
    ALTER TABLE devolucion ADD KEY ix_dev_retiro_responsable (retiro_responsable_usuario_id);
  END IF;
  IF NOT EXISTS (SELECT 1 FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion' AND CONSTRAINT_NAME = 'fk_dev_retiro_responsable') THEN
    ALTER TABLE devolucion ADD CONSTRAINT fk_dev_retiro_responsable FOREIGN KEY (retiro_responsable_usuario_id) REFERENCES usuario(id);
  END IF;


  ALTER TABLE devolucion_respaldo
    ADD COLUMN IF NOT EXISTS aclaracion_de_id BIGINT UNSIGNED NULL DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS motivo_reasignacion TEXT NULL DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS resultado_respuesta ENUM('CONFIRMACION','DIFERENCIAS') NULL DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS gestionado_por_usuario_id BIGINT NULL DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS gestionado_en DATETIME NULL DEFAULT NULL;
  IF NOT EXISTS (SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_respaldo' AND INDEX_NAME = 'ix_dev_rsp_aclaracion_de') THEN
    ALTER TABLE devolucion_respaldo ADD KEY ix_dev_rsp_aclaracion_de (aclaracion_de_id);
  END IF;
  IF NOT EXISTS (SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_respaldo' AND INDEX_NAME = 'ix_dev_rsp_gestionado_por') THEN
    ALTER TABLE devolucion_respaldo ADD KEY ix_dev_rsp_gestionado_por (gestionado_por_usuario_id);
  END IF;
  IF NOT EXISTS (SELECT 1 FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_respaldo' AND CONSTRAINT_NAME = 'fk_dev_rsp_aclaracion_de') THEN
    ALTER TABLE devolucion_respaldo ADD CONSTRAINT fk_dev_rsp_aclaracion_de FOREIGN KEY (aclaracion_de_id) REFERENCES devolucion_respaldo(id);
  END IF;
  IF NOT EXISTS (SELECT 1 FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_respaldo' AND CONSTRAINT_NAME = 'fk_dev_rsp_gestionado_por') THEN
    ALTER TABLE devolucion_respaldo ADD CONSTRAINT fk_dev_rsp_gestionado_por FOREIGN KEY (gestionado_por_usuario_id) REFERENCES usuario(id);
  END IF;
  IF NOT EXISTS (SELECT 1 FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_respaldo' AND CONSTRAINT_NAME = 'ck_dev_rsp_gestion') THEN
    ALTER TABLE devolucion_respaldo ADD CONSTRAINT ck_dev_rsp_gestion CHECK ((gestionado_en IS NULL) = (gestionado_por_usuario_id IS NULL));
  END IF;


  ALTER TABLE devolucion_adjunto
    ADD COLUMN IF NOT EXISTS categoria_acceso ENUM('COMERCIAL','NC','RECEPCION','TECNICO','INVENTARIO','VALIDACION') NULL DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS evaluacion_id BIGINT UNSIGNED NULL DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS movimiento_id BIGINT UNSIGNED NULL DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS resolucion_id BIGINT UNSIGNED NULL DEFAULT NULL;
  IF NOT EXISTS (SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_adjunto' AND INDEX_NAME = 'ix_dev_adj_evaluacion') THEN
    ALTER TABLE devolucion_adjunto ADD KEY ix_dev_adj_evaluacion (evaluacion_id);
  END IF;
  IF NOT EXISTS (SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_adjunto' AND INDEX_NAME = 'ix_dev_adj_movimiento') THEN
    ALTER TABLE devolucion_adjunto ADD KEY ix_dev_adj_movimiento (movimiento_id);
  END IF;
  IF NOT EXISTS (SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_adjunto' AND INDEX_NAME = 'ix_dev_adj_resolucion') THEN
    ALTER TABLE devolucion_adjunto ADD KEY ix_dev_adj_resolucion (resolucion_id);
  END IF;
  IF NOT EXISTS (SELECT 1 FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_adjunto' AND CONSTRAINT_NAME = 'fk_dev_adj_evaluacion') THEN
    ALTER TABLE devolucion_adjunto ADD CONSTRAINT fk_dev_adj_evaluacion FOREIGN KEY (evaluacion_id) REFERENCES devolucion_calidad_evaluacion(id);
  END IF;
  IF NOT EXISTS (SELECT 1 FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_adjunto' AND CONSTRAINT_NAME = 'fk_dev_adj_movimiento') THEN
    ALTER TABLE devolucion_adjunto ADD CONSTRAINT fk_dev_adj_movimiento FOREIGN KEY (movimiento_id) REFERENCES devolucion_movimiento(id);
  END IF;
  IF NOT EXISTS (SELECT 1 FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_adjunto' AND CONSTRAINT_NAME = 'fk_dev_adj_resolucion') THEN
    ALTER TABLE devolucion_adjunto ADD CONSTRAINT fk_dev_adj_resolucion FOREIGN KEY (resolucion_id) REFERENCES devolucion_resolucion(id);
  END IF;


  ALTER TABLE devolucion_historial
    ADD COLUMN IF NOT EXISTS clave_operacion CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS huella_solicitud BINARY(32) NULL DEFAULT NULL;
  IF NOT EXISTS (SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_historial' AND INDEX_NAME = 'uq_dev_hist_operacion') THEN
    ALTER TABLE devolucion_historial ADD UNIQUE KEY uq_dev_hist_operacion (clave_operacion);
  END IF;
  IF NOT EXISTS (SELECT 1 FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_historial' AND CONSTRAINT_NAME = 'ck_dev_hist_operacion') THEN
    ALTER TABLE devolucion_historial ADD CONSTRAINT ck_dev_hist_operacion CHECK ((clave_operacion IS NULL) = (huella_solicitud IS NULL));
  END IF;


  ALTER TABLE devolucion_email_log
    ADD COLUMN IF NOT EXISTS historial_id BIGINT UNSIGNED NULL DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS exclusion_despacho ENUM('HISTORICO','PRUEBA','ENVIO_DESACTIVADO') NULL DEFAULT NULL;
  IF NOT EXISTS (SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_email_log' AND INDEX_NAME = 'uq_dev_mail_evento_destinatario') THEN
    ALTER TABLE devolucion_email_log ADD UNIQUE KEY uq_dev_mail_evento_destinatario (historial_id, evento, destinatario_usuario_id);
  END IF;
  IF NOT EXISTS (SELECT 1 FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_email_log' AND CONSTRAINT_NAME = 'fk_dev_mail_historial') THEN
    ALTER TABLE devolucion_email_log ADD CONSTRAINT fk_dev_mail_historial FOREIGN KEY (historial_id) REFERENCES devolucion_historial(id);
  END IF;

  -- NULL identifica filas del corte aun sin etiquetar. Una reejecucion no cambia etiquetas vigentes.
  BEGIN
    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
      ROLLBACK;
      RESIGNAL;
    END;

    START TRANSACTION;
    UPDATE devolucion SET origen_registro = CASE WHEN id <= @gicotex_corte_exp THEN 'LEGADO' ELSE 'NUEVO' END, actualizado_en = actualizado_en
      WHERE origen_registro IS NULL;
    UPDATE devolucion_email_log SET exclusion_despacho = CASE WHEN id <= @gicotex_corte_aviso THEN 'HISTORICO' ELSE 'ENVIO_DESACTIVADO' END
      WHERE exclusion_despacho IS NULL;
    COMMIT;
  END;

  IF EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'devolucion' AND COLUMN_NAME = 'origen_registro' AND IS_NULLABLE = 'YES') THEN
    ALTER TABLE devolucion MODIFY COLUMN origen_registro ENUM('LEGADO','NUEVO') NOT NULL DEFAULT 'NUEVO';
  END IF;
  IF EXISTS (
    SELECT 1 FROM (
      SELECT 'origen_registro' AS nombre, 'enum(''LEGADO'',''NUEVO'')' AS tipo, 'NO' AS nulo, '''NUEVO''' AS pred, '' AS extra, 'utf8mb4_general_ci' AS cotejo, NULL AS nulo_previo, NULL AS pred_previo
    ) e
    LEFT JOIN information_schema.COLUMNS c
      ON c.TABLE_SCHEMA = DATABASE() AND c.TABLE_NAME = 'devolucion' AND c.COLUMN_NAME = e.nombre
    WHERE c.COLUMN_NAME IS NULL OR (c.COLUMN_NAME IS NOT NULL AND NOT (
      BINARY c.COLUMN_TYPE = BINARY e.tipo AND COALESCE(c.COLLATION_NAME, '') = e.cotejo AND c.EXTRA = e.extra
      AND ((c.IS_NULLABLE = e.nulo AND BINARY COALESCE(c.COLUMN_DEFAULT, '') = BINARY e.pred)
        OR (e.nulo_previo IS NOT NULL AND c.IS_NULLABLE = e.nulo_previo
            AND BINARY COALESCE(c.COLUMN_DEFAULT, '') = BINARY e.pred_previo))))
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'No se pudo finalizar columna: devolucion.origen_registro';
  END IF;
  IF EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'devolucion_email_log' AND COLUMN_NAME = 'exclusion_despacho' AND IS_NULLABLE = 'YES') THEN
    ALTER TABLE devolucion_email_log MODIFY COLUMN exclusion_despacho ENUM('HISTORICO','PRUEBA','ENVIO_DESACTIVADO') NOT NULL DEFAULT 'ENVIO_DESACTIVADO';
  END IF;
  IF EXISTS (
    SELECT 1 FROM (
      SELECT 'exclusion_despacho' AS nombre, 'enum(''HISTORICO'',''PRUEBA'',''ENVIO_DESACTIVADO'')' AS tipo, 'NO' AS nulo, '''ENVIO_DESACTIVADO''' AS pred, '' AS extra, 'utf8mb4_general_ci' AS cotejo, NULL AS nulo_previo, NULL AS pred_previo
    ) e
    LEFT JOIN information_schema.COLUMNS c
      ON c.TABLE_SCHEMA = DATABASE() AND c.TABLE_NAME = 'devolucion_email_log' AND c.COLUMN_NAME = e.nombre
    WHERE c.COLUMN_NAME IS NULL OR (c.COLUMN_NAME IS NOT NULL AND NOT (
      BINARY c.COLUMN_TYPE = BINARY e.tipo AND COALESCE(c.COLLATION_NAME, '') = e.cotejo AND c.EXTRA = e.extra
      AND ((c.IS_NULLABLE = e.nulo AND BINARY COALESCE(c.COLUMN_DEFAULT, '') = BINARY e.pred)
        OR (e.nulo_previo IS NOT NULL AND c.IS_NULLABLE = e.nulo_previo
            AND BINARY COALESCE(c.COLUMN_DEFAULT, '') = BINARY e.pred_previo))))
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'No se pudo finalizar columna: devolucion_email_log.exclusion_despacho';
  END IF;

  -- exclusion_despacho no tiene ningun valor elegible para envio. PENDIENTE historico no es una cola de despacho.
  -- PHP: exigir usuario_permiso individual de Facturacion, motivo y auditoria al reabrir dimensiones afectadas.
  -- PHP: permitir que la dimension abierta avance sin reabrir la cerrada; si ambas cerradas se afectan, reabrir ambas.

END$$
DELIMITER ;
