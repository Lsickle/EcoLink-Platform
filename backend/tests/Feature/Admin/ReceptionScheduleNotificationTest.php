<?php

use App\Models\Branch;
use App\Models\ManifestUnload;
use App\Models\Organization;
use App\Models\PlantReceptionSchedule;
use App\Models\PlantReceptionScheduleNotification;
use App\Models\PlantReceptionScheduleNotificationRecipient as Recipient;
use App\Models\TransportPersonnel;
use App\Models\UnloadRequest;
use App\Models\UnloadRequestStatus;
use App\Models\User;
use App\Models\WorkflowLog;
use App\Notifications\ReceptionScheduleNotification;
use Carbon\Carbon;
use Database\Seeders\OrganizationStatusSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\PlatformOrganizationSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\UnloadRequestStatusSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;

// Spec 010 (US2, decisiones 7, 8, 9 y 13; FR-014 a FR-018): "Notificar
// agendamiento" por correo, el registro de cada envío y la cancelación con
// correo. Prefijo `rsn`.

beforeEach(function () {
    $this->seed(OrganizationStatusSeeder::class);
    $this->seed(PlatformOrganizationSeeder::class);
    $this->seed(RoleSeeder::class);
    $this->seed(PermissionSeeder::class);
    $this->seed(RolePermissionSeeder::class);
    $this->seed(UnloadRequestStatusSeeder::class);
});

/**
 * Solicitud de autotransporte Aprobada de un Generador con 2 destinatarios
 * (Logística y Administrador) y conductor con correo, hacia la sede de una
 * planta en Bogotá. La cita queda en Borrador, 2 días adelante de 13:00 a
 * 14:00 UTC (08:00 a 09:00 en Bogotá).
 *
 * @return array{request: UnloadRequest, schedule: PlantReceptionSchedule, plant: User, generatorActor: User, generator: Organization, receiver: Organization, branch: Branch}
 */
function rsnScenario(bool $withRecipients = true): array
{
    $generator = Organization::factory()->create(['legal_name' => 'Industrias Metálicas']);
    $receiver = Organization::factory()->create(['timezone' => 'America/Bogota']);
    $branch = Branch::factory()->create([
        'organization_id' => $receiver->id, 'name' => 'Planta Norte', 'address' => 'Calle 80 # 10-20',
    ]);

    $generatorActor = actorWithSeededRoles(['LOGÍSTICA'], $generator->id);
    $generatorActor->forceFill(['email' => 'logistica@immetal.com'])->save();

    $driver = TransportPersonnel::factory()->create(['organization_id' => $generator->id]);
    $driver->person->forceFill(['first_name' => 'Rigoberto', 'last_name' => 'Conductor', 'email' => 'rigo@correo.co'])->save();

    $request = UnloadRequest::factory()->create([
        'tenant_organization_id' => $generator->id,
        'carrier_organization_id' => $generator->id,
        'origin_branch_id' => Branch::factory()->create(['organization_id' => $generator->id])->id,
        'receiving_branch_id' => $branch->id,
        'service_modality' => UnloadRequest::MODALITY_SELF_TRANSPORT,
        'transport_personnel_id' => $driver->id,
        'unload_request_status_id' => UnloadRequestStatus::query()->where('code', 'APPROVED')->value('id'),
    ]);
    $request->forceFill(['target_organization_id' => $receiver->id])->save();

    if ($withRecipients) {
        actorWithSeededRoles(['ADMINISTRADOR'], $generator->id)->forceFill(['email' => 'admin@immetal.com'])->save();
    } else {
        $generatorActor->forceFill(['is_active' => false])->save();
        $driver->person->forceFill(['email' => null])->save();
    }

    $plant = actorWithSeededRoles(['OPERACIONES'], $receiver->id);
    $start = now()->addDays(2)->setTime(13, 0);

    $scheduleId = test()->actingAs($plant)->postJson("/api/admin/unload-requests/{$request->id}/reception-schedule", [
        'scheduled_date' => $start->toDateString(),
        'scheduled_start_at' => $start->toIso8601String(),
        'scheduled_end_at' => $start->copy()->addHour()->toIso8601String(),
    ])->assertCreated()->json('plant_reception_schedule.id');

    return [
        'request' => $request->fresh(), 'schedule' => PlantReceptionSchedule::query()->findOrFail($scheduleId),
        'plant' => $plant, 'generatorActor' => $generatorActor, 'generator' => $generator, 'receiver' => $receiver, 'branch' => $branch,
    ];
}

