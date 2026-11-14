<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 015 (data-model §4 y §6, research R5 y R6, T003):
 *
 *   - `organization_business_roles.unload_tolerance_percent`: tolerancia de
 *     peso del gestor (FR-009), en la fila del rol que trata residuos, junto a
 *     `operates_in_platform`. NULL se aplica como 0 % (lo resuelve el servicio).
 *   - `document_sequences` admite `MANIFEST_UNLOAD` (número
 *     `MDE-{año}-{000001}` por organización receptora).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organization_business_roles', function (Blueprint $table) {
            $table->decimal('unload_tolerance_percent', 5, 2)->nullable()->after('operates_in_platform');
        });

        DB::statement('ALTER TABLE organization_business_roles ADD CONSTRAINT organization_business_roles_unload_tolerance_check CHECK (unload_tolerance_percent IS NULL OR unload_tolerance_percent BETWEEN 0 AND 100)');

        DB::statement('ALTER TABLE document_sequences DROP CONSTRAINT document_sequences_code_check');
        DB::statement("ALTER TABLE document_sequences ADD CONSTRAINT document_sequences_code_check CHECK (sequence_code IN ('MANIFEST_LOAD','MANIFEST_UNLOAD'))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE document_sequences DROP CONSTRAINT document_sequences_code_check');
        DB::statement("ALTER TABLE document_sequences ADD CONSTRAINT document_sequences_code_check CHECK (sequence_code IN ('MANIFEST_LOAD')) NOT VALID");

        DB::statement('ALTER TABLE organization_business_roles DROP CONSTRAINT IF EXISTS organization_business_roles_unload_tolerance_check');

        Schema::table('organization_business_roles', function (Blueprint $table) {
            $table->dropColumn('unload_tolerance_percent');
        });
    }
};
