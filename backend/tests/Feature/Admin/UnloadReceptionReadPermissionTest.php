<?php

use App\Models\Branch;
use App\Models\ManifestUnload;
use App\Models\TransportRoute;
use App\Models\UnloadReception;
use App\Models\UnloadReceptionGroup;
use App\Models\UnloadRequest;
use App\Models\UnloadRequestStatus;
use App\Policies\ManifestUnloadPolicy;
use Tests\Support\CollectionRouteScenario;

// Spec 029 (Clarification 13; decisión del usuario): `unload_receptions.read`
// deja ver el listado y el detalle del lado de la planta (Dirección de
// planta); pesar sigue exigiendo `unload_receptions.weigh`.

beforeEach(function () {
    CollectionRouteScenario::seedCatalogs($this);
    $this->carrier = CollectionRouteScenario::organization('GESTOR');
    $this->plantOrganization = CollectionRouteScenario::organization('GESTOR');
    $this->plant = Branch::factory()->create(['organization_id' => $this->plantOrganization->id]);
    $this->director = actorWithSeededRoles(['DIRECCION_PLANTA'], $this->plantOrganization->id);
    $this->operations = actorWithSeededRoles(['OPERACIONES'], $this->plantOrganization->id);

    $route = TransportRoute::factory()->trip('EJEC')->create(['organization_id' => $this->carrier->id]);
    $unloadRequest = UnloadRequest::factory()->create([
        'tenant_organization_id' => $route->organization_id, 'carrier_organization_id' => $route->organization_id,
        'receiving_branch_id' => $this->plant->id, 'transport_route_id' => $route->id,
        'unload_request_status_id' => (int) UnloadRequestStatus::query()->where('code', 'APPROVED')->value('id'),
    ]);
    $this->reception = UnloadReception::factory()->create([
        'transport_route_id' => $route->id, 'receiving_branch_id' => $this->plant->id, 'unload_request_id' => $unloadRequest->id,
        'status' => UnloadReception::STATUS_DECLARED, 'declared_at' => now(),
    ]);
    UnloadReceptionGroup::factory()->create(['unload_reception_id' => $this->reception->id, 'gestor_organization_id' => $this->plantOrganization->id]);
});

test('spec 029 Clarification 13: Dirección de planta ve el listado y el detalle de la planta, sin pesar', function () {
    expect($this->director->hasPermission('unload_receptions.read'))->toBeTrue()
        ->and($this->director->hasPermission('unload_receptions.weigh'))->toBeFalse();

    $this->actingAs($this->director)->getJson('/api/admin/unload-receptions')->assertOk()
        ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $this->reception->id);
    $this->actingAs($this->director)->getJson("/api/admin/unload-receptions/{$this->reception->id}")->assertOk();
    $this->actingAs($this->director)->postJson("/api/admin/unload-receptions/{$this->reception->id}/weigh", [])->assertForbidden();
});

test('spec 029 Clarification 13: OPERACIONES y ADMINISTRADOR conservan la lectura (read y weigh); otra organización no ve', function () {
    expect($this->operations->hasPermission('unload_receptions.read'))->toBeTrue();
    $this->actingAs($this->operations)->getJson('/api/admin/unload-receptions?side=plant')->assertOk()->assertJsonPath('meta.total', 1);

    $stranger = actorWithSeededRoles(['DIRECCION_PLANTA'], CollectionRouteScenario::organization('GESTOR')->id);
    $this->actingAs($stranger)->getJson('/api/admin/unload-receptions?side=plant')->assertOk()->assertJsonPath('meta.total', 0);
    $this->actingAs($stranger)->getJson("/api/admin/unload-receptions/{$this->reception->id}")->assertForbidden();
});

test('spec 029 code-review 6: Dirección de planta ve el MDE del recorrido de su planta (unload_receptions.read); otra organización no', function () {
    $manifest = ManifestUnload::factory()->make([
        'transport_route_stop_id' => 999999,
        'receiving_organization_id' => $this->plantOrganization->id,
    ]);
    $stranger = actorWithSeededRoles(['DIRECCION_PLANTA'], CollectionRouteScenario::organization('GESTOR')->id);

    expect($this->director->hasPermission('manifest_unloads.read'))->toBeFalse()
        ->and($this->director->hasPermission('unload_receptions.weigh'))->toBeFalse()
        ->and((new ManifestUnloadPolicy)->viewRouteManifest($this->director, $manifest))->toBeTrue()
        ->and((new ManifestUnloadPolicy)->viewRouteManifest($stranger, $manifest))->toBeFalse();
});
