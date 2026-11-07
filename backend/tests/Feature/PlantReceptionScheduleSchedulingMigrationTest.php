<?php

use App\Models\Organization;
use App\Models\PlantReceptionSchedule;
use App\Models\PlantReceptionScheduleNotification;
use App\Models\User;
use Database\Seeders\OrganizationStatusSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\PlatformOrganizationSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\DB;

// Spec 010 (research R9, FR-022, decisión 12): las citas del flujo bilateral
// se migran al modelo de programación de la planta. `backfill()` es público
// para probarlo igual que `2026_11_08_000003`.

beforeEach(function () {
    $this->seed(OrganizationStatusSeeder::class);
    $this->seed(PlatformOrganizationSeeder::class);
});

function prsmBackfill(): void
{
    $migration = require database_path('migrations/2026_11_08_000006_migrate_plant_reception_schedules_to_scheduling_model.php');
    $migration->backfill();
}

/** Fila con el estado viejo, escrita directo en la tabla (sin pasar por el modelo). */
function prsmLegacyRow(string $status, array $columns = []): int
{
    $schedule = PlantReceptionSchedule::factory()->create();
    DB::table('plant_reception_schedules')->where('id', $schedule->id)->update(['status' => $status, ...$columns]);

    return $schedule->id;
}

test('spec 010 FR-022: una cita CONFIRMED vigente pasa a SCHEDULED, notificada en la fecha de su confirmación', function () {
    $confirmer = User::factory()->create();
    $confirmedAt = now()->subDay()->startOfSecond();
    $id = prsmLegacyRow('CONFIRMED', ['confirmed_by' => $confirmer->id, 'confirmed_at' => $confirmedAt, 'is_active' => true]);
    $before = DB::table('plant_reception_schedules')->where('id', $id)->first();

    prsmBackfill();

    $row = PlantReceptionSchedule::query()->findOrFail($id);

    expect($row->status)->toBe(PlantReceptionSchedule::STATUS_SCHEDULED)
        ->and($row->last_notified_at->equalTo($confirmedAt))->toBeTrue()
        // Decisión 17: la notificación migrada no tiene autor.
        ->and($row->last_notified_by)->toBeNull()
        ->and($row->last_notified_start_at->equalTo(Carbon\Carbon::parse($before->scheduled_start_at)))->toBeTrue()
        ->and($row->last_notified_end_at->equalTo(Carbon\Carbon::parse($before->scheduled_end_at)))->toBeTrue()
        ->and($row->has_unnotified_changes)->toBeFalse()
        ->and($row->is_active)->toBeTrue();
});

test('spec 010 FR-022: una cita PROPOSED vigente pasa a DRAFT sin notificación', function () {
    $id = prsmLegacyRow('PROPOSED');

    prsmBackfill();

    $row = PlantReceptionSchedule::query()->findOrFail($id);

    expect($row->status)->toBe(PlantReceptionSchedule::STATUS_DRAFT)
        ->and($row->last_notified_at)->toBeNull()
        ->and($row->has_unnotified_changes)->toBeFalse();
});

test('spec 010 FR-022: una cita COUNTER_PROPOSED vigente pasa a DRAFT con el horario contrapropuesto', function () {
    $start = now()->addDays(5)->setTime(14, 0)->startOfSecond();
    $id = prsmLegacyRow('COUNTER_PROPOSED', [
        'counter_proposed_date' => $start->toDateString(),
        'counter_proposed_start_at' => $start,
        'counter_proposed_end_at' => $start->copy()->addHours(2),
    ]);

    prsmBackfill();

    $row = PlantReceptionSchedule::query()->findOrFail($id);

    expect($row->status)->toBe(PlantReceptionSchedule::STATUS_DRAFT)
        ->and($row->scheduled_date->toDateString())->toBe($start->toDateString())
        ->and($row->scheduled_start_at->equalTo($start))->toBeTrue()
        ->and($row->scheduled_end_at->equalTo($start->copy()->addHours(2)))->toBeTrue()
        // El historial de la contrapropuesta se conserva (R9).
        ->and($row->counter_proposed_start_at->equalTo($start))->toBeTrue();
});

test('spec 010 FR-022: las filas SUPERSEDED no se tocan', function () {
    $id = prsmLegacyRow('SUPERSEDED', ['is_active' => false]);
    $before = (array) DB::table('plant_reception_schedules')->where('id', $id)->first();

    prsmBackfill();

    expect((array) DB::table('plant_reception_schedules')->where('id', $id)->first())->toBe($before);
});

test('spec 010 FR-022, SC-005: después de migrar no queda ninguna cita vigente en PROPOSED, COUNTER_PROPOSED ni CONFIRMED', function () {
    prsmLegacyRow('PROPOSED');
    prsmLegacyRow('COUNTER_PROPOSED', [
        'counter_proposed_date' => now()->addDays(3)->toDateString(),
        'counter_proposed_start_at' => now()->addDays(3)->setTime(9, 0),
        'counter_proposed_end_at' => now()->addDays(3)->setTime(10, 0),
    ]);
    prsmLegacyRow('CONFIRMED', ['confirmed_at' => now()]);

    prsmBackfill();

    expect(DB::table('plant_reception_schedules')->whereIn('status', ['PROPOSED', 'COUNTER_PROPOSED', 'CONFIRMED'])->count())->toBe(0);
});

// ---- T033g (decisión 17, B3): historial de las citas migradas ----

