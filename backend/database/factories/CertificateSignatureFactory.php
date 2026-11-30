<?php

namespace Database\Factories;

use App\Models\Certificate;
use App\Models\CertificateSignature;
use App\Models\File;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Spec 029 (code-review 10): firma de la casilla de Operaciones de un
 * borrador, con un trazo y huellas de relleno (no las de un contenido real).
 *
 * @extends Factory<CertificateSignature>
 */
class CertificateSignatureFactory extends Factory
{
    protected $model = CertificateSignature::class;

    public function definition(): array
    {
        return [
            'certificate_id' => fn () => Certificate::factory()->create()->id,
            'slot' => CertificateSignature::OPERATIONS,
            'user_id' => fn (array $attributes) => User::factory()->create([
                'tenant_organization_id' => Certificate::query()->whereKey($attributes['certificate_id'])->value('gestor_organization_id'),
            ])->id,
            'signer_name' => fake()->name(),
            'signer_document_type' => 'CC',
            'signer_document_number' => fake()->numerify('##########'),
            'signature_file_id' => fn (array $attributes) => self::traceFile((int) $attributes['certificate_id'])->id,
            'signature_sha256' => hash('sha256', fake()->uuid()),
            'signed_content_hash' => hash('sha256', fake()->uuid()),
            'signed_ip' => fake()->ipv4(),
            'signed_user_agent' => 'Pest',
            'signed_at' => now()->startOfSecond(),
        ];
    }

    /**
     * Spec 029 (B5, N4): firma las casillas que le falten a un borrador para
     * que el trigger deje emitirlo (las factories y los tests que emiten por
     * UPDATE). Un solo archivo de trazo para todas.
     */
    public static function completeSlots(int $certificateId, ?int $userId = null): void
    {
        $missing = array_diff(array_keys(CertificateSignature::SLOTS), CertificateSignature::query()->where('certificate_id', $certificateId)->pluck('slot')->all());

        if ($missing === []) {
            return;
        }

        $file = self::traceFile($certificateId);

        foreach ($missing as $slot) {
            CertificateSignature::factory()->create(array_filter([
                'certificate_id' => $certificateId, 'slot' => $slot, 'signature_file_id' => $file->id, 'user_id' => $userId,
            ], fn ($value) => $value !== null));
        }
    }

    /** Archivo de trazo del certificado (sin crear un residuo por archivo). */
    private static function traceFile(int $certificateId): File
    {
        return File::factory()->create([
            'entity_type' => 'CERTIFICATE', 'entity_id' => $certificateId, 'file_category' => 'SIGNATURE',
            'mime_type' => 'image/png', 'file_extension' => 'png',
            'tenant_organization_id' => Certificate::query()->whereKey($certificateId)->value('gestor_organization_id'),
        ]);
    }
}
