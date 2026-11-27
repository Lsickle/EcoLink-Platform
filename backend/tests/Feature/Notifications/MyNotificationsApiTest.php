<?php

use App\Models\InboxNotification;
use App\Models\Organization;
use App\Models\User;
use App\Models\UserRole;
use Database\Seeders\NotificationEventSeeder;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

// Spec 022 (T012, US1; contracts §1, §3, §4, §5; FR-008, FR-009, FR-011,
// FR-013, FR-016, FR-017): la campana del usuario autenticado.

beforeEach(function () {
    $this->seed(NotificationEventSeeder::class);
    $this->organization = Organization::factory()->create();
    $this->user = inboxUserWithPermission($this->organization, 'certificates.read');
});

function myNotification(User $user, array $attributes = [], string $state = 'unread'): InboxNotification
{
    return InboxNotification::factory()->for($user)->{$state}()->create(['tenant_organization_id' => $user->tenant_organization_id, ...$attributes]);
}

test('spec 022 FR-009: summary devuelve el contador de no leídas y las 10 últimas no archivadas', function () {
    foreach (range(1, 11) as $minutes) {
        myNotification($this->user, ['created_at' => now()->subMinutes($minutes)]);
    }
    myNotification($this->user, ['created_at' => now()->addMinute()], 'archived');
    $newest = myNotification($this->user, ['created_at' => now(), 'title' => 'Certificado disponible', 'body' => 'CER-2026-000004 de Gestor Norte', 'href' => '/admin/certificates/x'], 'read');

    $response = $this->actingAs($this->user)->getJson('/api/admin/me/notifications/summary')->assertOk();

    $response->assertJsonPath('data.unread_count', 11)
        ->assertJsonCount(10, 'data.latest')
        ->assertJsonPath('data.latest.0.uuid', $newest->uuid)
        ->assertJsonPath('data.latest.0.event', 'certificate.available')
        ->assertJsonPath('data.latest.0.category', 'certificates')
        ->assertJsonPath('data.latest.0.title', 'Certificado disponible')
        ->assertJsonPath('data.latest.0.body', 'CER-2026-000004 de Gestor Norte')
        ->assertJsonPath('data.latest.0.href', '/admin/certificates/x')
        ->assertJsonPath('data.latest.0.archived_at', null);
    expect(array_keys($response->json('data.latest.0')))->toEqualCanonicalizing(['uuid', 'event', 'category', 'title', 'body', 'href', 'is_test', 'created_at', 'read_at', 'archived_at']);
});

test('spec 022 FR-008: summary no cuenta las de permiso retirado ni las de otra organización', function () {
    myNotification($this->user, ['permission_code' => 'certificates.read']);
    myNotification($this->user, ['permission_code' => 'certificates.manage']);
    myNotification($this->user, ['tenant_organization_id' => Organization::factory()->create()->id]);

    $this->actingAs($this->user)->getJson('/api/admin/me/notifications/summary')->assertJsonPath('data.unread_count', 1);

    UserRole::query()->where('user_id', $this->user->id)->update(['is_active' => false]);

    $this->actingAs($this->user)->getJson('/api/admin/me/notifications/summary')->assertJsonPath('data.unread_count', 0);
});

test('spec 022 FR-011: PATCH marca leída y no leída', function () {
    $notification = myNotification($this->user);

    $this->actingAs($this->user)->patchJson("/api/admin/me/notifications/{$notification->uuid}", ['read' => true])
        ->assertOk()
        ->assertJsonPath('data.uuid', $notification->uuid);
    expect($notification->fresh()->read_at)->not->toBeNull();

    $this->actingAs($this->user)->patchJson("/api/admin/me/notifications/{$notification->uuid}", ['read' => false])
        ->assertOk()
        ->assertJsonPath('data.read_at', null);
    expect($notification->fresh()->read_at)->toBeNull();
});

test('spec 022 FR-011: archivar la marca leída; desarchivar la deja leída', function () {
    $notification = myNotification($this->user);

    $this->actingAs($this->user)->patchJson("/api/admin/me/notifications/{$notification->uuid}", ['archived' => true])->assertOk();
    $fresh = $notification->fresh();
    expect($fresh->archived_at)->not->toBeNull()->and($fresh->read_at)->not->toBeNull();

    $this->actingAs($this->user)->patchJson("/api/admin/me/notifications/{$notification->uuid}", ['archived' => false])
        ->assertOk()
        ->assertJsonPath('data.archived_at', null);
    expect($notification->fresh()->read_at)->not->toBeNull();
});

