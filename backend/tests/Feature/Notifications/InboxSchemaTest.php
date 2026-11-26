<?php

use App\Models\Organization;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

// Spec 022 (data-model §1–§2, research R1, T003): catálogo de tipos de aviso
// `notification_events` (forma canónica, base de la spec 023) y la bandeja
// `inbox_notifications`, una fila por usuario y evento (FR-001, FR-003).

/** Ejecuta la sentencia en un savepoint para que el error no aborte la transacción del test. */
function inboxSchemaFails(callable $statement, ?string $message = null): void
{
    expect(fn () => DB::transaction($statement))->toThrow(QueryException::class, $message);
}

function inboxSchemaEventId(array $overrides = []): int
{
    return DB::table('notification_events')->insertGetId(array_replace([
        'uuid' => (string) Str::uuid(),
        'code' => 'test.event.'.Str::random(6),
        'name' => 'Aviso de prueba',
        'category' => 'certificates',
        'criticality' => 'NORMAL',
        'permission_code' => null,
        'entity_type' => 'CERTIFICATE',
        'default_title' => 'Título',
        'default_body' => 'Cuerpo {code}',
        'is_active' => true,
        'created_at' => now(),
        'updated_at' => now(),
    ], $overrides));
}

/** @return array<string, mixed> */
function inboxSchemaRow(array $overrides = []): array
{
    $organization = Organization::factory()->create();

    return array_replace([
        'uuid' => (string) Str::uuid(),
        'user_id' => User::factory()->create(['tenant_organization_id' => $organization->id])->id,
        'tenant_organization_id' => $organization->id,
        'notification_event_id' => inboxSchemaEventId(),
        'permission_code' => null,
        'event_key' => 'test:'.Str::random(10),
        'title' => 'Título',
        'body' => 'Cuerpo',
        'entity_type' => 'CERTIFICATE',
        'entity_uuid' => (string) Str::uuid(),
        'href' => '/admin/certificates/abc',
        'created_at' => now(),
    ], $overrides);
}

test('spec 022 FR-001: notification_events tiene la forma canónica y code único', function () {
    expect(Schema::hasColumns('notification_events', [
        'id', 'uuid', 'code', 'name', 'category', 'criticality', 'permission_code', 'entity_type',
        'default_title', 'default_body', 'is_active', 'created_at', 'updated_at',
    ]))->toBeTrue();

    inboxSchemaEventId(['code' => 'dup.code']);
    inboxSchemaFails(fn () => inboxSchemaEventId(['code' => 'dup.code']));
});

test('spec 022 FR-001: notification_events.criticality solo admite LOW, NORMAL, HIGH o CRITICAL', function () {
    foreach (['LOW', 'NORMAL', 'HIGH', 'CRITICAL'] as $criticality) {
        inboxSchemaEventId(['criticality' => $criticality]);
    }

    inboxSchemaFails(fn () => inboxSchemaEventId(['criticality' => 'URGENT']), 'notification_events_criticality_check');
});

test('spec 022 FR-001: inbox_notifications tiene las columnas de la bandeja sin updated_at', function () {
    expect(Schema::hasColumns('inbox_notifications', [
        'id', 'uuid', 'user_id', 'tenant_organization_id', 'notification_event_id', 'permission_code', 'event_key',
        'title', 'body', 'entity_type', 'entity_uuid', 'href', 'created_at', 'read_at', 'archived_at',
    ]))->toBeTrue()
        ->and(Schema::hasColumn('inbox_notifications', 'updated_at'))->toBeFalse();
});

test('spec 022 FR-003: a lo sumo una notificación por evento y usuario', function () {
    $row = inboxSchemaRow(['event_key' => 'same:key']);
    DB::table('inbox_notifications')->insert($row);

    inboxSchemaFails(fn () => DB::table('inbox_notifications')->insert([...$row, 'uuid' => (string) Str::uuid()]), 'inbox_notifications_event_key_user_id_unique');

    // El mismo evento para otro usuario sí entra.
    DB::table('inbox_notifications')->insert([...$row, 'uuid' => (string) Str::uuid(), 'user_id' => User::factory()->create()->id]);

    expect(DB::table('inbox_notifications')->where('event_key', 'same:key')->count())->toBe(2);
});

test('spec 022 R5: href es una ruta relativa que empieza por / y no por //', function () {
    DB::table('inbox_notifications')->insert(inboxSchemaRow(['href' => null]));
    DB::table('inbox_notifications')->insert(inboxSchemaRow(['href' => '/admin/wastes/1']));

    foreach (['https://evil.test/x', '//evil.test/x', 'admin/wastes/1'] as $href) {
        inboxSchemaFails(fn () => DB::table('inbox_notifications')->insert(inboxSchemaRow(['href' => $href])), 'inbox_notifications_href_check');
    }
});

test('spec 022 T022 H5: href rechaza la barra invertida y los caracteres de control', function () {
    DB::table('inbox_notifications')->insert(inboxSchemaRow(['href' => '/admin/wastes/1?tab=a%5Cb']));

    foreach (['/\\evil.test', "/a\tb", "/a\nb", "/a\x7fb", '/admin\\x'] as $href) {
        inboxSchemaFails(fn () => DB::table('inbox_notifications')->insert(inboxSchemaRow(['href' => $href])), 'inbox_notifications_href_check');
    }
});

test('spec 022 FR-011: una notificación archivada siempre está leída', function () {
    DB::table('inbox_notifications')->insert(inboxSchemaRow(['read_at' => now(), 'archived_at' => now()]));

    inboxSchemaFails(fn () => DB::table('inbox_notifications')->insert(inboxSchemaRow(['read_at' => null, 'archived_at' => now()])), 'inbox_notifications_archived_read_check');
});

test('spec 022 FR-016: borrar el usuario borra su bandeja; el tipo de aviso no se borra con filas', function () {
    $row = inboxSchemaRow();
    DB::table('inbox_notifications')->insert($row);

    inboxSchemaFails(fn () => DB::table('notification_events')->where('id', $row['notification_event_id'])->delete());

    DB::table('users')->where('id', $row['user_id'])->delete();

    expect(DB::table('inbox_notifications')->where('uuid', $row['uuid'])->exists())->toBeFalse();
});

test('spec 022 R6: índice parcial de no leídas para el contador', function () {
    $definition = DB::table('pg_indexes')
        ->where('tablename', 'inbox_notifications')
        ->where('indexname', 'inbox_notifications_unread_index')
        ->value('indexdef');

    expect($definition)->not->toBeNull()
        ->and($definition)->toContain('read_at IS NULL')
        ->and($definition)->toContain('archived_at IS NULL');
});
