<?php

use App\Models\CancellationReason;
use App\Models\TransportRouteStop;
use App\Models\TransportSchedule;
use App\Models\UnloadRequest;
use App\Notifications\CollectionRemovedByGeneratorNotification;
use Illuminate\Support\Facades\Notification;
use Tests\Support\CollectionRouteScenario;

// Spec 012 (edge case "Solicitud cancelada por el Generador después de
// programada", contracts/api.md "POST /service-requests/{id}/cancel", T055).

beforeEach(function () {
    Notification::fake();
    $this->s = CollectionRouteScenario::make($this);
    $this->gestorAdmin = actorWithSeededRoles(['ADMINISTRADOR'], $this->s->gestor->id);
    $this->route = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
        $this->s->pickupPayload($this->s->requestA),
        $this->s->pickupPayload($this->s->requestB),
        $this->s->unloadPayload($this->s->plant1),
    ]));
});

function cscCancelA($test)
{
    return $test->actingAs($test->s->generatorAUser)->postJson("/api/admin/service-requests/{$test->s->requestA->id}/cancel", [
        'cancellation_reason_id' => CancellationReason::query()->where('code', 'OTHER')->value('id'),
        'cancellation_details' => 'Ya no necesitamos la recolección.',
    ])->assertOk();
}

function cscScheduleOfA($test): TransportSchedule
{
    return TransportSchedule::withTrashed()->where('waste_service_request_id', $test->s->requestA->id)->sole();
}

test('en Borrador o Confirmado: la recolección se quita del recorrido, versión +1 y aviso a Logística de quien programa', function (bool $confirm) {
    if ($confirm) {
        $this->s->confirmRoute($this, $this->s->gestorUser, $this->route);
    }

    $version = $this->route->fresh()->version;
    cscCancelA($this);

    $schedule = cscScheduleOfA($this);
    expect($schedule->transportStatus->code)->toBe('CANC')
        ->and(TransportRouteStop::query()->where('transport_schedule_id', $schedule->id)->exists())->toBeFalse()
        ->and($this->route->fresh()->version)->toBe($version + 1)
        ->and($this->route->fresh()->pickup_count)->toBe(1);

    if ($confirm) {
        $unloadRequest = UnloadRequest::query()->where('transport_route_id', $this->route->id)->where('is_active', true)->sole();
        expect($unloadRequest->items()->where('is_active', true)->pluck('generator_organization_id')->unique()->all())->toBe([$this->s->generatorB->id]);
    }

    Notification::assertSentTo($this->s->gestorUser, CollectionRemovedByGeneratorNotification::class);
    Notification::assertNotSentTo($this->s->generatorBUser, CollectionRemovedByGeneratorNotification::class);
})->with(['Borrador' => [false], 'Confirmado' => [true]]);

test('En ruta: la parada queda CANCELLED y la programación CANC', function () {
    $route = $this->s->confirmRoute($this, $this->s->gestorUser, $this->route);
    $this->actingAs($this->s->gestorUser)->postJson("/api/admin/collection-routes/{$route->id}/start", ['expected_version' => $route->version])->assertOk();

    cscCancelA($this);

    $schedule = cscScheduleOfA($this);
    expect($schedule->transportStatus->code)->toBe('CANC')
        ->and(TransportRouteStop::query()->where('transport_schedule_id', $schedule->id)->value('execution_status'))->toBe('CANCELLED');

    Notification::assertSentTo($this->s->gestorUser, CollectionRemovedByGeneratorNotification::class);
});
