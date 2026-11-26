<?php

namespace App\Http\Resources;

use App\Models\ThirdPartyCertificate;
use App\Policies\ThirdPartyCertificatePolicy;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Gate;

/**
 * Spec 021 (T039; contracts §8; FR-026, FR-027): un certificado del tercero
 * (una versión). Cargar con {@see self::RELATIONS}. `permissions.replace`
 * solo en el vigente y para quien puede subir; `download` = la policy;
 * `replacement_reason` solo para quien lo subió, el Subgestor y el staff
 * (T042 H10; null para el generador y la matriz).
 *
 * @mixin ThirdPartyCertificate
 */
class ThirdPartyCertificateResource extends JsonResource
{
    /** @var list<string> */
    public const RELATIONS = [
        'externalGestorOrganization:id,legal_name',
        'uploadedBy:id,username,person_id',
        'uploadedBy.person:id,full_name',
        'serviceRequest',
    ];

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var ThirdPartyCertificate $certificate */
        $certificate = $this->resource;
        $actor = $request->user();
        $gestor = $certificate->externalGestorOrganization;
        $uploader = $certificate->uploadedBy;

        return [
            'uuid' => $certificate->uuid,
            'external_gestor' => $gestor === null ? null : ['id' => $gestor->id, 'name' => $gestor->legal_name],
            'external_certificate_number' => $certificate->external_certificate_number,
            'external_issued_on' => $certificate->external_issued_on?->toDateString(),
            'external_gestor_name' => $certificate->external_gestor_name,
            'is_current' => $certificate->is_current,
            // T042 H10: solo para la transportadora que lo subió, el Subgestor y el staff.
            'replacement_reason' => $actor !== null && ThirdPartyCertificatePolicy::seesReplacementReason($actor, $certificate) ? $certificate->replacement_reason : null,
            'uploaded_by' => $uploader === null ? null : ['name' => $uploader->person?->full_name ?? $uploader->username],
            'created_at' => $certificate->created_at?->toIso8601ZuluString(),
            'permissions' => [
                'replace' => $actor !== null && Gate::forUser($actor)->allows('replace', $certificate),
                'download' => $actor !== null && Gate::forUser($actor)->allows('view', $certificate),
            ],
        ];
    }
}
