<?php

use App\Models\InboxNotification;
use App\Models\NotificationEvent;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Spec 023 (T003; data-model §1–§5, research R1, R2, R4, R6): columnas
// administradas en `notification_events`, plantilla vigente por aviso y
// canal, roles de la bandeja, historial solo de inserción e `is_test` en la
// bandeja. La migración deja el texto actual y los 6 críticos iniciales
// (FR-009, Clarification 6).

function spec023Migration(string $file): object
{
    return include database_path("migrations/{$file}.php");
}

/** Reproduce el paso de datos de las migraciones sobre eventos ya existentes (como en producción). */
function spec023RunBackfill(): void
{
    spec023Migration('2026_11_27_000001_add_admin_columns_to_notification_events')->backfill();
    spec023Migration('2026_11_27_000002_create_notification_templates_table')->backfill();
    spec023Migration('2026_11_27_000003_create_notification_template_recipients_and_versions')->backfill();
}

function spec023LegacyEvent(string $code, array $attributes = []): NotificationEvent
{
    return NotificationEvent::factory()->create(['code' => $code, ...$attributes]);
}

test('spec 023 FR-009: las tablas y columnas nuevas existen', function () {
    expect(Schema::hasColumns('notification_events', ['exposed_variables', 'recipient_mode']))->toBeTrue()
        ->and(Schema::hasColumns('notification_templates', ['id', 'uuid', 'notification_event_id', 'channel', 'title', 'body', 'version', 'updated_by', 'created_at', 'updated_at']))->toBeTrue()
        ->and(Schema::hasColumns('notification_template_recipients', ['notification_template_id', 'role_id']))->toBeTrue()
        ->and(Schema::hasColumns('notification_template_versions', ['id', 'notification_template_id', 'version', 'title', 'body', 'is_active', 'criticality', 'role_ids', 'reason', 'restored_from_version', 'created_by', 'created_at']))->toBeTrue()
        ->and(Schema::hasColumn('inbox_notifications', 'is_test'))->toBeTrue();
});

test('spec 023 FR-003: un aviso crítico no puede quedar inactivo (CHECK)', function () {
    $event = spec023LegacyEvent('certificate.available');

    expect(fn () => DB::table('notification_events')->where('id', $event->id)->update(['criticality' => 'CRITICAL', 'is_active' => false]))
        ->toThrow(QueryException::class, 'notification_events_critical_active_check');
});

test('spec 023 R5: recipient_mode solo admite ORGANIZATION_PERMISSION o FIXED', function () {
    $event = spec023LegacyEvent('certificate.available');

    expect(fn () => DB::table('notification_events')->where('id', $event->id)->update(['recipient_mode' => 'OTHER']))
        ->toThrow(QueryException::class, 'notification_events_recipient_mode_check');
});

test('spec 023 FR-004: una sola plantilla por aviso y canal, y el canal solo es IN_APP', function () {
    $event = spec023LegacyEvent('certificate.available');
    $row = ['notification_event_id' => $event->id, 'channel' => 'IN_APP', 'title' => 'T', 'body' => 'B', 'version' => 1, 'created_at' => now(), 'updated_at' => now()];
    DB::table('notification_templates')->insert($row);

    expect(fn () => DB::transaction(fn () => DB::table('notification_templates')->insert($row)))->toThrow(QueryException::class)
        ->and(fn () => DB::transaction(fn () => DB::table('notification_templates')->insert([...$row, 'channel' => 'EMAIL'])))
        ->toThrow(QueryException::class, 'notification_templates_channel_check');
});

test('spec 023 FR-013: las versiones son solo de inserción', function () {
    spec023LegacyEvent('certificate.available');
    spec023RunBackfill();
    $versionId = DB::table('notification_template_versions')->value('id');

    expect(fn () => DB::transaction(fn () => DB::table('notification_template_versions')->where('id', $versionId)->update(['title' => 'x'])))
        ->toThrow(QueryException::class, 'solo inserción')
        ->and(fn () => DB::transaction(fn () => DB::table('notification_template_versions')->where('id', $versionId)->delete()))
        ->toThrow(QueryException::class, 'solo inserción');
});

