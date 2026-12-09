{{--
    Diferencias entre cantidad y recibido: traza del recorrido completo.
    Variables: $origen (documento original), $hijo (documento de diferencia o null),
    $lineas (líneas con diferencia calculadas, solo se usan mientras no exista $hijo).
--}}
@php
    $pillPendiente = 'bg-amber-100 text-amber-800';
    $pillOk        = 'bg-green-100 text-green-800';
    $pillError     = 'bg-red-100 text-red-800';
    $pillVacio     = 'bg-gray-100 text-gray-600';

    $estadoPedido = function ($doc) use ($pillPendiente, $pillOk, $pillError, $pillVacio) {
        if (! $doc) return ['Pendiente', $pillVacio];
        if ($doc->pedido_sap) return ['Creado', $pillOk];
        if ($doc->sap_enviado_at) return ['Con error', $pillError];
        return ['Pendiente', $pillPendiente];
    };
    $estadoIngreso = function ($doc) use ($pillPendiente, $pillOk, $pillError, $pillVacio) {
        if (! $doc) return ['Pendiente', $pillVacio];
        if ($doc->ingresoRegistrado()) return ['Registrado', $pillOk];
        if ($doc->mm_enviado_at) return ['Con error', $pillError];
        return ['Pendiente', $pillPendiente];
    };

    // [nº, paso, documento, valor en SAP, [estado, clase]]
    $pasos = [
        ['1', 'Pedido de compra original',            $origen, $origen->pedido_sap, $estadoPedido($origen)],
        ['2', 'Ingreso de mercancía original',        $origen, $origen->mm_documento ? $origen->mm_documento . ' / ' . $origen->mm_anio : null, $estadoIngreso($origen)],
        ['3', 'Pedido de compra de la diferencia',    $hijo,   $hijo?->pedido_sap, $estadoPedido($hijo)],
        ['4', 'Ingreso de mercancía de la diferencia', $hijo,  $hijo?->mm_documento ? $hijo->mm_documento . ' / ' . $hijo->mm_anio : null, $estadoIngreso($hijo)],
    ];

    $completo = $hijo && $hijo->pedido_sap && $hijo->ingresoRegistrado();

    // Líneas con diferencia: las del documento de diferencia si ya existe, o las calculadas
    $filas = $hijo
        ? $hijo->items->map(fn ($i) => [
            'codigo'     => $i->codarticulo,
            'descripcion'=> $i->descripcion,
            'cantidad'   => $i->itemOrigen?->cantidad,
            'recibido'   => $i->itemOrigen?->recibido,
            'diferencia' => (float) $i->diferencia,
            'pedido'     => (float) $i->cantidad,
        ])
        : $lineas->map(fn ($l) => [
            'codigo'     => $l['item']->codarticulo,
            'descripcion'=> $l['item']->descripcion,
            'cantidad'   => $l['item']->cantidad,
            'recibido'   => $l['item']->recibido,
            'diferencia' => $l['diferencia'],
            'pedido'     => abs($l['diferencia']),
        ]);
@endphp

