<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Diferencias entre cantidad y recibido: el documento de diferencia apunta al original
 * (documento_origen_id, uno solo por original) y cada una de sus líneas recuerda la línea
 * de la que sale y su diferencia con signo (recibido - cantidad). También se guarda el JSON
 * del pedido de compra enviado a SAP como evidencia.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('documentos', function (Blueprint $table) {
            $table->foreignId('documento_origen_id')->nullable()->after('created_by')->unique()
                ->constrained('documentos')->restrictOnDelete();
            $table->json('sap_payload')->nullable()->after('sap_http_code')
                ->comment('JSON del pedido de compra enviado a SAP');
        });

        Schema::table('documento_items', function (Blueprint $table) {
            $table->foreignId('item_origen_id')->nullable()->after('documento_id')
                ->constrained('documento_items')->nullOnDelete();
            $table->decimal('diferencia', 12, 2)->nullable()
                ->comment('recibido - cantidad de la línea original (negativo = faltante, positivo = sobrante)');
        });
    }

    public function down(): void
    {
        Schema::table('documento_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('item_origen_id');
            $table->dropColumn('diferencia');
        });

        Schema::table('documentos', function (Blueprint $table) {
            $table->dropConstrainedForeignId('documento_origen_id');
            $table->dropColumn('sap_payload');
        });
    }
};