test('spec 023 FR-009: la migración crea la plantilla IN_APP v1 con el texto actual y su versión MIGRATION', function () {
    $event = spec023LegacyEvent('service_request.submitted', ['default_title' => 'Nueva Solicitud', 'default_body' => '{generator} envió {request_code}.']);

    spec023RunBackfill();

    $template = DB::table('notification_templates')->where('notification_event_id', $event->id)->sole();
    expect($template->channel)->toBe('IN_APP')
        ->and($template->title)->toBe('Nueva Solicitud')
        ->and($template->body)->toBe('{generator} envió {request_code}.')
        ->and($template->version)->toBe(1)
        ->and($template->updated_by)->toBeNull();

    $version = DB::table('notification_template_versions')->where('notification_template_id', $template->id)->sole();
    expect($version->version)->toBe(1)
        ->and($version->reason)->toBe('MIGRATION')
        ->and($version->title)->toBe('Nueva Solicitud')
        ->and($version->body)->toBe('{generator} envió {request_code}.')
        ->and($version->is_active)->toBeTrue()
        ->and($version->criticality)->toBe('NORMAL')
        ->and(json_decode($version->role_ids, true))->toBe([])
        ->and($version->created_by)->toBeNull();
});

test('spec 023 FR-009 Clarification 6: la migración marca los 7 críticos iniciales (de recepción solo reception.scheduled; más relationship.created) y deja todo activo', function () {
    // Decisiones del usuario 2026-11-26: de los reception.* solo la cita programada; M1 de la revisión de seguridad: el vínculo creado.
    $critical = ['certificate.available', 'certificate.pending_enablement', 'conciliation.awaiting_response', 'weight_distribution.pending', 'manifest_load.signed', 'reception.scheduled', 'relationship.created'];
    foreach ($critical as $code) {
        spec023LegacyEvent($code, ['is_active' => false]);
    }
    spec023LegacyEvent('service_request.submitted', ['is_active' => false]);
    spec023LegacyEvent('reception.changed');
    spec023LegacyEvent('reception.cancelled');

    spec023RunBackfill();

    expect(NotificationEvent::query()->where('criticality', 'CRITICAL')->pluck('code')->sort()->values()->all())->toBe(collect($critical)->sort()->values()->all())
        ->and(NotificationEvent::query()->where('is_active', false)->count())->toBe(0)
        ->and(NotificationEvent::query()->where('code', 'service_request.submitted')->value('criticality'))->toBe('NORMAL')
        ->and(NotificationEvent::query()->whereIn('code', ['reception.changed', 'reception.cancelled'])->pluck('criticality')->unique()->all())->toBe(['NORMAL']);
});

test('spec 023 FR-009: el paso de datos es idempotente', function () {
    spec023LegacyEvent('certificate.available');

    spec023RunBackfill();
    spec023RunBackfill();

    expect(DB::table('notification_templates')->count())->toBe(1)
        ->and(DB::table('notification_template_versions')->count())->toBe(1);
});

test('spec 023 R7: is_test arranca en false', function () {
    $row = InboxNotification::factory()->create();

    expect(DB::table('inbox_notifications')->where('id', $row->id)->value('is_test'))->toBeFalse();
});

test('spec 023 FR-013 (revisión de seguridad B3): las versiones tampoco se pueden vaciar con TRUNCATE', function () {
    spec023LegacyEvent('certificate.available');
    spec023RunBackfill();

    expect(fn () => DB::transaction(fn () => DB::statement('TRUNCATE notification_template_versions')))->toThrow(QueryException::class, 'solo inserción')
        ->and(fn () => DB::transaction(fn () => DB::statement('TRUNCATE notification_templates CASCADE')))->toThrow(QueryException::class, 'solo inserción')
        ->and(DB::table('notification_template_versions')->count())->toBe(1);
});
