<?php

use App\Models\Conciliation;
use App\Models\UnloadReceptionGroup;
use App\Models\User;
use App\Notifications\ConciliationAgreedNotification;
use App\Notifications\ConciliationAwaitingResponseNotification;
use App\Notifications\ConciliationMail;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Http\UploadedFile;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Support\ConciliationScenario;

// Spec 019 (US1, T012; contracts §8, research R8): correos de la
// conciliación (FR-024, FR-025).

const CNT_REASON = 'Motivo [con enlace](http://phishing.test) y dato sensible 555-1234';

beforeEach(function () {
    Notification::fake();
    Storage::fake(config('filesystems.default'));
    $this->c = ConciliationScenario::make($this);
});

function cntOpen($test, User $actor, UnloadReceptionGroup $group, string $quantity = '95.5'): TestResponse
{
    return $test->actingAs($actor)->post('/api/admin/conciliations', [
        'unload_reception_group_id' => $group->id, 'quantity_kg' => $quantity, 'reason' => CNT_REASON,
    ], ['Accept' => 'application/json']);
}

function cntConciliation(TestResponse $response): Conciliation
{
    return Conciliation::query()->where('uuid', $response->json('data.uuid'))->sole();
}

function cntCounter($test, User $actor, Conciliation $conciliation, string $quantity = '92'): TestResponse
{
    return $test->actingAs($actor)->post("/api/admin/conciliations/{$conciliation->uuid}/counter", [
        'proposal_uuid' => $conciliation->fresh()->pendingProposal()->sole()->uuid, 'quantity_kg' => $quantity, 'reason' => CNT_REASON,
    ], ['Accept' => 'application/json']);
}

function cntAccept($test, User $actor, Conciliation $conciliation): TestResponse
{
    return $test->actingAs($actor)->postJson("/api/admin/conciliations/{$conciliation->uuid}/accept", [
        'proposal_uuid' => $conciliation->fresh()->pendingProposal()->sole()->uuid,
    ]);
}

function cntMailText(MailMessage $mail): string
{
    return implode(' ', array_map(fn ($line) => (string) $line, [$mail->subject, ...$mail->introLines, ...$mail->outroLines]));
}

test('spec 019 FR-024: al abrir, ConciliationAwaitingResponseNotification a quienes tienen conciliations.manage en la receptora', function () {
    $conciliation = cntConciliation(cntOpen($this, $this->c->carrierLogistics, $this->c->outOfToleranceGroup)->assertCreated());

    foreach ([$this->c->receiverAdmin, $this->c->receiverLogistics, $this->c->receiverOperations] as $user) {
        Notification::assertSentTo($user, ConciliationAwaitingResponseNotification::class);
    }

    Notification::assertNotSentTo($this->c->receiverDriver, ConciliationAwaitingResponseNotification::class);
    Notification::assertNotSentTo($this->c->carrierLogistics, ConciliationAwaitingResponseNotification::class);
    Notification::assertNotSentTo($this->c->carrierAdmin, ConciliationAwaitingResponseNotification::class);

    Notification::assertSentTo($this->c->receiverLogistics, ConciliationAwaitingResponseNotification::class, function ($notification, $channels) use ($conciliation) {
        $mail = $notification->toMail($this->c->receiverLogistics);
        $text = cntMailText($mail);

        $rendered = mailText((string) $mail->render());

        expect($channels)->toBe(['mail'])
            ->and($mail->subject)->toContain($conciliation->reference_number)
            ->and($text.$rendered)->toContain('95,5 kg')
            ->and($text.$rendered)->not->toContain('95,500')
            ->and($rendered)->toContain($this->c->carrier->legal_name)
            ->and((string) $mail->actionUrl)->toEndWith("/admin/conciliations/{$conciliation->uuid}");

        return true;
    });
});

test('spec 019 FR-024: al contraproponer, el aviso va a la otra parte (la transportadora)', function () {
    $conciliation = cntConciliation(cntOpen($this, $this->c->carrierLogistics, $this->c->outOfToleranceGroup)->assertCreated());
    Notification::fake();

    cntCounter($this, $this->c->receiverLogistics, $conciliation)->assertOk();

    foreach ([$this->c->carrierAdmin, $this->c->carrierLogistics, $this->c->carrierOperations] as $user) {
        Notification::assertSentTo($user, ConciliationAwaitingResponseNotification::class);
    }
    Notification::assertNotSentTo($this->c->receiverLogistics, ConciliationAwaitingResponseNotification::class);
});

test('spec 019 FR-024: al aceptar, ConciliationAgreedNotification a quien hizo la propuesta aceptada', function () {
    $conciliation = cntConciliation(cntOpen($this, $this->c->carrierLogistics, $this->c->outOfToleranceGroup)->assertCreated());
    Notification::fake();

    cntAccept($this, $this->c->receiverOperations, $conciliation)->assertOk();

    Notification::assertSentTo($this->c->carrierLogistics, ConciliationAgreedNotification::class, function ($notification) use ($conciliation) {
        $mail = $notification->toMail($this->c->carrierLogistics);

        return str_contains($mail->subject, $conciliation->reference_number)
            && str_ends_with((string) $mail->actionUrl, "/admin/conciliations/{$conciliation->uuid}");
    });
    Notification::assertNotSentTo($this->c->carrierAdmin, ConciliationAgreedNotification::class);
    Notification::assertNothingSentTo($this->c->receiverOperations);
    Notification::assertNotSentTo($this->c->carrierAdmin, ConciliationAwaitingResponseNotification::class);
});

