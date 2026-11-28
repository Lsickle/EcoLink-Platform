<?php

use App\Models\Branch;
use App\Models\BranchLocation;
use App\Models\Organization;
use App\Models\SecurityLog;
use App\Models\StorageArea;
use App\Models\StorageFloor;
use Illuminate\Support\Str;
use Tests\Support\StorageLayoutScenario;

// Spec 026 (T008; contracts §1–§5; FR-001 a FR-012; CU-075–077
// provisionales): diseño de áreas de almacenamiento por sede.

beforeEach(function () {
    scrSeedCatalogs();

    $this->gestor = scrOrganization('GESTOR');
    $this->branch = Branch::factory()->create(['organization_id' => $this->gestor->id, 'name' => 'Planta Mosquera']);
    $this->admin = scrUser($this->gestor->id);
});

test('spec 026 FR-001 contracts §1: una sede sin pisos devuelve la sede, pisos vacíos y permissions.manage', function () {
    $this->actingAs($this->admin)->getJson("/api/admin/branches/{$this->branch->id}/storage-layout")
        ->assertOk()
        ->assertJsonPath('data.branch.id', $this->branch->id)
        ->assertJsonPath('data.branch.name', 'Planta Mosquera')
        ->assertJsonPath('data.branch.is_active', true)
        ->assertJsonPath('data.floors', [])
        ->assertJsonPath('data.permissions.manage', true);
});

test('spec 026 FR-001 contracts §2: crea un piso, aparece en el layout y no repite nombre en la sede', function () {
    $this->actingAs($this->admin)->postJson("/api/admin/branches/{$this->branch->id}/storage-floors", ['name' => 'Piso 1'])
        ->assertCreated()
        ->assertJsonPath('data.name', 'Piso 1')
        ->assertJsonPath('data.version', 1)
        ->assertJsonPath('data.areas', []);

    $this->actingAs($this->admin)->postJson("/api/admin/branches/{$this->branch->id}/storage-floors", ['name' => 'piso 1'])
        ->assertUnprocessable()->assertJsonValidationErrors('name');

    $this->actingAs($this->admin)->getJson("/api/admin/branches/{$this->branch->id}/storage-layout")
        ->assertJsonCount(1, 'data.floors')
        ->assertJsonPath('data.floors.0.name', 'Piso 1');
});

test('spec 026 FR-010 contracts §2: renombrar un piso exige su versión; con una vieja, 409 FLOOR_CHANGED', function () {
    $floor = StorageLayoutScenario::floor($this);

    $this->actingAs($this->admin)->putJson("/api/admin/storage-floors/{$floor->id}", ['name' => 'Planta baja', 'sort_order' => 2, 'expected_version' => 1])
        ->assertOk()->assertJsonPath('data.name', 'Planta baja')->assertJsonPath('data.sort_order', 2)->assertJsonPath('data.version', 2);

    $this->actingAs($this->admin)->putJson("/api/admin/storage-floors/{$floor->id}", ['name' => 'Otra', 'sort_order' => 1, 'expected_version' => 1])
        ->assertStatus(409)->assertJsonPath('code', 'FLOOR_CHANGED')->assertJsonPath('current_version', 2);
});

test('spec 026 edge case "Piso con áreas" contracts §2: un piso con áreas no se elimina (422 FLOOR_HAS_AREAS); vacío, sí', function () {
    $floor = StorageLayoutScenario::floor($this);
    StorageLayoutScenario::area($this, $floor);

    $this->actingAs($this->admin)->deleteJson("/api/admin/storage-floors/{$floor->id}", ['expected_version' => 1])
        ->assertUnprocessable()->assertJsonPath('code', 'FLOOR_HAS_AREAS');

    $empty = StorageLayoutScenario::floor($this, 'Piso 2');
    $this->actingAs($this->admin)->deleteJson("/api/admin/storage-floors/{$empty->id}", ['expected_version' => 1])->assertNoContent();

    expect(StorageFloor::query()->find($empty->id))->toBeNull()
        ->and(StorageFloor::withTrashed()->find($empty->id)?->deleted_at)->not->toBeNull();
});

