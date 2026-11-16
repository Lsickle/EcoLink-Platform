<?php

use App\Models\PlantReceptionSchedule;
use App\Models\PlantReceptionScheduleNotificationRecipient;
use App\Models\TransportRoute;
use App\Models\TransportRouteStop;
use App\Models\TransportSchedule;
use App\Models\TransportStatus;
use App\Models\UnloadRequest;
use App\Models\UnloadRequestStatus;
use App\Models\User;
use App\Models\Vehicle;
use App\Notifications\CollectionScheduleNotification;
use App\Notifications\CrewAssignmentChangedNotification;
use App\Notifications\ReceptionScheduleNotification;
use App\Notifications\UnloadRequestResourcesChangedNotification;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Tests\Support\CollectionRouteScenario;

// Spec 016 (US5, T017, T018; decisión 4, aclaraciones 10 y 13; research R8;
// SC-004): avisos de la reasignación a Generadores, plantas y tripulación.

const RNT_REASON = 'Motivo interno del transportador';

function rntReassign($test, User $actor, TransportRoute $route, array $payload, ?int $version = null): TestResponse
{
    return $test->actingAs($actor)->postJson("/api/admin/collection-routes/{$route->id}/reassign", [
        'expected_version' => $version ?? $route->fresh()->version, ...$payload,
    ]);
}

function rntTransfer($test, User $actor, TransportRoute $source, TransportRoute $target, array $stopIds): TestResponse
{
    return $test->actingAs($actor)->postJson("/api/admin/collection-routes/{$source->id}/transfer-stops", [
        'expected_version' => $source->fresh()->version,
        'target_route_id' => $target->id,
        'target_expected_version' => $target->fresh()->version,
        'stop_ids' => $stopIds,
        'reason' => RNT_REASON,
    ]);
}

function rntPickup(TransportRoute $route, int $serviceRequestId): TransportRouteStop
{
    return TransportRouteStop::query()->where('transport_route_id', $route->id)
        ->whereHas('transportSchedule', fn ($query) => $query->where('waste_service_request_id', $serviceRequestId))->sole();
}

/** Todo el texto del correo, para comprobar que el motivo no viaja (aclaración 10). */
function rntMailText(MailMessage $mail): string
{
    return implode(' ', array_map(fn ($line) => (string) $line, [$mail->subject, ...$mail->introLines, ...$mail->outroLines]));
}

beforeEach(function () {
    Notification::fake();
    $this->s = CollectionRouteScenario::make($this);
    // Planta P1 = organización del Gestor: LOGÍSTICA (gestorUser), ADMINISTRADOR y OPERACIONES.
    $this->plantAdmin = actorWithSeededRoles(['ADMINISTRADOR'], $this->s->gestor->id);
    $this->plantOperations = actorWithSeededRoles(['OPERACIONES'], $this->s->gestor->id);

    $route = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
        $this->s->pickupPayload($this->s->requestA),
        $this->s->pickupPayload($this->s->requestB),
        $this->s->unloadPayload($this->s->plant1),
    ]));
    $this->route = $this->s->confirmRoute($this, $this->s->gestorUser, $route);
    $this->unloadRequest = UnloadRequest::query()->where('transport_route_id', $this->route->id)->where('is_active', true)->sole();
    $this->plantUsers = [$this->s->gestorUser, $this->plantAdmin, $this->plantOperations];
});

