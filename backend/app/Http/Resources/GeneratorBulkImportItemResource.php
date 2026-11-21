<?php

namespace App\Http\Resources;

use App\Models\GeneratorBulkImportItem;
use App\Services\TransportPersonnelUserLink;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Spec 001 (contrato, `items` del recurso `GeneratorBulkImport`; FR-006,
 * FR-012, FR-023): el resultado de un Generador de la carga.
 *
 * - `legal_name` y `tax_id` vienen del archivo; para `LINKED_EXISTING`,
 *   `organization_id` es `null` (FR-006, hallazgo #1).
 * - `invited_email` va enmascarado (M2 de la spec 014).
 * - `invitation_status` y `can_correct_email` solo para `CREATED`.
 *   `can_correct_email` exige el administrador pendiente y
 *   `GeneratorBulkImportPolicy::correctInvitedEmail()` (FR-023).
 *
 * Espera `bulkImport` e `invitedUser.status` cargados.
 *
 * @mixin GeneratorBulkImportItem
 */
class GeneratorBulkImportItemResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $created = $this->outcome === GeneratorBulkImportItem::OUTCOME_CREATED;
        $statusCode = $created ? $this->invitedUser?->status?->code : null;
        $pending = $statusCode === 'PENDING_ACTIVATION';

        return [
            'row' => $this->first_row,
            'outcome' => $this->outcome,
            'legal_name' => $this->legal_name,
            'tax_id' => $this->tax_id,
            'organization_id' => $created ? $this->organization_id : null,
            'branches_created' => $this->branches_created,
            'invited_username' => $this->invited_username,
            'invited_email' => $this->invited_email === null ? null : TransportPersonnelUserLink::maskEmail($this->invited_email),
            // PENDING mientras no active; ACCEPTED si está activo; INACTIVE si
            // quedó desactivado, bloqueado o suspendido (con o sin aceptar).
            'invitation_status' => $this->when($created, fn () => match ($statusCode) {
                'PENDING_ACTIVATION' => 'PENDING',
                'ACTIVE' => 'ACCEPTED',
                default => 'INACTIVE',
            }),
            'can_correct_email' => $this->when($created, fn () => $pending
                && $this->invited_user_id !== null
                && $request->user()?->can('correctInvitedEmail', $this->bulkImport) === true),
        ];
    }
}
