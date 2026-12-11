<?php

namespace App\Services;

use Illuminate\Support\Str;

/**
 * Cruza las líneas de una factura electrónica (XML del correo) con las líneas con que ICG
 * registró esa misma factura, para saber a qué artículo de ICG equivale cada producto del
 * proveedor. Ninguna señal sola alcanza, así que se combinan: valor de la línea, cantidad,
 * precio, IVA y parecido del nombre.
 *
 * Líneas de ICG (arrays): cod_articulo, articulo, descripcion_linea, unidad_medida,
 *   unidades, precio, dto, iva, total.
 * Líneas del XML (arrays): codigo, descripcion, cantidad, unidad, precio, iva, total.
 */
class Conciliador
{
    /** Familias de unidad: el código del XML (UN/CEFACT) y la unidad de ICG se comparan por familia. */
    private const FAMILIA_UNIDAD = [
        'KGM' => 'peso', 'KG' => 'peso', 'GRM' => 'peso',
        '94' => 'unidad', 'EA' => 'unidad', 'ZZ' => 'unidad', 'NIU' => 'unidad', 'H87' => 'unidad', 'UN' => 'unidad', 'UND' => 'unidad',
        'LTR' => 'litro', 'LT' => 'litro',
    ];

    // ───────────────────────── utilidades ─────────────────────────

    /** Mayúsculas, sin espacios ni guiones y sin ceros a la izquierda del consecutivo. */
    public static function normNumero(string $s): string
    {
        $s = preg_replace('/[^A-Z0-9]/', '', strtoupper($s));

        return preg_replace('/^([A-Z]*)0+(\d)/', '$1$2', $s);
    }

    public static function normTexto(string $s): string
    {
        $s = strtolower(Str::ascii($s));

        return trim(preg_replace('/\s+/', ' ', preg_replace('/[^a-z0-9 ]/', ' ', $s)));
    }

    public static function similitud(string $a, string $b): float
    {
        $a = self::normTexto($a);
        $b = self::normTexto($b);
        if ($a === '' || $b === '') {
            return 0.0;
        }

        similar_text($a, $b, $porcentaje);

        $ta = array_unique(explode(' ', $a));
        $tb = array_unique(explode(' ', $b));
        $jaccard = count(array_intersect($ta, $tb)) / count(array_unique(array_merge($ta, $tb)));

        return max($porcentaje / 100, $jaccard);
    }

    private static function cerca(float $a, float $b, float $rel = 0.002, float $absoluto = 1.0): bool
    {
        return abs($a - $b) <= max($absoluto, $rel * abs($b));
    }

    /** Líneas que ICG agrega solas (p. ej. "AJUSTE AL PESO"): no son producto de la factura. */
    public static function esAjuste(array $g): bool
    {
        return str_starts_with(self::normTexto((string) ($g['articulo'] ?? '')), 'ajuste');
    }

    // ───────────────────────── cabecera ─────────────────────────

    /**
     * Compara la cabecera del XML con la de ICG. Cada llave es true/false, o null si el dato
     * no vino en el archivo y no se puede comprobar.
     *
     * ICG: nit, numero, fecha (Y-m-d|null), subtotal (float|null), lineas (array).
     * XML: lo que devuelve FacturaXml::parsear().
     *
     * @return array{nit: bool, numero: bool, fecha: ?bool, subtotal: ?bool, n_lineas: bool}
     */
    public function validarCabecera(array $icg, array $xml): array
    {
        $nitIcg = preg_replace('/\D/', '', (string) $icg['nit']);

        return [
            'nit'      => $xml['nit'] === $nitIcg || $xml['nit'] === $nitIcg . ($xml['dv'] ?? ''),
            'numero'   => self::normNumero($xml['numero']) === self::normNumero((string) $icg['numero']),
            'fecha'    => ! empty($icg['fecha']) ? $xml['fecha'] === $icg['fecha'] : null,
            'subtotal' => isset($icg['subtotal']) ? self::cerca($xml['subtotal'], (float) $icg['subtotal'], 0.001, 2.0) : null,
            'n_lineas' => count($xml['productos']) === count(array_filter($icg['lineas'], fn($g) => ! self::esAjuste($g))),
        ];
    }

    // ───────────────────────── líneas ─────────────────────────