test('spec 026 FR-002 FR-004 FR-008 contracts §3: crea un área rectangular de 20 × 12 m con su único espacio', function () {
    $area = StorageLayoutScenario::area($this, StorageLayoutScenario::floor($this));

    expect($area['shape'])->toBe('RECT')
        ->and($area['length'])->toBe(20)->and($area['width'])->toBe(12)
        ->and($area['version'])->toBe(1)
        ->and($area['spaces'])->toHaveCount(1);

    $space = $area['spaces'][0];
    expect($area['layout'])->toBe(['space_id' => $space['id']])
        ->and($space['name'])->toBe('Bodega RESPEL')
        ->and($space['height_m'])->toBe(5)
        ->and($space['max_capacity'])->toBe('20000.000')
        ->and($space['capacity_unit'])->toBe('KG')
        ->and($space['warn_pct'])->toBe(70)->and($space['crit_pct'])->toBe(90)
        ->and($space['area_m2'])->toEqual(240)
        ->and($space['volume_m3'])->toEqual(1200)
        ->and($space['has_stock'])->toBeFalse()
        ->and($space['stored_quantity'])->toBe('0.000');

    $location = BranchLocation::query()->findOrFail($space['id']);
    expect($location->location_type)->toBe(BranchLocation::TYPE_STORAGE)
        ->and($location->branch_id)->toBe($this->branch->id)
        ->and([$location->coordinate_x, $location->coordinate_y, $location->canvas_width, $location->canvas_height])->toBe([0, 0, 20, 12]);
});

test('spec 026 FR-002 FR-008 contracts §3: crea una elipse (piscina de lodos 12 × 8 m, 2 m de profundidad, en litros) y una forma libre', function () {
    $floor = StorageLayoutScenario::floor($this);

    $ellipse = StorageLayoutScenario::area($this, $floor, ['name' => 'Piscina de lodos', 'shape' => 'ELLIPSE', 'x' => 7, 'y' => 5, 'length' => null, 'width' => null,
        'radius_x' => 6, 'radius_y' => 4, 'height_m' => 2, 'max_capacity' => 120000, 'capacity_unit' => 'L']);

    expect($ellipse['layout'])->toBeNull()
        ->and($ellipse['spaces'][0]['area_m2'])->toEqual(75.4)
        ->and($ellipse['spaces'][0]['volume_m3'])->toEqual(150.8)
        ->and($ellipse['spaces'][0]['capacity_unit'])->toBe('L');

    $polygon = StorageLayoutScenario::area($this, $floor, ['name' => 'Patio de contenedores', 'shape' => 'POLYGON', 'x' => 1, 'y' => 16, 'length' => null, 'width' => null,
        'points' => [[0, 0], [16, 0], [16, 5], [24, 5], [24, 10], [0, 10]], 'height_m' => 6, 'max_capacity' => 30000]);

    expect($polygon['points'])->toBe([[0, 0], [16, 0], [16, 5], [24, 5], [24, 10], [0, 10]])
        ->and($polygon['spaces'][0]['area_m2'])->toEqual(200);
});

