<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 001 (data-model, research R1, R4, T003): resultado de cada grupo
 * (Generador) de una carga masiva. Se escribe en la misma transacción que el
 * grupo; el UNIQUE (carga, group_index) impide registrar un grupo dos veces
 * al reanudar (R10.6). Sin columna de contraseña (FR-012, SC-003).
 *
 * Gap de esquema declarado (research R9): se refleja en `esquema-bd` en T039.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('generator_bulk_import_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('generator_bulk_import_id')->constrained('generator_bulk_imports')->cascadeOnDelete();
            $table->integer('group_index');
            $table->integer('first_row');
            $table->string('outcome', 20);
            $table->string('tax_id', 50);
            $table->string('legal_name', 255);
            $table->foreignId('organization_id')->nullable()->constrained('organizations')->restrictOnDelete();
            $table->integer('branches_created')->default(0);
            $table->foreignId('invited_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('invited_username', 100)->nullable();
            $table->string('invited_email', 255)->nullable();
            $table->string('error_message', 500)->nullable();
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['generator_bulk_import_id', 'group_index'], 'generator_bulk_import_items_import_group_unique');
        });

        DB::statement("ALTER TABLE generator_bulk_import_items ADD CONSTRAINT generator_bulk_import_items_outcome_check CHECK (outcome IN ('CREATED','LINKED_EXISTING','ERROR'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('generator_bulk_import_items');
    }
};
