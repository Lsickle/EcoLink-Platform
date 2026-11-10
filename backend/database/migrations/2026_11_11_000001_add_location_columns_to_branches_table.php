<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 012b (FR-001 a FR-006, research R6.1, data-model.md): ubicación de la
 * sede. `latitude`/`longitude decimal(10,7)` toman el nombre y el tipo de
 * `esquema-bd` (RN-BRA-022), que nunca llegaron a las migraciones reales.
 *
 *   - solo cuenta un punto con `location_status = CONFIRMED` (FR-003); con
 *     `PENDING` es la "ubicación anterior, no vigente" (P1);
 *   - `suggested_*` es la última sugerencia del buscador (nunca confirma,
 *     SC-006);
 *   - `location_version` es la concurrencia propia de la ubicación (409).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('branches', function (Blueprint $table) {
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->string('location_status', 20)->default('NONE');
            $table->string('location_source', 20)->nullable();
            $table->foreignId('location_confirmed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('location_confirmed_by_organization_id')->nullable()->constrained('organizations')->nullOnDelete();
            $table->timestampTz('location_confirmed_at')->nullable();
            $table->decimal('suggested_latitude', 10, 7)->nullable();
            $table->decimal('suggested_longitude', 10, 7)->nullable();
            $table->timestampTz('location_suggested_at')->nullable();
            $table->string('location_suggestion_status', 20)->nullable();
            $table->string('location_suggestion_provider', 30)->nullable();
            $table->integer('location_version')->default(0);

            $table->index(['organization_id', 'location_status']);
        });

        DB::statement("ALTER TABLE branches ADD CONSTRAINT branches_location_status_check CHECK (location_status IN ('NONE', 'PENDING', 'CONFIRMED'))");
        DB::statement("ALTER TABLE branches ADD CONSTRAINT branches_location_source_check CHECK (location_source IS NULL OR location_source IN ('SUGGESTED', 'MANUAL'))");
        DB::statement("ALTER TABLE branches ADD CONSTRAINT branches_location_suggestion_status_check CHECK (location_suggestion_status IS NULL OR location_suggestion_status IN ('FOUND', 'NOT_FOUND', 'FAILED'))");
        DB::statement(
            'ALTER TABLE branches ADD CONSTRAINT branches_location_confirmed_check CHECK ('
            ."location_status <> 'CONFIRMED' OR (latitude IS NOT NULL AND longitude IS NOT NULL AND location_confirmed_at IS NOT NULL))"
        );
        DB::statement(
            'ALTER TABLE branches ADD CONSTRAINT branches_location_range_check CHECK ('
            .'(latitude IS NULL OR latitude BETWEEN -90 AND 90) AND (longitude IS NULL OR longitude BETWEEN -180 AND 180) '
            .'AND (suggested_latitude IS NULL OR suggested_latitude BETWEEN -90 AND 90) '
            .'AND (suggested_longitude IS NULL OR suggested_longitude BETWEEN -180 AND 180))'
        );
    }

    public function down(): void
    {
        foreach (['branches_location_range_check', 'branches_location_confirmed_check', 'branches_location_suggestion_status_check', 'branches_location_source_check', 'branches_location_status_check'] as $constraint) {
            DB::statement("ALTER TABLE branches DROP CONSTRAINT IF EXISTS {$constraint}");
        }

        Schema::table('branches', function (Blueprint $table) {
            $table->dropIndex(['organization_id', 'location_status']);
            $table->dropConstrainedForeignId('location_confirmed_by');
            $table->dropConstrainedForeignId('location_confirmed_by_organization_id');
            $table->dropColumn([
                'latitude', 'longitude', 'location_status', 'location_source', 'location_confirmed_at',
                'suggested_latitude', 'suggested_longitude', 'location_suggested_at', 'location_suggestion_status',
                'location_suggestion_provider', 'location_version',
            ]);
        });
    }
};