test('spec 026 FR-003 FR-005 contracts §4: dividir, mover la línea y unir sincronizan los espacios', function () {
    $area = StorageLayoutScenario::area($this, StorageLayoutScenario::floor($this));
    $west = $area['spaces'][0]['id'];

    // Dividir a los 8 m: el espacio original queda a la izquierda y nace uno nuevo.
    $split = $this->actingAs($this->admin)->putJson("/api/admin/storage-areas/{$area['id']}", StorageLayoutScenario::areaPut($area, [
        'layout' => ['dir' => 'V', 'at' => 8, 'a' => ['space_id' => $west], 'b' => ['key' => 'tmp-1']],
        'spaces' => [
            ['id' => $west, 'key' => null] + StorageLayoutScenario::spaceProps(['name' => 'Bodega oeste', 'max_capacity' => 8000]),
            ['id' => null, 'key' => 'tmp-1'] + StorageLayoutScenario::spaceProps(['name' => 'Bodega este', 'max_capacity' => 12000]),
        ],
    ]))->assertOk()->json('data');

    $east = collect($split['spaces'])->firstWhere('name', 'Bodega este')['id'];
    expect($split['version'])->toBe(2)
        ->and($split['layout'])->toEqual(['dir' => 'V', 'at' => 8, 'a' => ['space_id' => $west], 'b' => ['space_id' => $east]])
        ->and(collect($split['spaces'])->pluck('area_m2', 'id')->all())->toEqual([$west => 96, $east => 144])
        ->and(BranchLocation::query()->findOrFail($east)->canvas_width)->toBe(12);

    // Mover la línea a los 10 m.
    $moved = $this->actingAs($this->admin)->putJson("/api/admin/storage-areas/{$area['id']}", StorageLayoutScenario::areaPut($split, [
        'layout' => ['dir' => 'V', 'at' => 10, 'a' => ['space_id' => $west], 'b' => ['space_id' => $east]],
    ]))->assertOk()->json('data');

    expect(collect($moved['spaces'])->pluck('area_m2', 'id')->all())->toEqual([$west => 120, $east => 120])
        ->and(BranchLocation::query()->findOrFail($east)->coordinate_x)->toBe(10);

    // Unir: se quita la línea y el espacio este desaparece (borrado lógico).
    $merged = $this->actingAs($this->admin)->putJson("/api/admin/storage-areas/{$area['id']}", StorageLayoutScenario::areaPut($moved, [
        'layout' => ['space_id' => $west],
        'spaces' => [['id' => $west, 'key' => null] + StorageLayoutScenario::spaceProps(['max_capacity' => 20000])],
    ]))->assertOk()->json('data');

    expect($merged['spaces'])->toHaveCount(1)
        ->and($merged['spaces'][0]['area_m2'])->toEqual(240)
        ->and(BranchLocation::query()->find($east))->toBeNull()
        ->and(BranchLocation::withTrashed()->find($east)?->deleted_at)->not->toBeNull();
});

test('spec 026 FR-002 FR-003 contracts §4: geometría inválida → 422 INVALID_GEOMETRY con el campo', function (Closure $body, string $field) {
    $area = StorageLayoutScenario::area($this, StorageLayoutScenario::floor($this));

    $this->actingAs($this->admin)->putJson("/api/admin/storage-areas/{$area['id']}", StorageLayoutScenario::areaPut($area, $body($area)))
        ->assertUnprocessable()
        ->assertJsonPath('code', 'INVALID_GEOMETRY')
        ->assertJsonValidationErrors($field);
})->with([
    'línea en el borde' => [fn (array $area) => [
        'layout' => ['dir' => 'V', 'at' => 0, 'a' => ['space_id' => $area['spaces'][0]['id']], 'b' => ['key' => 'n']],
        'spaces' => [['id' => $area['spaces'][0]['id'], 'key' => null] + StorageLayoutScenario::spaceProps(), ['id' => null, 'key' => 'n'] + StorageLayoutScenario::spaceProps()],
    ], 'layout'],
    'largo menor que una línea interna (US1 escenario 6)' => [fn (array $area) => [
        'length' => 6,
        'layout' => ['dir' => 'V', 'at' => 8, 'a' => ['space_id' => $area['spaces'][0]['id']], 'b' => ['key' => 'n']],
        'spaces' => [['id' => $area['spaces'][0]['id'], 'key' => null] + StorageLayoutScenario::spaceProps(), ['id' => null, 'key' => 'n'] + StorageLayoutScenario::spaceProps()],
    ], 'length'],
    'hoja sin espacio en la lista' => [fn (array $area) => [
        'layout' => ['dir' => 'V', 'at' => 8, 'a' => ['space_id' => $area['spaces'][0]['id']], 'b' => ['key' => 'n']],
    ], 'spaces'],
    'espacio en la lista que no está en el árbol' => [fn (array $area) => [
        'spaces' => [['id' => $area['spaces'][0]['id'], 'key' => null] + StorageLayoutScenario::spaceProps(), ['id' => null, 'key' => 'sobra'] + StorageLayoutScenario::spaceProps()],
    ], 'spaces'],
]);

