<?php

use App\Services\Storage\StorageInventoryService;
use Tests\Support\StorageInventoryScenario;

// Spec 027 (T006; contracts §1; US1, US3; FR-016 a FR-018, FR-022): mapa con
// la ocupación y el nivel de cada espacio, contenido, Por ubicar y buscador.
// Fuera de la organización dueña, el 404 idéntico; Técnico y staff solo leen.

beforeEach(function () {
    $this->s = StorageInventoryScenario::make($this);
    $this->ops = $this->s->c->gestorOperations;
    $this->branchId = $this->s->c->plant->id;
    StorageInventoryService::place($this->ops, $this->s->lot, $this->s->spaceA, '750.000', null);
    StorageInventoryService::place($this->ops, $this->s->perWaste['w2'], $this->s->spaceB, '10.000', null);
});

test('spec 027 FR-016 FR-006 contracts §1: el mapa trae el diseño y la ocupación, el porcentaje y el nivel de cada espacio', function () {
    $data = $this->actingAs($this->ops)->getJson("/api/admin/branches/{$this->branchId}/storage-inventory")->assertOk()->json('data');
    $spaces = collect($data['spaces'])->keyBy('id');

    expect($data['branch']['id'])->toBe($this->branchId)
        ->and(collect($data['floors'])->pluck('name')->all())->toBe(['Piso 1', 'Piso 2'])
        ->and($data['permissions'])->toBe(['operate' => true, 'manage' => false])
        ->and($spaces[$this->s->spaceA->id])->toMatchArray(['capacity_unit' => 'KG', 'used' => '750.000', 'percent' => '75.00', 'level' => 'YELLOW', 'lots_count' => 1])
        ->and($spaces[$this->s->spaceB->id])->toMatchArray(['used' => '10.000', 'percent' => '1.00', 'level' => 'GREEN', 'lots_count' => 1])
        ->and($spaces[$this->s->spaceL->id])->toMatchArray(['capacity_unit' => 'L', 'used' => '0.000', 'level' => 'GREEN', 'lots_count' => 0]);
});

test('spec 027 US3 contracts §1: el contenido de un espacio trae cada residuo, su cantidad, el ingreso y quién lo ubicó', function () {
    $data = $this->actingAs($this->ops)->getJson("/api/admin/storage-spaces/{$this->s->spaceA->id}/contents")->assertOk()->json('data');

    expect($data['space'])->toMatchArray(['id' => $this->s->spaceA->id, 'name' => 'A1', 'capacity_unit' => 'KG'])
        ->and($data['space']['area']['name'])->toBe('Bodega A')
        ->and($data['space']['floor']['name'])->toBe('Piso 1')
        ->and($data['used'])->toBe('750.000')
        ->and($data['free'])->toBe('250.000')
        ->and($data['items'])->toHaveCount(1)
        ->and($data['items'][0])->toMatchArray(['quantity_kg' => '750.000', 'quantity_l' => null, 'first_placed_by' => ['name' => $this->ops->person?->full_name ?? $this->ops->username]])
        ->and($data['items'][0]['lot'])->toMatchArray(['lot_uuid' => $this->s->lot->uuid, 'kind' => 'GROUPED', 'generators_count' => 3, 'generator' => null, 'service_request' => null]);

    $perWaste = $this->actingAs($this->ops)->getJson("/api/admin/storage-spaces/{$this->s->spaceB->id}/contents")->assertOk()->json('data.items.0.lot');
    expect($perWaste['kind'])->toBe('PER_WASTE')
        ->and($perWaste['generator'])->not->toBeNull()
        ->and($perWaste['service_request']['code'])->not->toBeNull();
});

