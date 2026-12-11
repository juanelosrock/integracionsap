<?php

namespace App\Services;

use App\Models\Item;
use App\Models\ItemReferencia;
use App\Models\Proveedor;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Concilia facturas de ICG contra las del correo y convierte los cruces en relaciones
 * proveedor → item SAP (item_referencias_proveedor).
 *
 * El código de artículo de ICG es el `codarticulo` de Items SAP, así que cada línea de ICG
 * resuelve directamente a un item de la plataforma.
 */
class ProcesadorConciliacion
{
    private const ORDEN_CONFIANZA = ['alta' => 0, 'media' => 1, 'baja' => 2];

    public function __construct(
        private GmailFacturas $gmail,
        private Conciliador $conciliador,
        private FacturaRelaciones $relaciones,
    ) {
    }

    // ───────────────────────── una factura ─────────────────────────

    /**
     * Busca la factura en el correo y la cruza con las líneas de ICG.
     *
     * @param array{nit: string, numero: string, fecha: ?string, subtotal: ?float, lineas: array} $icg
     */
    public function procesarFactura(array $icg): array
    {
        $proveedor = $this->relaciones->proveedorPorNit($icg['nit']);
        $base = [
            'numero'    => $icg['numero'],
            'proveedor' => $proveedor?->only(['id', 'nombre']),
            'lineas'    => [],
        ];

        $obtenida = $this->gmail->obtener($icg['numero']);
        if ($obtenida['estado'] !== 'ok') {
            return $base + ['estado' => $obtenida['estado'], 'mensaje' => $obtenida['mensaje'], 'fatal' => $obtenida['fatal']];
        }

        $xml = $obtenida['factura'];
        $cabecera = $this->conciliador->validarCabecera($icg, $xml);

        // Relaciones ya hechas del proveedor: sirven para desempatar y para no proponer lo que ya existe
        $existentes = $proveedor ? ItemReferencia::where('proveedor_id', $proveedor->id)->get() : collect();
        $itemsExistentes = $existentes->isEmpty()
            ? collect()
            : Item::whereIn('ID', $existentes->pluck('item_id'))->get()->keyBy('ID');

        $priors = [];
        foreach ($existentes as $e) {
            $codigo = trim((string) ($itemsExistentes->get($e->item_id)?->codarticulo ?? ''));
            if ($codigo !== '') {
                $priors[trim($e->referencia)] = $codigo;
            }
        }

        $cruce = $this->conciliador->cruzar($xml['productos'], $icg['lineas'], $priors);

        $codigosIcg = collect($cruce)->pluck('icg.cod_articulo')->filter()->map(fn($c) => (string) $c)->unique()->values();
        $items = $codigosIcg->isEmpty()
            ? collect()
            : Item::whereIn(DB::raw('TRIM(codarticulo)'), $codigosIcg->all())->get()->keyBy(fn($i) => trim($i->codarticulo));

        $lineas = [];
        foreach ($cruce as $k) {
            if (! $k['xml']) {
                continue; // líneas de ajuste que ICG agrega solas
            }

            $x = $k['xml'];
            $g = $k['icg'];
            $item = $g ? $items->get((string) $g['cod_articulo']) : null;
            $existente = $existentes->first(fn($e) => trim($e->referencia) === trim($x['codigo']));

            $accion = match (true) {
                $g === null      => 'sin_cruce',
                ! $proveedor     => 'sin_proveedor',
                $item === null   => 'sin_item',
                $existente !== null => (int) $existente->item_id === (int) $item->ID ? 'ya_relacionada' : 'distinta',
                default          => 'nueva',
            };

            $lineas[] = [
                'xml' => [
                    'linea' => $x['linea'], 'codigo' => $x['codigo'], 'descripcion' => $x['descripcion'],
                    'cantidad' => $x['cantidad'], 'unidad' => $x['unidad'], 'precio' => round($x['precio'], 2), 'total' => $x['total'],
                ],
                'icg' => $g ? [
                    'cod_articulo' => (string) $g['cod_articulo'], 'articulo' => $g['articulo'], 'unidades' => $g['unidades'],
                    'unidad_medida' => $g['unidad_medida'], 'total' => $g['total'],
                ] : null,
                'tipo'      => $k['tipo'],
                'confianza' => $k['confianza'],
                'factor'    => $k['factor'],
                'empates'   => $k['empates'],
                'item'      => $item ? [
                    'id' => (int) $item->ID, 'codigo' => trim($item->codarticulo),
                    'descripcion' => trim($item->descripcion), 'unidad' => trim((string) $item->unidadmedida),
                ] : null,
                'accion'    => $accion,
            ];
        }

        // array_merge (no "+"): la unión de arrays conservaría el 'lineas' vacío de $base
        return array_merge($base, [
            'estado'   => 'conciliada',
            'mensaje'  => $obtenida['aviso'],
            'fatal'    => false,
            'correo'   => $obtenida['correo'],
            'xml'      => ['numero' => $xml['numero'], 'fecha' => $xml['fecha'], 'subtotal' => $xml['subtotal'], 'nit' => $xml['nit']],
            'cabecera' => $cabecera,
            'lineas'   => $lineas,
        ]);
    }

