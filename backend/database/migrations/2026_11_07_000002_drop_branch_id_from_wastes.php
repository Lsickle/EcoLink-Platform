<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// ECO-416 (decisión del usuario 2026-11-06, opción 2): se elimina
// `wastes.branch_id` SIN conservar el valor viejo. Obsoleta desde la spec 005
// (FR-022, research R4): un residuo de Generador aplica en todas las sedes
// salvo exclusión en `branch_waste_exclusions`; ninguna pantalla ni regla la
// leía. `down()` la recrea nullable con su FK, sin datos.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wastes', function (Blueprint $table) {
            $table->dropConstrainedForeignId('branch_id');
        });
    }

    public function down(): void
    {
        Schema::table('wastes', function (Blueprint $table) {
            $table->foreignId('branch_id')->nullable()->after('organization_id')->constrained('branches')->nullOnDelete();
        });
    }
};
