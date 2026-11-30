<?php

namespace App\Models;

use App\Models\Concerns\HasUuid;
use Database\Factories\CertificateSignatureFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Spec 029 (FR-003): firma de una casilla de un certificado. La escribe
 * `CertificateService::sign()` con forceFill; emitido el certificado, no
 * cambia (trigger `certificate_signatures_guard`).
 */
class CertificateSignature extends Model
{
    /** @use HasFactory<CertificateSignatureFactory> */
    use HasFactory;

    use HasUuid;

    public const OPERATIONS = 'OPERATIONS';

    public const PLANT_DIRECTION = 'PLANT_DIRECTION';

    public const LOGISTICS = 'LOGISTICS';

    /** Casillas en el orden en que se muestran, con su etiqueta. */
    public const SLOTS = [
        self::OPERATIONS => 'Operaciones',
        self::PLANT_DIRECTION => 'Dirección de planta',
        self::LOGISTICS => 'Logística',
    ];

    protected function casts(): array
    {
        return ['signed_at' => 'datetime'];
    }

    public function certificate(): BelongsTo
    {
        return $this->belongsTo(Certificate::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function signatureFile(): BelongsTo
    {
        return $this->belongsTo(File::class, 'signature_file_id');
    }
}
