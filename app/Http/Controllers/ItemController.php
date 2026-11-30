<?php

namespace App\Http\Controllers;

use App\Models\Item;
use App\Models\Proveedor;
use Illuminate\Http\Request;
use Illuminate\View\View;

class ItemController extends Controller
{
    public function index(Request $request): View
    {
        $query = Item::query();

        if ($search = $request->input('search')) {
            $query->where(function ($q) use ($search) {
                $q->where('codarticulo', 'like', "%{$search}%")
                  ->orWhere('descripcion', 'like', "%{$search}%")
                  ->orWhere('refproveedor', 'like', "%{$search}%")
                  ->orWhere('ref_sap', 'like', "%{$search}%");
            });
        }

        if ($sector = $request->input('sector')) {
            $query->where('sector_sap', $sector);
        }

        $items   = $query->orderBy('codarticulo')->paginate(20)->withQueryString();
        $sectores = Item::distinct()->orderBy('sector_sap')->pluck('sector_sap');

        return view('items.index', compact('items', 'sectores'));
    }

    /**
     * Búsqueda rápida (JSON) para el selector de items en la conciliación.
     */
    public function buscar(Request $request): \Illuminate\Http\JsonResponse
    {
        $q = trim((string) $request->input('q'));

        if (mb_strlen($q) < 2) {
            return response()->json([]);
        }

        $items = Item::where(function ($w) use ($q) {
                $w->where('codarticulo', 'like', "%{$q}%")
                  ->orWhere('descripcion', 'like', "%{$q}%")
                  ->orWhere('ref_sap', 'like', "%{$q}%")
                  ->orWhere('refproveedor', 'like', "%{$q}%");
            })
            ->orderBy('codarticulo')
            ->limit(15)
            ->get();

        return response()->json($items->map(fn($i) => [
            'ID'          => $i->ID,
            'codarticulo' => trim($i->codarticulo),
            'descripcion' => trim($i->descripcion),
            'unidadmedida'=> trim($i->unidadmedida),
            'ref_sap'     => trim((string) $i->ref_sap),
        ])->values());
    }

    public function show(Item $item): View
    {
        $referencias = $item->referenciasProveedor()->with('proveedor')->get()
            ->sortBy(fn($r) => $r->proveedor->nombre)->values();
        $proveedores = Proveedor::where('is_active', true)->orderBy('nombre')->get();

        return view('items.show', compact('item', 'referencias', 'proveedores'));
    }
}
