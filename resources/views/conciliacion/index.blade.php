<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 dark:text-gray-200 leading-tight">
            Conciliar facturas con Items SAP
        </h2>
    </x-slot>

    <style>[x-cloak] { display: none !important; }</style>

    <div class="py-8"
         x-data="conciliacion({
             urlBuscar:    '{{ route('conciliacion.buscar') }}',
             urlRelaciones:'{{ route('conciliacion.relaciones') }}',
             urlGuardar:   '{{ route('conciliacion.guardar') }}',
             urlEliminar:  '{{ route('conciliacion.eliminar', ':id') }}',
             urlItems:     '{{ route('items.buscar') }}',
         })">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">

            {{-- Conciliar muchas facturas de una vez desde el archivo de ICG --}}
            <div class="bg-indigo-50 dark:bg-gray-800 border border-indigo-200 dark:border-gray-700 sm:rounded-lg p-4
                        flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
                <div class="text-sm text-gray-700 dark:text-gray-300">
                    <strong>¿Tienes el archivo de facturas de ICG?</strong>
                    Súbelo y concilia muchas facturas de una vez, sin escribir cada número.
                </div>
                <a href="{{ route('conciliacion.archivo') }}"
                   class="inline-flex justify-center px-4 py-2 bg-indigo-600 text-white rounded hover:bg-indigo-700 text-sm whitespace-nowrap">
                    Conciliar desde un archivo →
                </a>
            </div>

            {{-- Buscador de factura --}}
            <div class="bg-white dark:bg-gray-800 shadow-sm sm:rounded-lg p-6">
                <p class="text-sm text-gray-500 mb-3">
                    Escribe el número de la factura: se busca en el correo, se lee el XML y puedes relacionar
                    cada producto del proveedor con su equivalente en Items SAP.
                </p>
                <div class="flex flex-col sm:flex-row gap-2">
                    <input type="text" x-model="factura" @keydown.enter.prevent="buscar()"
                           placeholder="Nº de factura (ej. FE-12345)"
                           class="flex-1 rounded border-gray-300 dark:bg-gray-700 dark:border-gray-600 dark:text-gray-100 text-sm">
                    <button type="button" @click="buscar()" :disabled="buscando"
                            class="px-5 py-2 bg-indigo-600 text-white rounded hover:bg-indigo-700 text-sm disabled:opacity-60">
                        <span x-show="!buscando">Buscar factura</span>
                        <span x-show="buscando" x-cloak>Buscando…</span>
                    </button>
                </div>
                <p x-show="error" x-cloak x-text="error" class="mt-3 text-sm text-red-600"></p>
                <p x-show="buscada && !error && !datos" x-cloak class="mt-3 text-sm text-amber-600">
                    No se encontró un correo con ese número de factura.
                </p>
            </div>

            <template x-if="datos">
                <div class="space-y-6">

                    {{-- Cabecera de la factura --}}
                    <div class="bg-white dark:bg-gray-800 shadow-sm sm:rounded-lg p-6">
                        <div class="grid grid-cols-1 md:grid-cols-3 gap-4 text-sm">
                            <div>
                                <div class="text-xs uppercase text-gray-500">Proveedor en la factura</div>
                                <div class="font-semibold text-gray-900 dark:text-gray-100" x-text="datos.nombre_proveedor"></div>
                                <div class="text-gray-500">NIT <span x-text="datos.nit_proveedor"></span></div>
                            </div>
                            <div>
                                <div class="text-xs uppercase text-gray-500">Proveedor en la plataforma</div>
                                <template x-if="datos.proveedor">
                                    <div class="font-semibold text-green-700" x-text="'✓ ' + datos.proveedor.nombre"></div>
                                </template>
                                <template x-if="!datos.proveedor">
                                    <div class="text-amber-600 text-xs mb-1">
                                        No se encontró un proveedor con ese NIT. Selecciónalo:
                                    </div>
                                </template>
                                <select x-show="!datos.proveedor" x-cloak x-model="proveedorId" @change="cambiarProveedor()"
                                        class="w-full rounded border-gray-300 dark:bg-gray-700 dark:border-gray-600 dark:text-gray-100 text-sm">
                                    <option value="">— Seleccionar proveedor —</option>
                                    @foreach($proveedores as $p)
                                        <option value="{{ $p->id }}">{{ $p->nombre }} ({{ $p->nit }})</option>
                                    @endforeach
                                </select>
                            </div>
                            <div>
                                <div class="text-xs uppercase text-gray-500">Correo</div>
                                <div class="text-gray-900 dark:text-gray-100 truncate" x-text="correo?.subject"></div>
                                <div class="text-gray-500 text-xs truncate" x-text="correo?.from"></div>
                                <div class="text-gray-400 text-xs" x-text="correo?.date"></div>
                            </div>
                        </div>
                        <div class="mt-4 text-xs text-gray-500">
                            <span x-text="lineas.length"></span> producto(s) en la factura ·
                            <span class="text-green-700" x-text="lineas.filter(l => l.guardado).length"></span> relacionado(s)
                        </div>
                    </div>

                    <div x-show="!proveedorId" x-cloak class="p-4 bg-amber-50 border border-amber-300 text-amber-800 rounded text-sm">
                        Selecciona el proveedor para poder guardar las relaciones.
                    </div>

                    {{-- Líneas de la factura --}}
                    <template x-for="(l, i) in lineas" :key="i">
                        <div class="bg-white dark:bg-gray-800 shadow-sm sm:rounded-lg p-5 border-l-4"
                             :class="l.guardado ? 'border-green-500' : 'border-amber-400'">
                            <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">

                                {{-- Lo que dice el proveedor (XML) --}}
                                <div class="text-sm">
                                    <div class="text-xs uppercase text-gray-500 mb-1">En la factura del proveedor</div>
                                    <div class="font-mono font-bold text-indigo-700 dark:text-indigo-400 text-base" x-text="l.codigo || '(sin código)'"></div>
                                    <div class="text-gray-900 dark:text-gray-100" x-text="l.descripcion"></div>
                                    <div class="mt-2 text-gray-600 dark:text-gray-400 text-xs space-x-3">
                                        <span>Cant.: <strong x-text="l.cantidad"></strong> <span x-text="l.unidad"></span></span>
                                        <span>Precio unit.: <strong x-text="fmt(l.precio_unitario)"></strong></span>
                                        <span>Valor línea: <strong x-text="fmt(l.valor)"></strong></span>
                                    </div>
                                </div>

                                {{-- Equivalencia en nuestro sistema --}}
                                <div class="text-sm space-y-3">
                                    <div class="text-xs uppercase text-gray-500">Equivale en Items SAP</div>

                                    {{-- Selector de item --}}
                                    <div class="relative">
                                        <template x-if="l.itemSel">
                                            <div class="flex items-center justify-between gap-2 px-3 py-2 rounded bg-gray-50 dark:bg-gray-700 border border-gray-200 dark:border-gray-600">
                                                <div class="min-w-0">
                                                    <span class="font-mono font-semibold" x-text="l.itemSel.codarticulo"></span>
                                                    <span class="text-gray-700 dark:text-gray-300" x-text="'· ' + l.itemSel.descripcion"></span>
                                                    <span class="text-xs text-gray-400" x-text="'(' + l.itemSel.unidadmedida + ')'"></span>
                                                </div>
                                                <button type="button" class="text-xs text-indigo-600 hover:underline shrink-0"
                                                        @click="l.itemSel = null; l.q = ''">Cambiar</button>
                                            </div>
                                        </template>
                                        <template x-if="!l.itemSel">
                                            <div>
                                                <input type="text" x-model="l.q" @input.debounce.350ms="buscarItems(l)"
                                                       @focus="l.abierto = true" placeholder="Buscar item por código o descripción…"
                                                       class="w-full rounded border-gray-300 dark:bg-gray-700 dark:border-gray-600 dark:text-gray-100 text-sm">
                                                <div x-show="l.abierto && (l.resultados.length || l.buscandoItems)" x-cloak
                                                     @click.outside="l.abierto = false"
                                                     class="absolute z-20 mt-1 w-full max-h-64 overflow-y-auto bg-white dark:bg-gray-800 border border-gray-300 dark:border-gray-600 rounded shadow-lg">
                                                    <div x-show="l.buscandoItems" class="px-3 py-2 text-xs text-gray-400">Buscando…</div>
                                                    <template x-for="it in l.resultados" :key="it.ID">
                                                        <button type="button" @click="elegirItem(l, it)"
                                                                class="w-full text-left px-3 py-2 hover:bg-indigo-50 dark:hover:bg-gray-700 border-b border-gray-100 dark:border-gray-700 last:border-0">
                                                            <span class="font-mono font-semibold" x-text="it.codarticulo"></span>
                                                            <span class="text-gray-700 dark:text-gray-300" x-text="'· ' + it.descripcion"></span>
                                                            <span class="text-xs text-gray-400" x-text="'(' + it.unidadmedida + ')'"></span>
                                                        </button>
                                                    </template>
                                                </div>
                                            </div>
                                        </template>
                                    </div>

                                    {{-- Equivalencia de unidades y precio --}}
                                    <div class="grid grid-cols-2 gap-3">
                                        <label class="block">
                                            <span class="text-xs text-gray-500">
                                                Unidades nuestras por cada
                                                <span x-text="l.unidad || 'unidad del proveedor'"></span>
                                            </span>
                                            <input type="number" min="0" step="any" x-model.number="l.factor"
                                                   class="mt-1 w-full rounded border-gray-300 dark:bg-gray-700 dark:border-gray-600 dark:text-gray-100 text-sm">
                                        </label>
                                        <label class="block">
                                            <span class="text-xs text-gray-500">Precio unitario (unidad del proveedor)</span>
                                            <input type="number" min="0" step="any" x-model.number="l.precio"
                                                   class="mt-1 w-full rounded border-gray-300 dark:bg-gray-700 dark:border-gray-600 dark:text-gray-100 text-sm">
                                        </label>
                                    </div>

                                    <div class="text-xs text-gray-500" x-show="l.itemSel && l.factor > 0">
                                        Esta línea equivale a
                                        <strong x-text="fmt(Number(l.cantidad) * l.factor)"></strong>
                                        <span x-text="l.itemSel?.unidadmedida"></span>
                                        <template x-if="l.precio > 0">
                                            <span> · costo por <span x-text="l.itemSel?.unidadmedida"></span>:
                                                <strong x-text="fmt(l.precio / l.factor)"></strong></span>
                                        </template>
                                    </div>

                                    <div class="flex items-center gap-3">
                                        <button type="button" @click="guardar(l)" :disabled="l.guardando"
                                                class="px-4 py-2 bg-green-600 text-white rounded hover:bg-green-700 text-sm disabled:opacity-60">
                                            <span x-text="l.guardado ? 'Actualizar relación' : 'Guardar relación'"></span>
                                        </button>
                                        <button type="button" x-show="l.guardado" x-cloak @click="quitar(l)"
                                                class="text-xs text-red-500 hover:underline">Quitar relación</button>
                                        <span x-show="l.msg" x-cloak x-text="l.msg" class="text-xs"
                                              :class="l.msgOk ? 'text-green-700' : 'text-red-600'"></span>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </template>
                </div>
            </template>
        </div>
    </div>

    <script>
    function conciliacion(urls) {
        const csrf = document.querySelector('meta[name="csrf-token"]')?.content;
        const json = { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf };

        const errorDe = (data, res) =>
            data.error || (data.errors ? Object.values(data.errors).flat()[0] : null) || ('Error ' + res.status);

        // Precio unitario: el del XML o, si no viene, valor de la línea / cantidad
        const precioXml = (p) => {
            const pu = parseFloat(p.precio_unitario);
            if (pu > 0) return pu;
            const c = parseFloat(p.cantidad), v = parseFloat(p.valor);
            return c > 0 && v > 0 ? Math.round((v / c) * 100) / 100 : '';
        };

        const nuevaLinea = (p) => {
            const r = p.relacion;
            return {
                ...p,
                guardado: !!r,
                relacionId: r?.id ?? null,
                itemSel: r ? { ID: r.item_id, codarticulo: r.item_codigo, descripcion: r.item_descripcion, unidadmedida: r.item_unidad } : null,
                factor: r ? r.factor_conversion : 1,
                precio: r ? (r.precio_unitario ?? '') : precioXml(p),
                q: '', resultados: [], abierto: false, buscandoItems: false,
                msg: '', msgOk: false, guardando: false, _t: null,
            };
        };

        return {
            factura: '', buscando: false, buscada: false, error: '',
            correo: null, datos: null, proveedorId: '', lineas: [],

            fmt(n) {
                const x = Number(n);
                return isNaN(x) || n === '' || n === null ? '—' : x.toLocaleString('es-CO', { maximumFractionDigits: 2 });
            },

            async buscar() {
                const num = this.factura.trim();
                if (!num || this.buscando) return;
                this.buscando = true; this.buscada = false; this.error = '';
                this.datos = null; this.correo = null; this.lineas = [];
                try {
                    const res  = await fetch(urls.urlBuscar + '?factura=' + encodeURIComponent(num), { headers: json });
                    const data = await res.json();
                    if (!res.ok || data.error) {
                        this.error = errorDe(data, res);
                        this.correo = data.correo ?? null;
                    } else if (data.datos) {
                        this.correo = data.correo;
                        this.datos = data.datos;
                        this.proveedorId = data.datos.proveedor?.id ?? '';
                        this.lineas = (data.datos.productos || []).map(nuevaLinea);
                    }
                } catch (e) {
                    this.error = 'Error de conexión: ' + e.message;
                } finally {
                    this.buscada = true; this.buscando = false;
                }
            },

            // Si el proveedor se eligió a mano, trae las relaciones que ya tenga
            async cambiarProveedor() {
                if (!this.proveedorId) return;
                const qs = new URLSearchParams({ proveedor_id: this.proveedorId });
                this.lineas.forEach(l => qs.append('codigos[]', l.codigo ?? ''));
                try {
                    const res  = await fetch(urls.urlRelaciones + '?' + qs, { headers: json });
                    const map  = await res.json();
                    this.lineas = this.lineas.map(l => nuevaLinea({ ...l, relacion: map[l.codigo] ?? null }));
                } catch (e) { /* se conservan las líneas actuales */ }
            },

            buscarItems(l) {
                clearTimeout(l._t);
                if ((l.q || '').trim().length < 2) { l.resultados = []; return; }
                l._t = setTimeout(async () => {
                    l.buscandoItems = true; l.abierto = true;
                    try {
                        const res = await fetch(urls.urlItems + '?q=' + encodeURIComponent(l.q.trim()), { headers: json });
                        l.resultados = res.ok ? await res.json() : [];
                    } catch (e) { l.resultados = []; }
                    l.buscandoItems = false;
                }, 0);
            },

            elegirItem(l, it) {
                l.itemSel = it; l.resultados = []; l.abierto = false; l.q = '';
            },

            async guardar(l) {
                l.msg = ''; l.msgOk = false;
                if (!this.proveedorId) { l.msg = 'Selecciona el proveedor.'; return; }
                if (!l.codigo)         { l.msg = 'La línea no trae código de proveedor.'; return; }
                if (!l.itemSel)        { l.msg = 'Selecciona el item equivalente.'; return; }
                if (!(l.factor > 0))   { l.msg = 'El factor debe ser mayor a 0.'; return; }

                l.guardando = true;
                try {
                    const res  = await fetch(urls.urlGuardar, {
                        method: 'POST', headers: json,
                        body: JSON.stringify({
                            proveedor_id: this.proveedorId,
                            referencia: l.codigo,
                            item_id: l.itemSel.ID,
                            unidad_proveedor: l.unidad || null,
                            factor_conversion: l.factor,
                            precio_unitario: l.precio === '' ? null : l.precio,
                        }),
                    });
                    const data = await res.json();
                    if (!res.ok) { l.msg = errorDe(data, res); return; }
                    l.guardado = true; l.relacionId = data.relacion.id;
                    l.msg = 'Guardado ✓'; l.msgOk = true;
                } catch (e) {
                    l.msg = 'Error de conexión: ' + e.message;
                } finally {
                    l.guardando = false;
                }
            },

            async quitar(l) {
                if (!l.relacionId || !confirm('¿Quitar la relación de este producto?')) return;
                try {
                    const res = await fetch(urls.urlEliminar.replace(':id', l.relacionId), { method: 'DELETE', headers: json });
                    if (!res.ok) { l.msg = 'No se pudo quitar.'; l.msgOk = false; return; }
                    l.guardado = false; l.relacionId = null; l.itemSel = null;
                    l.msg = 'Relación eliminada.'; l.msgOk = true;
                } catch (e) { l.msg = 'Error de conexión.'; l.msgOk = false; }
            },
        };
    }
    </script>
</x-app-layout>