function rsnNotify(PlantReceptionSchedule $schedule, User $actor)
{
    return test()->actingAs($actor)->postJson("/api/admin/plant-reception-schedules/{$schedule->id}/notify");
}

function rsnMove(PlantReceptionSchedule $schedule, User $actor, int $daysAhead, int $hour): void
{
    $start = now()->addDays($daysAhead)->setTime($hour, 0);

    test()->actingAs($actor)->patchJson("/api/admin/plant-reception-schedules/{$schedule->id}", [
        'scheduled_date' => $start->toDateString(),
        'scheduled_start_at' => $start->toIso8601String(),
        'scheduled_end_at' => $start->copy()->addHour()->toIso8601String(),
    ])->assertOk();
}

/** HTML renderizado del correo que recibiría el destinatario. */
function rsnMailHtml(Recipient $recipient): string
{
    return (string) (new ReceptionScheduleNotification($recipient))->toMail(new AnonymousNotifiable)->render();
}

/** Texto plano del correo que recibiría el destinatario. */
function rsnMailText(Recipient $recipient): string
{
    $mail = (new ReceptionScheduleNotification($recipient))->toMail(new AnonymousNotifiable);

    return $mail->subject."\n".implode("\n", [...$mail->introLines, ...$mail->outroLines]);
}

// =====================================================================
// T021 -- notificar (POST …/notify)
// =====================================================================

test('spec 010 FR-014, decisión 7: notificar un Borrador lo pasa a Programada, registra el envío y encola un correo por destinatario', function () {
    Notification::fake();
    $s = rsnScenario();

    $response = rsnNotify($s['schedule'], $s['plant'])->assertOk()
        ->assertJsonPath('plant_reception_schedule.status', PlantReceptionSchedule::STATUS_SCHEDULED)
        ->assertJsonPath('plant_reception_schedule.has_unnotified_changes', false)
        ->assertJsonPath('notification.kind', PlantReceptionScheduleNotification::KIND_SCHEDULED)
        ->assertJsonPath('notification.previous_start_at', null);

    $schedule = $s['schedule']->fresh();
    $notification = PlantReceptionScheduleNotification::query()->where('plant_reception_schedule_id', $schedule->id)->sole();

    expect($schedule->last_notified_at)->not->toBeNull()
        ->and($schedule->last_notified_by)->toBe($s['plant']->id)
        ->and($schedule->last_notified_start_at->equalTo($schedule->scheduled_start_at))->toBeTrue()
        ->and($schedule->last_notified_end_at->equalTo($schedule->scheduled_end_at))->toBeTrue()
        ->and($notification->notified_by)->toBe($s['plant']->id)
        ->and($notification->tenant_organization_id)->toBe($s['receiver']->id)
        ->and($notification->recipients->pluck('email')->all())->toBe(['logistica@immetal.com', 'admin@immetal.com', 'rigo@correo.co'])
        ->and($notification->recipients->pluck('status')->unique()->all())->toBe([Recipient::STATUS_QUEUED])
        ->and(WorkflowLog::query()->where('process_id', $schedule->id)->where('event_code', 'PLANT_RECEPTION_SCHEDULE_NOTIFIED')
            ->where('previous_status', PlantReceptionSchedule::STATUS_DRAFT)->where('new_status', PlantReceptionSchedule::STATUS_SCHEDULED)->exists())->toBeTrue();

    Notification::assertSentTimes(ReceptionScheduleNotification::class, 3);
    Notification::assertSentOnDemand(ReceptionScheduleNotification::class, fn ($notification, $channels, $notifiable) => $notifiable->routes['mail'] === 'rigo@correo.co');

    // Los correos viajan enmascarados (contracts/api.md).
    expect(collect($response->json('notification.recipients'))->pluck('email')->all())->toBe(['l***@immetal.com', 'a***@immetal.com', 'r***@correo.co']);
});

