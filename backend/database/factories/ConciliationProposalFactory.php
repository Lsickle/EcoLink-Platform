<?php

namespace Database\Factories;

use App\Models\Conciliation;
use App\Models\ConciliationProposal;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Spec 019 (T005): propuesta PENDING de quien abrió la conciliación.
 * Estados `accepted()` y `rejected()` (respondida por la organización del
 * turno; en una sola parte, por la misma que propone).
 *
 * @extends Factory<ConciliationProposal>
 */
class ConciliationProposalFactory extends Factory
{
    protected $model = ConciliationProposal::class;

    public function definition(): array
    {
        return [
            'conciliation_id' => Conciliation::factory(),
            'sequence' => fn (array $attributes) => (int) ConciliationProposal::query()->where('conciliation_id', $attributes['conciliation_id'])->max('sequence') + 1,
            'proposed_by_user_id' => fn (array $attributes) => Conciliation::query()->whereKey($attributes['conciliation_id'])->value('opened_by_user_id'),
            'proposed_by_organization_id' => fn (array $attributes) => Conciliation::query()->whereKey($attributes['conciliation_id'])->value('opened_by_organization_id'),
            'quantity_kg' => '95.000',
            'reason' => fake()->sentence(),
            'status' => ConciliationProposal::STATUS_PENDING,
        ];
    }

    public function accepted(): static
    {
        return $this->responded(ConciliationProposal::STATUS_ACCEPTED);
    }

    public function rejected(): static
    {
        return $this->responded(ConciliationProposal::STATUS_REJECTED);
    }

    private function responded(string $status): static
    {
        return $this->state([
            'status' => $status,
            'responded_by_organization_id' => function (array $attributes) {
                $conciliation = Conciliation::query()->findOrFail($attributes['conciliation_id']);

                if ($conciliation->isSingleParty()) {
                    return $attributes['proposed_by_organization_id'];
                }

                return $attributes['proposed_by_organization_id'] === $conciliation->carrier_organization_id
                    ? $conciliation->receiving_organization_id
                    : $conciliation->carrier_organization_id;
            },
            'responded_by_user_id' => fn (array $attributes) => User::factory()->create(['tenant_organization_id' => $attributes['responded_by_organization_id']])->id,
            'responded_at' => now(),
        ]);
    }
}
