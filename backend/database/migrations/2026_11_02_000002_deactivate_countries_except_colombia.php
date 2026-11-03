<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Decisión del usuario, 2026-11-02: el alcance actual de la aplicación es solo
// Colombia. Se CONSERVAN los 246 países (catálogo global, D-P01) pero solo
// Colombia queda activa, para que los selectores de país no ofrezcan una lista
// enorme. Las filas que ya referencian otro país (FK `country_id`,
// `country_code`) no se tocan: inactivar no rompe ninguna referencia. Mismo
// criterio aplicado en `CountrySeeder` para las bases que se siembren de cero.
return new class extends Migration
{
    public function up(): void
    {
        DB::table('countries')->where('iso_code', '<>', 'CO')->update(['is_active' => false]);
        DB::table('countries')->where('iso_code', 'CO')->update(['is_active' => true]);
    }

    public function down(): void
    {
        DB::table('countries')->update(['is_active' => true]);
    }
};
