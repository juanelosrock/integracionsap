<?php

namespace Tests\Feature;

use App\Models\Documento;
use App\Models\Proveedor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * El JSON que se envía a SAP en el ingreso de mercancía queda guardado en el documento
 * (columna mm_payload) como evidencia de cada intento.
 */
class IngresoPayloadTest extends TestCase
{
    use RefreshDatabase;

    public function test_el_documento_guarda_y_devuelve_el_json_enviado_en_el_ingreso(): void
    {
        $this->assertTrue(Schema::hasColumn('documentos', 'mm_payload'));

        $proveedor = Proveedor::create(['codigo_sap' => '100', 'nombre' => 'Proveedor de prueba']);
        $documento = Documento::create([
            'fecha'         => '2026-12-07',
            'proveedor_id'  => $proveedor->id,
            'codigo_tienda' => 'S20G',
            'nombre_tienda' => 'Tienda de prueba',
            'estado'        => 'borrador',
        ]);

        $this->assertNull($documento->fresh()->mm_payload);

        $payload = [
            'PostingDate'             => '2026-12-07T00:00:00',
            'GoodsMovementCode'       => '01',
            'ReferenceDocument'       => '4500047254',
            'to_MaterialDocumentItem' => ['results' => [
                ['PurchaseOrderItem' => '10', 'Material' => 'BE24217', 'QuantityInEntryUnit' => '48'],
            ]],
        ];

        $documento->update(['mm_payload' => $payload]);

        $this->assertSame($payload, $documento->fresh()->mm_payload);
    }
}
