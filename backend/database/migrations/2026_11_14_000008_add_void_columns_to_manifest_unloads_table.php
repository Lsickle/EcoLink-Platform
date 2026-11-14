<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 015 (T029, aclaración 15; patrón de `manifest_loads`, spec 013 P2):
 * anulación del manifiesto de descargue de un recorrido al volver a pesar
 * antes de las dos firmas. Aditiva: motivo, quién y cuándo, y el enlace al
 * manifiesto que lo reemplaza. El trigger `manifest_unloads_immutable_documents`
 * no protege estas columnas (el documento anulado no cambia; solo se marca).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('manifest_unloads', function (Blueprint $table) {
            $table->timestampTz('voided_at')->nullable();
            $table->foreignId('voided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('void_reason')->nullable();
            $table->foreignId('replaced_by_manifest_unload_id')->nullable()->constrained('manifest_unloads')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('manifest_unloads', function (Blueprint $table) {
            $table->dropConstrainedForeignId('replaced_by_manifest_unload_id');
            $table->dropConstrainedForeignId('voided_by');
            $table->dropColumn(['voided_at', 'void_reason']);
        });
    }
};
