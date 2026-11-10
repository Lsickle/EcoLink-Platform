<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 012b, M3 (revisión de seguridad 2026-11-10): cuándo cambió por última
 * vez la ubicación de una sede del recorrido por obra de OTRA organización
 * (la dueña, otra programadora o el staff), lo que recalculó sus km sin subir
 * su versión. El detalle lo muestra como aviso `BRANCH_LOCATION_CHANGED`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transport_routes', function (Blueprint $table) {
            $table->timestampTz('branch_location_changed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('transport_routes', function (Blueprint $table) {
            $table->dropColumn('branch_location_changed_at');
        });
    }
};
