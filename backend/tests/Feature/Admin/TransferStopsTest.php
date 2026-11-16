<?php

use App\Models\Branch;
use App\Models\BusinessRole;
use App\Models\GestorCarrierAuthorization;
use App\Models\ManifestLoad;
use App\Models\OrganizationBusinessRole;
use App\Models\PlantReceptionSchedule;
use App\Models\SecurityLog;
use App\Models\TransportPersonnel;
use App\Models\TransportRoute;
use App\Models\TransportRouteStop;
use App\Models\TransportSchedule;
use App\Models\TransportStatus;
use App\Models\UnloadReception;
use App\Models\UnloadReceptionGroup;
use App\Models\UnloadReceptionGroupItem;
use App\Models\UnloadRequest;
use App\Models\UnloadRequestStatus;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\WorkflowTransition;
use App\Services\TransportScheduleWorkflowService;
use App\Services\UnloadRequestAutomationService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Tests\Support\CollectionRouteScenario;

// Spec 016 (US2, T013; decisión 1, aclaraciones 6 y 8; FR-004, FR-012b;
// research R3, R4, R9; contracts "POST /collection-routes/{route}/transfer-stops").

function tstTransfer($test, User $actor, TransportRoute $source, TransportRoute $target, array $stopIds, array $overrides = []): TestResponse
{
    return $test->actingAs($actor)->postJson("/api/admin/collection-routes/{$source->id}/transfer-stops", array_replace([
        'expected_version' => $source->fresh()->version,
        'target_route_id' => $target->id,
        'target_expected_version' => $target->fresh()->version,
        'stop_ids' => $stopIds,
        'reason' => 'Vehículo sin cupo',
    ], $overrides));
}

/** Paradas del recorrido en orden, como [tipo, id]. */
function tstStops(TransportRoute $route): array
{
    return TransportRouteStop::query()->where('transport_route_id', $route->id)->orderBy('stop_sequence')->get()
        ->map(fn (TransportRouteStop $stop) => [$stop->stop_type, $stop->id, $stop->stop_sequence])->all();
}

function tstPickup(TransportRoute $route, int $serviceRequestId): TransportRouteStop
{
    return TransportRouteStop::query()->where('transport_route_id', $route->id)
        ->whereHas('transportSchedule', fn ($query) => $query->where('waste_service_request_id', $serviceRequestId))->sole();
}

function tstUnloads(TransportRoute $route)
{
    return TransportRouteStop::query()->where('transport_route_id', $route->id)->where('stop_type', 'UNLOAD')->orderBy('stop_sequence')->get();
}

function tstForceUnloadStatus(UnloadRequest $unloadRequest, string $code): UnloadRequest
{
    $unloadRequest->forceFill([
        'unload_request_status_id' => UnloadRequestStatus::query()->where('code', $code)->value('id'),
        'decided_by' => $unloadRequest->created_by,
        'decided_at' => now(),
    ])->save();

    return $unloadRequest->fresh();
}

function tstForceRouteStatus(TransportRoute $route, string $code): TransportRoute
{
    $route->forceFill(['transport_status_id' => TransportStatus::query()->where('code', $code)->value('id')])->save();

    return $route->fresh();
}

function tstStart($test, User $actor, TransportRoute $route): TransportRoute
{
    $test->actingAs($actor)->postJson("/api/admin/collection-routes/{$route->id}/start", ['expected_version' => $route->fresh()->version])->assertOk();

    return $route->fresh();
}

beforeEach(function () {
    Notification::fake();
    $this->s = CollectionRouteScenario::make($this);
    $this->requestD = $this->s->approvedRequest($this->s->generatorB, $this->s->branchB, 'DIRECT', [['KG', 50]]);
    $this->replacement = Vehicle::factory()->create(['organization_id' => $this->s->gestor->id, 'branch_id' => $this->s->base->id, 'max_load_capacity' => 5000, 'capacity_unit' => 'KG', 'max_volume_m3' => 50]);

    // Origen Confirmado: A, B y descargue en P1.
    $source = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
        $this->s->pickupPayload($this->s->requestA),
        $this->s->pickupPayload($this->s->requestB),
        $this->s->unloadPayload($this->s->plant1),
    ]));
    $this->source = $this->s->confirmRoute($this, $this->s->gestorUser, $source);
    $this->sourceUnloadRequest = UnloadRequest::query()->where('transport_route_id', $this->source->id)->where('is_active', true)->sole();

    // Destino: otro vehículo, otro conductor, otro día.
    $this->targetPayload = fn (array $stops) => $this->s->routePayload($stops, [
        'vehicle_id' => $this->replacement->id,
        'transport_personnel_id' => $this->s->otherDriver->id,
        'assistant_personnel_id' => null,
        'departure_at' => now()->addDays(2)->setTime(9, 0)->toIso8601ZuluString(),
    ]);
});

