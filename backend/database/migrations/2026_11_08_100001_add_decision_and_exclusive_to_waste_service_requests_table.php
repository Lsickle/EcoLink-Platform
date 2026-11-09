<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Spec 011 (data-model.md, research R1/R2/R8): la Solicitud de Cargue se decide
// completa, en uno o dos pasos.
//   - `is_exclusive_service`: el Generador pide servicio exclusivo (FR-029).
//     Solo se registra y se muestra; su efecto en la programación es de la
//     spec 012.
//   - `intermediary_decided_by/at`: quién aprobó el PRIMER paso (Subgestor) en
//     la cadena. Su presencia abre la visibilidad al Gestor (FR-011/FR-012).
//   - `decided_by/at`: la decisión final (aprobación del último paso o
//     rechazo en cualquier paso).
//   - `rejection_reason`: motivo del rechazo (FR-002).
// Gap de `esquema-bd` declarado en data-model.md: la skill no tiene ninguna de
// estas columnas. Aditiva: las filas existentes quedan con NULL/false.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('waste_service_requests', function (Blueprint $table) {
            $table->boolean('is_exclusive_service')->default(false)->after('requires_container_return');
            $table->foreignId('intermediary_decided_by')->nullable()->after('cancelled_at')
                ->constrained('users')->nullOnDelete();
            $table->timestampTz('intermediary_decided_at')->nullable()->after('intermediary_decided_by');
            $table->foreignId('decided_by')->nullable()->after('intermediary_decided_at')
                ->constrained('users')->nullOnDelete();
            $table->timestampTz('decided_at')->nullable()->after('decided_by');
            $table->text('rejection_reason')->nullable()->after('decided_at');

            $table->index('intermediary_decided_by');
            $table->index('decided_by');
        });
    }

    public function down(): void
    {
        Schema::table('waste_service_requests', function (Blueprint $table) {
            $table->dropIndex(['intermediary_decided_by']);
            $table->dropIndex(['decided_by']);
            $table->dropConstrainedForeignId('intermediary_decided_by');
            $table->dropConstrainedForeignId('decided_by');
            $table->dropColumn(['is_exclusive_service', 'intermediary_decided_at', 'decided_at', 'rejection_reason']);
        });
    }
};
