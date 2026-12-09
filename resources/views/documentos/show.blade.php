<x-app-layout>
    <x-slot name="header">
        <div class="flex justify-between items-center">
            <div>
                <h2 class="font-semibold text-xl text-gray-800 dark:text-gray-200 leading-tight">
                    {{ $documento->numero }}
                </h2>
                <p class="text-sm text-gray-500 mt-0.5">
                    Creado por {{ $documento->creador?->name ?? 'Sistema' }}
                    el {{ $documento->created_at->format('d/m/Y H:i') }}
                </p>
            </div>
            <div class="flex gap-2 items-center">
                {{-- Cambiar estado --}}
                @if($documento->estado !== 'enviado')
                    <form method="POST" action="{{ route('documentos.estado', $documento) }}"
                          class="flex gap-2 items-center">
                        @csrf @method('PATCH')
                        <select name="estado"
                                class="border-gray-300 dark:border-gray-700 dark:bg-gray-700 dark:text-gray-200 rounded text-sm">
                            <option value="borrador"   {{ $documento->estado === 'borrador'   ? 'selected' : '' }}>Borrador</option>
                            <option value="confirmado" {{ $documento->estado === 'confirmado' ? 'selected' : '' }}>Confirmado</option>
                            <option value="enviado"    {{ $documento->estado === 'enviado'    ? 'selected' : '' }}>Enviado</option>
                        </select>
                        <button type="submit"
                                class="px-3 py-1.5 bg-indigo-600 text-white text-xs rounded hover:bg-indigo-700">
                            Actualizar
                        </button>
                    </form>
                @endif
                <a href="{{ route('documentos.index') }}"
                   class="px-4 py-2 bg-gray-500 text-white text-sm rounded hover:bg-gray-600">Volver</a>
            </div>
        </div>
    </x-slot>

    <div class="py-12">
        <div class="max-w-5xl mx-auto sm:px-6 lg:px-8 space-y-6">

            @if(session('success'))
                <div class="p-4 bg-green-100 border border-green-400 text-green-800 rounded text-sm">
                    {{ session('success') }}
                </div>
            @endif

            @if(session('error'))
                <div class="p-4 bg-red-100 border border-red-400 text-red-800 rounded text-sm">
                    {{ session('error') }}
                </div>
            @endif

            @if($documento->esDiferencia())
                <div class="p-4 bg-amber-50 border border-amber-300 text-amber-900 rounded text-sm">
                    Este documento se generó por la <strong>diferencia entre cantidad y recibido</strong> de
                    <a href="{{ route('documentos.show', $origen) }}" class="font-mono font-bold text-indigo-600 hover:underline">{{ $origen->numero }}</a>.
                    Sus cantidades son el valor de esa diferencia.
                </div>
            @endif

            {{-- CABECERA --}}
            <div class="bg-white dark:bg-gray-800 shadow-sm sm:rounded-lg p-6">
                <div class="flex justify-between items-start mb-4">
                    <h3 class="text-base font-semibold text-gray-900 dark:text-gray-100">Datos del Documento</h3>
                    <span class="px-3 py-1 text-xs font-bold rounded-full {{ $documento->getEstadoBadgeClass() }}">
                        {{ ucfirst($documento->estado) }}
                    </span>
                </div>

                <dl class="grid grid-cols-2 sm:grid-cols-4 gap-x-6 gap-y-4 text-sm">
                    <div>
                        <dt class="font-medium text-gray-500">Número</dt>
                        <dd class="font-mono font-bold text-indigo-600 dark:text-indigo-400">{{ $documento->numero }}</dd>
                    </div>
                    <div>
                        <dt class="font-medium text-gray-500">Fecha</dt>
                        <dd class="text-gray-900 dark:text-gray-100">{{ $documento->fecha->format('d/m/Y') }}</dd>
                    </div>
                    <div>
                        <dt class="font-medium text-gray-500">Código Tienda</dt>
                        <dd class="font-mono text-gray-900 dark:text-gray-100">{{ $documento->codigo_tienda }}</dd>
                    </div>
                    <div>
                        <dt class="font-medium text-gray-500">Nombre Tienda</dt>
                        <dd class="text-gray-900 dark:text-gray-100">{{ $documento->nombre_tienda }}</dd>
                    </div>
                    <div class="col-span-2">
                        <dt class="font-medium text-gray-500">Proveedor</dt>
                        <dd>
                            <a href="{{ route('proveedores.show', $documento->proveedor) }}"
                               class="font-medium text-indigo-600 hover:underline">
                                {{ $documento->proveedor->nombre }}
                            </a>
                            <span class="ml-2 text-xs text-gray-500 font-mono">{{ $documento->proveedor->codigo_sap }}</span>
                        </dd>
                    </div>
                    @if($documento->observaciones)
                        <div class="col-span-4">
                            <dt class="font-medium text-gray-500">Observaciones</dt>
                            <dd class="text-gray-700 dark:text-gray-300">{{ $documento->observaciones }}</dd>
                        </div>
                    @endif
                </dl>
            </div>

            {{-- CUERPO: Items --}}
            <div class="bg-white dark:bg-gray-800 shadow-sm sm:rounded-lg p-6">
                <div class="flex justify-between items-center mb-4">
                    <h3 class="text-base font-semibold text-gray-900 dark:text-gray-100">
                        Productos del Pedido
                        <span class="ml-1 text-sm font-normal text-gray-500">({{ $documento->items->count() }} ítems)</span>
                    </h3>
                </div>

                <div class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead class="text-xs uppercase bg-gray-50 dark:bg-gray-700 text-gray-500">
                            <tr>
                                <th class="px-4 py-3 text-left">#</th>
                                <th class="px-4 py-3 text-left">Código</th>
                                <th class="px-4 py-3 text-left">Descripción</th>
                                <th class="px-4 py-3 text-center">Unidad</th>
                                <th class="px-4 py-3 text-right">Cantidad</th>
                                <th class="px-4 py-3 text-right">Recibido</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($documento->items as $i => $line)
                                <tr class="border-b dark:border-gray-700 hover:bg-gray-50 dark:hover:bg-gray-700">
                                    <td class="px-4 py-3 text-gray-400 text-xs">{{ $i + 1 }}</td>
                                    <td class="px-4 py-3 font-mono text-xs text-gray-600 dark:text-gray-400">
                                        {{ $line->codarticulo }}
                                    </td>
                                    <td class="px-4 py-3 font-medium text-gray-900 dark:text-gray-100">
                                        {{ $line->descripcion }}
                                    </td>
                                    <td class="px-4 py-3 text-center text-gray-500">{{ $line->unidadmedida }}</td>
                                    <td class="px-4 py-3 text-right font-bold text-gray-900 dark:text-gray-100">
                                        {{ number_format($line->cantidad, 2) }}
                                    </td>
                                    <td class="px-4 py-3 text-right text-gray-700 dark:text-gray-300">
                                        {{ $line->recibido !== null ? number_format($line->recibido, 2) : '—' }}
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                        <tfoot class="bg-gray-50 dark:bg-gray-700">
                            <tr>
                                <td colspan="5" class="px-4 py-3 text-right text-sm font-semibold text-gray-600 dark:text-gray-300">
                                    Total ítems:
                                </td>
                                <td class="px-4 py-3 text-right font-bold text-indigo-600 dark:text-indigo-400">
                                    {{ $documento->items->count() }}
                                </td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </div>

            {{-- INGRESO DE MERCANCÍA (paso 2) --}}
            @php
                $registrado = $documento->ingresoRegistrado();
                $conError   = $documento->mm_enviado_at && ! $registrado;
            @endphp
            <div class="bg-white dark:bg-gray-800 shadow-sm sm:rounded-lg p-6">
                <div class="flex items-center justify-between mb-4">
                    <h3 class="text-base font-semibold text-gray-900 dark:text-gray-100">
                        Ingreso de mercancía <span class="text-xs font-normal text-gray-400">(paso 2)</span>
                    </h3>
                    @if($registrado)
                        <span class="px-3 py-1 text-xs font-bold rounded-full bg-green-100 text-green-800">Registrado en SAP</span>
                    @elseif($conError)
                        <span class="px-3 py-1 text-xs font-bold rounded-full bg-red-100 text-red-800">Con error</span>
                    @else
                        <span class="px-3 py-1 text-xs font-bold rounded-full bg-amber-100 text-amber-800">Pendiente</span>
                    @endif
                </div>

                @if(! $documento->pedido_sap)
                    <p class="text-sm text-gray-500">
                        Este documento aún no tiene un pedido de compra en SAP. El ingreso se registra
                        después de que el pedido se integre correctamente.
                    </p>
                @else
                    <dl class="grid grid-cols-1 sm:grid-cols-3 gap-4 text-sm mb-4">
                        <div>
                            <dt class="text-xs uppercase text-gray-500">Pedido de compra SAP</dt>
                            <dd class="font-mono font-semibold text-gray-900 dark:text-gray-100">{{ $documento->pedido_sap }}</dd>
                        </div>
                        <div>
                            <dt class="text-xs uppercase text-gray-500">Documento de material</dt>
                            <dd class="font-mono font-semibold text-gray-900 dark:text-gray-100">
                                {{ $documento->mm_documento ? $documento->mm_documento . ' / ' . $documento->mm_anio : '—' }}
                            </dd>
                        </div>
                        <div>
                            <dt class="text-xs uppercase text-gray-500">Último intento</dt>
                            <dd class="text-gray-900 dark:text-gray-100">
                                {{ $documento->mm_enviado_at ? $documento->mm_enviado_at->format('d/m/Y H:i:s') : '—' }}
                            </dd>
                        </div>
                    </dl>

                    @if($conError)
                        <div class="mb-4 p-3 bg-red-50 border border-red-300 text-red-800 rounded text-sm">
                            {{ \App\Services\SapService::mensajeError($documento->mm_respuesta ?? [], (int) $documento->mm_http_code) }}
                        </div>
                    @endif

                    @if(! $registrado)
                        @can('documentos.estado')
                            <form method="POST" action="{{ route('documentos.ingreso', $documento) }}"
                                  onsubmit="return confirm('¿Registrar el ingreso de mercancía en SAP?\n\nSe contabilizarán las cantidades del pedido con la fecha de hoy y no se puede deshacer desde aquí.')">
                                @csrf
                                <button type="submit"
                                        class="px-4 py-2 bg-indigo-600 text-white rounded hover:bg-indigo-700 text-sm">
                                    {{ $conError ? 'Reintentar ingreso en SAP' : 'Registrar ingreso en SAP' }}
                                </button>
                            </form>
                        @endcan

                        <details class="mt-4">
                            <summary class="text-xs text-gray-500 cursor-pointer">Ver lo que se enviaría a SAP</summary>
                            @if($ingresoPreviewError)
                                <p class="mt-2 text-sm text-amber-700">{{ $ingresoPreviewError }}</p>
                            @elseif($ingresoPreview)
                                @if(empty($ingresoPreview['to_MaterialDocumentItem']['results']))
                                    <p class="mt-2 text-sm text-amber-700">
                                        Ninguna línea tiene cantidad mayor a 0: no se enviaría ningún ingreso.
                                    </p>
                                @else
                                    <pre class="mt-2 bg-gray-900 text-green-300 text-xs font-mono p-4 rounded overflow-x-auto whitespace-pre-wrap break-all">{{ json_encode($ingresoPreview, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}</pre>
                                @endif
                            @endif
                        </details>
                    @endif

                    @if($documento->mm_payload)
                        <details class="mt-4">
                            <summary class="text-xs text-gray-500 cursor-pointer">
                                Lo que se envió a SAP en el último intento
                            </summary>
                            <pre class="mt-2 bg-gray-900 text-green-300 text-xs font-mono p-4 rounded overflow-x-auto whitespace-pre-wrap break-all">{{ json_encode($documento->mm_payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}</pre>
                        </details>
                    @endif

                    @if($documento->mm_respuesta)
                        <details class="mt-4">
                            <summary class="text-xs text-gray-500 cursor-pointer">
                                Respuesta de SAP (HTTP {{ $documento->mm_http_code }})
                            </summary>
                            <pre class="mt-2 bg-gray-900 text-green-300 text-xs font-mono p-4 rounded overflow-x-auto whitespace-pre-wrap break-all">{{ json_encode($documento->mm_respuesta, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) }}</pre>
                        </details>
                    @endif
                @endif
            </div>

            {{-- DIFERENCIAS entre cantidad y recibido (traza del original y su diferencia) --}}
            @if($mostrarDiferencias)
                @include('documentos._diferencias', ['origen' => $origen, 'hijo' => $hijo, 'lineas' => $lineasDiferencia])
            @endif

            {{-- RESPUESTA SAP --}}
            @if($documento->sap_enviado_at)
            <div class="bg-white dark:bg-gray-800 shadow-sm sm:rounded-lg p-6">
                <div class="flex items-center justify-between mb-4">
                    <h3 class="text-base font-semibold text-gray-900 dark:text-gray-100">Respuesta SAP</h3>
                    <div class="flex items-center gap-3">
                        <span class="text-xs text-gray-500">
                            {{ $documento->sap_enviado_at->format('d/m/Y H:i:s') }}
                        </span>
                        @php
                            $code = $documento->sap_http_code;
                            $badgeClass = match(true) {
                                $code >= 200 && $code < 300 => 'bg-green-100 text-green-800',
                                $code >= 400 && $code < 500 => 'bg-red-100 text-red-800',
                                $code >= 500               => 'bg-orange-100 text-orange-800',
                                default                    => 'bg-gray-100 text-gray-700',
                            };
                        @endphp
                        <span class="px-3 py-1 text-xs font-bold rounded-full {{ $badgeClass }}">
                            HTTP {{ $documento->sap_http_code ?? '—' }}
                        </span>
                    </div>
                </div>
                <pre class="bg-gray-900 text-green-300 text-xs font-mono p-4 rounded overflow-x-auto whitespace-pre-wrap break-all">{{ json_encode($documento->sap_respuesta, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) }}</pre>
                @if($documento->sap_payload)
                    <details class="mt-4">
                        <summary class="text-xs text-gray-500 cursor-pointer">Lo que se envió a SAP (pedido de compra)</summary>
                        <pre class="mt-2 bg-gray-900 text-green-300 text-xs font-mono p-4 rounded overflow-x-auto whitespace-pre-wrap break-all">{{ json_encode($documento->sap_payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}</pre>
                    </details>
                @endif
            </div>
            @endif

        </div>
    </div>
</x-app-layout>
