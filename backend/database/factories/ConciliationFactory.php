<?php

namespace Database\Factories;

use App\Models\Conciliation;
use App\Models\ConciliationStatus;
use App\Models\Organization;
use App\Models\UnloadReception;
use App\Models\UnloadReceptionGroup;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Spec 019 (T005): conciliación BILATERAL abierta de un grupo fuera de
 * tolerancia de una recepción CLOSED, abierta por la transportadora y con el
 * turno en la receptora. Los pesos se copian del grupo (FR-013).
 *
 * Estados: `open()` (por defecto), `agreed()` (acordada por la receptora) y
 * `singleParty()` (de una sola parte, acordada por la transportadora, R3).
 * El estado del catálogo se busca por código; si no está sembrado
 * (`ConciliationStatusSeeder`), se crea uno.
 *
 * @extends Factory<Conciliation>
 */
class ConciliationFactory extends Factory
{
    protected $model = Conciliation::class;

    public function definition(): array
    {
        return [
            'unload_reception_group_id' => fn () => self::outOfToleranceGroup()->id,
            'unload_reception_id' => fn (array $attributes) => UnloadReceptionGroup::query()->whereKey($attributes['unload_reception_group_id'])->value('unload_reception_id'),
            'transport_route_id' => fn (array $attributes) => self::reception($attributes)->transport_route_id,
            'manifest_unload_id' => fn (array $attributes) => self::reception($attributes)->manifest_unload_id,
            'carrier_organization_id' => fn (array $attributes) => self::reception($attributes)->tenant_organization_id,
            'receiving_organization_id' => fn (array $attributes) => self::reception($attributes)->receiving_organization_id,
            'tenant_organization_id' => fn (array $attributes) => $attributes['carrier_organization_id'],
            'reference_number' => fn () => 'CNC-'.now()->year.'-'.fake()->unique()->numerify('######'),
            'mode' => Conciliation::MODE_BILATERAL,
            'conciliation_status_id' => fn () => self::statusId(ConciliationStatus::OPEN),
            'awaiting_organization_id' => fn (array $attributes) => $attributes['receiving_organization_id'],
            'opened_by_organization_id' => fn (array $attributes) => $attributes['carrier_organization_id'],
            'opened_by_user_id' => fn (array $attributes) => User::factory()->create(['tenant_organization_id' => $attributes['opened_by_organization_id']])->id,
            'loaded_weight_kg' => fn (array $attributes) => self::group($attributes)->loaded_weight_kg,
            'declared_unload_kg' => fn (array $attributes) => self::group($attributes)->declared_unload_kg,
            'received_weight_kg' => fn (array $attributes) => self::group($attributes)->received_weight_kg,
            'discrepancy_kg' => fn (array $attributes) => self::group($attributes)->discrepancy_kg,
            'discrepancy_percentage' => fn (array $attributes) => self::group($attributes)->discrepancy_percentage,
            'tolerance_percent' => fn (array $attributes) => self::group($attributes)->tolerance_percent,
            'version' => 1,
        ];
    }

    public function open(): static
    {
        return $this->state([]);
    }

    /** Acordada por la receptora en `$quantityKg` (por defecto, lo recibido). */
    public function agreed(?string $quantityKg = null): static
    {
        return $this->state(fn (array $attributes) => [
            'conciliation_status_id' => fn () => self::statusId(ConciliationStatus::AGREED),
            'awaiting_organization_id' => null,
            'agreed_quantity_kg' => fn (array $attributes) => $quantityKg ?? $attributes['received_weight_kg'] ?? '0.000',
            'agreed_at' => now(),
            'agreed_by_organization_id' => fn (array $attributes) => $attributes['receiving_organization_id'],
            'agreed_by_user_id' => fn (array $attributes) => User::factory()->create(['tenant_organization_id' => $attributes['agreed_by_organization_id']])->id,
            'version' => 2,
        ]);
    }

    /** Research R3: de una sola parte; nace acordada por la transportadora. */
    public function singleParty(?string $quantityKg = null): static
    {
        return $this->agreed($quantityKg)->state([
            'mode' => Conciliation::MODE_SINGLE_PARTY,
            'agreed_by_organization_id' => fn (array $attributes) => $attributes['carrier_organization_id'],
            'agreed_by_user_id' => fn (array $attributes) => $attributes['opened_by_user_id'],
        ]);
    }

    public static function statusId(string $code): int
    {
        return ConciliationStatus::query()->where('code', $code)->orderBy('id')->value('id')
            ?? ConciliationStatus::factory()->create([
                'code' => $code,
                'tenant_organization_id' => Organization::query()->where('is_platform_tenant', true)->value('id') ?? Organization::factory(),
                'is_initial' => $code === ConciliationStatus::OPEN,
                'is_final' => $code === ConciliationStatus::AGREED,
            ])->id;
    }

    /** Grupo de 100 kg declarados y 90 recibidos (-10 %) con tolerancia de 2 %, en una recepción CLOSED. */
    public static function outOfToleranceGroup(array $receptionAttributes = [], array $groupAttributes = []): UnloadReceptionGroup
    {
        $reception = UnloadReception::factory()->create([
            'status' => UnloadReception::STATUS_CLOSED,
            'declared_at' => now(),
            'weighed_at' => now(),
            'closed_at' => now(),
            'requires_conciliation' => true,
            ...$receptionAttributes,
        ]);

        // Todo en el INSERT: con la recepción CLOSED, el trigger de la spec 015 congela el grupo.
        return UnloadReceptionGroup::factory()->create([
            'unload_reception_id' => $reception->id,
            'declared_unload_kg' => '100.000',
            'remaining_kg' => '0.000',
            'received_weight_kg' => '90.000',
            'discrepancy_kg' => '-10.000',
            'discrepancy_percentage' => '-10.00',
            'tolerance_percent' => '2.00',
            'requires_conciliation' => true,
            ...$groupAttributes,
        ]);
    }

    private static function group(array $attributes): UnloadReceptionGroup
    {
        return UnloadReceptionGroup::query()->findOrFail($attributes['unload_reception_group_id']);
    }

    private static function reception(array $attributes): UnloadReception
    {
        return UnloadReception::query()->findOrFail($attributes['unload_reception_id']);
    }
}
