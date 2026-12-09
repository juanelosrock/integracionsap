<?php

namespace Tests\Unit;

use App\Models\Documento;
use App\Models\DocumentoItem;
use App\Services\SapService;
use Carbon\Carbon;
use Tests\TestCase;

/**
 * Paso 2 de la integración: ingreso de mercancía contra el pedido de compra.
 * Solo se prueba la lógica pura (armado del mensaje y lectura de respuestas):
 * ninguna prueba llama a SAP ni toca la BD.
 */
class IngresoMercanciaTest extends TestCase
{
    private function posicion(string $pos, string $material, string $unidad = 'UN'): array
    {
        return [
            'PurchaseOrderItem'         => $pos,
            'Material'                  => $material,
            'Plant'                     => 'S026',
            'StorageLocation'           => 'SWAG',
            'PurchaseOrderQuantityUnit' => $unidad,
        ];
    }

    /**
     * @param array<int, float|null> $cantidades cantidad de cada línea (la que va a SAP)
     * @param array<int, float|null> $recibidos  "recibido" de cada línea (no debe influir en el ingreso)
     */
    private function documento(array $cantidades, ?string $pedido = '4500047250', array $recibidos = []): Documento
    {
        $items = collect();
        $posiciones = [];

        foreach ($cantidades as $i => $cantidad) {
            $items->push(new DocumentoItem(['cantidad' => $cantidad, 'recibido' => $recibidos[$i] ?? null]));
            $posiciones[] = $this->posicion((string) (($i + 1) * 10), 'MAT' . ($i + 1));
        }

        // los ids simulan el orden de creación en la BD
        $items->each(fn($item, $i) => $item->id = $i + 1);

        $documento = new Documento([
            'numero'        => 'DOC-2026-0027',
            'sap_respuesta' => $pedido
                ? ['PurchaseOrder' => $pedido, '_PurchaseOrderItem' => $posiciones]
                : null,
        ]);
        $documento->setRelation('items', $items);

        return $documento;
    }

    private function servicio(): SapService
    {
        return new SapService();
    }

    public function test_arma_el_ingreso_contra_el_pedido_con_la_estructura_de_sap(): void
    {
        $payload = $this->servicio()->construirPayloadIngreso(
            $this->documento([12, 30]),
            Carbon::parse('2026-12-02')
        );

        $this->assertSame('2026-12-02T00:00:00', $payload['PostingDate']);
        $this->assertSame('01', $payload['GoodsMovementCode']);
        $this->assertSame('4500047250', $payload['ReferenceDocument']);

        $lineas = $payload['to_MaterialDocumentItem']['results'];
        $this->assertCount(2, $lineas);
        $this->assertSame([
            'Plant'                   => 'S026',
            'StorageLocation'         => 'SWAG',
            'GoodsMovementType'       => '101',
            'PurchaseOrder'           => '4500047250',
            'PurchaseOrderItem'       => '10',
            'Material'                => 'MAT1',
            'QuantityInEntryUnit'     => '12',
            'GoodsMovementRefDocType' => 'B',
            'EntryUnit'               => 'UN',
        ], $lineas[0]);
        $this->assertSame('20', $lineas[1]['PurchaseOrderItem']);
        $this->assertSame('30', $lineas[1]['QuantityInEntryUnit']);
    }

    public function test_el_ingreso_usa_la_cantidad_y_nunca_el_recibido(): void
    {
        $payload = $this->servicio()->construirPayloadIngreso(
            $this->documento([12, 30, 8], '4500047250', [10, null, 99])
        );

        $lineas = $payload['to_MaterialDocumentItem']['results'];
        $this->assertSame(['12', '30', '8'], array_column($lineas, 'QuantityInEntryUnit'));
        $this->assertSame(['10', '20', '30'], array_column($lineas, 'PurchaseOrderItem'));
    }

    public function test_omite_las_lineas_sin_cantidad_pero_conserva_la_posicion_del_pedido(): void
    {
        $payload = $this->servicio()->construirPayloadIngreso($this->documento([5, null, 0, 7]));

        $lineas = $payload['to_MaterialDocumentItem']['results'];
        $this->assertSame(['10', '40'], array_column($lineas, 'PurchaseOrderItem'));
        $this->assertSame(['MAT1', 'MAT4'], array_column($lineas, 'Material'));
    }

    public function test_si_ninguna_linea_tiene_cantidad_el_ingreso_queda_sin_lineas(): void
    {
        // aunque haya "recibido", sin cantidad no hay nada que ingresar
        $payload = $this->servicio()->construirPayloadIngreso($this->documento([null, 0], '4500047250', [5, 5]));

        $this->assertSame([], $payload['to_MaterialDocumentItem']['results']);
    }

    public function test_la_cantidad_se_envia_como_texto_sin_ceros_sobrantes(): void
    {
        $payload = $this->servicio()->construirPayloadIngreso($this->documento([1.5, 100, 12.25]));

        $this->assertSame(
            ['1.5', '100', '12.25'],
            array_column($payload['to_MaterialDocumentItem']['results'], 'QuantityInEntryUnit')
        );
    }

    public function test_usa_la_fecha_de_hoy_en_hora_de_bogota_por_defecto(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-03 02:30:00', 'UTC')); // aún es 2 de diciembre en Bogotá

        $payload = $this->servicio()->construirPayloadIngreso($this->documento([1]));

        Carbon::setTestNow();
        $this->assertSame('2026-12-02T00:00:00', $payload['PostingDate']);
    }

