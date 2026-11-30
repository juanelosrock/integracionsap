<?php

namespace App\Services;

use App\Models\Item;
use App\Models\ItemReferencia;
use App\Models\Proveedor;

/**
 * Cruza los datos leídos del XML de una factura con la plataforma:
 * proveedor (por NIT) y equivalencia de cada línea con un item SAP.
 */
class FacturaRelaciones
{
    /**
     * Ubica al proveedor por NIT, ignorando puntos, guiones y dígito de verificación.
     */
    public function proveedorPorNit(string $nit): ?Proveedor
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
    public function adjuntarRelaciones(array $productos, ?Proveedor $proveedor): array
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

    public function formatear(ItemReferencia $rel, ?Item $item): array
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
