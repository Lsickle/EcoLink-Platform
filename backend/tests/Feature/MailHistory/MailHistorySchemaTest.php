<?php

use App\Models\Organization;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

// Spec 024 (T003; data-model §1–§2, research R6 y R8): `notifications`
// (una entrada por destinatario) y `notification_deliveries` (línea de
// tiempo, solo inserción). Inmutables salvo el estado; solo la depuración
// (`ecolink.mail_prune = on`) borra.

function mh24InsertNotification(array $attributes = []): int
{
    return DB::table('notifications')->insertGetId([
        'mail_key' => (string) Str::uuid(),
        'mail_type' => 'service_request.submitted',
        'category' => 'BUSINESS',
        'recipient_email' => 'destino@example.com',
        'subject' => 'Asunto',
        'text_body' => 'Texto',
        'html_body' => '<p>Texto</p>',
        'status' => 'QUEUED',
        'created_at' => now(),
        'updated_at' => now(),
        ...$attributes,
    ]);
}

function mh24InsertDelivery(int $notificationId, array $attributes = []): int
{
    return DB::table('notification_deliveries')->insertGetId([
        'notification_id' => $notificationId,
        'event_type' => 'ATTEMPT',
        'attempt' => 1,
        'occurred_at' => now(),
        ...$attributes,
    ]);
}

function mh24Prune(callable $callback): mixed
{
    return DB::transaction(function () use ($callback) {
        DB::select("SELECT set_config('ecolink.mail_prune', 'on', true)");

        return $callback();
    });
}

test('spec 024 FR-001: las tablas y columnas existen', function () {
    expect(Schema::hasColumns('notifications', [
        'id', 'uuid', 'mail_key', 'channel', 'mail_type', 'category', 'notification_event_id', 'recipient_user_id',
        'recipient_email', 'recipient_kind', 'notification_send_id', 'organization_id', 'subject', 'text_body', 'html_body', 'attachments', 'status', 'attempts',
        'sent_at', 'failed_at', 'last_error', 'parent_notification_id', 'triggered_by_user_id', 'created_at', 'updated_at',
    ]))->toBeTrue()
        ->and(Schema::hasColumns('notification_deliveries', [
            'id', 'notification_id', 'event_type', 'attempt', 'occurred_at', 'external_message_id', 'error_message',
        ]))->toBeTrue();
});

test('spec 024 FR-001: los valores por defecto (uuid, canal, adjuntos e intentos)', function () {
    $row = DB::table('notifications')->find(mh24InsertNotification());

    expect(Str::isUuid($row->uuid))->toBeTrue()
        ->and($row->channel)->toBe('EMAIL')
        ->and(json_decode($row->attachments, true))->toBe([])
        ->and($row->attempts)->toBe(0);
});

test('spec 024 FR-001: mail_key es único', function () {
    mh24InsertNotification(['mail_key' => 'clave-1']);

    expect(fn () => DB::transaction(fn () => mh24InsertNotification(['mail_key' => 'clave-1'])))->toThrow(QueryException::class);
});

test('spec 024 FR-001: CHECK de canal, categoría, estado y tipo de evento', function (string $table, array $attributes, string $constraint) {
    $insert = $table === 'notifications'
        ? fn () => mh24InsertNotification($attributes)
        : fn () => mh24InsertDelivery(mh24InsertNotification(), $attributes);

    expect(fn () => DB::transaction($insert))->toThrow(QueryException::class, $constraint);
})->with([
    'canal' => ['notifications', ['channel' => 'SMS'], 'notifications_channel_check'],
    'categoría' => ['notifications', ['category' => 'OTHER'], 'notifications_category_check'],
    'estado' => ['notifications', ['status' => 'OPENED'], 'notifications_status_check'],
    'tipo de evento' => ['notification_deliveries', ['event_type' => 'OPENED'], 'notification_deliveries_event_type_check'],
]);

test('spec 024 FR-003: el HTML solo se guarda en avisos de negocio', function () {
    expect(fn () => DB::transaction(fn () => mh24InsertNotification(['category' => 'ACCOUNT', 'html_body' => '<p>x</p>'])))
        ->toThrow(QueryException::class, 'notifications_html_business_check');

    expect(mh24InsertNotification(['category' => 'ACCOUNT', 'html_body' => null]))->toBeInt();
});

test('spec 024 FR-004: el envío solo cambia el estado; el contenido es inmutable', function (string $column, mixed $value) {
    $id = mh24InsertNotification();

    expect(fn () => DB::transaction(fn () => DB::table('notifications')->where('id', $id)->update([$column => $value])))
        ->toThrow(QueryException::class, 'notifications: solo cambia el estado');
})->with([
    'asunto' => ['subject', 'Otro'],
    'texto' => ['text_body', 'Otro'],
    'html' => ['html_body', '<p>otro</p>'],
    'destinatario' => ['recipient_email', 'otro@example.com'],
    'adjuntos' => ['attachments', '[{"name":"x"}]'],
    'tipo' => ['mail_type', 'otro'],
    'clave' => ['mail_key', 'otra'],
    'tipo de destinatario' => ['recipient_kind', 'USER'],
]);

