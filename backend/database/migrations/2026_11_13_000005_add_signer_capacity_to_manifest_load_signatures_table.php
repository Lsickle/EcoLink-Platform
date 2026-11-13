<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Spec 014 (US6, T067 y T068, aclaraciones 31 y 32; data-model §7):
 *
 *   - `signer_capacity` (CONDUCTOR | AUXILIAR | NULL): en qué calidad firmó
 *     el transportador en sitio. Solo la llevan las firmas `DRIVER` con
 *     `capture_mode = ON_SITE`; el encargado y la firma remota del
 *     transportador (Logística, a su nombre) van con NULL.
 *   - La firma remota deja de ser exclusiva del encargado: también la del
 *     transportador en un manifiesto de reemplazo (la regla "solo en un
 *     reemplazo" la aplica el servicio, no la base).
 *
 * `ADD COLUMN` y los CHECK no disparan el trigger de solo inserción
 * (`manifest_load_signatures_append_only` es `BEFORE UPDATE OR DELETE` por
 * fila): las firmas existentes no se reescriben. El CHECK que exige la calidad
 * en las firmas nuevas del transportador en sitio va `NOT VALID`: las firmas
 * anteriores a esta spec quedan sin calidad (no se infiere) y el PDF las sigue
 * rotulando "Conductor", como en la 013.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE manifest_load_signatures ADD COLUMN signer_capacity varchar(20) NULL');

        DB::statement("ALTER TABLE manifest_load_signatures ADD CONSTRAINT manifest_load_signatures_capacity_check CHECK (signer_capacity IS NULL OR (signer_capacity IN ('CONDUCTOR','AUXILIAR') AND signer_role = 'DRIVER' AND capture_mode = 'ON_SITE'))");
        DB::statement("ALTER TABLE manifest_load_signatures ADD CONSTRAINT manifest_load_signatures_on_site_capacity_check CHECK (signer_role <> 'DRIVER' OR capture_mode <> 'ON_SITE' OR signer_capacity IS NOT NULL) NOT VALID");

        DB::statement('ALTER TABLE manifest_load_signatures DROP CONSTRAINT manifest_load_signatures_remote_role_check');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE manifest_load_signatures DROP CONSTRAINT IF EXISTS manifest_load_signatures_on_site_capacity_check');
        DB::statement('ALTER TABLE manifest_load_signatures DROP CONSTRAINT IF EXISTS manifest_load_signatures_capacity_check');
        DB::statement("ALTER TABLE manifest_load_signatures ADD CONSTRAINT manifest_load_signatures_remote_role_check CHECK (capture_mode <> 'REMOTE' OR signer_role = 'GENERATOR_REPRESENTATIVE') NOT VALID");
        DB::statement('ALTER TABLE manifest_load_signatures DROP COLUMN signer_capacity');
    }
};