describe('de Confirmado a Borrador o Confirmado (R4)', function () {
    test('R4: de CONF a BOR sale del origen y entra al destino con su descargue, renumera, recalcula y copia los recursos', function () {
        $target = $this->s->createRoute($this, $this->s->gestorUser, ($this->targetPayload)([
            $this->s->pickupPayload($this->requestD),
            $this->s->unloadPayload($this->s->plant1),
        ]));
        $approved = tstForceUnloadStatus($this->sourceUnloadRequest, 'APPROVED');
        $stopA = tstPickup($this->source, $this->s->requestA->id);
        $stopB = tstPickup($this->source, $this->s->requestB->id);
        $stopD = tstPickup($target, $this->requestD->id);
        [$sourceVersion, $targetVersion] = [$this->source->fresh()->version, $target->fresh()->version];
        $scheduleA = $stopA->transportSchedule;

        $response = tstTransfer($this, $this->s->gestorUser, $this->source, $target, [$stopA->id])
            ->assertOk()
            ->assertJsonPath('source_route.id', $this->source->id)
            ->assertJsonPath('target_route.id', $target->id);
        expect($response->json('warnings'))->toBeArray();

        // La fila se mueve (mismo id), no se recrea.
        $moved = TransportRouteStop::query()->find($stopA->id);
        $targetUnload = tstUnloads($target)->sole();
        expect($moved->transport_route_id)->toBe($target->id)
            ->and($moved->transport_schedule_id)->toBe($scheduleA->id)
            ->and($moved->unload_stop_id)->toBe($targetUnload->id)
            ->and(collect(tstStops($target))->map(fn ($stop) => [$stop[1], $stop[2]])->all())->toBe([[$stopD->id, 1], [$stopA->id, 2], [$targetUnload->id, 3]])
            ->and(collect(tstStops($this->source))->map(fn ($stop) => $stop[2])->all())->toBe([1, 2])
            ->and(tstStops($this->source)[0][1])->toBe($stopB->id);

        // Totales y versiones de los dos.
        $freshSource = $this->source->fresh();
        $freshTarget = $target->fresh();
        expect($freshSource->pickup_count)->toBe(1)
            ->and($freshTarget->pickup_count)->toBe(2)
            ->and($freshSource->version)->toBe($sourceVersion + 1)
            ->and($freshTarget->version)->toBe($targetVersion + 1)
            ->and($freshSource->statusCode())->toBe('CONF');

        // La programación toma los recursos y el estado del destino.
        $scheduleA = $scheduleA->fresh();
        expect($scheduleA->vehicle_id)->toBe($this->replacement->id)
            ->and($scheduleA->transport_personnel_id)->toBe($this->s->otherDriver->id)
            ->and($scheduleA->assistant_personnel_id)->toBeNull()
            ->and($scheduleA->transportStatus->code)->toBe('BOR')
            ->and($scheduleA->destination_branch_id)->toBe($this->s->plant1->id)
            ->and($scheduleA->scheduled_pickup_at->toJSON())->toBe($freshTarget->departure_at->toJSON());

        // Aclaración 8: la UR del origen pierde las líneas sin perder la aprobación.
        $approved = $approved->fresh();
        $scheduleItemIds = $scheduleA->items()->pluck('id')->all();
        expect($approved->unloadRequestStatus->code)->toBe('APPROVED')
            ->and($approved->decided_at)->not->toBeNull()
            ->and($approved->items()->whereIn('transport_schedule_item_id', $scheduleItemIds)->where('is_active', true)->count())->toBe(0)
            ->and($approved->items()->whereNotIn('transport_schedule_item_id', $scheduleItemIds)->where('is_active', true)->count())->toBeGreaterThan(0)
            // Un Borrador no tiene UR: se crean al confirmarlo.
            ->and(UnloadRequest::query()->where('transport_route_id', $target->id)->count())->toBe(0);

        // R9: evento de seguridad con origen, destino, paradas y motivo.
        $log = SecurityLog::query()->where('event_type', 'COLLECTION_ROUTE_STOPS_TRANSFERRED')->sole();
        expect($log->user_id)->toBe($this->s->gestorUser->id)
            ->and($log->metadata['source_route_id'])->toBe($this->source->id)
            ->and($log->metadata['target_route_id'])->toBe($target->id)
            ->and($log->metadata['stop_ids'])->toBe([$stopA->id])
            ->and($log->metadata['reason'])->toBe('Vehículo sin cupo');
    });

    test('R4 y aclaración 8: de CONF a CONF agrega las líneas a la UR aprobada del destino sin anular la aprobación', function () {
        $target = $this->s->confirmRoute($this, $this->s->gestorUser, $this->s->createRoute($this, $this->s->gestorUser, ($this->targetPayload)([
            $this->s->pickupPayload($this->requestD),
            $this->s->unloadPayload($this->s->plant1),
        ])));
        $targetUnloadRequest = tstForceUnloadStatus(UnloadRequest::query()->where('transport_route_id', $target->id)->where('is_active', true)->sole(), 'APPROVED');
        $stopA = tstPickup($this->source, $this->s->requestA->id);

        tstTransfer($this, $this->s->gestorUser, $this->source, $target, [$stopA->id])->assertOk();

        $scheduleA = $stopA->transportSchedule->fresh();
        $fresh = $targetUnloadRequest->fresh();
        expect($scheduleA->transportStatus->code)->toBe('CONF')
            ->and($fresh->unloadRequestStatus->code)->toBe('APPROVED')
            ->and($fresh->decided_at)->not->toBeNull()
            ->and($fresh->items()->where('is_active', true)->whereIn('transport_schedule_item_id', $scheduleA->items()->pluck('id'))->count())->toBe($scheduleA->items()->count())
            ->and($this->sourceUnloadRequest->fresh()->items()->where('is_active', true)->whereIn('transport_schedule_item_id', $scheduleA->items()->pluck('id'))->count())->toBe(0)
            ->and(TransportRouteStop::query()->find($stopA->id)->unload_stop_id)->toBe(tstUnloads($target)->sole()->id);
    });

    test('R4: si el destino Confirmado no tiene UR vigente para la planta, se crea', function () {
        $target = $this->s->confirmRoute($this, $this->s->gestorUser, $this->s->createRoute($this, $this->s->gestorUser, ($this->targetPayload)([
            $this->s->pickupPayload($this->requestD),
            $this->s->unloadPayload($this->s->plant1),
        ])));
        UnloadRequest::query()->where('transport_route_id', $target->id)->update([
            'is_active' => false, 'unload_request_status_id' => UnloadRequestStatus::query()->where('code', 'CANCELLED')->value('id'),
        ]);
        $stopA = tstPickup($this->source, $this->s->requestA->id);

        tstTransfer($this, $this->s->gestorUser, $this->source, $target, [$stopA->id])->assertOk();

        $created = UnloadRequest::query()->where('transport_route_id', $target->id)->where('is_active', true)->sole();
        expect($created->receiving_branch_id)->toBe($this->s->plant1->id)
            ->and($created->vehicle_id)->toBe($this->replacement->id)
            ->and($created->items()->where('is_active', true)->pluck('transport_schedule_item_id')->sort()->values()->all())
            ->toBe($stopA->transportSchedule->items()->pluck('id')->sort()->values()->all())
            ->and(tstUnloads($target)->sole()->unload_request_id)->toBe($created->id);
    });

    test('aclaración 22: con la UR Rechazada en un destino Confirmado, abre otra; la sincronización del recorrido elige la abierta', function () {
        $target = $this->s->confirmRoute($this, $this->s->gestorUser, $this->s->createRoute($this, $this->s->gestorUser, ($this->targetPayload)([
            $this->s->pickupPayload($this->requestD),
            $this->s->unloadPayload($this->s->plant1),
        ])));
        $rejected = tstForceUnloadStatus(UnloadRequest::query()->where('transport_route_id', $target->id)->where('is_active', true)->sole(), 'REJECTED');
        $rejectedLines = $rejected->items()->orderBy('id')->get(['id', 'is_active'])->toArray();
        $stopA = tstPickup($this->source, $this->s->requestA->id);

        tstTransfer($this, $this->s->gestorUser, $this->source, $target, [$stopA->id])->assertOk();

        $opened = UnloadRequest::query()->where('transport_route_id', $target->id)->whereKeyNot($rejected->id)->where('is_active', true)->sole();
        expect(tstUnloads($target)->sole()->unload_request_id)->toBe($opened->id);

        // Volver a sincronizar (p. ej. al reprogramar el Confirmado) no crea
        // una tercera ni toca la Rechazada: trabaja sobre la abierta.
        DB::transaction(fn () => UnloadRequestAutomationService::syncForRoute($target->fresh(), $this->s->gestorUser));

        expect(UnloadRequest::query()->where('transport_route_id', $target->id)->where('is_active', true)->count())->toBe(2)
            ->and($rejected->fresh()->unloadRequestStatus->code)->toBe('REJECTED')
            ->and($rejected->fresh()->items()->orderBy('id')->get(['id', 'is_active'])->toArray())->toBe($rejectedLines)
            ->and($opened->fresh()->is_active)->toBeTrue()
            ->and($opened->fresh()->unloadRequestStatus->code)->toBe('SUBMITTED')
            ->and(tstUnloads($target)->sole()->unload_request_id)->toBe($opened->id);
    });

    test('aclaración 24: al resincronizar, la Rechazada conserva sus líneas y la abierta solo lleva lo que no está en la Rechazada', function () {
        $target = $this->s->confirmRoute($this, $this->s->gestorUser, $this->s->createRoute($this, $this->s->gestorUser, ($this->targetPayload)([
            $this->s->pickupPayload($this->requestD),
            $this->s->unloadPayload($this->s->plant1),
        ])));
        $rejected = tstForceUnloadStatus(UnloadRequest::query()->where('transport_route_id', $target->id)->where('is_active', true)->sole(), 'REJECTED');
        $rejectedLines = $rejected->items()->orderBy('id')->get(['id', 'is_active', 'requested_quantity', 'deleted_at'])->toArray();
        $stopA = tstPickup($this->source, $this->s->requestA->id);
        $itemsA = $stopA->transportSchedule->items()->pluck('id')->sort()->values()->all();
        $itemsD = tstPickup($target, $this->requestD->id)->transportSchedule->items()->pluck('id')->all();

        tstTransfer($this, $this->s->gestorUser, $this->source, $target, [$stopA->id])->assertOk();
        $opened = UnloadRequest::query()->where('transport_route_id', $target->id)->whereKeyNot($rejected->id)->where('is_active', true)->sole();

        DB::transaction(fn () => UnloadRequestAutomationService::syncForRoute($target->fresh(), $this->s->gestorUser));

        expect($rejected->fresh()->items()->withTrashed()->orderBy('id')->get(['id', 'is_active', 'requested_quantity', 'deleted_at'])->toArray())->toBe($rejectedLines)
            ->and($opened->fresh()->items()->where('is_active', true)->pluck('transport_schedule_item_id')->sort()->values()->all())->toBe($itemsA)
            ->and($opened->fresh()->items()->whereIn('transport_schedule_item_id', $itemsD)->count())->toBe(0)
            ->and($opened->fresh()->unloadRequestStatus->code)->toBe('SUBMITTED');
    });

    test('aclaración 24: si la abierta se queda solo con lo de la Rechazada, se cancela y la Rechazada no cambia', function () {
        $target = $this->s->confirmRoute($this, $this->s->gestorUser, $this->s->createRoute($this, $this->s->gestorUser, ($this->targetPayload)([
            $this->s->pickupPayload($this->requestD),
            $this->s->unloadPayload($this->s->plant1),
        ])));
        $rejected = tstForceUnloadStatus(UnloadRequest::query()->where('transport_route_id', $target->id)->where('is_active', true)->sole(), 'REJECTED');
        $rejectedLines = $rejected->items()->orderBy('id')->get(['id', 'is_active', 'requested_quantity', 'deleted_at'])->toArray();
        $stopA = tstPickup($this->source, $this->s->requestA->id);

        tstTransfer($this, $this->s->gestorUser, $this->source, $target, [$stopA->id])->assertOk();
        $opened = UnloadRequest::query()->where('transport_route_id', $target->id)->whereKeyNot($rejected->id)->where('is_active', true)->sole();

        // A sale del recorrido (no se recoge): a la planta solo le queda D, que está en la Rechazada.
        TransportRouteStop::query()->whereKey($stopA->id)->update(['execution_status' => TransportRouteStop::STATUS_NOT_COLLECTED]);

        DB::transaction(fn () => UnloadRequestAutomationService::syncForRoute($target->fresh(), $this->s->gestorUser));

        expect($opened->fresh()->unloadRequestStatus->code)->toBe('CANCELLED')
            ->and($opened->fresh()->is_active)->toBeFalse()
            ->and($rejected->fresh()->unloadRequestStatus->code)->toBe('REJECTED')
            ->and($rejected->fresh()->is_active)->toBeTrue()
            ->and($rejected->fresh()->items()->withTrashed()->orderBy('id')->get(['id', 'is_active', 'requested_quantity', 'deleted_at'])->toArray())->toBe($rejectedLines)
            ->and(tstUnloads($target)->sole()->unload_request_id)->toBe($rejected->id);
    });

    test('aclaraciones 22 y 24 (revisión de código): el traspaso no desactiva líneas de una UR cerrada del origen', function (string $closed) {
        $closedRequest = tstForceUnloadStatus($this->sourceUnloadRequest, $closed);
        $closedLines = $closedRequest->items()->withTrashed()->orderBy('id')->get(['id', 'is_active', 'requested_quantity', 'deleted_at'])->toArray();
        $target = $this->s->createRoute($this, $this->s->gestorUser, ($this->targetPayload)([$this->s->unloadPayload($this->s->plant1)]));
        $stopA = tstPickup($this->source, $this->s->requestA->id);

        tstTransfer($this, $this->s->gestorUser, $this->source, $target, [$stopA->id])->assertOk();

        expect($closedRequest->fresh()->unloadRequestStatus->code)->toBe($closed)
            ->and($closedRequest->fresh()->items()->withTrashed()->orderBy('id')->get(['id', 'is_active', 'requested_quantity', 'deleted_at'])->toArray())->toBe($closedLines);
    })->with(['REJECTED', 'RECEIVED', 'EXTERNAL_CLOSED']);

    test('aclaración 25: al sincronizar, si la única UR de la planta está cerrada, abre una nueva con lo que no está en la cerrada', function (string $closed) {
        $target = $this->s->confirmRoute($this, $this->s->gestorUser, $this->s->createRoute($this, $this->s->gestorUser, ($this->targetPayload)([
            $this->s->pickupPayload($this->requestD),
            $this->s->unloadPayload($this->s->plant1),
        ])));
        $closedRequest = tstForceUnloadStatus(UnloadRequest::query()->where('transport_route_id', $target->id)->where('is_active', true)->sole(), $closed);
        $closedLines = $closedRequest->items()->withTrashed()->orderBy('id')->get(['id', 'is_active', 'requested_quantity', 'deleted_at'])->toArray();
        $targetUnload = tstUnloads($target)->sole();
        // A entra al recorrido (p. ej. al guardar en el editor) con descargue en la planta.
        $stopA = tstPickup($this->source, $this->s->requestA->id);
        TransportRouteStop::query()->whereKey($stopA->id)->update(['transport_route_id' => $target->id, 'unload_stop_id' => $targetUnload->id, 'stop_sequence' => 99]);
        $itemsA = $stopA->transportSchedule->items()->pluck('id')->sort()->values()->all();

        DB::transaction(fn () => UnloadRequestAutomationService::syncForRoute($target->fresh(), $this->s->gestorUser));

        $opened = UnloadRequest::query()->where('transport_route_id', $target->id)->whereKeyNot($closedRequest->id)->where('is_active', true)->sole();
        expect($opened->items()->where('is_active', true)->pluck('transport_schedule_item_id')->sort()->values()->all())->toBe($itemsA)
            ->and($opened->receiving_branch_id)->toBe($this->s->plant1->id)
            ->and($closedRequest->fresh()->unloadRequestStatus->code)->toBe($closed)
            ->and($closedRequest->fresh()->items()->withTrashed()->orderBy('id')->get(['id', 'is_active', 'requested_quantity', 'deleted_at'])->toArray())->toBe($closedLines)
            ->and($targetUnload->fresh()->unload_request_id)->toBe($opened->id);
    })->with(['REJECTED', 'RECEIVED', 'EXTERNAL_CLOSED']);

    test('N2 (revisión de seguridad, aclaración 25): al volver a ligar los descargues de la planta solo se tocan los PENDING', function () {
        $target = $this->s->confirmRoute($this, $this->s->gestorUser, $this->s->createRoute($this, $this->s->gestorUser, ($this->targetPayload)([
            $this->s->pickupPayload($this->requestD),
            $this->s->unloadPayload($this->s->plant1),
            $this->s->unloadPayload($this->s->plant1),
        ])));
        $closedRequest = tstForceUnloadStatus(UnloadRequest::query()->where('transport_route_id', $target->id)->where('is_active', true)->sole(), 'RECEIVED');
        [$doneUnload, $pendingUnload] = tstUnloads($target)->all();
        // El primer descargue ya se hizo contra la UR Recibida.
        TransportRouteStop::query()->whereKey($doneUnload->id)->update(['execution_status' => TransportRouteStop::STATUS_UNLOADED, 'unload_request_id' => $closedRequest->id]);
        $stopA = tstPickup($this->source, $this->s->requestA->id);
        TransportRouteStop::query()->whereKey($stopA->id)->update(['transport_route_id' => $target->id, 'unload_stop_id' => $pendingUnload->id, 'stop_sequence' => 99]);

        DB::transaction(fn () => UnloadRequestAutomationService::syncForRoute($target->fresh(), $this->s->gestorUser));

        $opened = UnloadRequest::query()->where('transport_route_id', $target->id)->whereKeyNot($closedRequest->id)->where('is_active', true)->sole();
        expect($doneUnload->fresh()->unload_request_id)->toBe($closedRequest->id)
            ->and($pendingUnload->fresh()->unload_request_id)->toBe($opened->id);
    });

    test('aclaración 25: si todo lo de la planta está en la UR cerrada, no abre ninguna', function (string $closed) {
        $target = $this->s->confirmRoute($this, $this->s->gestorUser, $this->s->createRoute($this, $this->s->gestorUser, ($this->targetPayload)([
            $this->s->pickupPayload($this->requestD),
            $this->s->unloadPayload($this->s->plant1),
        ])));
        $closedRequest = tstForceUnloadStatus(UnloadRequest::query()->where('transport_route_id', $target->id)->where('is_active', true)->sole(), $closed);

        DB::transaction(fn () => UnloadRequestAutomationService::syncForRoute($target->fresh(), $this->s->gestorUser));

        expect(UnloadRequest::query()->where('transport_route_id', $target->id)->count())->toBe(1)
            ->and($closedRequest->fresh()->unloadRequestStatus->code)->toBe($closed)
            ->and(tstUnloads($target)->sole()->unload_request_id)->toBe($closedRequest->id);
    })->with(['REJECTED', 'RECEIVED', 'EXTERNAL_CLOSED']);

    test('aclaración 22: la base de datos no admite dos UR abiertas de la misma planta en un recorrido', function () {
        $open = UnloadRequest::query()->where('transport_route_id', $this->source->id)->where('is_active', true)->sole();

        $duplicate = $open->replicate(['uuid']);
        $duplicate->request_number = $open->request_number.'-DUP';

        expect(fn () => DB::transaction(fn () => $duplicate->save()))->toThrow(UniqueConstraintViolationException::class);

        // Con la primera cerrada (Rechazada), la segunda sí entra.
        tstForceUnloadStatus($open, 'REJECTED');
        $duplicate->save();
        expect($duplicate->exists)->toBeTrue();

        // Y no se puede reabrir otra encima de la nueva.
        $third = $open->replicate(['uuid']);
        $third->request_number = $open->request_number.'-DUP2';
        $third->unload_request_status_id = UnloadRequestStatus::query()->where('code', 'SUBMITTED')->value('id');
        expect(fn () => DB::transaction(fn () => $third->save()))->toThrow(UniqueConstraintViolationException::class);
    });

    test('decisión 1: si el origen queda sin recolecciones, conserva su estado', function () {
        $target = $this->s->createRoute($this, $this->s->gestorUser, ($this->targetPayload)([$this->s->unloadPayload($this->s->plant1)]));
        $ids = [tstPickup($this->source, $this->s->requestA->id)->id, tstPickup($this->source, $this->s->requestB->id)->id];

        tstTransfer($this, $this->s->gestorUser, $this->source, $target, $ids)->assertOk();

        expect($this->source->fresh()->statusCode())->toBe('CONF')
            ->and($this->source->fresh()->pickup_count)->toBe(0)
            ->and(collect(tstStops($target))->pluck(1)->all())->toBe([...$ids, tstUnloads($target)->sole()->id]);
    });

    test('R4: el motivo es obligatorio', function () {
        $target = $this->s->createRoute($this, $this->s->gestorUser, ($this->targetPayload)([$this->s->unloadPayload($this->s->plant1)]));

        tstTransfer($this, $this->s->gestorUser, $this->source, $target, [tstPickup($this->source, $this->s->requestA->id)->id], ['reason' => null])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('reason');
        expect(tstPickup($this->source, $this->s->requestA->id)->transport_route_id)->toBe($this->source->id);
    });

    test('R4: advierte el exceso de capacidad en el destino', function () {
        $small = Vehicle::factory()->create(['organization_id' => $this->s->gestor->id, 'max_load_capacity' => 10, 'capacity_unit' => 'KG', 'max_volume_m3' => null]);
        $target = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([$this->s->unloadPayload($this->s->plant1)], ['vehicle_id' => $small->id]));

        $response = tstTransfer($this, $this->s->gestorUser, $this->source, $target, [tstPickup($this->source, $this->s->requestA->id)->id])->assertOk();

        expect(collect($response->json('warnings'))->pluck('code')->all())->toContain('CAPACITY_EXCEEDED_KG');
    });
});

