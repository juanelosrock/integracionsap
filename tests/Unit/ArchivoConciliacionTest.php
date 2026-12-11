<?php

namespace Tests\Unit;

use App\Services\ArchivoConciliacion;
use Tests\TestCase;

/**
 * Lectura del archivo de facturas de ICG y generación de la plantilla (una sola hoja).
 */
class ArchivoConciliacionTest extends TestCase
{
    private array $temporales = [];

    protected function tearDown(): void
    {
        foreach ($this->temporales as $t) {
            @unlink($t);
        }
        parent::tearDown();
    }

    private function csv(string $contenido): string
    {
        $ruta = tempnam(sys_get_temp_dir(), 'conc_') . '.csv';
        file_put_contents($ruta, $contenido);
        $this->temporales[] = $ruta;

        return $ruta;
    }

    private function servicio(): ArchivoConciliacion
    {
        return new ArchivoConciliacion();
    }

    private function exigirZip(): void
    {
        if (! class_exists(\ZipArchive::class)) {
            $this->markTestSkipped('La extensión zip de PHP no está habilitada.');
        }
    }

    private const ENCABEZADO = "nit,proveedor,factura_proveedor,fecha_factura_proveedor,subtotal_factura,cod_articulo,articulo,unidad_medida,unidades,precio_unitario_sin_iva,dto_pct,iva_pct,total_linea_sin_iva\n";

    public function test_agrupa_las_lineas_por_factura_y_toma_los_datos_de_la_factura(): void
    {
        $r = $this->servicio()->leer($this->csv(
            self::ENCABEZADO
            . "900473679,PRACTIFRUIT SAS,PRA51322,2026-11-21,1092844,10560,ZANAHORIA PROCESADA,KG,3,7500,0,0,22500\n"
            . "900473679,PRACTIFRUIT SAS,PRA51322,2026-11-21,1092844,10948,HOJAS DE APIO,UN,2,1467.5,0,0,2935\n"
            . "890903939,POSTOBON SA,BE073381970,2026-11-19,137597,8033,COLOMBIANA PET 400,UN,15,1296.4,0,19,19446\n"
        ), 'csv');

        $this->assertCount(2, $r['facturas']);
        $this->assertSame([], $r['avisos']);
        $this->assertSame(3, $r['filas']);

        [$a, $b] = $r['facturas'];
        $this->assertSame('PRA51322', $a['numero']);
        $this->assertSame('900473679', $a['nit']);
        $this->assertSame('2026-11-21', $a['fecha']);
        $this->assertSame(1092844.0, $a['subtotal']);
        $this->assertFalse($a['subtotal_calculado']);
        $this->assertCount(2, $a['lineas']);
        $this->assertSame('10560', $a['lineas'][0]['cod_articulo']);
        $this->assertSame(3.0, $a['lineas'][0]['unidades']);
        $this->assertSame(22500.0, $a['lineas'][0]['total']);
        $this->assertSame(19.0, $b['lineas'][0]['iva']);
        $this->assertSame('ZANAHORIA PROCESADA', $a['lineas'][0]['descripcion_linea'], 'sin descripcion_linea se usa el nombre del artículo');
    }

    public function test_si_falta_el_subtotal_se_suma_de_las_lineas(): void
    {
        $r = $this->servicio()->leer($this->csv(
            self::ENCABEZADO
            . "900473679,P,F1,,,10560,A,KG,3,7500,0,0,22500\n"
            . "900473679,P,F1,,,10948,B,UN,2,1467.5,0,0,2935\n"
        ), 'csv');

        $this->assertSame(25435.0, $r['facturas'][0]['subtotal']);
        $this->assertTrue($r['facturas'][0]['subtotal_calculado']);
        $this->assertNull($r['facturas'][0]['fecha']);
    }

    public function test_ignora_las_filas_de_ejemplo_y_las_vacias_y_avisa_de_las_invalidas(): void
    {
        $r = $this->servicio()->leer($this->csv(
            self::ENCABEZADO
            . "900473679,P,EJEMPLO-1,2026-11-21,100,10560,A,KG,3,7500,0,0,22500\n"
            . ",,,,,,,,,,,,\n"
            . "900473679,P,F1,2026-11-21,100,10560,A,KG,3,7500,0,0,22500\n"
            . "900473679,P,F1,2026-11-21,100,,A,KG,3,7500,0,0,22500\n"
            . "900473679,P,F1,2026-11-21,100,10948,B,KG,abc,7500,0,0,22500\n"
            . ",P,F2,2026-11-21,100,10948,B,KG,2,7500,0,0,15000\n"
        ), 'csv');

        $this->assertCount(1, $r['facturas']);
        $this->assertCount(1, $r['facturas'][0]['lineas']);
        $this->assertCount(3, $r['avisos']);
        $this->assertStringContainsString('Fila 5', $r['avisos'][0]);
        $this->assertStringContainsString('cod_articulo', $r['avisos'][0]);
        $this->assertStringContainsString('unidades', $r['avisos'][1]);
        $this->assertStringContainsString('nit', $r['avisos'][2]);
    }

