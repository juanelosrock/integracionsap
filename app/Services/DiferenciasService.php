<?php

namespace App\Services;

use App\Models\Documento;
use App\Models\DocumentoItem;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Diferencias entre la cantidad pedida y lo realmente recibido.
 *
 * Cuando en un documento alguna línea tiene recibido distinto de cantidad (sobre o falte),
 * se crea un documento de diferencia con solo esas líneas, por el valor absoluto de la
 * diferencia, y se le hace el mismo recorrido que al original: pedido de compra (paso 1) e
 * ingreso de mercancía (paso 2). El documento de diferencia apunta al original y cada línea a
 * la línea de la que sale, y ambos guardan lo enviado y lo respondido por SAP: esa es la traza.
 *
 * El proceso es idempotente y reanudable: si un paso falla, volver a llamarlo continúa desde
 * ese paso sin repetir los anteriores ni crear un segundo documento de diferencia.
 */
class DiferenciasService
{
    public function __construct(private SapService $sap)
    {
    }

    /**
     * Líneas del documento con diferencia (recibido - cantidad distinto de 0).
     * Una línea sin "recibido" informado no cuenta como diferencia.
     *
     * @return Collection<int, array{item: DocumentoItem, diferencia: float}>
     */
    public function lineasConDiferencia(Documento $origen): Collection
    {
        $origen->loadMissing('items');

        return $origen->items->sortBy('id')->values()
            ->map(function (DocumentoItem $item) {
                if ($item->recibido === null) {
                    return null;
                }

                $diferencia = round((float) $item->recibido - (float) $item->cantidad, 2);

                return $diferencia == 0.0 ? null : ['item' => $item, 'diferencia' => $diferencia];
            })
            ->filter()
            ->values();
    }

    /**
     * Procesa la diferencia del documento: crea el documento de diferencia (una sola vez),
     * su pedido de compra y su ingreso de mercancía.
     *
     * @return array{estado: string, ok: bool, mensaje: string, documento: ?Documento}
     */
    public function procesar(Documento $origen): array
    {
        if ($origen->esDiferencia()) {
            return $this->resultado('omitido', 'Este documento ya es una diferencia: no genera otra.');
        }

        $bloqueo = Cache::lock('diferencia-documento-' . $origen->id, 180);

        if (! $bloqueo->get()) {
            return $this->resultado('en_curso', 'Ya hay un proceso de diferencia en curso para este documento.');
        }

        try {
            $origen->refresh()->load('items');

            return $this->ejecutar($origen);
        } finally {
            $bloqueo->release();
        }
    }

    private function ejecutar(Documento $origen): array
    {
        $hijo = $origen->documentoDiferencia()->first();

        if (! $hijo) {
            $lineas = $this->lineasConDiferencia($origen);

            if ($lineas->isEmpty()) {
                return $this->resultado('sin_diferencia', 'No hay diferencias entre cantidad y recibido.');
            }

            // La diferencia va después del recorrido original: pedido e ingreso ya registrados
            if (! $origen->ingresoRegistrado()) {
                return $this->resultado(
                    'pendiente_origen',
                    'La diferencia se procesa cuando el pedido y el ingreso de mercancía de este documento estén registrados en SAP.'
                );
            }

            $hijo = $this->crearDocumentoDiferencia($origen, $lineas);
        }

        // Paso 1 de la diferencia: pedido de compra
        if (! $hijo->pedido_sap) {
            $error = $this->enviarPedido($hijo);

            if ($error !== null) {
                return $this->resultado(
                    'pedido_error',
                    "El pedido de compra de la diferencia ({$hijo->numero}) no se pudo crear en SAP: {$error}",
                    $hijo
                );
            }
        }

        // Paso 2 de la diferencia: ingreso de mercancía por el valor de la diferencia
        $ingreso = $this->sap->registrarIngreso($hijo);

        if (! $ingreso['success']) {
            return $this->resultado(
                'ingreso_error',
                "El pedido de la diferencia se creó ({$hijo->refresh()->pedido_sap}), pero su ingreso de mercancía falló: {$ingreso['mensaje']}",
                $hijo
            );
        }

        $hijo->refresh();

        return $this->resultado(
            'completo',
            "Diferencia procesada en {$hijo->numero}: pedido de compra {$hijo->pedido_sap}"
                . ($hijo->mm_documento ? " e ingreso de mercancía {$hijo->mm_documento}/{$hijo->mm_anio}." : '.'),
            $hijo
        );
    }

    /**
     * Crea el documento de diferencia: igual al original (proveedor, tienda), pero solo con
     * las líneas con diferencia y por su valor absoluto. Su "recibido" es igual a su cantidad,
     * así que no genera una nueva diferencia.
     */
    private function crearDocumentoDiferencia(Documento $origen, Collection $lineas): Documento
    {
        $hijo = DB::transaction(function () use ($origen, $lineas) {
            $hijo = Documento::create([
                'fecha'               => $origen->fecha,
                'proveedor_id'        => $origen->proveedor_id,
                'codigo_tienda'       => $origen->codigo_tienda,
                'nombre_tienda'       => $origen->nombre_tienda,
                'observaciones'       => "Diferencia de {$origen->numero}" . ($origen->observaciones ? " — {$origen->observaciones}" : ''),
                'estado'              => 'borrador',
                'created_by'          => $origen->created_by,
                'documento_origen_id' => $origen->id,
            ]);

            foreach ($lineas as $linea) {
                /** @var DocumentoItem $item */
                $item     = $linea['item'];
                $cantidad = abs($linea['diferencia']);

                DocumentoItem::create([
                    'documento_id'   => $hijo->id,
                    'item_origen_id' => $item->id,
                    'item_id'        => $item->item_id,
                    'codarticulo'    => $item->codarticulo,
                    'descripcion'    => $item->descripcion,
                    'unidadmedida'   => $item->unidadmedida,
                    'cantidad'       => $cantidad,
                    'recibido'       => $cantidad,
                    'diferencia'     => $linea['diferencia'],
                ]);
            }

            return $hijo;
        });

        Log::info('Documento de diferencia creado', [
            'origen'   => $origen->numero,
            'hijo'     => $hijo->numero,
            'lineas'   => $lineas->count(),
        ]);

        return $hijo;
    }

    /**
     * Envía el pedido de compra del documento de diferencia a SAP y guarda el resultado igual
     * que el flujo normal. Retorna null si SAP lo aceptó, o el texto del error.
     */
    private function enviarPedido(Documento $hijo): ?string
    {
        try {
            $resultado = $this->sap->enviarOrdenCompra($hijo);

            $hijo->update([
                'estado'         => $resultado['success'] ? 'enviado' : 'borrador',
                'sap_http_code'  => $resultado['http_code'],
                'sap_respuesta'  => $resultado['response'],
                'sap_enviado_at' => $resultado['enviado_at'],
            ]);

            return $resultado['success']
                ? null
                : SapService::mensajeError((array) $resultado['response'], (int) $resultado['http_code']);
        } catch (\Throwable $e) {
            report($e);

            $hijo->update([
                'sap_http_code'  => 0,
                'sap_respuesta'  => ['error' => $e->getMessage()],
                'sap_enviado_at' => now(),
            ]);

            return $e->getMessage();
        }
    }

    /** @return array{estado: string, ok: bool, mensaje: string, documento: ?Documento} */
    private function resultado(string $estado, string $mensaje, ?Documento $documento = null): array
    {
        return [
            'estado'    => $estado,
            'ok'        => in_array($estado, ['completo', 'sin_diferencia', 'omitido'], true),
            'mensaje'   => $mensaje,
            'documento' => $documento,
        ];
    }
}
