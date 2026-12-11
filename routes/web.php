<?php

use App\Http\Controllers\ConciliacionArchivoController;
use App\Http\Controllers\ConciliacionController;
use App\Http\Controllers\DocumentoController;
use App\Http\Controllers\ItemController;
use App\Http\Controllers\ItemReferenciaController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ProveedorController;
use App\Http\Controllers\RoleController;
use App\Http\Controllers\SapTestController;
use App\Http\Controllers\SerieController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\GmailController;
use App\Http\Controllers\WebformController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

// ── Gmail OAuth callback (Google redirige aquí, sin auth middleware) ────────
Route::get('/gmail/callback', [GmailController::class, 'callback'])->name('gmail.callback');

// ── Webform público (embebible via iframe) ──────────────────────────────────
Route::get('/webform/pedido',  [WebformController::class, 'show'])->name('webform.show');
Route::post('/webform/pedido', [WebformController::class, 'store'])->name('webform.store');
Route::get('/webform/proveedores/{proveedor}/items', [WebformController::class, 'itemsProveedor'])
    ->name('webform.items-proveedor');
Route::get('/webform/factura', [GmailController::class, 'buscarWebform'])
    ->middleware('throttle:15,1')
    ->name('webform.factura');
// ───────────────────────────────────────────────────────────────────────────

Route::get('/dashboard', function () {
    return view('dashboard');
})->middleware(['auth', 'verified'])->name('dashboard');