    // ───────────────────────── propuestas ─────────────────────────

    /**
     * Junta las líneas cruzadas de todas las facturas en relaciones propuestas (una por proveedor +
     * código del proveedor), aplicando las reglas de la tabla de relaciones.
     *
     * @param array<int, array> $lineas cada una con: proveedor_id, proveedor, factura, codigo, descripcion,
     *        unidad, precio, item_id, item_codigo, item_descripcion, tipo, confianza, factor
     * @return array<int, array>
     */
    public function proponer(array $lineas): array
    {
        $grupos = collect($lineas)->groupBy(fn($l) => $l['proveedor_id'] . '|' . trim((string) $l['codigo']));

        $propuestas = [];
        foreach ($grupos as $clave => $ls) {
            $propuestas[] = $this->proponerGrupo((string) $clave, $ls);
        }

        $propuestas = $this->aplicarReglasDeLaTabla($propuestas);

        usort($propuestas, fn($a, $b) => [$a['proveedor'], $a['estado'] === 'nueva' ? 0 : 1, -$a['veces'], $a['codigo']]
            <=> [$b['proveedor'], $b['estado'] === 'nueva' ? 0 : 1, -$b['veces'], $b['codigo']]);

        return $propuestas;
    }

    private function proponerGrupo(string $clave, Collection $ls): array
    {
        $primera = $ls->first();
        $porItem = $ls->groupBy('item_id');
        $principal = $porItem->sortByDesc(fn($g) => $g->count())->first();
        $itemId = (int) $principal->first()['item_id'];

        // el peor nivel de confianza de las líneas manda
        $confianza = $ls->pluck('confianza')->sortByDesc(fn($c) => self::ORDEN_CONFIANZA[$c] ?? 2)->first() ?? 'baja';

        // factor de conversión: las líneas "exacto" cuentan como 1; solo conversión y agrupada traen su propio factor
        $factores = $ls->map(fn($l) => in_array($l['tipo'], ['conversion', 'agrupada'], true) && ! empty($l['factor']) ? (float) $l['factor'] : 1.0)->values();
        $mediana = $this->mediana($factores->all());
        $dispersion = $mediana > 0 ? ($factores->max() - $factores->min()) / $mediana : 1;

        $propuesta = [
            'clave'            => $clave,
            'proveedor_id'     => (int) $primera['proveedor_id'],
            'proveedor'        => $primera['proveedor'] ?? '',
            'codigo'           => trim((string) $primera['codigo']),
            'descripcion'      => $primera['descripcion'] ?? '',
            'unidad_proveedor' => $primera['unidad'] ?? null,
            'item_id'          => $itemId,
            'item_codigo'      => $principal->first()['item_codigo'] ?? '',
            'item_descripcion' => $principal->first()['item_descripcion'] ?? '',
            'veces'            => $ls->count(),
            'facturas'         => $ls->pluck('factura')->unique()->count(),
            'confianza'        => $confianza,
            'factor'           => round($mediana, 4),
            'precio'           => round((float) $ls->avg('precio'), 2),
            'estado'           => 'nueva',
            'motivo'           => null,
            'nota'             => null,
        ];

        if ($porItem->count() > 1) {
            $detalle = $porItem->map(fn($g) => $g->first()['item_codigo'] . ' ×' . $g->count())->implode(', ');

            return $this->marcar($propuesta, 'conflicto', "El código se cruzó con {$porItem->count()} artículos distintos ({$detalle}): no identifica un solo producto.");
        }

        if ($dispersion > 0.01) {
            $rango = round($factores->min(), 3) . ' a ' . round($factores->max(), 3);

            return $this->marcar($propuesta, 'conflicto', "El factor de conversión cambia entre facturas ({$rango}): no se puede fijar uno solo.");
        }

        if (abs($mediana - 1.0) > 0.005 && $ls->count() === 1) {
            $propuesta['nota'] = 'Conversión de unidad vista en una sola factura: confirma el factor antes de guardar.';
            $propuesta['confianza'] = $this->peor($confianza, 'media');
        }

        return $propuesta;
    }

