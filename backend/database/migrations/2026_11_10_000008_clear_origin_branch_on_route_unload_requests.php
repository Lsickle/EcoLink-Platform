<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Spec 012 (D9, revisión de seguridad 2026-11-09, segunda pasada, MEDIO 1):
 * la cabecera de una UR de recorrido nunca lleva `origin_branch_id` (cada
 * línea lleva la suya). Las UR creadas antes de la corrección del ALTO 1 la
 * tenían llena con la sede del primer Generador; de ahí salía su razón social
 * para los demás Generadores de la UR.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('UPDATE unload_requests SET origin_branch_id = NULL WHERE transport_route_id IS NOT NULL');
    }

    public function down(): void
    {
        // Limpieza de datos: no se revierte.
    }
};
