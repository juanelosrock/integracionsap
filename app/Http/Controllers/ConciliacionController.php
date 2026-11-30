<?php

namespace App\Http\Controllers;

use App\Models\Item;
use App\Models\ItemReferencia;
use App\Models\Proveedor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Lee la factura electrónica (XML del correo) y permite relacionar cada línea
 * del proveedor con el item equivalente en Items SAP.
 */
class ConciliacionController extends Controller
{
    public function index(): View
    {
        $proveedores = Proveedor::where('is_active', true)->orderBy('nombre')->get(['id', 'nombre', 'nit']);

        return view('conciliacion.index', compact('proveedores'));
    }

    public function buscar(Request $request): JsonResponse
    {
        $request->validate([
            'factura' => ['required', 'string', 'max:100', 'regex:/^[\w\-\. ]+$/u'],
        ]);

        // Reutiliza la lectura de Gmail + ZIP + XML
        $respuesta = app(GmailController::class)->buscar($request);
        $data      = $respuesta->getData(true);

        if ($respuesta->getStatusCode() !== 200 || isset($data['error'])) {
            return response()->json(['error' => $data['error'] ?? 'No se pudo consultar Gmail.'], 500);
        }

        $correo  = $data['correos'][0] ?? null;
        $factura = $data['archivos_zip']['factura'] ?? null;

        if (! $correo) {
            return response()->json(['factura' => $data['factura'], 'total' => 0]);
        }

        if (! $factura || isset($factura['error'])) {
            return response()->json([
                'factura' => $data['factura'],
                'total'   => $data['total'],
                'correo'  => $correo,
                'error'   => $factura['error'] ?? 'El correo no trae un ZIP con la factura XML.',
            ]);
        }

        $proveedor = $this->proveedorPorNit($factura['nit_proveedor'] ?? '');

        $productos = $this->adjuntarRelaciones($factura['productos'] ?? [], $proveedor);

        return response()->json([
            'factura'   => $data['factura'],
            'total'     => $data['total'],
            'correo'    => $correo,
            'datos'     => [
                'nit_proveedor'    => $factura['nit_proveedor'] ?? '',
                'nombre_proveedor' => $factura['nombre_proveedor'] ?? '',
                'proveedor'        => $proveedor?->only(['id', 'nombre', 'nit']),
                'productos'        => $productos,
            ],
        ]);
    }

    /**
     * Productos de la factura ya relacionados para el proveedor (si se cambia
     * manualmente de proveedor en pantalla).
     */
    public function relaciones(Request $request): JsonResponse
    {
        $data = $request->validate([
            'proveedor_id' => ['required', 'exists:proveedores,id'],
            'codigos'      => ['required', 'array'],
            'codigos.*'    => ['nullable', 'string', 'max:100'],
        ]);

        $proveedor = Proveedor::find($data['proveedor_id']);
        $productos = collect($data['codigos'])->map(fn($c) => ['codigo' => (string) $c])->all();

        return response()->json(
            collect($this->adjuntarRelaciones($productos, $proveedor))->pluck('relacion', 'codigo')
        );
    }

    public function guardar(Request $request): JsonResponse
    {
        $data = $request->validate([
            'proveedor_id'      => ['required', 'exists:proveedores,id'],
            'referencia'        => ['required', 'string', 'max:100'],
            'item_id'           => ['required', 'integer'],
            'unidad_proveedor'  => ['nullable', 'string', 'max:20'],
            'factor_conversion' => ['required', 'numeric', 'gt:0', 'max:99999999'],
            'precio_unitario'   => ['nullable', 'numeric', 'min:0', 'max:999999999999'],
        ]);

        $item = Item::find($data['item_id']);
        if (! $item) {
            return response()->json(['error' => 'El item seleccionado no existe en Items SAP.'], 422);
        }

        $referencia = trim($data['referencia']);
        $actual     = ItemReferencia::equivalente((int) $data['proveedor_id'], $referencia);

        // Llave compuesta proveedor + item: no puede repetirse con otra referencia
        $conflicto = ItemReferencia::where('proveedor_id', $data['proveedor_id'])
            ->where('item_id', $item->ID)
            ->when($actual, fn($q) => $q->where('id', '!=', $actual->id))
            ->first();

        if ($conflicto) {
            return response()->json([
                'error' => "Este proveedor ya tiene el item {$item->codarticulo} relacionado con la referencia {$conflicto->referencia}.",
            ], 422);
        }

        $valores = [
            'item_id'           => $item->ID,
            'unidad_proveedor'  => $data['unidad_proveedor'] ?? null,
            'factor_conversion' => $data['factor_conversion'],
            'precio_unitario'   => $data['precio_unitario'] ?? null,
        ];

        $relacion = $actual
            ? tap($actual)->update($valores)
            : ItemReferencia::create($valores + [
                'proveedor_id' => $data['proveedor_id'],
                'referencia'   => $referencia,
            ]);

        return response()->json(['relacion' => $this->formatear($relacion, $item)]);
    }

    public function eliminar(ItemReferencia $referencia): JsonResponse
    {
        $referencia->delete();

        return response()->json(['ok' => true]);
    }

    // ── Auxiliares ──────────────────────────────────────────────────────

    /**
     * Ubica al proveedor por NIT, ignorando puntos, guiones y dígito de verificación.
     */
    private function proveedorPorNit(string $nit): ?Proveedor
    {
        $nit = preg_replace('/\D/', '', $nit);
        if ($nit === '') {
            return null;
        }

        return Proveedor::get()->first(function (Proveedor $p) use ($nit) {
            $pn = preg_replace('/\D/', '', (string) $p->nit);
            if ($pn === '') {
                return false;
            }

            return $pn === $nit
                || (strlen($nit) === strlen($pn) + 1 && str_starts_with($nit, $pn))
                || (strlen($pn) === strlen($nit) + 1 && str_starts_with($pn, $nit));
        });
    }

    /**
     * Agrega a cada producto de la factura su relación existente (o null).
     */
    private function adjuntarRelaciones(array $productos, ?Proveedor $proveedor): array
    {
        if (! $proveedor) {
            return array_map(fn($p) => $p + ['relacion' => null], $productos);
        }

        $codigos = collect($productos)->pluck('codigo')->map(fn($c) => trim((string) $c))->filter()->unique();

        $relaciones = ItemReferencia::where('proveedor_id', $proveedor->id)
            ->whereIn('referencia', $codigos)
            ->get()
            ->keyBy('referencia');

        $items = Item::whereIn('ID', $relaciones->pluck('item_id'))->get()->keyBy('ID');

        return array_map(function ($p) use ($relaciones, $items) {
            $rel = $relaciones->get(trim((string) ($p['codigo'] ?? '')));

            return $p + [
                'relacion' => $rel ? $this->formatear($rel, $items->get($rel->item_id)) : null,
            ];
        }, $productos);
    }

    private function formatear(ItemReferencia $rel, ?Item $item): array
    {
        return [
            'id'                => $rel->id,
            'item_id'           => (int) $rel->item_id,
            'item_codigo'       => $item ? trim($item->codarticulo) : null,
            'item_descripcion'  => $item ? trim($item->descripcion) : null,
            'item_unidad'       => $item ? trim($item->unidadmedida) : null,
            'unidad_proveedor'  => $rel->unidad_proveedor,
            'factor_conversion' => (float) $rel->factor_conversion,
            'precio_unitario'   => $rel->precio_unitario !== null ? (float) $rel->precio_unitario : null,
        ];
    }
}
