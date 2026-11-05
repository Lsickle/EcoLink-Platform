<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Spec 004 (declarar un residuo a partir de un preaprobado), research D1 /
// data-model.md: origen preaprobado del residuo del Generador.
//
// - `preapproved_source_approval_id`: evaluación técnica del preaprobado
//   elegido. De ella salen el preaprobado (`->waste`) y el tratamiento de sede
//   (`->branch_treatment_id`). `nullOnDelete`: si la evaluación de origen
//   desaparece, el residuo se queda sin origen, no se borra (FR-014).
// - `preapproved_source_mode`: `TEMPLATE` (tarjeta "Residuo Preaprobado",
//   clasificación fija, FR-008) o `SUGGESTION` (sugerencia pasiva,
//   clasificación editable, FR-017b). Invariante de aplicación: ambas
//   columnas NULL o ambas con valor.
//
// GAP de `esquema-bd` (Principio I): estas columnas NO están en el DDL
// canónico; quedan declaradas en research.md D1 y deben llevarse al skill del
// repo de documentación.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wastes', function (Blueprint $table) {
            $table->foreignId('preapproved_source_approval_id')
                ->nullable()
                ->after('preapproved_by_organization_id')
                ->index()
                ->constrained('waste_treatment_approvals')
                ->nullOnDelete();
            $table->string('preapproved_source_mode', 20)
                ->nullable()
                ->after('preapproved_source_approval_id');
        });
    }

    public function down(): void
    {
        Schema::table('wastes', function (Blueprint $table) {
            $table->dropConstrainedForeignId('preapproved_source_approval_id');
            $table->dropColumn('preapproved_source_mode');
        });
    }
};