test('spec 019 R8: si quien propuso está inactivo, el acuerdo se avisa a su organización', function () {
    $conciliation = cntConciliation(cntOpen($this, $this->c->carrierLogistics, $this->c->outOfToleranceGroup)->assertCreated());
    $this->c->carrierLogistics->forceFill(['is_active' => false])->save();
    Notification::fake();

    cntAccept($this, $this->c->receiverOperations, $conciliation)->assertOk();

    Notification::assertNotSentTo($this->c->carrierLogistics, ConciliationAgreedNotification::class);
    foreach ([$this->c->carrierAdmin, $this->c->carrierOperations] as $user) {
        Notification::assertSentTo($user, ConciliationAgreedNotification::class);
    }
});

test('spec 022 T022 H1: si quien propuso cambió de organización, el correo del acuerdo va a la organización que propuso y no a él', function () {
    $conciliation = cntConciliation(cntOpen($this, $this->c->carrierLogistics, $this->c->outOfToleranceGroup)->assertCreated());
    $this->c->carrierLogistics->forceFill(['tenant_organization_id' => $this->c->stranger->id])->save();
    Notification::fake();

    cntAccept($this, $this->c->receiverOperations, $conciliation)->assertOk();

    Notification::assertNotSentTo($this->c->carrierLogistics, ConciliationAgreedNotification::class);
    foreach ([$this->c->carrierAdmin, $this->c->carrierOperations] as $user) {
        Notification::assertSentTo($user, ConciliationAgreedNotification::class);
    }
});

test('spec 019 R8: la conciliación de una sola parte no envía correo', function () {
    // T027: registro real (AGREED con evidencia), no un intento rechazado.
    $this->actingAs($this->c->carrierLogistics)->post('/api/admin/conciliations', [
        'unload_reception_group_id' => $this->c->externalGroup()->id, 'quantity_kg' => '95.5', 'reason' => CNT_REASON,
        'evidence' => [UploadedFile::fake()->create('acta.pdf', 20, 'application/pdf')],
    ], ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('data.status', 'AGREED');

    Notification::assertNothingSent();
});

test('spec 019 FR-024: el correo escapa el Markdown y no incluye el motivo', function () {
    $this->c->carrier->forceFill(['legal_name' => 'Transportes [Malos](http://x.test) *SAS*'])->save();
    $conciliation = cntConciliation(cntOpen($this, $this->c->carrierLogistics, $this->c->outOfToleranceGroup)->assertCreated());

    Notification::assertSentTo($this->c->receiverLogistics, ConciliationAwaitingResponseNotification::class, function ($notification) {
        $mail = $notification->toMail($this->c->receiverLogistics);
        $text = cntMailText($mail);
        $rendered = mailText((string) $mail->render());

        expect($notification)->toBeInstanceOf(ShouldQueue::class)
            ->and($notification->afterCommit)->toBeTrue()
            ->and($text.$rendered)->not->toContain('555-1234')
            ->and($text.$rendered)->not->toContain('phishing.test')
            ->and($rendered)->not->toContain('href="http://x.test"')
            ->and($rendered)->toContain('Transportes [Malos](http://x.test) *SAS*');

        return true;
    });

    cntAccept($this, $this->c->receiverLogistics, $conciliation)->assertOk();
    Notification::assertSentTo($this->c->carrierLogistics, ConciliationAgreedNotification::class, function ($notification) {
        $mail = $notification->toMail($this->c->carrierLogistics);
        $rendered = mailText((string) $mail->render());

        expect($notification)->toBeInstanceOf(ShouldQueue::class)
            ->and($notification->afterCommit)->toBeTrue()
            ->and(cntMailText($mail).$rendered)->not->toContain('555-1234');

        return true;
    });
});

test('spec 019 FR-025: un fallo al enviar el correo no revierte la acción', function () {
    Notification::shouldReceive('send')->andThrow(new RuntimeException('SMTP caído'));
    Notification::shouldReceive('route')->andThrow(new RuntimeException('SMTP caído'));

    cntOpen($this, $this->c->carrierLogistics, $this->c->outOfToleranceGroup)->assertCreated();

    expect(Conciliation::query()->count())->toBe(1);
});

test('spec 019 R8: sin usuarios alcanzables, el aviso cae al correo de la organización', function () {
    $this->c->receiver->forceFill(['email' => 'planta-b@example.test'])->save();
    foreach ([$this->c->receiverAdmin, $this->c->receiverLogistics, $this->c->receiverOperations] as $user) {
        $user->forceFill(['is_active' => false])->save();
    }

    cntOpen($this, $this->c->carrierLogistics, $this->c->outOfToleranceGroup)->assertCreated();

    Notification::assertSentOnDemand(ConciliationAwaitingResponseNotification::class, function ($notification, $channels, AnonymousNotifiable $notifiable) {
        return $notifiable->routes['mail'] === 'planta-b@example.test';
    });
});

test('spec 019 R8 (revisión de código, hallazgo 10): la cantidad del correo usa el formato de la web (formatKg, es-CO)', function (string $quantity, string $expected) {
    $rows = ConciliationMail::rows([
        'reference_number' => 'CNC-2026-000001', 'route_code' => null, 'treatment' => null, 'gestor' => null,
        'quantity_kg' => $quantity, 'organization' => null,
    ], 'Cantidad', 'Organización');

    expect($rows['Cantidad'])->toBe($expected);
})->with([
    ['95.500', '95,5 kg'],
    ['1234.500', '1.234,5 kg'],
    ['470.000', '470 kg'],
    ['12345.678', '12.345,678 kg'],
    ['1234.000', '1.234 kg'],
    ['0.000', '0 kg'],
    ['0.250', '0,25 kg'],
]);
