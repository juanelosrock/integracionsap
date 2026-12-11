<?php

namespace App\Services;

use App\Models\GmailToken;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

/**
 * Busca en el Gmail conectado la factura electrónica de un proveedor por su número y devuelve
 * el XML ya leído. Primero busca el correo original; si no está, acepta el reenviado (Fwd/RV).
 */
class GmailFacturas
{
    private const API = 'https://gmail.googleapis.com/gmail/v1/users/me';

    public function __construct(private FacturaXml $parser)
    {
    }

    /**
     * @return array{estado: string, mensaje: ?string, fatal: bool, correo: ?array, factura: ?array, aviso: ?string}
     *   estado: ok | no_encontrada | sin_xml | error. "fatal" indica que no tiene sentido seguir con otras facturas
     *   (no hay cuenta conectada o el token no sirve).
     */
    public function obtener(string $numero): array
    {
        $numero = trim($numero);
        // el número va entre comillas en la consulta de Gmail: sin comillas ni barras no puede alterarla
        $buscado = str_replace(['"', '\\'], '', $numero);

        $token = GmailToken::first();
        if (! $token) {
            return $this->resultado('error', 'No hay una cuenta de Gmail conectada.', fatal: true);
        }

        try {
            $acceso = $this->accesoValido($token);
        } catch (\RuntimeException $e) {
            return $this->resultado('error', $e->getMessage(), fatal: true);
        }

        $buscar = fn(string $q) => $this->http($acceso)->get(self::API . '/messages', ['maxResults' => 5, 'q' => $q]);

        // 1) el original en la bandeja; 2) cualquier copia, incluidos los reenviados
        $consultas = [
            "subject:\"{$buscado}\" in:inbox -subject:Fwd: -subject:RV: -subject:Re:",
            "subject:\"{$buscado}\" -subject:Re:",
        ];

        $vistos = [];
        $sinXml = null;
        $errorXml = null;
        $alternativa = null;

        foreach ($consultas as $consulta) {
            $lista = $buscar($consulta);
            if ($lista->status() === 401 || $lista->status() === 403) {
                return $this->resultado('error', 'Gmail rechazó el acceso (HTTP ' . $lista->status() . '). Vuelve a conectar la cuenta.', fatal: true);
            }
            if ($lista->failed()) {
                return $this->resultado('error', 'No se pudo consultar Gmail (HTTP ' . $lista->status() . ').');
            }

            foreach ($lista->json('messages') ?? [] as $mensaje) {
                if (isset($vistos[$mensaje['id']])) {
                    continue;
                }
                $vistos[$mensaje['id']] = true;

                $detalle = $this->http($acceso)->get(self::API . "/messages/{$mensaje['id']}", ['format' => 'full']);
                if ($detalle->failed()) {
                    continue;
                }

                $cabeceras = collect($detalle->json('payload.headers', []));
                $valor = fn(string $n) => $cabeceras->first(fn($h) => strcasecmp($h['name'], $n) === 0)['value'] ?? '';
                $correo = ['id' => $mensaje['id'], 'asunto' => $valor('Subject'), 'de' => $valor('From'), 'fecha' => $valor('Date')];

                $xml = $this->xmlDelCorreo($acceso, $mensaje['id'], $detalle->json('payload') ?? []);
                if ($xml === null) {
                    $sinXml ??= $correo;
                    continue;
                }

                $factura = $this->parser->parsear($xml);
                if (isset($factura['error'])) {
                    $errorXml ??= $factura['error'];
                    continue;
                }

                if (Conciliador::normNumero($factura['numero']) === Conciliador::normNumero($numero)) {
                    return $this->resultado('ok', null, correo: $correo, factura: $factura);
                }

                $alternativa ??= [$correo, $factura];
            }
        }

        if ($alternativa) {
            [$correo, $factura] = $alternativa;

            return $this->resultado('ok', null, correo: $correo, factura: $factura,
                aviso: "El número que trae el XML ({$factura['numero']}) no coincide con el buscado ({$numero}).");
        }
        if ($errorXml) {
            return $this->resultado('error', $errorXml, correo: $sinXml);
        }
        if ($sinXml) {
            return $this->resultado('sin_xml', 'El correo se encontró, pero no trae un ZIP con el XML de la factura.', correo: $sinXml);
        }

        return $this->resultado('no_encontrada', 'No se encontró un correo con esa factura.');
    }

