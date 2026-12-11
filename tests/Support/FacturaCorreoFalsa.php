<?php

namespace Tests\Support;

use App\Models\GmailToken;
use App\Models\Item;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

/** Apoyos de prueba: factura electrónica en XML, Gmail simulado e Items SAP (otra base) en memoria. */
trait FacturaCorreoFalsa
{
    private const CAC = 'urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2';
    private const CBC = 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2';

    /**
     * XML como el de la DIAN: un AttachedDocument que trae la factura (Invoice) dentro de un CDATA.
     *
     * @param array<int, array{codigo: string, desc: string, cant: float|int, unidad: string, precio: float|int, total: float|int, iva?: float|int}> $lineas
     */
    protected function xmlFactura(string $numero, string $nit, string $fecha, float $subtotal, array $lineas, string $dv = '4', string $raiz = 'Invoice'): string
    {
        $cac = self::CAC;
        $cbc = self::CBC;

        $items = '';
        foreach ($lineas as $i => $l) {
            $iva = $l['iva'] ?? 0;
            $items .= '<cac:InvoiceLine><cbc:ID>' . ($i + 1) . '</cbc:ID>'
                . "<cbc:InvoicedQuantity unitCode=\"{$l['unidad']}\">{$l['cant']}</cbc:InvoicedQuantity>"
                . "<cbc:LineExtensionAmount currencyID=\"COP\">{$l['total']}</cbc:LineExtensionAmount>"
                . "<cac:TaxTotal><cac:TaxSubtotal><cac:TaxCategory><cbc:Percent>{$iva}</cbc:Percent><cac:TaxScheme><cbc:ID>01</cbc:ID></cac:TaxScheme></cac:TaxCategory></cac:TaxSubtotal></cac:TaxTotal>"
                . "<cac:Item><cbc:Description>{$l['desc']}</cbc:Description><cac:SellersItemIdentification><cbc:ID>{$l['codigo']}</cbc:ID></cac:SellersItemIdentification></cac:Item>"
                . "<cac:Price><cbc:PriceAmount currencyID=\"COP\">{$l['precio']}</cbc:PriceAmount></cac:Price></cac:InvoiceLine>";
        }

        $factura = "<{$raiz} xmlns=\"urn:oasis:names:specification:ubl:schema:xsd:{$raiz}-2\" xmlns:cac=\"{$cac}\" xmlns:cbc=\"{$cbc}\">"
            . "<cbc:ID>{$numero}</cbc:ID><cbc:IssueDate>{$fecha}</cbc:IssueDate>"
            . "<cac:AccountingSupplierParty><cac:Party><cac:PartyTaxScheme><cbc:RegistrationName>PRACTIFRUIT SAS</cbc:RegistrationName>"
            . "<cbc:CompanyID schemeID=\"{$dv}\">{$nit}</cbc:CompanyID></cac:PartyTaxScheme></cac:Party></cac:AccountingSupplierParty>"
            . "<cac:LegalMonetaryTotal><cbc:LineExtensionAmount currencyID=\"COP\">{$subtotal}</cbc:LineExtensionAmount><cbc:PayableAmount currencyID=\"COP\">{$subtotal}</cbc:PayableAmount></cac:LegalMonetaryTotal>"
            . "{$items}</{$raiz}>";

        return '<?xml version="1.0" encoding="utf-8"?>'
            . "<AttachedDocument xmlns=\"urn:oasis:names:specification:ubl:schema:xsd:AttachedDocument-2\" xmlns:cac=\"{$cac}\" xmlns:cbc=\"{$cbc}\">"
            . '<cbc:ID>ADJ-1</cbc:ID><cac:Attachment><cac:ExternalReference><cbc:Description><![CDATA[<?xml version="1.0" encoding="UTF-8"?>'
            . $factura . ']]></cbc:Description></cac:ExternalReference></cac:Attachment></AttachedDocument>';
    }

    /** ZIP con el XML, en base64url como lo entrega Gmail. */
    protected function zipBase64Url(string $xml, string $nombre = 'factura.xml'): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'z_');
        $zip = new \ZipArchive();
        $zip->open($tmp, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString($nombre, $xml);
        $zip->close();
        $binario = file_get_contents($tmp);
        @unlink($tmp);

        return rtrim(strtr(base64_encode($binario), '+/', '-_'), '=');
    }

    protected function conectarGmail(): void
    {
        GmailToken::create([
            'email' => 'correo@ejemplo.com', 'access_token' => 'token-de-prueba', 'refresh_token' => 'refresco',
            'expires_in' => 3600, 'token_created_at' => now(),
        ]);
    }

    /**
     * Simula Gmail. $correos: por cada consulta ('original' = la primera, 'reenviado' = la segunda) la lista de
     * correos [id => ['asunto' => ..., 'zip' => base64url|null]].
     *
     * @param array<string, array<string, array{asunto: string, zip: ?string}>> $correos
     */
    protected function fingirGmail(array $correos): void
    {
        // Http::fake no sobrescribe lo simulado antes: se parte de un cliente limpio
        Http::swap(new \Illuminate\Http\Client\Factory());

        $detalles = [];
        foreach ($correos as $lista) {
            foreach ($lista as $id => $c) {
                $adjuntos = $c['zip'] !== null
                    ? [['filename' => 'factura.zip', 'mimeType' => 'application/zip', 'body' => ['attachmentId' => "adj-{$id}"]]]
                    : [];
                $detalles["gmail.googleapis.com/gmail/v1/users/me/messages/{$id}?*"] = Http::response([
                    'id' => $id,
                    'payload' => [
                        'headers' => [['name' => 'Subject', 'value' => $c['asunto']], ['name' => 'From', 'value' => 'facturacion@proveedor.com'], ['name' => 'Date', 'value' => 'Mon, 23 Nov 2026 10:00:00 -0500']],
                        'parts' => $adjuntos,
                    ],
                ]);
                if ($c['zip'] !== null) {
                    $detalles["gmail.googleapis.com/gmail/v1/users/me/messages/{$id}/attachments/adj-{$id}"] = Http::response(['data' => $c['zip']]);
                }
            }
        }

        Http::fake($detalles + [
            'gmail.googleapis.com/gmail/v1/users/me/messages?*' => function ($request) use ($correos) {
                // el original lleva "in:inbox"; la segunda consulta (reenviados) no
                $clave = str_contains(urldecode($request->url()), 'in:inbox') ? 'original' : 'reenviado';

                return Http::response(['messages' => array_map(fn($id) => ['id' => $id], array_keys($correos[$clave] ?? []))]);
            },
        ]);
    }

    // ───────────────────────── Items SAP (BD remota) en memoria ─────────────────────────

    protected function prepararItemsRemotos(): void
    {
        config(['database.connections.mysql_remote' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false]]);
        DB::purge('mysql_remote');

        Schema::connection('mysql_remote')->create('items', function (Blueprint $t) {
            $t->increments('ID');
            $t->string('codarticulo');
            $t->string('descripcion');
            $t->string('unidadmedida')->nullable();
            $t->string('refproveedor')->nullable();
            $t->string('sector_sap')->nullable();
            $t->string('ref_sap')->nullable();
            $t->decimal('ultimocoste', 12, 2)->nullable();
        });
    }

    protected function crearItem(string $codigo, string $descripcion, string $unidad = 'UN'): Item
    {
        return Item::create(['codarticulo' => $codigo, 'descripcion' => $descripcion, 'unidadmedida' => $unidad]);
    }
}
