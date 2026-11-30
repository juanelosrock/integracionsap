<x-app-layout>
    <x-slot name="header">
        <div class="flex justify-between items-center">
            <h2 class="font-semibold text-xl text-gray-800 dark:text-gray-200 leading-tight">
                Item: {{ trim($item->codarticulo) }}
            </h2>
            <a href="{{ route('items.index') }}"
               class="px-4 py-2 bg-gray-500 text-white rounded hover:bg-gray-600 text-sm">
                Volver
            </a>
        </div>
    </x-slot>

    <div class="py-12">
        <div class="max-w-3xl mx-auto sm:px-6 lg:px-8 space-y-6">

            @if(session('success'))
                <div class="p-4 bg-green-100 border border-green-400 text-green-800 rounded">
                    {{ session('success') }}
                </div>
            @endif

            <div class="bg-white dark:bg-gray-800 shadow-sm sm:rounded-lg p-6">

                <h3 class="text-lg font-bold text-gray-900 dark:text-gray-100 mb-6">
                    {{ trim($item->descripcion) }}
                </h3>

                <dl class="grid grid-cols-1 sm:grid-cols-2 gap-x-6 gap-y-4 text-sm">
                    <div>
                        <dt class="font-medium text-gray-500">ID</dt>
                        <dd class="text-gray-900 dark:text-gray-100 font-mono">{{ $item->ID }}</dd>
                    </div>
                    <div>
                        <dt class="font-medium text-gray-500">Código de Artículo</dt>
                        <dd class="text-gray-900 dark:text-gray-100 font-mono">{{ trim($item->codarticulo) }}</dd>
                    </div>
                    <div>
                        <dt class="font-medium text-gray-500">Unidad de Medida</dt>
                        <dd class="text-gray-900 dark:text-gray-100">{{ trim($item->unidadmedida) }}</dd>
                    </div>
                    <div>
                        <dt class="font-medium text-gray-500">Referencia Proveedor</dt>
                        <dd class="text-gray-900 dark:text-gray-100 font-mono">{{ trim($item->refproveedor) }}</dd>
                    </div>
                    <div>
                        <dt class="font-medium text-gray-500">Sector SAP</dt>
                        <dd>
                            <span class="px-2 py-1 text-xs bg-blue-100 text-blue-800 rounded">
                                {{ trim($item->sector_sap) }}
                            </span>
                        </dd>
                    </div>
                    <div>
                        <dt class="font-medium text-gray-500">Referencia SAP</dt>
                        <dd class="text-gray-900 dark:text-gray-100 font-mono">{{ trim($item->ref_sap) }}</dd>
                    </div>
                    <div>
                        <dt class="font-medium text-gray-500">Último Costo</dt>
                        <dd class="text-gray-900 dark:text-gray-100 font-mono">
                            {{ $item->ultimocoste !== null ? number_format($item->ultimocoste, 2) : '—' }}
                        </dd>
                    </div>
                </dl>

            </div>

            {{-- Referencias de proveedor: a qué item nuestro equivale cada referencia --}}
            <div class="bg-white dark:bg-gray-800 shadow-sm sm:rounded-lg p-6">
                <h3 class="text-base font-semibold text-gray-900 dark:text-gray-100 mb-1">
                    Referencias de proveedor
                </h3>
                <p class="text-xs text-gray-500 mb-4">
                    Código con que cada proveedor identifica este producto en sus facturas.
                </p>

                @if($referencias->isEmpty())
                    <p class="text-sm text-gray-400 italic mb-4">Este item aún no tiene referencias de proveedor.</p>
                @else
                    <table class="w-full text-sm mb-4">
                        <thead class="bg-gray-50 dark:bg-gray-700 text-xs uppercase text-gray-500">
                            <tr>
                                <th class="px-3 py-2 text-left">Proveedor</th>
                                <th class="px-3 py-2 text-left">Referencia</th>
                                <th class="px-3 py-2 text-right">Factor</th>
                                <th class="px-3 py-2 text-right">Precio unit.</th>
                                <th class="px-3 py-2"></th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($referencias as $r)
                                <tr class="border-b dark:border-gray-700">
                                    <td class="px-3 py-2 text-gray-900 dark:text-gray-100">
                                        {{ $r->proveedor->nombre }}
                                        <span class="text-xs text-gray-400">({{ $r->proveedor->codigo_sap }})</span>
                                    </td>
                                    <td class="px-3 py-2 font-mono text-gray-700 dark:text-gray-300">{{ $r->referencia }}</td>
                                    <td class="px-3 py-2 text-right text-gray-700 dark:text-gray-300">
                                        {{ rtrim(rtrim(number_format($r->factor_conversion, 4, '.', ''), '0'), '.') }}
                                        <span class="text-xs text-gray-400">{{ $r->unidad_proveedor }}</span>
                                    </td>
                                    <td class="px-3 py-2 text-right text-gray-700 dark:text-gray-300">
                                        {{ $r->precio_unitario !== null ? number_format($r->precio_unitario, 2) : '—' }}
                                    </td>
                                    <td class="px-3 py-2 text-right">
                                        @can('proveedores.edit')
                                            <form method="POST"
                                                  action="{{ route('items.referencias.destroy', [$item, $r]) }}"
                                                  onsubmit="return confirm('¿Eliminar esta referencia?')">
                                                @csrf @method('DELETE')
                                                <button type="submit" class="text-red-500 hover:text-red-700 text-xs">Eliminar</button>
                                            </form>
                                        @endcan
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                @endif

                @can('proveedores.edit')
                    <form method="POST" action="{{ route('items.referencias.store', $item) }}"
                          class="flex flex-col sm:flex-row gap-2 items-start">
                        @csrf
                        <select name="proveedor_id" required
                                class="rounded border-gray-300 dark:bg-gray-700 dark:border-gray-600 dark:text-gray-100 text-sm">
                            <option value="">— Proveedor —</option>
                            @foreach($proveedores as $p)
                                <option value="{{ $p->id }}" {{ old('proveedor_id') == $p->id ? 'selected' : '' }}>
                                    {{ $p->nombre }}
                                </option>
                            @endforeach
                        </select>
                        <input type="text" name="referencia" value="{{ old('referencia') }}" required maxlength="100"
                               placeholder="Referencia del proveedor"
                               class="rounded border-gray-300 dark:bg-gray-700 dark:border-gray-600 dark:text-gray-100 text-sm flex-1">
                        <input type="number" name="factor_conversion" value="{{ old('factor_conversion') }}" min="0" step="any"
                               placeholder="Factor (1)" title="Unidades nuestras por cada unidad del proveedor"
                               class="w-28 rounded border-gray-300 dark:bg-gray-700 dark:border-gray-600 dark:text-gray-100 text-sm">
                        <input type="number" name="precio_unitario" value="{{ old('precio_unitario') }}" min="0" step="any"
                               placeholder="Precio unit."
                               class="w-32 rounded border-gray-300 dark:bg-gray-700 dark:border-gray-600 dark:text-gray-100 text-sm">
                        <button type="submit"
                                class="px-4 py-2 bg-indigo-600 text-white rounded hover:bg-indigo-700 text-sm">
                            Agregar
                        </button>
                    </form>
                    @error('proveedor_id') <p class="text-red-500 text-xs mt-2">{{ $message }}</p> @enderror
                    @error('referencia')   <p class="text-red-500 text-xs mt-2">{{ $message }}</p> @enderror
                @endcan
            </div>

        </div>
    </div>
</x-app-layout>
