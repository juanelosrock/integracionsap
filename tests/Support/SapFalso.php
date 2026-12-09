<?php

namespace Tests\Support;

use App\Models\Documento;
use App\Services\SapService;

/**
 * SAP simulado para las pruebas: acepta o rechaza cada paso y anota lo que recibió.
 * El ingreso se arma con la lógica real (construirPayloadIngreso), así las pruebas
 * verifican posiciones y cantidades sin llamar a SAP.
 */
class SapFalso extends SapService
{
    public bool $pedidoOk = true;
    public bool $ingresoOk = true;

    /** @var array<int, string> números de los documentos a los que se les envió pedido */
    public array $pedidos = [];

    /** @var array<string, array> JSON de ingreso por número de documento */
    public array $ingresos = [];

    public function enviarOrdenCompra(Documento $documento): array
    {
        $documento->loadMissing('items');
        $this->pedidos[] = $documento->numero;

        // como el servicio real: el JSON se guarda como evidencia antes de enviarlo
        $documento->update(['sap_payload' => ['PurchaseOrderType' => 'NB', 'lineas' => $documento->items->count()]]);

        if (! $this->pedidoOk) {
            return [
                'http_code'  => 400,
                'success'    => false,
                'response'   => ['error' => ['code' => 'MEPO/000', 'message' => 'Purchase order still contains faulty items']],
                'enviado_at' => now(),
            ];
        }

        $posiciones = $documento->items->sortBy('id')->values()->map(fn($item, $i) => [
            'PurchaseOrderItem'         => (string) (($i + 1) * 10),
            'Material'                  => 'MAT' . $item->item_id,
            'Plant'                     => 'S026',
            'StorageLocation'           => 'SWAG',
            'PurchaseOrderQuantityUnit' => 'UN',
            'OrderQuantity'             => (float) $item->cantidad,
        ])->all();

        return [
            'http_code'  => 201,
            'success'    => true,
            'response'   => ['PurchaseOrder' => '45000' . (90000 + count($this->pedidos)), '_PurchaseOrderItem' => $posiciones],
            'enviado_at' => now(),
        ];
    }

    public function registrarIngreso(Documento $documento): array
    {
        $documento->refresh()->load('items');

        if ($documento->ingresoRegistrado()) {
            return ['success' => true, 'omitido' => true, 'mensaje' => 'El ingreso de mercancía ya estaba registrado en SAP.'];
        }

        $this->ingresos[$documento->numero] = $this->construirPayloadIngreso($documento);

        if (! $this->ingresoOk) {
            $documento->update(['mm_http_code' => 400, 'mm_respuesta' => ['error' => ['code' => 'ME/390']], 'mm_enviado_at' => now()]);

            return ['success' => false, 'omitido' => false, 'mensaje' => 'ME/390 pedido sin liberar'];
        }

        $documento->update([
            'mm_documento' => '5000000' . (100 + count($this->ingresos)), 'mm_anio' => '2026',
            'mm_http_code' => 201, 'mm_respuesta' => ['d' => []], 'mm_enviado_at' => now(),
        ]);

        return ['success' => true, 'omitido' => false, 'mensaje' => 'Ingreso registrado'];
    }
}