    /** Evidencia de que la línea $x del XML es la línea $g de ICG. */
    private function puntuar(array $x, array $g): array
    {
        $totalOk = self::cerca($x['total'], $g['total']);
        $qtyOk   = abs($x['cantidad'] - $g['unidades']) < 1e-6;
        $netoIcg = $g['precio'] * (1 - $g['dto'] / 100);
        $priceOk = self::cerca($x['precio'], $g['precio'], 0.005, 0.5) || self::cerca($x['precio'], $netoIcg, 0.005, 0.5);
        $ivaOk   = abs($x['iva'] - $g['iva']) < 0.01;
        $sim     = max(
            self::similitud($x['descripcion'], $g['descripcion_linea']),
            self::similitud($x['descripcion'], $g['articulo'])
        );

        return [
            'score'    => 4 * (int) $totalOk + 2 * (int) $qtyOk + 2 * (int) $priceOk + (int) $ivaOk + 3 * $sim,
            'total_ok' => $totalOk,
            'qty_ok'   => $qtyOk,
            'price_ok' => $priceOk,
            'iva_ok'   => $ivaOk,
            'sim'      => round($sim, 2),
        ];
    }

    /** Si el valor casa pero la cantidad no: ¿discrepancia pequeña de digitación o conversión de unidad? */
    private function tipoDeCantidad(array $x, array $g): string
    {
        if (! $x['cantidad']) {
            return 'conversion';
        }

        $razon = $g['unidades'] / $x['cantidad'];
        $familiaXml = self::FAMILIA_UNIDAD[strtoupper($x['unidad'])] ?? null;
        $familiaIcg = self::FAMILIA_UNIDAD[strtoupper((string) $g['unidad_medida'])] ?? null;

        return $familiaXml === $familiaIcg && $razon >= 0.9 && $razon <= 1.1 ? 'diferencia_cantidad' : 'conversion';
    }

