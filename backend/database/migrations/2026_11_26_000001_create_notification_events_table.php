<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 022 (data-model §1, research R1): catálogo de TIPOS de aviso con la
 * forma canónica de `notification_events` (esquema-bd, módulo
 * Notificaciones), más `default_title`/`default_body` con variables `{…}`,
 * el permiso sugerido y el tipo de elemento. La spec 023 le cuelga las
 * plantillas; aquí solo lo escribe `NotificationEventSeeder`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notification_events', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique()->default(DB::raw('gen_random_uuid()'));
            $table->string('code', 80)->unique();
            $table->string('name', 150);
            $table->string('category', 40);
            $table->string('criticality', 10)->default('NORMAL');
            $table->string('permission_code', 100)->nullable();
            $table->string('entity_type', 60);
            $table->string('default_title', 160);
            $table->string('default_body', 400);
            $table->boolean('is_active')->default(true);
            $table->timestampsTz();
        });

        DB::statement("ALTER TABLE notification_events ADD CONSTRAINT notification_events_criticality_check CHECK (criticality IN ('LOW','NORMAL','HIGH','CRITICAL'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('notification_events');
    }
};
