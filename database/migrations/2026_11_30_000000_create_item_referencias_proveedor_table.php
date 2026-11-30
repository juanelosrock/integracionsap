<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('item_referencias_proveedor', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('item_id')->index()->comment('ID del item en BD remota sapintegration');
            $table->foreignId('proveedor_id')->constrained('proveedores')->cascadeOnDelete();
            $table->string('referencia', 100)->comment('Código/referencia con que el proveedor identifica el producto');
            $table->timestamps();

            // Una referencia de un proveedor equivale a un único item nuestro
            $table->unique(['proveedor_id', 'referencia']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('item_referencias_proveedor');
    }
};
