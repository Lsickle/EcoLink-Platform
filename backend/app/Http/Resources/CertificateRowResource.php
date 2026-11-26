<?php

namespace App\Http\Resources;

use App\Models\Certificate;
use App\Policies\CertificatePolicy;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Spec 021 (T027; contracts §1): fila de la bandeja de certificados. Espera
 * `waste_count` y `total_kg` de `CertificateInboxQuery::withRowColumns()` y
 * las relaciones de {@see self::RELATIONS} (sin N+1). `perspective` es la
 * del actor sobre ESTE certificado (`CertificatePolicy::perspectiveOf`).
 *
 * @mixin Certificate
 */
class CertificateRowResource extends JsonResource
{
    /** @var list<string> */
    public const RELATIONS = [
        'status:id,code,name',
        'serviceRequest:id,uuid,request_code',
        'generatorOrganization:id,legal_name,parent_organization_id',
        'generatorBranch:id,name',
        'gestorOrganization:id,legal_name',
        'subgestorOrganization:id,legal_name',
    ];

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var Certificate $certificate */
        $certificate = $this->resource;
        $actor = $request->user();
        $organization = fn ($organization) => $organization === null ? null : ['id' => $organization->id, 'name' => $organization->legal_name];

        return [
            'uuid' => $certificate->uuid,
            'certificate_code' => $certificate->certificate_code,
            'status' => $certificate->status === null ? null : ['code' => $certificate->status->code, 'name' => $certificate->status->name],
            'delivery_status' => $certificate->delivery_status,
            'is_expired' => $certificate->isExpired(),
            'version_number' => $certificate->version_number,
            'service_request' => [
                'id' => $certificate->service_request_id,
                'uuid' => $certificate->serviceRequest?->uuid,
                'code' => $certificate->serviceRequest?->request_code,
            ],
            'generator' => $organization($certificate->generatorOrganization),
            'branch' => $certificate->generatorBranch === null ? null : ['id' => $certificate->generatorBranch->id, 'name' => $certificate->generatorBranch->name],
            'gestor' => $organization($certificate->gestorOrganization),
            'subgestor' => $organization($certificate->subgestorOrganization),
            'waste_count' => (int) ($certificate->waste_count ?? 0),
            'total_kg' => bcadd((string) ($certificate->total_kg ?? '0'), '0', 3),
            'issued_at' => $certificate->issued_at?->toIso8601ZuluString(),
            'expires_at' => $certificate->expires_at?->toIso8601ZuluString(),
            'perspective' => $actor === null ? null : CertificatePolicy::perspectiveOf($actor, $certificate),
        ];
    }
}
