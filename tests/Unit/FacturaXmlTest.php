<?php

namespace Tests\Unit;

use App\Services\FacturaXml;
use PHPUnit\Framework\TestCase;
use Tests\Support\FacturaCorreoFalsa;

/**
 * Lectura del XML de la factura electrónica (AttachedDocument con la factura en un CDATA).
 */
class FacturaXmlTest extends TestCase
{
    use FacturaCorreoFalsa;

    private array $lineas = [
        ['codigo' => 'SW017', 'desc' => 'Zanahoria Ondulada en Mitades', 'cant' => 3, 'unidad' => '94', 'precio' => 7500, 'total' => 22500],
        ['codigo' => 'SWK008', 'desc' => 'Zanahoria en Julianas 3X3', 'cant' => 15.5, 'unidad' => 'KGM', 'precio' => 6307, 'total' => 97759, 'iva' => 19],
    ];

    public function test_lee_la_cabecera_y_las_lineas_de_una_factura_dentro_de_un_attached_document(): void
    {
        $f = (new FacturaXml())->parsear($this->xmlFactura('PRA51322', '900473679', '2026-11-21', 120259, $this->lineas));

        $this->assertArrayNotHasKey('error', $f);
        $this->assertSame('Invoice', $f['tipo']);
        $this->assertSame('PRA51322', $f['numero']);
        $this->assertSame('2026-11-21', $f['fecha']);
        $this->assertSame('900473679', $f['nit']);
        $this->assertSame('4', $f['dv']);
        $this->assertSame('PRACTIFRUIT SAS', $f['proveedor']);
        $this->assertSame(120259.0, $f['subtotal']);

        $this->assertCount(2, $f['productos']);
        $this->assertSame('SW017', $f['productos'][0]['codigo']);
        $this->assertSame('Zanahoria Ondulada en Mitades', $f['productos'][0]['descripcion']);
        $this->assertSame(3.0, $f['productos'][0]['cantidad']);
        $this->assertSame('94', $f['productos'][0]['unidad']);
        $this->assertSame(7500.0, $f['productos'][0]['precio']);
        $this->assertSame(22500.0, $f['productos'][0]['total']);
        $this->assertSame(0.0, $f['productos'][0]['iva']);
        $this->assertSame(15.5, $f['productos'][1]['cantidad']);
        $this->assertSame('KGM', $f['productos'][1]['unidad']);
        $this->assertSame(19.0, $f['productos'][1]['iva']);
    }

    public function test_tambien_lee_una_factura_sin_el_contenedor(): void
    {
        $adjunto = $this->xmlFactura('F1', '900473679', '2026-11-21', 22500, [$this->lineas[0]]);
        preg_match('/<!\[CDATA\[(.*)\]\]>/s', $adjunto, $m);

        $f = (new FacturaXml())->parsear($m[1]);

        $this->assertSame('F1', $f['numero']);
        $this->assertCount(1, $f['productos']);
    }

    public function test_reconoce_una_nota_credito(): void
    {
        $f = (new FacturaXml())->parsear($this->xmlFactura('NC1', '900473679', '2026-11-21', 100, [$this->lineas[0]], raiz: 'CreditNote'));

        $this->assertSame('CreditNote', $f['tipo']);
        $this->assertSame('NC1', $f['numero']);
    }

    public function test_un_xml_ilegible_devuelve_un_error_en_lugar_de_fallar(): void
    {
        $f = (new FacturaXml())->parsear('esto no es xml');

        $this->assertArrayHasKey('error', $f);
    }

    public function test_el_precio_se_divide_por_la_cantidad_base(): void
    {
        $xml = str_replace('</cbc:PriceAmount>', '</cbc:PriceAmount><cbc:BaseQuantity unitCode="94">10</cbc:BaseQuantity>',
            $this->xmlFactura('F2', '900473679', '2026-11-21', 100, [['codigo' => 'X', 'desc' => 'D', 'cant' => 10, 'unidad' => '94', 'precio' => 1000, 'total' => 1000]]));

        $f = (new FacturaXml())->parsear($xml);

        $this->assertSame(100.0, $f['productos'][0]['precio']);
    }
}
