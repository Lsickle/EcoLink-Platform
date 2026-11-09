<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 012 (FR-014, research R2): el tipo de flujo se fija al enviar la
 * solicitud y decide quién programa. NULL en Borrador.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('waste_service_requests', function (Blueprint $table) {
            $table->string('flow_type', 20)->nullable();
            $table->index(['flow_type', 'service_status_id']);
        });

        DB::statement(
            'ALTER TABLE waste_service_requests ADD CONSTRAINT waste_service_requests_flow_type_check '
            ."CHECK (flow_type IS NULL OR flow_type IN ('DIRECT', 'CHAIN', 'DELEGATED'))"
        );
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE waste_service_requests DROP CONSTRAINT IF EXISTS waste_service_requests_flow_type_check');

        Schema::table('waste_service_requests', function (Blueprint $table) {
            $table->dropIndex(['flow_type', 'service_status_id']);
            $table->dropColumn('flow_type');
        });
    }
};
