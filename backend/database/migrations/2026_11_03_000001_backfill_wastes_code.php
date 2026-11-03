<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// RN-047 ("todo residuo deberá poseer un código interno único"): los
// residuos que nacieron sin código reciben el consecutivo RES-NNNN de su
// organización, en orden de creación (decisión del usuario, 2026-11-03). Los
// nuevos ya lo reciben al crearse (`Waste::booted()`).
//
// Misma regla que `Waste::nextCodeFor()`, repetida aquí a propósito: una
// migración no debe depender de código de la aplicación que puede cambiar.
// Solo datos: `down()` no deshace nada, no se puede distinguir un código
// asignado aquí de uno que el usuario aceptó después.
return new class extends Migration
{
    public function up(): void
    {
        $organizationIds = DB::table('wastes')
            ->whereNull('code')
            ->whereNull('deleted_at')
            ->distinct()
            ->pluck('organization_id');

        foreach ($organizationIds as $organizationId) {
            $highest = (int) DB::table('wastes')
                ->where('organization_id', $organizationId)
                ->whereRaw("code ~ '^RES-[0-9]+$'")
                ->max(DB::raw('CAST(SUBSTRING(code FROM 5) AS BIGINT)'));

            $wasteIds = DB::table('wastes')
                ->where('organization_id', $organizationId)
                ->whereNull('code')
                ->whereNull('deleted_at')
                ->orderBy('id')
                ->pluck('id');

            foreach ($wasteIds as $wasteId) {
                $highest++;
                DB::table('wastes')
                    ->where('id', $wasteId)
                    ->update(['code' => 'RES-'.str_pad((string) $highest, 4, '0', STR_PAD_LEFT)]);
            }
        }
    }

    public function down(): void
    {
        //
    }
};