// /code-review 026 hallazgo 1: un número enviado como texto, o con decimales
// donde van metros enteros, es un error de tipo del campo, no de negocio.
test('spec 026 /code-review 1: números como texto o con decimales → 422 del campo, sin código de negocio', function (array $overrides, string $field) {
    $area = StorageLayoutScenario::area($this, StorageLayoutScenario::floor($this));
    $spaceId = $area['spaces'][0]['id'];
    $body = StorageLayoutScenario::areaPut($area, $overrides['area'] ?? []);
    $body['spaces'][0] = [...$body['spaces'][0], ...($overrides['space'] ?? [])];

    $response = $this->actingAs($this->admin)->putJson("/api/admin/storage-areas/{$area['id']}", $body)
        ->assertUnprocessable()->assertJsonValidationErrors($field);

    expect($response->json('code'))->toBeNull()
        ->and(BranchLocation::query()->findOrFail($spaceId)->warn_pct)->toBe(70);
})->with([
    'amarillo "60"' => [['space' => ['warn_pct' => '60']], 'spaces.0.warn_pct'],
    'rojo "95"' => [['space' => ['crit_pct' => '95']], 'spaces.0.crit_pct'],
    'alto "5"' => [['space' => ['height_m' => '5']], 'spaces.0.height_m'],
    'largo "20"' => [['area' => ['length' => '20']], 'length'],
    'largo 20.5' => [['area' => ['length' => 20.5]], 'length'],
    'x "1"' => [['area' => ['x' => '1']], 'x'],
]);

test('spec 026 /code-review 1: al crear, el umbral como texto también es error de tipo', function () {
    $this->actingAs($this->admin)->postJson('/api/admin/storage-floors/'.StorageLayoutScenario::floor($this)->id.'/areas', StorageLayoutScenario::rectPayload(['warn_pct' => '70']))
        ->assertUnprocessable()->assertJsonValidationErrors('warn_pct')->assertJsonMissingPath('code');
});

// /code-review 026 hallazgo 2: el código aleatorio puede chocar con otro de la sede.
test('spec 026 /code-review 2: si el código generado del espacio ya existe en la sede, se genera otro', function () {
    $floor = StorageLayoutScenario::floor($this);
    BranchLocation::factory()->create(['branch_id' => $this->branch->id, 'code' => 'ESP-AAAAAAAA']);
    Str::createRandomStringsUsingSequence(['AAAAAAAA', 'BBBBBBBB']);

    $area = $this->actingAs($this->admin)->postJson("/api/admin/storage-floors/{$floor->id}/areas", StorageLayoutScenario::rectPayload())
        ->assertCreated()->json('data');

    Str::createRandomStringsNormally();
    expect(BranchLocation::query()->findOrFail($area['spaces'][0]['id'])->code)->toBe('ESP-BBBBBBBB');
});

test('spec 026 FR-003 (aislamiento): una hoja no puede apuntar a un espacio de otra área', function () {
    $floor = StorageLayoutScenario::floor($this);
    $area = StorageLayoutScenario::area($this, $floor);
    $foreign = StorageLayoutScenario::area($this, $floor, ['name' => 'Otra'])['spaces'][0]['id'];

    $this->actingAs($this->admin)->putJson("/api/admin/storage-areas/{$area['id']}", StorageLayoutScenario::areaPut($area, [
        'layout' => ['dir' => 'V', 'at' => 8, 'a' => ['space_id' => $area['spaces'][0]['id']], 'b' => ['space_id' => $foreign]],
        'spaces' => [['id' => $area['spaces'][0]['id'], 'key' => null] + StorageLayoutScenario::spaceProps(), ['id' => $foreign, 'key' => null] + StorageLayoutScenario::spaceProps()],
    ]))->assertUnprocessable()->assertJsonPath('code', 'INVALID_GEOMETRY')->assertJsonValidationErrors('layout');

    expect(BranchLocation::query()->findOrFail($foreign)->storage_area_id)->not->toBe($area['id']);
});

