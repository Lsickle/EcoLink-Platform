<?php

namespace Tests\Support;

use App\Models\StorageFloor;

/**
 * Spec 026 (T008, T015): cuerpos de la API de diseño de áreas de
 * almacenamiento. `$test` es el test de Pest con `admin` y `branch`.
 */
final class StorageLayoutScenario
{
    /** @return array<string, mixed> */
    public static function spaceProps(array $overrides = []): array
    {
        return array_replace(['name' => 'Bodega RESPEL', 'height_m' => 5, 'max_capacity' => 20000, 'capacity_unit' => 'KG', 'warn_pct' => 70, 'crit_pct' => 90], $overrides);
    }

    /** @return array<string, mixed> */
    public static function rectPayload(array $overrides = []): array
    {
        return array_replace(['name' => 'Bodega RESPEL', 'shape' => 'RECT', 'x' => 1, 'y' => 1, 'length' => 20, 'width' => 12], self::spaceProps(), $overrides);
    }

    public static function floor(object $test, string $name = 'Piso 1'): StorageFloor
    {
        $id = $test->actingAs($test->admin)->postJson("/api/admin/branches/{$test->branch->id}/storage-floors", ['name' => $name])
            ->assertCreated()->json('data.id');

        return StorageFloor::query()->findOrFail($id);
    }

    /** @return array<string, mixed> área creada (JSON del contrato) */
    public static function area(object $test, StorageFloor $floor, array $overrides = []): array
    {
        return $test->actingAs($test->admin)->postJson("/api/admin/storage-floors/{$floor->id}/areas", self::rectPayload($overrides))
            ->assertCreated()->json('data');
    }

    /** @return array<string, mixed> cuerpo del PUT a partir del área devuelta por la API */
    public static function areaPut(array $area, array $overrides = []): array
    {
        return array_replace([
            'expected_version' => $area['version'],
            'name' => $area['name'],
            'x' => $area['x'],
            'y' => $area['y'],
            'length' => $area['length'],
            'width' => $area['width'],
            'radius_x' => $area['radius_x'],
            'radius_y' => $area['radius_y'],
            'points' => $area['points'],
            'layout' => $area['layout'],
            'spaces' => array_map(fn (array $space) => ['id' => $space['id'], 'key' => null] + array_intersect_key($space, self::spaceProps()), $area['spaces']),
        ], $overrides);
    }
}
