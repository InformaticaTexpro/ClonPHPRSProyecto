<?php
declare(strict_types=1);

require_once __DIR__ . '/DevolucionesSoftlandService.php';
require_once __DIR__ . '/DevolucionesAccess.php';
require_once __DIR__ . '/VentasPropiasAccess.php';
require_once __DIR__ . '/DevolucionesFlujo.php';
require_once __DIR__ . '/DevolucionesOperaciones.php';
require_once __DIR__ . '/DevolucionesDocumentosFlujo.php';
require_once __DIR__ . '/DevolucionesEstadisticas.php';

final class DevolucionesService
{
    use DevolucionesFlujo;
    use DevolucionesOperaciones;
    use DevolucionesDocumentosFlujo;
    use DevolucionesEstadisticas;
    private const CATALOGOS = [
        'motivos' => 'devolucion_motivo', 'responsabilidades' => 'devolucion_origen_responsabilidad',
        'resoluciones' => 'devolucion_resolucion_tipo', 'destinos' => 'devolucion_destino_fisico',
    ];
    private const SNAPSHOT = [
        'tipo_documento_origen', 'tipo_softland', 'folio_origen', 'nroint_origen', 'fecha_documento_origen',
        'bodega_origen', 'rut_cliente', 'codaux_cliente', 'cliente_nombre', 'codigo_vendedor', 'vendedor_nombre',
    ];
    private const FISICOS_HABILITADOS = ['AUTORIZADA', 'RESUELTA'];
    private const RELACIONES_ENTREGA = ['CLIENTE', 'VENDEDOR_TEXPRO', 'TRANSPORTE', 'OTRO'];
    private const RESULTADOS_CALIDAD = ['CONFORME'=>'Conforme', 'NO_CONFORME'=>'No conforme', 'OBSERVADO'=>'Observado'];
    private const CAPTURA_GUIA_SQL = "h.accion IN ('DEV_CREADO','DEV_ACTUALIZADO')";
    private const AREAS_PROCESO = [
        'RESPALDO_VENTAS'=>'VENTAS', 'AUTORIZACION'=>'FACTURACION', 'RECEPCION'=>'BODEGA',
        'MOVIMIENTO_FISICO'=>'BODEGA', 'RESOLUCION_COMERCIAL'=>'FACTURACION', 'CONTROL_CALIDAD'=>'LABORATORIO',
        'CIERRE'=>'FACTURACION',
    ];
    private const DESDE_PNC = "FROM devolucion_movimiento m
        JOIN devolucion_movimiento_item mi ON mi.movimiento_id=m.id
        JOIN devolucion_destino_fisico destino ON destino.id=m.destino_fisico_id
        WHERE m.estado='REGISTRADO' AND destino.codigo='PNC'";
    private Closure $leerDocumento;

    public function __construct(private Database $db, ?callable $lector = null, private ?Closure $pruebaNotificacion = null)
    {
        $this->leerDocumento = Closure::fromCallable($lector ?? [new DevolucionesSoftlandService($db), 'documento']);
    }

    private function filas(string $sql, array $params = []): array
    {
        return $this->db->fetchAll($sql, $params);
    }

    private function fila(string $sql, array $params = []): ?array
    {
        return $this->filas($sql, $params)[0] ?? null;
    }

    /** Las tablas y claves provienen exclusivamente de este servicio. */
    private function insertar(string $tabla, array $datos): int
    {
        $claves = implode(', ', array_keys($datos));
        $valores = implode(', ', array_fill(0, count($datos), '?'));
        $this->db->execute("INSERT INTO $tabla ($claves) VALUES ($valores)", array_values($datos));
        return (int)$this->db->mysql()->lastInsertId();
    }

    private function actualizar(string $tabla, int $id, array $datos): void
    {
        $sets = implode(', ', array_map(static fn(string $campo): string => "$campo=?", array_keys($datos)));
        $this->db->execute("UPDATE $tabla SET $sets WHERE id=?", [...array_values($datos), $id]);
    }

    private function transaccion(callable $operacion): mixed
    {
        $pdo = $this->db->mysql();
        $pdo->beginTransaction();
        try {
            $resultado = $operacion();
            $pdo->commit();
            return $resultado;
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ($error instanceof PDOException && in_array($error->errorInfo[1] ?? null, [1205, 1213], true)) {
                throw new RuntimeException('El expediente está siendo actualizado. Reintente la operación.', 409);
            }
            throw $error;
        }
    }

