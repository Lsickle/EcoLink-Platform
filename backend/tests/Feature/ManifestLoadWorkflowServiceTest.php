<?php

use App\Models\ManifestLoad;
use App\Models\ManifestStatus;
use App\Models\Organization;
use App\Models\WorkflowLog;
use App\Services\ManifestLoadWorkflowService;
use Database\Seeders\ManifestLoadWorkflowSeeder;
use Database\Seeders\ManifestStatusSeeder;
use Database\Seeders\OrganizationStatusSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\PlatformOrganizationSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Symfony\Component\HttpKernel\Exception\HttpException;

// Spec 013 (research R2.2, hallazgo 2 del plan, T018): `authorizeActor` en el
// servicio de workflow del manifiesto y anulación (VOIDED) que libera el índice.

beforeEach(function () {
    foreach ([OrganizationStatusSeeder::class, PlatformOrganizationSeeder::class, RoleSeeder::class, PermissionSeeder::class,
        RolePermissionSeeder::class, ManifestStatusSeeder::class, ManifestLoadWorkflowSeeder::class] as $seeder) {
        $this->seed($seeder);
    }

    $this->carrier = Organization::factory()->create();
});

function wfManifest(string $code, Organization $carrier, array $attributes = []): ManifestLoad
{
    $manifest = ManifestLoad::factory()->create(['tenant_organization_id' => $carrier->id, 'carrier_organization_id' => $carrier->id, ...$attributes]);
    $manifest->forceFill(['manifest_status_id' => ManifestStatus::query()->where('code', $code)->value('id')])->save();

    return $manifest->fresh();
}

test('hallazgo 2: con authorizeActor false un ADMINISTRADOR sin LOGÍSTICA pasa DRAFT -> GENERATED; con true, 403', function () {
    $admin = actorWithSeededRoles(['ADMINISTRADOR'], $this->carrier->id);
    $manifest = wfManifest('DRAFT', $this->carrier);

    expect(fn () => ManifestLoadWorkflowService::transition($manifest, $admin, 'GENERATED'))
        ->toThrow(HttpException::class);

    $generated = ManifestLoadWorkflowService::transition($manifest->fresh(), $admin, 'GENERATED', authorizeActor: false);

    expect($generated->statusCode())->toBe('GENERATED');
});

test('P2: VOIDED y CANCELLED apagan is_active y liberan manifest_loads_active_unique', function (string $from, string $to) {
    $actor = actorWithSeededRoles(['LOGÍSTICA'], $this->carrier->id);
    $manifest = wfManifest($from, $this->carrier);

    $attributes = $to === 'VOIDED' ? ['voided_at' => now(), 'void_reason' => 'Corrección', 'voided_by' => $actor->id] : [];
    $done = ManifestLoadWorkflowService::transition($manifest, $actor, $to, authorizeActor: false, attributes: $attributes);

    expect($done->is_active)->toBeFalse()
        ->and($done->statusCode())->toBe($to);

    // El índice parcial ya no lo cuenta: cabe otro activo en la misma programación.
    $replacement = ManifestLoad::factory()->create([
        'tenant_organization_id' => $this->carrier->id, 'carrier_organization_id' => $this->carrier->id,
        'transport_schedule_id' => $manifest->transport_schedule_id,
    ]);
    expect($replacement->is_active)->toBeTrue();
})->with([
    ['SIGNED', 'VOIDED'],
    ['GENERATED', 'VOIDED'],
    ['GENERATED', 'CANCELLED'],
]);

test('cada transición deja su WorkflowLog con process_type MANIFEST_LOAD', function () {
    $actor = actorWithSeededRoles(['LOGÍSTICA'], $this->carrier->id);
    $manifest = wfManifest('DRAFT', $this->carrier);

    ManifestLoadWorkflowService::transition($manifest, $actor, 'GENERATED');

    $log = WorkflowLog::query()->where('process_type', 'MANIFEST_LOAD')->where('process_id', $manifest->id)->sole();
    expect($log->previous_status)->toBe('DRAFT')
        ->and($log->new_status)->toBe('GENERATED')
        ->and($log->tenant_organization_id)->toBe($this->carrier->id);
});
