<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('item_referencias_proveedor', function (Blueprint $table) {
            $table->string('unidad_proveedor', 20)->nullable()->after('referencia')
                ->comment('Unidad con que factura el proveedor (unitCode del XML)');
            $table->decimal('factor_conversion', 12, 4)->default(1)->after('unidad_proveedor')
                ->comment('Unidades nuestras por cada unidad del proveedor');
            $table->decimal('precio_unitario', 14, 2)->nullable()->after('factor_conversion')
                ->comment('Precio unitario del producto, en la unidad del proveedor');

            // Llave compuesta: un proveedor se relaciona una sola vez con cada item
            $table->unique(['proveedor_id', 'item_id'], 'item_ref_proveedor_item_unique');
        });
    }

    public function down(): void
    {
        Schema::table('item_referencias_proveedor', function (Blueprint $table) {
            $table->dropUnique('item_ref_proveedor_item_unique');
            $table->dropColumn(['unidad_proveedor', 'factor_conversion', 'precio_unitario']);
        });
    }
};