    private function id(mixed $valor, string $campo = 'id'): int
    {
        $id = (is_int($valor) || is_string($valor)) ? filter_var($valor, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false;
        if ($id === false) throw new RuntimeException("Identificador inválido: $campo.", 422);
        return $id;
    }

    private function usuario(array $actor): int
    {
        $id = (int)($actor['sub'] ?? $actor['id'] ?? 0);
        if ($id <= 0) throw new RuntimeException('Sesión requerida.', 401);
        return $id;
    }

    private function texto(array $datos, string $campo, int $maximo, bool $obligatorio = false): ?string
    {
        $valor = $datos[$campo] ?? null;
        if ($valor !== null && !is_string($valor) && !is_int($valor)) throw new RuntimeException("Campo inválido: $campo.", 422);
        $valor = trim((string)$valor);
        if (mb_strlen($valor) > $maximo || ($obligatorio && $valor === '')) throw new RuntimeException("Campo inválido: $campo.", 422);
        return $valor === '' ? null : $valor;
    }

    private function fecha(array $datos, string $campo): ?string
    {
        $fecha = $this->texto($datos, $campo, 10);
        if ($fecha === null) return null;
        $valor = DateTimeImmutable::createFromFormat('!Y-m-d', $fecha);
        if (!$valor || $valor->format('Y-m-d') !== $fecha) throw new RuntimeException("Fecha inválida: $campo.", 422);
        return $fecha;
    }

    private function unidades(mixed $valor, bool $cero = false): int
    {
        if (!is_int($valor) && !is_float($valor) && !is_string($valor)) throw new RuntimeException('Cantidad inválida.', 422);
        if (!preg_match('/^\d{1,11}(?:\.\d{1,4})?$/D', (string)$valor)) throw new RuntimeException('Cantidad inválida.', 422);
        [$entero, $decimal] = array_pad(explode('.', (string)$valor, 2), 2, '');
        $cantidad = (int)$entero * 10000 + (int)str_pad($decimal, 4, '0');
        if (!$cero && $cantidad === 0) throw new RuntimeException('La cantidad debe ser mayor a cero.', 422);
        return $cantidad;
    }

    private function decimal(int $cantidad): string
    {
        return sprintf('%d.%04d', intdiv($cantidad, 10000), $cantidad % 10000);
    }

    private function area(array $actor, string $area): bool
    {
        if ($area === 'ventas' && VentasPropiasAccess::esJefatura($actor)) {
            return VentasPropiasAccess::ventasHabilitadas($actor, [VentasPropiasAccess::DEVOLUCIONES]);
        }
        if ($area === 'administracion' && !empty($actor['is_admin'])) return true;
        foreach ($actor['perfiles'] ?? [] as $perfil) {
            if (strtolower((string)($perfil['codigo'] ?? '')) === $area) return true;
        }
        return $area === 'facturacion' ? DevolucionesAccess::esAreaFacturacion($actor)
            : strtolower(trim((string)($actor['area'] ?? ''))) === $area;
    }

    private function exigir(array $actor, string ...$areas): void
    {
        $this->usuario($actor);
        foreach ($areas as $area) if ($this->area($actor, $area)) return;
        throw new RuntimeException('Sin permiso para esta operación de Devoluciones.', 403);
    }

    private function vendedor(array $actor, ?string $codigo, ?int $asignado = null): bool
    {
        if (!$this->area($actor, 'ventas')) return false;
        $jefatura = VentasPropiasAccess::esJefatura($actor);
        if ($asignado !== null && $asignado !== $this->usuario($actor)) return false;
        if ($asignado !== null && !$jefatura) return true;
        $vendedores = $jefatura ? VentasPropiasAccess::relacionesPropias($actor) : ($actor['vendedores'] ?? []);
        foreach ($vendedores as $vendedor) {
            if ($codigo !== null && strcasecmp(trim((string)($vendedor['cod_vendedor'] ?? '')), $codigo) === 0) return true;
        }
        return false;
    }

    private function expediente(int $id, bool $bloquear = false): array
    {
        $fila = $this->fila('SELECT * FROM devolucion WHERE id=?' . ($bloquear ? ' FOR UPDATE' : ''), [$id]);
        if (!$fila) throw new RuntimeException('Devolución no encontrada.', 404);
        return $fila;
    }

    private function ver(array $actor, array $dev, ?string $scope = null): void
    {
        [$visibilidad, $params] = $this->visibilidad($actor, $scope);
        if ($visibilidad === '1=1' || $this->fila("SELECT d.id FROM devolucion d WHERE d.id=? AND ($visibilidad)", [$dev['id'], ...$params])) return;
        throw new RuntimeException('Sin acceso a esta devolución.', 403);
    }

    private function catalogo(string $tipo, mixed $id): array
    {
        $tabla = self::CATALOGOS[$tipo];
        $fila = $this->fila("SELECT * FROM $tabla WHERE id=? AND activo=1", [$this->id($id, $tipo)]);
        if (!$fila) throw new RuntimeException("Catálogo inactivo o inexistente: $tipo.", 422);
        return $fila;
    }

    public function catalogos(array $actor): array
    {
        $this->validarScope($actor, null);
        $datos = [];
        foreach (self::CATALOGOS as $clave => $tabla) {
            $datos[$clave] = $this->filas("SELECT * FROM $tabla WHERE activo=1 ORDER BY orden, id");
        }
        return $datos;
    }

    public function contexto(array $actor, ?string $scope = null): array
    {
        $this->validarScope($actor, $scope);
        $catalogos = $this->catalogos($actor);
        $comercial = $scope === null || $scope === 'facturacion';
        return ['catalogos' => $catalogos, 'puede_crear' => $comercial && $this->gestiona($actor),
            'resultados_calidad' => self::RESULTADOS_CALIDAD,
            'ejecutivos' => $comercial && $this->puedeAsignar($actor) ? $this->usuariosArea('facturacion', todos: true) : []];
    }

    private function gestiona(array $actor): bool
    {
        return $this->area($actor, 'facturacion') || $this->area($actor, 'administracion');
    }

    private function puedeAsignar(array $actor): bool
    {
        return $this->area($actor, 'administracion') || $this->area($actor, 'gerencia');
    }

    private function documento(array $datos): array
    {
        $tipo = $this->texto($datos, 'tipo', 10, true);
        if (!in_array($tipo, ['FACTURA', 'GUIA'], true)) throw new RuntimeException('Use FACTURA o GUIA.', 422);
        $folio = $this->texto($datos, 'folio', 50, true);
        if (!ctype_digit($folio) || ltrim($folio, '0') === '') throw new RuntimeException('Folio inválido.', 422);
        $bodega = $this->texto($datos, 'bodega', 30);
        return ($this->leerDocumento)($tipo, $folio, $bodega);
    }

    public function buscar(array $actor, array $datos): array
    {
        $this->exigir($actor, 'facturacion', 'administracion', 'gerencia');
        $id = isset($datos['devolucion_id']) ? $this->id($datos['devolucion_id'], 'devolucion_id') : null;
        if ($id !== null) $this->exigir($actor, 'facturacion', 'administracion');
        $doc = $id === null ? $this->documento($datos) : $this->documentoBorrador($this->expediente($id));
        $consumo = $this->consumoDocumento($doc, $id ?? 0);
        foreach ($doc['lineas'] as &$linea) {
            $total = $linea['cantidad_documento'];
            $linea['cantidad_disponible'] = $total === null ? null : $this->decimal(max(0,
                $this->unidades($total, true) - ($consumo[$linea['linea_origen']] ?? 0)));
        }
        return $doc;
    }

    private function documentoBorrador(array $origen): array
    {
        $this->estadoPermitido($origen, ['BORRADOR']);
        $doc = ($this->leerDocumento)($origen['tipo_documento_origen'], $origen['folio_origen'],
            $origen['bodega_origen'], (int)$origen['nroint_origen']);
        if ((int)$doc['nroint_origen'] !== (int)$origen['nroint_origen'] || $doc['tipo_softland'] !== $origen['tipo_softland']) {
            throw new RuntimeException('El documento de origen cambió de identidad.', 409);
        }
        return $doc;
    }

    private function historia(int $id, ?array $actor, string $area, string $accion, ?array $antes, array $despues, ?string $comentario = null, array $detalle = [], ?int $itemId = null): void
    {
        $this->insertar('devolucion_historial', [
            'devolucion_id' => $id, 'devolucion_item_id' => $itemId, 'usuario_id' => $actor ? $this->usuario($actor) : null,
            'usuario_nombre' => mb_substr((string)($actor['nombre'] ?? 'SISTEMA'), 0, 150), 'area' => $area, 'accion' => $accion,
            'estado_comercial_anterior' => $antes['estado_comercial'] ?? null, 'estado_comercial_nuevo' => $despues['estado_comercial'],
            'estado_fisico_anterior' => $antes['estado_fisico'] ?? null, 'estado_fisico_nuevo' => $despues['estado_fisico'],
            'comentario' => $comentario, 'detalle_json' => json_encode($detalle, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'ip' => filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null,
        ]);
    }

    private function correlativo(int $anio): string
    {
        $this->db->execute('INSERT INTO devolucion_correlativo (anio) VALUES (?) ON DUPLICATE KEY UPDATE anio=anio', [$anio]);
        $fila = $this->fila('SELECT ultimo_numero FROM devolucion_correlativo WHERE anio=? FOR UPDATE', [$anio]);
        $numero = (int)$fila['ultimo_numero'] + 1;
        if ($numero > 999999) throw new RuntimeException('Correlativo anual agotado.', 409);
        $this->db->execute('UPDATE devolucion_correlativo SET ultimo_numero=? WHERE anio=?', [$numero, $anio]);
        return sprintf('DEV-%04d-%06d', $anio, $numero);
    }

    private function bloquearDocumento(array $doc, callable $operacion): mixed
    {
        if (empty($doc['tipo_softland']) || empty($doc['nroint_origen'])) throw new RuntimeException('Documento sin identidad verificable.', 422);
        $llave = 'gicotex.dev.' . hash('sha1', $doc['tipo_softland'] . ':' . $doc['nroint_origen']);
        if ((int)($this->fila('SELECT GET_LOCK(?, 5) AS ok', [$llave])['ok'] ?? 0) !== 1) {
            throw new RuntimeException('Documento ocupado. Reintente la operación.', 409);
        }
        try {
            return $this->transaccion($operacion);
        } finally {
            try {
                $this->fila('SELECT RELEASE_LOCK(?)', [$llave]);
            } catch (PDOException) {
                error_log('Devoluciones: no se pudo liberar la reserva del documento.');
            }
        }
    }

    private function itemsEntrada(array $datos): array
    {
        $items = $datos['items'] ?? null;
        if (!is_array($items) || !$items || !array_is_list($items) || count($items) > 500) {
            throw new RuntimeException('Envíe entre 1 y 500 ítems.', 422);
        }
        foreach ($items as $item) if (!is_array($item)) throw new RuntimeException('Ítem inválido.', 422);
        return $items;
    }

    private function consumoDocumento(array $doc, int $id, bool $bloquear = false): array
    {
        $consumo = [];
        foreach ($this->filas("SELECT i.linea_origen, i.cantidad_solicitada FROM devolucion d
            JOIN devolucion_item i ON i.devolucion_id=d.id
            WHERE d.tipo_softland=? AND d.nroint_origen=? AND d.id<>?
            AND d.estado_comercial NOT IN ('RECHAZADA','ANULADA')" . ($bloquear ? ' FOR UPDATE' : ''),
            [$doc['tipo_softland'], $doc['nroint_origen'], $id]) as $fila) {
            $linea = $fila['linea_origen'];
            $consumo[$linea] = ($consumo[$linea] ?? 0) + $this->unidades($fila['cantidad_solicitada']);
        }
        return $consumo;
    }

    private function guardarItems(int $id, array $doc, array $entrada): void
    {
        $lineas = [];
        foreach ($doc['lineas'] as $linea) {
            $clave = $this->id($linea['linea_origen'], 'linea_origen');
            if (isset($lineas[$clave])) throw new RuntimeException('Softland devolvió líneas de origen ambiguas.', 503);
            $lineas[$clave] = $linea;
        }
        $previos = array_column($this->items($id), null, 'linea_origen');
        $consumo = $this->consumoDocumento($doc, $id, true);
        $secuencia = $previos ? max(array_column($previos, 'secuencia')) : 0;
        $vistas = [];
        foreach ($entrada as $item) {
            $lineaId = $this->id($item['linea_origen'] ?? null, 'linea_origen');
            if (isset($vistas[$lineaId]) || !isset($lineas[$lineaId])) throw new RuntimeException('Línea de origen inexistente o repetida.', 422);
            $vistas[$lineaId] = true;
            $linea = $lineas[$lineaId];
            $solicitada = $this->unidades($item['cantidad_solicitada'] ?? null);
            $total = $linea['cantidad_documento'] === null ? null : $this->unidades($linea['cantidad_documento'], true);
            if ($total !== null && $solicitada + ($consumo[$lineaId] ?? 0) > $total) {
                throw new RuntimeException('La cantidad solicitada excede el saldo de la línea del documento.', 409);
            }
            $motivo = $this->catalogo('motivos', $item['motivo_id'] ?? null);
            $origen = isset($item['origen_responsabilidad_id']) ? $this->catalogo('responsabilidades', $item['origen_responsabilidad_id']) : null;
            $fila = [
                'codigo_producto' => $linea['codigo_producto'], 'descripcion_producto' => $linea['descripcion_producto'],
                'unidad' => $linea['unidad'], 'cantidad_documento' => $linea['cantidad_documento'],
                'cantidad_solicitada' => $this->decimal($solicitada), 'lote' => $this->texto($item, 'lote', 80),
                'motivo_id' => $motivo['id'], 'origen_responsabilidad_id' => $origen['id'] ?? null,
                'requiere_calidad' => $motivo['requiere_calidad_default'], 'observaciones' => $this->texto($item, 'observaciones', 4000),
            ];
            if (isset($previos[$lineaId])) $this->actualizar('devolucion_item', (int)$previos[$lineaId]['id'], $fila);
            else $this->insertar('devolucion_item', $fila + ['devolucion_id' => $id, 'linea_origen' => $lineaId, 'secuencia' => ++$secuencia]);
        }
        foreach (array_diff_key($previos, $vistas) as $item) {
            if ($this->fila('SELECT id FROM devolucion_adjunto WHERE devolucion_item_id=? LIMIT 1', [$item['id']])) {
                throw new RuntimeException('Hay un adjunto asociado a una línea que se intenta retirar.', 409);
            }
            $this->db->execute('DELETE FROM devolucion_item WHERE id=?', [$item['id']]);
        }
    }

    private function items(int $id, bool $bloquear = false): array
    {
        return $this->filas('SELECT * FROM devolucion_item WHERE devolucion_id=? ORDER BY secuencia'
            . ($bloquear ? ' FOR UPDATE' : ''), [$id]);
    }

    private function lineasGuiaCapturadas(int $id): ?array
    {
        $captura = $this->fila("SELECT h.detalle_json FROM devolucion_historial h
            WHERE h.devolucion_id=? AND " . self::CAPTURA_GUIA_SQL . " ORDER BY h.id DESC LIMIT 1", [$id]);
        return json_decode($captura['detalle_json'] ?? '{}', true)['lineas_documento'] ?? null;
    }

    private function cubreGuiaCompleta(?array $lineas, array $items): bool
    {
        if (!$lineas || count($lineas) !== count($items)) return false;
        $porLinea = array_column($items, null, 'linea_origen');
        foreach ($lineas as $linea) {
            $item = $porLinea[$linea['linea_origen']] ?? null;
            $cantidad = $linea['cantidad_documento'];
            if (!$item || $cantidad === null || $item['cantidad_documento'] === null || $item['codigo_producto'] !== $linea['codigo_producto']) return false;
            $total = $this->unidades($cantidad, true);
            if ($this->unidades($item['cantidad_solicitada']) !== $total
                || $this->unidades($item['cantidad_documento'], true) !== $total) return false;
        }
        return true;
    }

    public function guardar(array $actor, array $datos, ?int $id = null): array
    {
        $this->exigir($actor, 'facturacion', 'administracion');
        $usuario = $this->usuario($actor);
        $items = $this->itemsEntrada($datos);
        $observaciones = $this->texto($datos, 'observaciones', 4000);
        if ($id !== null) {
            $doc = $this->documentoBorrador($this->expediente($id));
        } else {
            if (!is_array($datos['documento'] ?? null)) throw new RuntimeException('Indique el documento de origen.', 422);
            $doc = $this->documento($datos['documento']);
        }
        return $this->bloquearDocumento($doc, function () use ($id, $actor, $usuario, $doc, $items, $observaciones): array {
            $antes = $id ? $this->expediente($id, true) : null;
            if ($antes) {
                $this->estadoPermitido($antes, ['BORRADOR']);
                $this->actualizar('devolucion', $id, ['observaciones' => $observaciones]);
            } else {
                $fecha = new DateTimeImmutable();
                $snapshot = array_intersect_key($doc, array_flip(self::SNAPSHOT));
                $id = $this->insertar('devolucion', $snapshot + [
                    'numero' => $this->correlativo((int)$fecha->format('Y')), 'fecha' => $fecha->format('Y-m-d'),
                    'creado_por_usuario_id' => $usuario, 'ejecutivo_usuario_id' => $usuario,
                    'responsable_usuario_id' => $usuario, 'observaciones' => $observaciones,
                ]);
            }
            $this->guardarItems($id, $doc, $items);
            $guardados = $this->items($id);
            $detalle = [];
            if ($doc['tipo_documento_origen'] === 'GUIA') {
                $lineas = ($antes ? $this->lineasGuiaCapturadas($id) : null)
                    ?? array_map(static fn(array $linea): array => array_intersect_key($linea,
                        array_flip(['linea_origen','codigo_producto','cantidad_documento'])), $doc['lineas']);
                $detalle = ['lineas_documento'=>$lineas, 'cubre_documento_completo'=>$this->cubreGuiaCompleta($lineas, $guardados)];
            }
            $despues = $this->expediente($id);
            $this->historia($id, $actor, 'FACTURACION', $antes ? 'DEV_ACTUALIZADO' : 'DEV_CREADO', $antes, $despues, null, $detalle);
            return $despues + ['items' => $guardados];
        });
    }

    private function estadoPermitido(array $dev, array $permitidos): void
    {
        if (!in_array($dev['estado_comercial'], $permitidos, true)) throw new RuntimeException('La operación no es válida para el estado comercial actual.', 409);
    }

    private function gestor(array $dev): int
    {
        return (int)($dev['ejecutivo_usuario_id'] ?? $dev['creado_por_usuario_id']);
    }

    private function notificar(int $id, string $evento, ?int $usuario, string $resumen): void
    {
        $estado = 'PENDIENTE';
        $error = null;
        try {
            if ($this->pruebaNotificacion) ($this->pruebaNotificacion)($evento);
        } catch (Throwable) {
            $estado = 'ERROR';
            $error = 'No se pudo preparar la notificación local.';
        }
        try {
            $destino = $usuario ? $this->fila('SELECT email FROM usuario WHERE id=? AND is_active=1', [$usuario]) : null;
            $this->insertar('devolucion_email_log', [
                'devolucion_id' => $id, 'evento' => $evento, 'destinatario_usuario_id' => $usuario,
                'destinatario_email' => $destino['email'] ?? null, 'asunto' => 'Devoluciones: ' . $evento,
                'mensaje_resumen' => $resumen, 'estado' => $estado, 'error_mensaje' => $error,
            ]);
        } catch (Throwable) {
            error_log('Devoluciones: no se pudo registrar la notificación del expediente ' . $id);
        }
    }

    private function usuariosArea(string $area, ?string $vendedor = null, ?int $id = null, bool $todos = false): array
    {
        $params = [$area, $area];
        $sql = 'SELECT u.id, u.nombre FROM usuario u WHERE u.is_active=1 AND (LOWER(u.area)=? OR EXISTS (
            SELECT 1 FROM usuario_perfil up JOIN perfil p ON p.id=up.perfil_id
            WHERE up.usuario_id=u.id AND up.activo=1 AND p.activo=1 AND p.codigo=?))';
        if ($vendedor !== null) {
            $sql .= ' AND EXISTS (SELECT 1 FROM usuario_vendedor uv WHERE uv.usuario_id=u.id AND TRIM(uv.cod_vendedor)=?)';
            $params[] = $vendedor;
        }
        if ($id !== null) {
            $sql .= ' AND u.id=?';
            $params[] = $id;
        }
        return $this->filas($sql . ($todos ? ' ORDER BY u.nombre, u.id' : ' ORDER BY u.id LIMIT 2'), $params);
    }

    private function destinatario(string $area, ?string $codigo = null): ?int
    {
        $filas = $this->usuariosArea($area, $codigo);
        return count($filas) === 1 ? (int)$filas[0]['id'] : null;
    }

    private function notificarArea(int $id, string $evento, string $area, string $resumen, ?string $codigo = null): void
    {
        try {
            $usuario = $this->destinatario($area, $codigo);
        } catch (Throwable) {
            $usuario = null;
        }
        $this->notificar($id, $evento, $usuario, $resumen);
    }

    public function asignar(array $actor, int $id, array $datos): array
    {
        $this->exigir($actor, 'administracion', 'gerencia');
        $ejecutivo = $this->id($datos['ejecutivo_usuario_id'] ?? null, 'ejecutivo_usuario_id');
        if (!$this->usuariosArea('facturacion', null, $ejecutivo)) {
            throw new RuntimeException('Seleccione un ejecutivo activo de Facturación.', 422);
        }
        return $this->transaccion(function () use ($actor, $id, $ejecutivo): array {
            $antes = $this->expediente($id, true);
            $this->estadoPermitido($antes, ['BORRADOR','PENDIENTE_RESPALDO','EN_REVISION','AUTORIZADA','RESUELTA']);
            $cambios = ['ejecutivo_usuario_id' => $ejecutivo];
            if ((int)$antes['responsable_usuario_id'] === $this->gestor($antes)) $cambios['responsable_usuario_id'] = $ejecutivo;
            $this->actualizar('devolucion', $id, $cambios);
            $dev = $this->expediente($id);
            $this->historia($id, $actor, $this->area($actor, 'administracion') ? 'ADMINISTRACION' : 'GERENCIA',
                'EJECUTIVO_ASIGNADO', $antes, $dev, null, $cambios);
            return $dev;
        });
    }

    public function solicitarRespaldo(array $actor, int $id, array $datos): array
    {
        $this->exigir($actor, 'facturacion', 'administracion');
        $motivo = $this->texto($datos, 'motivo_solicitud', 4000, true);
        $limite = $this->fecha($datos, 'fecha_limite');
        [$dev, $vendedor] = $this->transaccion(function () use ($actor, $id, $motivo, $limite): array {
            $antes = $this->expediente($id, true);
            $this->estadoPermitido($antes, ['BORRADOR','EN_REVISION']);
            $codigo = $antes['codigo_vendedor'];
            $vendedor = $codigo ? $this->destinatario('ventas', $codigo) : null;
            $respaldo = $this->insertar('devolucion_respaldo', [
                'devolucion_id' => $id, 'codigo_vendedor' => $codigo, 'vendedor_usuario_id' => $vendedor,
                'solicitado_por_usuario_id' => $this->usuario($actor), 'motivo_solicitud' => $motivo, 'fecha_limite' => $limite,
            ]);
            $this->actualizar('devolucion', $id, ['estado_comercial' => 'PENDIENTE_RESPALDO', 'responsable_usuario_id' => $vendedor]);
            $dev = $this->expediente($id);
            $this->historia($id, $actor, 'FACTURACION', 'RESPALDO_SOLICITADO', $antes, $dev, $motivo, ['respaldo_id' => $respaldo]);
            return [$dev + ['respaldo_id' => $respaldo], $vendedor];
        });
        $this->notificar($id, 'RESPALDO_SOLICITADO', $vendedor, $motivo);
        return $dev;
    }

    public function gestionarRespaldo(array $actor, int $id, int $respaldoId, string $accion, array $datos): array
    {
        $this->exigir($actor, ...($accion === 'responder' ? ['ventas'] : ['facturacion','administracion']));
        $observaciones = $this->texto($datos, 'observaciones', 4000, $accion === 'rechazar');
        $respuesta = $this->texto($datos, 'respuesta', 4000, $accion === 'responder');
        $dev = $this->transaccion(function () use ($actor, $id, $respaldoId, $accion, $observaciones, $respuesta): array {
            $antes = $this->expediente($id, true);
            $respaldo = $this->fila('SELECT * FROM devolucion_respaldo WHERE id=? AND devolucion_id=? FOR UPDATE', [$respaldoId, $id]);
            if (!$respaldo) throw new RuntimeException('Respaldo no encontrado en el expediente.', 404);
            if ($accion === 'responder' && !$this->vendedor($actor, $respaldo['codigo_vendedor'],
                isset($respaldo['vendedor_usuario_id']) ? (int)$respaldo['vendedor_usuario_id'] : null)) {
                throw new RuntimeException('El respaldo corresponde a otro vendedor.', 403);
            }
            [$esperado, $nuevo, $estadoDev, $evento] = match ($accion) {
                'responder' => ['PENDIENTE','RECIBIDO','PENDIENTE_RESPALDO','RESPALDO_RESPONDIDO'],
                'cancelar' => ['PENDIENTE','CANCELADO','PENDIENTE_RESPALDO','RESPALDO_CANCELADO'],
                'validar' => ['RECIBIDO','VALIDADO','EN_REVISION','RESPALDO_VALIDADO'],
                'rechazar' => ['RECIBIDO','RECHAZADO','EN_REVISION','RESPALDO_RECHAZADO'],
            };
            $this->estadoPermitido($antes, [$estadoDev]);
            if ($respaldo['estado'] !== $esperado) throw new RuntimeException('El respaldo ya cambió de estado.', 409);
            $cambios = ['estado' => $nuevo];
            if ($observaciones !== null) $cambios['observaciones'] = $observaciones;
            if ($accion === 'responder') $cambios += [
                'respondido_por_usuario_id' => $this->usuario($actor), 'respondido_en' => date('Y-m-d H:i:s'), 'respuesta' => $respuesta,
            ];
            $this->actualizar('devolucion_respaldo', $respaldoId, $cambios);
            $this->actualizar('devolucion', $id, ['estado_comercial' => 'EN_REVISION', 'responsable_usuario_id' => $this->gestor($antes)]);
            $dev = $this->expediente($id);
            $this->historia($id, $actor, $accion === 'responder' ? 'VENTAS' : 'FACTURACION', $evento, $antes, $dev,
                $observaciones ?? $respuesta, ['respaldo_id' => $respaldoId, 'estado_respaldo' => $nuevo]);
            return $dev;
        });
        if ($accion === 'responder') $this->notificar($id, 'RESPALDO_RESPONDIDO', $this->gestor($dev), 'Respaldo de Ventas recibido.');
        return $dev;
    }

    public function comercial(array $actor, int $id, string $accion, array $datos): array
    {
        $this->exigir($actor, 'facturacion', 'administracion');
        $usuario = $this->usuario($actor);
        $motivo = $this->texto($datos, 'motivo', 4000, in_array($accion, ['rechazar','anular'], true));
        $dev = $this->transaccion(function () use ($actor, $usuario, $id, $accion, $motivo): array {
            $antes = $this->expediente($id, true);
            [$permitidos, $nuevo, $evento] = match ($accion) {
                'revisar' => [['BORRADOR'],'EN_REVISION','DEV_EN_REVISION'],
                'autorizar' => [['EN_REVISION'],'AUTORIZADA','AUTORIZADO'],
                'rechazar' => [['BORRADOR','EN_REVISION','PENDIENTE_RESPALDO'],'RECHAZADA','RECHAZADO'],
                'anular' => [['BORRADOR','EN_REVISION','PENDIENTE_RESPALDO','AUTORIZADA'],'ANULADA','DEV_ANULADO'],
            };
            $this->estadoPermitido($antes, $permitidos);
            if ($accion === 'anular' && $antes['estado_fisico'] !== 'NO_RECIBIDO') {
                throw new RuntimeException('Un expediente con recepción física no puede anularse por esta operación.', 409);
            }
            $cambios = ['estado_comercial' => $nuevo, 'responsable_usuario_id' => $this->gestor($antes)];
            if ($accion === 'autorizar') {
                $cambios['responsable_usuario_id'] = $this->destinatario('bodega');
                $cambios += ['autorizado_por_usuario_id' => $usuario, 'autorizado_en' => date('Y-m-d H:i:s')];
                $this->db->execute("UPDATE devolucion_item SET estado='ACEPTADO' WHERE devolucion_id=?", [$id]);
            } elseif ($accion === 'rechazar') {
                $cambios += ['rechazado_por_usuario_id' => $usuario, 'rechazado_en' => date('Y-m-d H:i:s'), 'motivo_rechazo' => $motivo];
                $this->db->execute("UPDATE devolucion_item SET estado='RECHAZADO' WHERE devolucion_id=?", [$id]);
            }
            if (in_array($accion, ['rechazar','anular'], true)) {
                $this->db->execute("UPDATE devolucion_respaldo SET estado='CANCELADO' WHERE devolucion_id=? AND estado='PENDIENTE'", [$id]);
            }
            $this->actualizar('devolucion', $id, $cambios);
            $dev = $this->expediente($id);
            $this->historia($id, $actor, 'FACTURACION', $evento, $antes, $dev, $motivo);
            return $dev;
        });
        if ($accion === 'autorizar') $this->notificar($id, 'DEV_AUTORIZADO', $dev['responsable_usuario_id'] ? (int)$dev['responsable_usuario_id'] : null, 'Devolución esperada en Bodega.');
        return $dev;
    }

    private function cantidadesPorItem(int $id, string $tipo): array
    {
        $condicion = match ($tipo) {
            'recepcion' => "c.estado IN ('PARCIAL','COMPLETA')",
            'resolucion' => "c.estado='ACTIVA' AND c.alcance='ITEMS'",
        };
        return array_column($this->filas("SELECT i.devolucion_item_id, SUM(i.cantidad) AS total
            FROM devolucion_{$tipo}_item i JOIN devolucion_$tipo c ON c.id=i.{$tipo}_id
            WHERE c.devolucion_id=? AND $condicion GROUP BY i.devolucion_item_id", [$id]), 'total', 'devolucion_item_id');
    }

    private function filasFisicas(array $datos, array $items, array $previos, string $limite): array
    {
        $resultado = [];
        foreach ($this->itemsEntrada($datos) as $linea) {
            $itemId = $this->id($linea['devolucion_item_id'] ?? null, 'devolucion_item_id');
            if (!isset($items[$itemId]) || isset($resultado[$itemId])) throw new RuntimeException('Ítem ajeno al expediente o repetido.', 422);
            $cantidad = $this->unidades($linea['cantidad'] ?? null);
            if ($cantidad + $this->unidades($previos[$itemId] ?? 0, true) > $this->unidades($items[$itemId][$limite], true)) {
                $mensaje = match (true) {
                    $limite === 'cantidad_solicitada' => 'La cantidad recibida supera la solicitada.',
                    !empty($items[$itemId]['medicion_pendiente']) => 'La cantidad física debe ser determinada por Control de Calidad antes de registrar el movimiento.',
                    default => 'La cantidad movida supera la cantidad física disponible.',
                };
                throw new RuntimeException($mensaje, 409);
            }
            $resultado[$itemId] = [
                'devolucion_item_id' => $itemId, 'cantidad' => $this->decimal($cantidad),
                'lote' => $this->texto($linea, 'lote', 80), 'observaciones' => $this->texto($linea, 'observaciones', 4000),
            ];
            if ($limite === 'cantidad_solicitada') {
                $marca = $linea['requiere_control_calidad'] ?? false;
                if (!in_array($marca, [true,false,0,1], true)) throw new RuntimeException('Marca de Control de Calidad inválida.', 422);
                $resultado[$itemId]['requiere_control_calidad'] = (int)$marca;
            }
        }
        return $resultado;
    }

    private function secuencia(string $tabla, int $id): int
    {
        return (int)($this->fila("SELECT secuencia FROM $tabla WHERE devolucion_id=? ORDER BY secuencia DESC LIMIT 1", [$id])['secuencia'] ?? 0) + 1;
    }

    public function recibir(array $actor, int $id, array $datos): array
    {
        $this->exigir($actor, 'bodega');
        $relacion = $this->texto($datos, 'relacion_entrega', 50);
        if ($relacion !== null && !in_array($relacion, self::RELACIONES_ENTREGA, true)) {
            throw new RuntimeException('Seleccione una relación de entrega válida.', 422);
        }
        $dev = $this->transaccion(function () use ($actor, $id, $datos, $relacion): array {
            $antes = $this->expediente($id, true);
            $this->estadoPermitido($antes, self::FISICOS_HABILITADOS);
            $items = array_column($this->items($id), null, 'id');
            $previos = $this->cantidadesPorItem($id, 'recepcion');
            $lineas = $this->filasFisicas($datos, $items, $previos, 'cantidad_solicitada');
            $totales = [];
            $completa = true;
            foreach ($items as $itemId => $item) {
                $total = $this->unidades($previos[$itemId] ?? 0, true) + $this->unidades($lineas[$itemId]['cantidad'] ?? 0, true);
                $totales[$itemId] = $total;
                if ($total !== $this->unidades($item['cantidad_solicitada'])) $completa = false;
            }
            $recepcion = $this->insertar('devolucion_recepcion', [
                'devolucion_id' => $id, 'secuencia' => $this->secuencia('devolucion_recepcion', $id),
                'recibido_por_usuario_id' => $this->usuario($actor), 'persona_entrega' => $this->texto($datos, 'persona_entrega', 150),
                'relacion_entrega' => $relacion, 'observaciones' => $this->texto($datos, 'observaciones', 4000),
                'estado' => $completa ? 'COMPLETA' : 'PARCIAL',
            ]);
            $i = 0;
            $mediciones = [];
            foreach ($lineas as $linea) {
                $partida = $this->insertar('devolucion_recepcion_item', $linea + ['recepcion_id' => $recepcion, 'secuencia' => ++$i]);
                if ($linea['requiere_control_calidad']) $mediciones[$partida] = $linea;
            }
            foreach ($lineas as $itemId => $linea) {
                $total = $totales[$itemId];
                $this->actualizar('devolucion_item', $itemId, ['cantidad_recibida' => $this->decimal($total),
                    'estado' => $total === $this->unidades($items[$itemId]['cantidad_solicitada']) ? 'RECIBIDO' : 'RECIBIDO_PARCIAL']);
            }
            $this->actualizar('devolucion', $id, ['estado_fisico' => $completa ? 'RECIBIDO' : 'RECEPCION_PARCIAL']);
            $dev = $this->expediente($id);
            $this->historia($id, $actor, 'BODEGA', $completa ? 'RECEPCION_COMPLETA' : 'RECEPCION_PARCIAL', $antes, $dev,
                null, ['recepcion_id' => $recepcion]);
            foreach ($mediciones as $partida => $linea) {
                $this->historia($id, $actor, 'BODEGA', 'MEDICION_REQUERIDA', $dev, $dev,
                    detalle: ['recepcion_item_id'=>$partida, 'cantidad_documental'=>$linea['cantidad']], itemId: (int)$linea['devolucion_item_id']);
            }
            return $dev + ['recepcion_id' => $recepcion];
        });
        if ($dev['estado_fisico'] === 'RECEPCION_PARCIAL') {
            $this->notificar($id, 'RECEPCION_PARCIAL', $this->gestor($dev), 'La recepción física quedó parcial.');
        }
        return $dev;
    }

    private function fuente(array $datos, string $campo): string
    {
        $fuente = $this->texto($datos, $campo, 10) ?? 'MANUAL';
        if (!in_array($fuente, ['SOFTLAND','MANUAL'], true)) throw new RuntimeException('Fuente documental inválida.', 422);
        return $fuente;
    }

    public function mover(array $actor, int $id, array $datos): array
    {
        $this->exigir($actor, 'bodega');
        $destino = $this->catalogo('destinos', $datos['destino_fisico_id'] ?? null);
        $guia = in_array($destino['codigo'], ['BOD102','PNC'], true);
        $pnc = $destino['codigo'] === 'PNC';
        $folio = $this->texto($datos, 'documento_folio', 50, $guia);
        $tipo = $this->texto($datos, 'documento_tipo', 30);
        if ($guia && $tipo !== null && $tipo !== 'GUIA_ENTRADA') throw new RuntimeException('El movimiento requiere una Guía de Entrada.', 422);
        $fuente = $this->fuente($datos, 'fuente_documento');
        $nroInt = isset($datos['documento_nroint']) ? $this->id($datos['documento_nroint'], 'documento_nroint') : null;
        $bodega = $this->texto($datos, 'bodega_destino', 30, $pnc) ?? ($guia ? '102' : null);
        if ($destino['codigo'] === 'BOD102' && $bodega !== '102') throw new RuntimeException('El destino BOD102 corresponde a Bodega 102.', 422);
        $fecha = $this->fecha($datos, 'fecha_documento');
        if ($guia && (!ctype_digit($folio) || ltrim($folio, '0') === '')) throw new RuntimeException('El folio de Guía de Entrada debe ser numérico y positivo.', 422);
        if ($fuente === 'SOFTLAND') {
            if (!$guia || !$folio) throw new RuntimeException('La verificación Softland requiere una Guía de Entrada.', 422);
            $erp = ($this->leerDocumento)('GUIA_ENTRADA', $folio, $bodega, $nroInt);
            $nroInt = (int)$erp['nroint_origen'];
            $fecha = $erp['fecha_documento_origen'];
        }
        $documento = ['destino_fisico_id' => $destino['id'], 'bodega_destino' => $bodega,
            'documento_tipo' => $guia ? 'GUIA_ENTRADA' : $tipo, 'documento_folio' => $folio,
            'documento_nroint' => $nroInt, 'fecha_documento' => $fecha, 'fuente_documento' => $fuente,
            'observaciones' => $this->texto($datos, 'observaciones', 4000)];
        $dev = $this->transaccion(function () use ($actor, $id, $datos, $destino, $documento): array {
            $antes = $this->expediente($id, true);
            $this->estadoPermitido($antes, self::FISICOS_HABILITADOS);
            $items = array_column($this->items($id), null, 'id');
            $saldos = $this->cantidadesCalidad($id);
            foreach ($saldos as $saldo) {
                $itemId = $saldo['id'];
                $items[$itemId]['cantidad_fisica_permitida'] = $saldo['fisica'];
                $items[$itemId]['medicion_pendiente'] = $this->unidades($saldo['controlada'], true) < $this->unidades($saldo['documental'], true);
            }
            $lineas = $this->filasFisicas($datos, $items, array_column($saldos, 'movida', 'id'), 'cantidad_fisica_permitida');
            $movimiento = $this->insertar('devolucion_movimiento', $documento + [
                'devolucion_id' => $id, 'secuencia' => $this->secuencia('devolucion_movimiento', $id),
                'registrado_por_usuario_id' => $this->usuario($actor),
            ]);
            $i = 0;
            foreach ($lineas as $itemId => $linea) {
                $this->insertar('devolucion_movimiento_item', $linea + ['movimiento_id' => $movimiento, 'secuencia' => ++$i]);
                $destinos = $this->filas("SELECT DISTINCT m.destino_fisico_id FROM devolucion_movimiento_item mi
                    JOIN devolucion_movimiento m ON m.id=mi.movimiento_id WHERE mi.devolucion_item_id=? AND m.estado='REGISTRADO'", [$itemId]);
                $this->actualizar('devolucion_item', $itemId, [
                    'destino_fisico_id' => count($destinos) === 1 ? $destinos[0]['destino_fisico_id'] : null,
                ]);
            }
            $dev = $this->recalcularEstadoFisico($antes);
            $evento = match ($destino['codigo']) { 'BOD102' => 'DERIVADO_102', 'PNC' => 'DERIVADO_PNC', default => 'MOVIMIENTO_BODEGA' };
            $detalle = ['movimiento_id' => $movimiento, 'destino' => $destino['codigo'], 'documento_folio' => $documento['documento_folio'],
                'items'=>array_values(array_map(static fn(array $linea): array => array_intersect_key($linea,
                    ['devolucion_item_id'=>true,'cantidad'=>true]), $lineas))];
            $this->historia($id, $actor, 'BODEGA', $evento, $antes, $dev, null, $detalle);
            return $dev + ['movimiento_id' => $movimiento];
        });
        return $dev;
    }

    private function itemsResolucion(array $solicitados, array $items, array $recibidos, array $resueltos): array
    {
        $lineas = [];
        foreach ($solicitados as $solicitado) {
            $id = $this->id($solicitado['devolucion_item_id'] ?? null, 'devolucion_item_id');
            if (!isset($items[$id]) || isset($lineas[$id])) {
                throw new RuntimeException('Ítem ajeno al expediente o repetido.', 422);
            }
            $cantidad = $this->unidades($solicitado['cantidad'] ?? null);
            $limite = min($this->unidades($items[$id]['cantidad_solicitada']), $this->unidades($recibidos[$id] ?? 0, true));
            if ($cantidad > $limite - $this->unidades($resueltos[$id] ?? 0, true)) {
                throw new RuntimeException('La cantidad supera el saldo recibido y aún no resuelto del ítem.', 409);
            }
            $lineas[$id] = ['devolucion_item_id' => $id, 'cantidad' => $this->decimal($cantidad)];
        }
        return array_values($lineas);
    }

    private function coberturaCompleta(array $items, array $resueltos): bool
    {
        foreach ($items as $item) {
            if ($this->unidades($resueltos[$item['id']] ?? 0, true) !== $this->unidades($item['cantidad_solicitada'])) return false;
        }
        return $items !== [];
    }

    private function cantidadesCalidadSql(): array
    {
        $desdeEvaluaciones = "FROM devolucion_calidad_evaluacion e
            JOIN devolucion_recepcion_item ri ON ri.id=e.recepcion_item_id
            JOIN devolucion_recepcion r ON r.id=ri.recepcion_id
            WHERE e.devolucion_item_id=di.id AND ri.devolucion_item_id=di.id AND r.devolucion_id=di.devolucion_id
                AND r.estado IN ('PARCIAL','COMPLETA') AND ri.requiere_control_calidad=1";
        return [
            "COALESCE((SELECT SUM(ri.cantidad) FROM devolucion_recepcion_item ri JOIN devolucion_recepcion r ON r.id=ri.recepcion_id
                WHERE ri.devolucion_item_id=di.id AND r.devolucion_id=di.devolucion_id
                AND r.estado IN ('PARCIAL','COMPLETA') AND ri.requiere_control_calidad=1),0)",
            "COALESCE((SELECT SUM(e.cantidad_documental_controlada) $desdeEvaluaciones),0)",
            "COALESCE((SELECT SUM(e.cantidad_efectiva) $desdeEvaluaciones),0)",
            "COALESCE((SELECT SUM(mi.cantidad) FROM devolucion_movimiento_item mi JOIN devolucion_movimiento m ON m.id=mi.movimiento_id
                WHERE mi.devolucion_item_id=di.id AND m.devolucion_id=di.devolucion_id AND m.estado='REGISTRADO'),0)",
        ];
    }