describe('a un recorrido En ruta (R4, aclaración 6)', function () {
    beforeEach(function () {
        $target = $this->s->createRoute($this, $this->s->gestorUser, ($this->targetPayload)([
            $this->s->pickupPayload($this->requestD),
            $this->s->unloadPayload($this->s->plant1),
            $this->s->unloadPayload($this->s->plant1),
        ]));
        $this->target = tstStart($this, $this->s->gestorUser, $this->s->confirmRoute($this, $this->s->gestorUser, $target));
        $this->source = tstStart($this, $this->s->gestorUser, $this->source);
    });

    test('R4: de EJEC a EJEC queda justo antes del primer descargue pendiente compatible', function () {
        [$firstUnload, $secondUnload] = tstUnloads($this->target)->all();
        $firstUnload->forceFill(['execution_status' => TransportRouteStop::STATUS_SKIPPED])->save();
        $stopA = tstPickup($this->source, $this->s->requestA->id);
        $stopD = tstPickup($this->target, $this->requestD->id);

        tstTransfer($this, $this->s->gestorUser, $this->source, $this->target, [$stopA->id])->assertOk();

        expect(collect(tstStops($this->target))->pluck(1)->all())->toBe([$stopD->id, $firstUnload->id, $stopA->id, $secondUnload->id])
            ->and(TransportRouteStop::query()->find($stopA->id)->unload_stop_id)->toBe($secondUnload->id)
            ->and($stopA->transportSchedule->fresh()->transportStatus->code)->toBe('EJEC')
            ->and($stopA->transportSchedule->fresh()->vehicle_id)->toBe($this->replacement->id);
    });

    test('R4: de CONF a EJEC la programación pasa a En ruta por el workflow', function () {
        $requestE = $this->s->approvedRequest($this->s->generatorA, $this->s->branchA, 'DIRECT', [['KG', 30]]);
        $source = $this->s->confirmRoute($this, $this->s->gestorUser, $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
            $this->s->pickupPayload($requestE),
            $this->s->unloadPayload($this->s->plant1),
        ])));
        $stop = tstPickup($source, $requestE->id);

        tstTransfer($this, $this->s->gestorUser, $source, $this->target, [$stop->id])->assertOk();

        expect($stop->transportSchedule->fresh()->transportStatus->code)->toBe('EJEC')
            ->and(TransportRouteStop::query()->find($stop->id)->unload_stop_id)->toBe(tstUnloads($this->target)->first()->id);
    });

    test('aclaración 22: con la UR de la planta cerrada en el destino, abre una UR nueva para la planta y no toca la cerrada', function (string $closed) {
        $closedRequest = tstForceUnloadStatus(UnloadRequest::query()->where('transport_route_id', $this->target->id)->where('is_active', true)->sole(), $closed);
        $closedLines = $closedRequest->items()->orderBy('id')->get(['id', 'is_active', 'requested_quantity'])->toArray();
        [$firstUnload, $secondUnload] = tstUnloads($this->target)->all();
        $stopA = tstPickup($this->source, $this->s->requestA->id);

        tstTransfer($this, $this->s->gestorUser, $this->source, $this->target, [$stopA->id])->assertOk();

        $opened = UnloadRequest::query()->where('transport_route_id', $this->target->id)->where('receiving_branch_id', $this->s->plant1->id)
            ->whereKeyNot($closedRequest->id)->where('is_active', true)->sole();
        $scheduleItemIds = $stopA->transportSchedule->items()->pluck('id')->sort()->values()->all();

        // La cerrada sigue igual: estado, líneas y paradas que ya tenía.
        expect($closedRequest->fresh()->unloadRequestStatus->code)->toBe($closed)
            ->and($closedRequest->fresh()->items()->orderBy('id')->get(['id', 'is_active', 'requested_quantity'])->toArray())->toBe($closedLines)
            ->and($secondUnload->fresh()->unload_request_id)->toBe($closedRequest->id)
            // La nueva lleva solo la recolección traspasada y liga el descargue elegido.
            ->and($opened->unloadRequestStatus->code)->toBe('SUBMITTED')
            ->and($opened->transport_route_id)->toBe($this->target->id)
            ->and($opened->items()->where('is_active', true)->pluck('transport_schedule_item_id')->sort()->values()->all())->toBe($scheduleItemIds)
            ->and(TransportRouteStop::query()->find($stopA->id)->unload_stop_id)->toBe($firstUnload->id)
            ->and($firstUnload->fresh()->unload_request_id)->toBe($opened->id);
    })->with(['REJECTED', 'RECEIVED', 'EXTERNAL_CLOSED']);

    test('T020 (M4): prefiere la UR de la parada de descargue elegida y solo vuelve a ligar esa parada', function () {
        [$firstUnload, $secondUnload] = tstUnloads($this->target)->all();
        $unloadRequest = UnloadRequest::query()->where('transport_route_id', $this->target->id)->where('is_active', true)->sole();
        $secondUnload->forceFill(['unload_request_id' => null])->save();
        $stopA = tstPickup($this->source, $this->s->requestA->id);

        tstTransfer($this, $this->s->gestorUser, $this->source, $this->target, [$stopA->id])->assertOk();

        expect(TransportRouteStop::query()->find($stopA->id)->unload_stop_id)->toBe($firstUnload->id)
            ->and($firstUnload->fresh()->unload_request_id)->toBe($unloadRequest->id)
            ->and($secondUnload->fresh()->unload_request_id)->toBeNull()
            ->and($unloadRequest->fresh()->items()->where('is_active', true)->whereIn('transport_schedule_item_id', $stopA->transportSchedule->items()->pluck('id'))->count())
            ->toBe($stopA->transportSchedule->items()->count());
    });

    test('R4: NO_PENDING_COMPATIBLE_UNLOAD si el destino En ruta no tiene descargue pendiente compatible', function () {
        tstUnloads($this->target)->each(fn (TransportRouteStop $stop) => $stop->forceFill(['execution_status' => TransportRouteStop::STATUS_SKIPPED])->save());
        $stopA = tstPickup($this->source, $this->s->requestA->id);

        tstTransfer($this, $this->s->gestorUser, $this->source, $this->target, [$stopA->id])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'NO_PENDING_COMPATIBLE_UNLOAD');
        expect(TransportRouteStop::query()->find($stopA->id)->transport_route_id)->toBe($this->source->id);
    });
});

