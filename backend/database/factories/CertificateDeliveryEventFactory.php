<?php

namespace Database\Factories;

use App\Models\Certificate;
use App\Models\CertificateDeliveryEvent;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Spec 021 (T006): habilitación por el Subgestor de un certificado emitido.
 *
 * @extends Factory<CertificateDeliveryEvent>
 */
class CertificateDeliveryEventFactory extends Factory
{
    protected $model = CertificateDeliveryEvent::class;

    public function definition(): array
    {
        return [
            'certificate_id' => fn () => Certificate::factory()->pendingEnablement()->create()->id,
            'event_type' => CertificateDeliveryEvent::ENABLED,
            'note' => null,
            'organization_id' => fn (array $attributes) => Certificate::query()->whereKey($attributes['certificate_id'])->value('subgestor_organization_id')
                ?? Certificate::query()->whereKey($attributes['certificate_id'])->value('gestor_organization_id'),
            'user_id' => fn (array $attributes) => User::factory()->create(['tenant_organization_id' => $attributes['organization_id']])->id,
        ];
    }
}
