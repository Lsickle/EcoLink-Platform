<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 014 (data-model §2, research R6, T006; FR-022a): cuenta del rol
 * Conductor/Auxiliar ligada a la ficha de personal, 1 a 1. Gap de esquema
 * declarado (no está en `esquema-bd`). Las validaciones de ligado (misma
 * organización, rol `CONDUCTOR_AUXILIAR`, ficha activa) son del servicio.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transport_personnel', function (Blueprint $table) {
            $table->foreignId('user_id')->nullable()->unique()->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('transport_personnel', function (Blueprint $table) {
            $table->dropConstrainedForeignId('user_id');
        });
    }
};