describe('reasignación (US1, US4)', function () {
    test('decisión 4: un cambio de conductor avisa a los Generadores, a la planta y a quien entra y sale; no al auxiliar que sigue', function () {
        rntReassign($this, $this->s->gestorUser, $this->route, ['transport_personnel_id' => $this->s->otherDriver->id, 'reason' => RNT_REASON])->assertOk();

        $driverName = $this->s->otherDriver->person->full_name;

        foreach ([$this->s->generatorAUser, $this->s->generatorBUser] as $generatorUser) {
            Notification::assertSentTo($generatorUser, CollectionScheduleNotification::class, function (CollectionScheduleNotification $notification) use ($driverName, $generatorUser) {
                return $notification->event === CollectionScheduleNotification::EVENT_REASSIGNED
                    && count($notification->details['services']) === 1
                    && $notification->details['services'][0]['changes'] === ['Conductor']
                    && $notification->details['services'][0]['driver'] === $driverName
                    && ! str_contains(json_encode($notification->details), RNT_REASON)
                    && ! str_contains(rntMailText($notification->toMail($generatorUser)), RNT_REASON);
            });
        }

        Notification::assertSentTo($this->plantUsers, UnloadRequestResourcesChangedNotification::class, function (UnloadRequestResourcesChangedNotification $notification) use ($driverName) {
            return $notification->event === UnloadRequestResourcesChangedNotification::EVENT_RESOURCES_CHANGED
                && $notification->details['unload_request_id'] === $this->unloadRequest->id
                && $notification->details['driver'] === $driverName
                && $notification->details['plate'] === $this->s->vehicle->plate_number
                && ! str_contains(json_encode($notification->details), RNT_REASON)
                && ! str_contains(rntMailText($notification->toMail($this->plantAdmin)), RNT_REASON);
        });
        Notification::assertNotSentTo([$this->s->generatorAUser, $this->s->driverUser], UnloadRequestResourcesChangedNotification::class);

        Notification::assertSentTo($this->s->otherDriverUser, CrewAssignmentChangedNotification::class, fn (CrewAssignmentChangedNotification $notification) => $notification->direction === CrewAssignmentChangedNotification::ENTERED
            && $notification->details['route_id'] === $this->route->id
            && $notification->details['capacity'] === 'CONDUCTOR'
            && $notification->details['plate'] === $this->s->vehicle->plate_number
            && ! str_contains(rntMailText($notification->toMail($this->s->otherDriverUser)), RNT_REASON));
        Notification::assertSentTo($this->s->driverUser, CrewAssignmentChangedNotification::class, fn (CrewAssignmentChangedNotification $notification) => $notification->direction === CrewAssignmentChangedNotification::LEFT
            && $notification->details['route_code'] === $this->route->route_code
            && ! str_contains(json_encode($notification->details), RNT_REASON));
        Notification::assertSentToTimes($this->s->driverUser, CrewAssignmentChangedNotification::class, 1);
        // Aclaración 29: el auxiliar que sigue recibe el aviso del cambio de compañero.
        Notification::assertSentToTimes($this->s->assistantUser, CrewAssignmentChangedNotification::class, 1);
        Notification::assertSentTo($this->s->assistantUser, CrewAssignmentChangedNotification::class, fn (CrewAssignmentChangedNotification $notification) => $notification->direction === CrewAssignmentChangedNotification::CHANGED
            && $notification->details['changes'] === ['Conductor']
            && $notification->details['driver'] === $driverName
            && ! str_contains(json_encode($notification->details), RNT_REASON)
            && ! str_contains(rntMailText($notification->toMail($this->s->assistantUser)), RNT_REASON));
    });

    test('aclaraciones 17 y 21: el autor del cambio también recibe su aviso y el del Generador lleva placa, conductor y auxiliar', function () {
        rntReassign($this, $this->s->gestorUser, $this->route, ['transport_personnel_id' => $this->s->otherDriver->id, 'reason' => RNT_REASON])->assertOk();

        // Aclaración 17: quien reasignó (LOGÍSTICA de la planta P1) está entre los destinatarios.
        Notification::assertSentTo($this->s->gestorUser, UnloadRequestResourcesChangedNotification::class);

        $assistantName = $this->s->assistant->person->full_name;
        Notification::assertSentTo($this->s->generatorAUser, CollectionScheduleNotification::class, fn (CollectionScheduleNotification $notification) => $notification->event === 'REASSIGNED'
            && $notification->details['services'][0]['plate'] === $this->s->vehicle->plate_number
            && $notification->details['services'][0]['driver'] === $this->s->otherDriver->person->full_name
            && $notification->details['services'][0]['assistant'] === $assistantName
            && str_contains(rntMailText($notification->toMail($this->s->generatorAUser)).' '.json_encode($notification->toMail($this->s->generatorAUser)->toArray()), $assistantName));
    });

    test('decisión 4 y aclaración 29: un cambio de vehículo lleva la placa nueva y la tripulación que sigue recibe el aviso del cambio', function () {
        $replacement = Vehicle::factory()->create(['organization_id' => $this->s->gestor->id, 'max_load_capacity' => 5000, 'capacity_unit' => 'KG']);

        rntReassign($this, $this->s->gestorUser, $this->route, ['vehicle_id' => $replacement->id, 'reason' => RNT_REASON])->assertOk();

        Notification::assertSentTo($this->s->generatorAUser, CollectionScheduleNotification::class, fn ($notification) => $notification->event === 'REASSIGNED'
            && $notification->details['services'][0]['changes'] === ['Vehículo']
            && $notification->details['services'][0]['plate'] === $replacement->plate_number);
        Notification::assertSentTo($this->plantUsers, UnloadRequestResourcesChangedNotification::class, fn ($notification) => $notification->details['plate'] === $replacement->plate_number);

        foreach ([$this->s->driverUser, $this->s->assistantUser] as $crewUser) {
            Notification::assertSentToTimes($crewUser, CrewAssignmentChangedNotification::class, 1);
            Notification::assertSentTo($crewUser, CrewAssignmentChangedNotification::class, function (CrewAssignmentChangedNotification $notification) use ($crewUser, $replacement) {
                $text = rntMailText($notification->toMail($crewUser));

                return $notification->direction === CrewAssignmentChangedNotification::CHANGED
                    && $notification->details['changes'] === ['Vehículo']
                    && $notification->details['plate'] === $replacement->plate_number
                    && str_contains($text, $replacement->plate_number)
                    && ! str_contains($text, RNT_REASON)
                    && ! str_contains(json_encode($notification->details), RNT_REASON);
            });
        }
    });

    test('decisión 4 y aclaración 19 (M3): quitar el auxiliar le avisa que sale, sin el motivo', function () {
        rntReassign($this, $this->s->gestorUser, $this->route, ['assistant_personnel_id' => null, 'reason' => RNT_REASON])->assertOk();

        Notification::assertSentTo($this->s->assistantUser, CrewAssignmentChangedNotification::class, fn ($notification) => $notification->direction === 'LEFT'
            && $notification->details['capacity'] === 'AUXILIAR'
            && ! array_key_exists('reason', $notification->details)
            && ! str_contains(json_encode($notification->details), RNT_REASON)
            && ! str_contains(rntMailText($notification->toMail($this->s->assistantUser)), RNT_REASON));
        // Ajuste de la prueba en navegador: "Sin auxiliar" en vez de solo "Auxiliar".
        Notification::assertSentTo($this->s->generatorAUser, CollectionScheduleNotification::class, fn ($notification) => $notification->event === 'REASSIGNED'
            && $notification->details['services'][0]['changes'] === ['Sin auxiliar']
            && $notification->details['services'][0]['assistant'] === null
            && str_contains(rntMailText($notification->toMail($this->s->generatorAUser)), 'Sin auxiliar'));
        // Aclaración 29: el conductor que sigue sabe que quedó sin auxiliar.
        Notification::assertSentTo($this->s->driverUser, CrewAssignmentChangedNotification::class, fn (CrewAssignmentChangedNotification $notification) => $notification->direction === CrewAssignmentChangedNotification::CHANGED
            && $notification->details['changes'] === ['Sin auxiliar']
            && str_contains(rntMailText($notification->toMail($this->s->driverUser)), 'Sin auxiliar')
            && ! str_contains(rntMailText($notification->toMail($this->s->driverUser)), RNT_REASON));
    });

    test('aclaración 27 (ajuste del correo LEFT): quien sale sin nada propio no lee que conserva solo lectura', function () {
        rntReassign($this, $this->s->gestorUser, $this->route, ['transport_personnel_id' => $this->s->otherDriver->id, 'reason' => RNT_REASON])->assertOk();

        Notification::assertSentTo($this->s->driverUser, CrewAssignmentChangedNotification::class, fn (CrewAssignmentChangedNotification $notification) => $notification->direction === CrewAssignmentChangedNotification::LEFT
            && $notification->details['keeps_read_only'] === false
            && ! str_contains(rntMailText($notification->toMail($this->s->driverUser)), 'solo lectura'));
    });

    test('aclaración 27 (ajuste del correo LEFT): si conserva acceso, el correo lo dice', function () {
        $notification = new CrewAssignmentChangedNotification(CrewAssignmentChangedNotification::LEFT, [
            'route_id' => 1, 'route_code' => 'R-1', 'date' => null, 'plate' => null, 'capacity' => 'CONDUCTOR', 'keeps_read_only' => true,
        ]);

        expect(rntMailText($notification->toMail($this->s->driverUser)))->toContain('Conserva en solo lectura lo que ejecutó');
    });

    test('aclaración 28: un solo correo por Generador con la lista de sus servicios afectados', function () {
        // Dos solicitudes del Generador A en el mismo recorrido.
        $requestA2 = $this->s->approvedRequest($this->s->generatorA, $this->s->branchA, 'DIRECT', [['KG', 20]]);
        $requestA3 = $this->s->approvedRequest($this->s->generatorA, $this->s->branchA, 'DIRECT', [['KG', 25]]);
        $route = $this->s->confirmRoute($this, $this->s->gestorUser, $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
            $this->s->pickupPayload($requestA2),
            $this->s->pickupPayload($requestA3),
            $this->s->unloadPayload($this->s->plant1),
        ], ['vehicle_id' => Vehicle::factory()->create(['organization_id' => $this->s->gestor->id, 'branch_id' => $this->s->base->id, 'max_load_capacity' => 5000, 'capacity_unit' => 'KG', 'max_volume_m3' => 50])->id, 'transport_personnel_id' => $this->s->otherDriver->id, 'assistant_personnel_id' => null, 'departure_at' => now()->addDays(5)->setTime(9, 0)->toIso8601ZuluString()])));
        Notification::fake();

        rntReassign($this, $this->s->gestorUser, $route, ['transport_personnel_id' => $this->s->driver->id, 'reason' => RNT_REASON])->assertOk();

        Notification::assertSentToTimes($this->s->generatorAUser, CollectionScheduleNotification::class, 1);
        Notification::assertSentTo($this->s->generatorAUser, CollectionScheduleNotification::class, function (CollectionScheduleNotification $notification) use ($requestA2, $requestA3) {
            $text = rntMailText($notification->toMail($this->s->generatorAUser));

            return $notification->event === 'REASSIGNED'
                && collect($notification->details['services'])->pluck('service_request_id')->sort()->values()->all() === collect([$requestA2->id, $requestA3->id])->sort()->values()->all()
                && str_contains($text, $requestA2->request_code)
                && str_contains($text, $requestA3->request_code)
                && ! str_contains($text, RNT_REASON);
        });
    });

    test('ajuste del correo a la planta: el texto sigue el estado real de la aprobación y de la cita', function (string $status, bool $withAppointment, string $expected, array $absent) {
        $unloadRequest = UnloadRequest::query()->find($this->unloadRequest->id);
        $unloadRequest->forceFill(['unload_request_status_id' => UnloadRequestStatus::query()->where('code', $status)->value('id')])->save();

        if ($withAppointment) {
            PlantReceptionSchedule::factory()->scheduled()->create([
                'tenant_organization_id' => $this->s->gestor->id, 'unload_request_id' => $unloadRequest->id, 'receiving_branch_id' => $this->s->plant1->id,
            ]);
        }

        rntReassign($this, $this->s->gestorUser, $this->route, ['transport_personnel_id' => $this->s->otherDriver->id, 'reason' => RNT_REASON])->assertOk();

        Notification::assertSentTo($this->plantAdmin, UnloadRequestResourcesChangedNotification::class, function (UnloadRequestResourcesChangedNotification $notification) use ($expected, $absent) {
            $text = rntMailText($notification->toMail($this->plantAdmin));

            return str_contains($text, $expected)
                && collect($absent)->every(fn (string $phrase) => ! str_contains($text, $phrase));
        });
    })->with([
        'aprobada con cita' => ['APPROVED', true, 'La aprobación y la cita de recepción siguen vigentes.', []],
        'aprobada sin cita' => ['APPROVED', false, 'La aprobación sigue vigente. La solicitud aún no tiene cita de recepción.', ['cita de recepción siguen vigentes']],
        'pendiente sin cita' => ['SUBMITTED', false, 'La solicitud sigue pendiente de aprobación.', ['La aprobación', 'cita de recepción siguen vigentes']],
    ]);

    test('R8: solo los Generadores de las programaciones no finalizadas del recorrido', function () {
        $scheduleA = rntPickup($this->route, $this->s->requestA->id)->transportSchedule;
        $scheduleA->forceFill(['transport_status_id' => TransportStatus::query()->where('code', 'FIN')->value('id')])->save();

        rntReassign($this, $this->s->gestorUser, $this->route, ['transport_personnel_id' => $this->s->otherDriver->id])->assertOk();

        Notification::assertSentTo($this->s->generatorBUser, CollectionScheduleNotification::class, fn ($notification) => $notification->event === 'REASSIGNED');
        Notification::assertNotSentTo($this->s->generatorAUser, CollectionScheduleNotification::class, fn ($notification) => $notification->event === 'REASSIGNED');
    });

    test('R8: los avisos salen después del commit; si la reasignación falla (422 o 409), no sale ninguno', function () {
        rntReassign($this, $this->s->gestorUser, $this->route, [])->assertUnprocessable();
        rntReassign($this, $this->s->gestorUser, $this->route, ['transport_personnel_id' => $this->s->otherDriver->id], $this->route->fresh()->version - 1)->assertStatus(409);

        Notification::assertNotSentTo($this->s->generatorAUser, CollectionScheduleNotification::class, fn ($notification) => $notification->event === 'REASSIGNED');
        Notification::assertNothingSentTo($this->s->otherDriverUser);
        Notification::assertNothingSentTo($this->s->driverUser);
        Notification::assertNotSentTo($this->plantUsers, UnloadRequestResourcesChangedNotification::class);
    });

    test('R8: los tres avisos van en cola y después del commit', function () {
        $notifications = [
            new CollectionScheduleNotification(CollectionScheduleNotification::EVENT_REASSIGNED, ['carrier_name' => '', 'services' => [], 'reception_cancelled' => false]),
            new UnloadRequestResourcesChangedNotification(UnloadRequestResourcesChangedNotification::EVENT_CANCELLED, ['unload_request_id' => 1, 'request_number' => 'X', 'plate' => null, 'driver' => null, 'assistant' => null]),
            new CrewAssignmentChangedNotification(CrewAssignmentChangedNotification::ENTERED, ['route_id' => 1, 'route_code' => 'X', 'date' => null, 'plate' => null, 'capacity' => 'CONDUCTOR']),
        ];

        foreach ($notifications as $notification) {
            expect($notification)->toBeInstanceOf(ShouldQueue::class)
                ->and($notification->afterCommit)->toBeTrue();
        }
    });
});