    private function cantidadesCalidad(int $id): array
    {
        [$documental, $controlada, $efectiva, $movida] = $this->cantidadesCalidadSql();
        return $this->filas("SELECT di.id, di.cantidad_solicitada, $documental AS documental,
            $controlada AS controlada, $efectiva AS efectiva, $movida AS movida,
            (di.cantidad_recibida - $documental + $efectiva) AS fisica
            FROM devolucion_item di WHERE di.devolucion_id=?", [$id]);
    }

    private function partidasCalidad(int $id): array
    {
        return $this->filas("SELECT ri.id, ri.devolucion_item_id, ri.cantidad, ri.lote, r.secuencia AS recepcion,
            COALESCE((SELECT SUM(e.cantidad_documental_controlada) FROM devolucion_calidad_evaluacion e
                WHERE e.recepcion_item_id=ri.id),0) AS controlada,
            COALESCE((SELECT SUM(e.cantidad_efectiva) FROM devolucion_calidad_evaluacion e
                WHERE e.recepcion_item_id=ri.id),0) AS efectiva
            FROM devolucion_recepcion r JOIN devolucion_recepcion_item ri ON ri.recepcion_id=r.id
            WHERE r.devolucion_id=? AND r.estado IN ('PARCIAL','COMPLETA') AND ri.requiere_control_calidad=1
            ORDER BY r.secuencia, ri.secuencia", [$id]);
    }

    private function saldoCalidad(int $documental, int $controlada, int $efectiva): array
    {
        $pendiente = max(0, $documental - $controlada);
        $estado = match (true) {
            $documental === 0 => 'NO_REQUERIDO',
            $pendiente === 0 => 'COMPLETADO',
            $controlada === 0 => 'PENDIENTE',
            default => 'PARCIAL',
        };
        return ['estado'=>$estado, 'cantidad_documental_para_calidad'=>$this->decimal($documental),
            'cantidad_documental_controlada'=>$this->decimal($controlada), 'cantidad_documental_pendiente'=>$this->decimal($pendiente),
            'cantidad_efectiva'=>$this->decimal($efectiva)];
    }

    public function evaluarCalidad(array $actor, int $id, array $datos, ?string $scope = null): array
    {
        $this->exigir($actor, 'laboratorio');
        if ($scope !== null && $scope !== 'laboratorio') throw new RuntimeException('Registre la evaluación desde Laboratorio.', 403);
        $partidaId = $this->id($datos['recepcion_item_id'] ?? null, 'recepcion_item_id');
        $documental = $this->unidades($datos['cantidad_documental_controlada'] ?? null);
        $efectiva = $this->unidades($datos['cantidad_efectiva'] ?? null, true);
        $resultado = $this->texto($datos, 'resultado', 20, true);
        if (!isset(self::RESULTADOS_CALIDAD[$resultado])) throw new RuntimeException('Resultado de Calidad inválido.', 422);
        $fecha = $this->fecha($datos, 'fecha_evaluacion');
        if ($fecha === null) throw new RuntimeException('Indique la fecha de evaluación.', 422);
        $dictamen = $this->texto($datos, 'dictamen', 4000, true);
        return $this->transaccion(function () use ($actor, $id, $partidaId, $documental, $efectiva, $resultado, $fecha, $dictamen): array {
            // Bodega y el cierre toman el mismo bloqueo antes de cambiar los saldos.
            $dev = $this->expediente($id, true);
            $this->estadoPermitido($dev, self::FISICOS_HABILITADOS);
            $partida = array_column($this->partidasCalidad($id), null, 'id')[$partidaId] ?? null;
            if (!$partida) throw new RuntimeException('La partida no pertenece a la devolución o no requiere medición.', 422);
            if ($documental > $this->unidades($partida['cantidad']) - $this->unidades($partida['controlada'], true)) {
                throw new RuntimeException('La cantidad documental supera el saldo pendiente de Control de Calidad de la partida.', 409);
            }
            $itemId = (int)$partida['devolucion_item_id'];
            $datos = ['devolucion_item_id'=>$itemId, 'recepcion_item_id'=>$partidaId,
                'cantidad_documental_controlada'=>$this->decimal($documental), 'cantidad_efectiva'=>$this->decimal($efectiva), 'resultado'=>$resultado,
                'fecha_evaluacion'=>$fecha, 'registrado_por_usuario_id'=>$this->usuario($actor), 'dictamen'=>$dictamen];
            $evaluacionId = $this->insertar('devolucion_calidad_evaluacion', $datos);
            $despues = $this->recalcularEstadoFisico($dev);
            $this->historia($id, $actor, 'LABORATORIO', 'CALIDAD_EVALUADA', $dev, $despues, $dictamen,
                ['evaluacion_id'=>$evaluacionId, 'recepcion_item_id'=>$partidaId, 'cantidad_documental_controlada'=>$datos['cantidad_documental_controlada'],
                    'cantidad_efectiva'=>$datos['cantidad_efectiva'], 'resultado'=>$resultado, 'fecha_evaluacion'=>$fecha], $itemId);
            if (!$this->tieneCalidadPendiente($id)) {
                $this->historia($id, $actor, 'LABORATORIO', 'CALIDAD_COMPLETADA', $despues, $despues, detalle: ['evaluacion_id'=>$evaluacionId]);
            }
            return ['id'=>$evaluacionId] + $datos;
        });
    }

    private function fisicoCompleto(int $id): bool
    {
        $saldos = $this->cantidadesCalidad($id);
        $recibido = $this->cantidadesPorItem($id, 'recepcion');
        foreach ($saldos as $saldo) {
            if ($this->unidades($recibido[$saldo['id']] ?? 0, true) !== $this->unidades($saldo['cantidad_solicitada'])
                || $this->unidades($saldo['controlada'], true) < $this->unidades($saldo['documental'], true)
                || $this->unidades($saldo['movida'], true) !== $this->unidades($saldo['fisica'], true)) return false;
        }
        return $saldos !== [];
    }

    private function recalcularEstadoFisico(array $dev): array
    {
        $id = (int)$dev['id'];
        if ($dev['estado_fisico'] === 'RECIBIDO' && $this->fisicoCompleto($id)) {
            $this->actualizar('devolucion', $id, ['estado_fisico'=>'DERIVADO', 'responsable_usuario_id'=>$this->gestor($dev)]);
            return $this->expediente($id);
        }
        return $dev;
    }

    private function desdeCalidadPendiente(string $devolucion): string
    {
        // El identificador SQL proviene de los llamadores internos (d.id o un parámetro).
        [$documental, $controlada] = $this->cantidadesCalidadSql();
        return "FROM devolucion_item di WHERE di.devolucion_id=$devolucion AND $documental>$controlada";
    }

    private function tieneCalidadPendiente(int $id): bool
    {
        return (bool)$this->fila('SELECT 1 ' . $this->desdeCalidadPendiente('?') . ' LIMIT 1', [$id]);
    }

    public function resolver(array $actor, int $id, array $datos): array
    {
        $this->exigir($actor, 'facturacion', 'administracion');
        $tipo = $this->catalogo('resoluciones', $datos['resolucion_tipo_id'] ?? null);
        $codigo = $tipo['codigo'];
        $anularGuia = $codigo === 'ANULAR_GUIA';
        $alcance = $anularGuia ? 'DOCUMENTO_COMPLETO' : 'ITEMS';
        if (array_key_exists('alcance', $datos) && $datos['alcance'] !== $alcance) {
            throw new RuntimeException('El alcance no corresponde al tipo de resolución.', 422);
        }
        if ($anularGuia && ($datos['items'] ?? []) !== []) {
            throw new RuntimeException('La anulación corresponde a la guía completa.', 422);
        }
        $sinDocumento = $anularGuia || $codigo === 'SIN_MODIFICACION';
        $folio = $sinDocumento ? null : $this->texto($datos, 'resolucion_documento_folio', 50, (bool)$tipo['requiere_documento']);
        $nroInt = !$sinDocumento && isset($datos['resolucion_documento_nroint'])
            ? $this->id($datos['resolucion_documento_nroint'], 'resolucion_documento_nroint') : null;
        $tipoDoc = match ($codigo) {
            'NOTA_CREDITO' => 'NOTA_CREDITO', 'REENVIO' => 'GUIA', 'ANULAR_GUIA', 'SIN_MODIFICACION' => null,
            default => $this->texto($datos, 'resolucion_documento_tipo', 30),
        };
        $final = $anularGuia ? $this->texto($datos, 'estado_guia_final', 40, true) : null;
        $comentario = $this->texto($datos, 'resolucion_observacion', 4000, $codigo === 'OTRA');
        $fuente = $this->fuente($datos, 'resolucion_fuente');
        $erp = null;
        if ($fuente === 'SOFTLAND') {
            if (!in_array($codigo, ['NOTA_CREDITO','REENVIO'], true) || !$folio || !ctype_digit($folio)) {
                throw new RuntimeException('La verificación requiere el folio de Nota de Crédito o guía de reenvío.', 422);
            }
            $erp = ($this->leerDocumento)($tipoDoc, $folio, $this->texto($datos, 'bodega_documento', 30), $nroInt);
            $nroInt = (int)$erp['nroint_origen'];
        }
        $evento = match ($codigo) {
            'NOTA_CREDITO' => 'NOTA_CREDITO_REGISTRADA', 'ANULAR_GUIA' => 'GUIA_ANULADA',
            'REENVIO' => 'REENVIO_REGISTRADO', 'SIN_MODIFICACION' => 'SIN_MODIFICACION_REGISTRADA',
            default => 'RESOLUCION_REGISTRADA',
        };
        $cabecera = ['devolucion_id' => $id, 'resolucion_tipo_id' => $tipo['id'], 'alcance' => $alcance,
            'documento_tipo' => $tipoDoc, 'documento_folio' => $folio, 'documento_nroint' => $nroInt,
            'fuente_documento' => $fuente, 'estado_guia_final' => $final, 'observacion' => $comentario,
            'registrado_por_usuario_id' => $this->usuario($actor)];
        $dev = $this->transaccion(function () use ($actor, $id, $tipo, $codigo, $datos, $anularGuia, $cabecera, $comentario, $erp, $evento): array {
            $antes = $this->expediente($id, true);
            $aplica = $antes['tipo_documento_origen'] === 'FACTURA' ? 'aplica_factura' : 'aplica_guia';
            if (!$tipo[$aplica]) throw new RuntimeException('Resolución incompatible con el documento de origen.', 422);
            $this->estadoPermitido($antes, ['AUTORIZADA']);
            if (!empty($erp['codaux_cliente']) && !empty($antes['codaux_cliente']) && $erp['codaux_cliente'] !== $antes['codaux_cliente']) {
                throw new RuntimeException('El documento de Softland corresponde a otro cliente.', 422);
            }
            $items = array_column($this->items($id, true), null, 'id');
            $lineas = [];
            if ($anularGuia) {
                if (!$this->cubreGuiaCompleta($this->lineasGuiaCapturadas($id), $items)) {
                    throw new RuntimeException('La Guía solo puede anularse cuando la devolución cubre el documento completo.', 409);
                }
                if ($this->fila("SELECT id FROM devolucion_resolucion WHERE devolucion_id=? AND estado='ACTIVA' LIMIT 1", [$id])) {
                    throw new RuntimeException('La guía ya tiene cantidades cubiertas por otra resolución activa.', 409);
                }
            } else {
                $lineas = $this->itemsResolucion($this->itemsEntrada($datos), $items,
                    $this->cantidadesPorItem($id, 'recepcion'), $this->cantidadesPorItem($id, 'resolucion'));
            }
            $resolucionId = $this->insertar('devolucion_resolucion', $cabecera + ['secuencia' => $this->secuencia('devolucion_resolucion', $id)]);
            foreach ($lineas as $i => $linea) {
                $this->insertar('devolucion_resolucion_item', $linea + ['resolucion_id' => $resolucionId, 'secuencia' => $i + 1]);
            }
            if ($anularGuia || $this->coberturaCompleta($items, $this->cantidadesPorItem($id, 'resolucion'))) {
                $this->actualizar('devolucion', $id, ['estado_comercial' => 'RESUELTA']);
            }
            $dev = $this->expediente($id);
            $resolucion = $this->fila('SELECT * FROM devolucion_resolucion WHERE id=?', [$resolucionId])
                + ['tipo_codigo' => $codigo, 'items' => $lineas];
            $this->historia($id, $actor, 'FACTURACION', $evento, $antes, $dev, $comentario, ['resolucion' => $resolucion]);
            return $dev + ['resolucion' => $resolucion];
        });
        $this->notificar($id, $evento, $this->gestor($dev), 'Resolución comercial registrada.');
        return $dev;
    }

    public function cerrar(array $actor, int $id): array
    {
        $this->exigir($actor, 'facturacion', 'administracion');
        $dev = $this->transaccion(function () use ($actor, $id): array {
            $antes = $this->expediente($id, true);
            $this->validarCierre($antes);
            $this->db->execute("UPDATE devolucion_item SET estado='CERRADO' WHERE devolucion_id=?", [$id]);
            $this->actualizar('devolucion', $id, ['estado_comercial' => 'CERRADA', 'estado_fisico' => 'CERRADO',
                'responsable_usuario_id' => null, 'cerrado_por_usuario_id' => $this->usuario($actor), 'cerrado_en' => date('Y-m-d H:i:s')]);
            $dev = $this->expediente($id);
            $this->historia($id, $actor, 'FACTURACION', 'DEV_CERRADO', $antes, $dev);
            return $dev;
        });
        $this->notificar($id, 'DEV_CERRADO', $this->gestor($dev), 'Expediente cerrado.');
        if ($dev['codigo_vendedor']) {
            $this->notificarArea($id, 'DEV_CERRADO_VENTAS', 'ventas', 'Expediente cerrado.', $dev['codigo_vendedor']);
        }
        return $dev;
    }

    private function validarCierre(array $antes): void
    {
        $id = (int)$antes['id'];
        $this->estadoPermitido($antes, ['RESUELTA']);
        if ($this->tieneCalidadPendiente($id)) {
            throw new RuntimeException('El cierre está en espera de las partidas pendientes de Control de Calidad.', 409);
        }
        if ($antes['estado_fisico'] !== 'DERIVADO' || !$this->fisicoCompleto($id)) throw new RuntimeException('Faltan recepciones o movimientos físicos.', 409);
        if ($this->fila("SELECT id FROM devolucion_respaldo WHERE devolucion_id=? AND estado='PENDIENTE' LIMIT 1", [$id])) {
            throw new RuntimeException('El cierre está en espera de un respaldo de Ventas.', 409);
        }
        $items = $this->items($id);
        $resoluciones = $this->filas("SELECT r.alcance, r.estado_guia_final, r.documento_folio, t.codigo, t.requiere_documento
            FROM devolucion_resolucion r JOIN devolucion_resolucion_tipo t ON t.id=r.resolucion_tipo_id
            WHERE r.devolucion_id=? AND r.estado='ACTIVA'", [$id]);
        $guiaCompleta = count($resoluciones) === 1 && $resoluciones[0]['alcance'] === 'DOCUMENTO_COMPLETO'
            && $resoluciones[0]['codigo'] === 'ANULAR_GUIA' && $resoluciones[0]['estado_guia_final']
            && $antes['tipo_documento_origen'] === 'GUIA';
        foreach ($resoluciones as $resolucion) {
            if ($resolucion['requiere_documento'] && !$resolucion['documento_folio']) {
                throw new RuntimeException('Falta el documento de una resolución comercial.', 409);
            }
        }
        if (!$guiaCompleta && !$this->coberturaCompleta($items, $this->cantidadesPorItem($id, 'resolucion'))) {
            throw new RuntimeException('Hay cantidades sin resolución comercial vigente.', 409);
        }
        if (!$items || $this->fila("SELECT m.id FROM devolucion_movimiento m JOIN devolucion_destino_fisico c ON c.id=m.destino_fisico_id
            WHERE m.devolucion_id=? AND m.estado='REGISTRADO' AND c.codigo IN ('BOD102','PNC')
            AND (COALESCE(m.documento_tipo,'')<>'GUIA_ENTRADA' OR COALESCE(m.documento_folio,'')='') LIMIT 1", [$id])) {
            throw new RuntimeException('Faltan Guías de Entrada o líneas en el expediente.', 409);
        }
        $eventosResolucion = ['RESOLUCION_REGISTRADA','NOTA_CREDITO_REGISTRADA','GUIA_ANULADA','REENVIO_REGISTRADO','SIN_MODIFICACION_REGISTRADA'];
        $eventos = array_column($this->filas('SELECT DISTINCT accion FROM devolucion_historial WHERE devolucion_id=?', [$id]), 'accion');
        if (array_diff(['DEV_CREADO', 'AUTORIZADO'], $eventos) || !array_intersect($eventosResolucion, $eventos)) {
            throw new RuntimeException('Falta historial de creación, autorización o resolución.', 409);
        }
    }

    public function validarScope(array $actor, mixed $scope): ?string
    {
        $this->usuario($actor);
        if ($scope !== null && !in_array($scope, ['facturacion','ventas','bodega','laboratorio'], true)) {
            throw new RuntimeException('Área de Devoluciones inválida.', 422);
        }
        return $scope;
    }

    private function visibilidad(array $actor, ?string $scope): array
    {
        $this->validarScope($actor, $scope);
        $jefatura = VentasPropiasAccess::esJefatura($actor);
        $vistaGlobal = $this->gestiona($actor) || $this->area($actor, 'admin') || $this->area($actor, 'gerencia');
        // La bandeja solicitada no concede a Jefatura los permisos de otra área.
        if ($jefatura && $scope !== null && !($scope === 'facturacion' ? $vistaGlobal : $this->area($actor, $scope))) {
            return ['0=1', []];
        }
        if ($scope === 'facturacion' || ($scope === null && $vistaGlobal)) {
            return ['1=1', []];
        }
        $visibles = [];
        $params = [];
        if ($scope === 'ventas' || ($scope === null && $this->area($actor, 'ventas'))) {
            if ($jefatura) {
                $params = array_values(array_unique(array_map('trim', array_column(VentasPropiasAccess::relacionesPropias($actor),'cod_vendedor'))));
                if ($params !== []) $visibles[] = 'd.codigo_vendedor IN (' . implode(',',array_fill(0,count($params),'?')) . ')';
            } else {
                $visibles[] = '(EXISTS (SELECT 1 FROM usuario_vendedor v WHERE v.usuario_id=? AND TRIM(v.cod_vendedor)=d.codigo_vendedor)
                    OR EXISTS (SELECT 1 FROM devolucion_respaldo r WHERE r.devolucion_id=d.id
                        AND (r.vendedor_usuario_id=? OR r.respondido_por_usuario_id=?)))';
                $usuario = $this->usuario($actor);
                $params = [$usuario, $usuario, $usuario];
            }
        }
        if ($scope === 'bodega' || ($scope === null && $this->area($actor, 'bodega'))) {
            $visibles[] = "(d.estado_comercial IN ('AUTORIZADA','RESUELTA') OR (d.estado_comercial='CERRADA'
                AND EXISTS (SELECT 1 FROM devolucion_recepcion r WHERE r.devolucion_id=d.id AND r.estado IN ('PARCIAL','COMPLETA'))))";
        }
        if ($scope === 'laboratorio' || ($scope === null && $this->area($actor, 'laboratorio'))) {
            [$documental] = $this->cantidadesCalidadSql();
            $visibles[] = "(EXISTS (SELECT 1 FROM devolucion_item di WHERE di.devolucion_id=d.id AND $documental>0)
                OR " . $this->calidadHistoricaSql() . ')';
        }
        return [$visibles ? '(' . implode(' OR ', $visibles) . ')' : '0=1', $params];
    }

    private function calidadHistoricaSql(): string
    {
        return "(EXISTS (SELECT 1 FROM devolucion_historial h WHERE h.devolucion_id=d.id AND h.accion='CALIDAD_REQUERIDA')
            OR EXISTS (SELECT 1 FROM devolucion_item i JOIN devolucion_calidad_evaluacion e ON e.devolucion_item_id=i.id
                WHERE i.devolucion_id=d.id AND e.recepcion_item_id IS NULL))";
    }

