-- Precio opcional en borradores e histórico. Sin relleno de solicitudes existentes.
SET @cp_precio_ddl = IF(EXISTS (
    SELECT 1 FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='cliente_solicitud' AND COLUMN_NAME='tipo_precio'
), 'DO 0', 'ALTER TABLE cliente_solicitud ADD COLUMN tipo_precio VARCHAR(20) NULL');
PREPARE cp_precio_stmt FROM @cp_precio_ddl;
EXECUTE cp_precio_stmt;
DEALLOCATE PREPARE cp_precio_stmt;
