<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Sucursal principal (decisión del usuario, 2026-11-02 -- regla NUEVA, no
// existía en la spec ni en esquema-bd): la "Ciudad Principal" del listado de
// organizaciones dejaba de ser un cálculo implícito (la sede activa de menor
// id) para salir de una sede marcada explícitamente.
//
// Reglas (aplicadas en `BranchPrimaryService`, no expresables como
// constraint salvo la unicidad):
// - Toda organización con sedes activas tiene EXACTAMENTE una principal.
// - Una sede inactiva nunca es principal.
// - La unicidad SÍ la garantiza la base de datos: índice único PARCIAL de
//   Postgres sobre `organization_id`, solo para filas principales no
//   eliminadas (mismo patrón que `organizations_single_platform_tenant`).
//
// Backfill: la sede activa más antigua de cada organización queda como
// principal -- confirmado por el usuario, para que la Ciudad Principal no
// cambie para nadie el día del cambio.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('branches', function (Blueprint $table) {
            $table->boolean('is_primary')->default(false)->after('is_active');
        });

        DB::statement(
            'CREATE UNIQUE INDEX branches_single_primary_per_organization '.
            'ON branches (organization_id) '.
            'WHERE is_primary = true AND deleted_at IS NULL'
        );

        DB::statement(
            'UPDATE branches SET is_primary = true WHERE id IN ('.
            'SELECT MIN(id) FROM branches '.
            'WHERE is_active = true AND deleted_at IS NULL '.
            'GROUP BY organization_id)'
        );
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS branches_single_primary_per_organization');

        Schema::table('branches', function (Blueprint $table) {
            $table->dropColumn('is_primary');
        });
    }
};
