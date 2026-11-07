<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Spec 009 (research R1/R3, data-model.md): solicitud de descargue creada por
// el Generador en autotransporte (D-RCP-02).
//   - `target_organization_id`: destinatario escogido (Gestor o Subgestor).
//     No siempre es el dueño de la sede receptora (US3), por eso no se infiere.
//     NULL en las solicitudes que nacen de una programación (D-PRG-13, FR-026).
//   - `intermediary_decided_by/at`: quién aprobó el PRIMER paso (Subgestor) en
//     la aprobación en dos pasos. `decided_by/at` sigue siendo la decisión
//     final, así que la cita de recepción y el manifiesto no cambian (FR-027).
// Aditiva: las filas existentes quedan con NULL.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('unload_requests', function (Blueprint $table) {
            $table->foreignId('target_organization_id')->nullable()->after('carrier_organization_id')
                ->constrained('organizations')->restrictOnDelete();
            $table->foreignId('intermediary_decided_by')->nullable()->after('submitted_at')
                ->constrained('users')->nullOnDelete();
            $table->timestampTz('intermediary_decided_at')->nullable()->after('intermediary_decided_by');

            $table->index('target_organization_id');
        });
    }

    public function down(): void
    {
        Schema::table('unload_requests', function (Blueprint $table) {
            $table->dropIndex(['target_organization_id']);
            $table->dropConstrainedForeignId('target_organization_id');
            $table->dropConstrainedForeignId('intermediary_decided_by');
            $table->dropColumn('intermediary_decided_at');
        });
    }
};
