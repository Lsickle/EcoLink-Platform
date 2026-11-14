<?php

namespace App\Models;

use App\Models\Concerns\HasUuid;
use Database\Factories\ManifestUnloadSignatureFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Spec 015 (data-model §5, research R6, aclaración 6): firma del manifiesto de
 * descargue, igual que `ManifestLoadSignature` (013 + 014). Una fila por rol,
 * solo inserción: sin `updated_at` y el trigger rechaza UPDATE/DELETE.
 *
 * Firman primero RECEIVER (OPERACIONES de la receptora, a su nombre) y luego
 * CARRIER (conductor o auxiliar asignado, con `signer_capacity`). Sin
 * $fillable: la crea solo el servicio de firmas con forceFill.
 */
class ManifestUnloadSignature extends Model
{
    /** @use HasFactory<ManifestUnloadSignatureFactory> */
    use HasFactory, HasUuid;

    public const ROLE_RECEIVER = 'RECEIVER';

    public const ROLE_CARRIER = 'CARRIER';

    /** Orden de firma (aclaración 6): primero quien recibe y después el transportador. */
    public const ROLES = [self::ROLE_RECEIVER, self::ROLE_CARRIER];

    public const CAPTURE_ON_SITE = 'ON_SITE';

    public const CAPACITY_CONDUCTOR = 'CONDUCTOR';

    public const CAPACITY_AUXILIAR = 'AUXILIAR';

    public const UPDATED_AT = null;

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'is_registered_contact' => 'boolean',
            'signed_at' => 'datetime',
        ];
    }

    public function manifestUnload(): BelongsTo
    {
        return $this->belongsTo(ManifestUnload::class);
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
