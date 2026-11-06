<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Spec 006 -- Solicitar la evaluación a un Gestor o Subgestor sin escoger
// tratamiento (data-model.md, research R1). Tabla propia en vez de hacer
// anulable `waste_treatment_approvals.branch_treatment_id`: así esa tabla
// conserva sus dos invariantes (toda evaluación nace con tratamiento y su
// `organization_id` es siempre un Gestor) y la declinación y el reenvío en
// cadena tienen estado y motivo propios.
//
// FR-004 (una sola solicitud ACTIVA del mismo residuo al mismo destinatario)
// lo garantiza el índice único PARCIAL: una declinada o asignada no bloquea.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('waste_evaluation_requests', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique()->default(DB::raw('gen_random_uuid()'));
            $table->foreignId('waste_id')->constrained('wastes')->cascadeOnDelete();
            $table->foreignId('requested_by_organization_id')->constrained('organizations')->restrictOnDelete();
            $table->foreignId('recipient_organization_id')->constrained('organizations')->restrictOnDelete();
            $table->string('recipient_role', 20);
            $table->foreignId('parent_request_id')->nullable()->constrained('waste_evaluation_requests')->cascadeOnDelete();
            $table->string('status', 20)->default('PENDING');
            $table->foreignId('waste_treatment_approval_id')->nullable()->constrained('waste_treatment_approvals')->nullOnDelete();
            $table->text('decline_reason')->nullable();
            $table->foreignId('declined_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('declined_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->index(['recipient_organization_id', 'status']);
            $table->index('requested_by_organization_id');
            $table->index('parent_request_id');
        });

        DB::statement(
            "CREATE UNIQUE INDEX waste_evaluation_requests_active_recipient_unique ON waste_evaluation_requests (waste_id, recipient_organization_id) WHERE status IN ('PENDING', 'FORWARDED')"
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('waste_evaluation_requests');
    }
};