test('spec 027 FR-017 contracts §1: Por ubicar lista los residuos recibidos en la sede con lo que les queda por ubicar', function () {
    $rows = collect($this->actingAs($this->ops)->getJson("/api/admin/branches/{$this->branchId}/storage-inventory/unplaced")->assertOk()->json('data'));
    $grouped = $rows->firstWhere('lot.lot_uuid', $this->s->lot->uuid);

    expect($grouped)->toMatchArray(['unplaced_kg' => '750.000'])
        ->and($grouped['treatment']['name'])->not->toBeEmpty()
        ->and($grouped['received_at'])->not->toBeNull()
        ->and($rows->pluck('unplaced_kg')->every(fn ($kg) => bccomp($kg, '0', 3) === 1))->toBeTrue()
        ->and($rows->pluck('lot.lot_uuid'))->not->toContain($this->s->perWaste['gestor2']->uuid);
});

test('spec 027 FR-018 contracts §1: el buscador encuentra por generador también el agrupado que lo contiene, con sus ubicaciones', function () {
    $rows = collect($this->actingAs($this->ops)->getJson("/api/admin/branches/{$this->branchId}/storage-inventory/search?q=generador tres")->assertOk()->json('data'));
    $grouped = $rows->firstWhere('lot.lot_uuid', $this->s->lot->uuid);

    expect($grouped['placements'])->toHaveCount(1)
        ->and($grouped['placements'][0])->toMatchArray(['space' => ['id' => $this->s->spaceA->id, 'name' => 'A1'], 'quantity_kg' => '750.000'])
        ->and($grouped['placements'][0]['floor'])->toMatchArray(['id' => $this->s->floor->id, 'name' => 'Piso 1'])
        ->and($grouped['placements'][0]['area']['name'])->toBe('Bodega A');

    $code = StorageInventoryScenario::requestCodeOf($this->s->perWaste['w2']);
    $byCode = collect($this->actingAs($this->ops)->getJson("/api/admin/branches/{$this->branchId}/storage-inventory/search?q=".urlencode($code))->assertOk()->json('data'));
    expect($byCode->pluck('lot.lot_uuid'))->toContain($this->s->perWaste['w2']->uuid);

    $this->actingAs($this->ops)->getJson("/api/admin/branches/{$this->branchId}/storage-inventory/search?q=x")->assertUnprocessable()->assertJsonValidationErrors(['q']);
});

test('spec 027 FR-022 SC-006: otra organización y un generador reciben el 404 idéntico; sin storage_areas.read, 403', function () {
    $paths = [
        "/api/admin/branches/{$this->branchId}/storage-inventory",
        "/api/admin/branches/{$this->branchId}/storage-inventory/unplaced",
        "/api/admin/branches/{$this->branchId}/storage-inventory/search?q=ab",
        "/api/admin/storage-spaces/{$this->s->spaceA->id}/contents",
    ];

    foreach ([$this->s->c->gestor2Admin, $this->s->c->strangerAdmin, $this->s->c->generatorAdmin, $this->s->c->subgestorAdmin] as $actor) {
        foreach ($paths as $path) {
            $this->actingAs($actor)->getJson($path)->assertNotFound()->assertJsonPath('message', 'El recurso no existe.');
        }
    }

    $this->actingAs($this->ops)->getJson('/api/admin/branches/999999999/storage-inventory')->assertNotFound()->assertJsonPath('message', 'El recurso no existe.');
    $this->actingAs($this->ops)->getJson('/api/admin/storage-spaces/abc/contents')->assertNotFound()->assertJsonPath('message', 'El recurso no existe.');
    $this->actingAs($this->s->c->gestorLogistics)->getJson($paths[0])->assertForbidden();
});

test('spec 027 FR-022 US1-4: el Técnico ambiental y el staff ven todo, sin acciones', function () {
    $staff = actorWithSeededRoles(['ADMINISTRADOR'], $this->s->c->platform->id);

    foreach ([$this->s->c->gestorTechnician, $staff] as $actor) {
        $this->actingAs($actor)->getJson("/api/admin/branches/{$this->branchId}/storage-inventory")->assertOk()->assertJsonPath('data.permissions.operate', false);
        $this->actingAs($actor)->getJson("/api/admin/storage-spaces/{$this->s->spaceA->id}/contents")->assertOk()->assertJsonPath('data.used', '750.000');
    }
});