test('spec 026 FR-002 contracts §4: forma libre con lados cruzados → INVALID_GEOMETRY; mover vértices y cambiar diámetros se guarda', function () {
    $floor = StorageLayoutScenario::floor($this);
    $polygon = StorageLayoutScenario::area($this, $floor, ['shape' => 'POLYGON', 'length' => null, 'width' => null, 'points' => [[0, 0], [10, 0], [10, 6], [0, 6]]]);

    $this->actingAs($this->admin)->putJson("/api/admin/storage-areas/{$polygon['id']}", StorageLayoutScenario::areaPut($polygon, ['points' => [[0, 0], [10, 10], [10, 0], [0, 10]]]))
        ->assertUnprocessable()->assertJsonPath('code', 'INVALID_GEOMETRY')->assertJsonValidationErrors('points');

    $this->actingAs($this->admin)->putJson("/api/admin/storage-areas/{$polygon['id']}", StorageLayoutScenario::areaPut($polygon, ['points' => [[0, 0], [5, 0], [10, 0], [10, 6], [0, 6]]]))
        ->assertOk()->assertJsonCount(5, 'data.points')->assertJsonPath('data.spaces.0.area_m2', 60);

    $ellipse = StorageLayoutScenario::area($this, $floor, ['shape' => 'ELLIPSE', 'x' => 7, 'y' => 5, 'length' => null, 'width' => null, 'radius_x' => 6, 'radius_y' => 4]);

    $this->actingAs($this->admin)->putJson("/api/admin/storage-areas/{$ellipse['id']}", StorageLayoutScenario::areaPut($ellipse, ['radius_x' => 5, 'radius_y' => 5]))
        ->assertOk()->assertJsonPath('data.radius_x', 5)->assertJsonPath('data.spaces.0.area_m2', 78.54);
});

test('spec 026 FR-010 contracts §4: guardar sobre una versión vieja → 409 AREA_CHANGED sin perder el guardado del otro', function () {
    $area = StorageLayoutScenario::area($this, StorageLayoutScenario::floor($this));

    $this->actingAs($this->admin)->putJson("/api/admin/storage-areas/{$area['id']}", StorageLayoutScenario::areaPut($area, ['name' => 'Primero']))->assertOk();

    $this->actingAs($this->admin)->putJson("/api/admin/storage-areas/{$area['id']}", StorageLayoutScenario::areaPut($area, ['name' => 'Segundo']))
        ->assertStatus(409)->assertJsonPath('code', 'AREA_CHANGED')->assertJsonPath('current_version', 2);

    expect(StorageArea::query()->findOrFail($area['id'])->name)->toBe('Primero');
});

test('spec 026 FR-004 contracts §3 §4: umbrales inválidos → 422 INVALID_THRESHOLDS', function (array $thresholds) {
    $floor = StorageLayoutScenario::floor($this);

    $this->actingAs($this->admin)->postJson("/api/admin/storage-floors/{$floor->id}/areas", StorageLayoutScenario::rectPayload($thresholds))
        ->assertUnprocessable()->assertJsonPath('code', 'INVALID_THRESHOLDS');

    $area = StorageLayoutScenario::area($this, $floor);
    $this->actingAs($this->admin)->putJson("/api/admin/storage-areas/{$area['id']}", StorageLayoutScenario::areaPut($area, [
        'spaces' => [['id' => $area['spaces'][0]['id'], 'key' => null] + StorageLayoutScenario::spaceProps($thresholds)],
    ]))->assertUnprocessable()->assertJsonPath('code', 'INVALID_THRESHOLDS')->assertJsonValidationErrors('spaces.0.warn_pct');
})->with([
    'amarillo igual al rojo' => [['warn_pct' => 90, 'crit_pct' => 90]],
    'amarillo mayor que el rojo' => [['warn_pct' => 95, 'crit_pct' => 80]],
    'rojo sobre 100' => [['warn_pct' => 70, 'crit_pct' => 101]],
    'amarillo 0' => [['warn_pct' => 0, 'crit_pct' => 90]],
]);