    private function gestionesSql(): array
    {
        $recepcion = "d.estado_comercial IN ('AUTORIZADA','RESUELTA') AND d.estado_fisico IN ('NO_RECIBIDO','RECEPCION_PARCIAL')";
        [$documental, , $efectiva, $movida] = $this->cantidadesCalidadSql();
        $movimiento = "d.estado_comercial IN ('AUTORIZADA','RESUELTA') AND EXISTS (
            SELECT 1 FROM devolucion_item di WHERE di.devolucion_id=d.id AND di.cantidad_recibida-$documental+$efectiva>$movida)";
        $captura = self::CAPTURA_GUIA_SQL;
        $anularGuia = "(d.tipo_documento_origen='GUIA' AND d.estado_comercial='AUTORIZADA'
            AND COALESCE((SELECT JSON_UNQUOTE(JSON_EXTRACT(h.detalle_json,'$.cubre_documento_completo'))
                FROM devolucion_historial h WHERE h.devolucion_id=d.id AND $captura ORDER BY h.id DESC LIMIT 1),'false')='true'
            AND NOT EXISTS (SELECT 1 FROM devolucion_resolucion r WHERE r.devolucion_id=d.id AND r.estado='ACTIVA'))";
        $resolucion = "d.estado_comercial='AUTORIZADA' AND ($anularGuia OR EXISTS (
            SELECT 1 FROM devolucion_item i WHERE i.devolucion_id=d.id AND i.cantidad_recibida>COALESCE((
                SELECT SUM(ri.cantidad) FROM devolucion_resolucion_item ri
                JOIN devolucion_resolucion r ON r.id=ri.resolucion_id
                WHERE ri.devolucion_item_id=i.id AND r.estado='ACTIVA'),0)))";
        $pendiente = 'EXISTS (SELECT 1 ' . $this->desdeCalidadPendiente('d.id') . ')';
        $calidad = "(d.estado_comercial IN ('AUTORIZADA','RESUELTA') AND $pendiente)";
        $cierre = "(d.estado_comercial='RESUELTA' AND d.estado_fisico='DERIVADO' AND NOT ($pendiente)
            AND NOT EXISTS (SELECT 1 FROM devolucion_respaldo r WHERE r.devolucion_id=d.id AND r.estado='PENDIENTE'))";
        return [
            'facturacion' => "(d.estado_comercial IN ('BORRADOR','EN_REVISION') OR ($resolucion)
                OR $cierre)",
            'respaldo' => "(d.estado_comercial='PENDIENTE_RESPALDO' AND EXISTS (
                SELECT 1 FROM devolucion_respaldo r WHERE r.devolucion_id=d.id AND r.estado='PENDIENTE'))",
            'recepcion' => "($recepcion)", 'movimiento' => "($movimiento)", 'resolucion' => "($resolucion)",
            'bodega' => "(($recepcion) OR ($movimiento))",
            'calidad' => $calidad, 'cierre' => $cierre, 'anular_guia' => $anularGuia,
        ];
    }

    private function camposGestiones(array $gestiones): string
    {
        return implode(', ', array_map(static fn(string $clave): string => $gestiones[$clave] . " AS g_$clave", array_keys($gestiones)));
    }

    private function areasPendientes(array $fila): array
    {
        $areas = [];
        foreach (['facturacion'=>'FACTURACION','respaldo'=>'VENTAS','bodega'=>'BODEGA','calidad'=>'LABORATORIO'] as $clave => $area) {
            if ($fila["g_$clave"]) $areas[] = $area;
        }
        foreach (array_keys($fila) as $clave) {
            if (str_starts_with($clave, 'g_')) unset($fila[$clave]);
        }
        return $fila + ['areas_pendientes' => $areas];
    }

    private function etapasActuales(array $dev, ?string $impedimentoCierre = null): array
    {
        return array_keys(array_filter([
            'RESPALDO_VENTAS'=>$dev['g_respaldo'],
            'AUTORIZACION'=>in_array($dev['estado_comercial'], ['BORRADOR','EN_REVISION'], true),
            'RECEPCION'=>$dev['g_recepcion'],
            'MOVIMIENTO_FISICO'=>$dev['g_movimiento'],
            'RESOLUCION_COMERCIAL'=>$dev['g_resolucion'],
            'CONTROL_CALIDAD'=>$dev['g_calidad'],
            'CIERRE'=>$dev['g_cierre'] && $impedimentoCierre === null,
        ]));
    }

    private function accionProceso(?string $codigo, string $comercial, ?string $cantidadPendiente = null, bool $siguiente = false): ?array
    {
        if ($codigo === null) return null;
        $descripcion = match ($codigo) {
            'RESPALDO_VENTAS' => 'Ventas debe responder la solicitud de respaldo.',
            'AUTORIZACION' => !$siguiente && $comercial === 'BORRADOR'
                ? 'Facturación debe enviar el borrador a revisión.' : 'Facturación debe revisar y autorizar el expediente.',
            'RECEPCION' => 'Bodega debe registrar las cantidades que faltan por recibir.',
            'MOVIMIENTO_FISICO' => 'Bodega puede registrar el destino de las cantidades físicas disponibles.',
            'RESOLUCION_COMERCIAL' => 'Facturación puede registrar la resolución comercial.',
            'CONTROL_CALIDAD' => $cantidadPendiente === null ? 'Laboratorio debe medir las partidas pendientes.'
                : 'Laboratorio debe medir las partidas pendientes (' . str_replace('.', ',', rtrim(rtrim($cantidadPendiente, '0'), '.')) . ' documentales).',
            'CIERRE' => $siguiente ? 'Facturación realizará el cierre final cuando las gestiones pendientes estén completas.'
                : 'Facturación debe cerrar la devolución.',
        };
        return ['codigo'=>$codigo, 'area'=>self::AREAS_PROCESO[$codigo], 'descripcion'=>$descripcion];
    }

    private function proceso(array $dev, array $respaldos, array $resoluciones, array $calidad, ?string $impedimentoCierre): array
    {
        $comercial = $dev['estado_comercial'];
        $fisico = $dev['estado_fisico'];
        $cerrada = $comercial === 'CERRADA';
        $terminal = in_array($comercial, ['RECHAZADA','ANULADA'], true);
        $autorizada = in_array($comercial, ['AUTORIZADA','RESUELTA','CERRADA'], true);
        $resuelta = in_array($comercial, ['RESUELTA','CERRADA'], true);
        $derivada = in_array($fisico, ['DERIVADO','CERRADO'], true);
        $recibida = $derivada || $fisico === 'RECIBIDO';
        $vigentes = array_filter($resoluciones, static fn(array $r): bool => $r['estado'] === 'ACTIVA');
        $estados = [
            'RESPALDO_VENTAS' => $dev['g_respaldo'] ? 'PENDIENTE'
                : (array_filter($respaldos, static fn(array $r): bool => $r['respondido_en'] !== null) ? 'COMPLETADA' : 'NO_REQUERIDA'),
            'AUTORIZACION' => $terminal ? $comercial : ($autorizada ? 'COMPLETADA' : ($dev['g_respaldo'] ? 'EN_ESPERA' : 'PENDIENTE')),
            'RECEPCION' => match (true) {
                $terminal => 'NO_REQUERIDA', $recibida => 'COMPLETADA', $fisico === 'RECEPCION_PARCIAL' => 'PARCIAL',
                (bool)$dev['g_recepcion'] => 'PENDIENTE', default => 'EN_ESPERA',
            },
            'MOVIMIENTO_FISICO' => match (true) {
                $terminal => 'NO_REQUERIDA', $derivada => 'COMPLETADA',
                (bool)$dev['g_movimiento'] => 'PENDIENTE', default => 'EN_ESPERA',
            },
            'RESOLUCION_COMERCIAL' => match (true) {
                $terminal => 'NO_REQUERIDA', $resuelta => 'COMPLETADA', (bool)$vigentes => 'PARCIAL',
                (bool)$dev['g_resolucion'] => 'PENDIENTE', default => 'EN_ESPERA',
            },
            'CONTROL_CALIDAD' => match ($calidad['estado']) {
                'NO_REQUERIDO' => 'NO_REQUERIDA', 'COMPLETADO' => 'COMPLETADA',
                default => $calidad['estado'],
            },
            'CIERRE' => match (true) {
                $terminal => 'NO_REQUERIDA', $cerrada => 'COMPLETADA',
                $dev['g_cierre'] && $impedimentoCierre === null => 'PENDIENTE', default => 'EN_ESPERA',
            },
        ];
        $actuales = $this->etapasActuales($dev, $impedimentoCierre);
        $siguiente = null;
        foreach ($actuales ? ['AUTORIZACION','RECEPCION','MOVIMIENTO_FISICO','RESOLUCION_COMERCIAL','CIERRE'] : [] as $codigo) {
            if (!in_array($codigo, $actuales, true) && in_array($estados[$codigo], ['PARCIAL','EN_ESPERA'], true)) {
                $siguiente = $codigo;
                break;
            }
        }
        $etapas = [];
        foreach ($estados as $codigo => $estado) {
            $etapas[] = ['codigo'=>$codigo, 'estado'=>$estado, 'area'=>self::AREAS_PROCESO[$codigo]];
        }
        return ['etapas'=>$etapas, 'impedimento_cierre'=>$impedimentoCierre,
            'acciones_actuales'=>array_map(fn(string $codigo): array => $this->accionProceso($codigo, $comercial, $calidad['cantidad_documental_pendiente']), $actuales),
            'siguiente_accion'=>$this->accionProceso($siguiente, $comercial, siguiente: true)];
    }

    public function listar(array $actor, array $query): array
    {
        $limite = min(100, $this->id($query['limite'] ?? 30, 'limite'));
        $scope = $this->validarScope($actor, $query['scope'] ?? null);
        $gestiones = $this->gestionesSql();
        [$where, $parametros] = $this->filtrosListado($actor, $query, $scope, $gestiones);
        $orden = $scope === 'bodega' ? 'g_bodega DESC, d.id DESC' : 'd.id DESC';
        $campos = $this->camposGestiones($gestiones);
        $filas = $this->filas("SELECT d.*, u.nombre AS responsable_nombre, $campos FROM devolucion d
            LEFT JOIN usuario u ON u.id=d.responsable_usuario_id $where ORDER BY $orden LIMIT $limite", $parametros);
        return array_map(fn(array $fila): array => $this->areasPendientes($fila) + [
            'acciones_actuales'=>array_map(fn(string $codigo): array => $this->accionProceso($codigo, $fila['estado_comercial']),
                $this->etapasActuales($fila)),
        ], $filas);
    }

    public function resumen(array $actor, array $query): array
    {
        unset($query['antes_de'], $query['prioridad_anterior']);
        $scope = $this->validarScope($actor, $query['scope'] ?? null);
        $gestiones = $this->gestionesSql();
        [$where, $parametros] = $this->filtrosListado($actor, $query, $scope, $gestiones);
        $respondidos = $scope === 'ventas' ? 'EXISTS (SELECT 1 FROM devolucion_respaldo r WHERE r.devolucion_id=d.id AND r.respondido_por_usuario_id=?)' : '0';
        if ($scope === 'ventas') array_unshift($parametros, $this->usuario($actor));
        $productosPnc = self::DESDE_PNC . ' AND m.devolucion_id=d.id';
        $productosPendientes = $this->desdeCalidadPendiente('d.id');
        $fila = $this->fila("SELECT COUNT(*) AS total,
            SUM({$gestiones['facturacion']}) AS facturacion, SUM({$gestiones['respaldo']}) AS respaldo,
            SUM({$gestiones['recepcion']}) AS recepcion, SUM({$gestiones['movimiento']}) AS movimiento,
            SUM({$gestiones['resolucion']}) AS resolucion, SUM({$gestiones['calidad']}) AS calidad,
            SUM(d.estado_fisico='RECEPCION_PARCIAL') AS recepcion_parcial, SUM($respondidos) AS respondidos,
            SUM(CASE WHEN d.estado_comercial IN ('AUTORIZADA','RESUELTA') THEN (SELECT COUNT(*) $productosPendientes) ELSE 0 END)
                AS productos_calidad_pendientes,
            SUM((SELECT COUNT(DISTINCT mi.devolucion_item_id) $productosPnc)) AS productos_pnc FROM devolucion d $where", $parametros);
        return array_map('intval', $fila);
    }

    private function filtrosListado(array $actor, array $query, ?string $scope, array $gestiones): array
    {
        [$visibilidad, $parametros] = $this->visibilidad($actor, $scope);
        $condiciones = [$visibilidad];
        if ($scope === 'laboratorio' && isset($query['estado_calidad'])) {
            if (!in_array($query['estado_calidad'], ['PENDIENTES','TODOS'], true)) {
                throw new RuntimeException('Filtro de Calidad inválido.', 422);
            }
            if ($query['estado_calidad'] === 'PENDIENTES') $condiciones[] = $gestiones['calidad'];
        }
        if (isset($query['antes_de'])) {
            $id = $this->id($query['antes_de'], 'antes_de');
            if ($scope === 'bodega' && isset($query['prioridad_anterior'])) {
                $prioridad = $query['prioridad_anterior'];
                if (!in_array($prioridad, [0, 1, '0', '1'], true)) throw new RuntimeException('Prioridad de página inválida.', 422);
                $bodega = $gestiones['bodega'];
                $condiciones[] = "($bodega<? OR ($bodega=? AND d.id<?))";
                array_push($parametros, (int)$prioridad, (int)$prioridad, $id);
            } else {
                $condiciones[] = 'd.id<?';
                $parametros[] = $id;
            }
        }
        foreach (['numero' => 15, 'folio_origen' => 50, 'estado_comercial' => 30, 'estado_fisico' => 30, 'tipo_documento_origen' => 10] as $campo => $max) {
            $valor = $this->texto($query, $campo, $max);
            if ($valor !== null) {
                $condiciones[] = "d.$campo=?";
                $parametros[] = $valor;
            }
        }
        foreach (['cliente_nombre','vendedor_nombre'] as $campo) {
            $valor = $this->texto($query, $campo, 255);
            if ($valor !== null) {
                $condiciones[] = "LOCATE(?, d.$campo)>0";
                $parametros[] = $valor;
            }
        }
        $desde = $this->fecha($query, 'desde');
        $hasta = $this->fecha($query, 'hasta');
        if ($desde && $hasta && $desde > $hasta) throw new RuntimeException('Desde debe ser anterior o igual a Hasta.', 422);
        foreach (['>=' => $desde, '<=' => $hasta] as $operador => $fecha) {
            if ($fecha === null) continue;
            $condiciones[] = "d.fecha $operador ?";
            $parametros[] = $fecha;
        }
        return [$condiciones ? 'WHERE ' . implode(' AND ', $condiciones) : '', $parametros];
    }

    public function consultar(array $actor, int $id, string $tipo = 'detalle', ?string $scope = null): array
    {
        $this->usuario($actor);
        $dev = $this->expediente($id);
        $this->ver($actor, $dev, $scope);
        return match ($tipo) {
            'detalle' => $this->detalle($actor, $dev, $scope),
            'historial' => $this->historialVisible($actor, $id, $scope),
            'recepciones' => $this->detalleConItems($id, 'recepcion'),
            'movimientos' => $this->detalleConItems($id, 'movimiento'),
            'resoluciones' => $this->detalleConItems($id, 'resolucion'),
            'adjuntos' => $this->filas('SELECT a.id, a.contexto, a.nombre_original, a.mime_type, a.tamano_bytes, a.sha256,
                a.usuario_id, u.nombre AS usuario_nombre, a.creado_en, a.devolucion_item_id, a.respaldo_id, a.recepcion_id
                FROM devolucion_adjunto a LEFT JOIN usuario u ON u.id=a.usuario_id WHERE a.devolucion_id=? ORDER BY a.id', [$id]),
        };
    }

    private function veDictamenes(array $actor, ?string $scope): bool
    {
        if ($scope === 'ventas') return false;
        foreach (['facturacion','administracion','admin','gerencia','bodega','laboratorio'] as $area) {
            if ($this->area($actor, $area)) return true;
        }
        return false;
    }

    private function historialVisible(array $actor, int $id, ?string $scope): array
    {
        $filas = $this->filas('SELECT * FROM devolucion_historial WHERE devolucion_id=? ORDER BY id', [$id]);
        if ($this->veDictamenes($actor, $scope)) return $filas;
        foreach ($filas as &$fila) {
            if ($fila['accion'] === 'CALIDAD_EVALUADA') {
                $fila['comentario'] = $fila['detalle_json'] = null;
            }
        }
        unset($fila);
        return $filas;
    }

    private function detalle(array $actor, array $dev, ?string $scope): array
    {
        $id = (int)$dev['id'];
        $camposGestiones = $this->camposGestiones($this->gestionesSql());
        $historico = $this->calidadHistoricaSql();
        $nombres = $this->fila("SELECT c.nombre AS creado_por_nombre, e.nombre AS ejecutivo_nombre,
            $camposGestiones, $historico AS g_historico_calidad,
            u.nombre AS responsable_nombre, a.nombre AS autorizado_por_nombre, r.nombre AS rechazado_por_nombre, f.nombre AS cerrado_por_nombre
            FROM devolucion d LEFT JOIN usuario c ON c.id=d.creado_por_usuario_id LEFT JOIN usuario e ON e.id=d.ejecutivo_usuario_id
            LEFT JOIN usuario u ON u.id=d.responsable_usuario_id LEFT JOIN usuario a ON a.id=d.autorizado_por_usuario_id
            LEFT JOIN usuario r ON r.id=d.rechazado_por_usuario_id LEFT JOIN usuario f ON f.id=d.cerrado_por_usuario_id WHERE d.id=?", [$id]);
        $cantidadesCalidad = array_column($this->cantidadesCalidad($id), null, 'id');
        $pnc = self::DESDE_PNC;
        $porPnc = array_column($this->filas("SELECT mi.devolucion_item_id, SUM(mi.cantidad) AS cantidad
            $pnc AND m.devolucion_id=? GROUP BY mi.devolucion_item_id", [$id]), 'cantidad', 'devolucion_item_id');
        $resueltos = $this->cantidadesPorItem($id, 'resolucion');
        $resoluciones = $this->detalleConItems($id, 'resolucion');
        $documentoCompleto = in_array('DOCUMENTO_COMPLETO', array_column(array_filter($resoluciones,
            static fn(array $r): bool => $r['estado'] === 'ACTIVA'), 'alcance'), true);
        $items = $this->items($id);
        $documentalTotal = $controladaTotal = $efectivaTotal = 0;
        foreach ($items as &$item) {
            $itemId = $item['id'];
            $recibido = $this->unidades($item['cantidad_recibida'], true);
            $solicitado = $this->unidades($item['cantidad_solicitada']);
            $saldos = $cantidadesCalidad[$itemId] ?? [];
            $movido = $this->unidades($saldos['movida'] ?? 0, true);
            $resuelto = $documentoCompleto ? $solicitado : $this->unidades($resueltos[$itemId] ?? 0, true);
            $documental = $this->unidades($saldos['documental'] ?? 0, true);
            $controlada = $this->unidades($saldos['controlada'] ?? 0, true);
            $efectiva = $this->unidades($saldos['efectiva'] ?? 0, true);
            $documentalTotal += $documental;
            $controladaTotal += $controlada;
            $efectivaTotal += $efectiva;
            $item['calidad'] = $this->saldoCalidad($documental, $controlada, $efectiva);
            $item += ['cantidad_pnc' => $porPnc[$itemId] ?? '0.0000', 'cantidad_movida' => $this->decimal($movido), 'cantidad_resuelta' => $this->decimal($resuelto),
                'pendiente_recepcion' => $this->decimal(max(0, $solicitado - $recibido)),
                'disponible_movimiento' => $this->decimal(max(0, $this->unidades($saldos['fisica'] ?? 0, true) - $movido)),
                'disponible_resolucion' => $this->decimal(max(0, $recibido - $resuelto))];
        }
        unset($item);
        $respaldos = $this->filas('SELECT r.*, u.nombre AS solicitante_nombre, v.nombre AS respondedor_nombre
            FROM devolucion_respaldo r LEFT JOIN usuario u ON u.id=r.solicitado_por_usuario_id
            LEFT JOIN usuario v ON v.id=r.respondido_por_usuario_id WHERE r.devolucion_id=? ORDER BY r.id', [$id]);
        $esFacturacion = $scope === null || $scope === 'facturacion';
        $esBodega = ($esFacturacion || $scope === 'bodega') && $this->area($actor, 'bodega');
        $gestiona = $esFacturacion && $this->gestiona($actor);
        $estado = $dev['estado_comercial'];
        $calidad = $this->saldoCalidad($documentalTotal, $controladaTotal, $efectivaTotal);
        $pendiente = $documentalTotal > $controladaTotal;
        $nombres['g_calidad'] = $pendiente && in_array($estado, self::FISICOS_HABILITADOS, true);
        $calidad['historico'] = (bool)$nombres['g_historico_calidad'];
        $calidad['puede_ver_dictamenes'] = $this->veDictamenes($actor, $scope);
        $calidad['evaluaciones'] = $calidad['puede_ver_dictamenes'] ? $this->filas('SELECT e.*, u.nombre AS usuario_nombre
            FROM devolucion_item i JOIN devolucion_calidad_evaluacion e ON e.devolucion_item_id=i.id
            JOIN usuario u ON u.id=e.registrado_por_usuario_id WHERE i.devolucion_id=? ORDER BY e.id', [$id]) : [];
        $esLaboratorio = ($scope === null || $scope === 'laboratorio') && $this->area($actor, 'laboratorio');
        $calidad['partidas'] = $esLaboratorio ? array_map(fn(array $p): array => [
            'id'=>$p['id'], 'devolucion_item_id'=>$p['devolucion_item_id'], 'recepcion'=>$p['recepcion'], 'lote'=>$p['lote'],
        ] + $this->saldoCalidad($this->unidades($p['cantidad']), $this->unidades($p['controlada'], true),
            $this->unidades($p['efectiva'], true)), $this->partidasCalidad($id)) : [];
        $abierto = !in_array($estado, ['CERRADA','RECHAZADA','ANULADA'], true);
        foreach ($respaldos as &$respaldo) {
            $vendedor = ($esFacturacion || $scope === 'ventas') && $this->vendedor($actor, $respaldo['codigo_vendedor'],
                isset($respaldo['vendedor_usuario_id']) ? (int)$respaldo['vendedor_usuario_id'] : null);
            $pendiente = $estado === 'PENDIENTE_RESPALDO' && $respaldo['estado'] === 'PENDIENTE';
            $revision = $estado === 'EN_REVISION' && $respaldo['estado'] === 'RECIBIDO';
            $respaldo['acciones_permitidas'] = array_keys(array_filter([
                'responder' => $vendedor && $pendiente, 'cancelar' => $gestiona && $pendiente,
                'validar' => $gestiona && $revision, 'rechazar' => $gestiona && $revision,
                'adjuntar' => $abierto && ($gestiona || ($vendedor && in_array($respaldo['estado'], ['PENDIENTE','RECIBIDO'], true))),
            ]));
        }
        unset($respaldo);
        $impedimentoCierre = null;
        $puedeValidarCierre = $estado === 'RESUELTA' && $dev['estado_fisico'] === 'DERIVADO';
        if ($puedeValidarCierre || ($estado === 'RESUELTA' && $pendiente)) {
            try {
                $this->validarCierre($dev);
            } catch (RuntimeException $error) {
                if ($error->getCode() !== 409) throw $error;
                $impedimentoCierre = $error->getMessage();
            }
        }
        $nombres['g_cierre'] = $puedeValidarCierre && !$pendiente && $impedimentoCierre === null;
        $nombres['g_facturacion'] = in_array($estado, ['BORRADOR','EN_REVISION'], true) || $nombres['g_resolucion'] || $nombres['g_cierre'];
        $proceso = $this->proceso($dev + $nombres, $respaldos, $resoluciones, $calidad, $impedimentoCierre);
        $codigosActuales = array_column($proceso['acciones_actuales'], 'codigo');
        $acciones = array_keys(array_filter([
            'editar_borrador' => $gestiona && $estado === 'BORRADOR',
            'solicitar_respaldo' => $gestiona && in_array($estado, ['BORRADOR','EN_REVISION'], true),
            'revisar' => $gestiona && $estado === 'BORRADOR',
            'autorizar' => $gestiona && $estado === 'EN_REVISION',
            'rechazar' => $gestiona && in_array($estado, ['BORRADOR','EN_REVISION','PENDIENTE_RESPALDO'], true),
            'anular' => $gestiona && $abierto && $estado !== 'RESUELTA' && $dev['estado_fisico'] === 'NO_RECIBIDO',
            'asignar_ejecutivo' => $esFacturacion && $abierto && $this->puedeAsignar($actor),
            'registrar_recepcion' => $esBodega && in_array('RECEPCION', $codigosActuales, true),
            'registrar_movimiento' => $esBodega && in_array('MOVIMIENTO_FISICO', $codigosActuales, true),
            'registrar_calidad' => $esLaboratorio && in_array('CONTROL_CALIDAD', $codigosActuales, true),
            'registrar_resolucion' => $gestiona && in_array('RESOLUCION_COMERCIAL', $codigosActuales, true),
            'cerrar' => $gestiona && in_array('CIERRE', $codigosActuales, true),
            'adjuntar_dev' => $abierto && $gestiona, 'adjuntar_recepcion' => $abierto && $esBodega,
        ]));
        foreach ($proceso['acciones_actuales'] as &$accion) {
            $accion['corresponde_al_usuario'] = match ($accion['codigo']) {
                'RESPALDO_VENTAS' => (bool)array_filter($respaldos, static fn(array $r): bool => in_array('responder', $r['acciones_permitidas'], true)),
                'AUTORIZACION', 'RESOLUCION_COMERCIAL', 'CIERRE' => $gestiona,
                'RECEPCION', 'MOVIMIENTO_FISICO' => $esBodega,
                'CONTROL_CALIDAD' => $esLaboratorio,
            };
        }
        unset($accion);
        return $dev + $this->areasPendientes($nombres) + ['items' => $items, 'respaldos' => $respaldos, 'resoluciones' => $resoluciones,
            'acciones_permitidas' => $acciones, 'puede_anular_guia' => $gestiona && (bool)$nombres['g_anular_guia'], 'proceso' => $proceso, 'calidad'=>$calidad];
    }

    private function detalleConItems(int $id, string $tipo): array
    {
        $usuario = $tipo === 'recepcion' ? 'recibido_por_usuario_id' : 'registrado_por_usuario_id';
        $cabeceras = $this->filas("SELECT h.*, u.nombre AS usuario_nombre FROM devolucion_$tipo h
            LEFT JOIN usuario u ON u.id=h.$usuario WHERE h.devolucion_id=? ORDER BY h.secuencia", [$id]);
        $items = $this->filas("SELECT i.* FROM devolucion_{$tipo}_item i JOIN devolucion_$tipo c ON c.id=i.{$tipo}_id
            WHERE c.devolucion_id=? ORDER BY i.{$tipo}_id, i.secuencia", [$id]);
        $agrupado = [];
        foreach ($items as $item) $agrupado[$item[$tipo . '_id']][] = $item;
        foreach ($cabeceras as &$cabecera) $cabecera['items'] = $agrupado[$cabecera['id']] ?? [];
        return $cabeceras;
    }

    private function directorioAdjuntos(bool $crear = false): string
    {
        $web = realpath(dirname(__DIR__, 2));
        $dir = (string)env('DEVOLUCIONES_STORAGE_DIR', dirname($web) . DIRECTORY_SEPARATOR . '.gicotex-adjuntos-devoluciones');
        if ($crear && !is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new RuntimeException('No se pudo preparar el almacenamiento privado.', 500);
        }
        $dir = realpath($dir);
        if ($dir === false) throw new RuntimeException('Almacenamiento de adjuntos no disponible.', 404);
        $prefijo = static fn(string $ruta): string => strtolower(str_replace('\\', '/', $ruta)) . '/';
        if (str_starts_with($prefijo($dir), $prefijo($web))) {
            throw new RuntimeException('El almacenamiento de devoluciones debe estar fuera de la raíz web.', 500);
        }
        return $dir;
    }

    public function adjuntarFlujo(array $actor,int $id,array $datos,array $archivo): array
    {
        $this->verFlujo($actor,$id);
        $rol = match ($datos['contexto'] ?? '') {
            'RECEPCION'=>'bodega', 'RESPALDO'=> $this->area($actor,'facturacion') ? 'facturacion' : 'ventas',
            'DEV','ITEM'=>'facturacion', default=>throw new RuntimeException('Contexto de adjunto inválido.',422),
        };
        $this->autoridadFlujo($actor,$rol);
        return $this->adjuntar($actor,$id,$datos,$archivo,true);
    }

    public function adjuntar(array $actor, int $id, array $datos, array $archivo, bool $flujo = false): array
    {
        $usuario = $this->usuario($actor);
        $contexto = $this->texto($datos, 'contexto', 30, true);
        $relaciones = [
            'ITEM' => ['devolucion_item_id', 'devolucion_item'],
            'RESPALDO' => ['respaldo_id', 'devolucion_respaldo'],
            'RECEPCION' => ['recepcion_id', 'devolucion_recepcion'],
        ];
        if ($contexto !== 'DEV' && !isset($relaciones[$contexto])) throw new RuntimeException('Contexto de adjunto inválido.', 422);
        $relacion = $relaciones[$contexto] ?? null;
        if ($contexto === 'RECEPCION') $this->exigir($actor, 'bodega');
        elseif ($contexto === 'RESPALDO') $this->exigir($actor, 'facturacion', 'administracion', 'ventas');
        else $this->exigir($actor, 'facturacion', 'administracion');
        $dev = $this->expediente($id);
        if (!$flujo) $this->ver($actor, $dev);

        $error = $archivo['error'] ?? UPLOAD_ERR_NO_FILE;
        if (in_array($error, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) throw new RuntimeException('El archivo excede el límite de carga del servidor.', 413);
        $temporal = $archivo['tmp_name'] ?? '';
        if ($error !== UPLOAD_ERR_OK || !is_string($temporal) || !is_uploaded_file($temporal)) {
            throw new RuntimeException('Se requiere un archivo multipart válido.', 422);
        }
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($temporal);
        if (!in_array($mime, ['application/pdf', 'image/png', 'image/jpeg', 'image/webp'], true)) {
            throw new RuntimeException('Formato de adjunto no admitido.', 415);
        }
        $tamano = filesize($temporal);
        $sha = hash_file('sha256', $temporal);
        if (!$tamano || !$sha) throw new RuntimeException('No se pudo leer el archivo adjunto.', 422);
        $nombre = $this->texto(['nombre' => basename(str_replace('\\', '/', (string)($archivo['name'] ?? '')))], 'nombre', 255, true);
        $nombreSeguro = bin2hex(random_bytes(32)) . '.bin';
        $ruta = $this->directorioAdjuntos(true) . DIRECTORY_SEPARATOR . $nombreSeguro;

        $movido = false;
        try {
            return $this->transaccion(function () use ($actor, $usuario, $id, $contexto, $relacion, $datos,
                $nombre, $nombreSeguro, $tamano, $mime, $sha, $temporal, $ruta, $flujo, &$movido): array {
                $dev = $this->expediente($id, true);
                if ($flujo) {
                    $this->verFlujo($actor,$id);
                    $this->dimensionAbiertaFlujo($dev,$contexto === 'RECEPCION' ? 'recibir' : 'regularizar');
                } else {
                    $this->ver($actor, $dev);
                    $this->estadoPermitido($dev, ['BORRADOR','PENDIENTE_RESPALDO','EN_REVISION','AUTORIZADA','RESUELTA']);
                }
                $meta = [];
                if ($relacion) {
                    [$campo, $tabla] = $relacion;
                    $meta[$campo] = $this->id($datos[$campo] ?? null, $campo);
                    $asociada = $this->fila("SELECT * FROM $tabla WHERE id=? AND devolucion_id=?", [$meta[$campo], $id]);
                    if (!$asociada) throw new RuntimeException('El adjunto se refiere a otro expediente.', 422);
                    if ($contexto === 'RESPALDO' && !$this->area($actor, 'facturacion') && !$this->area($actor, 'administracion')
                        && (!$this->vendedor($actor, $asociada['codigo_vendedor'], isset($asociada['vendedor_usuario_id']) ? (int)$asociada['vendedor_usuario_id'] : null)
                            || !in_array($asociada['estado'], ['PENDIENTE','RECIBIDO'], true))) {
                        throw new RuntimeException('El respaldo no admite adjuntos de este vendedor.', 403);
                    }
                }
                if (!move_uploaded_file($temporal, $ruta)) throw new RuntimeException('No se pudo almacenar el adjunto.', 500);
                $movido = true;
                if ($flujo) $meta['categoria_acceso'] = match ($contexto) {
                    'RECEPCION'=>'RECEPCION','RESPALDO'=>'VALIDACION',default=>'COMERCIAL',
                };
                $adjunto = $this->insertar('devolucion_adjunto', $meta + ['devolucion_id' => $id, 'contexto' => $contexto,
                    'nombre_original' => $nombre, 'nombre_almacenado' => $nombreSeguro, 'ruta' => $nombreSeguro,
                    'mime_type' => $mime, 'tamano_bytes' => $tamano, 'sha256' => $sha, 'usuario_id' => $usuario]);
                $area = $contexto === 'RECEPCION' ? 'BODEGA' : ($this->area($actor, 'ventas') && !$this->area($actor, 'facturacion') ? 'VENTAS' : 'FACTURACION');
                $this->historia($id, $actor, $area, 'ADJUNTO_REGISTRADO', $dev, $dev, null, ['adjunto_id' => $adjunto, 'contexto' => $contexto]);
                return ['id' => $adjunto, 'contexto' => $contexto, 'nombre_original' => $nombre, 'mime_type' => $mime, 'tamano_bytes' => $tamano, 'sha256' => $sha];
            });
        } catch (Throwable $error) {
            if ($movido && is_file($ruta)) unlink($ruta);
            throw $error;
        }
    }

    public function descargar(array $actor, int $id, int $adjuntoId, ?string $scope = null): array
    {
        $this->usuario($actor);
        $this->ver($actor, $this->expediente($id), $scope);
        return $this->archivoAdjunto($id,$adjuntoId);
    }

    private function archivoAdjunto(int $id,int $adjuntoId): array
    {
        $adjunto = $this->fila('SELECT nombre_original, nombre_almacenado, ruta FROM devolucion_adjunto WHERE id=? AND devolucion_id=?', [$adjuntoId, $id]);
        if (!$adjunto || !preg_match('/^[0-9a-f]{64}\.bin$/D', $adjunto['ruta']) || $adjunto['ruta'] !== $adjunto['nombre_almacenado']) {
            throw new RuntimeException('Adjunto no encontrado.', 404);
        }
        $dir = $this->directorioAdjuntos();
        $ruta = realpath($dir . DIRECTORY_SEPARATOR . $adjunto['ruta']);
        if ($ruta === false || dirname($ruta) !== $dir || !is_file($ruta)) {
            throw new RuntimeException('Adjunto no encontrado.', 404);
        }
        return ['ruta' => $ruta, 'nombre' => $adjunto['nombre_original'], 'tamano' => filesize($ruta)];
    }
}