describe('paradas que no se pueden traspasar (R4)', function () {
    test('STOP_NOT_TRANSFERABLE: con marca, aunque esté anulada', function () {
        $this->source = tstStart($this, $this->s->gestorUser, $this->source);
        $stopA = tstPickup($this->source, $this->s->requestA->id);
        $checkpointId = $this->s->arrive($this, $this->s->gestorUser, $this->source, $stopA)->assertOk()->json('checkpoint.id')
            ?? $stopA->checkpoints()->sole()->id;
        $this->s->voidCheckpoint($this, $this->s->gestorUser, $this->source, $checkpointId)->assertOk();
        $target = $this->s->createRoute($this, $this->s->gestorUser, ($this->targetPayload)([$this->s->unloadPayload($this->s->plant1)]));

        tstTransfer($this, $this->s->gestorUser, $this->source, $target, [$stopA->id])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'STOP_NOT_TRANSFERABLE')
            ->assertJsonPath('stop_ids', [$stopA->id]);
    });

    test('STOP_NOT_TRANSFERABLE: con resultado, manifiesto o recepción', function (string $case) {
        $stopA = tstPickup($this->source, $this->s->requestA->id);
        $schedule = $stopA->transportSchedule;

        match ($case) {
            'resultado' => $stopA->forceFill(['executed_by' => $this->s->gestorUser->id, 'executed_at' => now()])->save(),
            'manifiesto' => ManifestLoad::factory()->create([
                'tenant_organization_id' => $this->s->gestor->id, 'transport_schedule_id' => $schedule->id,
                'transport_route_stop_id' => $stopA->id, 'is_active' => false,
            ]),
            'recepción' => UnloadReceptionGroupItem::factory()->create([
                'unload_reception_group_id' => UnloadReceptionGroup::factory()->create([
                    'unload_reception_id' => UnloadReception::factory()->create([
                        'transport_route_id' => $this->source->id, 'receiving_branch_id' => $this->s->plant1->id,
                        'transport_route_stop_id' => tstUnloads($this->source)->sole()->id, 'unload_request_id' => $this->sourceUnloadRequest->id,
                    ])->id,
                ])->id,
                'transport_schedule_item_id' => $schedule->items()->first()->id,
            ]),
        };
        $target = $this->s->createRoute($this, $this->s->gestorUser, ($this->targetPayload)([$this->s->unloadPayload($this->s->plant1)]));

        tstTransfer($this, $this->s->gestorUser, $this->source, $target, [$stopA->id])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'STOP_NOT_TRANSFERABLE')
            ->assertJsonPath('stop_ids', [$stopA->id]);
    })->with(['resultado', 'manifiesto', 'recepción']);

    test('STOP_NOT_TRANSFERABLE: un descargue o una parada de otro recorrido (IDOR)', function () {
        $other = $this->s->createRoute($this, $this->s->gestorUser, ($this->targetPayload)([$this->s->pickupPayload($this->requestD), $this->s->unloadPayload($this->s->plant2)]));
        $target = $this->s->createRoute($this, $this->s->gestorUser, ($this->targetPayload)([$this->s->unloadPayload($this->s->plant1)]));
        $foreign = tstPickup($other, $this->requestD->id);
        $unload = tstUnloads($this->source)->sole();

        tstTransfer($this, $this->s->gestorUser, $this->source, $target, [$foreign->id, $unload->id])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'STOP_NOT_TRANSFERABLE')
            ->assertJsonPath('stop_ids', [$foreign->id, $unload->id]);
        expect($foreign->fresh()->transport_route_id)->toBe($other->id);
    });
});