test('spec 026 FR-004 contracts §3: capacidad mayor que 0 y unidad KG o L', function (array $overrides, string $field) {
    $floor = StorageLayoutScenario::floor($this);

    $this->actingAs($this->admin)->postJson("/api/admin/storage-floors/{$floor->id}/areas", StorageLayoutScenario::rectPayload($overrides))
        ->assertUnprocessable()->assertJsonValidationErrors($field);
})->with([
    'capacidad 0' => [['max_capacity' => 0], 'max_capacity'],
    'unidad TON' => [['capacity_unit' => 'TON'], 'capacity_unit'],
    'alto 0' => [['height_m' => 0], 'height_m'],
    'forma desconocida' => [['shape' => 'TRIANGLE'], 'shape'],
]);

test('spec 026 contracts §5: eliminar un área borra lógicamente sus espacios y deja de verse', function () {
    $floor = StorageLayoutScenario::floor($this);
    $area = StorageLayoutScenario::area($this, $floor);

    $this->actingAs($this->admin)->deleteJson("/api/admin/storage-areas/{$area['id']}", ['expected_version' => 1])->assertNoContent();

    expect(StorageArea::query()->find($area['id']))->toBeNull()
        ->and(BranchLocation::query()->find($area['spaces'][0]['id']))->toBeNull();

    $this->actingAs($this->admin)->getJson("/api/admin/branches/{$this->branch->id}/storage-layout")
        ->assertJsonPath('data.floors.0.areas', []);
});

test('spec 026 FR-011: cada cambio queda en la auditoría', function () {
    $floor = StorageLayoutScenario::floor($this);
    $area = StorageLayoutScenario::area($this, $floor);
    $this->actingAs($this->admin)->putJson("/api/admin/storage-floors/{$floor->id}", ['name' => 'P1', 'sort_order' => 1, 'expected_version' => 1])->assertOk();
    $spaceId = $area['spaces'][0]['id'];
    // R6 (revisión de seguridad): cambian capacidad y umbral amarillo; alto, unidad y rojo no.
    $this->actingAs($this->admin)->putJson("/api/admin/storage-areas/{$area['id']}", StorageLayoutScenario::areaPut($area, [
        'name' => 'Nueva',
        'spaces' => [['id' => $spaceId, 'key' => null] + StorageLayoutScenario::spaceProps(['max_capacity' => 15000.5, 'warn_pct' => 60])],
    ]))->assertOk();
    $this->actingAs($this->admin)->deleteJson("/api/admin/storage-areas/{$area['id']}", ['expected_version' => 2])->assertNoContent();
    $this->actingAs($this->admin)->deleteJson("/api/admin/storage-floors/{$floor->id}", ['expected_version' => 2])->assertNoContent();

    $events = SecurityLog::query()->where('user_id', $this->admin->id)->orderBy('id')->pluck('event_type')->all();

    expect($events)->toBe(['STORAGE_FLOOR_CREATED', 'STORAGE_AREA_CREATED', 'STORAGE_FLOOR_UPDATED', 'STORAGE_AREA_UPDATED', 'STORAGE_AREA_DELETED', 'STORAGE_FLOOR_DELETED'])
        ->and(SecurityLog::query()->where('event_type', 'STORAGE_AREA_UPDATED')->firstOrFail()->metadata)
        ->toMatchArray(['branch_id' => $this->branch->id, 'storage_area_id' => $area['id'], 'version' => 2])
        ->and(SecurityLog::query()->where('event_type', 'STORAGE_AREA_DELETED')->firstOrFail()->metadata['deleted_space_ids'])->toBe([$spaceId])
        ->and(SecurityLog::query()->where('event_type', 'STORAGE_AREA_UPDATED')->firstOrFail()->metadata['space_changes'])->toEqual([
            (string) $spaceId => [
                'max_capacity' => ['from' => '20000.000', 'to' => '15000.500'],
                'warn_pct' => ['from' => 70, 'to' => 60],
            ],
        ]);
});