    /**
     * Reglas de item_referencias_proveedor: una referencia equivale a un solo item, y un item solo
     * puede tener una referencia por proveedor. Lo que choque queda como conflicto, nunca se elige en silencio.
     */
    private function aplicarReglasDeLaTabla(array $propuestas): array
    {
        $existentes = ItemReferencia::whereIn('proveedor_id', array_unique(array_column($propuestas, 'proveedor_id')))->get();
        $itemsExistentes = $existentes->isEmpty()
            ? collect()
            : Item::whereIn('ID', $existentes->pluck('item_id'))->get()->keyBy('ID');

        // los códigos con más evidencia se atienden primero cuando dos compiten por el mismo item
        usort($propuestas, fn($a, $b) => [$a['estado'] === 'nueva' ? 0 : 1, -$a['veces']] <=> [$b['estado'] === 'nueva' ? 0 : 1, -$b['veces']]);

        $reclamados = []; // proveedor|item => código que ya lo reclamó en este lote
        foreach ($propuestas as &$p) {
            if ($p['estado'] !== 'nueva') {
                continue;
            }

            $propia = $existentes->first(fn($e) => (int) $e->proveedor_id === $p['proveedor_id'] && trim($e->referencia) === $p['codigo']);
            if ($propia) {
                if ((int) $propia->item_id === $p['item_id']) {
                    $p = $this->marcar($p, 'ya_existe', 'Ya está relacionada.');
                } else {
                    $otro = $itemsExistentes->get($propia->item_id);
                    $p = $this->marcar($p, 'conflicto', 'Ya está relacionada con otro item (' . ($otro ? trim($otro->codarticulo) . ' ' . trim($otro->descripcion) : 'ID ' . $propia->item_id) . '). Cámbiala a mano si no es correcta.');
                }
                continue;
            }

            $ocupante = $existentes->first(fn($e) => (int) $e->proveedor_id === $p['proveedor_id'] && (int) $e->item_id === $p['item_id']);
            if ($ocupante) {
                $p = $this->marcar($p, 'conflicto', "Este proveedor ya tiene el item {$p['item_codigo']} relacionado con la referencia {$ocupante->referencia}: un item solo puede tener una referencia por proveedor.");
                continue;
            }

            $llave = $p['proveedor_id'] . '|' . $p['item_id'];
            if (isset($reclamados[$llave])) {
                $p = $this->marcar($p, 'conflicto', "El código {$reclamados[$llave]} de este mismo archivo ya propone el item {$p['item_codigo']}: un item solo puede tener una referencia por proveedor.");
                continue;
            }
            $reclamados[$llave] = $p['codigo'];
        }
        unset($p);

        foreach ($propuestas as &$p) {
            $p['seleccionable'] = $p['estado'] === 'nueva';
            // se preselecciona solo lo que no deja dudas
            $p['seleccionada'] = $p['seleccionable'] && $p['confianza'] === 'alta' && $p['nota'] === null;
        }
        unset($p);

        return $propuestas;
    }

