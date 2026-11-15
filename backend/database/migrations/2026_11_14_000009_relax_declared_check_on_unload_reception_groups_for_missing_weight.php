<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Revisión de código spec 015 (hallazgo 3, contracts §1 "declare"): con
 * residuos sin peso en el grupo (`missing_weight_count` > 0) lo cargado es
 * solo lo que tiene peso, así que se puede declarar más; el tope sigue para
 * el grupo completo. El remanente nunca es negativo:
 * `remaining_kg = GREATEST(cargado - declarado, 0)`.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE unload_reception_groups DROP CONSTRAINT unload_reception_groups_declared_check');
        DB::statement('ALTER TABLE unload_reception_groups ADD CONSTRAINT unload_reception_groups_declared_check CHECK (declared_unload_kg IS NULL OR (declared_unload_kg >= 0 AND (declared_unload_kg <= loaded_weight_kg OR missing_weight_count > 0)))');
        DB::statement('ALTER TABLE unload_reception_groups DROP CONSTRAINT unload_reception_groups_remaining_check');
        DB::statement('ALTER TABLE unload_reception_groups ADD CONSTRAINT unload_reception_groups_remaining_check CHECK (declared_unload_kg IS NULL OR remaining_kg = GREATEST(loaded_weight_kg - declared_unload_kg, 0))');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE unload_reception_groups DROP CONSTRAINT unload_reception_groups_declared_check');
        DB::statement('ALTER TABLE unload_reception_groups ADD CONSTRAINT unload_reception_groups_declared_check CHECK (declared_unload_kg IS NULL OR (declared_unload_kg >= 0 AND declared_unload_kg <= loaded_weight_kg))');
        DB::statement('ALTER TABLE unload_reception_groups DROP CONSTRAINT unload_reception_groups_remaining_check');
        DB::statement('ALTER TABLE unload_reception_groups ADD CONSTRAINT unload_reception_groups_remaining_check CHECK (declared_unload_kg IS NULL OR remaining_kg = loaded_weight_kg - declared_unload_kg)');
    }
};
