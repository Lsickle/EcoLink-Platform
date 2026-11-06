<?php

namespace Database\Factories;

use App\Models\Organization;
use App\Models\Waste;
use App\Models\WasteEvaluationRequest;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Solicitud raíz PENDING a un Gestor: el solicitante es la organización dueña
 * del residuo, salvo que se indique otra cosa.
 *
 * @extends Factory<WasteEvaluationRequest>
 */
class WasteEvaluationRequestFactory extends Factory
{
    protected $model = WasteEvaluationRequest::class;

    public function definition(): array
    {
        return [
            'waste_id' => Waste::factory(),
            'requested_by_organization_id' => fn (array $attributes) => Waste::query()->find($attributes['waste_id'])->organization_id,
            'recipient_organization_id' => Organization::factory(),
            'recipient_role' => WasteEvaluationRequest::ROLE_GESTOR,
            'parent_request_id' => null,
            'status' => WasteEvaluationRequest::STATUS_PENDING,
            'waste_treatment_approval_id' => null,
        ];
    }
}
