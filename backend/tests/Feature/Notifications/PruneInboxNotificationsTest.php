<?php

use App\Models\InboxNotification;
use App\Models\Organization;
use App\Models\User;
use Database\Seeders\NotificationEventSeeder;
use Illuminate\Console\Scheduling\Schedule;

// Spec 022 (T017, US3; FR-015, research R7): las leídas o archivadas de más
// de 30 días se borran; las no leídas, nunca por antigüedad.

beforeEach(function () {
    $this->seed(NotificationEventSeeder::class);
});

test('spec 022 FR-015: borra las leídas o archivadas de más de 30 días y conserva las no leídas y las recientes', function () {
    $oldRead = InboxNotification::factory()->create(['created_at' => now()->subDays(60), 'read_at' => now()->subDays(31)]);
    $oldArchived = InboxNotification::factory()->create(['created_at' => now()->subDays(60), 'read_at' => now()->subDays(40), 'archived_at' => now()->subDays(31)]);
    $recentlyArchived = InboxNotification::factory()->create(['created_at' => now()->subDays(60), 'read_at' => now()->subDays(40), 'archived_at' => now()->subDays(29)]);
    $recentRead = InboxNotification::factory()->create(['created_at' => now()->subDays(60), 'read_at' => now()->subDays(29)]);
    $recentUnread = InboxNotification::factory()->create(['created_at' => now()->subDays(179), 'read_at' => null]);

    $this->artisan('notifications:prune-inbox')->assertSuccessful();

    expect(InboxNotification::query()->pluck('id')->sort()->values()->all())
        ->toBe(collect([$recentlyArchived->id, $recentRead->id, $recentUnread->id])->sort()->values()->all());
    expect(InboxNotification::query()->whereKey([$oldRead->id, $oldArchived->id])->exists())->toBeFalse();
});

test('spec 022 T022 H4 Clarification 20: borra las no leídas de más de 180 días', function () {
    $oldUnread = InboxNotification::factory()->create(['created_at' => now()->subDays(181), 'read_at' => null]);
    $oldUnreadArchived = InboxNotification::factory()->create(['created_at' => now()->subDays(400), 'read_at' => null]);
    $recentUnread = InboxNotification::factory()->create(['created_at' => now()->subDays(179), 'read_at' => null]);

    $this->artisan('notifications:prune-inbox')->assertSuccessful();

    expect(InboxNotification::query()->pluck('id')->all())->toBe([$recentUnread->id])
        ->and(InboxNotification::query()->whereKey([$oldUnread->id, $oldUnreadArchived->id])->exists())->toBeFalse();
});

test('spec 022 T022 H4 Clarification 20: borra todas las de usuarios desactivados o borrados', function () {
    $active = User::factory()->create();
    $inactive = User::factory()->create(['is_active' => false]);
    $deleted = User::factory()->create();
    $kept = InboxNotification::factory()->for($active)->create(['tenant_organization_id' => $active->tenant_organization_id ?? Organization::factory()->create()->id]);
    InboxNotification::factory()->for($inactive)->create(['tenant_organization_id' => Organization::factory()->create()->id]);
    InboxNotification::factory()->for($deleted)->create(['tenant_organization_id' => Organization::factory()->create()->id]);
    $deleted->delete();

    $this->artisan('notifications:prune-inbox', ['--chunk' => 1])->assertSuccessful();

    expect(InboxNotification::query()->pluck('id')->all())->toBe([$kept->id]);
});

test('spec 022 FR-015: borra por lotes', function () {
    InboxNotification::factory()->count(5)->create(['created_at' => now()->subDays(60), 'read_at' => now()->subDays(31)]);

    $this->artisan('notifications:prune-inbox', ['--chunk' => 2])->assertSuccessful();

    expect(InboxNotification::query()->count())->toBe(0);
});

test('spec 022 FR-015: la depuración está programada una vez al día', function () {
    $event = collect(app(Schedule::class)->events())->first(fn ($event) => str_contains((string) $event->command, 'notifications:prune-inbox'));

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('0 0 * * *');
});
