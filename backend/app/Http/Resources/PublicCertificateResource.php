<?php

namespace App\Http\Resources;

use App\Models\Certificate;
use App\Models\CertificateItem;
use App\Services\PdfDocumentRenderer;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Spec 021 (T036; contracts §9; FR-024): lo único que muestra la página
 * pública de verificación. Objeto plano (sin `data`). Solo número, estado,
 * fechas, razón social del generador y del gestor y, por residuo, nombre,
 * cantidad y fechas de tratamiento: sin NIT, direcciones, contactos, sede,
 * solicitud, firmante ni uuid.
 *
 * Se arma con {@see self::fromVerification()} (el estado y el enlace los
 * calcula `CertificateVerificationService`).
 *
 * @mixin Certificate
 */
class PublicCertificateResource extends JsonResource
{
    public static $wrap = null;

    private string $status = 'VALID';

    private ?string $replacedByUrl = null;

    /**
     * @param  array{certificate: Certificate, status: string, replaced_by_url: ?string}  $verification
     */
    public static function fromVerification(array $verification): self
    {
        $resource = new self($verification['certificate']);
        $resource->status = $verification['status'];
        $resource->replacedByUrl = $verification['replaced_by_url'];

        return $resource;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var Certificate $certificate */
        $certificate = $this->resource;

        return [
            'certificate_code' => $certificate->certificate_code,
            'status' => $this->status,
            'issued_at' => $certificate->issued_at?->toIso8601ZuluString(),
            // Spec 029 (Clarification 10): dd/mm/aaaa hh:mm en hora de Bogotá; sin vencimiento (FR-009).
            'issued_at_label' => $certificate->issued_at === null ? null : PdfDocumentRenderer::local($certificate->issued_at),
            'generator_name' => $certificate->generatorOrganization?->legal_name,
            'gestor_name' => $certificate->gestorOrganization?->legal_name,
            'items' => $certificate->items->map(fn (CertificateItem $item) => [
                'waste_name' => $item->waste?->name,
                'quantity_kg' => bcadd((string) $item->quantity_kg, '0', 3),
                'treated_from' => $item->treated_from?->toDateString(),
                'treated_until' => $item->treated_until?->toDateString(),
            ])->values()->all(),
            'replaced_by_url' => $this->replacedByUrl,
        ];
    }
}
