<?php
declare(strict_types=1);

final class ControlGuiasExcel
{
    public const MAX_BYTES = 20 * 1024 * 1024;
    private const COLUMNAS = [
        'folio' => 'Folio', 'fecha docto' => 'Fecha Docto', 'monto neto' => 'Monto neto', 'anulada' => 'Anulada',
    ];

    public function leer(string $ruta, string $nombre): array
    {
        if (strtolower(pathinfo($nombre, PATHINFO_EXTENSION)) !== 'xlsx'
            || !is_file($ruta) || filesize($ruta) > self::MAX_BYTES
            || file_get_contents($ruta, false, null, 0, 4) !== "PK\x03\x04") {
            throw new RuntimeException('Seleccione un archivo Excel .xlsx válido de hasta 20 MB.', 422);
        }
        $directorioTemporal = null;
        $copiaTemporal = null;
        $configuracionExcepciones = ini_get('zend.exception_ignore_args');
        try {
            ini_set('zend.exception_ignore_args', '1');
            $directorio = sys_get_temp_dir() . DIRECTORY_SEPARATOR
                . 'gicotex_guias_' . bin2hex(random_bytes(16));

            if (!mkdir($directorio, 0700)) {
                throw new RuntimeException('No se pudo preparar el archivo temporal.');
            }

            $directorioTemporal = $directorio;
            $copiaTemporal = $directorioTemporal . DIRECTORY_SEPARATOR . 'archivo.zip';

            if (!copy($ruta, $copiaTemporal)) {
                throw new RuntimeException('No se pudo copiar el archivo temporal.');
            }

            $zip = new PharData($copiaTemporal, 0, null, Phar::ZIP);
            if (isset($zip['xl/vbaProject.bin'])) throw new RuntimeException('El archivo contiene macros.', 422);
            $tipos = $this->xml($zip, '[Content_Types].xml');
            foreach ($tipos->Override as $tipo) {
                if ((string)$tipo['PartName'] === '/xl/workbook.xml'
                    && (string)$tipo['ContentType'] === 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml') {
                    return $this->leerLibro($zip);
                }
            }
            throw new RuntimeException('El archivo debe ser un libro .xlsx sin macros.', 422);
        } catch (Throwable $error) {
            if ($error instanceof RuntimeException && $error->getCode() === 422) throw $error;
            throw new RuntimeException('La estructura del archivo Excel no es válida.', 422);
        } finally {
            try {
                $archivoAbierto = isset($zip);
                unset($zip);

                if ($copiaTemporal !== null && is_file($copiaTemporal)) {
                    if ($archivoAbierto) {
                        try {
                            Phar::unlinkArchive($copiaTemporal);
                        } catch (Throwable $errorLimpieza) {
                            // Alternativa para archivos no liberados por Phar.
                        }
                    }

                    clearstatcache(true, $copiaTemporal);

                    if (is_file($copiaTemporal)) {
                        unlink($copiaTemporal);
                    }
                }

                clearstatcache();

                if ($directorioTemporal !== null && is_dir($directorioTemporal)) {
                    rmdir($directorioTemporal);
                }
            } finally {
                if ($configuracionExcepciones !== false) {
                    ini_set('zend.exception_ignore_args', $configuracionExcepciones);
                }
            }
        }
    }


    private function xml(PharData $zip, string $entrada): SimpleXMLElement
    {
        if (!isset($zip[$entrada]) || $zip[$entrada]->getSize() > 24 * 1024 * 1024) {
            throw new RuntimeException('Falta una parte del archivo Excel o supera el tamaño permitido.', 422);
        }
        $xml = $zip[$entrada]->getContent();
        $node = str_contains($xml, "\0") || stripos($xml, '<!DOCTYPE') !== false
            ? false : simplexml_load_string($xml, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        if ($node === false) throw new RuntimeException('El contenido XML del Excel es inválido.', 422);
        return $node;
    }

    private static function normalizar(string $valor): string
    {
        $valor = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $valor) ?: $valor;
        return trim(preg_replace('/[^a-z0-9]+/', ' ', strtolower($valor)));
    }

