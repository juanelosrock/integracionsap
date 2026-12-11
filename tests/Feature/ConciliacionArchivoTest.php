<?php

namespace Tests\Feature;

use App\Models\ItemReferencia;
use App\Models\Proveedor;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Spatie\Permission\Models\Permission;
use Tests\Support\FacturaCorreoFalsa;
use Tests\TestCase;

/**
 * Conciliar facturas desde un archivo de ICG: leer, procesar cada factura (correo + cruce),
 * proponer relaciones y guardarlas. Gmail e Items SAP se simulan.
 */
class ConciliacionArchivoTest extends TestCase
{
    use RefreshDatabase;
    use FacturaCorreoFalsa;

    private Proveedor $proveedor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->prepararItemsRemotos();

        Permission::create(['name' => 'proveedores.edit']);
        $this->actingAs(User::factory()->create()->givePermissionTo('proveedores.edit'));

        $this->proveedor = Proveedor::create(['codigo_sap' => '100', 'nombre' => 'PRACTIFRUIT SAS', 'nit' => '900473679']);
    }

    private function exigirZip(): void
    {
        if (! class_exists(\ZipArchive::class)) {
            $this->markTestSkipped('La extensión zip de PHP no está habilitada.');
        }
    }

    /** Factura de ICG con dos líneas (las mismas que trae el XML de prueba). */
    private function facturaIcg(array $cambios = []): array
    {
        return $cambios + [
            'nit' => '900473679', 'numero' => 'PRA51322', 'fecha' => '2026-11-21', 'subtotal' => 25435,
            'lineas' => [
                ['cod_articulo' => '10560', 'articulo' => 'ZANAHORIA PROCESADA', 'unidad_medida' => 'KG', 'unidades' => 3, 'precio' => 7500, 'dto' => 0, 'iva' => 0, 'total' => 22500],
                ['cod_articulo' => '10948', 'articulo' => 'HOJAS DE APIO', 'unidad_medida' => 'UN', 'unidades' => 2, 'precio' => 1467.5, 'dto' => 0, 'iva' => 0, 'total' => 2935],
            ],
        ];
    }

    private function xmlDeLaFactura(string $numero = 'PRA51322'): string
    {
        return $this->xmlFactura($numero, '900473679', '2026-11-21', 25435, [
            ['codigo' => 'SW017', 'desc' => 'Zanahoria Ondulada en Mitades', 'cant' => 3, 'unidad' => '94', 'precio' => 7500, 'total' => 22500],
            ['codigo' => 'SWK011', 'desc' => 'Hoja de Apio x 200 g', 'cant' => 2, 'unidad' => '94', 'precio' => 1467.5, 'total' => 2935],
        ]);
    }

    private function correoConLaFactura(): void
    {
        $this->conectarGmail();
        $this->fingirGmail(['original' => ['m1' => ['asunto' => '900473679;PRACTIFRUIT SAS;PRA51322;01', 'zip' => $this->zipBase64Url($this->xmlDeLaFactura())]]]);
    }

    private function procesar(?array $factura = null)
    {
        return $this->postJson(route('conciliacion.archivo.procesar'), $factura ?? $this->facturaIcg());
    }

    // ───────────────────────── procesar una factura ─────────────────────────

    public function test_procesa_una_factura_la_busca_en_el_correo_y_resuelve_cada_linea_a_un_item_sap(): void
    {
        $this->exigirZip();
        $this->correoConLaFactura();
        $this->crearItem('10560', 'ZANAHORIA PROCESADA', 'KG');
        $this->crearItem('10948', 'HOJAS DE APIO');

        $r = $this->procesar()->assertOk()->json();

        $this->assertSame('conciliada', $r['estado']);
        $this->assertSame($this->proveedor->id, $r['proveedor']['id']);
        $this->assertSame(['nit' => true, 'numero' => true, 'fecha' => true, 'subtotal' => true, 'n_lineas' => true], $r['cabecera']);
        $this->assertCount(2, $r['lineas']);

        $l = $r['lineas'][0];
        $this->assertSame('SW017', $l['xml']['codigo']);
        $this->assertSame('10560', $l['icg']['cod_articulo']);
        $this->assertSame('10560', $l['item']['codigo']);
        $this->assertSame('exacto', $l['tipo']);
        $this->assertSame('alta', $l['confianza']);
        $this->assertSame('nueva', $l['accion']);
        $this->assertSame('900473679;PRACTIFRUIT SAS;PRA51322;01', $r['correo']['asunto']);
    }

    public function test_si_el_original_no_esta_acepta_el_correo_reenviado(): void
    {
        $this->exigirZip();
        $this->conectarGmail();
        $this->fingirGmail([
            'original'  => [],
            'reenviado' => ['m9' => ['asunto' => 'Fwd: 900473679;PRACTIFRUIT SAS;PRA51322;01', 'zip' => $this->zipBase64Url($this->xmlDeLaFactura())]],
        ]);
        $this->crearItem('10560', 'ZANAHORIA PROCESADA');
        $this->crearItem('10948', 'HOJAS DE APIO');

        $r = $this->procesar()->assertOk()->json();

        $this->assertSame('conciliada', $r['estado']);
        $this->assertSame('Fwd: 900473679;PRACTIFRUIT SAS;PRA51322;01', $r['correo']['asunto']);
    }

    public function test_sin_correo_o_sin_xml_lo_informa_sin_romper_el_proceso(): void
    {
        $this->exigirZip();
        $this->conectarGmail();

        $this->fingirGmail(['original' => [], 'reenviado' => []]);
        $this->assertSame('no_encontrada', $this->procesar()->assertOk()->json('estado'));

        $this->fingirGmail(['original' => ['m1' => ['asunto' => 'PRA51322', 'zip' => null]]]);
        $r = $this->procesar()->assertOk()->json();
        $this->assertSame('sin_xml', $r['estado']);
        $this->assertFalse($r['fatal']);
    }

    public function test_sin_cuenta_de_gmail_conectada_el_error_es_fatal_para_detener_el_lote(): void
    {
        $r = $this->procesar()->assertOk()->json();

        $this->assertSame('error', $r['estado']);
        $this->assertTrue($r['fatal']);
        $this->assertStringContainsString('Gmail', $r['mensaje']);
    }

    public function test_cada_linea_dice_que_hacer_segun_el_proveedor_el_item_y_las_relaciones_existentes(): void
    {
        $this->exigirZip();
        $this->correoConLaFactura();
        $zanahoria = $this->crearItem('10560', 'ZANAHORIA PROCESADA', 'KG');
        // 10948 no existe en Items SAP

        // la referencia SW017 ya está relacionada con otro item; SWK011 no tiene item
        $otro = $this->crearItem('999', 'OTRO PRODUCTO');
        ItemReferencia::create(['proveedor_id' => $this->proveedor->id, 'referencia' => 'SW017', 'item_id' => $otro->ID, 'factor_conversion' => 1]);

        $r = $this->procesar()->assertOk()->json();
        $this->assertSame(['distinta', 'sin_item'], array_column($r['lineas'], 'accion'));

        // ahora SW017 apunta al mismo item que el cruce
        ItemReferencia::where('referencia', 'SW017')->update(['item_id' => $zanahoria->ID]);
        $this->assertSame('ya_relacionada', $this->procesar()->json('lineas.0.accion'));

        // proveedor que no está en la plataforma
        $this->assertSame(['sin_proveedor', 'sin_proveedor'], array_column($this->procesar($this->facturaIcg(['nit' => '800000001']))->json('lineas'), 'accion'));
    }

    public function test_los_datos_de_icg_que_no_cuadran_con_el_xml_se_marcan_en_la_cabecera(): void
    {
        $this->exigirZip();
        $this->correoConLaFactura();
        $this->crearItem('10560', 'ZANAHORIA PROCESADA');
        $this->crearItem('10948', 'HOJAS DE APIO');

        $cab = $this->procesar($this->facturaIcg(['fecha' => '2026-11-30', 'subtotal' => 99999]))->json('cabecera');

        $this->assertFalse($cab['fecha']);
        $this->assertFalse($cab['subtotal']);
        $this->assertTrue($cab['nit']);
        $this->assertTrue($cab['numero']);
    }

    public function test_procesar_valida_los_datos_que_recibe(): void
    {
        $this->postJson(route('conciliacion.archivo.procesar'), ['nit' => '900473679'])->assertStatus(422)->assertJsonValidationErrors(['numero', 'lineas']);
        $this->postJson(route('conciliacion.archivo.procesar'), $this->facturaIcg(['lineas' => []]))->assertStatus(422);
    }

    // ───────────────────────── leer el archivo ─────────────────────────

    public function test_lee_el_archivo_subido_y_resume_los_proveedores_que_estan_en_la_plataforma(): void
    {
        $csv = "nit,proveedor,factura_proveedor,cod_articulo,unidades,total_linea_sin_iva\n"
            . "900473679,PRACTIFRUIT SAS,PRA1,10560,3,22500\n"
            . "900473679,PRACTIFRUIT SAS,PRA2,10948,2,2935\n"
            . "800000001,OTRO PROVEEDOR,OP1,10560,1,100\n";

        $r = $this->postJson(route('conciliacion.archivo.leer'), ['archivo' => UploadedFile::fake()->createWithContent('facturas.csv', $csv)])
            ->assertOk()->json();

        $this->assertCount(3, $r['facturas']);
        $this->assertSame(3, $r['filas']);
        $this->assertSame(['900473679', '800000001'], array_column($r['proveedores'], 'nit'));
        $this->assertTrue($r['proveedores'][0]['en_plataforma']);
        $this->assertSame($this->proveedor->id, $r['proveedores'][0]['proveedor_id']);
        $this->assertSame(2, $r['proveedores'][0]['facturas']);
        $this->assertFalse($r['proveedores'][1]['en_plataforma']);
    }

    public function test_un_archivo_invalido_se_rechaza_con_un_mensaje_claro(): void
    {
        $this->postJson(route('conciliacion.archivo.leer'), ['archivo' => UploadedFile::fake()->createWithContent('x.csv', "a,b\n1,2\n")])
            ->assertStatus(422)->assertJsonPath('error', fn($m) => str_contains($m, 'columnas obligatorias'));

        $this->postJson(route('conciliacion.archivo.leer'), ['archivo' => UploadedFile::fake()->createWithContent('x.pdf', 'x')])
            ->assertStatus(422)->assertJsonValidationErrors('archivo');

        $this->postJson(route('conciliacion.archivo.leer'), [])->assertStatus(422)->assertJsonValidationErrors('archivo');
    }

    // ───────────────────────── propuestas ─────────────────────────

    private function linea(string $codigo, int $itemId, string $itemCodigo, array $extra = []): array
    {
        return $extra + [
            'proveedor_id' => $this->proveedor->id, 'proveedor' => 'PRACTIFRUIT SAS', 'factura' => 'F' . random_int(1, 99999),
            'codigo' => $codigo, 'descripcion' => "Producto {$codigo}", 'unidad' => '94', 'precio' => 1000,
            'item_id' => $itemId, 'item_codigo' => $itemCodigo, 'item_descripcion' => "Item {$itemCodigo}",
            'tipo' => 'exacto', 'confianza' => 'alta', 'factor' => null,
        ];
    }

    private function propuestas(array $lineas): array
    {
        $r = $this->postJson(route('conciliacion.archivo.propuestas'), ['lineas' => $lineas])->assertOk()->json('propuestas');

        return collect($r)->keyBy('codigo')->all();
    }

    public function test_las_propuestas_juntan_las_lineas_por_codigo_y_preseleccionan_solo_lo_seguro(): void
    {
        $a = $this->crearItem('A1', 'a');
        $b = $this->crearItem('B1', 'b');

        $p = $this->propuestas([
            $this->linea('CODA', $a->ID, 'A1'),
            $this->linea('CODA', $a->ID, 'A1'),
            $this->linea('CODB', $b->ID, 'B1', ['confianza' => 'media']),
        ]);

        $this->assertSame('nueva', $p['CODA']['estado']);
        $this->assertSame(2, $p['CODA']['veces']);
        $this->assertSame('alta', $p['CODA']['confianza']);
        $this->assertEquals(1.0, $p['CODA']['factor']);
        $this->assertTrue($p['CODA']['seleccionable']);
        $this->assertTrue($p['CODA']['seleccionada'], 'lo de confianza alta viene marcado');

        $this->assertTrue($p['CODB']['seleccionable']);
        $this->assertFalse($p['CODB']['seleccionada'], 'lo de confianza media se revisa a mano');
    }

    public function test_un_codigo_que_se_cruza_con_varios_articulos_es_un_conflicto(): void
    {
        $a = $this->crearItem('A1', 'a');
        $b = $this->crearItem('B1', 'b');

        $p = $this->propuestas([$this->linea('001', $a->ID, 'A1'), $this->linea('001', $b->ID, 'B1'), $this->linea('001', $b->ID, 'B1')]);

        $this->assertSame('conflicto', $p['001']['estado']);
        $this->assertFalse($p['001']['seleccionable']);
        $this->assertStringContainsString('2 artículos distintos', $p['001']['motivo']);
        $this->assertSame('B1', $p['001']['item_codigo'], 'se muestra el más votado');
    }

    public function test_el_factor_de_conversion_se_fija_solo_si_es_estable(): void
    {
        $a = $this->crearItem('A1', 'a');
        $b = $this->crearItem('B1', 'b');
        $c = $this->crearItem('C1', 'c');

        $p = $this->propuestas([
            // estable en dos facturas
            $this->linea('EST', $a->ID, 'A1', ['tipo' => 'conversion', 'confianza' => 'media', 'factor' => 0.5]),
            $this->linea('EST', $a->ID, 'A1', ['tipo' => 'conversion', 'confianza' => 'media', 'factor' => 0.5]),
            // cambia en cada factura (por peso)
            $this->linea('VAR', $b->ID, 'B1', ['tipo' => 'conversion', 'confianza' => 'media', 'factor' => 0.43]),
            $this->linea('VAR', $b->ID, 'B1', ['tipo' => 'conversion', 'confianza' => 'media', 'factor' => 0.54]),
            // una sola observación
            $this->linea('UNA', $c->ID, 'C1', ['tipo' => 'conversion', 'confianza' => 'media', 'factor' => 0.1]),
        ]);

        $this->assertSame('nueva', $p['EST']['estado']);
        $this->assertSame(0.5, $p['EST']['factor']);
        $this->assertNull($p['EST']['nota']);

        $this->assertSame('conflicto', $p['VAR']['estado']);
        $this->assertStringContainsString('cambia entre facturas', $p['VAR']['motivo']);

        $this->assertSame('nueva', $p['UNA']['estado']);
        $this->assertSame(0.1, $p['UNA']['factor']);
        $this->assertNotNull($p['UNA']['nota']);
        $this->assertFalse($p['UNA']['seleccionada'], 'un factor visto una sola vez se confirma a mano');
    }

    public function test_un_item_solo_puede_tener_una_referencia_por_proveedor(): void
    {
        $y = $this->crearItem('Y1', 'y');
        $z = $this->crearItem('Z1', 'z');
        ItemReferencia::create(['proveedor_id' => $this->proveedor->id, 'referencia' => 'VIEJA', 'item_id' => $z->ID, 'factor_conversion' => 1]);

        $p = $this->propuestas([
            // dos códigos del mismo archivo compiten por el item Y: gana el que tiene más evidencia
            $this->linea('E', $y->ID, 'Y1'), $this->linea('E', $y->ID, 'Y1'), $this->linea('E', $y->ID, 'Y1'),
            $this->linea('F', $y->ID, 'Y1'),
            // el item Z ya tiene otra referencia guardada
            $this->linea('G', $z->ID, 'Z1'),
        ]);

        $this->assertSame('nueva', $p['E']['estado']);
        $this->assertSame('conflicto', $p['F']['estado']);
        $this->assertStringContainsString('código E', $p['F']['motivo']);
        $this->assertSame('conflicto', $p['G']['estado']);
        $this->assertStringContainsString('referencia VIEJA', $p['G']['motivo']);
    }

    public function test_lo_que_ya_esta_relacionado_no_se_vuelve_a_proponer(): void
    {
        $a = $this->crearItem('A1', 'a');
        $b = $this->crearItem('B1', 'b');
        ItemReferencia::create(['proveedor_id' => $this->proveedor->id, 'referencia' => 'IGUAL', 'item_id' => $a->ID, 'factor_conversion' => 1]);
        ItemReferencia::create(['proveedor_id' => $this->proveedor->id, 'referencia' => 'OTRA', 'item_id' => $b->ID, 'factor_conversion' => 1]);

        $p = $this->propuestas([$this->linea('IGUAL', $a->ID, 'A1'), $this->linea('OTRA', $a->ID, 'A1')]);

        $this->assertSame('ya_existe', $p['IGUAL']['estado']);
        $this->assertFalse($p['IGUAL']['seleccionable']);
        $this->assertSame('conflicto', $p['OTRA']['estado']);
        $this->assertStringContainsString('otro item (B1', $p['OTRA']['motivo']);
    }

    // ───────────────────────── guardar ─────────────────────────

    public function test_guarda_las_relaciones_elegidas_y_omite_las_que_chocan(): void
    {
        $a = $this->crearItem('A1', 'a');
        $b = $this->crearItem('B1', 'b');
        $c = $this->crearItem('C1', 'c');
        ItemReferencia::create(['proveedor_id' => $this->proveedor->id, 'referencia' => 'YA', 'item_id' => $c->ID, 'factor_conversion' => 1]);

        $fila = fn(string $codigo, int $item, array $extra = []) => $extra + [
            'proveedor_id' => $this->proveedor->id, 'codigo' => $codigo, 'item_id' => $item,
            'unidad_proveedor' => '94', 'factor' => 1, 'precio' => 1500.5,
        ];

        $r = $this->postJson(route('conciliacion.archivo.aplicar'), ['filas' => [
            $fila('OK1', $a->ID),
            $fila('OK2', $b->ID, ['factor' => 0.5]),
            $fila('YA', $a->ID),                                  // la referencia ya existe
            $fila('OTRA', $c->ID),                                // el item ya tiene otra referencia
            $fila('SINITEM', 99999),                              // el item no existe
            $fila('SINPROV', $a->ID, ['proveedor_id' => 99999]),  // el proveedor no existe
        ]])->assertOk()->json();

        $this->assertSame(2, $r['guardadas']);
        $this->assertSame(['YA', 'OTRA', 'SINITEM', 'SINPROV'], array_column($r['omitidas'], 'codigo'));

        $ok2 = ItemReferencia::equivalente($this->proveedor->id, 'OK2');
        $this->assertSame($b->ID, (int) $ok2->item_id);
        $this->assertSame('0.5000', (string) $ok2->factor_conversion);
        $this->assertSame('1500.50', (string) ItemReferencia::equivalente($this->proveedor->id, 'OK1')->precio_unitario);
        $this->assertSame(3, ItemReferencia::count(), 'la que ya existía más las 2 nuevas');
    }

    public function test_guardar_valida_el_factor(): void
    {
        $this->postJson(route('conciliacion.archivo.aplicar'), ['filas' => [
            ['proveedor_id' => $this->proveedor->id, 'codigo' => 'X', 'item_id' => 1, 'factor' => 0],
        ]])->assertStatus(422)->assertJsonValidationErrors('filas.0.factor');
    }

    // ───────────────────────── pantalla, plantilla y permisos ─────────────────────────

    public function test_la_pantalla_se_muestra_con_el_enlace_a_la_plantilla(): void
    {
        $this->get(route('conciliacion.archivo'))
            ->assertOk()
            ->assertSee('Conciliar desde un archivo')
            ->assertSee(route('conciliacion.archivo.plantilla'), false)
            ->assertSee('factura_proveedor');
    }

    public function test_descarga_la_plantilla_como_un_excel(): void
    {
        $this->exigirZip();

        $r = $this->get(route('conciliacion.archivo.plantilla'))->assertOk();

        $this->assertStringContainsString('spreadsheetml.sheet', $r->headers->get('Content-Type'));
        $this->assertStringContainsString('plantilla_conciliacion_facturas.xlsx', $r->headers->get('Content-Disposition'));
        $this->assertStringStartsWith('PK', $r->getContent(), 'un .xlsx es un ZIP');
    }

    public function test_sin_el_permiso_de_proveedores_no_se_puede_conciliar(): void
    {
        $this->actingAs(User::factory()->create());

        $this->get(route('conciliacion.archivo'))->assertForbidden();
        $this->get(route('conciliacion.archivo.plantilla'))->assertForbidden();
        $this->postJson(route('conciliacion.archivo.procesar'), $this->facturaIcg())->assertForbidden();
        $this->postJson(route('conciliacion.archivo.aplicar'), ['filas' => []])->assertForbidden();
    }
}
