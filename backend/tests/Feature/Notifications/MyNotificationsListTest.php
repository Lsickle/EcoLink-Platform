<?php

use App\Models\InboxNotification;
use App\Models\NotificationEvent;
use App\Models\Organization;
use App\Models\User;
use Database\Seeders\NotificationEventSeeder;
use Illuminate\Support\Carbon;

// Spec 022 (T016, US3; contracts §2; FR-008, FR-010): página de
// notificaciones con filtros y paginación.

beforeEach(function () {
    $this->seed(NotificationEventSeeder::class);
    $this->organization = Organization::factory()->create();
    $this->user = inboxUserWithPermission($this->organization, 'certificates.read');
});

function listNotification(User $user, string $eventCode = 'certificate.available', array $attributes = [], string $state = 'unread'): InboxNotification
{
    return InboxNotification::factory()->for($user)->{$state}()->create([
        'tenant_organization_id' => $user->tenant_organization_id,
        'notification_event_id' => NotificationEvent::query()->where('code', $eventCode)->value('id'),
        ...$attributes,
    ]);
}

test('spec 022 FR-010: por defecto lista las no archivadas, de la más reciente a la más antigua, paginadas', function () {
    foreach (range(1, 25) as $minutes) {
        listNotification($this->user, attributes: ['created_at' => now()->subMinutes($minutes)]);
    }
    listNotification($this->user, state: 'archived');

    $first = $this->actingAs($this->user)->getJson('/api/admin/me/notifications?per_page=20')->assertOk();

    $first->assertJsonCount(20, 'data')
        ->assertJsonPath('meta.current_page', 1)
        ->assertJsonPath('meta.last_page', 2)
        ->assertJsonPath('meta.per_page', 20)
        ->assertJsonPath('meta.total', 25);
    $dates = collect($first->json('data'))->pluck('created_at');
    expect($dates->all())->toBe($dates->sortDesc()->values()->all());

    $this->actingAs($this->user)->getJson('/api/admin/me/notifications?per_page=20&page=2')->assertJsonCount(5, 'data');
});

test('spec 022 FR-010: status unread y archived', function () {
    listNotification($this->user);
    listNotification($this->user, state: 'read');
    $archived = listNotification($this->user, state: 'archived');

    $this->actingAs($this->user)->getJson('/api/admin/me/notifications?status=unread')->assertJsonPath('meta.total', 1);
    $this->actingAs($this->user)->getJson('/api/admin/me/notifications?status=active')->assertJsonPath('meta.total', 2);
    $this->actingAs($this->user)->getJson('/api/admin/me/notifications?status=archived')
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.uuid', $archived->uuid);
});

test('spec 022 FR-010: filtro por módulo y meta.categories con los módulos presentes sin aplicar el filtro', function () {
    listNotification($this->user, 'certificate.available');
    listNotification($this->user, 'waste.rejected');
    listNotification($this->user, 'waste.rejected', state: 'archived');

    $this->actingAs($this->user)->getJson('/api/admin/me/notifications?category=wastes')
        ->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.category', 'wastes')
        ->assertJsonPath('meta.categories', ['certificates', 'wastes']);
});

test('spec 022 FR-010: from y to son fechas de America/Bogota, inclusivas', function () {
    // 2026-11-20 23:30 en Bogotá = 2026-11-21 04:30 UTC.
    $lateOn20 = listNotification($this->user, attributes: ['created_at' => Carbon::parse('2026-11-21 04:30:00', 'UTC')]);
    $on21 = listNotification($this->user, attributes: ['created_at' => Carbon::parse('2026-11-21 15:00:00', 'UTC')]);
    listNotification($this->user, attributes: ['created_at' => Carbon::parse('2026-11-23 15:00:00', 'UTC')]);

    $this->actingAs($this->user)->getJson('/api/admin/me/notifications?from=2026-11-20&to=2026-11-20')
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.uuid', $lateOn20->uuid);
    $this->actingAs($this->user)->getJson('/api/admin/me/notifications?from=2026-11-21&to=2026-11-22')
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.uuid', $on21->uuid);
});

test('spec 022 FR-008: solo las visibles del actor', function () {
    listNotification($this->user);
    listNotification($this->user, attributes: ['permission_code' => 'certificates.manage']);
    listNotification($this->user, attributes: ['tenant_organization_id' => Organization::factory()->create()->id]);
    listNotification(User::factory()->create(['tenant_organization_id' => $this->organization->id]));

    $this->actingAs($this->user)->getJson('/api/admin/me/notifications')
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('meta.categories', ['certificates']);
});

test('spec 022 contracts §2: valida status, categoría, fechas y per_page hasta 50', function (string $query) {
    $this->actingAs($this->user)->getJson("/api/admin/me/notifications?{$query}")->assertUnprocessable();
})->with(['status=todas', 'category=otro', 'from=ayer', 'from=2026-11-22&to=2026-11-21', 'per_page=51', 'per_page=0']);