test('spec 010 FR-005, FR-014: mover una Programada la marca; volver a notificar envía un CAMBIO con el horario anterior y limpia la marca', function () {
    Notification::fake();
    $s = rsnScenario();
    rsnNotify($s['schedule'], $s['plant'])->assertOk();
    $notifiedStart = $s['schedule']->fresh()->scheduled_start_at;

    rsnMove($s['schedule']->fresh(), $s['plant'], 3, 15);
    expect($s['schedule']->fresh()->has_unnotified_changes)->toBeTrue();

    rsnNotify($s['schedule']->fresh(), $s['plant'])->assertOk()
        ->assertJsonPath('notification.kind', PlantReceptionScheduleNotification::KIND_CHANGED)
        ->assertJsonPath('plant_reception_schedule.has_unnotified_changes', false);

    $changed = PlantReceptionScheduleNotification::query()->where('kind', PlantReceptionScheduleNotification::KIND_CHANGED)->sole();
    $schedule = $s['schedule']->fresh();

    expect($changed->previous_start_at->equalTo($notifiedStart))->toBeTrue()
        ->and($changed->slot_start_at->equalTo($schedule->scheduled_start_at))->toBeTrue()
        ->and($schedule->last_notified_start_at->equalTo($schedule->scheduled_start_at))->toBeTrue();

    Notification::assertSentTimes(ReceptionScheduleNotification::class, 6);
});

test('spec 010 US2 escenario 6: reenviar una Programada sin cambios repite el agendamiento (kind SCHEDULED)', function () {
    Notification::fake();
    $s = rsnScenario();
    rsnNotify($s['schedule'], $s['plant'])->assertOk();

    rsnNotify($s['schedule']->fresh(), $s['plant'])->assertOk()
        ->assertJsonPath('notification.kind', PlantReceptionScheduleNotification::KIND_SCHEDULED)
        ->assertJsonPath('notification.previous_start_at', null);

    expect(PlantReceptionScheduleNotification::query()->count())->toBe(2);
});

test('spec 010 FR-016: sin destinatarios con correo responde 422 y no cambia el estado', function () {
    Notification::fake();
    $s = rsnScenario(withRecipients: false);

    rsnNotify($s['schedule'], $s['plant'])->assertUnprocessable()
        ->assertJsonValidationErrors('recipients')
        ->assertJsonPath('errors.recipients.0', 'No hay destinatarios con correo para notificar este agendamiento.');

    expect($s['schedule']->fresh()->status)->toBe(PlantReceptionSchedule::STATUS_DRAFT)
        ->and(PlantReceptionScheduleNotification::query()->count())->toBe(0);
    Notification::assertNothingSent();
});

test('spec 010 FR-020: notificar responde 409 si la cita cambió mientras tanto', function () {
    Notification::fake();
    $s = rsnScenario();
    $reads = 0;
    $id = $s['schedule']->id;
    $other = now()->addDays(6)->setTime(9, 0);
    PlantReceptionSchedule::retrieved(function (PlantReceptionSchedule $model) use (&$reads, $id, $other) {
        if ($model->id === $id && ++$reads === 1) {
            DB::table('plant_reception_schedules')->where('id', $id)->update(['scheduled_start_at' => $other, 'scheduled_end_at' => $other->copy()->addHour()]);
        }
    });

    rsnNotify($s['schedule'], $s['plant'])->assertStatus(409);

    expect(PlantReceptionScheduleNotification::query()->count())->toBe(0);
    Notification::assertNothingSent();
});

test('spec 010 FR-002: el lado que pide y un tercero reciben 403 al notificar', function () {
    Notification::fake();
    $s = rsnScenario();

    rsnNotify($s['schedule'], $s['generatorActor'])->assertForbidden();
    rsnNotify($s['schedule'], actorWithSeededRoles(['OPERACIONES'], Organization::factory()->create()->id))->assertForbidden();

    Notification::assertNothingSent();
});

test('spec 010: notificar una cita cancelada responde 422', function () {
    Notification::fake();
    $s = rsnScenario();
    DB::table('plant_reception_schedules')->where('id', $s['schedule']->id)->update(['status' => PlantReceptionSchedule::STATUS_CANCELLED, 'is_active' => false]);

    rsnNotify($s['schedule'], $s['plant'])->assertUnprocessable()->assertJsonValidationErrors('status');
});

