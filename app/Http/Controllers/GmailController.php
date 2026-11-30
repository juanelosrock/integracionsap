<?php

namespace App\Http\Controllers;

use App\Models\GmailToken;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;

class GmailController extends Controller
{
    private string $clientId;
    private string $clientSecret;
    private string $redirectUri;

    public function __construct()
    {
        $this->clientId     = config('gmail.client_id');
        $this->clientSecret = config('gmail.client_secret');
        $this->redirectUri  = config('gmail.redirect_uri');
    }

    public function index(): View
    {
        $token   = GmailToken::first();
        $emails  = collect();
        $error   = null;

        if ($token) {
            try {
                if ($token->isExpired()) {
                    $token = $this->refreshToken($token);
                }
                $emails = $this->fetchEmails($token->access_token);
            } catch (\Exception $e) {
                Log::error('Gmail fetch error', ['error' => $e->getMessage()]);
                $error = $e->getMessage();
            }
        }

        return view('gmail.index', compact('token', 'emails', 'error'));
    }

    public function redirect(): RedirectResponse
    {
        $query = http_build_query([
            'client_id'     => $this->clientId,
            'redirect_uri'  => $this->redirectUri,
            'response_type' => 'code',
            'scope'         => 'https://www.googleapis.com/auth/gmail.readonly',
            'access_type'   => 'offline',
            'prompt'        => 'consent',
        ]);

        return redirect('https://accounts.google.com/o/oauth2/v2/auth?' . $query);
    }

    public function callback(Request $request): RedirectResponse
    {
        if ($request->has('error')) {
            return redirect()->route('gmail.index')
                ->with('error', 'Autorización rechazada: ' . $request->input('error'));
        }

        $response = Http::asForm()->post('https://oauth2.googleapis.com/token', [
            'code'          => $request->input('code'),
            'client_id'     => $this->clientId,
            'client_secret' => $this->clientSecret,
            'redirect_uri'  => $this->redirectUri,
            'grant_type'    => 'authorization_code',
        ]);

        if ($response->failed()) {
            Log::error('Gmail token exchange failed', ['body' => $response->body()]);
            return redirect()->route('gmail.index')
                ->with('error', 'Error al obtener token de Gmail.');
        }

        $data = $response->json();

        // Obtener el email de la cuenta autorizada
        $profile = Http::withToken($data['access_token'])
            ->get('https://www.googleapis.com/oauth2/v2/userinfo');

        $email = $profile->json('email', 'unknown@gmail.com');

        GmailToken::updateOrCreate(
            ['email' => $email],
            [
                'access_token'     => $data['access_token'],
                'refresh_token'    => $data['refresh_token'] ?? null,
                'expires_in'       => $data['expires_in'] ?? 3600,
                'token_created_at' => now(),
            ]
        );

        return redirect()->route('gmail.index')
            ->with('success', "Cuenta {$email} conectada correctamente.");
    }

    public function disconnect(): RedirectResponse
    {
        GmailToken::truncate();

        return redirect()->route('gmail.index')
            ->with('success', 'Cuenta de Gmail desconectada.');
    }

    private function refreshToken(GmailToken $token): GmailToken
    {
        $response = Http::asForm()->post('https://oauth2.googleapis.com/token', [
            'client_id'     => $this->clientId,
            'client_secret' => $this->clientSecret,
            'refresh_token' => $token->refresh_token,
            'grant_type'    => 'refresh_token',
        ]);

        if ($response->failed()) {
            throw new \RuntimeException('No se pudo refrescar el token de Gmail.');
        }

        $data = $response->json();

        $token->update([
            'access_token'     => $data['access_token'],
            'expires_in'       => $data['expires_in'] ?? 3600,
            'token_created_at' => now(),
        ]);

        return $token->fresh();
    }

