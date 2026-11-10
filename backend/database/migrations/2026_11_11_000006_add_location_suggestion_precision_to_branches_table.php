<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 012b (hallazgo web 2026-11-10, data-model.md): hasta dónde llegó el
 * buscador en la última sugerencia. `MUNICIPALITY` = solo el centro del
 * municipio o de la ciudad: sugerencia aproximada que la UI pide mover. NULL
 * = sin sugerencia, sin resultado o anterior a esta columna. Aditiva: no
 * cambia la confirmación manual ni ningún dato existente.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('branches', function (Blueprint $table) {
            $table->string('location_suggestion_precision', 20)->nullable();
        });

        DB::statement("ALTER TABLE branches ADD CONSTRAINT branches_location_suggestion_precision_check CHECK (location_suggestion_precision IS NULL OR location_suggestion_precision IN ('ADDRESS', 'STREET', 'NEIGHBOURHOOD', 'MUNICIPALITY'))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE branches DROP CONSTRAINT IF EXISTS branches_location_suggestion_precision_check');

        Schema::table('branches', function (Blueprint $table) {
            $table->dropColumn('location_suggestion_precision');
        });
    }
};