test('spec 010 decisión 10: en la cadena el Subgestor recibe el correo y ve la cita Programada', function () {
    Notification::fake();
    $s = rsnScenario();
    $subgestor = Organization::factory()->create();
    $s['request']->forceFill(['target_organization_id' => $subgestor->id])->save();
    $subgestorActor = actorWithSeededRoles(['OPERACIONES'], $subgestor->id);
    $subgestorActor->forceFill(['email' => 'operaciones@subgestor.co'])->save();

    rsnNotify($s['schedule'], $s['plant'])->assertOk();

    $sources = PlantReceptionScheduleNotification::query()->sole()->recipients->pluck('source', 'email')->all();
    expect($sources['operaciones@subgestor.co'])->toBe(Recipient::SOURCE_INTERMEDIARY);

    $this->actingAs($subgestorActor)->getJson("/api/admin/unload-requests/{$s['request']->id}/reception-schedule")
        ->assertOk()->assertJsonPath('plant_reception_schedule.status', PlantReceptionSchedule::STATUS_SCHEDULED);
});

// =====================================================================
// T022 -- contenido del correo y registro del resultado
// =====================================================================

test('spec 010 FR-015, R5: el correo trae solicitud, Generador, sede con dirección, día y horas en la zona de la planta y el texto de desacuerdo', function () {
    Notification::fake();
    $s = rsnScenario();
    rsnNotify($s['schedule'], $s['plant'])->assertOk();
    $recipient = Recipient::query()->where('email', 'logistica@immetal.com')->sole();
    $localDay = Carbon::parse($s['schedule']->scheduled_start_at)->setTimezone('America/Bogota')->locale('es')->isoFormat('dddd D [de] MMMM [de] YYYY');

    $text = rsnMailText($recipient);

    expect($text)->toContain('Cita de recepción programada — '.$s['request']->request_number)
        ->toContain('Industrias Metálicas')
        ->toContain('Planta Norte')
        // `#` va escapado (escapeMarkdown) y se muestra literal.
        ->toContain('Calle 80 # 10-20')
        ->toContain($localDay)
        ->toContain('de 08:00 a 09:00')
        ->toContain('America/Bogota')
        ->toContain('Si no está de acuerdo, comuníquese directamente con la planta receptora.')
        // FR-015: sin datos del conductor.
        ->not->toContain('Rigoberto')
        ->not->toContain('rigo@correo.co');
});

test('spec 010 FR-015: el correo de un cambio dice el horario anterior', function () {
    Notification::fake();
    $s = rsnScenario();
    rsnNotify($s['schedule'], $s['plant'])->assertOk();
    rsnMove($s['schedule']->fresh(), $s['plant'], 3, 15);
    rsnNotify($s['schedule']->fresh(), $s['plant'])->assertOk();

    $recipient = PlantReceptionScheduleNotification::query()->where('kind', PlantReceptionScheduleNotification::KIND_CHANGED)->sole()->recipients->first();
    $text = rsnMailText($recipient);

    expect($text)->toContain('Cita de recepción modificada — '.$s['request']->request_number)
        ->toContain('Horario anterior')
        ->toContain('de 08:00 a 09:00')
        ->toContain('de 10:00 a 11:00');
});

test('spec 010 R5: el texto escrito por otras organizaciones se escapa (escapeMarkdown)', function () {
    Notification::fake();
    $s = rsnScenario();
    $s['generator']->forceFill(['legal_name' => 'Evil [clic](http://malo.example)'])->save();
    $s['branch']->forceFill(['name' => 'Sede *falsa*'])->save();
    rsnNotify($s['schedule'], $s['plant'])->assertOk();

    // Plantilla EcoLink 360 (2026-11-08): los datos van en una tabla que
    // `MailBlock` escapa como HTML; se verifica el correo renderizado.
    $html = rsnMailHtml(Recipient::query()->firstOrFail());

    expect($html)->not->toMatch('/<a\s[^>]*malo\.example/')
        ->not->toContain('<em>falsa</em>')
        ->toContain('Evil [clic](http://malo.example)')
        ->toContain('Sede *falsa*');
});

test('spec 010 FR-017, R3: al enviarse el correo el destinatario queda SENT (listener de NotificationSent)', function () {
    $s = rsnScenario();

    // Cola `sync` y mailer `array` en tests: el correo se envía de verdad.
    rsnNotify($s['schedule'], $s['plant'])->assertOk();

    $recipients = PlantReceptionScheduleNotification::query()->sole()->recipients;

    expect($recipients->pluck('status')->unique()->all())->toBe([Recipient::STATUS_SENT])
        ->and($recipients->every(fn (Recipient $recipient) => $recipient->sent_at !== null))->toBeTrue();
});