    public function test_acepta_punto_y_coma_decimales_con_coma_y_fechas_en_otros_formatos(): void
    {
        $r = $this->servicio()->leer($this->csv(
            "nit;factura_proveedor;fecha_factura_proveedor;cod_articulo;unidades;total_linea_sin_iva;precio_unitario_sin_iva\n"
            . "900.473.679;F1;21/11/2026;176;1,5;1.234,56;822,5\n"
            . "900.473.679;F1;46347;177;2;3.000.000;1500000\n"
        ), 'csv');

        $f = $r['facturas'][0];
        $this->assertSame('900473679', $f['nit']);
        $this->assertSame('2026-11-21', $f['fecha']);
        $this->assertSame(1.5, $f['lineas'][0]['unidades']);
        $this->assertSame(1234.56, $f['lineas'][0]['total']);
        $this->assertSame(822.5, $f['lineas'][0]['precio']);
        $this->assertSame(3000000.0, $f['lineas'][1]['total']);
    }

    public function test_el_encabezado_puede_tener_otro_orden_mayusculas_y_columnas_de_mas(): void
    {
        $r = $this->servicio()->leer($this->csv(
            "id_factura_icg,Total_Linea_Sin_IVA,COD_ARTICULO,Unidades,Factura_Proveedor,NIT,punto,referencia_icg\n"
            . "ICC-1,22500,10560,3,F1,900473679,LA 14,25144\n"
        ), 'csv');

        $this->assertSame('F1', $r['facturas'][0]['numero']);
        $this->assertSame(22500.0, $r['facturas'][0]['lineas'][0]['total']);
    }

    public function test_sin_las_columnas_obligatorias_explica_cuales_faltan(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('cod_articulo');

        $this->servicio()->leer($this->csv("nit,factura_proveedor,unidades,total_linea_sin_iva\n900,F1,2,100\n"), 'csv');
    }

    public function test_un_archivo_sin_facturas_o_de_otro_formato_se_rechaza(): void
    {
        try {
            $this->servicio()->leer($this->csv(self::ENCABEZADO), 'csv');
            $this->fail('debía rechazar el archivo vacío');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('no tiene filas', $e->getMessage());
        }

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('.xlsx o .csv');
        $this->servicio()->leer($this->csv('x'), 'pdf');
    }

    public function test_csv_en_windows_1252_se_convierte_a_utf8(): void
    {
        $contenido = mb_convert_encoding(self::ENCABEZADO . "900473679,PIMENTÓN SAS,F1,,,176,PIMENTÓN ROJO,KG,2,100,0,0,200\n", 'Windows-1252', 'UTF-8');

        $r = $this->servicio()->leer($this->csv($contenido), 'csv');

        $this->assertSame('PIMENTÓN ROJO', $r['facturas'][0]['lineas'][0]['articulo']);
    }

    public function test_la_plantilla_es_un_excel_de_una_sola_hoja_con_las_columnas_necesarias(): void
    {
        $this->exigirZip();

        $ruta = tempnam(sys_get_temp_dir(), 'plant_') . '.xlsx';
        file_put_contents($ruta, $this->servicio()->plantilla());
        $this->temporales[] = $ruta;

        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($ruta));
        $libro = simplexml_load_string($zip->getFromName('xl/workbook.xml'));
        $this->assertCount(1, $libro->sheets->sheet, 'una sola hoja');
        $this->assertSame('Lineas', (string) $libro->sheets->sheet[0]['name']);
        $zip->close();