    public function test_sin_pedido_de_compra_no_se_puede_armar_el_ingreso(): void
    {
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('pedido de compra');

        $this->servicio()->construirPayloadIngreso($this->documento([1], null));
    }

    public function test_si_las_lineas_no_coinciden_con_las_posiciones_del_pedido_falla(): void
    {
        $documento = $this->documento([1, 2]);
        $documento->setRelation('items', $documento->items->take(1));

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('no coinciden');

        $this->servicio()->construirPayloadIngreso($documento);
    }

    public function test_lee_el_documento_de_material_con_o_sin_envoltorio_odata(): void
    {
        $this->assertSame(
            ['documento' => '5000000123', 'anio' => '2026'],
            SapService::extraerDocumentoMaterial(['d' => ['MaterialDocument' => '5000000123', 'MaterialDocumentYear' => '2026']])
        );
        $this->assertSame(
            ['documento' => '5000000124', 'anio' => '2026'],
            SapService::extraerDocumentoMaterial(['MaterialDocument' => '5000000124', 'MaterialDocumentYear' => '2026'])
        );
        $this->assertSame(
            ['documento' => null, 'anio' => null],
            SapService::extraerDocumentoMaterial(['algo' => 'distinto'])
        );
    }

    public function test_el_error_de_periodo_cerrado_se_explica_en_espanol(): void
    {
        $respuesta = [
            'error' => [
                'code'    => 'M7/053',
                'message' => ['lang' => 'en', 'value' => 'Posting only possible in periods 2026/12 and 2026/11 in company code 4810'],
                'innererror' => ['errordetails' => [
                    ['code' => 'M7/053', 'message' => 'Posting only possible in periods 2026/12 and 2026/11 in company code 4810'],
                ]],
            ],
        ];

        $mensaje = SapService::mensajeError($respuesta, 400);

        $this->assertStringContainsString('M7/053', $mensaje);
        $this->assertStringContainsString('periods 2026/12 and 2026/11', $mensaje);
        $this->assertStringContainsString('período contable', $mensaje);
        $this->assertSame(1, substr_count($mensaje, 'Posting only possible'), 'el detalle repetido no se duplica');
    }

    public function test_el_error_del_pedido_lista_las_causas_y_descarta_los_avisos(): void
    {
        // El API de pedidos devuelve las causas en error.details, con avisos mezclados
        $respuesta = ['error' => [
            'code'    => 'MEPO/000',
            'message' => 'Purchase order still contains faulty items',
            'details' => [
                ['code' => 'M3/351', 'message' => 'Material BE24242 not maintained in plant S026', '@SAP__common.Severity' => 'error'],
                ['code' => 'M3/351', 'message' => 'Material BE24217 not maintained in plant S026', '@SAP__common.Severity' => 'error'],
                ['code' => 'ME/040', 'message' => 'Can delivery date be met?', '@SAP__common.Severity' => 'warning'],
            ],
        ]];

        $mensaje = SapService::mensajeError($respuesta, 400);

        $this->assertStringContainsString('faulty items', $mensaje);
        $this->assertStringContainsString('BE24242 not maintained in plant S026', $mensaje);
        $this->assertStringContainsString('BE24217 not maintained in plant S026', $mensaje);
        $this->assertStringNotContainsString('delivery date', $mensaje, 'los avisos no son la causa');
        $this->assertSame(1, substr_count($mensaje, 'extienda a esa planta'), 'la ayuda no se repite por material');
    }

    public function test_el_pedido_sin_liberar_se_explica_en_espanol(): void
    {
        $respuesta = ['error' => [
            'code'       => 'MM_IM_ODATA_API_MDOC/014',
            'message'    => ['lang' => 'en', 'value' => 'Material Document processing failed'],
            'innererror' => ['errordetails' => [
                ['code' => 'ME/390', 'message' => 'Purchasing document 4500047254 not yet released', 'severity' => 'error'],
            ]],
        ]];

        $mensaje = SapService::mensajeError($respuesta, 400);

        $this->assertStringContainsString('4500047254 not yet released', $mensaje);
        $this->assertStringContainsString('no está liberado', $mensaje);
    }

    public function test_un_fallo_de_conexion_se_muestra_como_tal(): void
    {
        $this->assertSame(
            'Error de conexión con SAP: Operation timed out',
            SapService::mensajeError(['error' => 'Operation timed out'], 0)
        );
    }

    public function test_mensaje_de_error_cuando_la_respuesta_no_trae_detalle(): void
    {
        $this->assertStringContainsString('500', SapService::mensajeError(['raw' => '<html>'], 500));
    }

    public function test_el_ingreso_solo_cuenta_como_registrado_si_sap_respondio_bien_y_sin_error(): void
    {
        $this->assertFalse((new Documento())->ingresoRegistrado());
        $this->assertTrue((new Documento(['mm_http_code' => 201, 'mm_respuesta' => ['d' => []]]))->ingresoRegistrado());
        $this->assertFalse((new Documento(['mm_http_code' => 400, 'mm_respuesta' => ['error' => []]]))->ingresoRegistrado());
        $this->assertFalse((new Documento(['mm_http_code' => 200, 'mm_respuesta' => ['error' => []]]))->ingresoRegistrado());
        $this->assertFalse((new Documento(['mm_http_code' => 0, 'mm_respuesta' => ['error' => 'timeout']]))->ingresoRegistrado());
    }
}