describe('origen y destino', function () {
    test('TARGET_NOT_AVAILABLE: destino Finalizado, Cancelado, el mismo, de otra organización o inexistente', function (string $case) {
        $target = match ($case) {
            'FIN', 'CANC' => tstForceRouteStatus($this->s->createRoute($this, $this->s->gestorUser, ($this->targetPayload)([$this->s->unloadPayload($this->s->plant1)])), $case),
            'mismo' => $this->source,
            'otra organización' => $this->s->createRoute($this, $this->s->subgestorUser, $this->s->subgestorRoutePayload([$this->s->unloadPayload($this->s->subgestorPlant)])),
            'inexistente' => null,
        };
        $targetId = $case === 'inexistente' ? 999999 : $target->id;
        $stopA = tstPickup($this->source, $this->s->requestA->id);

        $this->actingAs($this->s->gestorUser)->postJson("/api/admin/collection-routes/{$this->source->id}/transfer-stops", [
            'expected_version' => $this->source->fresh()->version,
            'target_route_id' => $targetId,
            'target_expected_version' => $case === 'inexistente' ? 1 : $target->fresh()->version,
            'stop_ids' => [$stopA->id],
            'reason' => 'Vehículo sin cupo',
        ])->assertUnprocessable()->assertJsonPath('code', 'TARGET_NOT_AVAILABLE');

        expect($stopA->fresh()->transport_route_id)->toBe($this->source->id);
    })->with(['FIN', 'CANC', 'mismo', 'otra organización', 'inexistente']);

    test('R4: el origen debe estar Confirmado o En ruta', function () {
        $draft = $this->s->createRoute($this, $this->s->gestorUser, ($this->targetPayload)([$this->s->pickupPayload($this->requestD), $this->s->unloadPayload($this->s->plant1)]));
        $target = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([$this->s->unloadPayload($this->s->plant1)]));

        tstTransfer($this, $this->s->gestorUser, $draft, $target, [tstPickup($draft, $this->requestD->id)->id])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'ROUTE_NOT_REASSIGNABLE');
    });

    test('R8: 409 si cambió la versión del origen o la del destino', function (string $which) {
        $target = $this->s->createRoute($this, $this->s->gestorUser, ($this->targetPayload)([$this->s->unloadPayload($this->s->plant1)]));
        $stopA = tstPickup($this->source, $this->s->requestA->id);
        $overrides = $which === 'origen'
            ? ['expected_version' => $this->source->fresh()->version - 1]
            : ['target_expected_version' => $target->fresh()->version + 5];

        tstTransfer($this, $this->s->gestorUser, $this->source, $target, [$stopA->id], $overrides)
            ->assertStatus(409)
            ->assertJsonPath('collection_route.id', $which === 'origen' ? $this->source->id : $target->id);
        expect($stopA->fresh()->transport_route_id)->toBe($this->source->id);
    })->with(['origen', 'destino']);

    test('contracts: el Conductor/Auxiliar no traspasa (403) y otra organización no ve el recorrido (403)', function () {
        $target = $this->s->createRoute($this, $this->s->gestorUser, ($this->targetPayload)([$this->s->unloadPayload($this->s->plant1)]));
        $stopA = tstPickup($this->source, $this->s->requestA->id);

        tstTransfer($this, $this->s->driverUser, $this->source, $target, [$stopA->id])->assertForbidden();
        tstTransfer($this, $this->s->subgestorUser, $this->source, $target, [$stopA->id])->assertForbidden();
    });

    test('aclaración 26 de la 014: el personal de EcoLink puede traspasar', function () {
        $target = $this->s->createRoute($this, $this->s->gestorUser, ($this->targetPayload)([$this->s->unloadPayload($this->s->plant1)]));

        tstTransfer($this, $this->s->staffUser(), $this->source, $target, [tstPickup($this->source, $this->s->requestA->id)->id])->assertOk();
    });
});