describe('traspaso (US2)', function () {
    beforeEach(function () {
        $this->requestD = $this->s->approvedRequest($this->s->generatorB, $this->s->branchB, 'DIRECT', [['KG', 50]]);
        $this->replacement = Vehicle::factory()->create(['organization_id' => $this->s->gestor->id, 'branch_id' => $this->s->base->id, 'max_load_capacity' => 5000, 'capacity_unit' => 'KG', 'max_volume_m3' => 50]);
        $this->departure = now()->addDays(2)->setTime(9, 0);
        $this->target = $this->s->confirmRoute($this, $this->s->gestorUser, $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
            $this->s->pickupPayload($this->requestD),
            $this->s->unloadPayload($this->s->plant1),
        ], [
            'vehicle_id' => $this->replacement->id,
            'transport_personnel_id' => $this->s->otherDriver->id,
            'assistant_personnel_id' => null,
            'departure_at' => $this->departure->toIso8601ZuluString(),
        ])));
        $this->targetUnloadRequest = UnloadRequest::query()->where('transport_route_id', $this->target->id)->where('is_active', true)->sole();
        // Los avisos de la confirmación no cuentan.
        Notification::fake();
    });

    test('decisión 4: el Generador de la programación movida recibe el recorrido y la fecha nuevos; los demás, nada', function () {
        $stopA = rntPickup($this->route, $this->s->requestA->id);

        rntTransfer($this, $this->s->gestorUser, $this->route, $this->target, [$stopA->id])->assertOk();

        $expectedDate = Carbon::parse($this->departure)->setTimezone('America/Bogota')->locale('es')->isoFormat('dddd D [de] MMMM [de] YYYY');

        Notification::assertSentTo($this->s->generatorAUser, CollectionScheduleNotification::class, function (CollectionScheduleNotification $notification) use ($expectedDate) {
            $service = $notification->details['services'][0];

            return $notification->event === 'REASSIGNED'
                && in_array('Recorrido', $service['changes'], true)
                && in_array('Fecha y hora de recolección', $service['changes'], true)
                && in_array('Vehículo', $service['changes'], true)
                && in_array('Sin auxiliar', $service['changes'], true)
                && in_array('Conductor', $service['changes'], true)
                && $service['date'] === $expectedDate
                && $service['plate'] === $this->replacement->plate_number
                && $notification->details['reception_cancelled'] === false
                && ! str_contains(json_encode($notification->details), RNT_REASON)
                && ! str_contains(rntMailText($notification->toMail($this->s->generatorAUser)), RNT_REASON);
        });
        Notification::assertNotSentTo($this->s->generatorBUser, CollectionScheduleNotification::class);
        // Un traspaso no cambia la tripulación de ningún recorrido.
        Notification::assertNotSentTo([$this->s->driverUser, $this->s->otherDriverUser, $this->s->assistantUser], CrewAssignmentChangedNotification::class);
    });

    test('aclaración 16 (T020): con destino Borrador el Generador no recibe REASSIGNED; al confirmarse el destino recibe el aviso normal de confirmación', function () {
        $draft = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
            $this->s->unloadPayload($this->s->plant1),
        ], [
            'vehicle_id' => $this->replacement->id,
            'transport_personnel_id' => $this->s->otherDriver->id,
            'assistant_personnel_id' => null,
            'departure_at' => $this->departure->toIso8601ZuluString(),
        ]));
        $stopA = rntPickup($this->route, $this->s->requestA->id);

        rntTransfer($this, $this->s->gestorUser, $this->route, $draft, [$stopA->id])->assertOk();

        Notification::assertNotSentTo($this->s->generatorAUser, CollectionScheduleNotification::class);
        // La planta del origen sí sabe que su UR perdió líneas (reglas actuales).
        Notification::assertSentTo($this->plantUsers, UnloadRequestResourcesChangedNotification::class, fn ($notification) => $notification->event === UnloadRequestResourcesChangedNotification::EVENT_LINES_REMOVED);

        $this->s->confirmRoute($this, $this->s->gestorUser, $draft->fresh());

        Notification::assertSentTo($this->s->generatorAUser, CollectionScheduleNotification::class, fn (CollectionScheduleNotification $notification) => $notification->event === CollectionScheduleNotification::EVENT_CONFIRMED
            && $notification->details['service_request_id'] === $this->s->requestA->id
            && $notification->details['plate'] === $this->replacement->plate_number);
        Notification::assertNotSentTo($this->s->generatorAUser, CollectionScheduleNotification::class, fn ($notification) => $notification->event === CollectionScheduleNotification::EVENT_REASSIGNED);
    });

    test('decisión 4: la planta sabe qué UR perdió líneas y cuál las recibió', function () {
        $stopA = rntPickup($this->route, $this->s->requestA->id);

        rntTransfer($this, $this->s->gestorUser, $this->route, $this->target, [$stopA->id])->assertOk();

        Notification::assertSentTo($this->plantUsers, UnloadRequestResourcesChangedNotification::class, fn ($notification) => $notification->event === UnloadRequestResourcesChangedNotification::EVENT_LINES_REMOVED
            && $notification->details['unload_request_id'] === $this->unloadRequest->id);
        Notification::assertSentTo($this->plantUsers, UnloadRequestResourcesChangedNotification::class, fn ($notification) => $notification->event === UnloadRequestResourcesChangedNotification::EVENT_LINES_ADDED
            && $notification->details['unload_request_id'] === $this->targetUnloadRequest->id
            && ! str_contains(rntMailText($notification->toMail($this->plantAdmin)), RNT_REASON));
        Notification::assertNotSentTo($this->plantUsers, UnloadRequestResourcesChangedNotification::class, fn ($notification) => $notification->event === UnloadRequestResourcesChangedNotification::EVENT_CANCELLED);
    });

    test('aclaración 13: la UR del origen que queda vacía se cancela y la planta recibe el aviso', function () {
        $stopA = rntPickup($this->route, $this->s->requestA->id);
        $stopB = rntPickup($this->route, $this->s->requestB->id);

        rntTransfer($this, $this->s->gestorUser, $this->route, $this->target, [$stopA->id, $stopB->id])->assertOk();

        expect($this->unloadRequest->fresh()->unloadRequestStatus->code)->toBe('CANCELLED');
        Notification::assertSentTo($this->plantUsers, UnloadRequestResourcesChangedNotification::class, fn ($notification) => $notification->event === UnloadRequestResourcesChangedNotification::EVENT_CANCELLED
            && $notification->details['unload_request_id'] === $this->unloadRequest->id
            // Sin cita previa, no se habla de una cita liberada.
            && ! str_contains(rntMailText($notification->toMail($this->plantAdmin)), 'cita de recepción'));
        // La cancelada no recibe además "perdió líneas".
        Notification::assertNotSentTo($this->plantUsers, UnloadRequestResourcesChangedNotification::class, fn ($notification) => $notification->event === UnloadRequestResourcesChangedNotification::EVENT_LINES_REMOVED);
        Notification::assertSentTo($this->s->generatorBUser, CollectionScheduleNotification::class, fn ($notification) => $notification->event === 'REASSIGNED');
    });

    test('aclaración 28: un traspaso de dos servicios del mismo Generador envía un solo correo con ambos', function () {
        $requestA2 = $this->s->approvedRequest($this->s->generatorA, $this->s->branchA, 'DIRECT', [['KG', 20]]);
        $requestA3 = $this->s->approvedRequest($this->s->generatorA, $this->s->branchA, 'DIRECT', [['KG', 25]]);
        $source = $this->s->confirmRoute($this, $this->s->gestorUser, $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
            $this->s->pickupPayload($requestA2),
            $this->s->pickupPayload($requestA3),
            $this->s->unloadPayload($this->s->plant1),
        ], ['departure_at' => now()->addDays(6)->setTime(9, 0)->toIso8601ZuluString()])));
        Notification::fake();

        rntTransfer($this, $this->s->gestorUser, $source, $this->target, [rntPickup($source, $requestA2->id)->id, rntPickup($source, $requestA3->id)->id])->assertOk();

        Notification::assertSentToTimes($this->s->generatorAUser, CollectionScheduleNotification::class, 1);
        Notification::assertSentTo($this->s->generatorAUser, CollectionScheduleNotification::class, function (CollectionScheduleNotification $notification) use ($requestA2, $requestA3) {
            $text = rntMailText($notification->toMail($this->s->generatorAUser));

            return $notification->event === 'REASSIGNED'
                && count($notification->details['services']) === 2
                && str_contains($text, $requestA2->request_code)
                && str_contains($text, $requestA3->request_code);
        });
    });

    test('aclaración 28: la cita cancelada por quedar vacía la solicitud va en el mismo correo del Generador, sin el aviso aparte de la cita', function () {
        $approved = UnloadRequest::query()->find($this->unloadRequest->id);
        $approved->forceFill(['unload_request_status_id' => UnloadRequestStatus::query()->where('code', 'APPROVED')->value('id'), 'decided_by' => $approved->created_by, 'decided_at' => now()])->save();
        $appointment = PlantReceptionSchedule::factory()->scheduled()->create([
            'tenant_organization_id' => $this->s->gestor->id, 'unload_request_id' => $approved->id, 'receiving_branch_id' => $this->s->plant1->id,
        ]);

        rntTransfer($this, $this->s->gestorUser, $this->route, $this->target, [rntPickup($this->route, $this->s->requestA->id)->id, rntPickup($this->route, $this->s->requestB->id)->id])->assertOk();

        expect($appointment->fresh()->is_active)->toBeFalse();

        foreach ([$this->s->generatorAUser, $this->s->generatorBUser] as $generatorUser) {
            Notification::assertSentToTimes($generatorUser, CollectionScheduleNotification::class, 1);
            Notification::assertSentTo($generatorUser, CollectionScheduleNotification::class, fn (CollectionScheduleNotification $notification) => $notification->event === 'REASSIGNED'
                && $notification->details['reception_cancelled'] === true
                && str_contains(rntMailText($notification->toMail($generatorUser)), 'cita de recepción'));
        }

        // El correo "Cita de recepción cancelada" no sale a los Generadores ya avisados.
        $generatorEmails = array_map('mb_strtolower', [$this->s->generatorAUser->email, $this->s->generatorBUser->email]);
        $recipientEmails = PlantReceptionScheduleNotificationRecipient::query()
            ->whereHas('notification', fn ($query) => $query->where('plant_reception_schedule_id', $appointment->id))
            ->pluck('email')->map(fn ($email) => mb_strtolower($email))->all();
        expect(array_intersect($recipientEmails, $generatorEmails))->toBe([]);
        Notification::assertSentOnDemandTimes(ReceptionScheduleNotification::class, count($recipientEmails));

        // La planta sí sabe que la cita quedó liberada.
        Notification::assertSentTo($this->plantUsers, UnloadRequestResourcesChangedNotification::class, fn (UnloadRequestResourcesChangedNotification $notification) => $notification->event === UnloadRequestResourcesChangedNotification::EVENT_CANCELLED
            && str_contains(rntMailText($notification->toMail($this->plantAdmin)), 'cita de recepción quedó liberada'));
    });

    test('aclaración 28: con destino Borrador (sin REASSIGNED, aclaración 16) el Generador sí recibe el aviso normal de la cita cancelada', function () {
        $approved = UnloadRequest::query()->find($this->unloadRequest->id);
        $approved->forceFill(['unload_request_status_id' => UnloadRequestStatus::query()->where('code', 'APPROVED')->value('id'), 'decided_by' => $approved->created_by, 'decided_at' => now()])->save();
        $appointment = PlantReceptionSchedule::factory()->scheduled()->create([
            'tenant_organization_id' => $this->s->gestor->id, 'unload_request_id' => $approved->id, 'receiving_branch_id' => $this->s->plant1->id,
        ]);
        $draft = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([$this->s->unloadPayload($this->s->plant1)], [
            'vehicle_id' => $this->replacement->id, 'transport_personnel_id' => $this->s->otherDriver->id, 'assistant_personnel_id' => null,
            'departure_at' => $this->departure->toIso8601ZuluString(),
        ]));

        rntTransfer($this, $this->s->gestorUser, $this->route, $draft, [rntPickup($this->route, $this->s->requestA->id)->id, rntPickup($this->route, $this->s->requestB->id)->id])->assertOk();

        Notification::assertNotSentTo($this->s->generatorAUser, CollectionScheduleNotification::class);
        $recipientEmails = PlantReceptionScheduleNotificationRecipient::query()
            ->whereHas('notification', fn ($query) => $query->where('plant_reception_schedule_id', $appointment->id))
            ->pluck('email')->map(fn ($email) => mb_strtolower($email))->all();
        expect($recipientEmails)->toContain(mb_strtolower($this->s->generatorAUser->email));
    });

    test('R8: un traspaso que falla no avisa', function () {
        $stopA = rntPickup($this->route, $this->s->requestA->id);
        $this->actingAs($this->s->gestorUser)->postJson("/api/admin/collection-routes/{$this->route->id}/transfer-stops", [
            'expected_version' => $this->route->fresh()->version - 1,
            'target_route_id' => $this->target->id,
            'target_expected_version' => $this->target->fresh()->version,
            'stop_ids' => [$stopA->id],
            'reason' => RNT_REASON,
        ])->assertStatus(409);

        Notification::assertNothingSent();
        expect(TransportSchedule::query()->find($stopA->transport_schedule_id)->transportStatus->code)->toBe('CONF');
    });
});
