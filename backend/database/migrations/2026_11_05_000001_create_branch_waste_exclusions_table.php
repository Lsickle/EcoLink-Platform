<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Spec 005 -- Residuos por sede mediante exclusiones (data-model.md, research
// R1). Un residuo aplica en TODAS las sedes de su organización salvo donde
// exista una fila aquí (FR-001). Una sede nueva no tiene filas, así que
// recibe todos los residuos sin código adicional (FR-003).
//
// Sin estados ni soft delete: volver a incluir borra la fila; el historial
// queda en `security_logs` (BRANCH_WASTE_EXCLUDED/INCLUDED, research R3).
// Que sede y residuo sean de la misma organización (FR-004) lo valida la
// aplicación: no se puede expresar con FKs simples.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('branch_waste_exclusions', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique()->default(DB::raw('gen_random_uuid()'));
            $table->foreignId('tenant_organization_id')->nullable()->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->foreignId('waste_id')->constrained('wastes')->cascadeOnDelete();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
            // FR-002: quién excluyó.
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();

            $table->unique(['branch_id', 'waste_id']);
            $table->index('waste_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('branch_waste_exclusions');
    }
};
