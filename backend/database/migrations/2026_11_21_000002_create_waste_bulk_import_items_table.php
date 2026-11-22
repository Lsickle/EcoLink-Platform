<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 018 (data-model, research R1, FR-006, T002): resultado de cada fila
 * válida de una carga masiva de Residuos. Se escribe en la misma transacción
 * que el residuo; el UNIQUE (carga, row_index) impide registrar una fila dos
 * veces al reanudar (R1).
 *
 * `waste_name`, `waste_code`, `branch_name` y `waste_danger_name` son copias
 * para mostrar el resultado aunque el residuo cambie después. Longitudes según
 * la base real (2026-11-21): `wastes.name` 255 y `wastes.code` 50 (aquí 100,
 * como fija data-model; holgura sin truncar). `waste_id` es SET NULL: un
 * residuo borrado no rompe el historial.
 *
 * Gap de esquema declarado (research R9): se refleja en `esquema-bd` en T024.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('waste_bulk_import_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('waste_bulk_import_id')->constrained('waste_bulk_imports')->cascadeOnDelete();
            $table->integer('row_index');
            $table->integer('excel_row');
            $table->string('outcome', 20);
            $table->foreignId('waste_id')->nullable()->constrained('wastes')->nullOnDelete();
            $table->string('waste_name', 255)->nullable();
            $table->string('waste_code', 100)->nullable();
            $table->string('branch_name', 255)->nullable();
            $table->string('waste_danger_name', 255)->nullable();
            $table->string('error_message', 500)->nullable();
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['waste_bulk_import_id', 'row_index'], 'waste_bulk_import_items_import_row_unique');
        });

        DB::statement("ALTER TABLE waste_bulk_import_items ADD CONSTRAINT waste_bulk_import_items_outcome_check CHECK (outcome IN ('CREATED','ERROR'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('waste_bulk_import_items');
    }
};