test('spec 010 FR-017: si el correo falla el destinatario queda FAILED con el error y la cita sigue Programada', function () {
    Notification::fake();
    $s = rsnScenario();
    rsnNotify($s['schedule'], $s['plant'])->assertOk();
    $recipient = Recipient::query()->where('email', 'admin@immetal.com')->sole();

    (new ReceptionScheduleNotification($recipient))->failed(new RuntimeException('Conexión SMTP rechazada'));

    $recipient->refresh();

    expect($recipient->status)->toBe(Recipient::STATUS_FAILED)
        ->and($recipient->failed_at)->not->toBeNull()
        ->and($recipient->error)->toBe(Recipient::ERROR_UNKNOWN)
        ->and($s['schedule']->fresh()->status)->toBe(PlantReceptionSchedule::STATUS_SCHEDULED);

    // Se puede volver a notificar.
    rsnNotify($s['schedule']->fresh(), $s['plant'])->assertOk();
});

dataset('fallos de envío', [
    'autenticación SMTP' => [fn () => new TransportException('Failed to authenticate on SMTP server with username "smtp-user@ecolink.co" using the following authenticators: "LOGIN".', 535), Recipient::ERROR_TRANSPORT_AUTH],
    'destinatario rechazado' => [fn () => new UnexpectedResponseException('Expected response code "250/251/252" but got code "550", with message "550 5.1.1 <admin@immetal.com>: Recipient address rejected".', 550), Recipient::ERROR_RECIPIENT_REJECTED],
    'base de datos de la cola' => [fn () => new QueryException('pgsql', 'insert into "jobs" ("payload") values (?)', ['{"secreto":"x"}'], new PDOException('SQLSTATE[08006] connection refused')), Recipient::ERROR_QUEUE_UNAVAILABLE],
    'otro' => [fn () => new LogicException('algo raro con admin@immetal.com'), Recipient::ERROR_UNKNOWN],
]);

test('spec 010 T033a (M1): un fallo guarda solo un código genérico, sin usuario SMTP, correos ni SQL', function (Closure $exception, string $code) {
    Notification::fake();
    $s = rsnScenario();
    rsnNotify($s['schedule'], $s['plant'])->assertOk();
    $recipient = Recipient::query()->where('email', 'admin@immetal.com')->sole();

    (new ReceptionScheduleNotification($recipient))->failed($exception());

    expect($recipient->refresh()->error)->toBe($code)
        ->not->toContain('@')
        ->not->toContain('insert');
})->with('fallos de envío');

test('spec 010 T033a (M1): el historial muestra el código como texto legible en español', function () {
    Notification::fake();
    $s = rsnScenario();
    rsnNotify($s['schedule'], $s['plant'])->assertOk();
    $recipient = Recipient::query()->where('email', 'admin@immetal.com')->sole();
    (new ReceptionScheduleNotification($recipient))->failed(new UnexpectedResponseException('550 rejected', 550));

    $presented = collect($this->actingAs($s['plant'])->getJson("/api/admin/plant-reception-schedules/{$s['schedule']->id}/notifications")
        ->assertOk()->json('notifications.0.recipients'))->firstWhere('status', Recipient::STATUS_FAILED);

    expect($presented['error_code'])->toBe(Recipient::ERROR_RECIPIENT_REJECTED)
        ->and($presented['error'])->toBe('El servidor de correo rechazó la dirección del destinatario.');
});

test('spec 010 FR-017, T033a: un error al encolar un correo no revierte la cita y queda FAILED con QUEUE_UNAVAILABLE', function () {
    $s = rsnScenario();
    Notification::shouldReceive('send')->andThrow(new RuntimeException('Cola caída en redis://usuario:clave@host'));

    rsnNotify($s['schedule'], $s['plant'])->assertOk();

    expect($s['schedule']->fresh()->status)->toBe(PlantReceptionSchedule::STATUS_SCHEDULED)
        ->and(Recipient::query()->pluck('status')->unique()->all())->toBe([Recipient::STATUS_FAILED])
        ->and(Recipient::query()->pluck('error')->unique()->all())->toBe([Recipient::ERROR_QUEUE_UNAVAILABLE]);
});

// =====================================================================
// T033b (M2) -- límite de tasa de notificar, quitar y crear
// =====================================================================

