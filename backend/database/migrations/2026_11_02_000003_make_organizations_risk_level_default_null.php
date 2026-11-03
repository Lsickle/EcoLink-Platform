<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Nivel de riesgo de la organización OPCIONAL (decisión del usuario,
// 2026-11-02): no tiene ninguna regla de negocio asociada todavía (no aparece
// en RN-001..190 ni en los CU de Organizaciones), así que una organización
// creada fuera del formulario (seeders, carga masiva) no debe recibir un
// valor que nadie eligió. El DEFAULT pasa de 'BAJO' a NULL.
//
// Solo cambia el DEFAULT: las filas existentes conservan su valor (incluidas
// las 'BAJO' en mayúscula, que el frontend normaliza al mostrarlas).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organizations', function (Blueprint $table) {
            $table->string('risk_level', 20)->nullable()->default(null)->change();
        });
    }

    public function down(): void
    {
        Schema::table('organizations', function (Blueprint $table) {
            $table->string('risk_level', 20)->nullable()->default('BAJO')->change();
        });
    }
};
