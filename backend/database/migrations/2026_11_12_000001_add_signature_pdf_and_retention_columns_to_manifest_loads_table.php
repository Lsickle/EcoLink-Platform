<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 013 (data-model "manifest_loads", T010). Aditiva:
 *   - instantánea y huellas del documento (research R1): `content_snapshot`,
 *     `content_hash` (lo que firma cada firmante) y `document_hash` (la
 *     huella impresa en el PDF);
 *   - `version` para la concurrencia de las firmas y el reenvío (409);
 *   - anulación y reemplazo (RN-195, P2): `voided_*`, `void_reason`,
 *     `replaced_by_manifest_load_id`;
 *   - conservación (FR-021, R6): `retention_until`;
 *   - `transport_route_stop_id`: la parada que lo generó (flujo con recorrido).
 *
 * `generator_signer_person_id` pasa a NULL-able (hallazgo 3 del plan): el
 * encargado se elige al firmar y puede no estar registrado (FR-006).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('manifest_loads', function (Blueprint $table) {
            $table->foreignId('transport_route_stop_id')->nullable()->constrained('transport_route_stops')->restrictOnDelete();
            $table->integer('version')->default(1);
            $table->jsonb('content_snapshot')->nullable();
            $table->char('content_hash', 64)->nullable();
            $table->char('document_hash', 64)->nullable();
            $table->string('template_version', 20)->nullable();
            $table->timestampTz('collected_at')->nullable();
            $table->timestampTz('signed_at')->nullable();
            $table->date('retention_until')->nullable();
            $table->timestampTz('voided_at')->nullable();
            $table->foreignId('voided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('void_reason')->nullable();
            $table->foreignId('replaced_by_manifest_load_id')->nullable()->constrained('manifest_loads')->restrictOnDelete();

            $table->index('transport_route_stop_id');
        });

        DB::statement('ALTER TABLE manifest_loads ALTER COLUMN generator_signer_person_id DROP NOT NULL');

        DB::statement('ALTER TABLE manifest_loads ADD CONSTRAINT manifest_loads_document_requires_pdf_check CHECK (document_hash IS NULL OR pdf_file_id IS NOT NULL)');
        DB::statement('ALTER TABLE manifest_loads ADD CONSTRAINT manifest_loads_void_check CHECK (voided_at IS NULL OR (void_reason IS NOT NULL AND is_active = false))');
        DB::statement('ALTER TABLE manifest_loads ADD CONSTRAINT manifest_loads_replaced_check CHECK (replaced_by_manifest_load_id IS NULL OR replaced_by_manifest_load_id <> id)');

        // FR-022: listado de vencidos del personal de EcoLink.
        DB::statement('CREATE INDEX manifest_loads_retention_until_index ON manifest_loads (retention_until) WHERE pdf_file_id IS NOT NULL OR voided_at IS NOT NULL');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS manifest_loads_retention_until_index');
        DB::statement('ALTER TABLE manifest_loads DROP CONSTRAINT IF EXISTS manifest_loads_document_requires_pdf_check');
        DB::statement('ALTER TABLE manifest_loads DROP CONSTRAINT IF EXISTS manifest_loads_void_check');
        DB::statement('ALTER TABLE manifest_loads DROP CONSTRAINT IF EXISTS manifest_loads_replaced_check');

        Schema::table('manifest_loads', function (Blueprint $table) {
            $table->dropConstrainedForeignId('transport_route_stop_id');
            $table->dropConstrainedForeignId('voided_by');
            $table->dropConstrainedForeignId('replaced_by_manifest_load_id');
            $table->dropColumn([
                'version', 'content_snapshot', 'content_hash', 'document_hash', 'template_version',
                'collected_at', 'signed_at', 'retention_until', 'voided_at', 'void_reason',
            ]);
        });
    }
};
