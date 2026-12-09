<?php

namespace App\Services;

use App\Models\Documento;
use App\Models\Item;
use App\Models\Serie;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class SapService
{
    private string $url;
    private string $mmUrl;
    private string $token;
    private string $purchasingOrg;
    private string $purchasingGroup;
    private string $currency;
    private string $paymentTerms;
    private string $companyCode;
    private string $costCenter;

    public function __construct()
    {
        $this->url            = config('sap.url');
        $this->mmUrl          = config('sap.mm_url');
        $this->token          = config('sap.token');
        $this->purchasingOrg  = config('sap.purchasing_org');
        $this->purchasingGroup = config('sap.purchasing_group');
        $this->currency       = config('sap.currency');
        $this->paymentTerms   = config('sap.payment_terms');
        $this->companyCode    = config('sap.company_code');
        $this->costCenter     = config('sap.cost_center');
    }

    /**
     * Envía el documento como Purchase Order a SAP via la API de integración.
     * Retorna el body de la respuesta como string, o lanza excepción en fallo de cURL.
     */
    public function enviarOrdenCompra(Documento $documento): array
    {
        $documento->loadMissing(['proveedor', 'items']);

        $payload = $this->construirPayload($documento);

        // Evidencia: el JSON se guarda antes de enviarlo (si falla, el pedido no sale hacia SAP)
        $documento->update(['sap_payload' => $payload]);

        [$response, $httpCode, $error] = $this->postJson($this->url, $payload);

        if ($error) {
            Log::error('SAP cURL error', [
                'documento' => $documento->numero,
                'error'     => $error,
            ]);
            throw new \RuntimeException("Error de conexión con SAP: {$error}");
        }

        $decoded = json_decode($response, true) ?? ['raw' => $response];

        Log::info('SAP Purchase Order enviado', [
            'documento' => $documento->numero,
            'http_code' => $httpCode,
            'response'  => $decoded,
        ]);

        return [
            'http_code' => $httpCode,
            'success'   => $httpCode >= 200 && $httpCode < 300,
            'response'  => $decoded,
            'enviado_at' => now(),
        ];
    }

    /**
     * POST de un JSON a un endpoint de la integración SAP (compartido por pedido e ingreso).
     * Retorna [cuerpo de la respuesta, código HTTP, error de cURL].
     */
    private function postJson(string $url, array $payload): array
    {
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
            CURLOPT_POSTFIELDS     => json_encode($payload),
            CURLOPT_HTTPHEADER     => [
                'Content-Type: application/json',
                'Authorization: Basic ' . $this->token,
            ],
        ]);

        $response = curl_exec($curl);
        $httpCode = curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $error    = curl_error($curl);
        curl_close($curl);

        return [$response, $httpCode, $error];
    }

    // ── Paso 2: ingreso de mercancía contra el pedido de compra ─────────────

    /** Ayudas en español para errores frecuentes de SAP, por código. */
    private const AYUDAS_ERROR = [
        'M7/053' => 'El período contable está cerrado: la fecha de contabilización debe caer en un período abierto.',
        'M3/351' => 'El material no está creado en la planta del pedido: pide al equipo de SAP que lo extienda a esa planta.',
        'ME/390' => 'El pedido de compra aún no está liberado en SAP: debe liberarse (o esperar su aprobación) antes de registrar el ingreso.',
    ];

    /**
     * Registra en SAP el ingreso de mercancía (Goods Receipt, movimiento 101) del pedido
     * que ya se integró, usando las cantidades del pedido. Es seguro llamarlo más de una vez:
     * un ingreso ya registrado no se reenvía, y un bloqueo evita envíos simultáneos.
     *
     * @return array{success: bool, omitido: bool, mensaje: string}
     */
    public function registrarIngreso(Documento $documento): array
    {
        $bloqueo = Cache::lock('ingreso-documento-' . $documento->id, 90);

        if (! $bloqueo->get()) {
            return ['success' => false, 'omitido' => false, 'mensaje' => 'Ya hay un envío de ingreso en curso para este documento.'];
        }

        try {
            $documento->refresh()->load('items');

            return $this->enviarIngreso($documento);
        } finally {
            $bloqueo->release();
        }
    }

    private function enviarIngreso(Documento $documento): array
    {
        if ($documento->ingresoRegistrado()) {
            return ['success' => true, 'omitido' => true, 'mensaje' => 'El ingreso de mercancía ya estaba registrado en SAP.'];
        }

        try {
            $payload = $this->construirPayloadIngreso($documento);
        } catch (\DomainException $e) {
            return ['success' => false, 'omitido' => false, 'mensaje' => $e->getMessage()];
        }

        if (empty($payload['to_MaterialDocumentItem']['results'])) {
            return ['success' => false, 'omitido' => true, 'mensaje' => 'Ninguna línea tiene cantidad mayor a 0: no se envió ningún ingreso.'];
        }

        // Evidencia: el JSON se guarda ANTES de enviarlo, así queda registrado qué se intentó
        // enviar aunque SAP no responda. Si esto falla, el ingreso no llega a salir hacia SAP.
        $documento->update(['mm_payload' => $payload]);

        [$response, $httpCode, $error] = $this->postJson($this->mmUrl, $payload);

        if ($error) {
            Log::error('SAP cURL error (ingreso de mercancía)', ['documento' => $documento->numero, 'error' => $error]);

            $documento->update(['mm_http_code' => 0, 'mm_respuesta' => ['error' => $error], 'mm_enviado_at' => now()]);

            return [
                'success' => false,
                'omitido' => false,
                'mensaje' => "Error de conexión con SAP: {$error}. Si fue un tiempo de espera, confirma en SAP que el ingreso no se registró antes de reintentar.",
            ];
        }

        $decoded  = json_decode($response, true) ?? ['raw' => $response];
        $exito    = $httpCode >= 200 && $httpCode < 300 && ! isset($decoded['error']);
        $material = $exito ? self::extraerDocumentoMaterial($decoded) : ['documento' => null, 'anio' => null];

        Log::info('SAP ingreso de mercancía enviado', [
            'documento' => $documento->numero,
            'http_code' => $httpCode,
            'response'  => $decoded,
        ]);

        $documento->update([
            'mm_documento'  => $material['documento'],
            'mm_anio'       => $material['anio'],
            'mm_http_code'  => $httpCode,
            'mm_respuesta'  => $decoded,
            'mm_enviado_at' => now(),
        ]);

        $detalle = $material['documento'] ? " (documento de material {$material['documento']}/{$material['anio']})" : '';

        return [
            'success' => $exito,
            'omitido' => false,
            'mensaje' => $exito
                ? "Ingreso de mercancía registrado en SAP{$detalle}."
                : self::mensajeError($decoded, $httpCode),
        ];
    }

    /**
     * Arma el ingreso de mercancía (código 01, movimiento 101) con las posiciones del pedido
     * que SAP devolvió en el paso 1 y la cantidad de cada línea del documento (la misma del
     * pedido de compra; el campo "recibido" no interviene).
     * Las líneas sin cantidad mayor a 0 se omiten, pero conservan su posición del pedido.
     *
     * @throws \DomainException si el documento no tiene pedido en SAP o sus líneas no coinciden con él
     */
    public function construirPayloadIngreso(Documento $documento, ?Carbon $fecha = null): array
    {
        $pedido     = $documento->pedido_sap;
        $posiciones = $documento->sap_respuesta['_PurchaseOrderItem'] ?? [];

        if (! $pedido || empty($posiciones)) {
            throw new \DomainException('El documento no tiene un pedido de compra en SAP: primero hay que integrar el pedido.');
        }

        $items = $documento->items->sortBy('id')->values();

        if ($items->count() !== count($posiciones)) {
            throw new \DomainException('Las líneas del documento no coinciden con las posiciones del pedido en SAP.');
        }

        $lineas = [];
        foreach ($items as $i => $item) {
            // Siempre se usa la cantidad del pedido; "recibido" se reserva para otro proceso.
            $cantidad = (float) $item->cantidad;
            if ($cantidad <= 0) {
                continue;
            }

            $posicion = $posiciones[$i];

            $lineas[] = [
                'Plant'                   => $posicion['Plant'],
                'StorageLocation'         => $posicion['StorageLocation'],
                'GoodsMovementType'       => '101',
                'PurchaseOrder'           => $pedido,
                'PurchaseOrderItem'       => $posicion['PurchaseOrderItem'],
                'Material'                => $posicion['Material'],
                'QuantityInEntryUnit'     => $this->cantidadSap($cantidad),
                'GoodsMovementRefDocType' => 'B',
                'EntryUnit'               => $posicion['PurchaseOrderQuantityUnit'],
            ];
        }

        // SAP solo acepta períodos abiertos: se contabiliza con la fecha de hoy (hora de Bogotá)
        $fecha ??= Carbon::now('America/Bogota');

        return [
            'PostingDate'             => $fecha->format('Y-m-d') . 'T00:00:00',
            'GoodsMovementCode'       => '01',
            'ReferenceDocument'       => $pedido,
            'to_MaterialDocumentItem' => ['results' => $lineas],
        ];
    }

    /** Cantidad como texto con punto decimal y sin ceros sobrantes ("12", "1.5", "0.005"). */
    private function cantidadSap(float $cantidad): string
    {
        $texto = rtrim(rtrim(number_format($cantidad, 3, '.', ''), '0'), '.');

        return $texto === '' ? '0' : $texto;
    }

    /**
     * Número y año del documento de material de una respuesta exitosa. Tolera la respuesta
     * con envoltorio OData V2 ({"d": {...}}) y sin él.
     *
     * @return array{documento: ?string, anio: ?string}
     */
    public static function extraerDocumentoMaterial(array $respuesta): array
    {
        $datos = is_array($respuesta['d'] ?? null) ? $respuesta['d'] : $respuesta;

        return [
            'documento' => isset($datos['MaterialDocument']) ? (string) $datos['MaterialDocument'] : null,
            'anio'      => isset($datos['MaterialDocumentYear']) ? (string) $datos['MaterialDocumentYear'] : null,
        ];
    }

    /**
     * Mensaje legible de una respuesta de error de SAP (formato OData: error.code,
     * error.message.value y error.innererror.errordetails[]).
     */
    public static function mensajeError(array $respuesta, int $httpCode): string
    {
        $porDefecto = "SAP respondió con código HTTP {$httpCode}.";
        $error      = $respuesta['error'] ?? null;

        // fallo de conexión: se guarda el texto del error de cURL, no una respuesta de SAP
        if (is_string($error) && $error !== '') {
            return "Error de conexión con SAP: {$error}";
        }

        if (! is_array($error)) {
            return $porDefecto;
        }

        $codigo = $error['code'] ?? null;
        $texto  = is_array($error['message'] ?? null)
            ? (string) ($error['message']['value'] ?? '')
            : (string) ($error['message'] ?? '');

        // Las causas vienen en innererror.errordetails (API de ingreso) o en details (API de
        // pedidos); los avisos (warning) no son la causa del rechazo y se descartan.
        $causas = collect($error['innererror']['errordetails'] ?? [])
            ->merge($error['details'] ?? [])
            ->filter(fn($d) => is_array($d) && ($d['severity'] ?? $d['@SAP__common.Severity'] ?? 'error') === 'error');

        $detalles = $causas->pluck('message')->filter()->unique()
            ->reject(fn($m) => $m === $texto)->values();

        $mensaje = trim(($codigo ? "[{$codigo}] " : '') . $texto);
        if ($mensaje === '') {
            return $porDefecto;
        }

        if ($detalles->isNotEmpty()) {
            $mensaje .= ' — ' . $detalles->implode('; ');
        }

        $ayudas = collect([$codigo])->merge($causas->pluck('code'))->filter()->unique()
            ->map(fn($c) => self::AYUDAS_ERROR[$c] ?? null)->filter()->values();

        return $ayudas->isNotEmpty() ? "{$mensaje}. " . $ayudas->implode(' ') : $mensaje;
    }

    public function construirPayload(Documento $documento): array
    {
        // Buscar StorageLocation en series usando los 3 primeros caracteres del codigo_tienda
        $prefijo         = strtoupper(substr($documento->codigo_tienda, 0, 3));
        $serie           = Serie::where('serie', $prefijo)->first();
        $storageLocation = $serie ? trim($serie->storageloc_sap) : '';
        $plant           = $serie ? trim($serie->centro_sap) : '';
        $costCenter      = $serie ? trim($serie->ceco_sap) : '';

        // Traer ref_sap y ultimocoste — TRIM en SQL para ignorar espacios en BD remota
        $codigos  = $documento->items->map(fn($i) => trim($i->codarticulo))->filter()->unique()->values();
        $itemsSap = Item::whereIn(\Illuminate\Support\Facades\DB::raw('TRIM(codarticulo)'), $codigos)
                        ->get()
                        ->keyBy(fn($i) => trim($i->codarticulo));

        $items = [];
        $posicion = 1;

        foreach ($documento->items as $item) {
            $cod           = trim($item->codarticulo);
            $itemSap       = $itemsSap->get($cod);
            $material      = ($itemSap && !empty(trim($itemSap->ref_sap)))
                             ? trim($itemSap->ref_sap)
                             : $cod;
            $netPrice      = $itemSap ? (int) round((float) $itemSap->ultimocoste) : 0;

            $items[] = [
                'AccountAssignmentCategory'  => '',
                'DocumentCurrency'           => $this->currency,
                'PurchaseOrderQuantityUnit'  => trim($item->unidadmedida),
                'Material'                   => $material,
                'CompanyCode'                => $this->companyCode,
                'Plant'                      => $plant,
                'StorageLocation'            => $storageLocation,
                'OrderQuantity'              => (float) $item->cantidad,
                'NetPriceAmount'             => $netPrice,
                'PurchaseOrderItemCategory'  => '',
                'IsReturnsItem'                  => false,
                'UnlimitedOverdeliveryIsAllowed' => true,
                'RequirementTracking'            => '',
                'RequisitionerName'              => '',
                '_PurOrdAccountAssignment'   => [
                    [
                        'PurchaseOrderItem'       => (string)($posicion * 10),
                        'AccountAssignmentNumber' => (string)$posicion,
                        'CostCenter'              => $costCenter,
                    ],
                ],
            ];

            $posicion++;
        }

        return [
            'PurchaseOrderType'       => 'NB',
            'PurchasingOrganization'  => $this->purchasingOrg,
            'PurchasingGroup'         => $this->purchasingGroup,
            'Supplier'                => $documento->proveedor->codigo_sap,
            'DocumentCurrency'        => $this->currency,
            'PaymentTerms'            => $documento->proveedor->terminos_pago ?? $this->paymentTerms,
            '_PurchaseOrderItem'      => $items,
        ];
    }
}