test('spec 010 T033b (M2): notificar la misma cita más de 3 veces por minuto responde 429 con mensaje en español', function () {
    Notification::fake();
    $s = rsnScenario();

    foreach (range(1, 3) as $attempt) {
        rsnNotify($s['schedule']->fresh(), $s['plant'])->assertOk();
    }

    rsnNotify($s['schedule']->fresh(), $s['plant'])->assertStatus(429)
        ->assertHeader('Retry-After')
        ->assertJsonPath('message', 'Demasiadas acciones sobre esta cita de recepción. Espere un momento e intente de nuevo.');

    expect(PlantReceptionScheduleNotification::query()->count())->toBe(3)
        // El frontend corre en otro origen: el header debe estar expuesto por CORS.
        ->and(config('cors.exposed_headers'))->toContain('Retry-After');
});

test('spec 010 T033b (M2): el límite por cita no bloquea a otra cita del mismo usuario', function () {
    Notification::fake();
    $s = rsnScenario();
    // Otra solicitud del mismo Generador hacia la misma planta, con su cita.
    $otherRequest = $s['request']->replicate(['uuid', 'request_number']);
    $otherRequest->forceFill(['request_number' => 'SOL-OTRA-'.$s['request']->id, 'target_organization_id' => $s['receiver']->id])->save();
    $start = now()->addDays(5)->setTime(13, 0);
    $otherId = $this->actingAs($s['plant'])->postJson("/api/admin/unload-requests/{$otherRequest->id}/reception-schedule", [
        'scheduled_date' => $start->toDateString(),
        'scheduled_start_at' => $start->toIso8601String(),
        'scheduled_end_at' => $start->copy()->addHour()->toIso8601String(),
    ])->assertCreated()->json('plant_reception_schedule.id');

    foreach (range(1, 3) as $attempt) {
        rsnNotify($s['schedule']->fresh(), $s['plant'])->assertOk();
    }

    rsnNotify(PlantReceptionSchedule::query()->findOrFail($otherId), $s['plant'])->assertOk();
});

test('spec 010 T033b (M2): crear y quitar la cita también tienen límite de tasa', function () {
    $routes = collect(app('router')->getRoutes()->getRoutes())->keyBy(fn ($route) => $route->getName());

    foreach (['admin.unload-requests.reception-schedule.store', 'admin.plant-reception-schedules.destroy', 'admin.plant-reception-schedules.notify'] as $name) {
        expect($routes[$name]->gatherMiddleware())->toContain('throttle:reception-schedule-notify');
    }
});

// =====================================================================
// T033c (B2) -- revalidar la solicitud dentro del bloqueo
// =====================================================================

dataset('acciones sobre la cita', [
    'notificar' => ['notify'],
    'mover' => ['move'],
    'cancelar' => ['cancel'],
]);

function rsnAct(string $action, array $s)
{
    $schedule = $s['schedule']->fresh();

    return match ($action) {
        'notify' => rsnNotify($schedule, $s['plant']),
        'move' => test()->actingAs($s['plant'])->patchJson("/api/admin/plant-reception-schedules/{$schedule->id}", [
            'scheduled_date' => now()->addDays(4)->toDateString(),
            'scheduled_start_at' => now()->addDays(4)->setTime(13, 0)->toIso8601String(),
            'scheduled_end_at' => now()->addDays(4)->setTime(14, 0)->toIso8601String(),
        ]),
        'cancel' => test()->actingAs($s['plant'])->deleteJson("/api/admin/plant-reception-schedules/{$schedule->id}"),
    };
}

test('spec 010 T033c (B2): si la solicitud dejó de estar Aprobada, la acción responde 422 y la cita no cambia', function (string $action) {
    Notification::fake();
    $s = rsnScenario();
    rsnNotify($s['schedule'], $s['plant'])->assertOk();
    $before = $s['schedule']->fresh();
    DB::table('unload_requests')->where('id', $s['request']->id)
        ->update(['unload_request_status_id' => UnloadRequestStatus::query()->where('code', 'REJECTED')->value('id')]);

    rsnAct($action, $s)->assertUnprocessable()->assertJsonValidationErrors('unload_request_id');

    $after = $s['schedule']->fresh();
    expect($after->status)->toBe($before->status)
        ->and($after->scheduled_start_at->equalTo($before->scheduled_start_at))->toBeTrue()
        ->and(PlantReceptionScheduleNotification::query()->count())->toBe(1);
})->with('acciones sobre la cita');

