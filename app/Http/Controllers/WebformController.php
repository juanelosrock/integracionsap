<?php

namespace App\Http\Controllers;

use App\Models\Documento;
use App\Models\DocumentoItem;
use App\Models\Item;
use App\Models\Proveedor;
use App\Services\DiferenciasService;
use App\Services\SapService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

use function Illuminate\Support\defer;

class WebformController extends Controller
{
    public function show(Request $request): View
    {
        $request->validate([
            'codigo_tienda' => ['required', 'string', 'max:50'],
            'nombre_tienda' => ['required', 'string', 'max:150'],
        ]);

        $proveedores   = Proveedor::where('is_active', true)->orderBy('nombre')->get();
        $codigoTienda  = $request->input('codigo_tienda');
        $nombreTienda  = $request->input('nombre_tienda');

        return view('webform.pedido', compact('proveedores', 'codigoTienda', 'nombreTienda'));
    }

    public function store(Request $request)
    {
        $request->validate([
            'fecha'          => ['required', 'date'],
            'proveedor_id'   => ['required', 'exists:proveedores,id'],
            'codigo_tienda'  => ['required', 'string', 'max:50'],
            'nombre_tienda'  => ['required', 'string', 'max:150'],
            'observaciones'  => ['nullable', 'string', 'max:1000'],
            'items'          => ['required', 'array'],
            'items.*.item_id'  => ['required', 'integer'],
            'items.*.cantidad' => ['required', 'numeric', 'min:0'],
            'items.*.recibido' => ['nullable', 'numeric', 'min:0'],
        ]);

        $itemsValidos = collect($request->items)
            ->filter(fn($line) => isset($line['cantidad']) && (float)$line['cantidad'] > 0)
            ->values();

        if ($itemsValidos->isEmpty()) {
            return back()->withInput()
                ->withErrors(['items' => 'Debes ingresar cantidad mayor a 0 en al menos un producto.']);
        }

        $documento = Documento::create([
            'fecha'         => $request->fecha,
            'proveedor_id'  => $request->proveedor_id,
            'codigo_tienda' => $request->codigo_tienda,
            'nombre_tienda' => $request->nombre_tienda,
            'observaciones' => $request->observaciones,
            'estado'        => 'borrador',
            'created_by'    => null,
        ]);

        foreach ($itemsValidos as $line) {
            $item = Item::find($line['item_id']);
            if (!$item) continue;

            DocumentoItem::create([
                'documento_id' => $documento->id,
                'item_id'      => $item->ID,
                'codarticulo'  => trim($item->codarticulo),
                'descripcion'  => trim($item->descripcion),
                'unidadmedida' => trim($item->unidadmedida),
                'cantidad'     => (float)$line['cantidad'],
                'recibido'     => isset($line['recibido']) ? (float)$line['recibido'] : null,
            ]);
        }

        // Enviar a SAP y guardar respuesta
        $sapExito   = false;
        $sapMensaje = null;
        try {
            $sap       = app(SapService::class);
            $resultado = $sap->enviarOrdenCompra($documento);
            $sapExito  = $resultado['success'];

            $documento->update([
                'estado'         => $sapExito ? 'enviado' : 'borrador',
                'sap_http_code'  => $resultado['http_code'],
                'sap_respuesta'  => $resultado['response'],
                'sap_enviado_at' => $resultado['enviado_at'],
            ]);
        } catch (\Exception $e) {
            $sapMensaje = $e->getMessage();
            $documento->update([
                'sap_http_code'  => 0,
                'sap_respuesta'  => ['error' => $e->getMessage()],
                'sap_enviado_at' => now(),
            ]);
        }

        // Paso 2: ingreso de mercancía contra el pedido recién integrado. Si falla, el pedido
        // no se deshace: el documento queda con el ingreso pendiente y se reintenta desde la plataforma.
        $ingreso = null;
        if ($sapExito && config('sap.ingreso_automatico')) {
            try {
                $ingreso = app(SapService::class)->registrarIngreso($documento);
            } catch (\Throwable $e) {
                report($e);
                $ingreso = ['success' => false, 'omitido' => false, 'mensaje' => $e->getMessage()];
            }
        }

        // Diferencias entre cantidad y recibido: con el ingreso original ya registrado, se genera
        // el pedido y el ingreso de la diferencia. Corre DESPUÉS de responder al usuario, para que
        // la confirmación no espere otras dos llamadas a SAP; el resultado queda en el documento.
        $diferencia = null;
        if ($ingreso && $ingreso['success'] && config('sap.diferencia_automatica')) {
            $lineasDiferencia = app(DiferenciasService::class)->lineasConDiferencia($documento);

            if ($lineasDiferencia->isNotEmpty()) {
                $diferencia  = ['lineas' => $lineasDiferencia->count()];
                $documentoId = $documento->id;

                defer(function () use ($documentoId) {
                    try {
                        app(DiferenciasService::class)->procesar(Documento::findOrFail($documentoId));
                    } catch (\Throwable $e) {
                        report($e);
                    }
                });
            }
        }

        return view('webform.confirmacion', compact('documento', 'sapExito', 'sapMensaje', 'ingreso', 'diferencia'));
    }

    public function itemsProveedor(Proveedor $proveedor): JsonResponse
    {
        $items = $proveedor->items()->map(fn($item) => [
            'id'           => $item->ID,
            'codarticulo'  => trim($item->codarticulo),
            'descripcion'  => trim($item->descripcion),
            'unidadmedida' => trim($item->unidadmedida),
        ])->values();

        return response()->json($items);
    }
}
