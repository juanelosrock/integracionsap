<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('documentos', function (Blueprint $table) {
            $table->string('mm_documento', 20)->nullable()->after('sap_enviado_at')
                ->comment('Nº de documento de material SAP del ingreso de mercancía');
            $table->string('mm_anio', 4)->nullable()->after('mm_documento');
            $table->integer('mm_http_code')->nullable()->after('mm_anio');
            $table->json('mm_respuesta')->nullable()->after('mm_http_code');
            $table->timestamp('mm_enviado_at')->nullable()->after('mm_respuesta');
        });
    }

    public function down(): void
    {
        Schema::table('documentos', function (Blueprint $table) {
            $table->dropColumn(['mm_documento', 'mm_anio', 'mm_http_code', 'mm_respuesta', 'mm_enviado_at']);
        });
    }
};