test('spec 010 T033c (B2): con un manifiesto de descargue activo la acción responde 422', function (string $action) {
    Notification::fake();
    $s = rsnScenario();
    rsnNotify($s['schedule'], $s['plant'])->assertOk();
    ManifestUnload::factory()->create([
        'unload_request_id' => $s['request']->id,
        'receiving_branch_id' => $s['branch']->id,
        'receiving_organization_id' => $s['receiver']->id,
        'tenant_organization_id' => $s['receiver']->id,
        'is_active' => true,
    ]);

    rsnAct($action, $s)->assertUnprocessable()
        ->assertJsonPath('errors.unload_request_id.0', 'La solicitud ya tiene un manifiesto de descargue activo: la cita de recepción no se puede cambiar.');

    expect(PlantReceptionScheduleNotification::query()->count())->toBe(1);
})->with('acciones sobre la cita');

// =====================================================================
// T033h (S1) -- espacio en blanco de otras organizaciones
// =====================================================================

test('spec 010 T033h (S1): los saltos de línea y espacios de otras organizaciones se normalizan en el correo', function () {
    Notification::fake();
    $s = rsnScenario();
    $s['generator']->forceFill(['legal_name' => "Industrias\n\n## Pague aquí\t  ya"])->save();
    $s['branch']->forceFill(['address' => "Calle 1\r\n\r\nOtra línea"])->save();
    rsnNotify($s['schedule'], $s['plant'])->assertOk();

    $text = rsnMailText(Recipient::query()->firstOrFail());

    expect($text)->toContain('Industrias ## Pague aquí ya')
        ->toContain('Calle 1 Otra línea')
        ->not->toContain("\n\n## Pague")
        ->and(rsnMailHtml(Recipient::query()->firstOrFail()))->not->toContain('<h2');
});

// =====================================================================
// T024 -- quitar una Programada: cancelar y notificar (decisión 13, FR-018)
// =====================================================================

test('spec 010 decisión 13, FR-018: quitar una Programada la cancela y envía el correo de cancelación en el mismo paso', function () {
    Notification::fake();
    $s = rsnScenario();
    rsnNotify($s['schedule'], $s['plant'])->assertOk();

    $this->actingAs($s['plant'])->deleteJson("/api/admin/plant-reception-schedules/{$s['schedule']->id}")
        ->assertOk()
        ->assertJsonPath('plant_reception_schedule.status', PlantReceptionSchedule::STATUS_CANCELLED)
        ->assertJsonPath('plant_reception_schedule.is_active', false)
        ->assertJsonPath('notification.kind', PlantReceptionScheduleNotification::KIND_CANCELLED);

    $schedule = $s['schedule']->fresh();
    $cancellation = PlantReceptionScheduleNotification::query()->where('kind', PlantReceptionScheduleNotification::KIND_CANCELLED)->sole();

    expect($schedule->cancelled_at)->not->toBeNull()
        ->and($schedule->cancelled_by)->toBe($s['plant']->id)
        ->and($s['request']->fresh()->activeReceptionSchedule)->toBeNull()
        ->and($cancellation->recipients)->toHaveCount(3)
        ->and(rsnMailText($cancellation->recipients->first()))->toContain('Cita de recepción cancelada — '.$s['request']->request_number)
        ->and(WorkflowLog::query()->where('process_id', $schedule->id)->where('event_code', 'PLANT_RECEPTION_SCHEDULE_CANCELLED')->exists())->toBeTrue();

    Notification::assertSentTimes(ReceptionScheduleNotification::class, 6);

    // La solicitud vuelve a poder programarse.
    $start = now()->addDays(4)->setTime(13, 0);
    $this->actingAs($s['plant'])->postJson("/api/admin/unload-requests/{$s['request']->id}/reception-schedule", [
        'scheduled_date' => $start->toDateString(),
        'scheduled_start_at' => $start->toIso8601String(),
        'scheduled_end_at' => $start->copy()->addHour()->toIso8601String(),
    ])->assertCreated();
});

