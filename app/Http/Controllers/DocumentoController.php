<?php

namespace App\Http\Controllers;

use App\Models\Documento;
use App\Models\DocumentoItem;
use App\Models\Item;
use App\Models\Proveedor;
use App\Services\DiferenciasService;
use App\Services\SapService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class DocumentoController extends Controller
{
    public function index(Request $request): View
    {
        $query = Documento::with('proveedor', 'origen:id,numero')->withCount('items');

        if ($search = $request->input('search')) {
            $query->where(function ($q) use ($search) {
                $q->where('numero', 'like', "%{$search}%")
                  ->orWhere('codigo_tienda', 'like', "%{$search}%")
                  ->orWhere('nombre_tienda', 'like', "%{$search}%")
                  ->orWhereHas('proveedor', fn($p) => $p->where('nombre', 'like', "%{$search}%"));
            });
        }

        if ($estado = $request->input('estado')) {
            $query->where('estado', $estado);
        }

        $documentos = $query->latest()->paginate(15)->withQueryString();

        return view('documentos.index', compact('documentos'));
    }

    public function create(): View
    {
        $proveedores = Proveedor::where('is_active', true)->orderBy('nombre')->get();
        return view('documentos.create', compact('proveedores'));
    }

    public function store(Request $request): RedirectResponse
    {
        $request->validate([
            'fecha'          => ['required', 'date'],
            'proveedor_id'   => ['required', 'exists:proveedores,id'],
            'codigo_tienda'  => ['required', 'string', 'max:50'],
            'nombre_tienda'  => ['required', 'string', 'max:150'],
            'observaciones'  => ['nullable', 'string', 'max:1000'],
            'items'          => ['required', 'array'],
            'items.*.item_id'  => ['required', 'integer'],
            'items.*.cantidad' => ['required', 'numeric', 'min:0'],
        ]);

        // Filtrar solo items con cantidad > 0
        $itemsValidos = collect($request->items)
            ->filter(fn($line) => isset($line['cantidad']) && (float)$line['cantidad'] > 0)
            ->values();

        if ($itemsValidos->isEmpty()) {
            return back()->withInput()
                ->withErrors(['items' => 'Debes ingresar cantidad mayor a 0 en al menos un producto.']);
        }

        $documento = Documento::create([
            'fecha'         => $request->fecha,
            'proveedor_id'  => $request->proveedor_id,
            'codigo_tienda' => $request->codigo_tienda,
            'nombre_tienda' => $request->nombre_tienda,
            'observaciones' => $request->observaciones,
            'estado'        => 'borrador',
            'created_by'    => auth()->id(),
        ]);

        foreach ($itemsValidos as $line) {
            $item = Item::find($line['item_id']);
            if (!$item) continue;

            DocumentoItem::create([
                'documento_id' => $documento->id,
                'item_id'      => $item->ID,
                'codarticulo'  => trim($item->codarticulo),
                'descripcion'  => trim($item->descripcion),
                'unidadmedida' => trim($item->unidadmedida),
                'cantidad'     => (float)$line['cantidad'],
            ]);
        }

        // Enviar a SAP y guardar respuesta
        try {
            $sap       = app(SapService::class);
            $resultado = $sap->enviarOrdenCompra($documento);

            $documento->update([
                'estado'         => $resultado['success'] ? 'enviado' : 'borrador',
                'sap_http_code'  => $resultado['http_code'],
                'sap_respuesta'  => $resultado['response'],
                'sap_enviado_at' => $resultado['enviado_at'],
            ]);

            $mensaje = $resultado['success']
                ? "Documento {$documento->numero} creado y enviado a SAP correctamente."
                : "Documento {$documento->numero} creado, pero SAP respondió con código {$resultado['http_code']}.";

        } catch (\Exception $e) {
            $documento->update([
                'sap_http_code' => 0,
                'sap_respuesta' => ['error' => $e->getMessage()],
                'sap_enviado_at' => now(),
            ]);
            $mensaje = "Documento {$documento->numero} creado, pero no se pudo enviar a SAP: {$e->getMessage()}";
        }

        return redirect()->route('documentos.show', $documento)->with('success', $mensaje);
    }

    public function show(Documento $documento): View
    {
        $documento->load('proveedor', 'items', 'creador');

        // Vista previa del ingreso de mercancía (paso 2) mientras no esté registrado
        $ingresoPreview      = null;
        $ingresoPreviewError = null;
        if ($documento->pedido_sap && ! $documento->ingresoRegistrado()) {
            try {
                $ingresoPreview = app(SapService::class)->construirPayloadIngreso($documento);
            } catch (\DomainException $e) {
                $ingresoPreviewError = $e->getMessage();
            }
        }

        // Diferencias entre cantidad y recibido: el original y su documento de diferencia
        // se muestran juntos (la traza es la misma vista desde cualquiera de los dos)
        $origen = $documento->esDiferencia() ? $documento->origen : $documento;
        $hijo   = $documento->esDiferencia() ? $documento : $documento->documentoDiferencia;
        $hijo?->load('items.itemOrigen');
        $lineasDiferencia   = $hijo ? collect() : app(DiferenciasService::class)->lineasConDiferencia($origen);
        $mostrarDiferencias = $hijo !== null || $lineasDiferencia->isNotEmpty();

        return view('documentos.show', compact(
            'documento', 'ingresoPreview', 'ingresoPreviewError',
            'origen', 'hijo', 'lineasDiferencia', 'mostrarDiferencias'
        ));
    }

    /**
     * Registra (o reintenta) el ingreso de mercancía del documento en SAP. Si queda registrado
     * y hay diferencias entre cantidad y recibido, continúa con la diferencia.
     */
    public function registrarIngreso(Documento $documento): RedirectResponse
    {
        try {
            $resultado = app(SapService::class)->registrarIngreso($documento);
        } catch (\Throwable $e) {
            report($e);
            $resultado = ['success' => false, 'omitido' => false, 'mensaje' => $e->getMessage()];
        }

        $exito   = $resultado['success'];
        $mensaje = $resultado['mensaje'];

        if ($exito && config('sap.diferencia_automatica')) {
            $diferencia = $this->procesarDiferenciaSegura($documento);

            if ($diferencia['estado'] !== 'sin_diferencia' && $diferencia['estado'] !== 'omitido') {
                $mensaje .= ' ' . $diferencia['mensaje'];
                $exito    = $diferencia['ok'];
            }
        }

        return back()->with($exito ? 'success' : 'error', $mensaje);
    }

    /**
     * Procesa (o reintenta) la diferencia entre cantidad y recibido: documento de diferencia,
     * pedido de compra e ingreso de mercancía por el valor de la diferencia.
     */
    public function procesarDiferencia(Documento $documento): RedirectResponse
    {
        $resultado = $this->procesarDiferenciaSegura($documento);

        return back()->with($resultado['ok'] ? 'success' : 'error', $resultado['mensaje']);
    }

    /** @return array{estado: string, ok: bool, mensaje: string, documento: ?Documento} */
    private function procesarDiferenciaSegura(Documento $documento): array
    {
        try {
            return app(DiferenciasService::class)->procesar($documento);
        } catch (\Throwable $e) {
            report($e);

            return ['estado' => 'error', 'ok' => false, 'mensaje' => $e->getMessage(), 'documento' => null];
        }
    }

    public function updateEstado(Request $request, Documento $documento): RedirectResponse
    {
        $request->validate([
            'estado' => ['required', 'in:borrador,confirmado,enviado'],
        ]);

        $documento->update(['estado' => $request->estado]);

        return back()->with('success', "Estado actualizado a '{$request->estado}'.");
    }

    public function destroy(Documento $documento): RedirectResponse
    {
        abort_if($documento->estado === 'enviado', 403, 'No se puede eliminar un documento enviado.');

        $documento->delete();

        return redirect()->route('documentos.index')
            ->with('success', "Documento {$documento->numero} eliminado.");
    }

    /**
     * Endpoint JSON: items del proveedor para el formulario dinámico.
     */
    public function itemsProveedor(Proveedor $proveedor): JsonResponse
    {
        $items = $proveedor->items()->map(fn($item) => [
            'id'           => $item->ID,
            'codarticulo'  => trim($item->codarticulo),
            'descripcion'  => trim($item->descripcion),
            'unidadmedida' => trim($item->unidadmedida),
        ])->values();

        return response()->json($items);
    }
}