    // ───────────────────────── guardar ─────────────────────────

    /**
     * Guarda las relaciones elegidas. Cada una se vuelve a validar contra la base: lo que
     * mande el navegador no se da por bueno.
     *
     * @param array<int, array{proveedor_id: int, codigo: string, item_id: int, unidad_proveedor: ?string, factor: float, precio: ?float}> $filas
     * @return array{guardadas: int, omitidas: array<int, array{codigo: string, motivo: string}>}
     */
    public function aplicar(array $filas): array
    {
        $proveedores = Proveedor::whereIn('id', array_unique(array_column($filas, 'proveedor_id')))->pluck('id')->flip();
        $items = Item::whereIn('ID', array_unique(array_column($filas, 'item_id')))->get()->keyBy('ID');

        $guardadas = 0;
        $omitidas = [];

        foreach ($filas as $f) {
            $codigo = trim((string) $f['codigo']);
            $omitir = function (string $motivo) use (&$omitidas, $codigo) {
                $omitidas[] = ['codigo' => $codigo, 'motivo' => $motivo];
            };

            $item = $items->get($f['item_id']);
            if (! $proveedores->has($f['proveedor_id'])) {
                $omitir('El proveedor no existe en la plataforma.');
                continue;
            }
            if (! $item) {
                $omitir('El item no existe en Items SAP.');
                continue;
            }
            if (ItemReferencia::equivalente((int) $f['proveedor_id'], $codigo)) {
                $omitir('Esa referencia ya está relacionada.');
                continue;
            }
            $ocupante = ItemReferencia::where('proveedor_id', $f['proveedor_id'])->where('item_id', $item->ID)->first();
            if ($ocupante) {
                $omitir("El item {$item->codarticulo} ya tiene la referencia {$ocupante->referencia} para este proveedor.");
                continue;
            }

            try {
                ItemReferencia::create([
                    'proveedor_id'      => $f['proveedor_id'],
                    'referencia'        => $codigo,
                    'item_id'           => $item->ID,
                    'unidad_proveedor'  => $f['unidad_proveedor'] ?? null,
                    'factor_conversion' => $f['factor'],
                    'precio_unitario'   => $f['precio'] ?? null,
                ]);
                $guardadas++;
            } catch (QueryException $e) {
                $omitir('No se pudo guardar (ya existía una relación igual).');
            }
        }

        return ['guardadas' => $guardadas, 'omitidas' => $omitidas];
    }

    // ───────────────────────── utilidades ─────────────────────────

    private function marcar(array $propuesta, string $estado, string $motivo): array
    {
        return ['estado' => $estado, 'motivo' => $motivo] + $propuesta;
    }

    private function peor(string $a, string $b): string
    {
        return (self::ORDEN_CONFIANZA[$a] ?? 2) >= (self::ORDEN_CONFIANZA[$b] ?? 2) ? $a : $b;
    }

    /** @param array<int, float> $valores */
    private function mediana(array $valores): float
    {
        sort($valores);
        $n = count($valores);
        if ($n === 0) {
            return 1.0;
        }

        return $n % 2 ? $valores[intdiv($n, 2)] : ($valores[$n / 2 - 1] + $valores[$n / 2]) / 2;
    }
}