test('spec 026 FR-012: para otra organización todo responde 404 idéntico al de un id inexistente', function () {
    $floor = StorageLayoutScenario::floor($this);
    $area = StorageLayoutScenario::area($this, $floor);
    $other = scrUser(scrOrganization('GESTOR')->id);

    // En pruebas el 404 trae la traza de depuración: se compara el mensaje.
    $missing = $this->actingAs($other)->getJson('/api/admin/branches/999999/storage-layout')->assertNotFound()->json('message');

    foreach ([
        ['get', "/api/admin/branches/{$this->branch->id}/storage-layout", []],
        ['post', "/api/admin/branches/{$this->branch->id}/storage-floors", ['name' => 'X']],
        ['put', "/api/admin/storage-floors/{$floor->id}", ['name' => 'X', 'sort_order' => 1, 'expected_version' => 1]],
        ['delete', "/api/admin/storage-floors/{$floor->id}", []],
        ['post', "/api/admin/storage-floors/{$floor->id}/areas", StorageLayoutScenario::rectPayload()],
        ['put', "/api/admin/storage-areas/{$area['id']}", StorageLayoutScenario::areaPut($area, ['name' => 'X'])],
        ['delete', "/api/admin/storage-areas/{$area['id']}", []],
    ] as [$method, $uri, $body]) {
        expect($this->actingAs($other)->json($method, $uri, $body)->assertNotFound()->json('message'))->toBe($missing);
    }

    expect(StorageArea::query()->findOrFail($area['id'])->name)->toBe('Bodega RESPEL')
        ->and($this->actingAs($other)->deleteJson('/api/admin/storage-areas/abc')->assertNotFound()->json('message'))->toBe($missing);
});

test('spec 026 FR-013: una sede de un generador responde 404', function () {
    $generator = scrOrganization('GENERATOR');
    $branch = Branch::factory()->create(['organization_id' => $generator->id]);

    $this->actingAs(scrUser($generator->id))->getJson("/api/admin/branches/{$branch->id}/storage-layout")->assertNotFound();
});

test('spec 026 FR-012: OPERACIONES ve el diseño en solo lectura (manage false, 403 al escribir)', function () {
    $floor = StorageLayoutScenario::floor($this);
    $area = StorageLayoutScenario::area($this, $floor);
    $operaciones = scrUser($this->gestor->id, 'OPERACIONES');

    $this->actingAs($operaciones)->getJson("/api/admin/branches/{$this->branch->id}/storage-layout")
        ->assertOk()->assertJsonPath('data.permissions.manage', false)->assertJsonCount(1, 'data.floors.0.areas');

    $this->actingAs($operaciones)->postJson("/api/admin/branches/{$this->branch->id}/storage-floors", ['name' => 'X'])->assertForbidden();
    $this->actingAs($operaciones)->putJson("/api/admin/storage-areas/{$area['id']}", StorageLayoutScenario::areaPut($area, ['name' => 'X']))->assertForbidden();
    $this->actingAs($operaciones)->deleteJson("/api/admin/storage-areas/{$area['id']}")->assertForbidden();
});

test('spec 026 FR-012: sin storage_areas.read responde 403 antes de buscar (también para un id inexistente)', function () {
    $driver = actorWithSeededRoles(['CONDUCTOR_AUXILIAR'], $this->gestor->id);

    $this->actingAs($driver)->getJson("/api/admin/branches/{$this->branch->id}/storage-layout")->assertForbidden();
    $this->actingAs($driver)->getJson('/api/admin/branches/999999/storage-layout')->assertForbidden();
});

test('spec 026 FR-012: el staff de EcoLink diseña la sede de un gestor', function () {
    $staff = actorWithSeededRoles(['ADMINISTRADOR'], Organization::query()->where('is_platform_tenant', true)->firstOrFail()->id);

    $this->actingAs($staff)->postJson("/api/admin/branches/{$this->branch->id}/storage-floors", ['name' => 'Piso staff'])->assertCreated();
    $this->actingAs($staff)->getJson("/api/admin/branches/{$this->branch->id}/storage-layout")->assertOk()->assertJsonPath('data.permissions.manage', true);
});
