<?php

namespace App\Models;

use App\Models\Concerns\HasUuid;
use App\Policies\CertificatePolicy;
use Database\Factories\CertificateFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * Spec 021 (data-model §1; research R1, R4, R6, R8 y R9; CU-042 a CU-045):
 * certificado de tratamiento y disposición, uno vigente por solicitud de
 * servicio y gestor emisor (FR-003, UNIQUE parcial `certificates_current_unique`).
 *
 * Solo las partes van en $fillable. El estado (motor de workflow, R6), el
 * número, la emisión, la firma, el PDF, el token (R9), la entrega
 * (`delivery_status`, no es estado del motor) y la revocación los escriben
 * `CertificateService`, `CertificateDeliveryService` y
 * `CertificateWorkflowService` con forceFill. Emitido, la fila queda
 * congelada salvo entrega y revocación (trigger `certificates_immutable`).
 */
#[Fillable([
    'tenant_organization_id', 'gestor_organization_id', 'service_request_id', 'generator_organization_id',
    'generator_branch_id', 'subgestor_organization_id', 'replaces_certificate_id', 'version_number',
])]
#[Hidden(['verification_token_hash', 'verification_token_encrypted'])]
class Certificate extends Model
{
    /** @use HasFactory<CertificateFactory> */
    use HasFactory, HasUuid;

    /** Research R6: entrega (no es estado del motor, Clarification 7). */
    public const DELIVERY_AVAILABLE = 'AVAILABLE';

    public const DELIVERY_PENDING_ENABLEMENT = 'PENDING_ENABLEMENT';

    public const DELIVERY_RETAINED = 'RETAINED';

    public const DELIVERY_CORRECTION_REQUESTED = 'CORRECTION_REQUESTED';

    /** @var list<string> */
    public const DELIVERY_STATUSES = [
        self::DELIVERY_AVAILABLE, self::DELIVERY_PENDING_ENABLEMENT, self::DELIVERY_RETAINED, self::DELIVERY_CORRECTION_REQUESTED,
    ];

    /** FR-030: retención mínima desde la emisión. Spec 029 (FR-009): ya no hay vigencia. */
    public const RETENTION_YEARS = 5;

    /** Research R10: mismo 404 para un uuid inexistente, mal formado o no visible. */
    public const NOT_FOUND_MESSAGE = 'No se encontró el certificado.';

    /** Defaults de la base, para que el modelo recién creado los refleje. */
    protected $attributes = [
        'is_current' => true,
        'version_number' => 1,
        'version' => 1,
    ];

    protected function casts(): array
    {
        return [
            'is_current' => 'boolean',
            'version_number' => 'integer',
            'version' => 'integer',
            'issued_at' => 'datetime',
            'expires_at' => 'datetime',
            'retain_until' => 'datetime',
            'made_available_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    /**
     * Research R10: definición única en `CertificatePolicy::applyVisibility()`;
     * su espejo en memoria es `CertificatePolicy::isVisibleTo()`.
     *
     * @param  Builder<Certificate>  $query
     */
    public function scopeVisibleTo(Builder $query, User $actor): void
    {
        CertificatePolicy::applyVisibility($query, $actor);
    }

    /** FR-003: el vigente del par (solicitud, gestor) es el no revocado. */
    public function scopeCurrent(Builder $query): void
    {
        $query->where('is_current', true);
    }

    /**
     * Research R10: resuelve por uuid y responde el mismo 404 si no existe,
     * está mal formado o el actor no lo ve (`CertificatePolicy::view()`).
     */
    public static function findVisibleOrFail(string $uuid, User $actor): self
    {
        $certificate = Str::isUuid($uuid) ? self::query()->where('uuid', $uuid)->first() : null;

        if ($certificate === null || ! Gate::forUser($actor)->allows('view', $certificate)) {
            abort(404, self::NOT_FOUND_MESSAGE);
        }

        return $certificate;
    }

    /** Emitido (también el revocado, que conserva su emisión). */
    public function isIssued(): bool
    {
        return $this->issued_at !== null;
    }

    public function isDraft(): bool
    {
        return $this->issued_at === null;
    }

    public function isRevoked(): bool
    {
        return $this->revoked_at !== null;
    }

    /** FR-012, FR-013: si la entrega pasa por un Subgestor. */
    public function hasSubgestor(): bool
    {
        return $this->subgestor_organization_id !== null;
    }

    /** Código del catálogo del motor (`DRAFT` | `ISSUED` | `REVOKED`), R6. */
    public function statusCode(): ?string
    {
        return $this->status?->code;
    }

    /** Research R9: el token en claro, solo para armar enlaces de verificación. */
    public function verificationToken(): ?string
    {
        return $this->verification_token_encrypted === null ? null : Crypt::decryptString($this->verification_token_encrypted);
    }

    public function status(): BelongsTo
    {
        return $this->belongsTo(CertificateStatus::class, 'certificate_status_id');
    }

    public function tenantOrganization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'tenant_organization_id');
    }

    public function gestorOrganization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'gestor_organization_id');
    }

    public function serviceRequest(): BelongsTo
    {
        return $this->belongsTo(WasteServiceRequest::class, 'service_request_id');
    }

    public function generatorOrganization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'generator_organization_id');
    }

    public function generatorBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'generator_branch_id');
    }

    public function subgestorOrganization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'subgestor_organization_id');
    }

    /** FR-021: la versión revocada que este certificado reemplaza. */
    public function replaces(): BelongsTo
    {
        return $this->belongsTo(self::class, 'replaces_certificate_id');
    }

    /** FR-021: la versión que se generó al revocar este. */
    public function replacedBy(): HasOne
    {
        return $this->hasOne(self::class, 'replaces_certificate_id');
    }

    public function signedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'signed_by_user_id');
    }

    public function signatureFile(): BelongsTo
    {
        return $this->belongsTo(File::class, 'signature_file_id');
    }

    public function pdfFile(): BelongsTo
    {
        return $this->belongsTo(File::class, 'pdf_file_id');
    }

    public function madeAvailableBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'made_available_by');
    }

    public function revokedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'revoked_by_user_id');
    }

    /** Spec 029 (FR-003): firmas por casilla. */
    public function signatures(): HasMany
    {
        return $this->hasMany(CertificateSignature::class)->orderBy('id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(CertificateItem::class)->orderBy('id');
    }

    public function deliveryEvents(): HasMany
    {
        return $this->hasMany(CertificateDeliveryEvent::class)->orderBy('id');
    }

    public function downloads(): HasMany
    {
        return $this->hasMany(CertificateDownload::class)->orderBy('id');
    }

    public function verifications(): HasMany
    {
        return $this->hasMany(CertificateVerification::class)->orderBy('id');
    }
}