test('spec 010 FR-018: la cancelación se notifica con el horario que conoce el Generador, aunque haya cambios sin notificar', function () {
    Notification::fake();
    $s = rsnScenario();
    rsnNotify($s['schedule'], $s['plant'])->assertOk();
    $known = $s['schedule']->fresh()->last_notified_start_at;
    rsnMove($s['schedule']->fresh(), $s['plant'], 3, 15);

    $this->actingAs($s['plant'])->deleteJson("/api/admin/plant-reception-schedules/{$s['schedule']->id}")->assertOk();

    expect(PlantReceptionScheduleNotification::query()->where('kind', PlantReceptionScheduleNotification::KIND_CANCELLED)->sole()->slot_start_at->equalTo($known))->toBeTrue();
});

test('spec 010 FR-018: sin destinatarios no se cancela la Programada (422)', function () {
    Notification::fake();
    $s = rsnScenario();
    rsnNotify($s['schedule'], $s['plant'])->assertOk();
    // Ya no queda nadie a quien avisar.
    User::query()->where('tenant_organization_id', $s['generator']->id)->update(['is_active' => false]);
    $s['request']->transportPersonnel->person->forceFill(['email' => null])->save();

    $this->actingAs($s['plant'])->deleteJson("/api/admin/plant-reception-schedules/{$s['schedule']->id}")
        ->assertUnprocessable()->assertJsonValidationErrors('recipients');

    expect($s['schedule']->fresh()->status)->toBe(PlantReceptionSchedule::STATUS_SCHEDULED)
        ->and($s['schedule']->fresh()->is_active)->toBeTrue();
});

test('spec 010: quitar una cita ya cancelada responde 422', function () {
    Notification::fake();
    $s = rsnScenario();
    rsnNotify($s['schedule'], $s['plant'])->assertOk();
    $this->actingAs($s['plant'])->deleteJson("/api/admin/plant-reception-schedules/{$s['schedule']->id}")->assertOk();

    $this->actingAs($s['plant'])->deleteJson("/api/admin/plant-reception-schedules/{$s['schedule']->id}")
        ->assertUnprocessable()->assertJsonValidationErrors('status');
});

// =====================================================================
// T025 -- historial de envíos (GET …/notifications)
// =====================================================================

test('spec 010 T025: la planta ve el historial de envíos en orden descendente, con destinatarios enmascarados', function () {
    Notification::fake();
    $s = rsnScenario();
    rsnNotify($s['schedule'], $s['plant'])->assertOk();
    rsnMove($s['schedule']->fresh(), $s['plant'], 3, 15);
    rsnNotify($s['schedule']->fresh(), $s['plant'])->assertOk();

    $notifications = $this->actingAs($s['plant'])->getJson("/api/admin/plant-reception-schedules/{$s['schedule']->id}/notifications")
        ->assertOk()->json('notifications');

    expect($notifications)->toHaveCount(2)
        ->and($notifications[0]['kind'])->toBe(PlantReceptionScheduleNotification::KIND_CHANGED)
        ->and($notifications[1]['kind'])->toBe(PlantReceptionScheduleNotification::KIND_SCHEDULED)
        ->and($notifications[0]['recipients'][0])->toHaveKeys(['email', 'source', 'status', 'sent_at', 'failed_at', 'error'])
        ->and($notifications[0]['recipients'][0]['email'])->toBe('l***@immetal.com')
        ->and($notifications[0])->not->toHaveKey('notified_by');
});

test('spec 010 T025: el personal de EcoLink ve los correos completos', function () {
    Notification::fake();
    $s = rsnScenario();
    rsnNotify($s['schedule'], $s['plant'])->assertOk();
    $platform = Organization::query()->where('is_platform_tenant', true)->firstOrFail();
    $staff = actorWithSeededRoles(['OPERACIONES'], $platform->id);

    $this->actingAs($staff)->getJson("/api/admin/plant-reception-schedules/{$s['schedule']->id}/notifications")
        ->assertOk()->assertJsonPath('notifications.0.recipients.0.email', 'logistica@immetal.com');
});

test('spec 010 T025: el lado que pide y un tercero reciben 403 en el historial de envíos', function () {
    Notification::fake();
    $s = rsnScenario();
    rsnNotify($s['schedule'], $s['plant'])->assertOk();

    $this->actingAs($s['generatorActor'])->getJson("/api/admin/plant-reception-schedules/{$s['schedule']->id}/notifications")->assertForbidden();
    $this->actingAs(actorWithSeededRoles(['OPERACIONES'], Organization::factory()->create()->id))
        ->getJson("/api/admin/plant-reception-schedules/{$s['schedule']->id}/notifications")->assertForbidden();
});
