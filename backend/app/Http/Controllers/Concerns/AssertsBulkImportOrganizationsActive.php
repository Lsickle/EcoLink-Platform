<?php

namespace App\Http\Controllers\Concerns;

use App\Models\Organization;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * Aclaración 2 de la spec 018 (FR-001, FR-009) y aclaración 9 de la spec 001
 * (FR-027), decisión del usuario, 2026-11-21: al subir una carga masiva
 * (Residuos o Generadores) se rechaza con 422 lo que el job rechazaría antes
 * del primer bloque por organizaciones inactivas.
 *
 * Para un actor no staff, primero su propia organización (en autoservicio es
 * la misma que la destino, así que no se comprueba dos veces); después, la
 * organización a nombre de la cual se carga.
 */
trait AssertsBulkImportOrganizationsActive
{
    /**
     * @throws ValidationException
     */
    protected function assertBulkImportOrganizationsActive(User $actor, Organization $actingOrganization): void
    {
        $isStaff = $actor->isPlatformStaff();

        if (! $isStaff && $actor->tenantOrganization?->is_active !== true) {
            throw ValidationException::withMessages(['organization' => ['Tu organización está inactiva.']]);
        }

        if (! $actingOrganization->is_active) {
            throw ValidationException::withMessages($isStaff
                ? ['on_behalf_of_organization_id' => ['La organización seleccionada está inactiva.']]
                : ['organization' => ['La organización seleccionada está inactiva.']]);
        }
    }
}
