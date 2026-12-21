<?php
declare(strict_types=1);

/** Perfil de diagnóstico de solo lectura. Se carga únicamente desde el servidor PHP local. */
final class DashboardPerfilSqlLocal
{
    private static ?self $actual = null;
    private array $motores = [];
    private array $consultas = [];
    private array $grupos = [];

    private function __construct(private string $ruta, private int $inicio) {}

    public static function iniciarSolicitudLocal(string $ruta, int $inicio, array $entornoProceso): void
    {
        $loopback = ['localhost', '127.0.0.1', '::1'];
        $host = $_SERVER['HTTP_HOST'] ?? '';
        if (!in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)
            || !preg_match('/^(?:localhost|127\.0\.0\.1|\[::1\])(?::([0-9]{1,5}))?$/iD', $host, $autoridad)
            || (isset($autoridad[1]) && ((int)$autoridad[1] < 1 || (int)$autoridad[1] > 65535))) return;

        foreach (array_keys($_SERVER) as $cabecera) {
            if (preg_match('/^HTTP_(?:FORWARDED|X_FORWARDED(?:_.*)?|X_ORIGINAL_FORWARDED_FOR|VIA|X_REAL_IP|X_PROXYUSER_IP|CF_CONNECTING_IP|TRUE_CLIENT_IP)$/D', $cabecera)) return;
        }
        if (isset($_SERVER['HTTP_ORIGIN']) && !self::urlLoopback($_SERVER['HTTP_ORIGIN'], $loopback)) return;

        $efectivo = [
            'APP_ENV' => (string)env('APP_ENV', ''),
            'DB_HOST' => (string)env('DB_HOST', ''),
            'FRONTEND_URL' => (string)env('FRONTEND_URL', ''),
        ];
        foreach ([$efectivo, array_replace($efectivo, $entornoProceso)] as $config) {
            if ($config['APP_ENV'] !== 'local'
                || !in_array(strtolower($config['DB_HOST']), $loopback, true)
                || !self::urlLoopback($config['FRONTEND_URL'], $loopback)) return;
        }

        self::iniciar($ruta, $inicio);
    }

    private static function urlLoopback(string $url, array $loopback): bool
    {
        if (filter_var($url, FILTER_VALIDATE_URL) === false || str_contains($url, '\\')) return false;
        $frontend = parse_url($url);
        return in_array($frontend['scheme'] ?? '', ['http', 'https'], true)
            && in_array(strtolower(trim($frontend['host'] ?? '', '[]')), $loopback, true)
            && !isset($frontend['user']) && !isset($frontend['pass'])
            && !isset($frontend['query']) && !isset($frontend['fragment'])
            && ($frontend['port'] ?? 80) >= 1;
    }

    public static function iniciar(string $ruta, int $inicio): void
    {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') return;
        $ruta = rtrim($ruta, '/');
        $permitidas = [
            '/api/dashboard/resumen', '/api/dashboard/evolucion', '/api/dashboard/categorias-vendedor',
            '/api/dashboard/concurso-puntaje', '/api/dashboard/guias-despacho',
            '/api/dashboard/vendedores', '/api/dashboard/ventas-mes', '/api/dashboard/compartidos',
            '/api/dashboard/ventas-compartidas-resumen', '/api/dashboard/ventas-compartidas-entregadas-resumen',
            '/api/dashboard/concurso-ranking', '/api/dashboard/concurso-detalle',
            '/api/dashboard/concurso-detalle/clientes', '/api/dashboard/concurso-detalle/productos',
            '/api/dashboard/concurso-detalle/mi-base/detalle', '/api/dashboard/clientes-resumen',
            '/api/cartera', '/api/cartera/indicadores', '/api/indicadores',
            '/api/cotizaciones/indicadores', '/api/cotizaciones/dashboard/indicadores',
            '/api/cotizaciones/vista', '/api/cotizaciones/dashboard/vista',
            '/api/ventas/muestras/resumen', '/api/ventas/muestras/productos',
            '/api/ventas/muestras/mes', '/api/ventas/muestras/historico',
        ];
        if (!in_array($ruta, $permitidas, true)) {
            if (!preg_match('#^(/api/(?:dashboard/guias-despacho|cotizaciones(?:/dashboard)?|ventas)/detalle)/[0-9]+$#D', $ruta, $detalle)) return;
            $ruta = $detalle[1].'/{id}';
        }
        self::$actual = new self($ruta, $inicio);
        register_shutdown_function(self::$actual->publicar(...));
    }

    public static function actual(): ?self { return self::$actual; }

    public function registrar(string $motor, string $sql): int
    {
        // El SQL solo se usa en memoria como clave. El registro contiene un ordinal y ubicaciones de código.
        $id = $this->grupos[$motor][$sql] ??= count($this->consultas) + 1;
        $marco = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2)[1] ?? [];
        $sitio = isset($marco['file']) ? basename($marco['file']).':'.$marco['line'] : 'desconocido';
        $this->consultas[$id]['motor'] = $motor;
        $this->consultas[$id]['sitios'][$sitio] = true;
        return $id;
    }

    public function medir(string $motor, string $fase, int $inicio, ?int $id = null, int $filas = 0): void
    {
        $ns = hrtime(true) - $inicio;
        $this->motores[$motor][$fase] = ($this->motores[$motor][$fase] ?? 0) + $ns;
        if ($fase === 'conexion') $this->motores[$motor]['conexiones'] = ($this->motores[$motor]['conexiones'] ?? 0) + 1;
        if ($fase === 'ejecucion') $this->motores[$motor]['consultas'] = ($this->motores[$motor]['consultas'] ?? 0) + 1;
        $this->motores[$motor]['filas'] = ($this->motores[$motor]['filas'] ?? 0) + $filas;
        if ($id === null) return;
        $consulta = &$this->consultas[$id];
        $consulta[$fase] = ($consulta[$fase] ?? 0) + $ns;
        if ($fase === 'ejecucion') $consulta['ejecuciones'] = ($consulta['ejecuciones'] ?? 0) + 1;
        $consulta['filas'] = ($consulta['filas'] ?? 0) + $filas;
    }

    private function publicar(): void
    {
        $total = hrtime(true) - $this->inicio;
        $ms = static fn(int $ns): float => round($ns / 1e6, 3);
        $fases = ['conexion', 'preparacion', 'ejecucion', 'recuperacion'];
        $tiempos = static function (array $stats) use ($fases, $ms): array {
            $result = [];
            foreach ($fases as $fase) $result[$fase.'_ms'] = $ms($stats[$fase] ?? 0);
            return $result;
        };
        $sql = 0;
        $motores = [];
        foreach (['softland', 'mariadb'] as $motor) {
            $stats = $this->motores[$motor] ?? [];
            foreach ($fases as $fase) $sql += $stats[$fase] ?? 0;
            $motores[$motor] = $tiempos($stats) + [
                'intentos_conexion' => $stats['conexiones'] ?? 0,
                'consultas' => $stats['consultas'] ?? 0, 'filas' => $stats['filas'] ?? 0,
            ];
        }
        $consultas = [];
        foreach ($this->consultas as $id => $stats) {
            $consultas[] = ['id' => $id, 'motor' => $stats['motor'], 'sitios' => array_keys($stats['sitios'])]
                + $tiempos($stats) + ['ejecuciones' => $stats['ejecuciones'] ?? 0, 'filas' => $stats['filas'] ?? 0];
        }
        error_log('[dashboard-sql-local] ' . json_encode([
            'ruta' => $this->ruta, 'estado' => http_response_code(), 'total_php_ms' => $ms($total),
            'php_y_otras_esperas_ms' => $ms(max(0, $total - $sql)),
            'motores' => $motores, 'consultas' => $consultas,
        ], JSON_UNESCAPED_SLASHES));
    }
}

