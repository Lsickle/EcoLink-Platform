<?php

namespace Database\Factories;

use App\Models\Certificate;
use App\Models\CertificateDownload;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Spec 021 (T006): descarga del PDF por un usuario del generador.
 *
 * @extends Factory<CertificateDownload>
 */
class CertificateDownloadFactory extends Factory
{
    protected $model = CertificateDownload::class;

    public function definition(): array
    {
        return [
            'certificate_id' => fn () => Certificate::factory()->issued()->create()->id,
            'organization_id' => fn (array $attributes) => Certificate::query()->whereKey($attributes['certificate_id'])->value('generator_organization_id'),
            'user_id' => fn (array $attributes) => User::factory()->create(['tenant_organization_id' => $attributes['organization_id']])->id,
        ];
    }
}
