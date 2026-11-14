<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 015 (data-model §1, research R1 y R4, T003): recepción de un punto de
 * descargue del recorrido, una por parada UNLOAD. Vale para gestores que operan
 * en EcoLink (`PLATFORM`) y de referencia (`EXTERNAL`); el modo se fija al
 * abrirla y no cambia.
 *
 * Estados: OPEN -> DECLARED -> (WEIGHED, solo PLATFORM) -> CLOSED.
 * `tenant_organization_id` = transportador (organización del recorrido); la
 * receptora entra por `receiving_organization_id` y la UR de su planta.
 *
 * Gap de esquema declarado (research R1): no está en `esquema-bd`; se refleja
 * al cerrar la spec (T039).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('unload_receptions', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique()->default(DB::raw('gen_random_uuid()'));
            $table->foreignId('tenant_organization_id')->constrained('organizations')->restrictOnDelete();
            $table->foreignId('transport_route_id')->constrained('transport_routes')->restrictOnDelete();
            $table->foreignId('transport_route_stop_id')->unique()->constrained('transport_route_stops')->restrictOnDelete();
            $table->foreignId('unload_request_id')->constrained('unload_requests')->restrictOnDelete();
            $table->foreignId('receiving_branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('receiving_organization_id')->constrained('organizations')->restrictOnDelete();
            $table->string('mode', 10);
            $table->string('status', 20);
            $table->foreignId('declared_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('declared_at')->nullable();
            $table->foreignId('weighed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('weighed_at')->nullable();
            $table->timestampTz('closed_at')->nullable();
            $table->boolean('requires_conciliation')->default(false);
            $table->foreignId('manifest_unload_id')->nullable()->unique()->constrained('manifest_unloads')->restrictOnDelete();
            $table->text('observations')->nullable();
            $table->integer('version')->default(1);
            $table->timestampsTz();

            $table->index(['receiving_organization_id', 'status']);
            $table->index('unload_request_id');
            $table->index('transport_route_id');
        });

        DB::statement("ALTER TABLE unload_receptions ADD CONSTRAINT unload_receptions_mode_check CHECK (mode IN ('PLATFORM','EXTERNAL'))");
        DB::statement("ALTER TABLE unload_receptions ADD CONSTRAINT unload_receptions_status_check CHECK (status IN ('OPEN','DECLARED','WEIGHED','CLOSED'))");
        DB::statement("ALTER TABLE unload_receptions ADD CONSTRAINT unload_receptions_weighed_platform_check CHECK (status <> 'WEIGHED' OR mode = 'PLATFORM')");
        DB::statement("ALTER TABLE unload_receptions ADD CONSTRAINT unload_receptions_manifest_platform_check CHECK (manifest_unload_id IS NULL OR mode = 'PLATFORM')");
    }

    public function down(): void
    {
        Schema::dropIfExists('unload_receptions');
    }
};
