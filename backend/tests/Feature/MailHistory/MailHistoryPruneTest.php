<?php

use App\Models\MailNotification;
use App\Models\MailNotificationDelivery;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\QueryException;

// Spec 024 (T020; FR-006, RN-NOT-156, Clarification 9; research R6): se
// borran las entradas de más de 12 meses con su evidencia; nada antes.

test('spec 024 FR-006: borra las entradas de más de 12 meses con su evidencia y conserva las demás', function () {
    $old = MailNotification::factory()->create(['created_at' => now()->subMonths(12)->subDay()]);
    MailNotificationDelivery::query()->create(['notification_id' => $old->id, 'event_type' => 'ATTEMPT', 'attempt' => 1, 'occurred_at' => now()->subMonths(12)->subDay()]);
    $kept = MailNotification::factory()->create(['created_at' => now()->subMonths(12)->addDay()]);

    $this->artisan('notifications:prune-mail-history')->assertSuccessful();

    expect(MailNotification::query()->pluck('id')->all())->toBe([$kept->id])
        ->and(MailNotificationDelivery::query()->where('notification_id', $old->id)->exists())->toBeFalse();
});

test('spec 024 FR-006: borra por lotes', function () {
    MailNotification::factory()->count(5)->create(['created_at' => now()->subMonths(13)]);

    $this->artisan('notifications:prune-mail-history', ['--chunk' => 2])->assertSuccessful();

    expect(MailNotification::query()->count())->toBe(0);
});

test('spec 024 FR-006 (M3): cada fila vence a sus 12 meses; el reenvío reciente queda sin enlace al original', function () {
    $original = MailNotification::factory()->create(['created_at' => now()->subMonths(13)]);
    $resend = MailNotification::factory()->create(['parent_notification_id' => $original->id, 'created_at' => now()->subMonth()]);
    $oldChain = MailNotification::factory()->create(['created_at' => now()->subMonths(15)]);
    MailNotification::factory()->create(['parent_notification_id' => $oldChain->id, 'created_at' => now()->subMonths(14)]);

    $this->artisan('notifications:prune-mail-history')->assertSuccessful();

    expect(MailNotification::query()->pluck('id')->all())->toBe([$resend->id])
        ->and($resend->fresh()->parent_notification_id)->toBeNull();
});

test('spec 024 FR-006 (M3): el HTML se borra a los 90 días; el resto de la entrada sigue', function () {
    $old = MailNotification::factory()->create(['created_at' => now()->subDays(91)]);
    $recent = MailNotification::factory()->create(['created_at' => now()->subDays(80)]);

    $this->artisan('notifications:prune-mail-history', ['--chunk' => 1])->assertSuccessful();

    expect($old->fresh()->html_body)->toBeNull()
        ->and($old->fresh()->text_body)->toBe($old->text_body)
        ->and($old->fresh()->subject)->toBe($old->subject)
        ->and($recent->fresh()->html_body)->toBe($recent->html_body);
});

test('spec 024 FR-006: fuera del comando sigue sin poder borrarse', function () {
    $mail = MailNotification::factory()->create(['created_at' => now()->subMonths(13)]);

    expect(fn () => $mail->delete())->toThrow(QueryException::class);
});

test('spec 024 FR-006: la depuración corre a diario', function () {
    $event = collect(app(Schedule::class)->events())->first(fn ($event) => str_contains((string) $event->command, 'notifications:prune-mail-history'));

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('0 0 * * *');
});
