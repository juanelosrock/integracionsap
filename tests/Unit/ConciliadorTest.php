<?php

namespace Tests\Unit;

use App\Services\Conciliador;
use PHPUnit\Framework\TestCase;

/**
 * Cruce de las líneas del XML de una factura con las líneas con que ICG la registró.
 */
class ConciliadorTest extends TestCase
{
    private function icg(string $cod, string $articulo, float $unidades, float $total, string $um = 'UN', ?float $precio = null, float $iva = 0): array
    {
        return [
            'cod_articulo' => $cod, 'articulo' => $articulo, 'descripcion_linea' => $articulo, 'unidad_medida' => $um,
            'unidades' => $unidades, 'precio' => $precio ?? ($unidades ? $total / $unidades : 0), 'dto' => 0.0, 'iva' => $iva, 'total' => $total,
        ];
    }

    private function xml(string $codigo, string $desc, float $cant, float $total, string $unidad = '94', ?float $precio = null, float $iva = 0): array
    {
        return [
            'linea' => '1', 'codigo' => $codigo, 'descripcion' => $desc, 'cantidad' => $cant, 'unidad' => $unidad,
            'precio' => $precio ?? ($cant ? $total / $cant : 0), 'iva' => $iva, 'total' => $total,
        ];
    }

    private function cruzar(array $xml, array $icg, array $priors = []): array
    {
        return array_values(array_filter((new Conciliador())->cruzar($xml, $icg, $priors), fn($k) => $k['xml']));
    }

    public function test_el_valor_y_la_cantidad_iguales_dan_un_cruce_exacto_de_confianza_alta(): void
    {
        $r = $this->cruzar(
            [$this->xml('P1', 'Aguacate Choquette', 5, 50000), $this->xml('P2', 'Mango Tommy', 2, 17600)],
            [$this->icg('1661', 'MANGO TOMY', 2, 17600), $this->icg('1760', 'AGUACATE', 5, 50000)]
        );

        $this->assertSame(['1760', '1661'], array_map(fn($k) => $k['icg']['cod_articulo'], $r));
        $this->assertSame(['exacto', 'exacto'], array_column($r, 'tipo'));
        $this->assertSame(['alta', 'alta'], array_column($r, 'confianza'));
        $this->assertSame(0, $r[0]['empates']);
    }

    public function test_dos_lineas_con_la_misma_cantidad_y_valor_quedan_en_confianza_media(): void
    {
        $xml = [$this->xml('23206', 'PEPSI CERO PET 400 ML', 90, 116677), $this->xml('31947', 'PEPSI S.I 400 ML', 90, 116677)];
        $icg = [$this->icg('8112', 'PEPSI PET 400', 90, 116677), $this->icg('8107', 'PEPSI LIGHT PET 400', 90, 116677)];

        $r = $this->cruzar($xml, $icg);

        $this->assertSame(['media', 'media'], array_column($r, 'confianza'), 'con números idénticos la elección es ambigua');
        $this->assertSame([1, 1], array_column($r, 'empates'));
    }

    public function test_una_relacion_ya_conocida_desempata_cuando_los_numeros_no_alcanzan(): void
    {
        $xml = [$this->xml('23206', 'PEPSI CERO PET 400 ML', 90, 116677), $this->xml('31947', 'PEPSI S.I 400 ML', 90, 116677)];
        $icg = [$this->icg('8107', 'PEPSI LIGHT PET 400', 90, 116677), $this->icg('8112', 'PEPSI PET 400', 90, 116677)];

        // el usuario ya había relacionado a mano 31947 con el artículo 8112
        $r = $this->cruzar($xml, $icg, ['31947' => '8112']);

        $this->assertSame('8112', $r[1]['icg']['cod_articulo']);
        $this->assertSame('8107', $r[0]['icg']['cod_articulo']);
    }

    public function test_varias_lineas_del_xml_que_icg_registro_como_una_se_reconocen_por_la_suma(): void
    {
        // ICG sumó las dos zanahorias (12 + 17 = 29) en una sola línea
        $xml = [
            $this->xml('00895', 'SR WOK ZANAHORIA CUBOS', 12, 89784),
            $this->xml('00898', 'SR WOK ZANAHORIA JULIANA', 17, 127194),
            $this->xml('00133', 'SR WOK BROCOLI FLORETES', 15, 193815),
        ];
        $icg = [$this->icg('10560', 'ZANAHORIA PROCESADA', 29, 216978), $this->icg('10554', 'BROCOLI PROCESADO', 15, 193815)];

        $r = $this->cruzar($xml, $icg);

        $this->assertSame(['agrupada', 'agrupada', 'exacto'], array_column($r, 'tipo'));
        $this->assertSame(['10560', '10560', '10554'], array_map(fn($k) => $k['icg']['cod_articulo'], $r));
        $this->assertSame(1.0, $r[0]['factor']);
        $this->assertSame([0, 1], $r[0]['grupo']);
        $this->assertSame('media', $r[0]['confianza']);
    }