    /**
     * Cruza cada línea del XML con la de ICG que le corresponde.
     *
     * @param array<string, string> $priors código del proveedor → cod_articulo de ICG ya conocido
     *        (relaciones hechas a mano): desempatan cuando los números no bastan.
     *
     * @return array<int, array{xml: ?array, icg: ?array, tipo: string, confianza: ?string,
     *         factor: ?float, ev: ?array, empates: int, grupo: ?array}>
     */
    public function cruzar(array $lineasXml, array $lineasIcg, array $priors = []): array
    {
        $ajustes = $candidatas = [];
        foreach ($lineasIcg as $j => $g) {
            if (self::esAjuste($g)) {
                $ajustes[$j] = $g;
            } else {
                $candidatas[$j] = $g;
            }
        }

        $asignado = []; // i => [j, ev, grupo]
        $usadoG   = []; // j => true

        $bonus = fn(array $x, array $g): int => (($priors[$x['codigo']] ?? null) === (string) $g['cod_articulo']) ? 10 : 0;
        $libresX = fn(): array => array_values(array_filter(array_keys($lineasXml), fn($i) => ! isset($asignado[$i])));

        // Pasada 1: el valor de la línea casa (la señal más fuerte)
        $pares = [];
        foreach ($lineasXml as $i => $x) {
            foreach ($candidatas as $j => $g) {
                $ev = $this->puntuar($x, $g);
                $pares[] = [$ev['score'] + $bonus($x, $g), $i, $j, $ev];
            }
        }
        usort($pares, fn($a, $b) => $b[0] <=> $a[0]);
        foreach ($pares as [, $i, $j, $ev]) {
            if ($ev['total_ok'] && ! isset($asignado[$i]) && ! isset($usadoG[$j])) {
                $asignado[$i] = [$j, $ev, null];
                $usadoG[$j]   = true;
            }
        }

        // Pasada 2: varias líneas del XML que ICG registró como una sola (la suma de valores casa)
        $pendientesG = array_filter($candidatas, fn($g, $j) => ! isset($usadoG[$j]), ARRAY_FILTER_USE_BOTH);
        uasort($pendientesG, fn($a, $b) => $b['total'] <=> $a['total']);
        foreach ($pendientesG as $j => $g) {
            $libres = $libresX();
            if (count($libres) < 2 || count($libres) > 20) {
                continue;
            }

            $sim = [];
            foreach ($libres as $i) {
                $sim[$i] = max(
                    self::similitud($lineasXml[$i]['descripcion'], $g['descripcion_linea']),
                    self::similitud($lineasXml[$i]['descripcion'], $g['articulo'])
                );
            }

            $mejor = null;
            for ($tam = 2; $tam <= min(6, count($libres)); $tam++) {
                foreach ($this->combinaciones($libres, $tam) as $combo) {
                    $suma = array_sum(array_map(fn($i) => $lineasXml[$i]['total'], $combo));
                    if (! self::cerca($suma, $g['total'])) {
                        continue;
                    }

                    $promedio = array_sum(array_map(fn($i) => $sim[$i], $combo)) / count($combo);
                    $mismoCodigo = count(array_unique(array_map(fn($i) => $lineasXml[$i]['codigo'], $combo))) === 1;
                    if ($promedio >= 0.3 || $mismoCodigo) {
                        $puntaje = $promedio + ($mismoCodigo ? 0.5 : 0);
                        if ($mejor === null || $puntaje > $mejor[0]) {
                            $mejor = [$puntaje, $combo];
                        }
                    }
                }
                if ($mejor) {
                    break;
                }
            }

            if ($mejor) {
                foreach ($mejor[1] as $i) {
                    $asignado[$i] = [$j, $this->puntuar($lineasXml[$i], $g), $mejor[1]];
                }
                $usadoG[$j] = true;
            }
        }

        // Pasada 3: evidencia más débil (cantidad y precio, o solo la descripción)
        $pares3 = [];
        foreach ($libresX() as $i) {
            foreach ($candidatas as $j => $g) {
                if (! isset($usadoG[$j])) {
                    $ev = $this->puntuar($lineasXml[$i], $g);
                    $pares3[] = [$ev['score'], $i, $j, $ev];
                }
            }
        }
        usort($pares3, fn($a, $b) => $b[0] <=> $a[0]);
        foreach ($pares3 as [, $i, $j, $ev]) {
            if (isset($asignado[$i]) || isset($usadoG[$j])) {
                continue;
            }
            if (($ev['qty_ok'] && $ev['price_ok']) || $ev['sim'] >= 0.75) {
                $asignado[$i] = [$j, $ev, null];
                $usadoG[$j]   = true;
            }
        }

        // Armado del resultado
        $salida = [];
        foreach ($lineasXml as $i => $x) {
            if (! isset($asignado[$i])) {
                $salida[] = ['xml' => $x, 'icg' => null, 'tipo' => 'sin_match', 'confianza' => null, 'factor' => null, 'ev' => null, 'empates' => 0, 'grupo' => null];
                continue;
            }

            [$j, $ev, $grupo] = $asignado[$i];
            $g = $candidatas[$j];

            // otras líneas de ICG (de otro artículo) con casi la misma evidencia: la elección es ambigua
            $empates = 0;
            foreach ($candidatas as $jj => $gg) {
                if ($jj !== $j && (string) $gg['cod_articulo'] !== (string) $g['cod_articulo']
                    && abs($this->puntuar($x, $gg)['score'] - $ev['score']) < 0.5) {
                    $empates++;
                }
            }

            $factor = null;
            if ($grupo) {
                $sumaCant = array_sum(array_map(fn($k) => $lineasXml[$k]['cantidad'], $grupo));
                $tipo = 'agrupada';
                $confianza = 'media';
                $factor = $sumaCant ? round($g['unidades'] / $sumaCant, 6) : null;
            } elseif ($ev['total_ok'] && $ev['qty_ok']) {
                $tipo = 'exacto';
                $confianza = 'alta';
            } elseif ($ev['total_ok']) {
                $tipo = $this->tipoDeCantidad($x, $g);
                $confianza = 'media';
                $factor = $x['cantidad'] ? round($g['unidades'] / $x['cantidad'], 6) : null;
            } elseif ($ev['qty_ok'] && $ev['price_ok']) {
                $tipo = 'descuento_o_ajuste';
                $confianza = 'media';
            } else {
                $tipo = 'solo_descripcion';
                $confianza = 'baja';
            }
            if ($empates && $confianza === 'alta') {
                $confianza = 'media';
            }

            $salida[] = ['xml' => $x, 'icg' => $g, 'tipo' => $tipo, 'confianza' => $confianza, 'factor' => $factor,
                         'ev' => $ev, 'empates' => $empates, 'grupo' => $grupo ? array_values($grupo) : null];
        }

        foreach ($ajustes as $g) {
            $salida[] = ['xml' => null, 'icg' => $g, 'tipo' => 'ajuste_icg', 'confianza' => null, 'factor' => null, 'ev' => null, 'empates' => 0, 'grupo' => null];
        }

        return $salida;
    }

    /** @return \Generator<int, array<int, int>> combinaciones de $tam elementos de $elementos */
    private function combinaciones(array $elementos, int $tam, int $desde = 0, array $actual = []): \Generator
    {
        if (count($actual) === $tam) {
            yield $actual;

            return;
        }

        for ($k = $desde; $k < count($elementos); $k++) {
            yield from $this->combinaciones($elementos, $tam, $k + 1, [...$actual, $elementos[$k]]);
        }
    }
}
