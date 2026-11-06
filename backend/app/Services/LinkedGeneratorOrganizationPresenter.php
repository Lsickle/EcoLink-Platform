<?php

namespace App\Services;

use App\Models\Organization;

/**
 * Subconjunto acotado de un Generador para un Subgestor/Gestor con relación
 * ACTIVA hacia él (`User::hasActiveGeneratorRelationshipWith()`): solo VER,
 * y solo lo necesario para identificarlo y contactarlo. Nunca facturación,
 * nivel de riesgo, contrato ni observaciones internas.
 *
 * Extraído de `OrganizationController::show()` (antes
 * `transformLinkedGeneratorOrganization()`) para que
 * `UserManagementController::show()` aplique el MISMO recorte a la
 * organización del usuario consultado (hallazgo A1, especialista-seguridad,
 * revisión de la spec 007).
 */
class LinkedGeneratorOrganizationPresenter
{
    /**
     * Carga sus propias relaciones (no reutiliza el eager-load del camino de
     * platform staff, que trae `createdBy` y conteos que aquí sobran).
     *
     * @return array{id: int, legal_name: string, trade_name: ?string, tax_id: ?string, tax_id_type: ?string, email: ?string, phone: ?string, website: ?string, status: mixed, type: list<string>, primary_branch: ?array{municipality: mixed, department: mixed}}
     */
    public function present(Organization $organization): array
    {
        $organization->loadMissing([
            'status',
            'businessRoles' => fn ($query) => $query->wherePivot('is_active', true),
            'primaryBranch.municipality',
            'primaryBranch.department',
        ]);

        return [
            'id' => $organization->id,
            'legal_name' => $organization->legal_name,
            'trade_name' => $organization->trade_name,
            'tax_id' => $organization->tax_id,
            'tax_id_type' => $organization->tax_id_type,
            'email' => $organization->email,
            'phone' => $organization->phone,
            'website' => $organization->website,
            'status' => $organization->status,
            'type' => $organization->businessRoles->pluck('name')->values()->all(),
            'primary_branch' => $organization->primaryBranch
                ? [
                    'municipality' => $organization->primaryBranch->municipality,
                    'department' => $organization->primaryBranch->department,
                ]
                : null,
        ];
    }
}
