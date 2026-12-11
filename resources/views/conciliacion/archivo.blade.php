<x-app-layout>
    <x-slot name="header">
        <div class="flex items-center justify-between">
            <h2 class="font-semibold text-xl text-gray-800 dark:text-gray-200 leading-tight">
                Conciliar desde un archivo (ICG)
            </h2>
            <a href="{{ route('conciliacion.index') }}" class="text-sm text-indigo-600 hover:underline">
                ← Conciliar una factura a mano
            </a>
        </div>
    </x-slot>

    <style>[x-cloak] { display: none !important; }</style>

    <div class="py-8"
         x-data="conciliarArchivo({
             csrf: '{{ csrf_token() }}',
             urlLeer: '{{ route('conciliacion.archivo.leer') }}',
             urlProcesar: '{{ route('conciliacion.archivo.procesar') }}',
             urlPropuestas: '{{ route('conciliacion.archivo.propuestas') }}',
             urlAplicar: '{{ route('conciliacion.archivo.aplicar') }}',
         })">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">

            {{-- ───────────── 1. Archivo ───────────── --}}
            <div class="bg-white dark:bg-gray-800 shadow-sm sm:rounded-lg p-6">
                <h3 class="font-semibold text-gray-900 dark:text-gray-100 mb-1">1. Sube el archivo de facturas de ICG</h3>
                <p class="text-sm text-gray-500 mb-4">
                    Cada factura se busca en el correo por su número, se lee el XML y se cruzan sus líneas con las de ICG
                    para saber qué producto de ICG es cada producto del proveedor. De ahí salen las relaciones con Items SAP.
                </p>

                <div class="flex flex-col sm:flex-row sm:items-center gap-3">
                    <a href="{{ route('conciliacion.archivo.plantilla') }}"
                       class="inline-flex items-center justify-center px-4 py-2 border border-indigo-600 text-indigo-600 rounded hover:bg-indigo-50 text-sm">
                        ⬇ Descargar plantilla (Excel)
                    </a>
                    <input type="file" x-ref="archivo" accept=".xlsx,.csv,.txt"
                           class="flex-1 text-sm text-gray-600 file:mr-3 file:py-2 file:px-4 file:rounded file:border-0 file:bg-gray-100 file:text-gray-700">
                    <button type="button" @click="leer()" :disabled="leyendo"
                            class="px-5 py-2 bg-indigo-600 text-white rounded hover:bg-indigo-700 text-sm disabled:opacity-60">
                        <span x-show="!leyendo">Leer archivo</span>
                        <span x-show="leyendo" x-cloak>Leyendo…</span>
                    </button>
                </div>
                <p x-show="errorArchivo" x-cloak x-text="errorArchivo" class="mt-3 text-sm text-red-600"></p>

                <details class="mt-4 text-sm">
                    <summary class="cursor-pointer text-gray-500">Qué columnas lleva la plantilla</summary>
                    <table class="mt-2 w-full text-xs">
                        <thead class="bg-gray-50 dark:bg-gray-700 text-gray-500 uppercase">
                            <tr><th class="px-2 py-1 text-left">Columna</th><th class="px-2 py-1 text-left">Obligatoria</th><th class="px-2 py-1 text-left">Qué poner</th></tr>
                        </thead>
                        <tbody>
                            @foreach($columnas as $c)
                                <tr class="border-b dark:border-gray-700">
                                    <td class="px-2 py-1 font-mono">{{ $c['nombre'] }}</td>
                                    <td class="px-2 py-1">{{ $c['obligatoria'] ? 'Sí' : 'No' }}</td>
                                    <td class="px-2 py-1 text-gray-600 dark:text-gray-400">{{ $c['ayuda'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                    <p class="mt-2 text-xs text-gray-500">
                        Una fila por cada línea de factura, repitiendo en cada línea los datos de la factura. También sirve la hoja
                        «Lineas» del Excel que exporta ICG, o un .csv con las mismas columnas.
                    </p>
                </details>

                <template x-if="facturas.length">
                    <div class="mt-5 space-y-3">
                        <p class="text-sm text-gray-700 dark:text-gray-300">
                            Se leyeron <strong x-text="facturas.length"></strong> facturas
                            (<span x-text="lineasLeidas"></span> líneas) de <strong x-text="proveedores.length"></strong> proveedores.
                        </p>
                        <template x-if="avisos.length">
                            <details class="text-sm text-amber-700">
                                <summary class="cursor-pointer" x-text="avisos.length + ' aviso(s) al leer el archivo'"></summary>
                                <ul class="list-disc ml-6 mt-1 text-xs">
                                    <template x-for="a in avisos" :key="a"><li x-text="a"></li></template>
                                </ul>
                            </details>
                        </template>

                        <div class="overflow-x-auto">
                            <table class="w-full text-sm">
                                <thead class="bg-gray-50 dark:bg-gray-700 text-xs uppercase text-gray-500">
                                    <tr>
                                        <th class="px-3 py-2 text-left">NIT</th>
                                        <th class="px-3 py-2 text-left">Proveedor</th>
                                        <th class="px-3 py-2 text-right">Facturas</th>
                                        <th class="px-3 py-2 text-right">Líneas</th>
                                        <th class="px-3 py-2 text-left">En la plataforma</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <template x-for="p in proveedores" :key="p.nit">
                                        <tr class="border-b dark:border-gray-700">
                                            <td class="px-3 py-2 font-mono text-xs" x-text="p.nit"></td>
                                            <td class="px-3 py-2" x-text="p.nombre"></td>
                                            <td class="px-3 py-2 text-right" x-text="p.facturas"></td>
                                            <td class="px-3 py-2 text-right" x-text="p.lineas"></td>
                                            <td class="px-3 py-2">
                                                <span x-show="p.en_plataforma" class="text-green-700">✓ Registrado</span>
                                                <span x-show="!p.en_plataforma" class="text-amber-600">No está: créalo para poder guardar sus relaciones</span>
                                            </td>
                                        </tr>
                                    </template>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </template>
            </div>

            {{-- ───────────── 2. Procesar ───────────── --}}
            <div class="bg-white dark:bg-gray-800 shadow-sm sm:rounded-lg p-6" x-show="facturas.length" x-cloak>
                <h3 class="font-semibold text-gray-900 dark:text-gray-100 mb-1">2. Busca las facturas en el correo y cruza las líneas</h3>
                <p class="text-sm text-gray-500 mb-4">
                    Para aprender las equivalencias no hace falta revisar todas las facturas de un proveedor: con unas pocas por
                    proveedor se obtienen sus códigos. Cada factura tarda unos segundos.
                </p>

                <div class="flex flex-wrap items-center gap-x-6 gap-y-2 text-sm">
                    <label class="flex items-center gap-2">
                        Máximo de facturas por proveedor
                        <input type="number" min="0" x-model.number="maxPorProveedor" :disabled="procesando"
                               class="w-20 rounded border-gray-300 dark:bg-gray-700 dark:border-gray-600 dark:text-gray-100 text-sm">
                        <span class="text-xs text-gray-400">(0 = todas)</span>
                    </label>
                    <label class="flex items-center gap-2">
                        <input type="checkbox" x-model="soloRegistrados" :disabled="procesando" class="rounded border-gray-300">
                        Solo proveedores que ya están en la plataforma
                    </label>
                </div>

                <div class="mt-4 flex flex-wrap items-center gap-3">
                    <button type="button" @click="procesar()" :disabled="procesando || !plan.length"
                            class="px-5 py-2 bg-indigo-600 text-white rounded hover:bg-indigo-700 text-sm disabled:opacity-50">
                        <span x-show="!procesando" x-text="'Procesar ' + plan.length + ' factura(s)'"></span>
                        <span x-show="procesando" x-cloak>Procesando…</span>
                    </button>
                    <button type="button" x-show="procesando" x-cloak @click="detener = true"
                            class="px-4 py-2 border border-gray-300 rounded text-sm text-gray-700 hover:bg-gray-50">
                        Detener
                    </button>
                    <span class="text-sm text-gray-500" x-show="procesando" x-cloak
                          x-text="hechas + ' de ' + total + ' procesadas'"></span>
                </div>

                <div class="mt-3 h-2 bg-gray-200 rounded overflow-hidden" x-show="total > 0" x-cloak>
                    <div class="h-2 bg-indigo-600 transition-all" :style="'width:' + (total ? Math.round(hechas * 100 / total) : 0) + '%'"></div>
                </div>

                <p x-show="fatal" x-cloak x-text="fatal" class="mt-3 text-sm text-red-600"></p>

                <div class="mt-4 flex flex-wrap gap-x-6 gap-y-1 text-sm" x-show="procesadas.length" x-cloak>
                    <span class="text-green-700">Conciliadas: <strong x-text="contar('conciliada')"></strong></span>
                    <span class="text-amber-700">No halladas en el correo: <strong x-text="contar('no_encontrada')"></strong></span>
                    <span class="text-amber-700">Sin XML: <strong x-text="contar('sin_xml')"></strong></span>
                    <span class="text-red-700">Con error: <strong x-text="contar('error')"></strong></span>
                </div>

                <div class="mt-4 overflow-x-auto" x-show="procesadas.length" x-cloak>
                    <table class="w-full text-sm">
                        <thead class="bg-gray-50 dark:bg-gray-700 text-xs uppercase text-gray-500">
                            <tr>
                                <th class="px-3 py-2 text-left">Factura</th>
                                <th class="px-3 py-2 text-left">Proveedor</th>
                                <th class="px-3 py-2 text-left">Estado</th>
                                <th class="px-3 py-2 text-left" title="NIT · Número · Fecha · Subtotal">Cabecera</th>
                                <th class="px-3 py-2 text-left">Líneas</th>
                                <th class="px-3 py-2"></th>
                            </tr>
                        </thead>
                        <tbody>
                            <template x-for="f in procesadas" :key="f.nit + '|' + f.numero">
                                <tr class="border-b dark:border-gray-700 align-top">
                                    <td class="px-3 py-2 font-mono text-xs">
                                        <span x-text="f.numero"></span>
                                        <div class="text-gray-400" x-show="f.resultado && f.resultado.aviso" x-text="f.resultado && f.resultado.aviso"></div>
                                    </td>
                                    <td class="px-3 py-2" x-text="f.proveedor || (f.resultado && f.resultado.proveedor ? f.resultado.proveedor.nombre : '')"></td>
                                    <td class="px-3 py-2">
                                        <span class="px-2 py-0.5 rounded-full text-xs font-semibold" :class="clase(f.estado)" x-text="textoEstado(f.estado)"></span>
                                        <div class="text-xs text-gray-500 mt-1" x-show="f.resultado && f.resultado.mensaje" x-text="f.resultado && f.resultado.mensaje"></div>
                                    </td>
                                    <td class="px-3 py-2 text-xs whitespace-nowrap">
                                        <template x-if="f.resultado && f.resultado.cabecera">
                                            <span>
                                                <span :class="color(f.resultado.cabecera.nit)" title="NIT" x-text="marca(f.resultado.cabecera.nit)"></span>
                                                <span :class="color(f.resultado.cabecera.numero)" title="Número" x-text="marca(f.resultado.cabecera.numero)"></span>
                                                <span :class="color(f.resultado.cabecera.fecha)" title="Fecha" x-text="marca(f.resultado.cabecera.fecha)"></span>
                                                <span :class="color(f.resultado.cabecera.subtotal)" title="Subtotal" x-text="marca(f.resultado.cabecera.subtotal)"></span>
                                            </span>
                                        </template>
                                    </td>
                                    <td class="px-3 py-2 text-xs">
                                        <template x-if="f.resultado && f.resultado.lineas && f.resultado.lineas.length">
                                            <span>
                                                <span x-text="f.resultado.lineas.length"></span> ·
                                                <span class="text-green-700" x-text="porConfianza(f, 'alta') + ' altas'"></span> ·
                                                <span class="text-amber-700" x-text="porConfianza(f, 'media') + ' medias'"></span>
                                                <span class="text-red-700" x-show="sinCruce(f)" x-text="' · ' + sinCruce(f) + ' sin cruce'"></span>
                                            </span>
                                        </template>
                                    </td>
                                    <td class="px-3 py-2 text-right">
                                        <button type="button" class="text-indigo-600 text-xs hover:underline"
                                                x-show="f.resultado && f.resultado.lineas && f.resultado.lineas.length"
                                                @click="f.abierta = !f.abierta" x-text="f.abierta ? 'Ocultar' : 'Ver líneas'"></button>
                                    </td>
                                </tr>
                            </template>
                        </tbody>
                    </table>
                </div>

                {{-- Detalle de líneas de las facturas abiertas --}}
                <template x-for="f in procesadas.filter(x => x.abierta)" :key="'d' + f.nit + '|' + f.numero">
                    <div class="mt-4 border rounded p-3 dark:border-gray-700">
                        <div class="text-sm font-semibold mb-2" x-text="'Factura ' + f.numero"></div>
                        <div class="overflow-x-auto">
                            <table class="w-full text-xs">
                                <thead class="bg-gray-50 dark:bg-gray-700 uppercase text-gray-500">
                                    <tr>
                                        <th class="px-2 py-1 text-left">Producto del proveedor (XML)</th>
                                        <th class="px-2 py-1 text-left">Artículo ICG</th>
                                        <th class="px-2 py-1 text-left">Item SAP</th>
                                        <th class="px-2 py-1 text-left">Cruce</th>
                                        <th class="px-2 py-1 text-left">Acción</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <template x-for="(l, i) in f.resultado.lineas" :key="i">
                                        <tr class="border-b dark:border-gray-700">
                                            <td class="px-2 py-1">
                                                <span class="font-mono" x-text="l.xml.codigo"></span> · <span x-text="l.xml.descripcion"></span>
                                                <div class="text-gray-400" x-text="l.xml.cantidad + ' ' + l.xml.unidad + ' · $' + fmt(l.xml.total)"></div>
                                            </td>
                                            <td class="px-2 py-1">
                                                <template x-if="l.icg">
                                                    <span><span class="font-mono" x-text="l.icg.cod_articulo"></span> · <span x-text="l.icg.articulo"></span>
                                                    <div class="text-gray-400" x-text="l.icg.unidades + ' ' + l.icg.unidad_medida + ' · $' + fmt(l.icg.total)"></div></span>
                                                </template>
                                                <span x-show="!l.icg" class="text-red-600">sin cruce</span>
                                            </td>
                                            <td class="px-2 py-1">
                                                <template x-if="l.item"><span><span class="font-mono" x-text="l.item.codigo"></span> · <span x-text="l.item.descripcion"></span></span></template>
                                            </td>
                                            <td class="px-2 py-1">
                                                <span x-text="textoTipo(l.tipo)"></span>
                                                <span class="px-1.5 py-0.5 rounded-full font-semibold ml-1" :class="claseConfianza(l.confianza)" x-show="l.confianza" x-text="l.confianza"></span>
                                                <div class="text-gray-400" x-show="l.factor && l.factor !== 1" x-text="'factor ' + l.factor"></div>
                                            </td>
                                            <td class="px-2 py-1" x-text="textoAccion(l.accion)"></td>
                                        </tr>
                                    </template>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </template>
            </div>

            {{-- ───────────── 3. Relaciones propuestas ───────────── --}}
            <div class="bg-white dark:bg-gray-800 shadow-sm sm:rounded-lg p-6" x-show="propuestas.length || cargandoPropuestas || mensajeGuardado" x-cloak>
                <div class="flex flex-wrap items-center justify-between gap-2 mb-1">
                    <h3 class="font-semibold text-gray-900 dark:text-gray-100">3. Revisa y guarda las relaciones propuestas</h3>
                    <button type="button" @click="cargarPropuestas()" :disabled="cargandoPropuestas"
                            class="text-sm text-indigo-600 hover:underline disabled:opacity-50">↻ Actualizar propuestas</button>
                </div>
                <p class="text-sm text-gray-500 mb-4">
                    Lo de confianza alta viene marcado. Lo de confianza media conviene revisarlo antes de marcarlo.
                    Lo que choca con las reglas de la tabla (una referencia = un item, y un item = una referencia por proveedor)
                    no se puede guardar y queda explicado.
                </p>

                <div class="flex flex-wrap gap-x-6 gap-y-1 text-sm mb-3">
                    <span class="text-green-700">Nuevas: <strong x-text="propuestas.filter(p => p.estado === 'nueva').length"></strong></span>
                    <span class="text-gray-600">Ya existían: <strong x-text="propuestas.filter(p => p.estado === 'ya_existe').length"></strong></span>
                    <span class="text-red-700">En conflicto: <strong x-text="propuestas.filter(p => p.estado === 'conflicto').length"></strong></span>
                </div>

                <div class="overflow-x-auto" x-show="propuestas.length">
                    <table class="w-full text-sm">
                        <thead class="bg-gray-50 dark:bg-gray-700 text-xs uppercase text-gray-500">
                            <tr>
                                <th class="px-2 py-2"></th>
                                <th class="px-2 py-2 text-left">Proveedor</th>
                                <th class="px-2 py-2 text-left">Producto del proveedor</th>
                                <th class="px-2 py-2 text-left">Item SAP</th>
                                <th class="px-2 py-2 text-left">Unidad</th>
                                <th class="px-2 py-2 text-left">Factor</th>
                                <th class="px-2 py-2 text-left">Visto</th>
                                <th class="px-2 py-2 text-left">Confianza</th>
                                <th class="px-2 py-2 text-left">Estado</th>
                            </tr>
                        </thead>
                        <tbody>
                            <template x-for="p in propuestas" :key="p.clave">
                                <tr class="border-b dark:border-gray-700 align-top" :class="p.estado === 'nueva' ? '' : 'bg-gray-50 dark:bg-gray-900/30 text-gray-500'">
                                    <td class="px-2 py-2">
                                        <input type="checkbox" x-model="p.marcada" :disabled="!p.seleccionable" class="rounded border-gray-300">
                                    </td>
                                    <td class="px-2 py-2 text-xs" x-text="p.proveedor"></td>
                                    <td class="px-2 py-2">
                                        <span class="font-mono text-xs" x-text="p.codigo"></span>
                                        <div class="text-xs text-gray-500" x-text="p.descripcion"></div>
                                    </td>
                                    <td class="px-2 py-2">
                                        <span class="font-mono text-xs" x-text="p.item_codigo"></span>
                                        <div class="text-xs text-gray-500" x-text="p.item_descripcion"></div>
                                    </td>
                                    <td class="px-2 py-2 text-xs" x-text="p.unidad_proveedor"></td>
                                    <td class="px-2 py-2">
                                        <input type="number" step="any" min="0" x-model.number="p.factor" :disabled="!p.seleccionable"
                                               class="w-20 rounded border-gray-300 dark:bg-gray-700 dark:border-gray-600 dark:text-gray-100 text-xs py-1">
                                    </td>
                                    <td class="px-2 py-2 text-xs" x-text="p.veces + ' en ' + p.facturas + ' fact.'"></td>
                                    <td class="px-2 py-2">
                                        <span class="px-2 py-0.5 rounded-full text-xs font-semibold" :class="claseConfianza(p.confianza)" x-text="p.confianza"></span>
                                    </td>
                                    <td class="px-2 py-2 text-xs">
                                        <span x-show="p.estado === 'nueva'" class="text-green-700">Nueva</span>
                                        <span x-show="p.estado === 'ya_existe'">Ya existe</span>
                                        <span x-show="p.estado === 'conflicto'" class="text-red-700">Conflicto</span>
                                        <div class="text-gray-500" x-show="p.motivo" x-text="p.motivo"></div>
                                        <div class="text-amber-700" x-show="p.nota" x-text="p.nota"></div>
                                    </td>
                                </tr>
                            </template>
                        </tbody>
                    </table>
                </div>

                <div class="mt-4 flex flex-wrap items-center gap-3">
                    <button type="button" @click="guardar()" :disabled="guardando || !marcadas.length"
                            class="px-5 py-2 bg-green-600 text-white rounded hover:bg-green-700 text-sm disabled:opacity-50">
                        <span x-show="!guardando" x-text="'Guardar ' + marcadas.length + ' relación(es)'"></span>
                        <span x-show="guardando" x-cloak>Guardando…</span>
                    </button>
                    <button type="button" @click="marcarSeguras()" class="text-sm text-indigo-600 hover:underline">
                        Marcar solo las de confianza alta
                    </button>
                    <button type="button" @click="propuestas.forEach(p => p.marcada = false)" class="text-sm text-gray-500 hover:underline">
                        Quitar todas
                    </button>
                </div>

                <p x-show="mensajeGuardado" x-cloak x-text="mensajeGuardado" class="mt-3 text-sm text-green-700"></p>
                <ul x-show="omitidas.length" x-cloak class="mt-2 text-xs text-amber-700 list-disc ml-5">
                    <template x-for="o in omitidas" :key="o.codigo + o.motivo"><li x-text="o.codigo + ': ' + o.motivo"></li></template>
                </ul>
                <p x-show="errorPropuestas" x-cloak x-text="errorPropuestas" class="mt-3 text-sm text-red-600"></p>
            </div>
        </div>
    </div>

    <script>
        function conciliarArchivo(cfg) {
            return {
                // 1. archivo
                leyendo: false, errorArchivo: '', avisos: [], facturas: [], proveedores: [],
                // 2. procesar
                maxPorProveedor: 5, soloRegistrados: true,
                procesando: false, detener: false, fatal: '', total: 0, hechas: 0,
                // 3. propuestas
                propuestas: [], cargandoPropuestas: false, guardando: false,
                mensajeGuardado: '', omitidas: [], errorPropuestas: '',

                // ───── utilidades ─────
                async enviar(url, opciones) {
                    const r = await fetch(url, Object.assign({ method: 'POST' }, opciones, {
                        headers: Object.assign({ 'Accept': 'application/json', 'X-CSRF-TOKEN': cfg.csrf }, opciones.headers || {}),
                    }));
                    let datos = null;
                    try { datos = await r.json(); } catch (e) { /* respuesta sin JSON */ }
                    if (!r.ok) {
                        const detalle = datos && datos.errors ? Object.values(datos.errors)[0][0] : null;
                        throw new Error((datos && (datos.error || detalle || datos.message)) || ('Error ' + r.status));
                    }
                    return datos;
                },
                enviarJson(url, cuerpo) {
                    return this.enviar(url, { headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(cuerpo) });
                },
                fmt(n) { return Number(n || 0).toLocaleString('es-CO', { maximumFractionDigits: 2 }); },

                // ───── 1. leer el archivo ─────
                async leer() {
                    const archivo = this.$refs.archivo.files[0];
                    this.errorArchivo = '';
                    if (!archivo) { this.errorArchivo = 'Selecciona un archivo .xlsx o .csv.'; return; }

                    const datos = new FormData();
                    datos.append('archivo', archivo);
                    this.leyendo = true;
                    try {
                        const r = await this.enviar(cfg.urlLeer, { body: datos });
                        this.facturas = r.facturas.map(f => Object.assign(f, { estado: 'pendiente', resultado: null, abierta: false }));
                        this.proveedores = r.proveedores;
                        this.avisos = r.avisos;
                        this.propuestas = []; this.omitidas = []; this.mensajeGuardado = ''; this.fatal = '';
                        this.total = 0; this.hechas = 0;
                    } catch (e) {
                        this.errorArchivo = e.message;
                        this.facturas = []; this.proveedores = [];
                    } finally {
                        this.leyendo = false;
                    }
                },
                get lineasLeidas() { return this.facturas.reduce((s, f) => s + f.lineas.length, 0); },
                registrado(nit) {
                    const p = this.proveedores.find(x => x.nit === nit);
                    return !!(p && p.en_plataforma);
                },

                // ───── 2. procesar ─────
                // Facturas que se procesarían ahora: las pendientes, con el tope por proveedor (contando las ya procesadas)
                get plan() {
                    const max = Number(this.maxPorProveedor) || 0;
                    const por = {};
                    this.facturas.forEach(f => { if (f.estado !== 'pendiente') por[f.nit] = (por[f.nit] || 0) + 1; });
                    return this.facturas.filter(f => {
                        if (f.estado !== 'pendiente') return false;
                        if (this.soloRegistrados && !this.registrado(f.nit)) return false;
                        por[f.nit] = (por[f.nit] || 0) + 1;
                        return max === 0 || por[f.nit] <= max;
                    });
                },
                get procesadas() { return this.facturas.filter(f => f.estado !== 'pendiente'); },
                contar(estado) { return this.facturas.filter(f => f.estado === estado).length; },
                porConfianza(f, nivel) { return f.resultado.lineas.filter(l => l.confianza === nivel).length; },
                sinCruce(f) { return f.resultado.lineas.filter(l => !l.icg).length; },

                async procesar() {
                    if (this.procesando) return;
                    const cola = this.plan;
                    this.detener = false; this.fatal = ''; this.procesando = true;
                    this.total = cola.length; this.hechas = 0;

                    try {
                        for (const f of cola) {
                            if (this.detener) break;
                            f.estado = 'procesando';
                            try {
                                const r = await this.enviarJson(cfg.urlProcesar, {
                                    nit: f.nit, numero: f.numero, fecha: f.fecha, subtotal: f.subtotal, lineas: f.lineas,
                                });
                                f.resultado = r;
                                f.estado = r.estado;
                                if (r.fatal) { this.fatal = r.mensaje; break; }
                            } catch (e) {
                                f.resultado = { estado: 'error', mensaje: e.message, lineas: [] };
                                f.estado = 'error';
                            }
                            this.hechas++;
                        }
                    } finally {
                        this.procesando = false;
                    }

                    await this.cargarPropuestas();
                },

                // ───── 3. propuestas ─────
                lineasCruzadas() {
                    const lineas = [];
                    this.facturas.filter(f => f.estado === 'conciliada').forEach(f => {
                        const prov = f.resultado.proveedor;
                        if (!prov) return;
                        f.resultado.lineas.forEach(l => {
                            if (!l.item || !l.confianza) return;
                            lineas.push({
                                proveedor_id: prov.id, proveedor: prov.nombre, factura: f.numero,
                                codigo: l.xml.codigo, descripcion: l.xml.descripcion, unidad: l.xml.unidad, precio: l.xml.precio,
                                item_id: l.item.id, item_codigo: l.item.codigo, item_descripcion: l.item.descripcion,
                                tipo: l.tipo, confianza: l.confianza, factor: l.factor,
                            });
                        });
                    });
                    return lineas;
                },
                async cargarPropuestas() {
                    const lineas = this.lineasCruzadas();
                    this.errorPropuestas = '';
                    if (!lineas.length) { this.propuestas = []; return; }

                    this.cargandoPropuestas = true;
                    try {
                        const r = await this.enviarJson(cfg.urlPropuestas, { lineas });
                        this.propuestas = r.propuestas.map(p => Object.assign(p, { marcada: !!p.seleccionada }));
                    } catch (e) {
                        this.errorPropuestas = e.message;
                    } finally {
                        this.cargandoPropuestas = false;
                    }
                },
                get marcadas() { return this.propuestas.filter(p => p.marcada && p.seleccionable); },
                marcarSeguras() {
                    this.propuestas.forEach(p => { p.marcada = p.seleccionable && p.confianza === 'alta' && !p.nota; });
                },
                async guardar() {
                    const filas = this.marcadas.map(p => ({
                        proveedor_id: p.proveedor_id, codigo: p.codigo, item_id: p.item_id,
                        unidad_proveedor: p.unidad_proveedor, factor: p.factor, precio: p.precio,
                    }));
                    if (!filas.length) return;

                    this.guardando = true; this.errorPropuestas = ''; this.mensajeGuardado = ''; this.omitidas = [];
                    try {
                        const r = await this.enviarJson(cfg.urlAplicar, { filas });
                        this.mensajeGuardado = r.guardadas + ' relación(es) guardada(s).' + (r.omitidas.length ? ' ' + r.omitidas.length + ' se omitieron:' : '');
                        this.omitidas = r.omitidas;
                        await this.cargarPropuestas();
                    } catch (e) {
                        this.errorPropuestas = e.message;
                    } finally {
                        this.guardando = false;
                    }
                },

                // ───── textos y colores ─────
                textoEstado(e) {
                    return { procesando: 'Procesando…', conciliada: 'Conciliada', no_encontrada: 'No está en el correo', sin_xml: 'Sin XML', error: 'Error' }[e] || e;
                },
                clase(e) {
                    return { conciliada: 'bg-green-100 text-green-800', procesando: 'bg-blue-100 text-blue-800', error: 'bg-red-100 text-red-800' }[e] || 'bg-amber-100 text-amber-800';
                },
                claseConfianza(c) {
                    return { alta: 'bg-green-100 text-green-800', media: 'bg-amber-100 text-amber-800', baja: 'bg-red-100 text-red-800' }[c] || 'bg-gray-100 text-gray-600';
                },
                marca(v) { return v === null || v === undefined ? '–' : (v ? '✔' : '✘'); },
                color(v) { return v === null || v === undefined ? 'text-gray-400' : (v ? 'text-green-600' : 'text-red-600'); },
                textoTipo(t) {
                    return {
                        exacto: 'Exacto', conversion: 'Conversión de unidad', agrupada: 'Varias líneas en una', diferencia_cantidad: 'Cantidad distinta en ICG',
                        descuento_o_ajuste: 'Valor distinto (descuento)', solo_descripcion: 'Solo por nombre', sin_match: 'Sin cruce',
                    }[t] || t;
                },
                textoAccion(a) {
                    return {
                        nueva: 'Relación nueva', ya_relacionada: 'Ya relacionada', distinta: 'Ya relacionada con otro item',
                        sin_cruce: 'No se pudo cruzar', sin_proveedor: 'El proveedor no está en la plataforma', sin_item: 'El artículo no existe en Items SAP',
                    }[a] || a;
                },
            };
        }
    </script>
</x-app-layout>
