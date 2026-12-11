<?php

namespace App\Services;

use Illuminate\Support\Str;

/**
 * Archivo con las facturas de compra tal como quedaron registradas en ICG, para conciliarlas
 * contra las facturas electrónicas del correo.
 *
 * Es una sola hoja con una fila por línea de factura; los datos de la factura se repiten en
 * cada línea. Se acepta .xlsx y .csv, y también la hoja "Lineas" del Excel que exporta ICG
 * (las columnas que no se usan se ignoran).
 */
class ArchivoConciliacion
{
    public const MAX_FILAS = 20000;
    public const MAX_LINEAS_FACTURA = 200;
    private const MAX_AVISOS = 30;

    /** nombre de la columna, obligatoria, qué poner, ejemplo(s) */
    private const COLUMNAS = [
        ['nit', true, 'NIT del proveedor, sin dígito de verificación.', ['900473679', '900473679', '900473679']],
        ['proveedor', false, 'Nombre del proveedor (solo informativo).', ['PRACTIFRUIT SAS', 'PRACTIFRUIT SAS', 'PRACTIFRUIT SAS']],
        ['factura_proveedor', true, 'Número de la factura del proveedor, como llega en el asunto del correo (con su prefijo).', ['EJEMPLO-1', 'EJEMPLO-1', 'EJEMPLO-1']],
        ['fecha_factura_proveedor', false, 'Fecha de la factura del proveedor (AAAA-MM-DD). Sirve para validar la factura del correo.', ['2026-11-21', '2026-11-21', '2026-11-21']],
        ['subtotal_factura', false, 'Subtotal de la factura SIN IVA. Si se deja vacío se suma de las líneas. Sirve para validar la factura del correo.', [195779, 195779, 195779]],
        ['cod_articulo', true, 'Código del artículo en ICG. Es el mismo "código" de Items SAP.', ['10560', '10948', '10562']],
        ['articulo', false, 'Nombre del artículo en ICG. Ayuda a desempatar líneas parecidas.', ['ZANAHORIA PROCESADA', 'HOJAS DE APIO', 'REPOLLO BLANCO PROCESADO']],
        ['unidad_medida', false, 'Unidad del artículo en ICG (KG, UN, LT…). Ayuda a distinguir una conversión de unidades.', ['KG', 'UN', 'KG']],
        ['unidades', true, 'Cantidad registrada en ICG.', [3, 2, 25]],
        ['precio_unitario_sin_iva', false, 'Precio unitario sin IVA registrado en ICG.', [7500, 1467.5, 6813.76]],
        ['dto_pct', false, 'Descuento de la línea en %. 0 si no hay.', [0, 0, 0]],
        ['iva_pct', false, 'IVA de la línea en %. 0 si no hay.', [0, 0, 0]],
        ['total_linea_sin_iva', true, 'Total de la línea sin IVA. Es el dato que más pesa en el cruce.', [22500, 2935, 170344]],
    ];

    /** @return array<int, array{nombre: string, obligatoria: bool, ayuda: string}> */
    public function columnas(): array
    {
        return array_map(fn($c) => ['nombre' => $c[0], 'obligatoria' => $c[1], 'ayuda' => $c[2]], self::COLUMNAS);
    }

    // ───────────────────────── plantilla (.xlsx de una hoja) ─────────────────────────

