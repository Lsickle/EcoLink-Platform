<?php

use App\Models\PlantReceptionSchedule;
use App\Models\PlantReceptionScheduleNotificationRecipient;
use App\Models\UnloadRequest;
use App\Models\UnloadRequestStatus;
use App\Notifications\ReceptionScheduleNotification;
use App\Services\PlantReceptionScheduleService;
use App\Services\ReceptionScheduleRecipientResolver;
use Illuminate\Support\Facades\Notification;
use Tests\Support\CollectionRouteScenario;

// Spec 012 (FR-018a, D4, D9, research R16, T061): el correo de la cita de una
// UR agrupada va a CADA Generador incluido, con lo suyo. Aislamiento:
// revisión de seguridad.

beforeEach(function () {
    Notification::fake();
    $this->s = CollectionRouteScenario::make($this);
    $this->plantUser = actorWithSeededRoles(['OPERACIONES'], $this->s->gestor->id);
    $this->generatorALogistics = actorWithSeededRoles(['LOGÍSTICA'], $this->s->generatorA->id);
});

function rgApprovedRouteRequest($test, array $stops, bool $subgestor = false): UnloadRequest
{
    $actor = $subgestor ? $test->s->subgestorUser : $test->s->gestorUser;
    $payload = $subgestor ? $test->s->subgestorRoutePayload($stops) : $test->s->routePayload($stops);
    $route = $test->s->createRoute($test, $actor, $payload);
    $test->s->confirmRoute($test, $actor, $route);

    $unloadRequest = UnloadRequest::query()->where('transport_route_id', $route->id)->sole();
    $unloadRequest->forceFill(['unload_request_status_id' => UnloadRequestStatus::query()->where('code', 'APPROVED')->value('id')])->save();

    return $unloadRequest->fresh();
}

function rgNotify($test, UnloadRequest $unloadRequest)
{
    $schedule = PlantReceptionSchedule::factory()->create([
        'tenant_organization_id' => $unloadRequest->tenant_organization_id,
        'unload_request_id' => $unloadRequest->id, 'receiving_branch_id' => $unloadRequest->receiving_branch_id,
        'scheduled_start_at' => now()->addDays(2)->setTime(13, 0), 'scheduled_end_at' => now()->addDays(2)->setTime(14, 0),
    ]);

    return PlantReceptionScheduleService::notify($schedule->fresh(), $test->plantUser);
}

test('R16: un destinatario por usuario LOGÍSTICA/ADMINISTRADOR de cada Generador, con su organización; el conductor sin organización', function () {
    $unloadRequest = rgApprovedRouteRequest($this, [
        $this->s->pickupPayload($this->s->requestA),
        $this->s->pickupPayload($this->s->requestB),
        $this->s->unloadPayload($this->s->plant1),
    ]);
    $this->s->driver->person->forceFill(['email' => 'conductor@example.com', 'is_active' => true])->save();

    $recipients = ReceptionScheduleRecipientResolver::resolve($unloadRequest->fresh());

    expect($recipients->where('recipient_organization_id', $this->s->generatorA->id)->pluck('email')->sort()->values()->all())
        ->toBe(collect([$this->s->generatorAUser->email, $this->generatorALogistics->email])->sort()->values()->all())
        ->and($recipients->where('recipient_organization_id', $this->s->generatorB->id)->pluck('email')->all())->toBe([$this->s->generatorBUser->email])
        ->and($recipients->firstWhere('email', 'conductor@example.com')['recipient_organization_id'])->toBeNull();

    $notification = rgNotify($this, $unloadRequest);
    expect(PlantReceptionScheduleNotificationRecipient::query()->where('notification_id', $notification->id)->whereNotNull('recipient_organization_id')->count())->toBe(3);
});

test('D4: cada Generador recibe su razón social y no la de los demás; el conductor ve "Varios"', function () {
    // Razones sociales fijas con apóstrofo y "&" (antes faker daba
    // "O'Connell" a veces y el test fallaba): el correo se compara ya
    // decodificado con `mailText()`.
    $this->s->generatorA->forceFill(['legal_name' => "O'Connell & Hijos S.A.S."])->save();
    $this->s->generatorB->forceFill(['legal_name' => "D'Amico Reciclaje Ltda."])->save();

    $unloadRequest = rgApprovedRouteRequest($this, [
        $this->s->pickupPayload($this->s->requestA),
        $this->s->pickupPayload($this->s->requestB),
        $this->s->unloadPayload($this->s->plant1),
    ]);
    $this->s->driver->person->forceFill(['email' => 'conductor@example.com', 'is_active' => true])->save();

    $notification = rgNotify($this, $unloadRequest);
    $mailFor = fn (string $email) => mailText((string) (new ReceptionScheduleNotification($notification->recipients()->where('email', $email)->sole()))->toMail(new stdClass)->render());

    $forA = $mailFor($this->s->generatorAUser->email);
    expect($forA)->toContain($this->s->generatorA->legal_name)
        ->not->toContain($this->s->generatorB->legal_name)
        ->toContain('Planta Mosquera');

    $forDriver = $mailFor('conductor@example.com');
    expect($forDriver)->toContain('Varios')
        ->not->toContain($this->s->generatorA->legal_name);
});

test('D9: en la cadena el correo del Generador no trae nombre, dirección ni organización de la planta', function () {
    $unloadRequest = rgApprovedRouteRequest($this, [
        $this->s->pickupPayload($this->s->requestC),
        $this->s->unloadPayload($this->s->plant1),
    ], subgestor: true);

    $notification = rgNotify($this, $unloadRequest);
    $recipient = $notification->recipients()->where('recipient_organization_id', $this->s->generatorC->id)->firstOrFail();
    $mail = mailText((string) (new ReceptionScheduleNotification($recipient))->toMail(new stdClass)->render());

    expect($mail)->not->toContain('Planta Mosquera')
        ->not->toContain((string) $this->s->plant1->address)
        ->not->toContain($this->s->gestor->legal_name)
        ->toContain($this->s->generatorC->legal_name);
});

test('las UR viejas (sin recorrido) conservan sus destinatarios de la spec 010', function () {
    $unloadRequest = UnloadRequest::factory()->create([
        'origin_branch_id' => $this->s->branchA->id,
        'unload_request_status_id' => UnloadRequestStatus::query()->where('code', 'APPROVED')->value('id'),
    ]);

    $recipients = ReceptionScheduleRecipientResolver::resolve($unloadRequest);

    expect($recipients->pluck('email')->all())->toContain($this->s->generatorAUser->email)
        ->and($recipients->first())->not->toHaveKey('recipient_organization_id');
});
