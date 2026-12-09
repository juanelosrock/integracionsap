<?php

namespace Tests\Feature;

use App\Models\Documento;
use App\Services\DiferenciasService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreaDocumentos;
use Tests\Support\SapFalso;
use Tests\TestCase;

/**
 * Diferencias entre cantidad y recibido: se genera un documento de diferencia con solo las
 * líneas que difieren (por el valor absoluto), su pedido de compra y su ingreso de mercancía.
 * SAP se simula: ninguna prueba llama a SAP.
 */
class DiferenciasTest extends TestCase
{
    use RefreshDatabase;
    use CreaDocumentos;

    private function sapFalso(): SapFalso
    {
        return new SapFalso();
    }

    public function test_solo_las_lineas_con_diferencia_van_al_pedido_y_al_ingreso_por_el_valor_absoluto(): void
    {
        $sap = $this->sapFalso();
        // 30 pedido / 20 recibido (falta 10), 10 / 10 (igual), 5 / 8 (sobran 3), 7 / sin informar
        $origen = $this->origen([[30, 20], [10, 10], [5, 8], [7, null]]);

        $r = (new DiferenciasService($sap))->procesar($origen);

        $this->assertSame('completo', $r['estado'], $r['mensaje']);
        $hijo = $r['documento'];

        // relación y copia de la cabecera
        $this->assertSame($origen->id, $hijo->documento_origen_id);
        $this->assertSame($hijo->id, $origen->fresh()->documentoDiferencia->id);
        $this->assertSame($origen->proveedor_id, $hijo->proveedor_id);
        $this->assertSame('S20G', $hijo->codigo_tienda);
        $this->assertStringContainsString($origen->numero, $hijo->observaciones);

        // solo las 2 líneas con diferencia, con cantidad = |diferencia| y el signo guardado
        $items = $hijo->items()->orderBy('id')->get();
        $this->assertCount(2, $items);
        $this->assertSame(['10.00', '3.00'], $items->pluck('cantidad')->all());
        $this->assertSame(['-10.00', '3.00'], $items->pluck('diferencia')->all());
        $this->assertSame($origen->items()->orderBy('id')->pluck('id')->only([0, 2])->values()->all(), $items->pluck('item_origen_id')->all());

        // pedido de la diferencia enviado y guardado como evidencia
        $this->assertSame([$hijo->numero], $sap->pedidos);
        $this->assertSame('enviado', $hijo->estado);

        // ingreso por la diferencia: posiciones 10 y 20 del pedido nuevo, valor absoluto
        $lineas = $sap->ingresos[$hijo->numero]['to_MaterialDocumentItem']['results'];
        $this->assertSame(['10', '20'], array_column($lineas, 'PurchaseOrderItem'));
        $this->assertSame(['10', '3'], array_column($lineas, 'QuantityInEntryUnit'));
        $this->assertTrue($hijo->ingresoRegistrado());
    }

    public function test_sin_diferencias_no_se_crea_nada(): void
    {
        $sap = $this->sapFalso();
        $origen = $this->origen([[30, 30], [10, null]]);

        $r = (new DiferenciasService($sap))->procesar($origen);

        $this->assertSame('sin_diferencia', $r['estado']);
        $this->assertTrue($r['ok']);
        $this->assertSame(1, Documento::count());
        $this->assertSame([], $sap->pedidos);
    }

    public function test_espera_a_que_el_ingreso_original_este_registrado(): void
    {
        $sap = $this->sapFalso();
        $origen = $this->origen([[30, 20]], ingresoRegistrado: false);

        $r = (new DiferenciasService($sap))->procesar($origen);

        $this->assertSame('pendiente_origen', $r['estado']);
        $this->assertFalse($r['ok']);
        $this->assertSame(1, Documento::count(), 'no se crea el documento de diferencia todavía');
        $this->assertSame([], $sap->pedidos);
    }

    public function test_un_documento_de_diferencia_no_genera_otra_diferencia(): void
    {
        $sap = $this->sapFalso();
        $servicio = new DiferenciasService($sap);
        $hijo = $servicio->procesar($this->origen([[30, 20]]))['documento'];

        $r = $servicio->procesar($hijo);

        $this->assertSame('omitido', $r['estado']);
        $this->assertSame(0, $servicio->lineasConDiferencia($hijo)->count());
        $this->assertSame(2, Documento::count());
    }

    public function test_si_el_pedido_falla_se_reintenta_sin_duplicar_el_documento(): void
    {
        $sap = $this->sapFalso();
        $sap->pedidoOk = false;
        $servicio = new DiferenciasService($sap);
        $origen = $this->origen([[30, 20]]);

        $r = $servicio->procesar($origen);

        $this->assertSame('pedido_error', $r['estado']);
        $this->assertStringContainsString('faulty items', $r['mensaje']);
        $this->assertSame('borrador', $r['documento']->estado);
        $this->assertSame([], $sap->ingresos, 'sin pedido no hay ingreso');

        $sap->pedidoOk = true;
        $r = $servicio->procesar($origen->fresh());

        $this->assertSame('completo', $r['estado'], $r['mensaje']);
        $this->assertSame(2, Documento::count(), 'el reintento reutiliza el mismo documento de diferencia');
        $this->assertCount(2, $sap->pedidos);
    }

    public function test_si_el_ingreso_falla_el_reintento_no_repite_el_pedido(): void
    {
        $sap = $this->sapFalso();
        $sap->ingresoOk = false;
        $servicio = new DiferenciasService($sap);
        $origen = $this->origen([[30, 20]]);

        $r = $servicio->procesar($origen);

        $this->assertSame('ingreso_error', $r['estado']);
        $this->assertStringContainsString('4500090001', $r['mensaje'], 'el pedido ya creado se informa');

        $sap->ingresoOk = true;
        $r = $servicio->procesar($origen->fresh());

        $this->assertSame('completo', $r['estado'], $r['mensaje']);
        $this->assertCount(1, $sap->pedidos, 'el pedido de la diferencia se crea una sola vez');
    }

    public function test_procesar_de_nuevo_un_caso_completo_no_vuelve_a_enviar_nada(): void
    {
        $sap = $this->sapFalso();
        $servicio = new DiferenciasService($sap);
        $origen = $this->origen([[30, 20]]);

        $servicio->procesar($origen);
        $r = $servicio->procesar($origen->fresh());

        $this->assertSame('completo', $r['estado']);
        $this->assertCount(1, $sap->pedidos);
        $this->assertCount(1, $sap->ingresos);
        $this->assertSame(2, Documento::count());
    }

    public function test_la_traza_se_dibuja_con_el_documento_de_diferencia(): void
    {
        $sap = $this->sapFalso();
        $origen = $this->origen([[30, 20], [5, 8]]);
        $hijo = (new DiferenciasService($sap))->procesar($origen)['documento'];

        $html = view('documentos._diferencias', [
            'origen' => $origen->fresh(),
            'hijo'   => $hijo->fresh()->load('items.itemOrigen'),
            'lineas' => collect(),
        ])->render();

        $this->assertStringContainsString($hijo->numero, $html);
        $this->assertStringContainsString($hijo->pedido_sap, $html);
        $this->assertStringContainsString('Faltante', $html);
        $this->assertStringContainsString('Sobrante', $html);
        $this->assertStringContainsString('Producto 1', $html);
    }
}
