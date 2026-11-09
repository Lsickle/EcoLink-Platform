<?php

use App\Models\TransportRouteStop;
use App\Models\TransportScheduleItem;
use App\Notifications\CollectionScheduleNotification;
use Illuminate\Support\Facades\Notification;
use Tests\Support\CollectionRouteScenario;

// Spec 012 US5 (FR-021, FR-023, FR-024, research R13, T051): correos a los Generadores.

beforeEach(function () {
    Notification::fake();
    $this->s = CollectionRouteScenario::make($this);
});

function cnStops($route): array
{
    return TransportRouteStop::query()->where('transport_route_id', $route->id)->orderBy('stop_sequence')->with('transportSchedule.items')->get()
        ->map(fn (TransportRouteStop $stop) => $stop->isPickup()
            ? ['stop_type' => 'PICKUP', 'transport_schedule_id' => $stop->transport_schedule_id, 'service_request_id' => $stop->transportSchedule->waste_service_request_id,
                'items' => $stop->transportSchedule->items->map(fn (TransportScheduleItem $item) => ['waste_service_request_item_id' => $item->waste_service_request_item_id, 'scheduled_quantity' => (float) $item->scheduled_quantity])->all()]
            : ['stop_type' => 'UNLOAD', 'id' => $stop->id, 'unload_branch_id' => $stop->unload_branch_id])
        ->all();
}

test('FR-021: al confirmar, cada Generador recibe su correo con fecha, franja, residuos, placa y conductor', function () {
    $route = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
        $this->s->pickupPayload($this->s->requestA, [
            'pickup_window_start' => now()->addDay()->setTime(13, 0)->toIso8601ZuluString(),
            'pickup_window_end' => now()->addDay()->setTime(14, 0)->toIso8601ZuluString(),
        ]),
        $this->s->pickupPayload($this->s->requestB),
        $this->s->unloadPayload($this->s->plant1),
    ]));

    $this->s->confirmRoute($this, $this->s->gestorUser, $route);

    Notification::assertSentTo($this->s->generatorAUser, CollectionScheduleNotification::class, function (CollectionScheduleNotification $notification) {
        $mail = $notification->toMail($this->s->generatorAUser)->render();

        return $notification->event === 'CONFIRMED'
            && $notification->details['plate'] === $this->s->vehicle->plate_number
            && $notification->details['driver'] === $this->s->driver->person->full_name
            && $notification->details['window'] === '08:00 a 09:00'
            && count($notification->details['items']) === 1
            && $notification->details['carrier_name'] === $this->s->gestor->legal_name
            && str_contains((string) $mail, $this->s->requestA->request_code)
            && ! str_contains((string) $mail, 'Planta Mosquera');
    });
    Notification::assertSentTo($this->s->generatorBUser, CollectionScheduleNotification::class, fn ($notification) => $notification->event === 'CONFIRMED');
    Notification::assertNotSentTo($this->s->gestorUser, CollectionScheduleNotification::class);
});

test('R13: en la cadena el remitente es el Subgestor, nunca aparece el Gestor y el Gestor no recibe nada', function () {
    $gestorAdmin = actorWithSeededRoles(['ADMINISTRADOR'], $this->s->gestor->id);
    $route = $this->s->createRoute($this, $this->s->subgestorUser, $this->s->subgestorRoutePayload([
        $this->s->pickupPayload($this->s->requestC),
        $this->s->unloadPayload($this->s->plant1),
    ]));

    $this->s->confirmRoute($this, $this->s->subgestorUser, $route);

    Notification::assertSentTo($this->s->generatorCUser, CollectionScheduleNotification::class, function (CollectionScheduleNotification $notification) {
        $mail = (string) $notification->toMail($this->s->generatorCUser)->render();

        return $notification->details['carrier_name'] === $this->s->subgestor->legal_name
            && ! str_contains($mail, e($this->s->gestor->legal_name))
            && ! str_contains($mail, 'Planta Mosquera');
    });
    Notification::assertNotSentTo([$gestorAdmin, $this->s->gestorUser], CollectionScheduleNotification::class);
});

test('R13: reprogramar avisa solo a los afectados, con lo que cambió; reordenar sin cambios no envía correo', function () {
    $route = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
        $this->s->pickupPayload($this->s->requestA),
        $this->s->pickupPayload($this->s->requestB),
        $this->s->unloadPayload($this->s->plant1),
    ]));
    $route = $this->s->confirmRoute($this, $this->s->gestorUser, $route);
    Notification::fake();

    $stops = cnStops($route);
    [$stops[0], $stops[1]] = [$stops[1], $stops[0]];
    $this->actingAs($this->s->gestorUser)->putJson("/api/admin/collection-routes/{$route->id}", [...$this->s->routePayload($stops), 'expected_version' => $route->fresh()->version])
        ->assertOk()->assertJsonPath('notified_generators', []);
    Notification::assertNothingSent();

    $stops = cnStops($route);
    $indexA = collect($stops)->search(fn ($stop) => ($stop['service_request_id'] ?? null) === $this->s->requestA->id);
    $stops[$indexA]['pickup_window_start'] = now()->addDay()->setTime(15, 0)->toIso8601ZuluString();

    $this->actingAs($this->s->gestorUser)->putJson("/api/admin/collection-routes/{$route->id}", [...$this->s->routePayload($stops), 'expected_version' => $route->fresh()->version])
        ->assertOk()->assertJsonPath('notified_generators', [$this->s->generatorA->id]);

    Notification::assertSentTo($this->s->generatorAUser, CollectionScheduleNotification::class, fn ($notification) => $notification->event === 'UPDATED'
        && in_array('Fecha y hora de recolección', $notification->details['changes'], true));
    Notification::assertNotSentTo($this->s->generatorBUser, CollectionScheduleNotification::class);
});

test('R13: quitar una recolección de un Confirmado avisa a su Generador', function () {
    $route = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
        $this->s->pickupPayload($this->s->requestA),
        $this->s->pickupPayload($this->s->requestB),
        $this->s->unloadPayload($this->s->plant1),
    ]));
    $route = $this->s->confirmRoute($this, $this->s->gestorUser, $route);
    Notification::fake();

    $stops = collect(cnStops($route))->reject(fn ($stop) => ($stop['service_request_id'] ?? null) === $this->s->requestB->id)->values()->all();

    $this->actingAs($this->s->gestorUser)->putJson("/api/admin/collection-routes/{$route->id}", [...$this->s->routePayload($stops), 'expected_version' => $route->fresh()->version])
        ->assertOk()->assertJsonPath('notified_generators', [$this->s->generatorB->id]);

    Notification::assertSentTo($this->s->generatorBUser, CollectionScheduleNotification::class, fn ($notification) => $notification->event === 'REMOVED');
    Notification::assertNotSentTo($this->s->generatorAUser, CollectionScheduleNotification::class);
});

test('en Borrador no se envía ningún correo al editar', function () {
    $route = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([$this->s->pickupPayload($this->s->requestA)]));

    $this->actingAs($this->s->gestorUser)->putJson("/api/admin/collection-routes/{$route->id}", [...$this->s->routePayload([]), 'expected_version' => $route->version])->assertOk();

    Notification::assertNothingSent();
});
