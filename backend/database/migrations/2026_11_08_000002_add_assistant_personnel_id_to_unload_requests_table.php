<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Spec 009 (decisión 13 del usuario, 2026-11-07, FR-014a): auxiliar opcional
// en la solicitud de descargue. Mismo patrón exacto que
// `transport_schedules.assistant_personnel_id` (2026_09_30_000001): FK a
// `transport_personnel`, NULL y ON DELETE RESTRICT.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('unload_requests', function (Blueprint $table) {
            $table->foreignId('assistant_personnel_id')
                ->nullable()
                ->after('transport_personnel_id')
                ->constrained('transport_personnel')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('unload_requests', function (Blueprint $table) {
            $table->dropConstrainedForeignId('assistant_personnel_id');
        });
    }
};