    private static function texto(SimpleXMLElement $node): string
    {
        $texto = (string)$node->t;
        foreach ($node->r as $fragmento) $texto .= (string)$fragmento->t;
        return trim(str_replace("\u{00A0}", ' ', $texto));
    }

    private function leerLibro(PharData $zip): array
    {
        $libro = $this->xml($zip, 'xl/workbook.xml');
        $relaciones = [];
        foreach ($this->xml($zip, 'xl/_rels/workbook.xml.rels')->Relationship as $relacion) {
            $target = (string)$relacion['Target'];
            if ((string)$relacion['TargetMode'] !== 'External'
                && str_ends_with((string)$relacion['Type'], '/worksheet')
                && preg_match('#^(?:/xl/)?(worksheets/[a-zA-Z0-9_-]+\.xml)$#D', $target, $partes)) {
                $relaciones[(string)$relacion['Id']] = 'xl/'.$partes[1];
            }
        }
        $hojas = [];
        foreach ($libro->sheets->sheet as $hoja) {
            $nombre = (string)$hoja['name'];
            if (in_array(self::normalizar($nombre), ['mov3','reversocb'], true)) continue;
            $id = (string)$hoja->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'];
            if (isset($relaciones[$id])) $hojas[$nombre] = $relaciones[$id];
        }
        if (count($hojas) > 24) throw new RuntimeException('El libro contiene demasiadas hojas candidatas.', 422);
        $preferidas = array_filter($hojas, static fn($nombre) => self::normalizar($nombre) === 'guias sii', ARRAY_FILTER_USE_KEY);
        $textos = [];
        if (isset($zip['xl/sharedStrings.xml'])) {
            foreach ($this->xml($zip, 'xl/sharedStrings.xml')->si as $texto) $textos[] = self::texto($texto);
        }
        $candidatas = [];
        foreach ($preferidas ?: $hojas as $nombre => $entrada) {
            $hoja = $this->xml($zip, $entrada);
            $columnas = $this->encabezado($hoja, $textos);
            if ($columnas) $candidatas[] = [$nombre, $hoja, $columnas];
        }
        if (count($candidatas) !== 1) {
            throw new RuntimeException('El Excel debe contener una hoja SII inequívoca con Folio, Fecha Docto, Monto neto y Anulada.', 422);
        }
        [$nombre, $hoja, [$filaInicial, $columnas]] = $candidatas[0];
        $registros = [];
        $periodo = null;
        $indice = 0;
        foreach ($hoja->sheetData->row as $fila) {
            if ($indice++ <= $filaInicial) continue;
            $celdas = $this->celdas($fila, $textos, $columnas);
            if (!array_filter($celdas, static fn($value) => $value !== '')
                && !array_filter($this->celdas($fila, $textos), static fn($value) => $value !== '')) {
                continue;
            }
            $numero = (int)$fila['r'];
            foreach (array_keys(self::COLUMNAS) as $campo) {
                if (($celdas[$campo] ?? '') === '') throw new RuntimeException("Fila $numero: falta ".self::COLUMNAS[$campo].'.', 422);
            }
            if (isset($columnas['tipo']) && !in_array(self::normalizar($celdas['tipo'] ?? ''), ['52','guia de despacho electronica','52 guia de despacho electronica','guia de despacho electronica 52'], true)) {
                throw new RuntimeException("Fila $numero: el tipo debe corresponder a Guía de Despacho Electrónica (52).", 422);
            }
            $folio = self::folio($celdas['folio'], $numero);
            if (isset($registros[$folio])) throw new RuntimeException("Fila $numero: folio $folio duplicado.", 422);
            $fecha = $this->fecha($celdas['fecha docto'], in_array((string)$libro->workbookPr['date1904'], ['1','true'], true), $numero);
            $periodo ??= substr($fecha, 0, 7);
            if ($periodo !== substr($fecha, 0, 7)) throw new RuntimeException("Fila $numero: el archivo debe contener guías de un solo mes.", 422);
            $anulada = strtoupper($celdas['anulada']);
            if (!in_array($anulada, ['S','N'], true)) throw new RuntimeException("Fila $numero: Anulada debe ser S o N.", 422);
            $monto = $celdas['monto neto'];
            if (preg_match('/^-?\d{1,3}(?:\.\d{3})+,\d+$/D', $monto) || preg_match('/^-?\d{1,3}(?:\.\d{3}){2,}$/D', $monto)) {
                $monto = str_replace('.', '', $monto);
            }
            $monto = str_replace(',', '.', $monto);
            $registros[$folio] = ['folio'=>$folio, 'fecha'=>$fecha, 'monto'=>self::pesos($monto, "Fila $numero"), 'anulada'=>$anulada === 'S'];
            if (count($registros) > 50000) throw new RuntimeException('El archivo supera 50.000 guías.', 422);
        }
        if (!$registros) throw new RuntimeException('La hoja SII no contiene guías.', 422);
        return ['hoja'=>$nombre, 'periodo'=>$periodo, 'registros'=>array_values($registros)];
    }

