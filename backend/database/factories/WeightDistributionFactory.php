<?php

namespace Database\Factories;

use App\Models\Organization;
use App\Models\UnloadReception;
use App\Models\User;
use App\Models\WeightDistribution;
use App\Models\WeightDistributionStatus;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Spec 020 (T005): distribución SUBGESTOR en DRAFT, "Por distribuir"
 * (`draft_saved_at` NULL), de una recepción CLOSED. Las partes se toman de la
 * recepción (R3).
 *
 * Estados: `subgestor()` (por defecto), `automatic()`, `draftSaved()` y
 * `confirmed()` (en el INSERT: el trigger congela la confirmada). El estado
 * del catálogo se busca por código; si no está sembrado
 * (`WeightDistributionStatusSeeder`), se crea uno.
 *
 * @extends Factory<WeightDistribution>
 */
class WeightDistributionFactory extends Factory
{
    protected $model = WeightDistribution::class;

    public function definition(): array
    {
        return [
            'unload_reception_id' => fn () => UnloadReception::factory()->create([
                'status' => UnloadReception::STATUS_CLOSED,
                'declared_at' => now(),
                'weighed_at' => now(),
                'closed_at' => now(),
            ])->id,
            'carrier_organization_id' => fn (array $attributes) => self::reception($attributes)->tenant_organization_id,
            'receiving_organization_id' => fn (array $attributes) => self::reception($attributes)->receiving_organization_id,
            'tenant_organization_id' => fn (array $attributes) => $attributes['carrier_organization_id'],
            'mode' => WeightDistribution::MODE_SUBGESTOR,
            'weight_distribution_status_id' => fn () => self::statusId(WeightDistributionStatus::DRAFT),
            'structure_hash' => fn () => hash('sha256', fake()->uuid()),
            'version' => 1,
        ];
    }

    public function subgestor(): static
    {
        return $this->state(['mode' => WeightDistribution::MODE_SUBGESTOR]);
    }

    public function automatic(): static
    {
        return $this->state(['mode' => WeightDistribution::MODE_AUTOMATIC]);
    }

    /** "En borrador": guardado al menos una vez por un usuario de la transportadora. */
    public function draftSaved(): static
    {
        return $this->state([
            'draft_saved_at' => now(),
            'draft_saved_by' => fn (array $attributes) => User::factory()->create(['tenant_organization_id' => $attributes['carrier_organization_id']])->id,
            'version' => 2,
        ]);
    }

    /** Confirmada: por un usuario de la transportadora (SUBGESTOR) o por el sistema (AUTOMATIC). */
    public function confirmed(): static
    {
        return $this->state([
            'weight_distribution_status_id' => fn () => self::statusId(WeightDistributionStatus::CONFIRMED),
            'confirmed_at' => now(),
            'confirmed_by_user_id' => fn (array $attributes) => $attributes['mode'] === WeightDistribution::MODE_SUBGESTOR
                ? User::factory()->create(['tenant_organization_id' => $attributes['carrier_organization_id']])->id
                : null,
        ]);
    }

    public static function statusId(string $code): int
    {
        return WeightDistributionStatus::query()->where('code', $code)->orderBy('id')->value('id')
            ?? WeightDistributionStatus::factory()->create([
                'code' => $code,
                'tenant_organization_id' => Organization::query()->where('is_platform_tenant', true)->value('id') ?? Organization::factory(),
                'is_initial' => $code === WeightDistributionStatus::DRAFT,
                'is_final' => $code === WeightDistributionStatus::ANNULLED,
            ])->id;
    }

    private static function reception(array $attributes): UnloadReception
    {
        return UnloadReception::query()->findOrFail($attributes['unload_reception_id']);
    }
}