        // todas las partes son XML bien formado (si no, Excel dice que el archivo está dañado)
        $zip->open($ruta);
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $this->assertNotFalse(simplexml_load_string($zip->getFromIndex($i)), 'XML mal formado en ' . $zip->getNameIndex($i));
        }
        $zip->close();
    }

    public function test_la_plantilla_se_lee_de_vuelta_y_sus_ejemplos_se_ignoran(): void
    {
        $this->exigirZip();

        $ruta = tempnam(sys_get_temp_dir(), 'plant_') . '.xlsx';
        file_put_contents($ruta, $this->servicio()->plantilla());
        $this->temporales[] = $ruta;

        // la plantilla solo trae filas de EJEMPLO: leerla tal cual no deja facturas, pero sí reconoce los encabezados
        try {
            $this->servicio()->leer($ruta, 'xlsx');
            $this->fail('sin datos reales debía avisar');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('no tiene filas de facturas', $e->getMessage());
        }
    }

    public function test_lee_un_xlsx_con_datos_y_numeros_de_serie_de_fecha(): void
    {
        $this->exigirZip();

        $ruta = $this->xlsxDePrueba();
        $r = $this->servicio()->leer($ruta, 'xlsx');

        $this->assertCount(1, $r['facturas']);
        $f = $r['facturas'][0];
        $this->assertSame('PRA51322', $f['numero']);
        $this->assertSame('2026-11-21', $f['fecha'], 'el número de serie de Excel se convierte a fecha');
        $this->assertSame(1092844.0, $f['subtotal']);
        $this->assertCount(2, $f['lineas']);
        $this->assertSame('10560', $f['lineas'][0]['cod_articulo']);
        $this->assertSame('ZANAHORIA PROCESADA', $f['lineas'][0]['articulo']);
        $this->assertSame(22500.0, $f['lineas'][0]['total']);
    }

    public function test_si_hay_una_hoja_lineas_se_lee_esa_aunque_no_sea_la_primera(): void
    {
        $this->exigirZip();

        $ruta = $this->xlsxDePrueba(conHojaPrevia: true);
        $r = $this->servicio()->leer($ruta, 'xlsx');

        $this->assertSame('PRA51322', $r['facturas'][0]['numero']);
    }

    /** Arma a mano un .xlsx como lo guarda Excel (textos compartidos, números y serie de fecha). */
    private function xlsxDePrueba(bool $conHojaPrevia = false): string
    {
        $textos = ['nit', 'factura_proveedor', 'fecha_factura_proveedor', 'subtotal_factura', 'cod_articulo', 'articulo', 'unidades', 'total_linea_sin_iva',
                   '900473679', 'PRA51322', 'ZANAHORIA PROCESADA', 'HOJAS DE APIO', 'Notas'];
        $sst = '<?xml version="1.0"?><sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . implode('', array_map(fn($t) => "<si><t>{$t}</t></si>", $textos)) . '</sst>';

        $fila = fn(int $r, array $celdas) => "<row r=\"{$r}\">" . implode('', $celdas) . '</row>';
        $s = fn(string $ref, int $i) => "<c r=\"{$ref}\" t=\"s\"><v>{$i}</v></c>";
        $n = fn(string $ref, $v) => "<c r=\"{$ref}\"><v>{$v}</v></c>";

        $datos = $fila(1, array_map(fn($i) => $s(chr(65 + $i) . '1', $i), range(0, 7)))
            . $fila(2, [$s('A2', 8), $s('B2', 9), $n('C2', 46347), $n('D2', 1092844), $n('E2', 10560), $s('F2', 10), $n('G2', 3), $n('H2', 22500)])
            . $fila(3, [$s('A3', 8), $s('B3', 9), $n('C3', 46347), $n('D3', 1092844), $n('E3', '10948.0'), $s('F3', 11), $n('G3', 2), $n('H3', 2935)]);
        $hoja = '<?xml version="1.0"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>' . $datos . '</sheetData></worksheet>';
        $otra = '<?xml version="1.0"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'
            . $fila(1, [$s('A1', 12)]) . '</sheetData></worksheet>';

        $hojas = $conHojaPrevia
            ? '<sheet name="Notas" sheetId="1" r:id="rId1"/><sheet name="Lineas" sheetId="2" r:id="rId2"/>'
            : '<sheet name="Hoja1" sheetId="1" r:id="rId1"/>';
        $rels = $conHojaPrevia
            ? '<Relationship Id="rId1" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Target="worksheets/sheet2.xml"/>'
            : '<Relationship Id="rId1" Target="/xl/worksheets/sheet1.xml"/>';

        $ruta = tempnam(sys_get_temp_dir(), 'x_') . '.xlsx';
        $this->temporales[] = $ruta;
        $zip = new \ZipArchive();
        $zip->open($ruta, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>' . $hojas . '</sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' . $rels . '</Relationships>');
        $zip->addFromString('xl/sharedStrings.xml', $sst);
        $zip->addFromString($conHojaPrevia ? 'xl/worksheets/sheet2.xml' : 'xl/worksheets/sheet1.xml', $hoja);
        if ($conHojaPrevia) {
            $zip->addFromString('xl/worksheets/sheet1.xml', $otra);
        }
        $zip->close();

        return $ruta;
    }
}
