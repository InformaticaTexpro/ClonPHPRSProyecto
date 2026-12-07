ALTER TABLE venta_reconocimiento_diferido
    ADD COLUMN IF NOT EXISTS periodo_reconocimiento DATE NULL AFTER activado_en;

UPDATE venta_reconocimiento_diferido
SET periodo_reconocimiento = DATE_FORMAT(activado_en, '%Y-%m-01')
WHERE estado = 'ACTIVADA' AND activado_en IS NOT NULL AND periodo_reconocimiento IS NULL;