test('spec 022 FR-011: una archivada no puede quedar no leída', function () {
    $notification = myNotification($this->user, state: 'archived');

    $this->actingAs($this->user)->patchJson("/api/admin/me/notifications/{$notification->uuid}", ['read' => false])->assertUnprocessable();
    $this->actingAs($this->user)->patchJson("/api/admin/me/notifications/{$notification->uuid}", ['read' => false, 'archived' => false])->assertOk();

    expect($notification->fresh()->read_at)->toBeNull()->and($notification->fresh()->archived_at)->toBeNull();
});

test('spec 022 contracts §3: 422 con cuerpo vacío o valores no booleanos', function (array $body) {
    $notification = myNotification($this->user);

    $this->actingAs($this->user)->patchJson("/api/admin/me/notifications/{$notification->uuid}", $body)->assertUnprocessable();
})->with([[[]], [['read' => 'quizás']], [['archived' => 'x']], [['other' => true]]]);

test('spec 022 contracts §3: el error de validación nombra el campo en español', function () {
    $notification = myNotification($this->user);

    $message = $this->actingAs($this->user)
        ->patchJson("/api/admin/me/notifications/{$notification->uuid}", ['read' => 'si'])
        ->assertUnprocessable()
        ->json('errors.read.0');

    expect($message)->toContain('leída')->not->toContain('read');
});

test('spec 022 FR-016: ajena, de otra organización, con permiso retirado o inexistente responden el mismo 404', function () {
    $foreign = myNotification(User::factory()->create(['tenant_organization_id' => $this->organization->id]));
    $otherOrganization = myNotification($this->user, ['tenant_organization_id' => Organization::factory()->create()->id]);
    $withoutPermission = myNotification($this->user, ['permission_code' => 'certificates.manage']);

    $bodies = collect([$foreign->uuid, $otherOrganization->uuid, $withoutPermission->uuid, (string) Str::uuid(), 'no-es-uuid'])
        ->map(fn (string $uuid) => $this->actingAs($this->user)->patchJson("/api/admin/me/notifications/{$uuid}", ['read' => true])->assertNotFound()->json());

    expect($bodies->unique()->count())->toBe(1)
        ->and($foreign->fresh()->read_at)->toBeNull()
        ->and($otherOrganization->fresh()->read_at)->toBeNull()
        ->and($withoutPermission->fresh()->read_at)->toBeNull();
});

test('spec 022 FR-011: read-all marca solo las visibles del actor', function () {
    myNotification($this->user);
    myNotification($this->user);
    myNotification($this->user, state: 'read');
    $invisible = myNotification($this->user, ['permission_code' => 'certificates.manage']);
    $foreign = myNotification(User::factory()->create(['tenant_organization_id' => $this->organization->id]));

    $this->actingAs($this->user)->postJson('/api/admin/me/notifications/read-all')
        ->assertOk()
        ->assertExactJson(['data' => ['updated' => 2]]);

    expect($invisible->fresh()->read_at)->toBeNull()
        ->and($foreign->fresh()->read_at)->toBeNull()
        ->and(InboxNotification::query()->where('user_id', $this->user->id)->whereNull('read_at')->count())->toBe(1);
});

test('spec 022 contracts §5: 401 sin sesión', function (string $method, string $uri) {
    $this->json($method, $uri, ['read' => true])->assertUnauthorized();
})->with([
    ['GET', '/api/admin/me/notifications/summary'],
    ['GET', '/api/admin/me/notifications'],
    ['PATCH', '/api/admin/me/notifications/'.Str::uuid()],
    ['POST', '/api/admin/me/notifications/read-all'],
]);

test('spec 022 FR-013: el staff y cualquier usuario sin permisos tiene su bandeja', function () {
    $plain = User::factory()->create(['tenant_organization_id' => $this->organization->id]);
    myNotification($plain);

    $this->actingAs($plain)->getJson('/api/admin/me/notifications/summary')->assertOk()->assertJsonPath('data.unread_count', 1);
});

test('spec 022 FR-017: limitador inbox de 60 por minuto por usuario, con Retry-After', function () {
    RateLimiter::clear('inbox:'.$this->user->id);

    foreach (range(1, 60) as $ignored) {
        $this->actingAs($this->user)->getJson('/api/admin/me/notifications/summary')->assertOk();
    }

    $this->actingAs($this->user)->getJson('/api/admin/me/notifications/summary')
        ->assertTooManyRequests()
        ->assertHeader('Retry-After');

    // Otro usuario no comparte el balde.
    $other = User::factory()->create(['tenant_organization_id' => $this->organization->id]);
    $this->actingAs($other)->getJson('/api/admin/me/notifications/summary')->assertOk();
});
