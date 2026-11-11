<?php

namespace Database\Factories;

use App\Models\File;
use App\Models\ManifestLoad;
use App\Models\ManifestLoadSignature;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Spec 013 (T017): firma de prueba. `onSite()` y `remote()` (P9).
 *
 * @extends Factory<ManifestLoadSignature>
 */
class ManifestLoadSignatureFactory extends Factory
{
    public function definition(): array
    {
        return [
            'manifest_load_id' => ManifestLoad::factory(),
            'tenant_organization_id' => fn (array $attributes) => ManifestLoad::query()->find($attributes['manifest_load_id'])->tenant_organization_id,
            'signer_role' => ManifestLoadSignature::ROLE_REPRESENTATIVE,
            'person_id' => null,
            'is_registered_contact' => false,
            'signer_name' => fake()->name(),
            'signer_document_type' => 'CC',
            'signer_document_number' => (string) fake()->unique()->numberBetween(10000000, 99999999),
            'signature_file_id' => fn (array $attributes) => File::factory()->create([
                'entity_type' => 'MANIFEST_LOAD', 'entity_id' => $attributes['manifest_load_id'],
                'file_category' => 'SIGNATURE', 'mime_type' => 'image/png', 'file_extension' => 'png', 'storage_provider' => 'manifests',
            ])->id,
            'signature_sha256' => hash('sha256', fake()->uuid()),
            'signed_content_hash' => hash('sha256', fake()->uuid()),
            'signed_at' => now(),
            'recorded_by' => User::factory(),
            'recorded_by_organization_id' => fn (array $attributes) => ManifestLoad::query()->find($attributes['manifest_load_id'])->carrier_organization_id,
            'capture_mode' => ManifestLoadSignature::CAPTURE_ON_SITE,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'Pest',
        ];
    }

    public function onSite(): static
    {
        return $this->state(['capture_mode' => ManifestLoadSignature::CAPTURE_ON_SITE]);
    }

    public function remote(): static
    {
        return $this->state(fn (array $attributes) => [
            'signer_role' => ManifestLoadSignature::ROLE_REPRESENTATIVE,
            'capture_mode' => ManifestLoadSignature::CAPTURE_REMOTE,
        ]);
    }
}
