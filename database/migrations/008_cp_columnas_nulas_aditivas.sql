-- Delta C&P optativo, después de auditar el clon. Solo columnas simples NULL faltantes.
-- Deliberadamente omite cambios de semántica, backfill, índices, secuencias y permisos.
SET @cp_group_concat_previo = @@SESSION.group_concat_max_len;
SET SESSION group_concat_max_len = 4096;

SET @cp_sql = COALESCE((
    SELECT CONCAT('ALTER TABLE cliente_solicitud ', GROUP_CONCAT(CONCAT('ADD COLUMN ', faltante.columna, ' ', faltante.definicion) ORDER BY faltante.columna SEPARATOR ', '))
    FROM (
        SELECT 'rechazo_motivo_codigo' AS columna, 'VARCHAR(64) NULL' AS definicion
        UNION ALL SELECT 'rechazo_motivo_texto', 'VARCHAR(120) NULL'
        UNION ALL SELECT 'rechazo_comentario', 'TEXT NULL'
        UNION ALL SELECT 'rechazado_por', 'BIGINT NULL'
        UNION ALL SELECT 'rechazado_por_nombre', 'VARCHAR(255) NULL'
        UNION ALL SELECT 'rechazado_en', 'DATETIME NULL'
        UNION ALL SELECT 'apelable_hasta', 'DATETIME NULL'
        UNION ALL SELECT 'apelada_en', 'DATETIME NULL'
        UNION ALL SELECT 'apelacion_comentario', 'TEXT NULL'
        UNION ALL SELECT 'apelacion_resultado', 'VARCHAR(30) NULL'
        UNION ALL SELECT 'apelacion_resuelta_en', 'DATETIME NULL'
        UNION ALL SELECT 'solicitud_anterior_id', 'BIGINT UNSIGNED NULL'
        UNION ALL SELECT 'ciclo_comercial_id', 'BIGINT UNSIGNED NULL'
    ) AS faltante
    JOIN information_schema.TABLES t ON t.TABLE_SCHEMA=DATABASE()
        AND t.TABLE_NAME='cliente_solicitud' AND t.TABLE_TYPE='BASE TABLE'
    LEFT JOIN information_schema.COLUMNS c ON c.TABLE_SCHEMA=t.TABLE_SCHEMA
        AND c.TABLE_NAME=t.TABLE_NAME AND c.COLUMN_NAME=faltante.columna
    WHERE c.COLUMN_NAME IS NULL
), 'DO 0');
PREPARE cp_delta FROM @cp_sql;
EXECUTE cp_delta;
DEALLOCATE PREPARE cp_delta;

SET @cp_sql = COALESCE((
    SELECT CONCAT('ALTER TABLE cliente_solicitud_ficha ', GROUP_CONCAT(CONCAT('ADD COLUMN ', faltante.columna, ' VARCHAR(64) NULL') ORDER BY faltante.columna SEPARATOR ', '))
    FROM (
        SELECT 'origen_codigo' AS columna UNION ALL SELECT 'rubro_codigo' UNION ALL SELECT 'forma_pago_codigo'
    ) AS faltante
    JOIN information_schema.TABLES t ON t.TABLE_SCHEMA=DATABASE()
        AND t.TABLE_NAME='cliente_solicitud_ficha' AND t.TABLE_TYPE='BASE TABLE'
    LEFT JOIN information_schema.COLUMNS c ON c.TABLE_SCHEMA=t.TABLE_SCHEMA
        AND c.TABLE_NAME=t.TABLE_NAME AND c.COLUMN_NAME=faltante.columna
    WHERE c.COLUMN_NAME IS NULL
), 'DO 0');
PREPARE cp_delta FROM @cp_sql;
EXECUTE cp_delta;
DEALLOCATE PREPARE cp_delta;
SET SESSION group_concat_max_len = @cp_group_concat_previo;