function prsmMigratedHistory(?int $chunkSize = null): void
{
    $migration = require database_path('migrations/2026_11_08_000007_add_migrated_notifications_to_plant_reception_schedules.php');

    if ($chunkSize !== null) {
        $migration->chunkSize = $chunkSize;
    }

    $migration->backfill();
}

test('spec 010 decisión 17: cada cita Confirmada migrada lleva una notificación SCHEDULED "migrada", sin destinatarios ni autor', function () {
    $confirmer = User::factory()->create();
    $confirmedAt = now()->subDays(2)->startOfSecond();
    $id = prsmLegacyRow('CONFIRMED', ['confirmed_by' => $confirmer->id, 'confirmed_at' => $confirmedAt, 'is_active' => true]);
    $schedule = PlantReceptionSchedule::query()->findOrFail($id);

    prsmBackfill();
    // Una fila que ya corrió la 000006 vieja (con autor) también se corrige.
    DB::table('plant_reception_schedules')->where('id', $id)->update(['last_notified_by' => $confirmer->id]);
    prsmMigratedHistory();

    $notification = PlantReceptionScheduleNotification::query()->where('plant_reception_schedule_id', $id)->sole();

    expect($notification->kind)->toBe(PlantReceptionScheduleNotification::KIND_SCHEDULED)
        ->and($notification->is_migrated)->toBeTrue()
        ->and($notification->notified_by)->toBeNull()
        ->and($notification->notified_at->equalTo($confirmedAt))->toBeTrue()
        ->and($notification->slot_start_at->equalTo($schedule->scheduled_start_at))->toBeTrue()
        ->and($notification->tenant_organization_id)->toBe($schedule->receivingBranch->organization_id)
        ->and($notification->recipients()->count())->toBe(0)
        ->and(PlantReceptionSchedule::query()->findOrFail($id)->last_notified_by)->toBeNull();
});

test('spec 010 decisión 17: la sub-migración es idempotente y no toca citas nacidas en el flujo nuevo', function () {
    $migrated = prsmLegacyRow('CONFIRMED', ['confirmed_at' => now()->subDay(), 'is_active' => true]);
    // Una Programada del flujo nuevo siempre tiene al menos un envío real.
    $native = PlantReceptionSchedule::factory()->scheduled()->create();
    PlantReceptionScheduleNotification::factory()->create(['plant_reception_schedule_id' => $native->id, 'tenant_organization_id' => $native->tenant_organization_id]);
    prsmBackfill();

    prsmMigratedHistory();
    prsmMigratedHistory();

    expect(PlantReceptionScheduleNotification::query()->where('plant_reception_schedule_id', $migrated)->count())->toBe(1)
        ->and(PlantReceptionScheduleNotification::query()->where('plant_reception_schedule_id', $native->id)->where('is_migrated', true)->count())->toBe(0);
});

test('spec 010 decisión 17 (code-review 5): con más filas que un bloque no se salta ninguna cita', function () {
    $ids = collect(range(1, 5))->map(fn () => prsmLegacyRow('CONFIRMED', ['confirmed_at' => now()->subDay(), 'is_active' => true]));
    prsmBackfill();

    prsmMigratedHistory(chunkSize: 2);

    expect(PlantReceptionScheduleNotification::query()->where('is_migrated', true)->pluck('plant_reception_schedule_id')->sort()->values()->all())
        ->toBe($ids->sort()->values()->all());
});

test('spec 010 decisión 17 (code-review 7): una Confirmada sin fecha de confirmación también lleva su entrada migrada, con la misma fecha que usó la 000006', function () {
    $id = prsmLegacyRow('CONFIRMED', ['confirmed_at' => null, 'is_active' => true]);
    prsmBackfill();
    $lastNotifiedAt = PlantReceptionSchedule::query()->findOrFail($id)->last_notified_at;

    prsmMigratedHistory();

    $notification = PlantReceptionScheduleNotification::query()->where('plant_reception_schedule_id', $id)->sole();

    expect($lastNotifiedAt)->not->toBeNull()
        ->and($notification->is_migrated)->toBeTrue()
        ->and($notification->notified_at->equalTo($lastNotifiedAt))->toBeTrue();
});

test('spec 010 decisión 17: el historial muestra la entrada migrada como «Migrada desde el flujo anterior (confirmada el …)»', function () {
    $this->seed(RoleSeeder::class);
    $this->seed(PermissionSeeder::class);
    $this->seed(RolePermissionSeeder::class);
    $confirmedAt = Carbon\Carbon::parse('2026-11-05 15:30:00', 'UTC');
    $id = prsmLegacyRow('CONFIRMED', ['confirmed_at' => $confirmedAt, 'is_active' => true]);
    $schedule = PlantReceptionSchedule::query()->findOrFail($id);
    $schedule->receivingBranch->organization->forceFill(['timezone' => 'America/Bogota'])->save();
    prsmBackfill();
    prsmMigratedHistory();
    $platform = Organization::query()->where('is_platform_tenant', true)->firstOrFail();

    $entry = $this->actingAs(actorWithSeededRoles(['OPERACIONES'], $platform->id))
        ->getJson("/api/admin/plant-reception-schedules/{$id}/notifications")
        ->assertOk()->json('notifications.0');

    expect($entry['is_migrated'])->toBeTrue()
        ->and($entry['recipients'])->toBe([])
        ->and($entry['description'])->toBe('Migrada desde el flujo anterior (confirmada el 5 de noviembre de 2026, 10:30).');
});
