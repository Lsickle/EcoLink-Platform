<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\Organization;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Sucursal principal de una organización (`branches.is_primary`) -- regla
 * NUEVA, decisión del usuario 2026-11-02 (no existía en la spec):
 *
 * - Toda organización con sedes activas tiene EXACTAMENTE una principal; la
 *   primera sede activa que tenga la organización lo es automáticamente.
 * - La principal no se desmarca directamente: se marca otra.
 * - Una sede inactiva nunca es principal. Al inactivar la principal, pasa a
 *   la sede activa más antigua (menor id) que quede; si no queda ninguna, la
 *   organización se queda sin principal hasta que se reactive o cree una.
 *
 * Cada operación bloquea la fila de la ORGANIZACIÓN (`lockForUpdate`) para
 * serializar los cambios concurrentes sobre sus sedes; el índice único
 * parcial `branches_single_primary_per_organization` es la red de seguridad
 * final contra dos principales.
 *
 * Métodos ESTÁTICOS -- mismo criterio que el resto de `App\Services` sin
 * estado de instancia.
 */
class BranchPrimaryService
{
    public static function setPrimary(Branch $branch): void
    {
        DB::transaction(function () use ($branch) {
            self::lockOrganization($branch);
            $branch->refresh();

            if (! $branch->is_active) {
                throw ValidationException::withMessages([
                    'is_primary' => ['Una sucursal inactiva no puede ser la principal. Actívala primero.'],
                ]);
            }

            if ($branch->is_primary) {
                return;
            }

            // Desmarcar ANTES de marcar: el índice único parcial no admite
            // dos principales ni siquiera dentro de la transacción.
            Branch::query()
                ->where('organization_id', $branch->organization_id)
                ->where('is_primary', true)
                ->update(['is_primary' => false]);

            $branch->forceFill(['is_primary' => true])->save();
        });
    }

    /**
     * Para una sede recién creada o reactivada: la vuelve principal si su
     * organización no tiene ninguna.
     */
    public static function assignIfMissing(Branch $branch): void
    {
        DB::transaction(function () use ($branch) {
            self::lockOrganization($branch);
            $branch->refresh();

            $hasPrimary = Branch::query()
                ->where('organization_id', $branch->organization_id)
                ->where('is_primary', true)
                ->exists();

            if ($branch->is_active && ! $hasPrimary) {
                $branch->forceFill(['is_primary' => true])->save();
            }
        });
    }

    /**
     * Para una sede recién inactivada: si era la principal, el rol pasa a la
     * sede activa más antigua que quede.
     */
    public static function reassignAfterDeactivation(Branch $branch): void
    {
        DB::transaction(function () use ($branch) {
            self::lockOrganization($branch);
            $branch->refresh();

            if (! $branch->is_primary) {
                return;
            }

            $branch->forceFill(['is_primary' => false])->save();

            Branch::query()
                ->where('organization_id', $branch->organization_id)
                ->where('is_active', true)
                ->orderBy('id')
                ->first()
                ?->forceFill(['is_primary' => true])
                ->save();
        });
    }

    private static function lockOrganization(Branch $branch): void
    {
        Organization::query()->whereKey($branch->organization_id)->lockForUpdate()->first();
    }
}