    private function http(string $acceso): PendingRequest
    {
        return Http::withToken($acceso)->connectTimeout(10)->timeout(30)->retry(3, 800, throw: false);
    }

    /** Access token vigente; si venció, lo renueva con el refresh token y lo guarda (igual que el resto de la app). */
    private function accesoValido(GmailToken $token): string
    {
        if (! $token->isExpired()) {
            return $token->access_token;
        }

        $r = Http::asForm()->timeout(30)->post('https://oauth2.googleapis.com/token', [
            'client_id'     => config('gmail.client_id'),
            'client_secret' => config('gmail.client_secret'),
            'refresh_token' => $token->refresh_token,
            'grant_type'    => 'refresh_token',
        ]);

        if ($r->failed()) {
            throw new \RuntimeException('No se pudo refrescar el token de Gmail. Vuelve a conectar la cuenta.');
        }

        $token->update([
            'access_token'     => $r->json('access_token'),
            'expires_in'       => $r->json('expires_in', 3600),
            'token_created_at' => now(),
        ]);

        return $token->access_token;
    }

    /** XML de la factura dentro de los adjuntos del correo (ZIP o XML suelto), o null. */
    private function xmlDelCorreo(string $acceso, string $idMensaje, array $payload): ?string
    {
        foreach ($this->partesConArchivo($payload) as $parte) {
            $nombre = strtolower($parte['filename']);
            $esZip = str_ends_with($nombre, '.zip') || in_array($parte['mimeType'] ?? '', ['application/zip', 'application/x-zip-compressed'], true);
            $esXml = str_ends_with($nombre, '.xml');
            if (! $esZip && ! $esXml) {
                continue;
            }

            $adjunto = $this->http($acceso)->get(self::API . "/messages/{$idMensaje}/attachments/{$parte['body']['attachmentId']}");
            if ($adjunto->failed()) {
                continue;
            }

            // Gmail entrega base64url
            $contenido = base64_decode(strtr((string) $adjunto->json('data', ''), '-_', '+/'));
            if ($contenido === '' || $contenido === false) {
                continue;
            }

            $xml = $esXml ? $contenido : $this->xmlDeUnZip($contenido);
            if ($xml !== null) {
                return $xml;
            }
        }

        return null;
    }

    private function xmlDeUnZip(string $contenido): ?string
    {
        if (! class_exists(\ZipArchive::class)) {
            throw new \RuntimeException('El servidor no tiene habilitada la extensión zip de PHP.');
        }

        $tmp = tempnam(sys_get_temp_dir(), 'gmail_zip_');
        file_put_contents($tmp, $contenido);

        $zip = new \ZipArchive();
        $primero = null;
        $factura = null;

        if ($zip->open($tmp) === true) {
            for ($i = 0; $i < $zip->numFiles; $i++) {
                if (! str_ends_with(strtolower($zip->getNameIndex($i)), '.xml')) {
                    continue;
                }
                $xml = $zip->getFromIndex($i);
                $primero ??= $xml;
                // un ZIP puede traer también la respuesta de la DIAN: se prefiere el que contiene la factura
                if ($xml !== false && preg_match('/<(?:\w+:)?(?:Invoice|CreditNote)\b/', $xml)) {
                    $factura = $xml;
                    break;
                }
            }
            $zip->close();
        }
        @unlink($tmp);

        $resultado = $factura ?? $primero;

        return $resultado === false ? null : $resultado;
    }

    /** @return array<int, array> partes del correo que son un archivo adjunto */
    private function partesConArchivo(array $parte): array
    {
        $partes = [];
        if (! empty($parte['filename']) && ! empty($parte['body']['attachmentId'])) {
            $partes[] = $parte;
        }
        foreach ($parte['parts'] ?? [] as $hija) {
            $partes = array_merge($partes, $this->partesConArchivo($hija));
        }

        return $partes;
    }

    private function resultado(string $estado, ?string $mensaje, bool $fatal = false, ?array $correo = null, ?array $factura = null, ?string $aviso = null): array
    {
        return compact('estado', 'mensaje', 'fatal', 'correo', 'factura', 'aviso');
    }
}
