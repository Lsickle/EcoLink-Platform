<?php

use App\Models\Branch;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

// Spec 026 (T003; data-model §1–§3, research R1, D-TRT 2026-07-10): pisos
// (`storage_floors`), áreas (`storage_areas`, geometría por forma) y espacios
// como filas de `branch_locations` con `location_type = STORAGE`. Los muelles
// existentes quedan `DOCK`.

/** La sentencia corre en un savepoint para que el error no aborte la transacción del test. */
function s26Fails(callable $statement, ?string $message = null): void
{
    expect(fn () => DB::transaction($statement))->toThrow(QueryException::class, $message);
}

function s26FloorId(?Branch $branch = null, array $overrides = []): int
{
    $branch ??= Branch::factory()->create();

    return DB::table('storage_floors')->insertGetId(array_replace([
        'uuid' => (string) Str::uuid(),
        'branch_id' => $branch->id,
        'name' => 'Piso '.random_int(1, 999999),
        'sort_order' => 1,
        'version' => 1,
        'created_at' => now(),
        'updated_at' => now(),
    ], $overrides));
}

/** @return array<string, mixed> */
function s26AreaRow(string $shape = 'RECT', array $overrides = []): array
{
    $geometry = match ($shape) {
        'RECT' => ['width' => 12, 'length' => 20, 'layout' => json_encode(['key' => 'tmp-1'])],
        'ELLIPSE' => ['x' => 6, 'y' => 4, 'radius_x' => 6, 'radius_y' => 4],
        'POLYGON' => ['points' => json_encode([[0, 0], [10, 0], [10, 6]])],
        default => [],
    };

    return array_replace([
        'uuid' => (string) Str::uuid(),
        'storage_floor_id' => $overrides['storage_floor_id'] ?? s26FloorId(),
        'name' => 'Área',
        'shape' => $shape,
        'x' => 1,
        'y' => 1,
        'version' => 1,
        'created_at' => now(),
        'updated_at' => now(),
    ], $geometry, $overrides);
}

/** @return array<string, mixed> */
function s26SpaceRow(int $areaId, array $overrides = []): array
{
    $branchId = DB::table('storage_areas')->join('storage_floors', 'storage_floors.id', '=', 'storage_areas.storage_floor_id')
        ->where('storage_areas.id', $areaId)->value('storage_floors.branch_id');

    return array_replace([
        'uuid' => (string) Str::uuid(),
        'branch_id' => $branchId,
        'code' => 'ESP-'.Str::upper(Str::random(8)),
        'name' => 'Espacio',
        'location_type' => 'STORAGE',
        'storage_area_id' => $areaId,
        'height_m' => 5,
        'max_capacity' => '20000.000',
        'capacity_unit' => 'KG',
        'warn_pct' => 70,
        'crit_pct' => 90,
        'coordinate_x' => 0,
        'coordinate_y' => 0,
        'canvas_width' => 20,
        'canvas_height' => 12,
        'created_at' => now(),
        'updated_at' => now(),
    ], $overrides);
}

test('spec 026 FR-001: existen storage_floors y storage_areas, y branch_locations gana las columnas de espacio', function () {
    expect(Schema::hasColumns('storage_floors', ['id', 'uuid', 'branch_id', 'name', 'sort_order', 'version', 'created_by', 'updated_by', 'created_at', 'updated_at', 'deleted_at']))->toBeTrue()
        ->and(Schema::hasColumns('storage_areas', ['id', 'uuid', 'storage_floor_id', 'name', 'shape', 'x', 'y', 'width', 'length', 'radius_x', 'radius_y', 'points', 'layout', 'version', 'created_by', 'updated_by', 'deleted_at']))->toBeTrue()
        ->and(Schema::hasColumns('branch_locations', ['location_type', 'storage_area_id', 'height_m', 'max_capacity', 'capacity_unit', 'warn_pct', 'crit_pct', 'coordinate_x', 'coordinate_y', 'canvas_width', 'canvas_height']))->toBeTrue();
});

test('spec 026 R1: una fila de branch_locations sin location_type queda DOCK (los muelles existentes)', function () {
    $branch = Branch::factory()->create();

    $id = DB::table('branch_locations')->insertGetId([
        'uuid' => (string) Str::uuid(), 'branch_id' => $branch->id, 'code' => 'M1', 'name' => 'Muelle 1',
        'created_at' => now(), 'updated_at' => now(),
    ]);

    expect(DB::table('branch_locations')->where('id', $id)->value('location_type'))->toBe('DOCK');
});

test('spec 026 R1: location_type solo admite DOCK o STORAGE, y un DOCK no lleva datos de espacio', function () {
    $branch = Branch::factory()->create();
    $base = ['uuid' => (string) Str::uuid(), 'branch_id' => $branch->id, 'code' => 'M9', 'name' => 'Muelle', 'created_at' => now(), 'updated_at' => now()];
    $areaId = DB::table('storage_areas')->insertGetId(s26AreaRow('RECT', ['storage_floor_id' => s26FloorId($branch)]));

    s26Fails(fn () => DB::table('branch_locations')->insert([...$base, 'location_type' => 'YARD']), 'branch_locations_location_type_check');
    s26Fails(fn () => DB::table('branch_locations')->insert([...$base, 'storage_area_id' => $areaId]), 'branch_locations_dock_check');
    s26Fails(fn () => DB::table('branch_locations')->insert([...$base, 'max_capacity' => 10]), 'branch_locations_dock_check');
});

