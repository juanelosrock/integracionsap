<?php

namespace Tests\Support;

use App\Models\Documento;
use App\Models\DocumentoItem;
use App\Models\Proveedor;

/** Documentos de prueba ya integrados en SAP, para las pruebas de diferencias. */
trait CreaDocumentos
{
    /**
     * Documento original con pedido de compra ya creado y, si se pide, el ingreso registrado.
     *
     * @param array<int, array{0: float, 1: float|null}> $lineas [cantidad, recibido] de cada línea
     */
    private function origen(array $lineas, bool $ingresoRegistrado = true): Documento
    {
        $proveedor = Proveedor::firstOrCreate(['codigo_sap' => '100'], ['nombre' => 'POSTOBON']);

        $origen = Documento::create([
            'fecha' => '2026-12-09', 'proveedor_id' => $proveedor->id, 'codigo_tienda' => 'S20G',
            'nombre_tienda' => 'Tienda', 'estado' => 'enviado', 'observaciones' => 'Pedido del embed',
            'sap_http_code' => 201,
            'sap_respuesta' => ['PurchaseOrder' => '4500047254', '_PurchaseOrderItem' => collect($lineas)->keys()->map(fn($i) => [
                'PurchaseOrderItem' => (string) (($i + 1) * 10), 'Material' => 'MAT' . ($i + 1), 'Plant' => 'S026',
                'StorageLocation' => 'SWAG', 'PurchaseOrderQuantityUnit' => 'UN',
            ])->all()],
        ]);

        foreach ($lineas as $i => [$cantidad, $recibido]) {
            DocumentoItem::create([
                'documento_id' => $origen->id, 'item_id' => $i + 1, 'codarticulo' => 'COD' . ($i + 1),
                'descripcion' => 'Producto ' . ($i + 1), 'unidadmedida' => 'UN',
                'cantidad' => $cantidad, 'recibido' => $recibido,
            ]);
        }

        if ($ingresoRegistrado) {
            $origen->update(['mm_documento' => '5000000001', 'mm_anio' => '2026', 'mm_http_code' => 201, 'mm_respuesta' => ['d' => []], 'mm_enviado_at' => now()]);
        }

        return $origen->fresh();
    }
}