    private function encabezado(SimpleXMLElement $hoja, array $textos): ?array
    {
        $indice = 0;
        foreach ($hoja->sheetData->row as $fila) {
            if ($indice >= 30) break;
            $columnas = [];
            foreach ($this->celdas($fila, $textos) as $columna => $valor) {
                $campo = self::normalizar($valor);
                if (in_array($campo, ['tipo doc','tipo docto','tipo documento','tipo de documento'], true)) $campo = 'tipo';
                if (isset(self::COLUMNAS[$campo]) || $campo === 'tipo') {
                    if (isset($columnas[$campo])) throw new RuntimeException('La hoja SII tiene encabezados duplicados.', 422);
                    $columnas[$campo] = $columna;
                }
            }
            if (!array_diff_key(self::COLUMNAS, $columnas)) return [$indice, $columnas];
            $indice++;
        }
        return null;
    }

    private function celdas(SimpleXMLElement $fila, array $textos, ?array $columnas = null): array
    {
        $resultado = [];
        $mapa = $columnas === null ? null : array_flip($columnas);
        foreach ($fila->c as $celda) {
            if (!preg_match('/^([A-Z]+)[0-9]+$/D', (string)$celda['r'], $partes)) continue;
            $columna = $partes[1];
            if ($mapa !== null && !isset($mapa[$columna])) continue;
            $tipo = (string)$celda['t'];
            $valor = trim((string)$celda->v);
            if ($mapa !== null && ($tipo === 'e' || isset($celda->f))) {
                throw new RuntimeException('Las columnas de control deben contener valores, sin fórmulas ni errores.', 422);
            }
            if ($tipo === 's') {
                if (!ctype_digit($valor) || !isset($textos[(int)$valor])) throw new RuntimeException('Referencia de texto inválida en el Excel.', 422);
                $valor = $textos[(int)$valor];
            } elseif ($tipo === 'inlineStr') {
                $valor = self::texto($celda->is);
            }
            $resultado[$mapa[$columna] ?? $columna] = $valor;
        }
        return $resultado;
    }

    private function fecha(string $valor, bool $date1904, int $fila): string
    {
        if (preg_match('/^\d{1,6}(?:\.\d+)?$/D', $valor)) {
            $dias = (int)$valor;
            if ($dias > 0 && ($date1904 || $dias !== 60)) {
                $origen = $date1904 ? '1904-01-01' : ($dias < 60 ? '1899-12-31' : '1899-12-30');
                return (new DateTimeImmutable($origen))->modify("+$dias days")->format('Y-m-d');
            }
        }
        foreach (['Y-m-d','d-m-Y','d/m/Y'] as $formato) {
            $fecha = DateTimeImmutable::createFromFormat('!'.$formato, $valor);
            if ($fecha && $fecha->format($formato) === $valor) return $fecha->format('Y-m-d');
        }
        throw new RuntimeException("Fila $fila: Fecha Docto inválida.", 422);
    }

    private static function folio(string $valor, int $fila): int
    {
        $folio = filter_var(ltrim($valor, '0'), FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
        if (!ctype_digit($valor) || $folio === false) throw new RuntimeException("Fila $fila: folio inválido.", 422);
        return $folio;
    }

    public static function pesos(mixed $valor, string $origen): int
    {
        if (!is_numeric($valor) || !is_finite((float)$valor) || abs((float)$valor) >= 1e15) {
            throw new RuntimeException("$origen: monto neto inválido.", 422);
        }
        return (int)round((float)$valor);
    }
}
