<?php

namespace Tests\Support;

use App\Models\BranchTreatment;
use App\Models\Organization;
use App\Models\TransportRoute;
use App\Models\TransportRouteStop;
use App\Models\User;
use App\Models\Waste;
use App\Models\WasteServiceRequest;
use App\Models\WasteTreatmentApproval;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Testing\TestResponse;

/**
 * Spec 014 (US5, T039–T042, contracts §3): ayudantes de los tests del
 * residuo adicional en el punto, sobre `CollectionRouteScenario`.
 */
final class AdditionalWaste
{
    /**
     * Residuo APROBADO del Generador con una evaluación viable del Gestor del
     * escenario. En la cadena la reenvía el Subgestor (con su técnica
     * aprobada); en la delegada la registra él a nombre del Gestor.
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function approval(CollectionRouteScenario $s, Organization $generator, string $flow = WasteServiceRequest::FLOW_DIRECT, ?BranchTreatment $treatment = null, array $overrides = []): WasteTreatmentApproval
    {
        $approval = WasteTreatmentApproval::factory()->viable()->create([
            'organization_id' => $s->gestor->id,
            'waste_id' => Waste::factory()->create(['organization_id' => $generator->id, 'status' => Waste::STATUS_APPROVED])->id,
            'branch_treatment_id' => ($treatment ?? $s->plant1Treatment)->id,
            'forwarded_by_organization_id' => $flow === WasteServiceRequest::FLOW_CHAIN ? $s->subgestor->id : null,
            'delegated_by_organization_id' => $flow === WasteServiceRequest::FLOW_DELEGATED ? $s->subgestor->id : null,
            ...$overrides,
        ]);

        if ($flow === WasteServiceRequest::FLOW_CHAIN) {
            $approval->forceFill(['intermediary_technical_status' => 'APPROVED'])->save();
        }

        return $approval->fresh(['waste', 'branchTreatment.treatment']);
    }

    public static function uri(TransportRoute $route, TransportRouteStop $stop, string $suffix = ''): string
    {
        return "/api/admin/collection-routes/{$route->id}/stops/{$stop->id}/additional-wastes{$suffix}";
    }

    public static function eligible(TestCase $test, User $actor, TransportRouteStop $stop): TestResponse
    {
        $route = $stop->transportRoute()->firstOrFail();

        return $test->actingAs($actor)->getJson(self::uri($route, $stop));
    }

    public static function add(TestCase $test, User $actor, TransportRouteStop $stop, int $approvalId, ?int $unloadStopId = null, ?int $version = null): TestResponse
    {
        $route = $stop->transportRoute()->firstOrFail();

        return $test->actingAs($actor)->postJson(self::uri($route, $stop), [
            'expected_version' => $version ?? $route->version,
            'waste_treatment_approval_id' => $approvalId,
            'unload_stop_id' => $unloadStopId ?? $stop->unload_stop_id,
        ]);
    }

    public static function withdraw(TestCase $test, User $actor, TransportRouteStop $stop, int $requestItemId, ?string $reason = 'El Generador ya no lo tenía listo.'): TestResponse
    {
        $route = $stop->transportRoute()->firstOrFail();

        return $test->actingAs($actor)->postJson(self::uri($route, $stop, "/{$requestItemId}/withdraw"), array_filter([
            'expected_version' => $route->version,
            'reason' => $reason,
        ], fn ($value) => $value !== null));
    }
}