<div class="bg-white dark:bg-gray-800 shadow-sm sm:rounded-lg p-6">
    <div class="flex items-center justify-between mb-2">
        <h3 class="text-base font-semibold text-gray-900 dark:text-gray-100">
            Diferencias entre cantidad y recibido
            <span class="text-xs font-normal text-gray-400">(traza)</span>
        </h3>
        @if($completo)
            <span class="px-3 py-1 text-xs font-bold rounded-full {{ $pillOk }}">Procesada</span>
        @elseif($hijo)
            <span class="px-3 py-1 text-xs font-bold rounded-full {{ $pillPendiente }}">En proceso</span>
        @else
            <span class="px-3 py-1 text-xs font-bold rounded-full {{ $pillPendiente }}">Pendiente</span>
        @endif
    </div>
    <p class="text-xs text-gray-500 mb-4">
        Por cada línea con diferencia se genera un documento aparte, con su pedido de compra y su entrada de
        mercancía por el valor de la diferencia (siempre positivo, tanto si falta como si sobra).
    </p>

    {{-- Recorrido completo --}}
    <div class="overflow-x-auto mb-4">
        <table class="w-full text-sm">
            <thead class="text-xs uppercase bg-gray-50 dark:bg-gray-700 text-gray-500">
                <tr>
                    <th class="px-3 py-2 text-left">#</th>
                    <th class="px-3 py-2 text-left">Paso</th>
                    <th class="px-3 py-2 text-left">Documento</th>
                    <th class="px-3 py-2 text-left">En SAP</th>
                    <th class="px-3 py-2 text-left">Estado</th>
                </tr>
            </thead>
            <tbody>
                @foreach($pasos as [$n, $paso, $doc, $valorSap, [$estado, $clase]])
                    <tr class="border-b dark:border-gray-700">
                        <td class="px-3 py-2 text-gray-400 text-xs">{{ $n }}</td>
                        <td class="px-3 py-2 text-gray-800 dark:text-gray-200">{{ $paso }}</td>
                        <td class="px-3 py-2 font-mono text-xs">
                            @if($doc)
                                <a href="{{ route('documentos.show', $doc) }}" class="text-indigo-600 hover:underline">{{ $doc->numero }}</a>
                            @else
                                <span class="text-gray-400">—</span>
                            @endif
                        </td>
                        <td class="px-3 py-2 font-mono text-xs text-gray-700 dark:text-gray-300">{{ $valorSap ?: '—' }}</td>
                        <td class="px-3 py-2">
                            <span class="px-2 py-0.5 text-xs font-semibold rounded-full {{ $clase }}">{{ $estado }}</span>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>

    {{-- Errores del documento de diferencia --}}
    @if($hijo && ! $hijo->pedido_sap && $hijo->sap_enviado_at)
        <div class="mb-4 p-3 bg-red-50 border border-red-300 text-red-800 rounded text-sm">
            <strong>Pedido de la diferencia:</strong>
            {{ \App\Services\SapService::mensajeError((array) ($hijo->sap_respuesta ?? []), (int) $hijo->sap_http_code) }}
        </div>
    @elseif($hijo && $hijo->mm_enviado_at && ! $hijo->ingresoRegistrado())
        <div class="mb-4 p-3 bg-red-50 border border-red-300 text-red-800 rounded text-sm">
            <strong>Ingreso de la diferencia:</strong>
            {{ \App\Services\SapService::mensajeError((array) ($hijo->mm_respuesta ?? []), (int) $hijo->mm_http_code) }}
        </div>
    @endif

    {{-- Líneas con diferencia --}}
    <div class="overflow-x-auto">
        <table class="w-full text-sm">
            <thead class="text-xs uppercase bg-gray-50 dark:bg-gray-700 text-gray-500">
                <tr>
                    <th class="px-3 py-2 text-left">Código</th>
                    <th class="px-3 py-2 text-left">Descripción</th>
                    <th class="px-3 py-2 text-right">Cantidad</th>
                    <th class="px-3 py-2 text-right">Recibido</th>
                    <th class="px-3 py-2 text-right">Diferencia</th>
                    <th class="px-3 py-2 text-right">Pedido de la diferencia</th>
                </tr>
            </thead>
            <tbody>
                @foreach($filas as $fila)
                    <tr class="border-b dark:border-gray-700">
                        <td class="px-3 py-2 font-mono text-xs text-gray-600 dark:text-gray-400">{{ $fila['codigo'] }}</td>
                        <td class="px-3 py-2 text-gray-900 dark:text-gray-100">{{ $fila['descripcion'] }}</td>
                        <td class="px-3 py-2 text-right">{{ $fila['cantidad'] !== null ? number_format($fila['cantidad'], 2) : '—' }}</td>
                        <td class="px-3 py-2 text-right">{{ $fila['recibido'] !== null ? number_format($fila['recibido'], 2) : '—' }}</td>
                        <td class="px-3 py-2 text-right font-semibold {{ $fila['diferencia'] < 0 ? 'text-red-600' : 'text-blue-600' }}">
                            {{ ($fila['diferencia'] > 0 ? '+' : '') . number_format($fila['diferencia'], 2) }}
                            <span class="ml-1 text-xs font-normal">{{ $fila['diferencia'] < 0 ? 'Faltante' : 'Sobrante' }}</span>
                        </td>
                        <td class="px-3 py-2 text-right font-bold text-gray-900 dark:text-gray-100">{{ number_format($fila['pedido'], 2) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>

    @can('documentos.estado')
        @unless($completo)
            <form method="POST" action="{{ route('documentos.diferencia', $origen) }}" class="mt-4"
                  onsubmit="return confirm('¿Procesar la diferencia en SAP?\n\nSe creará un pedido de compra y una entrada de mercancía por el valor de la diferencia. Una vez aceptados por SAP no se pueden deshacer desde aquí.')">
                @csrf
                <button type="submit" class="px-4 py-2 bg-indigo-600 text-white rounded hover:bg-indigo-700 text-sm">
                    {{ $hijo ? 'Reintentar diferencia en SAP' : 'Procesar diferencia en SAP' }}
                </button>
            </form>
        @endunless
    @endcan
</div>
