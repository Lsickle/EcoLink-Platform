<?php

use App\Models\User;
use App\Models\UserInvitation;
use App\Models\UserStatus;
use App\Notifications\UserInvitationNotification;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\DB;

// Spec 001 (research R4, R10.4, FR-026, T011): el enlace de invitación no
// queda legible en la cola (ni en `jobs` ni en `failed_jobs`), y el correo
// solo sale si la transacción que lo emitió se confirma.

test('spec 001 FR-026 la notificación se encola cifrada y después del commit', function () {
    $notification = new UserInvitationNotification('token', now()->addDays(7));

    expect($notification)->toBeInstanceOf(ShouldQueue::class)
        ->and($notification)->toBeInstanceOf(ShouldBeEncrypted::class)
        ->and($notification->afterCommit)->toBeTrue();
});

test('spec 001 FR-026 R10.4 con la cola database real, el payload guardado en jobs no contiene el token en claro', function () {
    config(['queue.default' => 'database']);
    UserStatus::query()->firstOrCreate(['code' => 'PENDING_ACTIVATION'], ['name' => 'Pendiente de activación', 'is_system' => true, 'is_active' => true]);
    $user = User::factory()->create(['user_status_id' => UserStatus::query()->where('code', 'PENDING_ACTIVATION')->value('id')]);

    $token = UserInvitation::issueFor($user);

    $payloads = DB::table('jobs')->pluck('payload');

    expect($payloads)->toHaveCount(1)
        ->and($payloads->first())->toContain('SendQueuedNotifications')
        ->and($payloads->first())->not->toContain($token);

    // El comando serializado va cifrado con la clave de la app: no es un
    // objeto PHP legible, y al descifrarlo sí trae la notificación.
    $command = json_decode($payloads->first(), true)['data']['command'];

    expect($command)->not->toStartWith('O:')
        ->and(decrypt($command, false))->toContain($token);
});

test('spec 001 R10.4 los jobs fallidos se purgan a diario a las 168 horas', function () {
    $events = collect(app(Schedule::class)->events())
        ->filter(fn ($event) => str_contains((string) $event->command, 'queue:prune-failed') && str_contains((string) $event->command, '--hours=168'));

    expect($events)->toHaveCount(1)
        ->and($events->first()->expression)->toBe('0 0 * * *');
});