describe('planta de otro gestor (aclaración 16 de la 015)', function () {
    beforeEach(function () {
        // Transportador autorizado del Gestor que, después de planificar, pasa a tratar residuos.
        $this->carrier = CollectionRouteScenario::organization('TRANSPORTER');
        GestorCarrierAuthorization::factory()->create(['gestor_organization_id' => $this->s->gestor->id, 'carrier_organization_id' => $this->carrier->id, 'is_active' => true]);
        $this->yard = Branch::factory()->create(['organization_id' => $this->carrier->id]);
        $this->carrierUser = actorWithSeededRoles(['LOGÍSTICA'], $this->carrier->id);
        $driver = TransportPersonnel::factory()->create(['organization_id' => $this->carrier->id]);
        CollectionRouteScenario::crewAccount($driver);
        $this->carrierOverrides = [
            'vehicle_id' => Vehicle::factory()->create(['organization_id' => $this->carrier->id])->id,
            'transport_personnel_id' => $driver->id,
            'assistant_personnel_id' => null,
            'start_branch_id' => Branch::factory()->create(['organization_id' => $this->carrier->id])->id,
        ];
        $request = $this->s->approvedRequest($this->s->generatorA, $this->s->branchA, 'DIRECT', [['KG', 40]]);
        $this->carrierSource = $this->s->confirmRoute($this, $this->carrierUser, $this->s->createRoute($this, $this->carrierUser, $this->s->routePayload([
            $this->s->pickupPayload($request),
            $this->s->unloadPayload($this->yard),
        ], $this->carrierOverrides)));
        $this->carrierStop = tstPickup($this->carrierSource, $request->id);
        $this->carrierTarget = $this->s->createRoute($this, $this->carrierUser, $this->s->routePayload([$this->s->unloadPayload($this->yard)], $this->carrierOverrides));

        OrganizationBusinessRole::query()->create([
            'organization_id' => $this->carrier->id,
            'business_role_id' => BusinessRole::query()->where('code', 'GESTOR')->value('id'),
            'assigned_at' => now(), 'is_active' => true, 'operates_in_platform' => true,
        ]);
    });

    test('PLANT_NOT_TREATMENT_BRANCH: no se traspasa a un destino cuya planta es de otro gestor (BOR)', function () {
        tstTransfer($this, $this->carrierUser, $this->carrierSource, $this->carrierTarget, [$this->carrierStop->id])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'PLANT_NOT_TREATMENT_BRANCH')
            // Revisión de código: como en EJEC, con las paradas traspasadas y sin claves del destino.
            ->assertJsonPath('stop_ids', [$this->carrierStop->id])
            ->assertJsonMissingPath('errors.stops.1.unload_branch_id')
            ->assertJsonValidationErrors(['stop_ids']);
        expect($this->carrierStop->fresh()->transport_route_id)->toBe($this->carrierSource->id);
    });

    test('PLANT_NOT_TREATMENT_BRANCH: tampoco a un destino Confirmado, con stop_ids de las paradas traspasadas', function () {
        $target = tstForceRouteStatus($this->carrierTarget, 'CONF');

        tstTransfer($this, $this->carrierUser, $this->carrierSource, $target, [$this->carrierStop->id])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'PLANT_NOT_TREATMENT_BRANCH')
            ->assertJsonPath('stop_ids', [$this->carrierStop->id]);
    });

    test('PLANT_NOT_TREATMENT_BRANCH: tampoco a un destino En ruta', function () {
        $target = tstForceRouteStatus($this->carrierTarget, 'EJEC');

        tstTransfer($this, $this->carrierUser, $this->carrierSource, $target, [$this->carrierStop->id])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'PLANT_NOT_TREATMENT_BRANCH')
            ->assertJsonPath('stop_ids', [$this->carrierStop->id]);
    });
});

test('concurrencia (R4): los dos recorridos se bloquean en orden de id, sea cual sea el origen', function () {
    $target = $this->s->createRoute($this, $this->s->gestorUser, ($this->targetPayload)([$this->s->unloadPayload($this->s->plant1)]));
    // El destino tiene un id mayor; se traspasa también del mayor al menor.
    $locks = [];
    DB::listen(function ($query) use (&$locks) {
        if (str_contains($query->sql, 'from "transport_routes"') && str_contains($query->sql, 'for update')) {
            $locks[] = (int) $query->bindings[0];
        }
    });

    tstTransfer($this, $this->s->gestorUser, $this->source, $target, [tstPickup($this->source, $this->s->requestA->id)->id])->assertOk();
    $forward = $locks;
    $target = $this->s->confirmRoute($this, $this->s->gestorUser, $target);
    $locks = [];
    tstTransfer($this, $this->s->gestorUser, $target, $this->source, [tstPickup($target, $this->s->requestA->id)->id])->assertOk();

    expect(array_slice($forward, 0, 2))->toBe([$this->source->id, $target->id])
        ->and(array_slice($locks, 0, 2))->toBe([$this->source->id, $target->id]);
});

test('contracts: la programación conserva sus residuos al traspasarse', function () {
    $target = $this->s->createRoute($this, $this->s->gestorUser, ($this->targetPayload)([$this->s->unloadPayload($this->s->plant1)]));
    $stopB = tstPickup($this->source, $this->s->requestB->id);
    $before = $stopB->transportSchedule->items()->where('is_active', true)->pluck('id')->all();

    tstTransfer($this, $this->s->gestorUser, $this->source, $target, [$stopB->id])->assertOk();

    expect(TransportSchedule::query()->find($stopB->transport_schedule_id)->items()->where('is_active', true)->pluck('id')->all())->toBe($before);
});

describe('estado de la programación traspasada (aclaración 11)', function () {
    test('aclaración 11: CONF->BOR y EJEC->CONF/BOR, por las transiciones automáticas del traspaso', function (string $sourceStatus, string $targetStatus) {
        $target = $this->s->createRoute($this, $this->s->gestorUser, ($this->targetPayload)([
            $this->s->pickupPayload($this->requestD),
            $this->s->unloadPayload($this->s->plant1),
        ]));
        if ($targetStatus === 'CONF') {
            $target = $this->s->confirmRoute($this, $this->s->gestorUser, $target);
        }
        if ($sourceStatus === 'EJEC') {
            $this->source = tstStart($this, $this->s->gestorUser, $this->source);
        }
        $stopA = tstPickup($this->source, $this->s->requestA->id);
        expect($stopA->transportSchedule->transportStatus->code)->toBe($sourceStatus);

        tstTransfer($this, $this->s->gestorUser, $this->source, $target, [$stopA->id])->assertOk();

        expect($stopA->transportSchedule->fresh()->transportStatus->code)->toBe($targetStatus);
    })->with([
        'CONF->BOR' => ['CONF', 'BOR'],
        'EJEC->CONF' => ['EJEC', 'CONF'],
        'EJEC->BOR' => ['EJEC', 'BOR'],
    ]);
});

describe('transiciones automáticas del traspaso (T020, B1)', function () {
    test('B1: una transición automática del workflow no la aplica un llamador que no la pide como automática', function () {
        $schedule = tstPickup($this->source, $this->s->requestA->id)->transportSchedule;

        expect(fn () => TransportScheduleWorkflowService::transition($schedule, $this->s->gestorUser, 'BOR'))
            ->toThrow(ValidationException::class);
        expect($schedule->fresh()->transportStatus->code)->toBe('CONF');

        expect(TransportScheduleWorkflowService::transition($schedule->fresh(), $this->s->gestorUser, 'BOR', automatic: true)->transportStatus->code)->toBe('BOR');
    });

    test('B1 (revisión de código): una arista hacia adelante marcada is_automatic (BOR->CONF) no rompe confirmar', function () {
        WorkflowTransition::query()->where('from_status_code', 'BOR')->where('to_status_code', 'CONF')->update(['is_automatic' => true]);
        $route = $this->s->createRoute($this, $this->s->gestorUser, ($this->targetPayload)([
            $this->s->pickupPayload($this->requestD),
            $this->s->unloadPayload($this->s->plant1),
        ]));

        $confirmed = $this->s->confirmRoute($this, $this->s->gestorUser, $route);

        expect($confirmed->transportStatus->code)->toBe('CONF')
            ->and(tstPickup($confirmed, $this->requestD->id)->transportSchedule->transportStatus->code)->toBe('CONF');
    });

    test('B1 (revisión de código): las aristas hacia atrás del traspaso se rechazan sin automatic aunque el workflow no las marque is_automatic', function () {
        WorkflowTransition::query()->where('from_status_code', 'CONF')->where('to_status_code', 'BOR')->update(['is_automatic' => false]);
        $schedule = tstPickup($this->source, $this->s->requestA->id)->transportSchedule;

        expect(fn () => TransportScheduleWorkflowService::transition($schedule, $this->s->gestorUser, 'BOR'))
            ->toThrow(ValidationException::class);
        expect($schedule->fresh()->transportStatus->code)->toBe('CONF');
    });

    test('B1: si el workflow de la organización no tiene las aristas automáticas, el traspaso da 422 SCHEDULE_TRANSITION_NOT_CONFIGURED', function () {
        WorkflowTransition::query()->where('from_status_code', 'CONF')->where('to_status_code', 'BOR')->where('is_automatic', true)->get()->each->delete();
        $target = $this->s->createRoute($this, $this->s->gestorUser, ($this->targetPayload)([$this->s->unloadPayload($this->s->plant1)]));
        $stopA = tstPickup($this->source, $this->s->requestA->id);

        tstTransfer($this, $this->s->gestorUser, $this->source, $target, [$stopA->id])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'SCHEDULE_TRANSITION_NOT_CONFIGURED')
            ->assertJsonPath('from', 'CONF')
            ->assertJsonPath('to', 'BOR');
        expect(TransportRouteStop::query()->find($stopA->id)->transport_route_id)->toBe($this->source->id);
    });
});