    public function test_si_el_valor_casa_pero_la_unidad_cambia_es_una_conversion_con_su_factor(): void
    {
        // el proveedor factura 14 unidades y ICG registró 7,5 kg por el mismo valor
        $r = $this->cruzar([$this->xml('A1', 'AGUACATE EXTRA UNIDAD', 14, 105000, '94')], [$this->icg('1760', 'AGUACATE', 7.5, 105000, 'KG')]);

        $this->assertSame('conversion', $r[0]['tipo']);
        $this->assertSame(0.535714, $r[0]['factor']);
        $this->assertSame('media', $r[0]['confianza']);
    }

    public function test_una_diferencia_pequena_de_cantidad_en_la_misma_unidad_no_es_una_conversion(): void
    {
        $r = $this->cruzar([$this->xml('1257', 'Jengibre', 0.34, 3531, 'KGM')], [$this->icg('361', 'JENGIBRE EN RAIZ', 0.33, 3531, 'KG')]);

        $this->assertSame('diferencia_cantidad', $r[0]['tipo']);
        $this->assertSame('361', $r[0]['icg']['cod_articulo']);
    }

    public function test_la_linea_de_ajuste_al_peso_de_icg_no_es_un_producto(): void
    {
        $todo = (new Conciliador())->cruzar(
            [$this->xml('272855', 'YERBABUENA FRESCA', 1, 1345)],
            [$this->icg('14587', 'HIERBABUENA', 0.04, 1345, 'KG'), $this->icg('3883', 'AJUSTE AL PESO', -1, -1)]
        );

        $this->assertSame('14587', $todo[0]['icg']['cod_articulo']);
        $this->assertSame('ajuste_icg', $todo[1]['tipo']);
        $this->assertNull($todo[1]['xml']);
    }

    public function test_una_linea_sin_contraparte_queda_sin_cruce(): void
    {
        $r = $this->cruzar([$this->xml('Z9', 'PRODUCTO RARO', 3, 9999)], [$this->icg('1', 'OTRA COSA', 1, 100)]);

        $this->assertSame('sin_match', $r[0]['tipo']);
        $this->assertNull($r[0]['icg']);
    }

    public function test_la_cabecera_tolera_ceros_guiones_digito_de_verificacion_y_un_peso_de_redondeo(): void
    {
        $c = new Conciliador();
        $xml = ['nit' => '900473679', 'dv' => '4', 'numero' => 'PRA-0051322', 'fecha' => '2026-11-21', 'subtotal' => 1092844.0, 'productos' => [[], []]];

        $icg = ['nit' => '900.473.679', 'numero' => 'pra51322', 'fecha' => '2026-11-21', 'subtotal' => 1092845.0, 'lineas' => [['articulo' => 'A'], ['articulo' => 'B']]];
        $this->assertSame(['nit' => true, 'numero' => true, 'fecha' => true, 'subtotal' => true, 'n_lineas' => true], $c->validarCabecera($icg, $xml));

        // NIT del XML con el DV pegado, y datos que no vinieron en el archivo (no se pueden comprobar)
        $this->assertTrue($c->validarCabecera(['nit' => '900473679', 'numero' => 'PRA51322', 'lineas' => []] + $icg, ['nit' => '9004736794'] + $xml)['nit']);
        $sinDatos = $c->validarCabecera(['nit' => '900473679', 'numero' => 'PRA51322', 'fecha' => null, 'subtotal' => null, 'lineas' => []], $xml);
        $this->assertNull($sinDatos['fecha']);
        $this->assertNull($sinDatos['subtotal']);

        // diferencias reales
        $mal = $c->validarCabecera(['nit' => '800000000', 'numero' => 'OTRA1', 'fecha' => '2026-11-22', 'subtotal' => 999999.0, 'lineas' => []], $xml);
        $this->assertSame(['nit' => false, 'numero' => false, 'fecha' => false, 'subtotal' => false, 'n_lineas' => false], $mal);
    }

    public function test_normaliza_numeros_de_factura(): void
    {
        $this->assertSame('FE12', Conciliador::normNumero('fe-0012'));
        $this->assertSame('DP56186669', Conciliador::normNumero('DP56186669'));
        $this->assertSame('143', Conciliador::normNumero('0143'));
        $this->assertSame('4380437643814379', Conciliador::normNumero('4380-4376-4381-4379'));
    }
}
