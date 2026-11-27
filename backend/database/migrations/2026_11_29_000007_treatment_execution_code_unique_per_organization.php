<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 025 (/code-review, hallazgo 1): el consecutivo `TRT-{año}-{000001}` es
 * por organización gestora (`DocumentSequence`), así que el código es único
 * por organización, no global (como `manifest_loads` y `conciliations`).
 * Rollback: vuelve al UNIQUE global (falla si dos gestores repiten código).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('waste_treatment_executions', function (Blueprint $table) {
            $table->dropUnique('waste_treatment_executions_code_unique');
            $table->unique(['organization_id', 'code'], 'waste_treatment_executions_organization_code_unique');
        });
    }

    public function down(): void
    {
        Schema::table('waste_treatment_executions', function (Blueprint $table) {
            $table->dropUnique('waste_treatment_executions_organization_code_unique');
            $table->unique('code');
        });
    }
};