describe('posición en un destino Borrador o Confirmado (aclaración 12)', function () {
    test('aclaración 12: en Confirmado queda después de la última recolección y antes de los descargues finales', function () {
        $target = $this->s->confirmRoute($this, $this->s->gestorUser, $this->s->createRoute($this, $this->s->gestorUser, ($this->targetPayload)([
            $this->s->pickupPayload($this->requestD),
            $this->s->unloadPayload($this->s->plant1),
            $this->s->unloadPayload($this->s->plant1),
        ])));
        $stopA = tstPickup($this->source, $this->s->requestA->id);
        $stopD = tstPickup($target, $this->requestD->id);
        [$first, $second] = tstUnloads($target)->all();

        tstTransfer($this, $this->s->gestorUser, $this->source, $target, [$stopA->id])->assertOk();

        expect(collect(tstStops($target))->pluck(1)->all())->toBe([$stopD->id, $stopA->id, $first->id, $second->id])
            ->and(TransportRouteStop::query()->find($stopA->id)->unload_stop_id)->not->toBeNull();
    });

    test('aclaración 12: en Confirmado, sin descargue compatible -> 422 NO_PENDING_COMPATIBLE_UNLOAD', function () {
        // Destino sin descargues (forzado a Confirmado): A no tiene a dónde bajar.
        $target = tstForceRouteStatus($this->s->createRoute($this, $this->s->gestorUser, ($this->targetPayload)([$this->s->pickupPayload($this->requestD)])), 'CONF');
        $stopA = tstPickup($this->source, $this->s->requestA->id);

        tstTransfer($this, $this->s->gestorUser, $this->source, $target, [$stopA->id])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'NO_PENDING_COMPATIBLE_UNLOAD')
            ->assertJsonPath('stop_ids', [$stopA->id]);
        expect(TransportRouteStop::query()->find($stopA->id)->transport_route_id)->toBe($this->source->id);
    });

    test('aclaración 12: en Borrador se acepta sin descargue compatible', function () {
        $target = $this->s->createRoute($this, $this->s->gestorUser, ($this->targetPayload)([$this->s->pickupPayload($this->requestD)]));
        $stopA = tstPickup($this->source, $this->s->requestA->id);
        $stopD = tstPickup($target, $this->requestD->id);

        tstTransfer($this, $this->s->gestorUser, $this->source, $target, [$stopA->id])->assertOk();

        $moved = TransportRouteStop::query()->find($stopA->id);
        expect($moved->transport_route_id)->toBe($target->id)
            ->and($moved->unload_stop_id)->toBeNull()
            ->and($moved->transportSchedule->transportStatus->code)->toBe('BOR')
            ->and(collect(tstStops($target))->pluck(1)->all())->toBe([$stopD->id, $stopA->id]);
    });
});

describe('Solicitud de Descargue vacía en el origen (aclaración 13)', function () {
    test('aclaración 13: si queda sin líneas activas se cancela por el camino normal y se libera su cita', function () {
        $approved = tstForceUnloadStatus($this->sourceUnloadRequest, 'APPROVED');
        $appointment = PlantReceptionSchedule::factory()->scheduled()->create([
            'tenant_organization_id' => $this->s->gestor->id, 'unload_request_id' => $approved->id, 'receiving_branch_id' => $this->s->plant1->id,
        ]);
        $target = $this->s->createRoute($this, $this->s->gestorUser, ($this->targetPayload)([$this->s->unloadPayload($this->s->plant1)]));
        $ids = [tstPickup($this->source, $this->s->requestA->id)->id, tstPickup($this->source, $this->s->requestB->id)->id];

        tstTransfer($this, $this->s->gestorUser, $this->source, $target, $ids)->assertOk();

        $fresh = $approved->fresh(['unloadRequestStatus']);
        $appointment = PlantReceptionSchedule::withTrashed()->find($appointment->id);
        expect($fresh->unloadRequestStatus->code)->toBe('CANCELLED')
            ->and($fresh->is_active)->toBeFalse()
            ->and($appointment->is_active)->toBeFalse()
            ->and($appointment->status)->toBe(PlantReceptionSchedule::STATUS_CANCELLED);
    });

    test('T020 (B2): solo se cancela la UR de la que el traspaso quitó líneas; otra UR vacía del origen no se toca', function () {
        $other = UnloadRequest::factory()->create([
            'tenant_organization_id' => $this->s->gestor->id,
            'transport_route_id' => $this->source->id,
            'receiving_branch_id' => $this->s->plant2->id,
            'carrier_organization_id' => $this->s->gestor->id,
            'unload_request_status_id' => UnloadRequestStatus::query()->where('code', 'SUBMITTED')->value('id'),
            'is_active' => true,
        ]);
        $target = $this->s->createRoute($this, $this->s->gestorUser, ($this->targetPayload)([$this->s->unloadPayload($this->s->plant1)]));
        $ids = [tstPickup($this->source, $this->s->requestA->id)->id, tstPickup($this->source, $this->s->requestB->id)->id];

        tstTransfer($this, $this->s->gestorUser, $this->source, $target, $ids)->assertOk();

        expect($this->sourceUnloadRequest->fresh(['unloadRequestStatus'])->unloadRequestStatus->code)->toBe('CANCELLED')
            ->and($other->fresh(['unloadRequestStatus'])->unloadRequestStatus->code)->toBe('SUBMITTED')
            ->and($other->fresh()->is_active)->toBeTrue();
    });

    test('aclaración 13: si le quedan líneas activas no se cancela ni se toca su cita', function () {
        $approved = tstForceUnloadStatus($this->sourceUnloadRequest, 'APPROVED');
        $appointment = PlantReceptionSchedule::factory()->scheduled()->create([
            'tenant_organization_id' => $this->s->gestor->id, 'unload_request_id' => $approved->id, 'receiving_branch_id' => $this->s->plant1->id,
        ]);
        $target = $this->s->createRoute($this, $this->s->gestorUser, ($this->targetPayload)([$this->s->unloadPayload($this->s->plant1)]));

        tstTransfer($this, $this->s->gestorUser, $this->source, $target, [tstPickup($this->source, $this->s->requestA->id)->id])->assertOk();

        expect($approved->fresh(['unloadRequestStatus'])->unloadRequestStatus->code)->toBe('APPROVED')
            ->and($appointment->fresh()->is_active)->toBeTrue()
            ->and($appointment->fresh()->status)->toBe(PlantReceptionSchedule::STATUS_SCHEDULED);
    });
});

describe('fecha con franja propia (aclaración 14)', function () {
    beforeEach(function () {
        // Día D en Bogotá; la franja va de 20:00 a 21:00 de D (01:00Z de D+1: otro día en UTC).
        $this->day = now('America/Bogota')->addDays(3)->startOfDay();
        $this->requestE = $this->s->approvedRequest($this->s->generatorA, $this->s->branchA, 'DIRECT', [['KG', 30]]);
        $source = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
            $this->s->pickupPayload($this->requestE, [
                'pickup_window_start' => $this->day->copy()->setTime(20, 0)->toIso8601String(),
                'pickup_window_end' => $this->day->copy()->setTime(21, 0)->toIso8601String(),
            ]),
            $this->s->pickupPayload($this->requestD),
            $this->s->unloadPayload($this->s->plant1),
        ], ['departure_at' => $this->day->copy()->setTime(7, 0)->utc()->toIso8601ZuluString()]));
        $this->windowSource = $this->s->confirmRoute($this, $this->s->gestorUser, $source);
        $this->windowStop = tstPickup($this->windowSource, $this->requestE->id);
        $this->freeStop = tstPickup($this->windowSource, $this->requestD->id);
    });

    test('PICKUP_WINDOW_DATE_MISMATCH: con franja propia, a un destino de otro día -> 422 con stop_ids', function () {
        $target = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([$this->s->unloadPayload($this->s->plant1)], [
            'vehicle_id' => $this->replacement->id, 'transport_personnel_id' => $this->s->otherDriver->id, 'assistant_personnel_id' => null,
            'departure_at' => $this->day->copy()->addDay()->setTime(8, 0)->utc()->toIso8601ZuluString(),
        ]));

        tstTransfer($this, $this->s->gestorUser, $this->windowSource, $target, [$this->freeStop->id, $this->windowStop->id])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'PICKUP_WINDOW_DATE_MISMATCH')
            ->assertJsonPath('stop_ids', [$this->windowStop->id]);
        expect($this->windowStop->fresh()->transport_route_id)->toBe($this->windowSource->id)
            ->and($this->freeStop->fresh()->transport_route_id)->toBe($this->windowSource->id);
    });

    test('aclaración 14: el mismo día en Bogotá se acepta aunque en UTC sean días distintos; sin franja, cualquier día', function () {
        // Salida 08:00 de D en Bogotá (13:00Z de D); la franja es 01:00Z de D+1.
        $sameDay = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([$this->s->unloadPayload($this->s->plant1)], [
            'vehicle_id' => $this->replacement->id, 'transport_personnel_id' => $this->s->otherDriver->id, 'assistant_personnel_id' => null,
            'departure_at' => $this->day->copy()->setTime(8, 0)->utc()->toIso8601ZuluString(),
        ]));
        $otherDay = $this->s->createRoute($this, $this->s->gestorUser, ($this->targetPayload)([$this->s->unloadPayload($this->s->plant1)]));

        tstTransfer($this, $this->s->gestorUser, $this->windowSource, $sameDay, [$this->windowStop->id])->assertOk();
        tstTransfer($this, $this->s->gestorUser, $this->windowSource, $otherDay, [$this->freeStop->id])->assertOk();

        expect($this->windowStop->fresh()->transport_route_id)->toBe($sameDay->id)
            ->and($this->freeStop->fresh()->transport_route_id)->toBe($otherDay->id);
    });
});

