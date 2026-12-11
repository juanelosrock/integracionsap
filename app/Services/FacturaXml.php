<?php

namespace App\Services;

/**
 * Lee el XML de una factura electrónica colombiana (UBL 2.1, normalmente dentro de un
 * AttachedDocument) y devuelve la cabecera y las líneas con los valores numéricos.
 */
class FacturaXml
{
    private const NS_CAC = 'urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2';
    private const NS_CBC = 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2';

    /**
     * @return array{
     *   error?: string, tipo?: string, numero?: string, fecha?: string, nit?: string, dv?: string,
     *   proveedor?: string, subtotal?: float, total?: float,
     *   productos?: array<int, array{linea: string, codigo: string, descripcion: string, cantidad: float,
     *     unidad: string, precio: float, iva: float, descuento: float, total: float}>
     * }
     */
    public function parsear(string $xmlRaw): array
    {
        $xmlRaw = ltrim($xmlRaw, "\xEF\xBB\xBF");

        // El Invoice viene dentro de un CDATA del AttachedDocument. Se extrae con regex antes de
        // parsear: el contenedor puede traer doble codificación que hace fallar a libxml, pero el
        // Invoice interno es UTF-8 válido.
        $interno = null;
        if (preg_match('/<!\[CDATA\[\s*((?:<\?xml[^?]*\?>)?\s*<(?:\w+:)?(?:Invoice|CreditNote)\b[\s\S]*?<\/(?:\w+:)?(?:Invoice|CreditNote)>)\s*\]\]>/s', $xmlRaw, $m)) {
            $interno = trim($m[1]);
        }

        $xml = preg_replace('/<\?xml[^?]*\?>/i', '', $interno ?? $xmlRaw, 1);

        $previo = libxml_use_internal_errors(true);
        $dom    = new \DOMDocument('1.0', 'UTF-8');
        $dom->recover = true; // tolera XML mal formado (equivale a la opción RECOVER de libxml)
        $cargado = $dom->loadXML('<?xml version="1.0" encoding="UTF-8"?>' . trim($xml), LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET);
        $errores = array_map(fn($e) => trim($e->message), libxml_get_errors());
        libxml_clear_errors();
        libxml_use_internal_errors($previo);

        if (! $cargado || ! $dom->documentElement) {
            return ['error' => 'No se pudo leer el XML de la factura: ' . implode('; ', array_unique($errores))];
        }

        $xp = new \DOMXPath($dom);
        $xp->registerNamespace('cac', self::NS_CAC);
        $xp->registerNamespace('cbc', self::NS_CBC);

        $val = function (string $consulta, ?\DOMNode $contexto = null) use ($xp): string {
            $nodo = $xp->query($consulta, $contexto)?->item(0);

            return $nodo ? trim($nodo->nodeValue) : '';
        };

        $nitNodo = $xp->query('//cac:AccountingSupplierParty//cac:PartyTaxScheme/cbc:CompanyID')?->item(0);

        $productos = [];
        $lineas = $xp->query('//cac:InvoiceLine | //cac:CreditNoteLine');
        foreach ($lineas as $linea) {
            $codigo = $val('cac:Item/cac:SellersItemIdentification/cbc:ID', $linea)
                ?: $val('cac:Item/cac:StandardItemIdentification/cbc:ID', $linea);

            $iva = 0.0;
            foreach ($xp->query('cac:TaxTotal/cac:TaxSubtotal', $linea) as $impuesto) {
                $esquema = $val('cac:TaxCategory/cac:TaxScheme/cbc:ID', $impuesto);
                if ($esquema === '' || $esquema === '01') {
                    $iva = $this->numero($val('cac:TaxCategory/cbc:Percent', $impuesto));
                }
            }

            $descuento = 0.0;
            foreach ($xp->query('cac:AllowanceCharge', $linea) as $cargo) {
                if (strtolower($val('cbc:ChargeIndicator', $cargo)) === 'false') {
                    $descuento += $this->numero($val('cbc:Amount', $cargo));
                }
            }

            $base = $this->numero($val('cac:Price/cbc:BaseQuantity', $linea)) ?: 1.0;

            $productos[] = [
                'linea'       => $val('cbc:ID', $linea),
                'codigo'      => $codigo,
                'descripcion' => trim($val('cac:Item/cbc:Description', $linea), '| '),
                'cantidad'    => $this->numero($val('cbc:InvoicedQuantity', $linea) ?: $val('cbc:CreditedQuantity', $linea)),
                'unidad'      => $val('cbc:InvoicedQuantity/@unitCode', $linea) ?: $val('cbc:CreditedQuantity/@unitCode', $linea),
                'precio'      => $this->numero($val('cac:Price/cbc:PriceAmount', $linea)) / $base,
                'iva'         => $iva,
                'descuento'   => $descuento,
                'total'       => $this->numero($val('cbc:LineExtensionAmount', $linea)),
            ];
        }

        return [
            'tipo'      => $dom->documentElement->localName,
            'numero'    => $val('/*/cbc:ID'),
            'fecha'     => $val('/*/cbc:IssueDate'),
            'nit'       => $nitNodo ? preg_replace('/\D/', '', $nitNodo->nodeValue) : '',
            'dv'        => $nitNodo instanceof \DOMElement ? $nitNodo->getAttribute('schemeID') : '',
            'proveedor' => $val('//cac:AccountingSupplierParty//cac:PartyTaxScheme/cbc:RegistrationName'),
            'subtotal'  => $this->numero($val('/*/cac:LegalMonetaryTotal/cbc:LineExtensionAmount')),
            'total'     => $this->numero($val('/*/cac:LegalMonetaryTotal/cbc:PayableAmount')),
            'productos' => $productos,
        ];
    }

    private function numero(string $texto): float
    {
        return is_numeric($texto) ? (float) $texto : 0.0;
    }
}
