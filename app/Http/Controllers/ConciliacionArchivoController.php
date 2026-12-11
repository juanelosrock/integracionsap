<?php

namespace App\Http\Controllers;

use App\Services\ArchivoConciliacion;
use App\Services\FacturaRelaciones;
use App\Services\ProcesadorConciliacion;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

/**
 * Conciliación de facturas desde un archivo: las facturas de compra tal como quedaron en ICG se
 * buscan una por una en el correo, se cruzan sus líneas con las del XML y de ahí salen las
 * relaciones proveedor → item SAP.
 */
class ConciliacionArchivoController extends Controller
{
    public function __construct(
        private ArchivoConciliacion $archivo,
        private ProcesadorConciliacion $procesador,
        private FacturaRelaciones $relaciones,
    ) {
    }

    public function index(): View
    {
        return view('conciliacion.archivo', ['columnas' => $this->archivo->columnas()]);
    }

    public function plantilla(): Response
    {
        try {
            $binario = $this->archivo->plantilla();
        } catch (\RuntimeException $e) {
            abort(500, $e->getMessage());
        }

        return response($binario, 200, [
            'Content-Type'        => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="plantilla_conciliacion_facturas.xlsx"',
            'Content-Length'      => (string) strlen($binario),
        ]);
    }

    /** Lee el archivo subido y devuelve las facturas que trae, agrupadas, y un resumen por proveedor. */
    public function leer(Request $request): JsonResponse
    {
        $request->validate([
            'archivo' => ['required', 'file', 'max:10240', 'extensions:xlsx,csv,txt'],
        ]);

        $archivo = $request->file('archivo');

        try {
            $leido = $this->archivo->leer($archivo->getRealPath(), $archivo->getClientOriginalExtension());
        } catch (\RuntimeException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        $proveedores = collect($leido['facturas'])->groupBy('nit')->map(function ($facturas, $nit) {
            $plataforma = $this->relaciones->proveedorPorNit((string) $nit);

            return [
                'nit'          => (string) $nit,
                'nombre'       => $facturas->first()['proveedor'] ?: ($plataforma?->nombre ?? ''),
                'facturas'     => $facturas->count(),
                'lineas'       => $facturas->sum(fn($f) => count($f['lineas'])),
                'en_plataforma' => $plataforma !== null,
                'proveedor_id' => $plataforma?->id,
            ];
        })->sortByDesc('facturas')->values();

        return response()->json($leido + ['proveedores' => $proveedores]);
    }

    /** Busca una factura en el correo y la cruza con sus líneas de ICG. */
    public function procesar(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'nit'                        => ['required', 'string', 'max:20'],
            'numero'                     => ['required', 'string', 'max:100'],
            'fecha'                      => ['nullable', 'date_format:Y-m-d'],
            'subtotal'                   => ['nullable', 'numeric'],
            'lineas'                     => ['required', 'array', 'min:1', 'max:' . ArchivoConciliacion::MAX_LINEAS_FACTURA],
            'lineas.*.cod_articulo'      => ['required', 'string', 'max:20'],
            'lineas.*.articulo'          => ['nullable', 'string', 'max:200'],
            'lineas.*.descripcion_linea' => ['nullable', 'string', 'max:300'],
            'lineas.*.unidad_medida'     => ['nullable', 'string', 'max:30'],
            'lineas.*.unidades'          => ['required', 'numeric'],
            'lineas.*.precio'            => ['nullable', 'numeric'],
            'lineas.*.dto'               => ['nullable', 'numeric'],
            'lineas.*.iva'               => ['nullable', 'numeric'],
            'lineas.*.total'             => ['required', 'numeric'],
        ]);

        $icg = [
            'nit'      => preg_replace('/\D/', '', $datos['nit']),
            'numero'   => $datos['numero'],
            'fecha'    => $datos['fecha'] ?? null,
            'subtotal' => isset($datos['subtotal']) ? (float) $datos['subtotal'] : null,
            'lineas'   => array_map(fn($l) => [
                'cod_articulo'      => (string) $l['cod_articulo'],
                'articulo'          => (string) ($l['articulo'] ?? ''),
                'descripcion_linea' => (string) (($l['descripcion_linea'] ?? '') ?: ($l['articulo'] ?? '')),
                'unidad_medida'     => (string) ($l['unidad_medida'] ?? ''),
                'unidades'          => (float) $l['unidades'],
                'precio'            => (float) ($l['precio'] ?? 0),
                'dto'               => (float) ($l['dto'] ?? 0),
                'iva'               => (float) ($l['iva'] ?? 0),
                'total'             => (float) $l['total'],
            ], $datos['lineas']),
        ];

        set_time_limit(120);

        try {
            return response()->json($this->procesador->procesarFactura($icg));
        } catch (\Throwable $e) {
            report($e);

            return response()->json([
                'numero' => $icg['numero'], 'estado' => 'error', 'fatal' => false, 'lineas' => [], 'proveedor' => null,
                'mensaje' => 'Error al procesar la factura: ' . $e->getMessage(),
            ]);
        }
    }

    /** Junta las líneas cruzadas en relaciones propuestas, ya validadas contra las reglas de la tabla. */
    public function propuestas(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'lineas'                    => ['required', 'array', 'max:20000'],
            'lineas.*.proveedor_id'     => ['required', 'integer'],
            'lineas.*.proveedor'        => ['nullable', 'string', 'max:200'],
            'lineas.*.factura'          => ['required', 'string', 'max:100'],
            'lineas.*.codigo'           => ['required', 'string', 'max:100'],
            'lineas.*.descripcion'      => ['nullable', 'string', 'max:300'],
            'lineas.*.unidad'           => ['nullable', 'string', 'max:30'],
            'lineas.*.precio'           => ['nullable', 'numeric'],
            'lineas.*.item_id'          => ['required', 'integer'],
            'lineas.*.item_codigo'      => ['nullable', 'string', 'max:30'],
            'lineas.*.item_descripcion' => ['nullable', 'string', 'max:300'],
            'lineas.*.tipo'             => ['required', 'string', 'max:30'],
            'lineas.*.confianza'        => ['required', 'in:alta,media,baja'],
            'lineas.*.factor'           => ['nullable', 'numeric'],
        ]);

        return response()->json(['propuestas' => $this->procesador->proponer($datos['lineas'])]);
    }

    /** Guarda las relaciones elegidas (se vuelven a validar contra la base). */
    public function aplicar(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'filas'                    => ['required', 'array', 'min:1', 'max:2000'],
            'filas.*.proveedor_id'     => ['required', 'integer'],
            'filas.*.codigo'           => ['required', 'string', 'max:100'],
            'filas.*.item_id'          => ['required', 'integer'],
            'filas.*.unidad_proveedor' => ['nullable', 'string', 'max:20'],
            'filas.*.factor'           => ['required', 'numeric', 'gt:0', 'max:99999999'],
            'filas.*.precio'           => ['nullable', 'numeric', 'min:0', 'max:999999999999'],
        ]);

        return response()->json($this->procesador->aplicar($datos['filas']));
    }
}