describe('servicio exclusivo (FR-031 de la spec 012)', function () {
    beforeEach(function () {
        $this->exclusive = $this->s->approvedRequest($this->s->generatorA, $this->s->branchA, 'DIRECT', [['KG', 40]], exclusive: true);
        $this->exclusiveSource = $this->s->confirmRoute($this, $this->s->gestorUser, $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
            $this->s->pickupPayload($this->exclusive),
            $this->s->unloadPayload($this->s->plant1),
        ])));
        $this->exclusiveStop = tstPickup($this->exclusiveSource, $this->exclusive->id);
    });

    test('FR-031: una recolección exclusiva no entra a un destino con otras recolecciones', function () {
        $target = $this->s->createRoute($this, $this->s->gestorUser, ($this->targetPayload)([$this->s->pickupPayload($this->requestD), $this->s->unloadPayload($this->s->plant1)]));

        $message = tstTransfer($this, $this->s->gestorUser, $this->exclusiveSource, $target, [$this->exclusiveStop->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('stop_ids')
            ->json('errors.stop_ids.0');
        expect($this->exclusiveStop->fresh()->transport_route_id)->toBe($this->exclusiveSource->id)
            // Ajuste de la prueba en navegador: el mensaje dice cuál es la recolección exclusiva.
            ->and($message)->toContain($this->exclusive->request_code)
            ->and($message)->toContain($this->s->generatorA->legal_name);
    });

    test('FR-031: una recolección no entra a un destino que lleva un servicio exclusivo', function () {
        $stopA = tstPickup($this->source, $this->s->requestA->id);

        $message = tstTransfer($this, $this->s->gestorUser, $this->source, $this->exclusiveSource, [$stopA->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('stop_ids')
            ->json('errors.stop_ids.0');
        // El exclusivo es el del destino, no la recolección que se traspasa.
        expect($message)->toContain($this->exclusive->request_code)
            ->and($message)->not->toContain($this->s->requestA->request_code);
        expect($stopA->fresh()->transport_route_id)->toBe($this->source->id);
    });

    test('FR-031: a un destino con solo su descargue sí se traspasa', function () {
        $target = $this->s->createRoute($this, $this->s->gestorUser, ($this->targetPayload)([$this->s->unloadPayload($this->s->plant1)]));

        tstTransfer($this, $this->s->gestorUser, $this->exclusiveSource, $target, [$this->exclusiveStop->id])->assertOk();

        expect(collect(tstStops($target))->pluck(1)->all())->toBe([$this->exclusiveStop->id, tstUnloads($target)->sole()->id]);
    });
});

describe('`transferable` en el detalle del recorrido (spec 016, R4)', function () {
    $transferable = fn ($test, User $actor, TransportRoute $route) => collect($test->actingAs($actor)->getJson("/api/admin/collection-routes/{$route->id}")->assertOk()->json('collection_route.stops'))
        ->mapWithKeys(fn (array $stop) => [$stop['id'] => $stop['transferable']])->all();

    test('R4: a quien gestiona, las recolecciones pendientes sin marcas ni manifiesto son traspasables; el descargue no', function () use ($transferable) {
        $stopA = tstPickup($this->source, $this->s->requestA->id);
        $stopB = tstPickup($this->source, $this->s->requestB->id);
        $unload = tstUnloads($this->source)->sole();

        expect($transferable($this, $this->s->gestorUser, $this->source))
            ->toBe([$stopA->id => true, $stopB->id => true, $unload->id => false]);
    });

    test('R4: no es traspasable con marca anulada, resultado, manifiesto anulado o borrado, o recepción', function (string $case) use ($transferable) {
        $stopA = tstPickup($this->source, $this->s->requestA->id);
        $stopB = tstPickup($this->source, $this->s->requestB->id);
        $schedule = $stopA->transportSchedule;

        match ($case) {
            'marca anulada' => (function () use ($stopA) {
                $this->source = tstStart($this, $this->s->gestorUser, $this->source);
                $this->s->arrive($this, $this->s->gestorUser, $this->source, $stopA)->assertOk();
                $this->s->voidCheckpoint($this, $this->s->gestorUser, $this->source, $stopA->checkpoints()->sole()->id)->assertOk();
            })(),
            'resultado' => $stopA->forceFill(['executed_by' => $this->s->gestorUser->id, 'executed_at' => now()])->save(),
            'manifiesto anulado' => ManifestLoad::factory()->create([
                'tenant_organization_id' => $this->s->gestor->id, 'transport_schedule_id' => $schedule->id,
                'transport_route_stop_id' => $stopA->id, 'is_active' => false,
            ]),
            'manifiesto borrado' => ManifestLoad::factory()->create([
                'tenant_organization_id' => $this->s->gestor->id, 'transport_schedule_id' => $schedule->id,
                'transport_route_stop_id' => $stopA->id,
            ])->delete(),
            'recepción' => UnloadReceptionGroupItem::factory()->create([
                'unload_reception_group_id' => UnloadReceptionGroup::factory()->create([
                    'unload_reception_id' => UnloadReception::factory()->create([
                        'transport_route_id' => $this->source->id, 'receiving_branch_id' => $this->s->plant1->id,
                        'transport_route_stop_id' => tstUnloads($this->source)->sole()->id, 'unload_request_id' => $this->sourceUnloadRequest->id,
                    ])->id,
                ])->id,
                'transport_schedule_item_id' => $schedule->items()->first()->id,
            ]),
        };

        $flags = $transferable($this, $this->s->gestorUser, $this->source);
        expect($flags[$stopA->id])->toBeFalse()
            ->and($flags[$stopB->id])->toBeTrue();
    })->with(['marca anulada', 'resultado', 'manifiesto anulado', 'manifiesto borrado', 'recepción']);

    test('R4: en un origen que no es Confirmado ni En ruta, nada es traspasable', function () use ($transferable) {
        $draft = $this->s->createRoute($this, $this->s->gestorUser, ($this->targetPayload)([$this->s->pickupPayload($this->requestD), $this->s->unloadPayload($this->s->plant1)]));

        expect(array_values($transferable($this, $this->s->gestorUser, $draft)))->each->toBeFalse();
    });

    test('contracts: a la tripulación vigente va en false; el personal de EcoLink sí lo recibe', function () use ($transferable) {
        $stopA = tstPickup($this->source, $this->s->requestA->id);

        expect(array_values($transferable($this, $this->s->driverUser, $this->source)))->each->toBeFalse()
            ->and($transferable($this, $this->s->staffUser(), $this->source)[$stopA->id])->toBeTrue();
    });

    test('sin N+1: las marcas, manifiestos y recepciones se consultan una vez por respuesta', function () {
        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = $query->sql;
        });

        $this->actingAs($this->s->gestorUser)->getJson("/api/admin/collection-routes/{$this->source->id}")->assertOk();

        // Una sola consulta de recepción para todas las paradas (no una por parada).
        expect(count(array_filter($queries, fn (string $sql) => str_contains($sql, 'unload_reception_group_items'))))->toBe(1);
    });
});