test('spec 026 FR-004: un espacio STORAGE exige área, alto, capacidad mayor que 0, unidad KG o L y 1 ≤ amarillo < rojo ≤ 100', function (array $overrides, string $constraint) {
    $areaId = DB::table('storage_areas')->insertGetId(s26AreaRow());

    s26Fails(fn () => DB::table('branch_locations')->insert(s26SpaceRow($areaId, $overrides)), $constraint);
})->with([
    'sin área' => [['storage_area_id' => null], 'branch_locations_storage_check'],
    'alto 0' => [['height_m' => 0], 'branch_locations_storage_check'],
    'capacidad 0' => [['max_capacity' => 0], 'branch_locations_storage_check'],
    'sin unidad' => [['capacity_unit' => null], 'branch_locations_storage_check'],
    'unidad G' => [['capacity_unit' => 'G'], 'branch_locations_capacity_unit_check'],
    'amarillo 0' => [['warn_pct' => 0], 'branch_locations_storage_check'],
    'amarillo = rojo' => [['warn_pct' => 90, 'crit_pct' => 90], 'branch_locations_storage_check'],
    'rojo 101' => [['crit_pct' => 101], 'branch_locations_storage_check'],
    'ancho 0' => [['canvas_width' => 0], 'branch_locations_footprint_check'],
    'coordenada negativa' => [['coordinate_x' => -1], 'branch_locations_footprint_check'],
]);

test('spec 026 FR-004: un espacio STORAGE válido se guarda', function () {
    $areaId = DB::table('storage_areas')->insertGetId(s26AreaRow());

    $id = DB::table('branch_locations')->insertGetId(s26SpaceRow($areaId));

    expect(DB::table('branch_locations')->where('id', $id)->value('location_type'))->toBe('STORAGE');
});

test('spec 026 FR-002: cada forma exige sus medidas y no lleva las de otra', function (string $shape, array $overrides, string $constraint) {
    s26Fails(fn () => DB::table('storage_areas')->insert(s26AreaRow($shape, $overrides)), $constraint);
})->with([
    'forma desconocida' => ['RECT', ['shape' => 'TRIANGLE'], 'storage_areas_shape_check'],
    'x negativa' => ['RECT', ['x' => -1], 'storage_areas_position_check'],
    'RECT sin árbol' => ['RECT', ['layout' => null], 'storage_areas_rect_check'],
    'RECT sin largo' => ['RECT', ['length' => null], 'storage_areas_rect_check'],
    'RECT de 0 m' => ['RECT', ['width' => 0], 'storage_areas_rect_check'],
    'RECT con radios' => ['RECT', ['radius_x' => 2], 'storage_areas_rect_check'],
    'ELLIPSE sin radio' => ['ELLIPSE', ['radius_y' => null], 'storage_areas_ellipse_check'],
    'ELLIPSE fuera del piso' => ['ELLIPSE', ['x' => 2, 'radius_x' => 6], 'storage_areas_ellipse_check'],
    'ELLIPSE con árbol' => ['ELLIPSE', ['layout' => json_encode(['key' => 'a'])], 'storage_areas_ellipse_check'],
    'POLYGON sin vértices' => ['POLYGON', ['points' => null], 'storage_areas_polygon_check'],
    'POLYGON con vértices en objeto' => ['POLYGON', ['points' => json_encode(['a' => 1])], 'storage_areas_polygon_check'],
    'POLYGON con largo' => ['POLYGON', ['length' => 3], 'storage_areas_polygon_check'],
    'versión 0' => ['RECT', ['version' => 0], 'storage_areas_version_check'],
]);

test('spec 026 FR-002: las tres formas válidas se guardan', function () {
    foreach (['RECT', 'ELLIPSE', 'POLYGON'] as $shape) {
        DB::table('storage_areas')->insert(s26AreaRow($shape));
    }

    expect(DB::table('storage_areas')->count())->toBe(3);
});

test('spec 026 FR-001: el nombre del piso es único por sede entre los no borrados, sin distinguir mayúsculas', function () {
    $branch = Branch::factory()->create();
    s26FloorId($branch, ['name' => 'Piso 1']);

    s26Fails(fn () => s26FloorId($branch, ['name' => 'piso 1']), 'storage_floors_branch_name_unique');

    DB::table('storage_floors')->where('branch_id', $branch->id)->update(['deleted_at' => now()]);
    s26FloorId($branch, ['name' => 'Piso 1']);
    s26FloorId(null, ['name' => 'Piso 1']);

    expect(DB::table('storage_floors')->where('name', 'Piso 1')->count())->toBe(3);
});

test('spec 026 FR-009: piso, área y espacio no se borran físicamente si algo depende de ellos (RESTRICT)', function () {
    $floorId = s26FloorId();
    $areaId = DB::table('storage_areas')->insertGetId(s26AreaRow('RECT', ['storage_floor_id' => $floorId]));
    DB::table('branch_locations')->insert(s26SpaceRow($areaId));

    s26Fails(fn () => DB::table('storage_areas')->where('id', $areaId)->delete());
    s26Fails(fn () => DB::table('storage_floors')->where('id', $floorId)->delete());
});
