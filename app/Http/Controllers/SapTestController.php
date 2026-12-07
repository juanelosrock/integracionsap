<?php

namespace App\Http\Controllers;

use App\Models\Documento;
use App\Services\SapService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class SapTestController extends Controller
{
    public function index(): View
    {
        $documentos = Documento::with('proveedor')
            ->latest()
            ->limit(100)
            ->get()
            ->map(fn($d) => [
                'id'           => $d->id,
                'numero'       => $d->numero,
                'estado'       => $d->estado,
                'proveedor'    => $d->proveedor?->nombre,
                'codigo_tienda'=> $d->codigo_tienda,
                'fecha'        => $d->fecha?->format('d/m/Y'),
                'pedido'       => $d->pedido_sap,
                'ingreso'      => $d->ingresoRegistrado(),
            ]);

        return view('sap.test', compact('documentos'));
    }

    /**
     * Genera el JSON payload para un documento (sin enviarlo).
     */
    public function payload(Documento $documento): JsonResponse
    {
        $documento->load(['proveedor', 'items']);

        $sap     = app(SapService::class);
        $payload = $sap->construirPayload($documento);

        return response()->json([
            'documento' => [
                'numero'       => $documento->numero,
                'estado'       => $documento->estado,
                'proveedor'    => $documento->proveedor?->nombre,
                'codigo_tienda'=> $documento->codigo_tienda,
                'fecha'        => $documento->fecha?->format('d/m/Y'),
                'items_count'  => $documento->items->count(),
            ],
            'payload' => $payload,
        ]);
    }

    /**
     * Genera el JSON del ingreso de mercancía (paso 2) para un documento, sin enviarlo.
     * Es el mismo que usa la plataforma: pedido de SAP + cantidades del documento.
     */
    public function payloadIngreso(Documento $documento): JsonResponse
    {
        $documento->load(['proveedor', 'items']);

        $info = [
            'numero'             => $documento->numero,
            'estado'             => $documento->estado,
            'proveedor'          => $documento->proveedor?->nombre,
            'codigo_tienda'      => $documento->codigo_tienda,
            'fecha'              => $documento->fecha?->format('d/m/Y'),
            'items_count'        => $documento->items->count(),
            'pedido_sap'         => $documento->pedido_sap,
            'ingreso_registrado' => $documento->ingresoRegistrado(),
            'mm_documento'       => $documento->mm_documento
                ? $documento->mm_documento . '/' . $documento->mm_anio
                : null,
        ];

        try {
            $payload = app(SapService::class)->construirPayloadIngreso($documento);
        } catch (\DomainException $e) {
            return response()->json(['documento' => $info, 'error' => $e->getMessage()], 422);
        }

        return response()->json(['documento' => $info, 'payload' => $payload]);
    }

    /**
     * Envía un JSON personalizado a la API SAP: el pedido de compra (paso 1, por defecto)
     * o el ingreso de mercancía (paso 2). Es un envío crudo: no modifica el documento.
     */
    public function enviar(Request $request): JsonResponse
    {
        $request->validate([
            'payload' => ['required', 'string'],
            'paso'    => ['nullable', 'in:1,2'],
        ]);

        // Validar que el payload sea JSON válido
        json_decode($request->payload, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            return response()->json([
                'success'  => false,
                'error'    => 'JSON inválido: ' . json_last_error_msg(),
            ], 422);
        }

        $paso = (int) $request->input('paso', 1);
        $url  = $paso === 2 ? config('sap.mm_url') : config('sap.url');

        return response()->json(['paso' => $paso] + $this->postear($url, $request->payload));
    }

    /**
     * POST del JSON tal cual a la URL indicada. Devuelve el resultado junto con la
     * solicitud enviada (sin el token) y las cabeceras de la respuesta, como evidencia.
     */
    private function postear(string $url, string $body): array
    {
        $cabeceras = [];

        $curl = curl_init();
        curl_setopt_array($curl, [
            CURLOPT_URL            => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_ENCODING       => '',
            CURLOPT_MAXREDIRS      => 10,
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_HTTP_VERSION   => CURL_HTTP_VERSION_1_1,
            CURLOPT_CUSTOMREQUEST  => 'POST',
            CURLOPT_POSTFIELDS     => $body,
            CURLOPT_HTTPHEADER     => [
                'Content-Type: application/json',
                'Authorization: Basic ' . config('sap.token'),
            ],
            CURLOPT_HEADERFUNCTION => function ($ch, string $linea) use (&$cabeceras) {
                $largo = strlen($linea);
                $linea = trim($linea);
                if ($linea !== '') {
                    $cabeceras[] = $linea;
                }

                return $largo;
            },
        ]);

        $response  = curl_exec($curl);
        $httpCode  = curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $curlError = curl_error($curl);
        $totalTime = curl_getinfo($curl, CURLINFO_TOTAL_TIME);
        curl_close($curl);

        // Lo que realmente se envió; el token nunca se devuelve al navegador
        $solicitud = [
            'method'  => 'POST',
            'url'     => $url,
            'headers' => [
                'Content-Type: application/json',
                'Authorization: Basic ******** (token configurado en el servidor)',
            ],
            'body'    => $body,
        ];

        if ($curlError) {
            return [
                'success'   => false,
                'http_code' => 0,
                'error'     => $curlError,
                'response'  => null,
                'raw'       => null,
                'headers'   => $cabeceras,
                'request'   => $solicitud,
                'time_ms'   => round($totalTime * 1000),
            ];
        }

        $responseDecoded = json_decode($response, true);

        return [
            'success'   => $httpCode >= 200 && $httpCode < 300,
            'http_code' => $httpCode,
            'response'  => $responseDecoded ?? $response,
            'raw'       => $response,
            'headers'   => $cabeceras,
            'request'   => $solicitud,
            'time_ms'   => round($totalTime * 1000),
        ];
    }
}