final class DashboardPerfilPDO extends PDO
{
    public function __construct(
        private DashboardPerfilSqlLocal $perfil, private string $motor, string $dsn,
        string $user, string $password, array $options
    ) {
        $inicio = hrtime(true);
        try {
            parent::__construct($dsn, $user, $password, $options);
        } finally {
            $perfil->medir($motor, 'conexion', $inicio);
        }
        $this->setAttribute(PDO::ATTR_STATEMENT_CLASS, [DashboardPerfilStatement::class, [$perfil, $motor]]);
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $id = $this->perfil->registrar($this->motor, $query);
        $inicio = hrtime(true);
        try {
            $stmt = parent::prepare($query, $options);
            if ($stmt instanceof DashboardPerfilStatement) $stmt->id = $id;
            return $stmt;
        } finally {
            $this->perfil->medir($this->motor, 'preparacion', $inicio, $id);
        }
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $id = $this->perfil->registrar($this->motor, $query);
        $inicio = hrtime(true);
        try {
            $stmt = parent::query($query, $fetchMode, ...$fetchModeArgs);
            if ($stmt instanceof DashboardPerfilStatement) $stmt->id = $id;
            return $stmt;
        } finally {
            $this->perfil->medir($this->motor, 'ejecucion', $inicio, $id);
        }
    }
}

final class DashboardPerfilStatement extends PDOStatement
{
    public ?int $id = null;

    protected function __construct(private DashboardPerfilSqlLocal $perfil, private string $motor) {}

    public function execute(?array $params = null): bool
    {
        $inicio = hrtime(true);
        try {
            return parent::execute($params);
        } finally {
            $this->perfil->medir($this->motor, 'ejecucion', $inicio, $this->id);
        }
    }

    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
    {
        return $this->medirLectura(fn() => parent::fetch($mode, $cursorOrientation, $cursorOffset));
    }

    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        return $this->medirLectura(fn() => parent::fetchAll($mode, ...$args), true);
    }

    public function fetchColumn(int $column = 0): mixed
    {
        return $this->medirLectura(fn() => parent::fetchColumn($column));
    }

    public function closeCursor(): bool
    {
        $inicio = hrtime(true);
        try {
            return parent::closeCursor();
        } finally {
            $this->perfil->medir($this->motor, 'recuperacion', $inicio, $this->id);
        }
    }

    private function medirLectura(Closure $leer, bool $varias = false): mixed
    {
        $inicio = hrtime(true);
        $filas = 0;
        try {
            $resultado = $leer();
            $filas = $varias ? count($resultado) : (int)($resultado !== false);
            return $resultado;
        } finally {
            $this->perfil->medir($this->motor, 'recuperacion', $inicio, $this->id, $filas);
        }
    }
}
