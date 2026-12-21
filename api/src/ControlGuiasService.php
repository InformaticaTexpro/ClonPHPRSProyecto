<?php
declare(strict_types=1);

require_once __DIR__.'/ControlGuiasExcel.php';
require_once __DIR__.'/ControlGuiasSoftlandService.php';
require_once __DIR__.'/ControlGuiasSiiService.php';

final class ControlGuiasService
{
    public const MENU = 'facturacion_control_guias';
    private const TOLERANCIA_MONETARIA_CLP = 5;

    public function __construct(private ControlGuiasSoftlandService $softland, private ControlGuiasSiiService $sii) {}

    public function route(array $actor, string $metodo, string $ruta, array $query, array $post, array $files): array
    {
        $id = (int)($actor['sub'] ?? $actor['id'] ?? 0);
        if ($id <= 0) throw new RuntimeException('Sesión requerida.', 401);
        $accesos = array_filter($actor['menus'] ?? [], static fn($menu) =>
            ($menu['codigo'] ?? '') === self::MENU && (bool)($menu['activo'] ?? true));
        if ((int)($actor['is_admin'] ?? 0) !== 1 && !$accesos) {
            throw new RuntimeException('Sin permiso para acceder a Control de Guías.', 403);
        }
        return match ([$metodo, $ruta]) {
            ['GET','/contexto'] => ['hoy'=>(new DateTimeImmutable('today',new DateTimeZone('America/Santiago')))->format('Y-m-d'),
                'toleranciaMonetaria'=>self::TOLERANCIA_MONETARIA_CLP],
            ['GET','/control'] => $this->control($this->fecha($query['desde'] ?? null), $this->fecha($query['hasta'] ?? null)),
            ['GET','/softland'] => $this->control($this->fecha($query['desde'] ?? null), $this->fecha($query['hasta'] ?? null), false),
            ['GET','/cargas'] => ['cargas'=>$this->sii->historial()],
            ['POST','/cargas'] => ['carga'=>$this->sii->importar($files['archivo'] ?? [], $this->fecha($post['fechaCaptura'] ?? null), $id)],
            default => throw new RuntimeException('Ruta de Control de Guías no encontrada.', 404),
        };
    }

    private function fecha(mixed $valor): string
    {
        $fecha = is_string($valor) ? DateTimeImmutable::createFromFormat('!Y-m-d', $valor) : false;
        if (!$fecha || $fecha->format('Y-m-d') !== $valor || $valor < '1753-01-01' || $valor >= '9999-12-31') {
            throw new RuntimeException('Ingrese una fecha válida en formato AAAA-MM-DD.', 422);
        }
        return $valor;
    }

    private function control(string $desde, string $hasta, bool $conciliar = true): array
    {
        if ($desde > $hasta) throw new RuntimeException('Desde debe ser anterior o igual a Hasta.', 422);
        $limite = (new DateTimeImmutable($hasta))->modify('+1 day')->format('Y-m-d');
        $softland = $this->softland->listar($desde, $limite);
        $cargas = $conciliar ? $this->sii->vigentes($desde, $hasta) : [];
        $sii = $cargas ? $this->sii->registros(array_column($cargas,'id'), $desde, $hasta) : [];
        $cortes = [];
        foreach ($cargas as $carga) {
            $cortes[substr($carga['fecha_captura'], 0, 7)] = $carga['fecha_captura'];
        }
        return self::comparar($softland, $sii, $cortes) + ['cargas'=>$cargas];
    }

    private static function monto(mixed $valor, string $origen): int|float|null
    {
        if ($valor === null || $valor === '') return null;
        if (!is_numeric($valor) || !is_finite((float)$valor) || abs((float)$valor) >= 1e15) {
            throw new RuntimeException("$origen: monto neto inválido.", 422);
        }
        return $valor + 0;
    }

