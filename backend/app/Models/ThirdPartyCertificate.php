<?php

namespace App\Models;

use App\Models\Concerns\HasUuid;
use Database\Factories\ThirdPartyCertificateFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Spec 021 (data-model §6, research R3, FR-026, FR-027, Clarification 4):
 * certificado de un gestor externo (recepción EXTERNAL, spec 015) que sube
 * la transportadora (`tenant_organization_id`), por solicitud y gestor
 * externo de referencia. Uno vigente por par (UNIQUE parcial); el reemplazo
 * conserva el anterior con `is_current = false`. Sin QR de EcoLink.
 * `is_current` queda fuera de $fillable: lo cambia el servicio.
 */
#[Fillable([
    'tenant_organization_id', 'service_request_id', 'external_gestor_organization_id', 'generator_organization_id',
    'generator_branch_id', 'file_id', 'external_certificate_number', 'external_issued_on', 'external_gestor_name',
    'replaces_id', 'replacement_reason', 'uploaded_by',
])]
class ThirdPartyCertificate extends Model
{
    /** @use HasFactory<ThirdPartyCertificateFactory> */
    use HasFactory, HasUuid;

    public const NOT_FOUND_MESSAGE = 'No se encontró el certificado del tercero.';

    protected $attributes = [
        'is_current' => true,
    ];

    protected function casts(): array
    {
        return [
            'is_current' => 'boolean',
            'external_issued_on' => 'date',
        ];
    }

    public function tenantOrganization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'tenant_organization_id');
    }

    public function serviceRequest(): BelongsTo
    {
        return $this->belongsTo(WasteServiceRequest::class, 'service_request_id');
    }

    public function externalGestorOrganization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'external_gestor_organization_id');
    }

    public function generatorOrganization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'generator_organization_id');
    }

    public function generatorBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'generator_branch_id');
    }

    public function file(): BelongsTo
    {
        return $this->belongsTo(File::class);
    }

    public function replaces(): BelongsTo
    {
        return $this->belongsTo(self::class, 'replaces_id');
    }

    public function replacedBy(): HasOne
    {
        return $this->hasOne(self::class, 'replaces_id');
    }

    public function uploadedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }
}
