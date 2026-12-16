<?php
declare(strict_types=1);

final class ControlGuiasSiiService
{
    private const CARGAS = 'SELECT c.id, c.anio, c.mes, c.fecha_captura, c.usuario_id, c.nombre_archivo,
        c.hash_archivo, c.cantidad_registros, c.vigente, c.created_at, u.nombre AS usuario
        FROM control_guia_sii_carga c JOIN usuario u ON u.id = c.usuario_id';

    public function __construct(private Database $db) {}

    public function importar(array $archivo, string $captura, int $usuarioId): array
    {
        $ruta = $archivo['tmp_name'] ?? null;
        $nombre = $archivo['name'] ?? null;
        if (($archivo['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK
            || !is_string($ruta) || !is_string($nombre) || !is_uploaded_file($ruta)) {
            throw new RuntimeException('No se recibió un Excel válido. El máximo es 20 MB.', 422);
        }
        return $this->registrar($ruta, $nombre, $captura, $usuarioId);
    }

    public function registrar(string $ruta, string $nombre, string $captura, int $usuarioId): array
    {
        $nombre = basename(str_replace('\\', '/', $nombre));
        $nombre = trim(preg_replace('/[\x00-\x1f\x7f]/u', '', $nombre) ?? '');
        if ($nombre === '' || mb_strlen($nombre) > 255) throw new RuntimeException('Nombre de archivo inválido.', 422);
        $hash = is_file($ruta) && filesize($ruta) <= ControlGuiasExcel::MAX_BYTES ? hash_file('sha256', $ruta) : false;
        if ($hash === false) throw new RuntimeException('No se pudo leer el Excel o supera 20 MB.', 422);
        $datos = (new ControlGuiasExcel())->leer($ruta, $nombre);
        $registros = $datos['registros'];
        if (substr($captura, 0, 7) !== $datos['periodo'] || max(array_column($registros, 'fecha')) > $captura) {
            throw new RuntimeException('La fecha de captura debe corresponder al mes del Excel y cubrir todas sus guías.', 422);
        }
        [$anio, $mes] = array_map('intval', explode('-', $datos['periodo']));
        $pdo = $this->db->mysql();
        $pdo->beginTransaction();
        try {
            // Serializa las cargas incluso cuando el período aún no tiene versiones.
            if (!$this->db->fetchOne("SELECT id FROM menu WHERE codigo='facturacion_control_guias' FOR UPDATE")) {
                throw new RuntimeException('Control de Guías aún no está configurado.', 503);
            }
            if ($this->db->fetchOne('SELECT id FROM control_guia_sii_carga WHERE anio=? AND mes=? AND hash_archivo=? FOR UPDATE',
                [$anio, $mes, $hash])) {
                throw new RuntimeException('Este mismo archivo ya fue cargado para el período.', 409);
            }
            $this->db->execute('UPDATE control_guia_sii_carga SET vigente=0 WHERE anio=? AND mes=? AND vigente=1', [$anio, $mes]);
            $this->db->execute('INSERT INTO control_guia_sii_carga
                (anio,mes,fecha_captura,usuario_id,nombre_archivo,hash_archivo,cantidad_registros) VALUES (?,?,?,?,?,?,?)',
                [$anio, $mes, $captura, $usuarioId, $nombre, $hash, count($registros)]);
            $id = (int)$pdo->lastInsertId();
            $insertar = $pdo->prepare('INSERT INTO control_guia_sii_detalle (carga_id,folio,fecha_documento,monto_neto,anulada) VALUES (?,?,?,?,?)');
            foreach ($registros as $fila) {
                $insertar->execute([$id,$fila['folio'],$fila['fecha'],$fila['monto'],(int)$fila['anulada']]);
            }
            $carga = $this->db->fetchOne(self::CARGAS.' WHERE c.id=?', [$id]);
            $pdo->commit();
            return $carga;
        } catch (Throwable $error) {
            $pdo->rollBack();
            throw $error;
        }
    }

    public function historial(): array
    {
        return $this->db->fetchAll(self::CARGAS.' ORDER BY c.id DESC');
    }

    public function vigentes(string $desde, string $hasta): array
    {
        return $this->db->fetchAll(self::CARGAS.' WHERE c.periodo_vigente BETWEEN ? AND ? ORDER BY c.periodo_vigente',
            [(int)str_replace('-', '', substr($desde, 0, 7)), (int)str_replace('-', '', substr($hasta, 0, 7))]);
    }

    public function registros(array $ids, string $desde, string $hasta): array
    {
        if (!$ids) return [];
        $in = implode(',', array_fill(0, count($ids), '?'));
        return $this->db->fetchAll("SELECT folio, fecha_documento AS fecha, monto_neto AS monto, anulada
            FROM control_guia_sii_detalle WHERE carga_id IN ($in) AND fecha_documento BETWEEN ? AND ? ORDER BY folio",
            [...$ids, $desde, $hasta]);
    }
}
