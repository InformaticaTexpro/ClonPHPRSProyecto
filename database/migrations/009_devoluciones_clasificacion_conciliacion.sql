-- 009 / Clasificacion y conciliacion
-- Ampliaciones del flujo fisico/comercial y las dos tablas de asignaciones.
-- BOD101 es un codigo INTERNO. No contiene una equivalencia a codigos ERP.
-- Las FK preexistentes se conservan; solo se amplian los dominios de las columnas indicadas.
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
  IF NOT EXISTS (SELECT 1 FROM information_schema.TABLES
      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_documento_linea'
        AND ENGINE = 'InnoDB' AND TABLE_TYPE = 'BASE TABLE' AND TABLE_COLLATION = 'utf8mb4_general_ci') THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Estructura, motor o cotejo incompatible: devolucion_documento_linea';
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
  IF NOT EXISTS (SELECT 1 FROM information_schema.TABLES
      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_equivalencia'
        AND ENGINE = 'InnoDB' AND TABLE_TYPE = 'BASE TABLE' AND TABLE_COLLATION = 'utf8mb4_general_ci') THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Estructura, motor o cotejo incompatible: devolucion_equivalencia';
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
  IF EXISTS (
    SELECT 1 FROM (
      SELECT 'usuario' AS tabla, 'bigint(20)' AS tipo
      UNION ALL
      SELECT 'devolucion', 'bigint(20) unsigned'
      UNION ALL
      SELECT 'devolucion_item', 'bigint(20) unsigned'
      UNION ALL
      SELECT 'devolucion_motivo', 'int(10) unsigned'
      UNION ALL
      SELECT 'devolucion_recepcion_item', 'bigint(20) unsigned'
      UNION ALL
      SELECT 'devolucion_calidad_evaluacion', 'bigint(20) unsigned'
      UNION ALL
      SELECT 'devolucion_destino_fisico', 'int(10) unsigned'
      UNION ALL
      SELECT 'devolucion_resolucion', 'bigint(20) unsigned'
      UNION ALL
      SELECT 'devolucion_resolucion_item', 'bigint(20) unsigned'
      UNION ALL
      SELECT 'devolucion_movimiento', 'bigint(20) unsigned'
      UNION ALL
      SELECT 'devolucion_movimiento_item', 'bigint(20) unsigned'
      UNION ALL
      SELECT 'devolucion_documento_linea', 'bigint(20) unsigned'
      UNION ALL
      SELECT 'devolucion_equivalencia', 'bigint(20) unsigned'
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
  IF EXISTS (
    SELECT 1 FROM (
      SELECT 'ck_dev_res_alcance_doc' AS nombre, '(alcance=''items''andestado_guia_finalisnull)or(alcance=''documento_completo''andestado_guia_finalisnotnullanddocumento_tipoisnullanddocumento_folioisnullanddocumento_nrointisnull)' AS expresion, 'alcance=''items''andestado_guia_finalisnulloralcance=''documento_completo''andestado_guia_finalisnotnullanddocumento_tipoisnullanddocumento_folioisnullanddocumento_nrointisnull' AS alterna1, '(alcance=''items''andestado_guia_finalisnull)oralcance=''documento_completo''andestado_guia_finalisnotnullanddocumento_tipoisnullanddocumento_folioisnullanddocumento_nrointisnull' AS alterna2, 'alcance=''items''andestado_guia_finalisnullor(alcance=''documento_completo''andestado_guia_finalisnotnullanddocumento_tipoisnullanddocumento_folioisnullanddocumento_nrointisnull)' AS alterna3
    ) e LEFT JOIN information_schema.CHECK_CONSTRAINTS c
      ON c.CONSTRAINT_SCHEMA = DATABASE() AND c.TABLE_NAME = 'devolucion_resolucion' AND c.CONSTRAINT_NAME = e.nombre
    WHERE (c.CONSTRAINT_NAME IS NOT NULL AND NOT (
      LOWER(REGEXP_REPLACE(c.CHECK_CLAUSE, CONCAT(CHAR(39), '[^', CHAR(39), ']*', CHAR(39), '(*SKIP)(*F)|[[:space:]`]'), '')) IN (e.expresion, CONCAT('(', e.expresion, ')'),
        COALESCE(e.alterna1,e.expresion), COALESCE(e.alterna2,e.expresion), COALESCE(e.alterna3,e.expresion))))
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'CHECK de alcance existente incompatible';
  END IF;
  IF NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
      AND TABLE_NAME='devolucion_resolucion' AND COLUMN_NAME='alcance' AND IS_NULLABLE='NO'
      AND BINARY COLUMN_TYPE=BINARY 'varchar(20)' AND COLLATION_NAME='utf8mb4_general_ci') THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'La columna alcance debe conservar su tipo y NOT NULL originales';
  END IF;
  IF EXISTS (SELECT 1 FROM devolucion_resolucion WHERE (
      (alcance = 'ITEMS' AND estado_guia_final IS NULL) OR
      (alcance = 'DOCUMENTO_COMPLETO' AND estado_guia_final IS NOT NULL
       AND documento_tipo IS NULL AND documento_folio IS NULL AND documento_nroint IS NULL)) IS NOT TRUE) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Resoluciones incompatibles con el CHECK original; revisar datos sin corregirlos';
  END IF;
  IF EXISTS (
    SELECT 1 FROM (
      SELECT 'devolucion_item' AS tabla,'motivo_id' AS columna,'devolucion_motivo' AS padre
      UNION ALL SELECT 'devolucion_movimiento','destino_fisico_id','devolucion_destino_fisico'
    ) esperado WHERE 1 <> (
      SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE k
      JOIN information_schema.REFERENTIAL_CONSTRAINTS f ON f.CONSTRAINT_SCHEMA=k.CONSTRAINT_SCHEMA
        AND f.TABLE_NAME=k.TABLE_NAME AND f.CONSTRAINT_NAME=k.CONSTRAINT_NAME
      WHERE k.TABLE_SCHEMA=DATABASE() AND k.TABLE_NAME=esperado.tabla AND k.COLUMN_NAME=esperado.columna
        AND k.REFERENCED_TABLE_SCHEMA=DATABASE() AND k.REFERENCED_TABLE_NAME=esperado.padre
        AND k.REFERENCED_COLUMN_NAME='id' AND f.UPDATE_RULE='RESTRICT' AND f.DELETE_RULE='RESTRICT'
        AND NOT EXISTS (SELECT 1 FROM information_schema.KEY_COLUMN_USAGE k2 WHERE k2.CONSTRAINT_SCHEMA=k.CONSTRAINT_SCHEMA
          AND k2.CONSTRAINT_NAME=k.CONSTRAINT_NAME AND k2.TABLE_NAME=k.TABLE_NAME AND k2.ORDINAL_POSITION<>1)
    )
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Claves foraneas historicas incompatibles para las columnas que admitiran NULL';
  END IF;
  IF EXISTS (
    SELECT 1 FROM (
      SELECT 'codigo' AS nombre, 'varchar(30)' AS tipo, 'NO' AS nulo, '' AS pred, '' AS extra, 'utf8mb4_general_ci' AS cotejo, NULL AS nulo_previo, NULL AS pred_previo
      UNION ALL
      SELECT 'nombre', 'varchar(150)', 'NO', '', '', 'utf8mb4_general_ci', NULL, NULL
      UNION ALL
      SELECT 'bloquea_venta', 'tinyint(1)', 'NO', '0', '', '', NULL, NULL
      UNION ALL
      SELECT 'requiere_calidad', 'tinyint(1)', 'NO', '0', '', '', NULL, NULL
      UNION ALL
      SELECT 'activo', 'tinyint(1)', 'NO', '1', '', '', NULL, NULL
      UNION ALL
      SELECT 'orden', 'int(10) unsigned', 'NO', '0', '', '', NULL, NULL
    ) e
    LEFT JOIN information_schema.COLUMNS c
      ON c.TABLE_SCHEMA = DATABASE() AND c.TABLE_NAME = 'devolucion_destino_fisico' AND c.COLUMN_NAME = e.nombre
    WHERE c.COLUMN_NAME IS NULL OR (c.COLUMN_NAME IS NOT NULL AND NOT (
      BINARY c.COLUMN_TYPE = BINARY e.tipo AND COALESCE(c.COLLATION_NAME, '') = e.cotejo AND c.EXTRA = e.extra
      AND ((c.IS_NULLABLE = e.nulo AND BINARY COALESCE(c.COLUMN_DEFAULT, '') = BINARY e.pred)
        OR (e.nulo_previo IS NOT NULL AND c.IS_NULLABLE = e.nulo_previo
            AND BINARY COALESCE(c.COLUMN_DEFAULT, '') = BINARY e.pred_previo))))
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Catalogo de destinos incompatible';
  END IF;
  IF EXISTS (SELECT 1 FROM devolucion_destino_fisico WHERE codigo = 'BOD101'
      AND (bloquea_venta <> 1 OR requiere_calidad <> 1 OR activo <> 1)) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'BOD101 existente incompatible con su uso interno';
  END IF;

  IF NOT EXISTS (SELECT 1 FROM information_schema.TABLES
      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion'
        AND ENGINE = 'InnoDB' AND TABLE_TYPE = 'BASE TABLE' AND TABLE_COLLATION = 'utf8mb4_general_ci') THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Estructura, motor o cotejo incompatible: devolucion';
  END IF;
  IF EXISTS (
    SELECT 1 FROM (
      SELECT 'recepcion_finalizada_en' AS nombre, 'datetime' AS tipo, 'YES' AS nulo, 'NULL' AS pred, '' AS extra, '' AS cotejo, NULL AS nulo_previo, NULL AS pred_previo
      UNION ALL
      SELECT 'recepcion_finalizada_por_usuario_id', 'bigint(20)', 'YES', 'NULL', '', '', NULL, NULL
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
    WHERE (i.INDEX_NAME IS NOT NULL AND NOT (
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
    WHERE (f.CONSTRAINT_NAME IS NOT NULL AND NOT (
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
    WHERE (c.CONSTRAINT_NAME IS NOT NULL AND NOT (
      LOWER(REGEXP_REPLACE(c.CHECK_CLAUSE, CONCAT(CHAR(39), '[^', CHAR(39), ']*', CHAR(39), '(*SKIP)(*F)|[[:space:]`]'), '')) IN (e.expresion, CONCAT('(', e.expresion, ')'),
        COALESCE(e.alterna1,e.expresion), COALESCE(e.alterna2,e.expresion), COALESCE(e.alterna3,e.expresion))))
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'CHECK incompatible: devolucion';
  END IF;

  IF NOT EXISTS (SELECT 1 FROM information_schema.TABLES
      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_item'
        AND ENGINE = 'InnoDB' AND TABLE_TYPE = 'BASE TABLE' AND TABLE_COLLATION = 'utf8mb4_general_ci') THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Estructura, motor o cotejo incompatible: devolucion_item';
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
    WHERE (c.COLUMN_NAME IS NOT NULL AND NOT (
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
    WHERE (i.INDEX_NAME IS NOT NULL AND NOT (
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
    WHERE (f.CONSTRAINT_NAME IS NOT NULL AND NOT (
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
    WHERE (c.CONSTRAINT_NAME IS NOT NULL AND NOT (
      LOWER(REGEXP_REPLACE(c.CHECK_CLAUSE, CONCAT(CHAR(39), '[^', CHAR(39), ']*', CHAR(39), '(*SKIP)(*F)|[[:space:]`]'), '')) IN (e.expresion, CONCAT('(', e.expresion, ')'),
        COALESCE(e.alterna1,e.expresion), COALESCE(e.alterna2,e.expresion), COALESCE(e.alterna3,e.expresion))))
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'CHECK incompatible: devolucion_item';
  END IF;

  IF NOT EXISTS (SELECT 1 FROM information_schema.TABLES
      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_recepcion_item'
        AND ENGINE = 'InnoDB' AND TABLE_TYPE = 'BASE TABLE' AND TABLE_COLLATION = 'utf8mb4_general_ci') THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Estructura, motor o cotejo incompatible: devolucion_recepcion_item';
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
    WHERE (c.COLUMN_NAME IS NOT NULL AND NOT (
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
    WHERE (i.INDEX_NAME IS NOT NULL AND NOT (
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
    WHERE (f.CONSTRAINT_NAME IS NOT NULL AND NOT (
      f.partes = 1 AND f.columna = e.columna AND f.padre = e.padre AND f.clave = 'id'
      AND f.esquema = DATABASE() AND f.al_actualizar = 'RESTRICT' AND f.al_borrar = 'RESTRICT'))
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Clave foranea incompatible: devolucion_recepcion_item';
  END IF;

  IF NOT EXISTS (SELECT 1 FROM information_schema.TABLES
      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_calidad_evaluacion'
        AND ENGINE = 'InnoDB' AND TABLE_TYPE = 'BASE TABLE' AND TABLE_COLLATION = 'utf8mb4_general_ci') THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Estructura, motor o cotejo incompatible: devolucion_calidad_evaluacion';
  END IF;
  IF EXISTS (
    SELECT 1 FROM (
      SELECT 'unidad_efectiva' AS nombre, 'varchar(30)' AS tipo, 'YES' AS nulo, 'NULL' AS pred, '' AS extra, 'utf8mb4_general_ci' AS cotejo, NULL AS nulo_previo, NULL AS pred_previo
      UNION ALL
      SELECT 'equivalencia_id', 'bigint(20) unsigned', 'YES', 'NULL', '', '', NULL, NULL
    ) e
    LEFT JOIN information_schema.COLUMNS c
      ON c.TABLE_SCHEMA = DATABASE() AND c.TABLE_NAME = 'devolucion_calidad_evaluacion' AND c.COLUMN_NAME = e.nombre
    WHERE (c.COLUMN_NAME IS NOT NULL AND NOT (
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
    WHERE (i.INDEX_NAME IS NOT NULL AND NOT (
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
    WHERE (f.CONSTRAINT_NAME IS NOT NULL AND NOT (
      f.partes = 1 AND f.columna = e.columna AND f.padre = e.padre AND f.clave = 'id'
      AND f.esquema = DATABASE() AND f.al_actualizar = 'RESTRICT' AND f.al_borrar = 'RESTRICT'))
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Clave foranea incompatible: devolucion_calidad_evaluacion';
  END IF;

  IF NOT EXISTS (SELECT 1 FROM information_schema.TABLES
      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_movimiento'
        AND ENGINE = 'InnoDB' AND TABLE_TYPE = 'BASE TABLE' AND TABLE_COLLATION = 'utf8mb4_general_ci') THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Estructura, motor o cotejo incompatible: devolucion_movimiento';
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
    WHERE (c.COLUMN_NAME IS NOT NULL AND NOT (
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
    WHERE (i.INDEX_NAME IS NOT NULL AND NOT (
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
    WHERE (f.CONSTRAINT_NAME IS NOT NULL AND NOT (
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
    WHERE (c.CONSTRAINT_NAME IS NOT NULL AND NOT (
      LOWER(REGEXP_REPLACE(c.CHECK_CLAUSE, CONCAT(CHAR(39), '[^', CHAR(39), ']*', CHAR(39), '(*SKIP)(*F)|[[:space:]`]'), '')) IN (e.expresion, CONCAT('(', e.expresion, ')'),
        COALESCE(e.alterna1,e.expresion), COALESCE(e.alterna2,e.expresion), COALESCE(e.alterna3,e.expresion))))
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'CHECK incompatible: devolucion_movimiento';
  END IF;

  IF NOT EXISTS (SELECT 1 FROM information_schema.TABLES
      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_movimiento_item'
        AND ENGINE = 'InnoDB' AND TABLE_TYPE = 'BASE TABLE' AND TABLE_COLLATION = 'utf8mb4_general_ci') THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Estructura, motor o cotejo incompatible: devolucion_movimiento_item';
  END IF;
  IF EXISTS (
    SELECT 1 FROM (
      SELECT 'unidad' AS nombre, 'varchar(30)' AS tipo, 'YES' AS nulo, 'NULL' AS pred, '' AS extra, 'utf8mb4_general_ci' AS cotejo, NULL AS nulo_previo, NULL AS pred_previo
      UNION ALL
      SELECT 'equivalencia_id', 'bigint(20) unsigned', 'YES', 'NULL', '', '', NULL, NULL
    ) e
    LEFT JOIN information_schema.COLUMNS c
      ON c.TABLE_SCHEMA = DATABASE() AND c.TABLE_NAME = 'devolucion_movimiento_item' AND c.COLUMN_NAME = e.nombre
    WHERE (c.COLUMN_NAME IS NOT NULL AND NOT (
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
    WHERE (i.INDEX_NAME IS NOT NULL AND NOT (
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
    WHERE (f.CONSTRAINT_NAME IS NOT NULL AND NOT (
      f.partes = 1 AND f.columna = e.columna AND f.padre = e.padre AND f.clave = 'id'
      AND f.esquema = DATABASE() AND f.al_actualizar = 'RESTRICT' AND f.al_borrar = 'RESTRICT'))
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Clave foranea incompatible: devolucion_movimiento_item';
  END IF;

  IF NOT EXISTS (SELECT 1 FROM information_schema.TABLES
      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_resolucion'
        AND ENGINE = 'InnoDB' AND TABLE_TYPE = 'BASE TABLE' AND TABLE_COLLATION = 'utf8mb4_general_ci') THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Estructura, motor o cotejo incompatible: devolucion_resolucion';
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
    WHERE (c.COLUMN_NAME IS NOT NULL AND NOT (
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
    WHERE (i.INDEX_NAME IS NOT NULL AND NOT (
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
    WHERE (f.CONSTRAINT_NAME IS NOT NULL AND NOT (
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
    WHERE (c.CONSTRAINT_NAME IS NOT NULL AND NOT (
      LOWER(REGEXP_REPLACE(c.CHECK_CLAUSE, CONCAT(CHAR(39), '[^', CHAR(39), ']*', CHAR(39), '(*SKIP)(*F)|[[:space:]`]'), '')) IN (e.expresion, CONCAT('(', e.expresion, ')'),
        COALESCE(e.alterna1,e.expresion), COALESCE(e.alterna2,e.expresion), COALESCE(e.alterna3,e.expresion))))
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'CHECK incompatible: devolucion_resolucion';
  END IF;

  IF NOT EXISTS (SELECT 1 FROM information_schema.TABLES
      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_resolucion_item'
        AND ENGINE = 'InnoDB' AND TABLE_TYPE = 'BASE TABLE' AND TABLE_COLLATION = 'utf8mb4_general_ci') THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Estructura, motor o cotejo incompatible: devolucion_resolucion_item';
  END IF;
  IF EXISTS (
    SELECT 1 FROM (
      SELECT 'justificacion_sin_nc' AS nombre, 'text' AS tipo, 'YES' AS nulo, 'NULL' AS pred, '' AS extra, 'utf8mb4_general_ci' AS cotejo, NULL AS nulo_previo, NULL AS pred_previo
    ) e
    LEFT JOIN information_schema.COLUMNS c
      ON c.TABLE_SCHEMA = DATABASE() AND c.TABLE_NAME = 'devolucion_resolucion_item' AND c.COLUMN_NAME = e.nombre
    WHERE (c.COLUMN_NAME IS NOT NULL AND NOT (
      BINARY c.COLUMN_TYPE = BINARY e.tipo AND COALESCE(c.COLLATION_NAME, '') = e.cotejo AND c.EXTRA = e.extra
      AND ((c.IS_NULLABLE = e.nulo AND BINARY COALESCE(c.COLUMN_DEFAULT, '') = BINARY e.pred)
        OR (e.nulo_previo IS NOT NULL AND c.IS_NULLABLE = e.nulo_previo
            AND BINARY COALESCE(c.COLUMN_DEFAULT, '') = BINARY e.pred_previo))))
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Definicion de columnas incompatible: devolucion_resolucion_item';
  END IF;
  IF EXISTS (
    SELECT 1 FROM (
      SELECT 'folio_origen' AS nombre, 'varchar(50)' AS tipo, 'YES' AS nulo, 'NULL' AS pred, '' AS extra, 'utf8mb4_general_ci' AS cotejo, 'NO' AS nulo_previo, '' AS pred_previo
    ) e
    LEFT JOIN information_schema.COLUMNS c
      ON c.TABLE_SCHEMA = DATABASE() AND c.TABLE_NAME = 'devolucion' AND c.COLUMN_NAME = e.nombre
    WHERE c.COLUMN_NAME IS NULL OR (c.COLUMN_NAME IS NOT NULL AND NOT (
      BINARY c.COLUMN_TYPE = BINARY e.tipo AND COALESCE(c.COLLATION_NAME, '') = e.cotejo AND c.EXTRA = e.extra
      AND ((c.IS_NULLABLE = e.nulo AND BINARY COALESCE(c.COLUMN_DEFAULT, '') = BINARY e.pred)
        OR (e.nulo_previo IS NOT NULL AND c.IS_NULLABLE = e.nulo_previo
            AND BINARY COALESCE(c.COLUMN_DEFAULT, '') = BINARY e.pred_previo))))
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Nulabilidad base incompatible: devolucion';
  END IF;
  IF EXISTS (
    SELECT 1 FROM (
      SELECT 'codigo_producto' AS nombre, 'varchar(50)' AS tipo, 'YES' AS nulo, 'NULL' AS pred, '' AS extra, 'utf8mb4_general_ci' AS cotejo, 'NO' AS nulo_previo, '' AS pred_previo
      UNION ALL
      SELECT 'motivo_id', 'int(10) unsigned', 'YES', 'NULL', '', '', 'NO', ''
    ) e
    LEFT JOIN information_schema.COLUMNS c
      ON c.TABLE_SCHEMA = DATABASE() AND c.TABLE_NAME = 'devolucion_item' AND c.COLUMN_NAME = e.nombre
    WHERE c.COLUMN_NAME IS NULL OR (c.COLUMN_NAME IS NOT NULL AND NOT (
      BINARY c.COLUMN_TYPE = BINARY e.tipo AND COALESCE(c.COLLATION_NAME, '') = e.cotejo AND c.EXTRA = e.extra
      AND ((c.IS_NULLABLE = e.nulo AND BINARY COALESCE(c.COLUMN_DEFAULT, '') = BINARY e.pred)
        OR (e.nulo_previo IS NOT NULL AND c.IS_NULLABLE = e.nulo_previo
            AND BINARY COALESCE(c.COLUMN_DEFAULT, '') = BINARY e.pred_previo))))
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Nulabilidad base incompatible: devolucion_item';
  END IF;
  IF EXISTS (
    SELECT 1 FROM (
      SELECT 'destino_fisico_id' AS nombre, 'int(10) unsigned' AS tipo, 'YES' AS nulo, 'NULL' AS pred, '' AS extra, '' AS cotejo, 'NO' AS nulo_previo, '' AS pred_previo
    ) e
    LEFT JOIN information_schema.COLUMNS c
      ON c.TABLE_SCHEMA = DATABASE() AND c.TABLE_NAME = 'devolucion_movimiento' AND c.COLUMN_NAME = e.nombre
    WHERE c.COLUMN_NAME IS NULL OR (c.COLUMN_NAME IS NOT NULL AND NOT (
      BINARY c.COLUMN_TYPE = BINARY e.tipo AND COALESCE(c.COLLATION_NAME, '') = e.cotejo AND c.EXTRA = e.extra
      AND ((c.IS_NULLABLE = e.nulo AND BINARY COALESCE(c.COLUMN_DEFAULT, '') = BINARY e.pred)
        OR (e.nulo_previo IS NOT NULL AND c.IS_NULLABLE = e.nulo_previo
            AND BINARY COALESCE(c.COLUMN_DEFAULT, '') = BINARY e.pred_previo))))
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Nulabilidad base incompatible: devolucion_movimiento';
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

  CREATE TABLE IF NOT EXISTS devolucion_clasificacion (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    recepcion_item_id BIGINT UNSIGNED NOT NULL,
    evaluacion_id BIGINT UNSIGNED NULL DEFAULT NULL,
    destino_fisico_id INT UNSIGNED NOT NULL,
    cantidad DECIMAL(15,4) NOT NULL,
    unidad VARCHAR(30) NOT NULL,
    equivalencia_id BIGINT UNSIGNED NULL DEFAULT NULL,
    registrado_por_usuario_id BIGINT NOT NULL,
    creado_en DATETIME NOT NULL DEFAULT current_timestamp(),
    estado ENUM('VIGENTE','ANULADA') NOT NULL DEFAULT 'VIGENTE',
    reemplaza_id BIGINT UNSIGNED NULL DEFAULT NULL,
    PRIMARY KEY (id),
    KEY ix_dev_clas_partida_estado (recepcion_item_id, estado),
    KEY ix_dev_clas_evaluacion_estado (evaluacion_id, estado),
    KEY ix_dev_clas_destino_fisico (destino_fisico_id),
    KEY ix_dev_clas_equivalencia (equivalencia_id),
    KEY ix_dev_clas_registrado_por (registrado_por_usuario_id),
    KEY ix_dev_clas_reemplaza (reemplaza_id),
    CONSTRAINT fk_dev_clas_recepcion_item FOREIGN KEY (recepcion_item_id) REFERENCES devolucion_recepcion_item(id),
    CONSTRAINT fk_dev_clas_evaluacion FOREIGN KEY (evaluacion_id) REFERENCES devolucion_calidad_evaluacion(id),
    CONSTRAINT fk_dev_clas_destino_fisico FOREIGN KEY (destino_fisico_id) REFERENCES devolucion_destino_fisico(id),
    CONSTRAINT fk_dev_clas_equivalencia FOREIGN KEY (equivalencia_id) REFERENCES devolucion_equivalencia(id),
    CONSTRAINT fk_dev_clas_registrado_por FOREIGN KEY (registrado_por_usuario_id) REFERENCES usuario(id),
    CONSTRAINT fk_dev_clas_reemplaza FOREIGN KEY (reemplaza_id) REFERENCES devolucion_clasificacion(id),
    CONSTRAINT ck_dev_clas_cantidad CHECK (cantidad > 0 AND CHAR_LENGTH(TRIM(unidad)) > 0)
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

  IF NOT EXISTS (SELECT 1 FROM information_schema.TABLES
      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_clasificacion'
        AND ENGINE = 'InnoDB' AND TABLE_TYPE = 'BASE TABLE' AND TABLE_COLLATION = 'utf8mb4_general_ci') THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Estructura, motor o cotejo incompatible: devolucion_clasificacion';
  END IF;
  IF (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_clasificacion') <> 11 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cantidad de columnas incompatible: devolucion_clasificacion';
  END IF;
  IF (SELECT COUNT(DISTINCT INDEX_NAME) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_clasificacion') <> 7
    OR (SELECT COUNT(*) FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_clasificacion') <> 6
    OR (SELECT COUNT(*) FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_clasificacion') <> 1 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cantidad de restricciones o indices incompatible: devolucion_clasificacion';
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

  CREATE TABLE IF NOT EXISTS devolucion_documento_imputacion (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    resolucion_item_id BIGINT UNSIGNED NULL DEFAULT NULL,
    documento_linea_id BIGINT UNSIGNED NOT NULL,
    cantidad_operacion DECIMAL(15,4) NOT NULL,
    cantidad_documento DECIMAL(15,4) NOT NULL,
    equivalencia_id BIGINT UNSIGNED NULL DEFAULT NULL,
    creado_en DATETIME NOT NULL DEFAULT current_timestamp(),
    movimiento_item_id BIGINT UNSIGNED NULL DEFAULT NULL,
    devolucion_item_id BIGINT UNSIGNED NULL DEFAULT NULL,
    imputacion_origen_id BIGINT UNSIGNED NULL DEFAULT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_dev_imp_origen (devolucion_item_id, documento_linea_id),
    UNIQUE KEY uq_dev_imp_resolucion (resolucion_item_id, documento_linea_id, imputacion_origen_id),
    UNIQUE KEY uq_dev_imp_movimiento (movimiento_item_id, documento_linea_id),
    KEY ix_dev_imp_documento_linea (documento_linea_id),
    KEY ix_dev_imp_equivalencia (equivalencia_id),
    KEY ix_dev_imp_imputacion_origen (imputacion_origen_id),
    CONSTRAINT fk_dev_imp_resolucion_item FOREIGN KEY (resolucion_item_id) REFERENCES devolucion_resolucion_item(id),
    CONSTRAINT fk_dev_imp_documento_linea FOREIGN KEY (documento_linea_id) REFERENCES devolucion_documento_linea(id),
    CONSTRAINT fk_dev_imp_equivalencia FOREIGN KEY (equivalencia_id) REFERENCES devolucion_equivalencia(id),
    CONSTRAINT fk_dev_imp_movimiento_item FOREIGN KEY (movimiento_item_id) REFERENCES devolucion_movimiento_item(id),
    CONSTRAINT fk_dev_imp_devolucion_item FOREIGN KEY (devolucion_item_id) REFERENCES devolucion_item(id),
    CONSTRAINT fk_dev_imp_imputacion_origen FOREIGN KEY (imputacion_origen_id) REFERENCES devolucion_documento_imputacion(id),
    CONSTRAINT ck_dev_imp_cantidad CHECK (cantidad_operacion > 0 AND cantidad_documento > 0),
    CONSTRAINT ck_dev_imp_operacion CHECK ((devolucion_item_id IS NOT NULL) + (resolucion_item_id IS NOT NULL) + (movimiento_item_id IS NOT NULL) = 1),
    CONSTRAINT ck_dev_imp_enlace CHECK ((resolucion_item_id IS NULL) = (imputacion_origen_id IS NULL))
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

  IF NOT EXISTS (SELECT 1 FROM information_schema.TABLES
      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_documento_imputacion'
        AND ENGINE = 'InnoDB' AND TABLE_TYPE = 'BASE TABLE' AND TABLE_COLLATION = 'utf8mb4_general_ci') THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Estructura, motor o cotejo incompatible: devolucion_documento_imputacion';
  END IF;
  IF (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_documento_imputacion') <> 10 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cantidad de columnas incompatible: devolucion_documento_imputacion';
  END IF;
  IF (SELECT COUNT(DISTINCT INDEX_NAME) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_documento_imputacion') <> 7
    OR (SELECT COUNT(*) FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_documento_imputacion') <> 6
    OR (SELECT COUNT(*) FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_documento_imputacion') <> 3 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cantidad de restricciones o indices incompatible: devolucion_documento_imputacion';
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

  -- Sustituir en el mismo ALTER los CHECK de columna afectados por la nulabilidad.
  -- El tope entre cantidades se comprueba luego con unidades comparables, no al capturar la entrega.
  IF EXISTS (SELECT 1 FROM information_schema.CHECK_CONSTRAINTS
      WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion' AND CONSTRAINT_NAME = 'tipo_documento_origen'
        AND LOWER(REGEXP_REPLACE(CHECK_CLAUSE, CONCAT(CHAR(39), '[^', CHAR(39), ']*', CHAR(39), '(*SKIP)(*F)|[[:space:]`]'), '')) IN ('tipo_documento_origenin(''factura'',''guia'')', '(tipo_documento_origenin(''factura'',''guia''))')) THEN
    ALTER TABLE devolucion
      MODIFY COLUMN tipo_documento_origen VARCHAR(10) NULL DEFAULT NULL,
      ADD CONSTRAINT ck_dev_tipo_origen CHECK (tipo_documento_origen IN ('FACTURA','GUIA'));
  END IF;
  IF EXISTS (SELECT 1 FROM information_schema.CHECK_CONSTRAINTS
      WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_item' AND CONSTRAINT_NAME = 'cantidad_solicitada'
        AND LOWER(REGEXP_REPLACE(CHECK_CLAUSE, CONCAT(CHAR(39), '[^', CHAR(39), ']*', CHAR(39), '(*SKIP)(*F)|[[:space:]`]'), '')) IN ('cantidad_solicitada>0', '(cantidad_solicitada>0)')) THEN
    ALTER TABLE devolucion_item
      MODIFY COLUMN cantidad_solicitada DECIMAL(15,4) NULL DEFAULT NULL,
      ADD CONSTRAINT ck_dev_item_solicitada_pos CHECK (cantidad_solicitada > 0);
  END IF;
  IF EXISTS (SELECT 1 FROM information_schema.CHECK_CONSTRAINTS
      WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_item' AND CONSTRAINT_NAME = 'cantidad_recibida'
        AND LOWER(REGEXP_REPLACE(CHECK_CLAUSE, CONCAT(CHAR(39), '[^', CHAR(39), ']*', CHAR(39), '(*SKIP)(*F)|[[:space:]`]'), '')) IN ('cantidad_recibida>=0andcantidad_recibida<=cantidad_solicitada', '(cantidad_recibida>=0andcantidad_recibida<=cantidad_solicitada)')) THEN
    ALTER TABLE devolucion_item
      MODIFY COLUMN cantidad_recibida DECIMAL(15,4) NULL DEFAULT 0.0000,
      ADD CONSTRAINT ck_dev_item_recibida_no_neg CHECK (cantidad_recibida >= 0);
  END IF;
  IF EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'devolucion' AND IS_NULLABLE = 'NO' AND COLUMN_NAME IN ('folio_origen')) THEN
    ALTER TABLE devolucion
      MODIFY COLUMN folio_origen VARCHAR(50) NULL DEFAULT NULL;
  END IF;
  IF EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'devolucion_item' AND IS_NULLABLE = 'NO' AND COLUMN_NAME IN ('codigo_producto','motivo_id')) THEN
    ALTER TABLE devolucion_item
      MODIFY COLUMN codigo_producto VARCHAR(50) NULL DEFAULT NULL,
      MODIFY COLUMN motivo_id INT UNSIGNED NULL DEFAULT NULL;
  END IF;
  IF EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'devolucion_movimiento' AND IS_NULLABLE = 'NO' AND COLUMN_NAME IN ('destino_fisico_id')) THEN
    ALTER TABLE devolucion_movimiento
      MODIFY COLUMN destino_fisico_id INT UNSIGNED NULL DEFAULT NULL;
  END IF;

  ALTER TABLE devolucion
    ADD COLUMN IF NOT EXISTS recepcion_finalizada_en DATETIME NULL DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS recepcion_finalizada_por_usuario_id BIGINT NULL DEFAULT NULL;
  IF NOT EXISTS (SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion' AND INDEX_NAME = 'ix_dev_recepcion_finalizada_por') THEN
    ALTER TABLE devolucion ADD KEY ix_dev_recepcion_finalizada_por (recepcion_finalizada_por_usuario_id);
  END IF;
  IF NOT EXISTS (SELECT 1 FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion' AND CONSTRAINT_NAME = 'fk_dev_recepcion_finalizada_por') THEN
    ALTER TABLE devolucion ADD CONSTRAINT fk_dev_recepcion_finalizada_por FOREIGN KEY (recepcion_finalizada_por_usuario_id) REFERENCES usuario(id);
  END IF;
  IF NOT EXISTS (SELECT 1 FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion' AND CONSTRAINT_NAME = 'ck_dev_recepcion_finalizada') THEN
    ALTER TABLE devolucion ADD CONSTRAINT ck_dev_recepcion_finalizada CHECK ((recepcion_finalizada_en IS NULL) = (recepcion_finalizada_por_usuario_id IS NULL));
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

  ALTER TABLE devolucion_item
    ADD COLUMN IF NOT EXISTS cantidad_no_recibida DECIMAL(15,4) NOT NULL DEFAULT 0.0000,
    ADD COLUMN IF NOT EXISTS motivo_no_recibida TEXT NULL DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS no_recibida_por_usuario_id BIGINT NULL DEFAULT NULL;
  IF NOT EXISTS (SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_item' AND INDEX_NAME = 'ix_dev_item_no_recibida_por') THEN
    ALTER TABLE devolucion_item ADD KEY ix_dev_item_no_recibida_por (no_recibida_por_usuario_id);
  END IF;
  IF NOT EXISTS (SELECT 1 FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_item' AND CONSTRAINT_NAME = 'fk_dev_item_no_recibida_por') THEN
    ALTER TABLE devolucion_item ADD CONSTRAINT fk_dev_item_no_recibida_por FOREIGN KEY (no_recibida_por_usuario_id) REFERENCES usuario(id);
  END IF;
  IF NOT EXISTS (SELECT 1 FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_item' AND CONSTRAINT_NAME = 'ck_dev_item_no_recibida_cantidad') THEN
    ALTER TABLE devolucion_item ADD CONSTRAINT ck_dev_item_no_recibida_cantidad CHECK (cantidad_no_recibida >= 0);
  END IF;
  IF NOT EXISTS (SELECT 1 FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_item' AND CONSTRAINT_NAME = 'ck_dev_item_no_recibida_motivo') THEN
    ALTER TABLE devolucion_item ADD CONSTRAINT ck_dev_item_no_recibida_motivo CHECK (cantidad_no_recibida = 0 OR CHAR_LENGTH(TRIM(COALESCE(motivo_no_recibida, ''))) > 0 AND no_recibida_por_usuario_id IS NOT NULL);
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

  ALTER TABLE devolucion_recepcion_item
    ADD COLUMN IF NOT EXISTS condicion_fisica ENUM('SELLADO_APTO','ABIERTO','DANADO','EN_DUDA') NULL DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS unidad_recibida VARCHAR(30) NULL DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS equivalencia_id BIGINT UNSIGNED NULL DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS destino_inicial_id INT UNSIGNED NULL DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS motivo_diferencia TEXT NULL DEFAULT NULL;
  IF NOT EXISTS (SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_recepcion_item' AND INDEX_NAME = 'ix_dev_ri_equivalencia') THEN
    ALTER TABLE devolucion_recepcion_item ADD KEY ix_dev_ri_equivalencia (equivalencia_id);
  END IF;
  IF NOT EXISTS (SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_recepcion_item' AND INDEX_NAME = 'ix_dev_ri_destino_inicial') THEN
    ALTER TABLE devolucion_recepcion_item ADD KEY ix_dev_ri_destino_inicial (destino_inicial_id);
  END IF;
  IF NOT EXISTS (SELECT 1 FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_recepcion_item' AND CONSTRAINT_NAME = 'fk_dev_ri_equivalencia') THEN
    ALTER TABLE devolucion_recepcion_item ADD CONSTRAINT fk_dev_ri_equivalencia FOREIGN KEY (equivalencia_id) REFERENCES devolucion_equivalencia(id);
  END IF;
  IF NOT EXISTS (SELECT 1 FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_recepcion_item' AND CONSTRAINT_NAME = 'fk_dev_ri_destino_inicial') THEN
    ALTER TABLE devolucion_recepcion_item ADD CONSTRAINT fk_dev_ri_destino_inicial FOREIGN KEY (destino_inicial_id) REFERENCES devolucion_destino_fisico(id);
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

  ALTER TABLE devolucion_calidad_evaluacion
    ADD COLUMN IF NOT EXISTS unidad_efectiva VARCHAR(30) NULL DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS equivalencia_id BIGINT UNSIGNED NULL DEFAULT NULL;
  IF NOT EXISTS (SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_calidad_evaluacion' AND INDEX_NAME = 'ix_dev_cal_equivalencia') THEN
    ALTER TABLE devolucion_calidad_evaluacion ADD KEY ix_dev_cal_equivalencia (equivalencia_id);
  END IF;
  IF NOT EXISTS (SELECT 1 FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_calidad_evaluacion' AND CONSTRAINT_NAME = 'fk_dev_cal_equivalencia') THEN
    ALTER TABLE devolucion_calidad_evaluacion ADD CONSTRAINT fk_dev_cal_equivalencia FOREIGN KEY (equivalencia_id) REFERENCES devolucion_equivalencia(id);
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

  ALTER TABLE devolucion_movimiento
    ADD COLUMN IF NOT EXISTS tipo_operacion ENUM('INGRESO','TRASLADO','CONSUMO_INTERNO') NULL DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS origen_fisico_id INT UNSIGNED NULL DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS estado_verificacion ENUM('PENDIENTE','VERIFICADO','OBSERVADO','SIMULADO') NOT NULL DEFAULT 'PENDIENTE',
    ADD COLUMN IF NOT EXISTS verificado_en DATETIME NULL DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS verificado_por_usuario_id BIGINT NULL DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS confirmado_en DATETIME NULL DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS confirmado_por_usuario_id BIGINT NULL DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS revierte_movimiento_id BIGINT UNSIGNED NULL DEFAULT NULL;
  IF NOT EXISTS (SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_movimiento' AND INDEX_NAME = 'ix_dev_mov_origen_fisico') THEN
    ALTER TABLE devolucion_movimiento ADD KEY ix_dev_mov_origen_fisico (origen_fisico_id);
  END IF;
  IF NOT EXISTS (SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_movimiento' AND INDEX_NAME = 'ix_dev_mov_verificado_por') THEN
    ALTER TABLE devolucion_movimiento ADD KEY ix_dev_mov_verificado_por (verificado_por_usuario_id);
  END IF;
  IF NOT EXISTS (SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_movimiento' AND INDEX_NAME = 'ix_dev_mov_confirmado_por') THEN
    ALTER TABLE devolucion_movimiento ADD KEY ix_dev_mov_confirmado_por (confirmado_por_usuario_id);
  END IF;
  IF NOT EXISTS (SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_movimiento' AND INDEX_NAME = 'ix_dev_mov_revierte_movimiento') THEN
    ALTER TABLE devolucion_movimiento ADD KEY ix_dev_mov_revierte_movimiento (revierte_movimiento_id);
  END IF;
  IF NOT EXISTS (SELECT 1 FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_movimiento' AND CONSTRAINT_NAME = 'fk_dev_mov_origen_fisico') THEN
    ALTER TABLE devolucion_movimiento ADD CONSTRAINT fk_dev_mov_origen_fisico FOREIGN KEY (origen_fisico_id) REFERENCES devolucion_destino_fisico(id);
  END IF;
  IF NOT EXISTS (SELECT 1 FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_movimiento' AND CONSTRAINT_NAME = 'fk_dev_mov_verificado_por') THEN
    ALTER TABLE devolucion_movimiento ADD CONSTRAINT fk_dev_mov_verificado_por FOREIGN KEY (verificado_por_usuario_id) REFERENCES usuario(id);
  END IF;
  IF NOT EXISTS (SELECT 1 FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_movimiento' AND CONSTRAINT_NAME = 'fk_dev_mov_confirmado_por') THEN
    ALTER TABLE devolucion_movimiento ADD CONSTRAINT fk_dev_mov_confirmado_por FOREIGN KEY (confirmado_por_usuario_id) REFERENCES usuario(id);
  END IF;
  IF NOT EXISTS (SELECT 1 FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_movimiento' AND CONSTRAINT_NAME = 'fk_dev_mov_revierte_movimiento') THEN
    ALTER TABLE devolucion_movimiento ADD CONSTRAINT fk_dev_mov_revierte_movimiento FOREIGN KEY (revierte_movimiento_id) REFERENCES devolucion_movimiento(id);
  END IF;
  IF NOT EXISTS (SELECT 1 FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_movimiento' AND CONSTRAINT_NAME = 'ck_dev_mov_verif_actor') THEN
    ALTER TABLE devolucion_movimiento ADD CONSTRAINT ck_dev_mov_verif_actor CHECK ((verificado_en IS NULL) = (verificado_por_usuario_id IS NULL));
  END IF;
  IF NOT EXISTS (SELECT 1 FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_movimiento' AND CONSTRAINT_NAME = 'ck_dev_mov_verif_fecha') THEN
    ALTER TABLE devolucion_movimiento ADD CONSTRAINT ck_dev_mov_verif_fecha CHECK ((estado_verificacion = 'VERIFICADO') = (verificado_en IS NOT NULL));
  END IF;
  IF NOT EXISTS (SELECT 1 FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_movimiento' AND CONSTRAINT_NAME = 'ck_dev_mov_confirma') THEN
    ALTER TABLE devolucion_movimiento ADD CONSTRAINT ck_dev_mov_confirma CHECK ((confirmado_en IS NULL) = (confirmado_por_usuario_id IS NULL));
  END IF;
  IF NOT EXISTS (SELECT 1 FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_movimiento' AND CONSTRAINT_NAME = 'ck_dev_mov_forma') THEN
    ALTER TABLE devolucion_movimiento ADD CONSTRAINT ck_dev_mov_forma CHECK (CASE tipo_operacion WHEN 'INGRESO' THEN origen_fisico_id IS NULL AND destino_fisico_id IS NOT NULL WHEN 'TRASLADO' THEN origen_fisico_id IS NOT NULL AND destino_fisico_id IS NOT NULL AND origen_fisico_id <> destino_fisico_id WHEN 'CONSUMO_INTERNO' THEN origen_fisico_id IS NOT NULL AND destino_fisico_id IS NULL ELSE TRUE END);
  END IF;
  IF NOT EXISTS (SELECT 1 FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_movimiento' AND CONSTRAINT_NAME = 'ck_dev_mov_documento') THEN
    ALTER TABLE devolucion_movimiento ADD CONSTRAINT ck_dev_mov_documento CHECK (tipo_operacion IS NULL OR CHAR_LENGTH(TRIM(COALESCE(documento_folio, ''))) > 0 AND fecha_documento IS NOT NULL);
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

  ALTER TABLE devolucion_movimiento_item
    ADD COLUMN IF NOT EXISTS unidad VARCHAR(30) NULL DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS equivalencia_id BIGINT UNSIGNED NULL DEFAULT NULL;
  IF NOT EXISTS (SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_movimiento_item' AND INDEX_NAME = 'ix_dev_mi_equivalencia') THEN
    ALTER TABLE devolucion_movimiento_item ADD KEY ix_dev_mi_equivalencia (equivalencia_id);
  END IF;
  IF NOT EXISTS (SELECT 1 FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_movimiento_item' AND CONSTRAINT_NAME = 'fk_dev_mi_equivalencia') THEN
    ALTER TABLE devolucion_movimiento_item ADD CONSTRAINT fk_dev_mi_equivalencia FOREIGN KEY (equivalencia_id) REFERENCES devolucion_equivalencia(id);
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

  ALTER TABLE devolucion_resolucion
    ADD COLUMN IF NOT EXISTS estado_verificacion ENUM('PENDIENTE','VERIFICADO','OBSERVADO','SIMULADO','NO_APLICA') NOT NULL DEFAULT 'PENDIENTE',
    ADD COLUMN IF NOT EXISTS verificado_en DATETIME NULL DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS verificado_por_usuario_id BIGINT NULL DEFAULT NULL;
  IF NOT EXISTS (SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_resolucion' AND INDEX_NAME = 'ix_dev_res_verificado_por') THEN
    ALTER TABLE devolucion_resolucion ADD KEY ix_dev_res_verificado_por (verificado_por_usuario_id);
  END IF;
  IF NOT EXISTS (SELECT 1 FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_resolucion' AND CONSTRAINT_NAME = 'fk_dev_res_verificado_por') THEN
    ALTER TABLE devolucion_resolucion ADD CONSTRAINT fk_dev_res_verificado_por FOREIGN KEY (verificado_por_usuario_id) REFERENCES usuario(id);
  END IF;
  IF NOT EXISTS (SELECT 1 FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_resolucion' AND CONSTRAINT_NAME = 'ck_dev_res_verif_actor') THEN
    ALTER TABLE devolucion_resolucion ADD CONSTRAINT ck_dev_res_verif_actor CHECK ((verificado_en IS NULL) = (verificado_por_usuario_id IS NULL));
  END IF;
  IF NOT EXISTS (SELECT 1 FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_resolucion' AND CONSTRAINT_NAME = 'ck_dev_res_verif_fecha') THEN
    ALTER TABLE devolucion_resolucion ADD CONSTRAINT ck_dev_res_verif_fecha CHECK ((estado_verificacion = 'VERIFICADO') = (verificado_en IS NOT NULL));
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

  ALTER TABLE devolucion_resolucion_item
    ADD COLUMN IF NOT EXISTS justificacion_sin_nc TEXT NULL DEFAULT NULL;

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

  -- Restaurar exactamente el predicado de 002; aceptar una restriccion equivalente ya presente.
  IF NOT EXISTS (SELECT 1 FROM information_schema.CHECK_CONSTRAINTS
      WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'devolucion_resolucion'
        AND LOWER(REGEXP_REPLACE(CHECK_CLAUSE, CONCAT(CHAR(39), '[^', CHAR(39), ']*', CHAR(39), '(*SKIP)(*F)|[[:space:]`]'), '')) IN ('(alcance=''items''andestado_guia_finalisnull)or(alcance=''documento_completo''andestado_guia_finalisnotnullanddocumento_tipoisnullanddocumento_folioisnullanddocumento_nrointisnull)', '((alcance=''items''andestado_guia_finalisnull)or(alcance=''documento_completo''andestado_guia_finalisnotnullanddocumento_tipoisnullanddocumento_folioisnullanddocumento_nrointisnull))', 'alcance=''items''andestado_guia_finalisnulloralcance=''documento_completo''andestado_guia_finalisnotnullanddocumento_tipoisnullanddocumento_folioisnullanddocumento_nrointisnull', '(alcance=''items''andestado_guia_finalisnulloralcance=''documento_completo''andestado_guia_finalisnotnullanddocumento_tipoisnullanddocumento_folioisnullanddocumento_nrointisnull)', '(alcance=''items''andestado_guia_finalisnull)oralcance=''documento_completo''andestado_guia_finalisnotnullanddocumento_tipoisnullanddocumento_folioisnullanddocumento_nrointisnull', '((alcance=''items''andestado_guia_finalisnull)oralcance=''documento_completo''andestado_guia_finalisnotnullanddocumento_tipoisnullanddocumento_folioisnullanddocumento_nrointisnull)', 'alcance=''items''andestado_guia_finalisnullor(alcance=''documento_completo''andestado_guia_finalisnotnullanddocumento_tipoisnullanddocumento_folioisnullanddocumento_nrointisnull)', '(alcance=''items''andestado_guia_finalisnullor(alcance=''documento_completo''andestado_guia_finalisnotnullanddocumento_tipoisnullanddocumento_folioisnullanddocumento_nrointisnull))')) THEN
    ALTER TABLE devolucion_resolucion ADD CONSTRAINT ck_dev_res_alcance_doc CHECK ((alcance = 'ITEMS' AND estado_guia_final IS NULL) OR (alcance = 'DOCUMENTO_COMPLETO' AND estado_guia_final IS NOT NULL AND documento_tipo IS NULL AND documento_folio IS NULL AND documento_nroint IS NULL));
  END IF;

  INSERT INTO devolucion_destino_fisico (codigo, nombre, bloquea_venta, requiere_calidad, activo, orden)
  SELECT 'BOD101', 'Bodega 101 - Materia prima reutilizable', 1, 1, 1, 25
  WHERE NOT EXISTS (SELECT 1 FROM devolucion_destino_fisico WHERE codigo = 'BOD101');

  -- PHP: validar pertenencia al expediente y a la partida; bloquear lineas de origen, NC e inventario antes de sumar imputaciones.
  -- PHP: permitir NC sin saldo fisico previo; SIN_MODIFICACION no acredita dinero ni libera saldo por defecto.
  -- PHP: comprobar en origen la factura relacionada antes de imputar NC de una guia; conservar evidencia y no deducirla del folio.
  -- PHP: reservar/evaluar solo identidades inequívocas, aplicar equivalencias y separar simulaciones del saldo real.
  -- PHP: confirmar traslados sobre los movimientos existentes; NC y Guia de Entrada no son dos ingresos por su sola asociacion.
  -- PHP: cerrar cada dimension por separado, impidiendo su cierre si falta verificar un documento obligatorio.
  -- PHP: no admitir REENVIO/ANULAR_GUIA en altas nuevas; conservar catalogos, cantidades e interpretacion historica.

END$$
DELIMITER ;
