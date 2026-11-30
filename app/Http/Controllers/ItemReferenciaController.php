<?php

namespace App\Http\Controllers;

use App\Models\Item;
use App\Models\ItemReferencia;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class ItemReferenciaController extends Controller
{
    public function store(Request $request, Item $item): RedirectResponse
    {
        $data = $request->validate([
            'proveedor_id' => ['required', 'exists:proveedores,id'],
            'referencia'   => ['required', 'string', 'max:100'],
        ]);

        $referencia = trim($data['referencia']);

        $existente = ItemReferencia::equivalente((int) $data['proveedor_id'], $referencia);

        if ($existente) {
            $mismo = (int) $existente->item_id === (int) $item->ID;
            $msg   = $mismo
                ? 'Esa referencia ya está asociada a este item para ese proveedor.'
                : 'Esa referencia de este proveedor ya equivale a otro item (ID ' . $existente->item_id . ').';

            return back()->withInput()->withErrors(['referencia' => $msg]);
        }

        ItemReferencia::create([
            'item_id'      => $item->ID,
            'proveedor_id' => $data['proveedor_id'],
            'referencia'   => $referencia,
        ]);

        return back()->with('success', 'Referencia de proveedor agregada.');
    }

    public function destroy(Item $item, ItemReferencia $referencia): RedirectResponse
    {
        abort_unless((int) $referencia->item_id === (int) $item->ID, 404);

        $referencia->delete();

        return back()->with('success', 'Referencia de proveedor eliminada.');
    }
}
