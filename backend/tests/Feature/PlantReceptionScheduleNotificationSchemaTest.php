<?php

use App\Models\PlantReceptionSchedule;
use App\Models\User;
use Database\Seeders\OrganizationStatusSeeder;
use Database\Seeders\PlatformOrganizationSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Las sentencias que deben fallar van en `DB::transaction()` (punto de
// guardado): sin él, el primer error aborta la transacción del test y todo lo
// que sigue fallaría por eso, no por la restricción que se prueba.
//
// Spec 010 (research R1/R3, data-model.md): la cita de recepción la programa
// solo la planta y se notifica por correo. Columnas de notificación en
// `plant_reception_schedules` y 2 tablas para registrar cada envío y su
// resultado por destinatario (FR-017).

beforeEach(function () {
    $this->seed(OrganizationStatusSeeder::class);
    $this->seed(PlatformOrganizationSeeder::class);
});

test('spec 010 R1: plant_reception_schedules tiene las columnas de notificación y cancelación', function () {
    expect(Schema::hasColumns('plant_reception_schedules', [
        'has_unnotified_changes', 'last_notified_at', 'last_notified_by',
        'last_notified_start_at', 'last_notified_end_at', 'cancelled_at', 'cancelled_by',
    ]))->toBeTrue();

    $columns = collect(Schema::getColumns('plant_reception_schedules'))->keyBy('name');

    expect($columns['has_unnotified_changes']['nullable'])->toBeFalse()
        ->and($columns['has_unnotified_changes']['type_name'])->toBe('bool')
        ->and($columns['last_notified_at']['nullable'])->toBeTrue()
        ->and($columns['last_notified_at']['type_name'])->toBe('timestamptz')
        ->and($columns['last_notified_start_at']['type_name'])->toBe('timestamptz')
        ->and($columns['last_notified_end_at']['type_name'])->toBe('timestamptz')
        ->and($columns['cancelled_at']['type_name'])->toBe('timestamptz')
        ->and($columns['last_notified_by']['nullable'])->toBeTrue()
        ->and($columns['cancelled_by']['nullable'])->toBeTrue();
});

test('spec 010 (code-review 2): plant_reception_schedules.updated_at guarda microsegundos (concurrencia optimista)', function () {
    $columns = collect(Schema::getColumns('plant_reception_schedules'))->keyBy('name');

    expect($columns['updated_at']['type'])->toBe('timestamp(6) with time zone');
});

test('spec 010 R1: has_unnotified_changes es false por defecto', function () {
    $schedule = PlantReceptionSchedule::factory()->create()->fresh();

    expect(DB::table('plant_reception_schedules')->where('id', $schedule->id)->value('has_unnotified_changes'))->toBeFalse();
});

test('spec 010 R1: last_notified_by y cancelled_by son FK a users', function () {
    $schedule = PlantReceptionSchedule::factory()->create();

    expect(fn () => DB::transaction(fn () => DB::table('plant_reception_schedules')->where('id', $schedule->id)->update(['last_notified_by' => 999_999_999])))
        ->toThrow(QueryException::class);
    expect(fn () => DB::transaction(fn () => DB::table('plant_reception_schedules')->where('id', $schedule->id)->update(['cancelled_by' => 999_999_999])))
        ->toThrow(QueryException::class);
});

test('spec 010 R3: existen las tablas de notificaciones y de destinatarios con sus columnas', function () {
    expect(Schema::hasColumns('plant_reception_schedule_notifications', [
        'id', 'uuid', 'tenant_organization_id', 'plant_reception_schedule_id', 'kind',
        'slot_start_at', 'slot_end_at', 'previous_start_at', 'previous_end_at',
        'notified_by', 'notified_at', 'created_at', 'updated_at',
    ]))->toBeTrue()
        ->and(Schema::hasColumns('plant_reception_schedule_notification_recipients', [
            'id', 'notification_id', 'email', 'user_id', 'source', 'status',
            'sent_at', 'failed_at', 'error', 'created_at', 'updated_at',
        ]))->toBeTrue();

    $recipients = collect(Schema::getColumns('plant_reception_schedule_notification_recipients'))->keyBy('name');
    $notifications = collect(Schema::getColumns('plant_reception_schedule_notifications'))->keyBy('name');

    expect($recipients['user_id']['nullable'])->toBeTrue()
        ->and($recipients['error']['nullable'])->toBeTrue()
        ->and($recipients['email']['nullable'])->toBeFalse()
        ->and($notifications['previous_start_at']['nullable'])->toBeTrue()
        ->and($notifications['slot_start_at']['nullable'])->toBeFalse();
});

function prsnInsertNotification(PlantReceptionSchedule $schedule, User $user): int
{
    return DB::table('plant_reception_schedule_notifications')->insertGetId([
        'tenant_organization_id' => $schedule->tenant_organization_id,
        'plant_reception_schedule_id' => $schedule->id,
        'kind' => 'SCHEDULED',
        'slot_start_at' => now(),
        'slot_end_at' => now()->addHour(),
        'notified_by' => $user->id,
        'notified_at' => now(),
    ]);
}

test('spec 010 R3: la notificación tiene FK a la cita (RESTRICT) y a users', function () {
    $schedule = PlantReceptionSchedule::factory()->create();
    $user = User::factory()->create();
    prsnInsertNotification($schedule, $user);

    expect(fn () => DB::transaction(fn () => DB::table('plant_reception_schedules')->where('id', $schedule->id)->delete()))
        ->toThrow(QueryException::class);
    expect(fn () => DB::transaction(fn () => DB::table('plant_reception_schedule_notifications')->insert([
        'tenant_organization_id' => $schedule->tenant_organization_id,
        'plant_reception_schedule_id' => 999_999_999,
        'kind' => 'SCHEDULED', 'slot_start_at' => now(), 'slot_end_at' => now(),
        'notified_by' => $user->id, 'notified_at' => now(),
    ])))->toThrow(QueryException::class);
});

test('spec 010 R3: destinatarios únicos por (notification_id, lower(email)) y CASCADE al borrar la notificación', function () {
    $schedule = PlantReceptionSchedule::factory()->create();
    $user = User::factory()->create();
    $notificationId = prsnInsertNotification($schedule, $user);

    $row = fn (string $email) => [
        'notification_id' => $notificationId, 'email' => $email, 'source' => 'LOGISTICS', 'status' => 'QUEUED',
    ];

    DB::table('plant_reception_schedule_notification_recipients')->insert($row('Ana@Example.com'));

    expect(fn () => DB::transaction(fn () => DB::table('plant_reception_schedule_notification_recipients')->insert($row('ana@example.com'))))
        ->toThrow(QueryException::class);

    DB::table('plant_reception_schedule_notifications')->where('id', $notificationId)->delete();

    expect(DB::table('plant_reception_schedule_notification_recipients')->where('notification_id', $notificationId)->count())->toBe(0);
});

test('spec 010 T033h (S3): la FK de tenant de las notificaciones es RESTRICT (borrar la organización no borra el historial)', function () {
    $schedule = PlantReceptionSchedule::factory()->create();
    $notificationId = prsnInsertNotification($schedule, User::factory()->create());
    $tenantId = DB::table('plant_reception_schedule_notifications')->where('id', $notificationId)->value('tenant_organization_id');

    $rule = DB::selectOne(
        "SELECT rc.delete_rule FROM information_schema.referential_constraints rc
         JOIN information_schema.key_column_usage k ON k.constraint_name = rc.constraint_name
         WHERE k.table_name = 'plant_reception_schedule_notifications' AND k.column_name = 'tenant_organization_id'"
    );

    expect($rule->delete_rule)->toBe('RESTRICT')
        ->and($tenantId)->not->toBeNull();
});

test('spec 010 T033g (decisión 17): las notificaciones tienen la marca is_migrated (false por defecto) y notified_by admite NULL', function () {
    $columns = collect(Schema::getColumns('plant_reception_schedule_notifications'))->keyBy('name');
    $notificationId = prsnInsertNotification(PlantReceptionSchedule::factory()->create(), User::factory()->create());

    expect($columns['is_migrated']['nullable'])->toBeFalse()
        ->and($columns['notified_by']['nullable'])->toBeTrue()
        ->and(DB::table('plant_reception_schedule_notifications')->where('id', $notificationId)->value('is_migrated'))->toBeFalse();
});
