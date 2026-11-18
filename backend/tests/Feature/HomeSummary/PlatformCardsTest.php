<?php

use App\Models\InvitationRequest;
use App\Models\ManifestLoad;
use App\Models\ManifestStatus;
use App\Models\Organization;
use App\Models\OrganizationStatus;
use App\Models\User;
use Database\Seeders\SidebarModuleSeeder;
use Illuminate\Support\Carbon;
use Tests\Support\CollectionRouteScenario;

// Spec 017 (T030, US6, FR-015, aclaraciones 1, 4 y 7, SC-002): tarjetas de
// plataforma del personal de EcoLink -- solicitudes de invitación sin revisar,
// organizaciones en Prospecto sin activar y manifiestos con conservación
// vencida. Audiencia staff: un Administrador de cliente no las ve, y el staff
// no recibe ninguna tarjeta de cliente.

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-11-17 10:00', 'America/Bogota'));
    $this->s = CollectionRouteScenario::make($this, crewAccounts: false);
    $this->seed(SidebarModuleSeeder::class);
    $this->s->gestor->enableAllSidebarModulesByDefault();
    $this->staff = $this->s->staffUser();
    $this->prospectStatusId = OrganizationStatus::query()->where('code', 'PRO')->value('id');
});

afterEach(fn () => Carbon::setTestNow());

/** @return array<string, array<string, mixed>> */
function pcCards($test, User $user): array
{
    return collect($test->actingAs($user)->getJson('/api/admin/home-summary?refresh=1')->assertOk()->json('cards'))->keyBy('key')->all();
}

/** Manifiesto anulado (sin firmas) con la conservación dada: entra al listado de vencidos si ya pasó. */
function pcVoidedManifest(string $retentionUntil): ManifestLoad
{
    return ManifestLoad::factory()->create([
        'manifest_status_id' => ManifestStatus::query()->where('code', 'VOIDED')->value('id'),
        'is_active' => false,
        'voided_at' => now(),
        'void_reason' => 'Prueba spec 017',
        'retention_until' => $retentionUntil,
    ]);
}

test('spec 017 T030 FR-015: el personal de EcoLink recibe exactamente las tres tarjetas de plataforma, en el orden del catálogo, aunque tenga permisos operativos', function () {
    // El ADMINISTRADOR de EcoLink tiene `transport_schedules.read`, `branches.read`, etc.
    expect($this->staff->hasPermission('transport_schedules.read'))->toBeTrue();

    expect(array_keys(pcCards($this, $this->staff)))->toBe(['invitation_requests', 'organizations_to_review', 'retention_expired'])
        ->and(collect(pcCards($this, $this->staff))->pluck('module')->unique()->values()->all())->toBe(['PLATAFORMA']);
});

test('spec 017 T030 aclaración 7: un Administrador de una organización cliente no ve tarjetas de plataforma', function () {
    $tenantAdmin = actorWithSeededRoles(['ADMINISTRADOR'], $this->s->gestor->id);
    $cards = pcCards($this, $tenantAdmin);

    expect($cards)->not->toBeEmpty()
        ->and(collect($cards)->pluck('module')->all())->not->toContain('PLATAFORMA');
});

test('spec 017 T030 SC-002: solicitudes de invitación = PENDING, igual que el listado con status=PENDING', function () {
    InvitationRequest::factory()->count(2)->create();
    InvitationRequest::factory()->create(['status' => 'APPROVED']);
    InvitationRequest::factory()->create(['status' => 'REJECTED']);

    $card = pcCards($this, $this->staff)['invitation_requests'];
    $total = $this->actingAs($this->staff)->getJson('/api/admin/invitation-requests?status=PENDING')->assertOk()->json('total');

    expect($card)->toBe([
        'key' => 'invitation_requests',
        'module' => 'PLATAFORMA',
        'label' => 'Solicitudes de invitación',
        'status' => 'ok',
        'count' => 2,
        'breakdown' => [],
        'href' => '/admin/invitation-requests',
    ])->and($total)->toBe(2);
});

test('spec 017 T030 aclaración 4 / SC-002: organizaciones por revisar = Prospecto sin activar, igual que el listado con status=PRO&active=0', function () {
    Organization::factory()->count(2)->create(['organization_status_id' => $this->prospectStatusId, 'is_active' => false]);
    Organization::factory()->create(['organization_status_id' => $this->prospectStatusId, 'is_active' => true]);
    Organization::factory()->create(['is_active' => false]);

    $card = pcCards($this, $this->staff)['organizations_to_review'];
    $total = $this->actingAs($this->staff)->getJson('/api/admin/organizations?status=PRO&active=0')->assertOk()->json('total');

    expect($card)->toMatchArray([
        'module' => 'PLATAFORMA',
        'label' => 'Organizaciones por revisar',
        'status' => 'ok',
        'href' => '/admin/organizations?status=PRO&active=0',
    ])->and($card['count'])->toBe($total)->toBeGreaterThanOrEqual(2);
});

test('spec 017 T030 SC-002: manifiestos con conservación vencida, igual que el listado retention-expired', function () {
    pcVoidedManifest('2026-11-16');
    pcVoidedManifest('2020-01-01');
    // Vence hoy (no antes de hoy) o más adelante: no cuenta.
    pcVoidedManifest('2026-11-17');
    pcVoidedManifest('2031-11-17');

    $card = pcCards($this, $this->staff)['retention_expired'];
    $total = $this->actingAs($this->staff)->getJson('/api/admin/manifest-loads/retention-expired')->assertOk()->json('total');

    expect($card)->toBe([
        'key' => 'retention_expired',
        'module' => 'PLATAFORMA',
        'label' => 'Manifiestos con conservación vencida',
        'status' => 'ok',
        'count' => 2,
        'breakdown' => [],
        'href' => '/admin/manifest-loads/retention-expired',
    ])->and($total)->toBe(2);
});

test('spec 017 T030 R6: el staff sin users.create ni manifest_loads.read solo ve organizaciones por revisar (solo exige ser staff)', function () {
    $bareStaff = User::factory()->create(['tenant_organization_id' => $this->staff->tenant_organization_id]);

    expect(array_keys(pcCards($this, $bareStaff)))->toBe(['organizations_to_review']);
});
