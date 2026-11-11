<?php

namespace App\Models;

use App\Models\Concerns\HasUuid;
use Database\Factories\ManifestLoadSignatureFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Spec 013 (data-model "manifest_load_signatures", research R3; FR-006,
 * RN-MAN-016, RN-MAN-017, P9, P10). Una fila por rol, solo inserción: sin
 * `updated_at` ni `deleted_at`, y un trigger rechaza UPDATE/DELETE.
 *
 * Sin `$fillable`: solo la crea `ManifestLoadSignatureService` con forceFill
 * (todos los campos los fija el servidor, incluido `capture_mode`).
 */
class ManifestLoadSignature extends Model
{
    /** @use HasFactory<ManifestLoadSignatureFactory> */
    use HasFactory, HasUuid;

    public const ROLE_REPRESENTATIVE = 'GENERATOR_REPRESENTATIVE';

    public const ROLE_DRIVER = 'DRIVER';

    /** Orden de firma (FR-005): primero el encargado y después el conductor. */
    public const ROLES = [self::ROLE_REPRESENTATIVE, self::ROLE_DRIVER];

    public const CAPTURE_ON_SITE = 'ON_SITE';

    public const CAPTURE_REMOTE = 'REMOTE';

    public const UPDATED_AT = null;

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'is_registered_contact' => 'boolean',
            'signed_at' => 'datetime',
        ];
    }

    public function manifestLoad(): BelongsTo
    {
        return $this->belongsTo(ManifestLoad::class);
    }

    public function person(): BelongsTo
    {
        return $this->belongsTo(Person::class);
    }

    public function signatureFile(): BelongsTo
    {
        return $this->belongsTo(File::class, 'signature_file_id');
    }

    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    public function recordedByOrganization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'recorded_by_organization_id');
    }
}