test('spec 024 FR-004: el envío cambia estado, intentos, fechas y error', function () {
    $id = mh24InsertNotification();

    DB::table('notifications')->where('id', $id)->update([
        'status' => 'FAILED', 'attempts' => 2, 'failed_at' => now(), 'sent_at' => now(), 'last_error' => 'Conexión rechazada', 'updated_at' => now(),
    ]);

    expect(DB::table('notifications')->where('id', $id)->value('status'))->toBe('FAILED');
});

test('spec 024 FR-004: borrar al usuario destinatario conserva la entrada con la dirección del momento', function () {
    $user = User::factory()->create();
    $organization = Organization::factory()->create();
    $id = mh24InsertNotification(['recipient_user_id' => $user->id, 'organization_id' => $organization->id, 'recipient_email' => 'momento@example.com']);

    $user->forceDelete();

    $row = DB::table('notifications')->find($id);
    expect($row->recipient_user_id)->toBeNull()
        ->and($row->recipient_email)->toBe('momento@example.com');
});

test('spec 024 FR-004: no se borra fuera de la depuración', function () {
    $id = mh24InsertNotification();
    mh24InsertDelivery($id);

    expect(fn () => DB::transaction(fn () => DB::table('notifications')->where('id', $id)->delete()))
        ->toThrow(QueryException::class, 'notifications: solo la depuración borra');

    expect(fn () => DB::transaction(fn () => DB::table('notification_deliveries')->where('notification_id', $id)->delete()))
        ->toThrow(QueryException::class, 'notification_deliveries: solo inserción');
});

test('spec 024 FR-004: la evidencia es solo inserción', function () {
    $deliveryId = mh24InsertDelivery(mh24InsertNotification());

    expect(fn () => DB::transaction(fn () => DB::table('notification_deliveries')->where('id', $deliveryId)->update(['error_message' => 'x'])))
        ->toThrow(QueryException::class, 'notification_deliveries: solo inserción');
});

test('spec 024 FR-004: TRUNCATE está bloqueado', function (string $table) {
    expect(fn () => DB::transaction(fn () => DB::statement("TRUNCATE {$table} CASCADE")))->toThrow(QueryException::class);
})->with(['notifications', 'notification_deliveries']);

test('spec 024 FR-006: la depuración borra la entrada de más de 12 meses con su evidencia', function () {
    $id = mh24InsertNotification(['created_at' => now()->subMonths(12)->subDay()]);
    mh24InsertDelivery($id);

    mh24Prune(fn () => DB::table('notifications')->where('id', $id)->delete());

    expect(DB::table('notifications')->where('id', $id)->exists())->toBeFalse()
        ->and(DB::table('notification_deliveries')->where('notification_id', $id)->exists())->toBeFalse();
});

test('spec 024 FR-006 (B5): ni con la depuración se borra una entrada de menos de 12 meses', function () {
    $id = mh24InsertNotification(['created_at' => now()->subMonths(11)]);

    expect(fn () => mh24Prune(fn () => DB::table('notifications')->where('id', $id)->delete()))
        ->toThrow(QueryException::class, 'notifications: solo la depuración borra');
});

test('spec 024 FR-006 (M3): la depuración anula el HTML de más de 90 días y nada más', function () {
    $old = mh24InsertNotification(['created_at' => now()->subDays(91)]);
    $recent = mh24InsertNotification(['created_at' => now()->subDays(89)]);

    // Sin la depuración, ni siquiera lo viejo pierde el HTML. (Va primero: en el
    // test todo corre dentro de una transacción y `set_config(..., true)` dura
    // hasta su final.)
    expect(fn () => DB::transaction(fn () => DB::table('notifications')->where('id', $old)->update(['html_body' => null])))
        ->toThrow(QueryException::class, 'notifications: solo cambia el estado');

    mh24Prune(fn () => DB::table('notifications')->where('id', $old)->update(['html_body' => null]));
    expect(DB::table('notifications')->where('id', $old)->value('html_body'))->toBeNull();

    expect(fn () => mh24Prune(fn () => DB::table('notifications')->where('id', $recent)->update(['html_body' => null])))
        ->toThrow(QueryException::class, 'notifications: solo cambia el estado');

    $other = mh24InsertNotification(['created_at' => now()->subDays(100)]);
    expect(fn () => mh24Prune(fn () => DB::table('notifications')->where('id', $other)->update(['html_body' => null, 'subject' => 'Otro'])))
        ->toThrow(QueryException::class, 'notifications: solo cambia el estado');
});

test('spec 024 FR-006 (M3): borrar un original vencido deja su reenvío sin enlace', function () {
    $parentId = mh24InsertNotification(['created_at' => now()->subMonths(13)]);
    $childId = mh24InsertNotification(['parent_notification_id' => $parentId]);

    mh24Prune(fn () => DB::table('notifications')->where('id', $parentId)->delete());

    expect(DB::table('notifications')->where('id', $childId)->value('parent_notification_id'))->toBeNull();
});

test('spec 024 FR-010 (M1): recipient_kind solo admite USER, ORGANIZATION_EMAIL o ADDRESS', function () {
    expect(fn () => DB::transaction(fn () => mh24InsertNotification(['recipient_kind' => 'OTHER'])))
        ->toThrow(QueryException::class, 'notifications_recipient_kind_check');

    expect(DB::table('notifications')->find(mh24InsertNotification())->recipient_kind)->toBe('ADDRESS');
});
