<?php

namespace Database\Factories;

use App\Models\File;
use App\Models\ManifestUnload;
use App\Models\ManifestUnloadSignature;
use App\Models\Person;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Spec 015 (T004): firma RECEIVER de prueba; `carrier()` para la del
 * transportador (con calidad).
 *
 * @extends Factory<ManifestUnloadSignature>
 */
class ManifestUnloadSignatureFactory extends Factory
{
    protected $model = ManifestUnloadSignature::class;

    public function definition(): array
    {
        return [
            'manifest_unload_id' => ManifestUnload::factory(),
            'tenant_organization_id' => fn (array $attributes) => ManifestUnload::query()->whereKey($attributes['manifest_unload_id'])->value('tenant_organization_id'),
            'signer_role' => ManifestUnloadSignature::ROLE_RECEIVER,
            'person_id' => Person::factory(),
            'is_registered_contact' => true,
            'signer_name' => fake()->name(),
            'signer_document_type' => 'CC',
            'signer_document_number' => (string) fake()->unique()->numberBetween(10000000, 99999999),
            'signature_file_id' => fn (array $attributes) => File::factory()->create([
                'entity_type' => 'MANIFEST_UNLOAD', 'entity_id' => $attributes['manifest_unload_id'],
                'file_category' => 'SIGNATURE', 'mime_type' => 'image/png', 'file_extension' => 'png', 'storage_provider' => 'manifests',
            ])->id,
            'signature_sha256' => hash('sha256', fake()->uuid()),
            'signed_content_hash' => hash('sha256', fake()->uuid()),
            'signed_at' => now(),
            'recorded_by' => User::factory(),
            'recorded_by_organization_id' => fn (array $attributes) => ManifestUnload::query()->whereKey($attributes['manifest_unload_id'])->value('receiving_organization_id'),
            'capture_mode' => ManifestUnloadSignature::CAPTURE_ON_SITE,
            'signer_capacity' => null,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'Pest',
        ];
    }

    public function carrier(string $capacity = ManifestUnloadSignature::CAPACITY_CONDUCTOR): static
    {
        return $this->state(fn () => [
            'signer_role' => ManifestUnloadSignature::ROLE_CARRIER,
            'signer_capacity' => $capacity,
        ]);
    }
}
