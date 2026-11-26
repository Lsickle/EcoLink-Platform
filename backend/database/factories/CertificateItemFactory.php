<?php

namespace Database\Factories;

use App\Models\Certificate;
use App\Models\CertificateItem;
use App\Models\Treatment;
use App\Models\Waste;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Spec 021 (T006): residuo de un certificado en borrador, con cantidad,
 * tratamiento, método precargado y fecha de recepción; sin fechas de
 * tratamiento. `treated()` las completa (FR-006).
 *
 * @extends Factory<CertificateItem>
 */
class CertificateItemFactory extends Factory
{
    protected $model = CertificateItem::class;

    public function definition(): array
    {
        return [
            'certificate_id' => Certificate::factory(),
            'waste_id' => Waste::factory(),
            'quantity_kg' => '10.000',
            'treatment_id' => Treatment::factory(),
            'treatment_name_snapshot' => fn (array $attributes) => Treatment::query()->whereKey($attributes['treatment_id'])->value('name') ?? 'Tratamiento',
            'disposal_method' => fn (array $attributes) => $attributes['treatment_name_snapshot'],
            'first_received_on' => now()->subDays(3)->toDateString(),
            'treated_from' => null,
            'treated_until' => null,
        ];
    }

    public function treated(): static
    {
        return $this->state([
            'treated_from' => now()->subDays(2)->toDateString(),
            'treated_until' => now()->subDay()->toDateString(),
        ]);
    }
}