    /** Contenido binario del Excel de la plantilla. */
    public function plantilla(): string
    {
        $this->exigirZip();

        $filas = [];
        $cabecera = '';
        foreach (self::COLUMNAS as $i => [$nombre, $obligatoria]) {
            $cabecera .= $this->texto($this->ref($i, 1), $nombre, $obligatoria ? 1 : 2);
        }
        $filas[1] = $cabecera;

        // Tres filas de ejemplo (una factura de EJEMPLO, que al leer se ignora)
        for ($k = 0; $k < 3; $k++) {
            $r = $k + 2;
            $celdas = '';
            foreach (self::COLUMNAS as $i => [$nombre, , , $ejemplos]) {
                $valor = $ejemplos[$k];
                $celdas .= is_string($valor)
                    ? $this->texto($this->ref($i, $r), $valor, 5)
                    : $this->numero($this->ref($i, $r), $valor, 6);
            }
            $filas[$r] = $celdas;
        }

        // Leyenda a la derecha de la tabla (columnas O:Q); las columnas que no se conocen se ignoran al leer
        $filas[1] .= $this->texto('O1', 'columna', 2) . $this->texto('P1', 'obligatoria', 2) . $this->texto('Q1', 'qué poner', 2);
        foreach (self::COLUMNAS as $i => [$nombre, $obligatoria, $ayuda]) {
            $r = $i + 2;
            $filas[$r] = ($filas[$r] ?? '')
                . $this->texto("O{$r}", $nombre, 0) . $this->texto("P{$r}", $obligatoria ? 'SÍ' : 'no', 0) . $this->texto("Q{$r}", $ayuda, 0);
        }
        $notas = [
            'Una fila por cada LÍNEA de factura. Repite en cada línea los datos de la factura (nit, factura_proveedor, fecha, subtotal).',
            'Las filas de EJEMPLO (factura_proveedor que empieza por EJEMPLO) se ignoran: bórralas o déjalas.',
            'También sirve la hoja "Lineas" del Excel que exporta ICG, o un .csv con estas mismas columnas.',
        ];
        foreach ($notas as $k => $nota) {
            $r = count(self::COLUMNAS) + 3 + $k;
            $filas[$r] = ($filas[$r] ?? '') . $this->texto("O{$r}", $nota, 0);
        }

        ksort($filas);
        $datos = '';
        foreach ($filas as $r => $celdas) {
            $datos .= "<row r=\"{$r}\">{$celdas}</row>";
        }

        // anchos: la tabla A:M, un hueco, y la leyenda O:Q. Texto en nit y factura; fecha con formato.
        $anchos = [14, 30, 20, 24, 17, 14, 30, 15, 11, 24, 9, 9, 20];
        $cols = '';
        foreach ($anchos as $i => $ancho) {
            $nombre = self::COLUMNAS[$i][0];
            $estilo = in_array($nombre, ['nit', 'factura_proveedor'], true) ? ' style="3"' : ($nombre === 'fecha_factura_proveedor' ? ' style="4"' : '');
            $cols .= '<col min="' . ($i + 1) . '" max="' . ($i + 1) . "\" width=\"{$ancho}\"{$estilo} customWidth=\"1\"/>";
        }
        $cols .= '<col min="15" max="15" width="22" customWidth="1"/><col min="16" max="16" width="13" customWidth="1"/><col min="17" max="17" width="110" customWidth="1"/>';

        $hoja = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<sheetViews><sheetView tabSelected="1" workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/>'
            . '<selection pane="bottomLeft" activeCell="A2" sqref="A2"/></sheetView></sheetViews>'
            . '<sheetFormatPr defaultRowHeight="15"/>'
            . "<cols>{$cols}</cols><sheetData>{$datos}</sheetData></worksheet>";

        $partes = [
            '[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
                . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
                . '<Default Extension="xml" ContentType="application/xml"/>'
                . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
                . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
                . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
                . '</Types>',
            '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
                . '</Relationships>',
            'xl/workbook.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
                . '<sheets><sheet name="Lineas" sheetId="1" r:id="rId1"/></sheets></workbook>',
            'xl/_rels/workbook.xml.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
                . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
                . '</Relationships>',
            'xl/styles.xml' => $this->estilos(),
            'xl/worksheets/sheet1.xml' => $hoja,
        ];

        $tmp = tempnam(sys_get_temp_dir(), 'plantilla_');
        $zip = new \ZipArchive();
        $zip->open($tmp, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        foreach ($partes as $nombre => $contenido) {
            $zip->addFromString($nombre, $contenido);
        }
        $zip->close();

        $binario = file_get_contents($tmp);
        @unlink($tmp);

        return $binario;
    }

    private function estilos(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<numFmts count="1"><numFmt numFmtId="164" formatCode="yyyy\-mm\-dd"/></numFmts>'
            . '<fonts count="4">'
            . '<font><sz val="11"/><name val="Calibri"/></font>'
            . '<font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font>'
            . '<font><b/><sz val="11"/><name val="Calibri"/></font>'
            . '<font><i/><sz val="11"/><color rgb="FF7F7F7F"/><name val="Calibri"/></font>'
            . '</fonts>'
            . '<fills count="4">'
            . '<fill><patternFill patternType="none"/></fill>'
            . '<fill><patternFill patternType="gray125"/></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FF1F4E78"/><bgColor indexed="64"/></patternFill></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFD9D9D9"/><bgColor indexed="64"/></patternFill></fill>'
            . '</fills>'
            . '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="7">'
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'                                                 // 0 normal
            . '<xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1"/>'                      // 1 encabezado obligatorio
            . '<xf numFmtId="0" fontId="2" fillId="3" borderId="0" xfId="0" applyFont="1" applyFill="1"/>'                      // 2 encabezado opcional
            . '<xf numFmtId="49" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'                           // 3 texto
            . '<xf numFmtId="164" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'                          // 4 fecha
            . '<xf numFmtId="49" fontId="3" fillId="0" borderId="0" xfId="0" applyNumberFormat="1" applyFont="1"/>'             // 5 ejemplo (texto)
            . '<xf numFmtId="0" fontId="3" fillId="0" borderId="0" xfId="0" applyFont="1"/>'                                    // 6 ejemplo (número)
            . '</cellXfs>'
            . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
            . '</styleSheet>';
    }

    private function ref(int $columna, int $fila): string
    {
        return chr(65 + $columna) . $fila;
    }

    private function texto(string $ref, string $valor, int $estilo): string
    {
        $valor = htmlspecialchars($valor, ENT_XML1 | ENT_QUOTES, 'UTF-8');

        return "<c r=\"{$ref}\" s=\"{$estilo}\" t=\"inlineStr\"><is><t>{$valor}</t></is></c>";
    }

    private function numero(string $ref, int|float $valor, int $estilo): string
    {
        return "<c r=\"{$ref}\" s=\"{$estilo}\"><v>{$valor}</v></c>";
    }

    // ───────────────────────── lectura ─────────────────────────

    /**
     * Lee el archivo y lo agrupa por factura.
     *
     * @return array{facturas: array<int, array{nit: string, proveedor: string, numero: string, fecha: ?string,
     *   subtotal: ?float, subtotal_calculado: bool, lineas: array<int, array>}>, avisos: array<int, string>, filas: int}
     * @throws \RuntimeException con un mensaje listo para mostrar al usuario
     */
    public function leer(string $ruta, string $extension): array
    {
        $extension = strtolower($extension);
        $filas = match ($extension) {
            'xlsx' => $this->filasXlsx($ruta),
            'csv', 'txt' => $this->filasCsv($ruta),
            default => throw new \RuntimeException('Formato no soportado: sube un archivo .xlsx o .csv.'),
        };

        if (count($filas) > self::MAX_FILAS + 25) {
            throw new \RuntimeException('El archivo tiene demasiadas filas (máximo ' . number_format(self::MAX_FILAS) . '). Divídelo en varios archivos.');
        }

        [$indice, $mapa] = $this->encabezado($filas);

        $avisos = [];
        $aviso = function (string $texto) use (&$avisos) {
            $avisos[] = $texto;
        };

        $facturas = [];
        $leidas = 0;
        for ($r = $indice + 1; $r < count($filas); $r++) {
            $fila = [];
            foreach ($mapa as $col => $nombre) {
                $fila[$nombre] = trim((string) ($filas[$r][$col] ?? ''));
            }
            if (implode('', $fila) === '') {
                continue; // fila vacía
            }

            $numFila = $r + 1;
            $numero = $fila['factura_proveedor'] ?? '';
            if (stripos($numero, 'EJEMPLO') === 0) {
                continue; // fila de ejemplo de la plantilla
            }

            $nit = preg_replace('/\D/', '', $fila['nit'] ?? '');
            $codigo = $this->codigo($fila['cod_articulo'] ?? '');
            $unidades = $this->decimal($fila['unidades'] ?? '');
            $total = $this->decimal($fila['total_linea_sin_iva'] ?? '');

            $faltan = array_keys(array_filter([
                'nit' => $nit === '', 'factura_proveedor' => $numero === '', 'cod_articulo' => $codigo === '',
                'unidades' => $unidades === null, 'total_linea_sin_iva' => $total === null,
            ]));
            if ($faltan) {
                $aviso("Fila {$numFila}: falta o no es válido " . implode(', ', $faltan) . '; se omitió.');
                continue;
            }

            $leidas++;
            $llave = $nit . '|' . $numero;
            $facturas[$llave] ??= [
                'nit' => $nit, 'proveedor' => $fila['proveedor'] ?? '', 'numero' => $numero,
                'fecha' => null, 'subtotal' => null, 'subtotal_calculado' => false, 'lineas' => [],
            ];

            $f = &$facturas[$llave];
            $f['fecha'] ??= $this->fecha($fila['fecha_factura_proveedor'] ?? '');
            $f['subtotal'] ??= $this->decimal($fila['subtotal_factura'] ?? '');
            $f['proveedor'] = $f['proveedor'] ?: ($fila['proveedor'] ?? '');

            $articulo = $fila['articulo'] ?? '';
            $f['lineas'][] = [
                'cod_articulo'      => $codigo,
                'articulo'          => $articulo,
                'descripcion_linea' => ($fila['descripcion_linea'] ?? '') ?: $articulo,
                'unidad_medida'     => $fila['unidad_medida'] ?? '',
                'unidades'          => $unidades,
                'precio'            => $this->decimal($fila['precio_unitario_sin_iva'] ?? '') ?? 0.0,
                'dto'               => $this->decimal($fila['dto_pct'] ?? '') ?? 0.0,
                'iva'               => $this->decimal($fila['iva_pct'] ?? '') ?? 0.0,
                'total'             => $total,
            ];
            unset($f);
        }

        // facturas demasiado largas y subtotal faltante (se suma de las líneas)
        foreach ($facturas as $llave => &$f) {
            if (count($f['lineas']) > self::MAX_LINEAS_FACTURA) {
                $aviso("La factura {$f['numero']} tiene más de " . self::MAX_LINEAS_FACTURA . ' líneas; se omitió.');
                unset($facturas[$llave]);
                continue;
            }
            if ($f['subtotal'] === null) {
                $f['subtotal'] = round(array_sum(array_column($f['lineas'], 'total')), 2);
                $f['subtotal_calculado'] = true;
            }
        }
        unset($f);

        if (! $facturas) {
            throw new \RuntimeException('El archivo no tiene filas de facturas para conciliar.');
        }

        if (count($avisos) > self::MAX_AVISOS) {
            $resto = count($avisos) - self::MAX_AVISOS;
            $avisos = [...array_slice($avisos, 0, self::MAX_AVISOS), "…y {$resto} avisos más."];
        }

        return ['facturas' => array_values($facturas), 'avisos' => $avisos, 'filas' => $leidas];
    }

    /**
     * Ubica la fila de encabezados (dentro de las primeras 20) y devuelve [índice de la fila, mapa columna → nombre].
     *
     * @return array{0: int, 1: array<int, string>}
     */
    private function encabezado(array $filas): array
    {
        $obligatorias = array_column(array_filter(self::COLUMNAS, fn($c) => $c[1]), 0);
        $mejor = null;

        foreach (array_slice($filas, 0, 20, true) as $i => $fila) {
            $mapa = [];
            foreach ($fila as $col => $celda) {
                $nombre = trim(preg_replace('/[^a-z0-9]+/', '_', strtolower(Str::ascii((string) $celda))), '_');
                if ($nombre !== '' && ! in_array($nombre, $mapa, true)) {
                    $mapa[$col] = $nombre;
                }
            }
            $faltan = array_values(array_diff($obligatorias, $mapa));
            if (! $faltan) {
                return [$i, $mapa];
            }
            if ($mejor === null || count($faltan) < count($mejor)) {
                $mejor = $faltan;
            }
        }

        throw new \RuntimeException(
            'No encontré las columnas obligatorias (' . implode(', ', $mejor ?? $obligatorias)
            . '). Descarga la plantilla y usa sus encabezados.'
        );
    }

    // ───────────────────────── valores ─────────────────────────

    private function codigo(string $valor): string
    {
        $valor = preg_replace('/\.0+$/', '', trim($valor)); // Excel guarda 176 como "176" o "176.0"

        return preg_match('/^[\w\-]{1,20}$/u', $valor) ? $valor : '';
    }

    /** Número con punto o coma decimal, con o sin separador de miles. Null si no es un número. */
    private function decimal(string $valor): ?float
    {
        $valor = trim(str_replace(["\u{00A0}", ' ', '$'], '', $valor));
        if ($valor === '') {
            return null;
        }

        $coma = strrpos($valor, ',');
        $punto = strrpos($valor, '.');
        if ($coma === false && substr_count($valor, '.') > 1) {
            $valor = str_replace('.', '', $valor); // 1.234.567 → puntos de miles
        } elseif ($coma !== false && $punto !== false) {
            // el último separador es el decimal
            $valor = $coma > $punto ? str_replace(',', '.', str_replace('.', '', $valor)) : str_replace(',', '', $valor);
        } elseif ($coma !== false) {
            $valor = str_replace(',', '.', $valor);
        }

        return is_numeric($valor) ? (float) $valor : null;
    }

    /** Fecha como AAAA-MM-DD. Acepta número de serie de Excel, AAAA-MM-DD y DD/MM/AAAA. */
    private function fecha(string $valor): ?string
    {
        $valor = trim($valor);
        if ($valor === '') {
            return null;
        }

        if (preg_match('/^\d+(\.\d+)?$/', $valor) && (float) $valor > 20000 && (float) $valor < 100000) {
            return gmdate('Y-m-d', (int) (((float) $valor - 25569) * 86400));
        }
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $valor, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return "{$m[1]}-{$m[2]}-{$m[3]}";
        }
        if (preg_match('#^(\d{1,2})[/-](\d{1,2})[/-](\d{4})#', $valor, $m) && checkdate((int) $m[2], (int) $m[1], (int) $m[3])) {
            return sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]);
        }

        return null;
    }

    // ───────────────────────── archivos ─────────────────────────

    private function exigirZip(): void
    {
        if (! class_exists(\ZipArchive::class)) {
            throw new \RuntimeException('El servidor no tiene habilitada la extensión zip de PHP, necesaria para los archivos .xlsx.');
        }
    }

    /** @return array<int, array<int, string>> filas, cada una con sus celdas por índice de columna */
    private function filasCsv(string $ruta): array
    {
        $contenido = (string) file_get_contents($ruta);
        $contenido = ltrim($contenido, "\xEF\xBB\xBF");
        if (! mb_check_encoding($contenido, 'UTF-8')) {
            $contenido = mb_convert_encoding($contenido, 'UTF-8', 'Windows-1252');
        }

        $primera = strtok($contenido, "\n") ?: '';
        $separador = ';';
        foreach ([',', "\t"] as $candidato) {
            if (substr_count($primera, $candidato) > substr_count($primera, $separador)) {
                $separador = $candidato;
            }
        }

        $flujo = fopen('php://memory', 'r+');
        fwrite($flujo, $contenido);
        rewind($flujo);

        $filas = [];
        while (($fila = fgetcsv($flujo, 0, $separador)) !== false) {
            $filas[] = array_map(fn($v) => (string) $v, $fila);
        }
        fclose($flujo);

        return $filas;
    }

    /** @return array<int, array<int, string>> */
    private function filasXlsx(string $ruta): array
    {
        $this->exigirZip();

        $zip = new \ZipArchive();
        if ($zip->open($ruta) !== true) {
            throw new \RuntimeException('No se pudo abrir el archivo: ¿es un .xlsx válido?');
        }

        try {
            $leer = function (string $parte) use ($zip): ?\SimpleXMLElement {
                $stat = $zip->statName($parte);
                if ($stat === false) {
                    return null;
                }
                if ($stat['size'] > 30 * 1024 * 1024) {
                    throw new \RuntimeException('El archivo es demasiado grande para leerlo.');
                }

                $xml = simplexml_load_string($zip->getFromName($parte), \SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);

                return $xml ?: null;
            };

            $libro = $leer('xl/workbook.xml');
            $rels = $leer('xl/_rels/workbook.xml.rels');
            if (! $libro || ! $rels) {
                throw new \RuntimeException('El archivo no parece un Excel (.xlsx) válido.');
            }

            // destino de cada hoja
            $destinos = [];
            foreach ($rels->Relationship as $rel) {
                $destinos[(string) $rel['Id']] = ltrim((string) $rel['Target'], '/');
            }

            // hoja "Lineas" si existe; si no, la primera
            $elegida = null;
            foreach ($libro->sheets->sheet as $hoja) {
                $rid = (string) $hoja->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'];
                $objetivo = $destinos[$rid] ?? null;
                if ($objetivo === null) {
                    continue;
                }
                $elegida ??= $objetivo;
                if (strtolower((string) $hoja['name']) === 'lineas') {
                    $elegida = $objetivo;
                    break;
                }
            }
            if ($elegida === null) {
                throw new \RuntimeException('El Excel no tiene hojas.');
            }
            $parte = str_starts_with($elegida, 'xl/') ? $elegida : 'xl/' . $elegida;

            // textos compartidos
            $compartidos = [];
            $sst = $leer('xl/sharedStrings.xml');
            if ($sst) {
                foreach ($sst->si as $si) {
                    $texto = '';
                    foreach ($si->xpath('.//*[local-name()="t"]') as $t) {
                        $texto .= (string) $t;
                    }
                    $compartidos[] = $texto;
                }
            }

            $hoja = $leer($parte);
            if (! $hoja) {
                throw new \RuntimeException('No se pudo leer la hoja del Excel.');
            }

            $filas = [];
            foreach ($hoja->sheetData->row as $row) {
                $celdas = [];
                foreach ($row->c as $c) {
                    $col = $this->indiceColumna((string) $c['r']);
                    $tipo = (string) $c['t'];
                    $valor = match ($tipo) {
                        's'         => $compartidos[(int) $c->v] ?? '',
                        'inlineStr' => implode('', array_map('strval', $c->xpath('.//*[local-name()="t"]') ?: [])),
                        'e'         => '',
                        default     => (string) $c->v,
                    };
                    $celdas[$col] = $valor;
                }
                if ($celdas) {
                    $ancho = max(array_keys($celdas)) + 1;
                    $fila = [];
                    for ($i = 0; $i < $ancho; $i++) {
                        $fila[$i] = $celdas[$i] ?? '';
                    }
                    $filas[(int) $row['r'] - 1] = $fila;
                }
            }

            // se conservan las posiciones de fila para reportar bien el número de fila del archivo
            $maximo = $filas ? max(array_keys($filas)) : -1;
            $completo = [];
            for ($i = 0; $i <= $maximo; $i++) {
                $completo[$i] = $filas[$i] ?? [];
            }

            return $completo;
        } finally {
            $zip->close();
        }
    }

    private function indiceColumna(string $ref): int
    {
        preg_match('/^[A-Z]+/', $ref, $m);
        $n = 0;
        foreach (str_split($m[0] ?? 'A') as $letra) {
            $n = $n * 26 + (ord($letra) - 64);
        }

        return $n - 1;
    }
}