    public static function comparar(array $softland, array $sii, array $cortes): array
    {
        $indiceSoftland = $indiceSii = [];
        foreach ($softland as $fila) {
            $folio = (int)$fila['folio'];
            if (isset($indiceSoftland[$folio])) throw new RuntimeException("Softland devolvió más de una guía para el folio $folio.", 502);
            $estado = trim((string)$fila['estado']);
            $indiceSoftland[$folio] = ['fecha'=>$fila['fecha'], 'monto'=>self::monto($fila['monto'] ?? null, "Softland, folio $folio"),
                'estado'=>match ($estado) {'V'=>'Vigente', 'N'=>'Anulada', default=>'Desconocido'}];
        }
        foreach ($sii as $fila) {
            $folio = (int)$fila['folio'];
            if (isset($indiceSii[$folio])) throw new RuntimeException("El folio $folio aparece en más de una versión vigente SII del rango.", 409);
            $indiceSii[$folio] = ['fecha'=>$fila['fecha'], 'monto'=>self::monto($fila['monto'] ?? null, "SII, folio $folio"),
                'estado'=>$fila['anulada'] ? 'Anulada' : 'Vigente'];
        }
        $kpi = ['softland'=>count($softland), 'sii'=>$cortes ? count($sii) : null,
            'conformes'=>$cortes ? 0 : null, 'diferencias'=>$cortes ? 0 : null, 'faltantes'=>0, 'anuladas'=>0];
        $filas = [];
        ksort($indiceSoftland, SORT_NUMERIC);
        $anterior = null;
        foreach (array_keys($indiceSoftland) as $folio) {
            if ($anterior !== null && $folio - $anterior > 1) {
                $filas[] = ['tipo'=>'salto', 'folio'=>$anterior + 1, 'hasta'=>$folio - 1];
                $kpi['faltantes'] += $folio - $anterior - 1;
            }
            $anterior = $folio;
        }
        $folios = array_keys($indiceSoftland + $indiceSii);
        foreach ($folios as $folio) {
            $real = $indiceSoftland[$folio] ?? null;
            $declarada = $indiceSii[$folio] ?? null;
            $corte = $cortes[substr(($real ?? $declarada)['fecha'], 0, 7)] ?? null;
            $pendiente = $real && ($corte === null || $real['fecha'] > $corte);
            $validaciones = [];
            $diferencias = [];
            $comparable = $real && $declarada && !$pendiente;
            foreach (['folio', 'fecha', 'estado', 'monto'] as $campo) {
                $valorSoftland = $real ? ($campo === 'folio' ? $folio : $real[$campo]) : null;
                $valorSii = $declarada ? ($campo === 'folio' ? $folio : $declarada[$campo]) : null;
                $delta = null;
                $coincide = $comparable ? $valorSoftland === $valorSii : null;
                if ($comparable && $campo === 'monto') {
                    if ($valorSoftland !== null && $valorSii !== null) $delta = $valorSoftland - $valorSii;
                    $coincide = $delta !== null && abs($delta) <= self::TOLERANCIA_MONETARIA_CLP;
                }
                $validacion = ['campo'=>$campo, 'softland'=>$valorSoftland, 'sii'=>$valorSii, 'coincide'=>$coincide];
                if ($coincide === false) {
                    if ($delta !== null) $validacion['diferencia'] = $delta;
                    $diferencias[] = $validacion;
                }
                $validaciones[] = $validacion;
            }
            $resultado = match (true) {
                $pendiente => 'pendiente_sii',
                !$real => 'solo_sii',
                !$declarada => 'solo_softland',
                (bool)$diferencias => 'diferencias',
                default => 'conforme',
            };
            $anulada = ($real['estado'] ?? null) === 'Anulada' || ($declarada['estado'] ?? null) === 'Anulada';
            if ($resultado !== 'pendiente_sii') $kpi[$resultado === 'conforme' ? 'conformes' : 'diferencias']++;
            if ($anulada) $kpi['anuladas']++;
            $filas[] = ['tipo'=>'guia','folio'=>$folio,'softland'=>$real,'sii'=>$declarada,
                'resultado'=>$resultado,'corte'=>$corte,'validaciones'=>$validaciones,'diferencias'=>$diferencias,'anulada'=>$anulada];
        }
        usort($filas, static fn($a,$b) => ($a['folio'] <=> $b['folio']) ?: strcmp($b['tipo'],$a['tipo']));
        return compact('filas','kpi');
    }
}