Route::middleware('auth')->group(function () {
    // Perfil propio
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

    // Gestión de usuarios (requiere permiso users.view como mínimo)
    Route::middleware('permission:users.view')->group(function () {
        Route::get('/users', [UserController::class, 'index'])->name('users.index');
        Route::get('/users/{user}', [UserController::class, 'show'])->name('users.show');
    });

    Route::middleware('permission:users.edit')->group(function () {
        Route::get('/users/{user}/edit', [UserController::class, 'edit'])->name('users.edit');
        Route::put('/users/{user}', [UserController::class, 'update'])->name('users.update');
        Route::patch('/users/{user}/toggle', [UserController::class, 'toggleStatus'])->name('users.toggle');
    });

    Route::delete('/users/{user}', [UserController::class, 'destroy'])
        ->middleware('permission:users.delete')
        ->name('users.destroy');

    // Gestión de roles (requiere permiso roles.view como mínimo)
    Route::middleware('permission:roles.view')->group(function () {
        Route::get('/roles', [RoleController::class, 'index'])->name('roles.index');
    });

    Route::middleware('permission:roles.create')->group(function () {
        Route::get('/roles/create', [RoleController::class, 'create'])->name('roles.create');
        Route::post('/roles', [RoleController::class, 'store'])->name('roles.store');
    });

    Route::middleware('permission:roles.edit')->group(function () {
        Route::get('/roles/{role}/edit', [RoleController::class, 'edit'])->name('roles.edit');
        Route::put('/roles/{role}', [RoleController::class, 'update'])->name('roles.update');
    });

    Route::delete('/roles/{role}', [RoleController::class, 'destroy'])
        ->middleware('permission:roles.delete')
        ->name('roles.destroy');

    // Proveedores — rutas estáticas ANTES de las de parámetro
    Route::middleware('permission:proveedores.create')->group(function () {
        Route::get('/proveedores/create', [ProveedorController::class, 'create'])->name('proveedores.create');
        Route::post('/proveedores', [ProveedorController::class, 'store'])->name('proveedores.store');
    });
    Route::middleware('permission:proveedores.view')->group(function () {
        Route::get('/proveedores', [ProveedorController::class, 'index'])->name('proveedores.index');
        Route::get('/proveedores/{proveedor}', [ProveedorController::class, 'show'])->name('proveedores.show');
    });
    Route::middleware('permission:proveedores.create')->group(function () {
        Route::post('proveedores/{proveedor}/items', [ProveedorController::class, 'addItems'])->name('proveedores.items.add');
    });
    Route::middleware('permission:proveedores.edit')->group(function () {
        Route::get('/proveedores/{proveedor}/edit', [ProveedorController::class, 'edit'])->name('proveedores.edit');
        Route::put('/proveedores/{proveedor}', [ProveedorController::class, 'update'])->name('proveedores.update');
        Route::patch('/proveedores/{proveedor}', [ProveedorController::class, 'update']);
    });
    Route::delete('proveedores/{proveedor}', [ProveedorController::class, 'destroy'])
        ->middleware('permission:proveedores.delete')
        ->name('proveedores.destroy');
    Route::delete('proveedores/{proveedor}/items/{itemId}', [ProveedorController::class, 'removeItem'])
        ->middleware('permission:proveedores.edit')
        ->name('proveedores.items.remove');

    // Documentos — rutas estáticas ANTES de las de parámetro
    Route::middleware('permission:documentos.create')->group(function () {
        Route::get('/documentos/create', [DocumentoController::class, 'create'])->name('documentos.create');
        Route::post('/documentos', [DocumentoController::class, 'store'])->name('documentos.store');
        Route::get('proveedores/{proveedor}/items-json', [DocumentoController::class, 'itemsProveedor'])
            ->name('documentos.items-proveedor');
    });
    Route::middleware('permission:documentos.view')->group(function () {
        Route::get('/documentos', [DocumentoController::class, 'index'])->name('documentos.index');
        Route::get('/documentos/{documento}', [DocumentoController::class, 'show'])->name('documentos.show');
    });
    Route::patch('documentos/{documento}/estado', [DocumentoController::class, 'updateEstado'])
        ->middleware('permission:documentos.estado')
        ->name('documentos.estado');
    Route::post('documentos/{documento}/ingreso', [DocumentoController::class, 'registrarIngreso'])
        ->middleware('permission:documentos.estado')
        ->name('documentos.ingreso');
    Route::post('documentos/{documento}/diferencia', [DocumentoController::class, 'procesarDiferencia'])
        ->middleware('permission:documentos.estado')
        ->name('documentos.diferencia');
    Route::delete('documentos/{documento}', [DocumentoController::class, 'destroy'])
        ->middleware('permission:documentos.delete')
        ->name('documentos.destroy');

    // SAP API Tester
    Route::get('/sap/test', [SapTestController::class, 'index'])->name('sap.test');
    Route::get('/sap/test/payload/{documento}', [SapTestController::class, 'payload'])->name('sap.test.payload');
    Route::get('/sap/test/ingreso/{documento}', [SapTestController::class, 'payloadIngreso'])->name('sap.test.ingreso');
    Route::post('/sap/test/enviar', [SapTestController::class, 'enviar'])->name('sap.test.enviar');

    // Items SAP (BD remota, solo lectura)
    Route::middleware('permission:itemssap.view')->group(function () {
        Route::get('/items', [ItemController::class, 'index'])->name('items.index');
        Route::get('/items/buscar', [ItemController::class, 'buscar'])->name('items.buscar');
        Route::get('/items/{item}', [ItemController::class, 'show'])->name('items.show');
    });

    // Referencias de proveedor por item (equivalencias proveedor → item SAP)
    Route::middleware('permission:proveedores.edit')->group(function () {
        Route::post('/items/{item}/referencias', [ItemReferenciaController::class, 'store'])->name('items.referencias.store');
        Route::delete('/items/{item}/referencias/{referencia}', [ItemReferenciaController::class, 'destroy'])->name('items.referencias.destroy');
    });

    // Conciliación de facturas: relacionar líneas del XML con Items SAP
    Route::middleware('permission:proveedores.edit')->prefix('conciliacion')->name('conciliacion.')->group(function () {
        Route::get('/', [ConciliacionController::class, 'index'])->name('index');
        Route::get('/buscar', [ConciliacionController::class, 'buscar'])->name('buscar');
        Route::get('/relaciones', [ConciliacionController::class, 'relaciones'])->name('relaciones');
        Route::post('/guardar', [ConciliacionController::class, 'guardar'])->name('guardar');
        Route::delete('/referencias/{referencia}', [ConciliacionController::class, 'eliminar'])->name('eliminar');

        // Conciliar desde un archivo de ICG
        Route::get('/archivo', [ConciliacionArchivoController::class, 'index'])->name('archivo');
        Route::get('/archivo/plantilla', [ConciliacionArchivoController::class, 'plantilla'])->name('archivo.plantilla');
        Route::post('/archivo/leer', [ConciliacionArchivoController::class, 'leer'])->name('archivo.leer');
        Route::post('/archivo/procesar', [ConciliacionArchivoController::class, 'procesar'])->name('archivo.procesar');
        Route::post('/archivo/propuestas', [ConciliacionArchivoController::class, 'propuestas'])->name('archivo.propuestas');
        Route::post('/archivo/aplicar', [ConciliacionArchivoController::class, 'aplicar'])->name('archivo.aplicar');
    });

    // Series SAP (BD remota, solo lectura)
    Route::middleware('permission:seriessap.view')->group(function () {
        Route::get('/series', [SerieController::class, 'index'])->name('series.index');
        Route::get('/series/{serie}', [SerieController::class, 'show'])->name('series.show');
    });

    // Gmail
    Route::get('/gmail', [GmailController::class, 'index'])->name('gmail.index');
    Route::get('/gmail/redirect', [GmailController::class, 'redirect'])->name('gmail.redirect');
    Route::delete('/gmail/disconnect', [GmailController::class, 'disconnect'])->name('gmail.disconnect');
    Route::get('/gmail/buscar', [GmailController::class, 'buscar'])->name('gmail.buscar');
});

require __DIR__.'/auth.php';
