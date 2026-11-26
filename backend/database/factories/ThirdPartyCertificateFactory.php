<?php

namespace Database\Factories;

use App\Models\File;
use App\Models\Organization;
use App\Models\ThirdPartyCertificate;
use App\Models\User;
use App\Models\WasteServiceRequest;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Spec 021 (T006): certificado del tercero vigente, subido por una
 * transportadora para una solicitud y un gestor externo. `replacing()`
 * arma la versión que reemplaza a otra (con motivo, FR-027); el anterior
 * debe quedar antes con `is_current = false`.
 *
 * @extends Factory<ThirdPartyCertificate>
 */
class ThirdPartyCertificateFactory extends Factory
{
    protected $model = ThirdPartyCertificate::class;

    public function definition(): array
    {
        return [
            'tenant_organization_id' => Organization::factory(),
            'service_request_id' => WasteServiceRequest::factory(),
            'external_gestor_organization_id' => Organization::factory(),
            'generator_organization_id' => fn (array $attributes) => WasteServiceRequest::query()->whereKey($attributes['service_request_id'])->value('organization_id'),
            'generator_branch_id' => fn (array $attributes) => WasteServiceRequest::query()->whereKey($attributes['service_request_id'])->value('branch_id'),
            'file_id' => fn (array $attributes) => File::factory()->create([
                'tenant_organization_id' => $attributes['tenant_organization_id'],
                'file_category' => 'THIRD_PARTY_CERTIFICATE',
                'mime_type' => 'application/pdf',
                'file_extension' => 'pdf',
            ])->id,
            'external_certificate_number' => strtoupper(fake()->bothify('EXT-####')),
            'external_issued_on' => now()->subDays(2)->toDateString(),
            'external_gestor_name' => fake()->company(),
            'replaces_id' => null,
            'replacement_reason' => null,
            'uploaded_by' => fn (array $attributes) => User::factory()->create(['tenant_organization_id' => $attributes['tenant_organization_id']])->id,
        ];
    }

    public function replacing(ThirdPartyCertificate $previous, string $reason): static
    {
        return $this->state([
            'tenant_organization_id' => $previous->tenant_organization_id,
            'service_request_id' => $previous->service_request_id,
            'external_gestor_organization_id' => $previous->external_gestor_organization_id,
            'external_issued_on' => $previous->external_issued_on->toDateString(),
            'replaces_id' => $previous->id,
            'replacement_reason' => $reason,
        ]);
    }
}