    public function buscar(Request $request): \Illuminate\Http\JsonResponse
    {
        $request->validate([
            'factura' => ['required', 'string', 'max:100'],
        ]);

        $token = GmailToken::first();

        if (! $token) {
            return response()->json(['error' => 'No hay cuenta de Gmail conectada.'], 422);
        }

        try {
            if ($token->isExpired()) {
                $token = $this->refreshToken($token);
            }

            $factura = trim($request->input('factura'));

            $listResponse = Http::withToken($token->access_token)
                ->get('https://gmail.googleapis.com/gmail/v1/users/me/messages', [
                    'maxResults' => 20,
                    'q'          => 'subject:"' . $factura . '" in:inbox -subject:Fwd: -subject:RV: -subject:Re:',
                ]);

            if ($listResponse->failed()) {
                return response()->json(['error' => 'Error al consultar Gmail.'], 500);
            }

            $messages = collect($listResponse->json('messages', []));

            if ($messages->isEmpty()) {
                return response()->json([
                    'factura'  => $factura,
                    'total'    => 0,
                    'correos'  => [],
                ]);
            }

            $correos = $messages->map(function ($msg) use ($token) {
                $detail = Http::withToken($token->access_token)
                    ->get("https://gmail.googleapis.com/gmail/v1/users/me/messages/{$msg['id']}", [
                        'format'          => 'full',
                        'metadataHeaders' => ['From', 'Subject', 'Date'],
                    ]);

                if ($detail->failed()) return null;

                $headers   = collect($detail->json('payload.headers', []));
                $getHeader = fn($name) => $headers->firstWhere('name', $name)['value'] ?? '';

                return [
                    'id'      => $msg['id'],
                    'from'    => $getHeader('From'),
                    'subject' => $getHeader('Subject'),
                    'date'    => $getHeader('Date'),
                    'snippet' => $detail->json('snippet', ''),
                    'unread'  => in_array('UNREAD', $detail->json('labelIds', [])),
                    'payload' => $detail->json('payload'),
                ];
            })->filter()->values();

            // Tomar el primer correo y extraer archivos del ZIP adjunto
            $archivosZip = [];
            if ($correos->isNotEmpty()) {
                $archivosZip = $this->extraerArchivosDeZip($token->access_token, $correos->first());
            }

            return response()->json([
                'factura'      => $factura,
                'total'        => $correos->count(),
                'correos'      => $correos->map(fn($c) => array_diff_key($c, ['payload' => ''])),
                'archivos_zip' => $archivosZip,
            ]);

        } catch (\Exception $e) {
            Log::error('Gmail buscar error', ['error' => $e->getMessage()]);
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    /**
     * Versión pública (webform embebido): reutiliza buscar() pero devuelve
     * únicamente los datos de la factura, sin exponer el contenido de los correos.
     */
    public function buscarWebform(Request $request): \Illuminate\Http\JsonResponse
    {
        $request->validate([
            'factura' => ['required', 'string', 'max:100', 'regex:/^[\w\-\. ]+$/u'],
        ]);

        $respuesta = $this->buscar($request);
        $data      = $respuesta->getData(true);

        if ($respuesta->getStatusCode() !== 200 || isset($data['error'])) {
            return response()->json(
                ['error' => 'No se pudo consultar la factura. Intenta de nuevo.'],
                $respuesta->getStatusCode() === 422 ? 422 : 500
            );
        }

        $factura = $data['archivos_zip']['factura'] ?? null;
        $datos   = $factura;

        // Cruce con la plataforma: proveedor por NIT y equivalencia de cada línea con un item SAP
        if ($factura && ! isset($factura['error'])) {
            $servicio  = app(\App\Services\FacturaRelaciones::class);
            $proveedor = $servicio->proveedorPorNit($factura['nit_proveedor'] ?? '');
            $productos = $servicio->adjuntarRelaciones($factura['productos'] ?? [], $proveedor);

            // Endpoint público: solo lo necesario para llenar el pedido (sin precios)
            $datos = [
                'nit_proveedor'    => $factura['nit_proveedor'] ?? '',
                'nombre_proveedor' => $factura['nombre_proveedor'] ?? '',
                'proveedor'        => $proveedor?->only(['id', 'nombre']),
                'productos'        => array_map(fn($p) => [
                    'linea'       => $p['linea'] ?? '',
                    'codigo'      => $p['codigo'] ?? '',
                    'descripcion' => $p['descripcion'] ?? '',
                    'cantidad'    => $p['cantidad'] ?? '',
                    'unidad'      => $p['unidad'] ?? '',
                    'valor'       => $p['valor'] ?? '',
                    'relacion'    => $p['relacion']
                        ? \Illuminate\Support\Arr::only($p['relacion'], [
                            'item_id', 'item_codigo', 'item_descripcion', 'item_unidad', 'factor_conversion',
                        ])
                        : null,
                ], $productos),
            ];
        }

        return response()->json([
            'factura' => $data['factura'],
            'total'   => $data['total'],
            'datos'   => $datos,
        ]);
    }

    private function extraerArchivosDeZip(string $accessToken, array $correo): array
    {
        $partes = $this->buscarPartes($correo['payload'] ?? []);

        foreach ($partes as $parte) {
            $filename = $parte['filename'] ?? '';
            $mimeType = $parte['mimeType'] ?? '';

            $esZip = str_ends_with(strtolower($filename), '.zip')
                  || in_array($mimeType, ['application/zip', 'application/x-zip-compressed']);

            if (! $esZip) continue;

            $attachmentId = $parte['body']['attachmentId'] ?? null;
            if (! $attachmentId) continue;

            $attRes = Http::withToken($accessToken)
                ->get("https://gmail.googleapis.com/gmail/v1/users/me/messages/{$correo['id']}/attachments/{$attachmentId}");

            if ($attRes->failed()) continue;

            // Gmail usa base64url — convertir a base64 estándar
            $data = strtr($attRes->json('data', ''), '-_', '+/');
            $zipContent = base64_decode($data);

            if (! $zipContent) continue;

            $tmpZip = tempnam(sys_get_temp_dir(), 'gmail_zip_');
            file_put_contents($tmpZip, $zipContent);

            $zip      = new \ZipArchive();
            $names    = [];
            $facturaXml = null;

            if ($zip->open($tmpZip) === true) {
                for ($i = 0; $i < $zip->numFiles; $i++) {
                    $name = $zip->getNameIndex($i);
                    $names[] = $name;
                    if ($facturaXml === null && str_ends_with(strtolower($name), '.xml')) {
                        $facturaXml = $zip->getFromIndex($i);
                    }
                }
                $zip->close();
            }

            unlink($tmpZip);

            $factura = $facturaXml ? $this->parsearFacturaXml($facturaXml) : null;

            return [
                'zip_filename' => $filename,
                'archivos'     => $names,
                'factura'      => $factura,
            ];
        }

        return ['zip_filename' => null, 'archivos' => [], 'factura' => null];
    }

    private function parsearFacturaXml(string $xmlRaw): array
    {
        // Eliminar BOM si existe
        $xmlRaw = ltrim($xmlRaw, "\xEF\xBB\xBF");

        // Extraer el Invoice del CDATA con regex ANTES de parsear el outer.
        // El AttachedDocument puede tener doble-encoding (Ã³, Ã¡) que hace
        // fallar libxml, pero el Invoice dentro del CDATA siempre es UTF-8 válido.
        $invoiceXml = null;
        if (preg_match('/<!\[CDATA\[\s*((?:<\?xml[^?]*\?>)?\s*<Invoice[\s\S]*?<\/Invoice>)\s*\]\]>/s', $xmlRaw, $m)) {
            $invoiceXml = trim($m[1]);
            // Normalizar declaración XML
            $invoiceXml = preg_replace('/<\?xml[^?]*\?>/i', '<?xml version="1.0" encoding="UTF-8"?>', $invoiceXml, 1);
        }

        $xmlToParse = $invoiceXml ?? preg_replace('/<\?xml[^?]*\?>/i', '<?xml version="1.0" encoding="UTF-8"?>', $xmlRaw, 1);

        libxml_use_internal_errors(true);
        $dom = new \DOMDocument('1.0', 'UTF-8');
        $loaded = $dom->loadXML($xmlToParse, LIBXML_RECOVER | LIBXML_NOERROR | LIBXML_NOWARNING);

        if (! $loaded) {
            $errores = array_map(fn($e) => trim($e->message), libxml_get_errors());
            libxml_clear_errors();
            return ['error' => 'No se pudo parsear la factura: ' . implode('; ', array_unique($errores))];
        }
        libxml_clear_errors();

        $xpath = new \DOMXPath($dom);
        $xpath->registerNamespace('cac', 'urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2');
        $xpath->registerNamespace('cbc', 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2');

        $val = fn(string $query, ?\DOMNode $ctx = null): string =>
            ($node = $xpath->query($query, $ctx)?->item(0)) ? trim($node->nodeValue) : '';

        // NIT y nombre del proveedor
        $nitProveedor    = $val('//cac:AccountingSupplierParty//cac:PartyTaxScheme/cbc:CompanyID');
        $nombreProveedor = $val('//cac:AccountingSupplierParty//cac:PartyTaxScheme/cbc:RegistrationName');

        // Líneas de la factura
        $productos = [];
        foreach ($xpath->query('//cac:InvoiceLine') as $line) {
            $codigo = $val('cac:Item/cac:SellersItemIdentification/cbc:ID', $line);
            if ($codigo === '') {
                $codigo = $val('cac:Item/cac:StandardItemIdentification/cbc:ID', $line);
            }

            $descripcion = trim($val('cac:Item/cbc:Description', $line), '| ');

            $productos[] = [
                'linea'       => $val('cbc:ID', $line),
                'codigo'      => $codigo,
                'descripcion' => $descripcion,
                'cantidad'    => $val('cbc:InvoicedQuantity', $line),
                'unidad'      => $val('cbc:InvoicedQuantity/@unitCode', $line),
                'precio_unitario' => $val('cac:Price/cbc:PriceAmount', $line),
                'valor'       => $val('cbc:LineExtensionAmount', $line),
            ];
        }

        return [
            'nit_proveedor'    => $nitProveedor,
            'nombre_proveedor' => $nombreProveedor,
            'productos'        => $productos,
        ];
    }

    private function buscarPartes(array $payload): array
    {
        $result = [];

        if (! empty($payload['filename']) && ! empty($payload['body'])) {
            $result[] = $payload;
        }

        foreach ($payload['parts'] ?? [] as $part) {
            $result = array_merge($result, $this->buscarPartes($part));
        }

        return $result;
    }

    private function fetchEmails(string $accessToken): \Illuminate\Support\Collection
    {
        // Obtener lista de mensajes (últimos 20)
        $listResponse = Http::withToken($accessToken)
            ->get('https://gmail.googleapis.com/gmail/v1/users/me/messages', [
                'maxResults' => 20,
                'q'          => 'in:inbox',
            ]);

        if ($listResponse->failed()) {
            throw new \RuntimeException('Error al obtener mensajes de Gmail.');
        }

        $messages = collect($listResponse->json('messages', []));

        if ($messages->isEmpty()) {
            return collect();
        }

        // Obtener detalles de cada mensaje
        return $messages->map(function ($msg) use ($accessToken) {
            $detail = Http::withToken($accessToken)
                ->get("https://gmail.googleapis.com/gmail/v1/users/me/messages/{$msg['id']}", [
                    'format' => 'metadata',
                    'metadataHeaders' => ['From', 'Subject', 'Date'],
                ]);

            if ($detail->failed()) {
                return null;
            }

            $headers = collect($detail->json('payload.headers', []));
            $getHeader = fn($name) => $headers->firstWhere('name', $name)['value'] ?? '';

            return [
                'id'       => $msg['id'],
                'from'     => $getHeader('From'),
                'subject'  => $getHeader('Subject'),
                'date'     => $getHeader('Date'),
                'snippet'  => $detail->json('snippet', ''),
                'unread'   => in_array('UNREAD', $detail->json('labelIds', [])),
            ];
        })->filter()->values();
    }
}
