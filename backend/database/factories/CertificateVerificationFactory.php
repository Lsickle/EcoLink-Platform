<?php

namespace Database\Factories;

use App\Models\Certificate;
use App\Models\CertificateVerification;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Spec 021 (T006): verificación pública de un certificado emitido.
 *
 * @extends Factory<CertificateVerification>
 */
class CertificateVerificationFactory extends Factory
{
    protected $model = CertificateVerification::class;

    public function definition(): array
    {
        return [
            'certificate_id' => fn () => Certificate::factory()->issued()->create()->id,
            'result' => CertificateVerification::RESULT_VALID,
        ];
    }
}
