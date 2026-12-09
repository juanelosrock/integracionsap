<?php

namespace Tests\Feature;

use App\Models\Documento;
use App\Models\User;
use App\Services\SapService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Tests\Support\CreaDocumentos;
use Tests\Support\SapFalso;
use Tests\TestCase;

/**
 * Botones y pantallas de la diferencia entre cantidad y recibido (SAP simulado).
 */
class DiferenciasControladorTest extends TestCase
{
    use RefreshDatabase;
    use CreaDocumentos;

    private SapFalso $sap;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();

        $this->sap = new SapFalso();
        $this->app->instance(SapService::class, $this->sap);

        foreach (['documentos.view', 'documentos.estado'] as $permiso) {
            Permission::create(['name' => $permiso]);
        }

        $this->actingAs(User::factory()->create()->givePermissionTo(['documentos.view', 'documentos.estado']));
    }

    public function test_el_boton_de_ingreso_continua_con_la_diferencia(): void
    {
        $origen = $this->origen([[30, 20]], ingresoRegistrado: false);

        $respuesta = $this->post(route('documentos.ingreso', $origen));

        $respuesta->assertSessionHas('success');
        $this->assertStringContainsString('Diferencia procesada', session('success'));
        $this->assertSame(2, Documento::count());
        $this->assertSame(['10'], array_column(
            $this->sap->ingresos[Documento::latest('id')->first()->numero]['to_MaterialDocumentItem']['results'],
            'QuantityInEntryUnit'
        ));
    }

    public function test_el_boton_de_diferencia_reintenta_desde_el_paso_que_fallo(): void
    {
        $origen = $this->origen([[30, 20]]);
        $this->sap->pedidoOk = false;

        $this->post(route('documentos.diferencia', $origen))->assertSessionHas('error');
        $this->assertStringContainsString('faulty items', session('error'));

        $this->sap->pedidoOk = true;
        $this->post(route('documentos.diferencia', $origen))->assertSessionHas('success');

        $this->assertSame(2, Documento::count(), 'el reintento reutiliza el mismo documento de diferencia');
    }

    public function test_el_detalle_muestra_la_traza_desde_el_original_y_desde_la_diferencia(): void
    {
        $origen = $this->origen([[30, 20], [5, 8]]);
        $this->post(route('documentos.diferencia', $origen));
        $hijo = Documento::where('documento_origen_id', $origen->id)->firstOrFail();

        $this->get(route('documentos.show', $origen))
            ->assertOk()
            ->assertSee('Diferencias entre cantidad y recibido')
            ->assertSee($hijo->numero)
            ->assertSee('Faltante')
            ->assertSee('Sobrante');

        $this->get(route('documentos.show', $hijo))
            ->assertOk()
            ->assertSee('se generó por la')
            ->assertSee($origen->numero)
            ->assertSee('Lo que se envió a SAP (pedido de compra)');
    }

    public function test_el_listado_marca_el_documento_de_diferencia(): void
    {
        $origen = $this->origen([[30, 20]]);
        $this->post(route('documentos.diferencia', $origen));

        $this->get(route('documentos.index'))
            ->assertOk()
            ->assertSee('Diferencia de ' . $origen->numero);
    }

    public function test_sin_el_permiso_de_estado_no_se_puede_procesar_la_diferencia(): void
    {
        $origen = $this->origen([[30, 20]]);
        $this->actingAs(User::factory()->create()->givePermissionTo('documentos.view'));

        $this->post(route('documentos.diferencia', $origen))->assertForbidden();
        $this->assertSame(1, Documento::count());
    }
}
