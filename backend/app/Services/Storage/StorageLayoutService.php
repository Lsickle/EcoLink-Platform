<?php

namespace App\Services\Storage;

use App\Exceptions\CodedConflict;
use App\Exceptions\CodedUnprocessable;
use App\Models\Branch;
use App\Models\BranchLocation;
use App\Models\StorageArea;
use App\Models\StorageFloor;
use App\Models\User;
use App\Policies\StorageLayoutPolicy;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Spec 026 (research R2–R4; FR-001 a FR-011): diseño de pisos, áreas y
 * espacios de almacenamiento. El servidor es la fuente de verdad de la
 * geometría (`StorageGeometry`).
 *
 * Un área se guarda como documento (`updateArea`): geometría, árbol de cortes
 * y propiedades de cada espacio, con `expected_version`. En una transacción
 * con el área bloqueada (`lockForUpdate`) se valida todo y se sincronizan sus
 * filas STORAGE de `branch_locations`: las hojas `{space_id}` se actualizan,
 * las `{key}` se crean y los espacios que ya no están se borran lógicamente.
 *
 * Errores con `code` (contracts §2–§5): 409 `FLOOR_CHANGED` / `AREA_CHANGED`
 * (+ `current_version`); 422 `INVALID_GEOMETRY` (con `errors.*`),
 * `INVALID_THRESHOLDS`, `FLOOR_HAS_AREAS`, `SPACE_HAS_STOCK` (+ `space_ids`),
 * `FLOOR_LIMIT` y `AREA_LIMIT`. Si la fila desaparece entre la búsqueda del
 * controlador y el bloqueo, el mismo 404 de la policy (revisión R7(a)).
 */
class StorageLayoutService
{
    public const FLOOR_CHANGED = 'FLOOR_CHANGED';

    public const AREA_CHANGED = 'AREA_CHANGED';

    public const INVALID_GEOMETRY = 'INVALID_GEOMETRY';

    public const INVALID_THRESHOLDS = 'INVALID_THRESHOLDS';

    public const FLOOR_HAS_AREAS = 'FLOOR_HAS_AREAS';

    public const SPACE_HAS_STOCK = 'SPACE_HAS_STOCK';

    public const FLOOR_LIMIT = 'FLOOR_LIMIT';

    public const AREA_LIMIT = 'AREA_LIMIT';

    private const SPACE_CODE_ATTEMPTS = 5;

    /** Revisión de seguridad 026 (R5): topes técnicos por sede y por piso. */
    public const MAX_FLOORS_PER_BRANCH = 50;

    public const MAX_AREAS_PER_FLOOR = 200;

    /** Revisión de seguridad 026 (R6): campos de cada espacio cuyo antes y después van a la auditoría. */
    public const AUDITED_SPACE_FIELDS = ['max_capacity', 'capacity_unit', 'warn_pct', 'crit_pct', 'height_m'];

    public const DEFAULT_WARN_PCT = 70;

    public const DEFAULT_CRIT_PCT = 90;

    private const SPACE_PROPERTIES = ['name', 'height_m', 'max_capacity', 'capacity_unit', 'warn_pct', 'crit_pct'];

    public function __construct(private readonly StorageSpaceUsage $usage) {}

    /** @param  array{name: string, sort_order?: int|null}  $data */
    public function createFloor(Branch $branch, array $data, User $actor): StorageFloor
    {
        return $this->withUniqueFloorName(function () use ($branch, $data, $actor) {
            Branch::query()->whereKey($branch->id)->lockForUpdate()->first() ?? self::notFound();

            if (StorageFloor::query()->where('branch_id', $branch->id)->count() >= self::MAX_FLOORS_PER_BRANCH) {
                throw CodedUnprocessable::because(self::FLOOR_LIMIT, 'storage_floor', 'Una sede admite hasta '.self::MAX_FLOORS_PER_BRANCH.' pisos.');
            }

            return StorageFloor::query()->create([
                'branch_id' => $branch->id,
                'name' => $data['name'],
                'sort_order' => $data['sort_order'] ?? (int) StorageFloor::query()->where('branch_id', $branch->id)->max('sort_order') + 1,
                'created_by' => $actor->id,
                'updated_by' => $actor->id,
            ]);
        });
    }

    /** @param  array{name: string, sort_order: int, expected_version: int}  $data */
    public function updateFloor(StorageFloor $floor, array $data, User $actor): StorageFloor
    {
        return DB::transaction(function () use ($floor, $data, $actor) {
            $locked = $this->lockFloor($floor, (int) $data['expected_version']);

            return $this->withUniqueFloorName(function () use ($locked, $data, $actor) {
                $locked->forceFill([
                    'name' => $data['name'],
                    'sort_order' => (int) $data['sort_order'],
                    'version' => $locked->version + 1,
                    'updated_by' => $actor->id,
                ])->save();

                return $locked;
            });
        });
    }

    /** FR-009 y edge case "Piso con áreas": no se elimina con residuos ni con áreas. */
    public function deleteFloor(StorageFloor $floor, ?int $expectedVersion, User $actor): void
    {
        DB::transaction(function () use ($floor, $expectedVersion, $actor) {
            $locked = $this->lockFloor($floor, $expectedVersion);
            $areaIds = StorageArea::query()->where('storage_floor_id', $locked->id)->pluck('id')->all();

            $this->assertNoStock(BranchLocation::query()->storageSpaces()->whereIn('storage_area_id', $areaIds)->pluck('id')->all());

            if ($areaIds !== []) {
                throw CodedUnprocessable::because(self::FLOOR_HAS_AREAS, 'storage_floor', 'El piso tiene áreas: elimínelas antes de eliminar el piso.');
            }

            $locked->forceFill(['updated_by' => $actor->id])->save();
            $locked->delete();
        });
    }

    /**
     * Contracts §3: el área nace con un solo espacio con las propiedades
     * enviadas (en una RECT, la hoja única del árbol).
     *
     * @param  array<string, mixed>  $data
     */
    public function createArea(StorageFloor $floor, array $data, User $actor): StorageArea
    {
        $this->assertThresholds([['warn_pct' => $data['warn_pct'], 'crit_pct' => $data['crit_pct']]], fn () => 'warn_pct');
        $geometry = $this->validatedGeometry($data['shape'], $data);

        return DB::transaction(function () use ($floor, $data, $geometry, $actor) {
            $lockedFloor = StorageFloor::query()->whereKey($floor->id)->lockForUpdate()->first() ?? self::notFound();
            $branch = $lockedFloor->branch;

            if (StorageArea::query()->where('storage_floor_id', $lockedFloor->id)->count() >= self::MAX_AREAS_PER_FLOOR) {
                throw CodedUnprocessable::because(self::AREA_LIMIT, 'storage_area', 'Un piso admite hasta '.self::MAX_AREAS_PER_FLOOR.' áreas.');
            }

            $area = StorageArea::query()->create([
                'storage_floor_id' => $lockedFloor->id,
                'name' => $data['name'],
                'shape' => $data['shape'],
                ...$geometry,
                'layout' => $data['shape'] === StorageArea::SHAPE_RECT ? ['key' => 'new'] : null,
                'created_by' => $actor->id,
                'updated_by' => $actor->id,
            ]);

            $cell = $data['shape'] === StorageArea::SHAPE_RECT ? ['x' => 0, 'y' => 0, 'w' => $geometry['length'], 'h' => $geometry['width']] : null;
            $space = $this->createSpace($area, $branch, $data, $cell, $actor);

            if ($data['shape'] === StorageArea::SHAPE_RECT) {
                $area->forceFill(['layout' => ['space_id' => $space->id]])->save();
            }

            return $area->fresh();
        });
    }

    /**
     * Contracts §4 (research R2): guarda el área completa.
     *
     * @param  array<string, mixed>  $data
     * @return array{area: StorageArea, created: list<int>, deleted: list<int>, changes: array<string, array<string, array{from: mixed, to: mixed}>>}
     */
    public function updateArea(StorageArea $area, array $data, User $actor): array
    {
        return DB::transaction(function () use ($area, $data, $actor) {
            $locked = $this->lockArea($area, (int) $data['expected_version']);
            $spaces = array_values($data['spaces']);

            $this->assertThresholds($spaces, fn (int $index) => "spaces.{$index}.warn_pct");
            $geometry = $this->validatedGeometry($locked->shape, $data);
            $current = $locked->spaces()->get()->keyBy('id');
            $cells = $this->matchSpaces($locked, $geometry, $spaces, $current);

            $kept = collect($cells)->pluck('space_id')->filter()->map(fn ($id) => (int) $id)->all();
            $deleted = $current->keys()->diff($kept)->values()->all();

            $this->assertStockedSpacesPreserved($locked, $geometry, $cells, $current);

            $branch = $locked->floor->branch;
            $created = [];
            $keyToId = [];
            $changes = [];

            foreach ($cells as $cell) {
                $properties = $cell['properties'];
                $footprint = $locked->shape === StorageArea::SHAPE_RECT ? $cell : null;

                if ($cell['space_id'] !== null) {
                    $space = $current[$cell['space_id']];
                    $before = $space->only(self::AUDITED_SPACE_FIELDS);
                    $this->fillSpace($space, $properties, $footprint, $actor);
                    $diff = self::changedFields($before, $space->only(self::AUDITED_SPACE_FIELDS));

                    if ($diff !== []) {
                        $changes[(string) $space->id] = $diff;
                    }

                    $space->save();
                } else {
                    $space = $this->createSpace($locked, $branch, $properties, $footprint, $actor);
                    $keyToId[$cell['key']] = $space->id;
                    $created[] = $space->id;
                }
            }

            foreach ($deleted as $spaceId) {
                $current[$spaceId]->forceFill(['updated_by' => $actor->id])->save();
                $current[$spaceId]->delete();
            }

            $locked->forceFill([
                'name' => $data['name'],
                ...$geometry,
                'layout' => $locked->shape === StorageArea::SHAPE_RECT ? self::resolveKeys($geometry['layout'], $keyToId) : null,
                'version' => $locked->version + 1,
                'updated_by' => $actor->id,
            ])->save();

            return ['area' => $locked->fresh(), 'created' => $created, 'deleted' => $deleted, 'changes' => $changes];
        });
    }

    /**
     * Contracts §5 y FR-009: el área y sus espacios se borran lógicamente,
     * salvo que tengan residuos. Devuelve los espacios borrados, leídos bajo el
     * bloqueo (/code-review 026 hallazgo 4), para la auditoría.
     *
     * @return list<int>
     */
    public function deleteArea(StorageArea $area, ?int $expectedVersion, User $actor): array
    {
        return DB::transaction(function () use ($area, $expectedVersion, $actor) {
            $locked = $this->lockArea($area, $expectedVersion);
            $spaces = $locked->spaces()->get();

            $this->assertNoStock($spaces->pluck('id')->all());

            foreach ($spaces as $space) {
                $space->forceFill(['updated_by' => $actor->id])->save();
                $space->delete();
            }

            $locked->forceFill(['updated_by' => $actor->id])->save();
            $locked->delete();

            return $spaces->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
        });
    }

    /** @param  list<int>  $spaceIds */
    public function stockedSpaceIds(array $spaceIds): array
    {
        return $spaceIds === [] ? [] : $this->usage->hasStock($spaceIds);
    }

    /**
     * @template T
     *
     * @param  callable(): T  $write
     * @return T
     */
    private function withUniqueFloorName(callable $write): mixed
    {
        try {
            return DB::transaction($write);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['name' => ['Ya existe un piso con ese nombre en la sede.']]);
        }
    }

    private function lockFloor(StorageFloor $floor, ?int $expectedVersion): StorageFloor
    {
        $locked = StorageFloor::query()->whereKey($floor->id)->lockForUpdate()->first() ?? self::notFound();

        if ($expectedVersion !== null && $expectedVersion !== $locked->version) {
            throw CodedConflict::because(self::FLOOR_CHANGED, 'expected_version',
                'El piso cambió mientras lo editaba. Recargue el diseño e intente de nuevo.', ['current_version' => $locked->version]);
        }

        return $locked;
    }

    private function lockArea(StorageArea $area, ?int $expectedVersion): StorageArea
    {
        $locked = StorageArea::query()->whereKey($area->id)->lockForUpdate()->first() ?? self::notFound();

        if ($expectedVersion !== null && $expectedVersion !== $locked->version) {
            throw CodedConflict::because(self::AREA_CHANGED, 'expected_version',
                'El área cambió mientras la editaba. Recargue el diseño e intente de nuevo.', ['current_version' => $locked->version]);
        }

        return $locked;
    }

    /**
     * FR-004: 1 ≤ amarillo < rojo ≤ 100, por espacio.
     *
     * @param  list<array<string, mixed>>  $spaces
     * @param  callable(int): string  $field
     */
    private function assertThresholds(array $spaces, callable $field): void
    {
        $errors = [];

        foreach ($spaces as $index => $space) {
            $warn = $space['warn_pct'];
            $crit = $space['crit_pct'];

            if (! (is_int($warn) && is_int($crit) && $warn >= 1 && $warn < $crit && $crit <= 100)) {
                $errors[$field($index)] = ['La alerta amarilla debe ser menor que la roja, y la roja como máximo 100 %.'];
            }
        }

        if ($errors !== []) {
            throw self::coded(self::INVALID_THRESHOLDS, $errors);
        }
    }

    /**
     * Geometría por forma (research R3); devuelve las columnas a guardar. Los
     * campos de otra forma se ignoran (quedan NULL).
     *
     * @param  array<string, mixed>  $data
     * @return array{x: int, y: int, length: int|null, width: int|null, radius_x: int|null, radius_y: int|null, points: list<array{0: int, 1: int}>|null, layout?: array<string, mixed>}
     */
    private function validatedGeometry(string $shape, array $data): array
    {
        $errors = [];
        $x = $data['x'] ?? null;
        $y = $data['y'] ?? null;

        foreach (['x' => $x, 'y' => $y] as $field => $value) {
            if (! is_int($value) || $value < 0 || $value > StorageGeometry::MAX_SIZE_M) {
                $errors[$field] = 'La posición debe estar entre 0 y '.StorageGeometry::MAX_SIZE_M.' m, en metros enteros.';
            }
        }

        if ($errors !== []) {
            throw self::coded(self::INVALID_GEOMETRY, $errors);
        }

        $columns = ['x' => $x, 'y' => $y, 'length' => null, 'width' => null, 'radius_x' => null, 'radius_y' => null, 'points' => null];

        if ($shape === StorageArea::SHAPE_RECT) {
            $layout = $data['layout'] ?? ['key' => 'new'];
            $errors = StorageGeometry::rectErrors($data['length'] ?? null, $data['width'] ?? null, $layout);
            $columns = [...$columns, 'length' => $data['length'] ?? null, 'width' => $data['width'] ?? null, 'layout' => $layout];
        } elseif ($shape === StorageArea::SHAPE_ELLIPSE) {
            $radiusX = $data['radius_x'] ?? null;
            $radiusY = $data['radius_y'] ?? null;

            foreach (['radius_x' => $radiusX, 'radius_y' => $radiusY] as $field => $value) {
                if (! is_int($value) || $value < 1 || $value > StorageGeometry::MAX_SIZE_M) {
                    $errors[$field] = 'Cada radio debe estar entre 1 y '.StorageGeometry::MAX_SIZE_M.' m, en metros enteros.';
                }
            }

            if ($errors === [] && ($x < $radiusX || $y < $radiusY)) {
                $errors['x'] = 'La elipse debe quedar dentro del piso: el centro no puede estar a menos de un radio del borde.';
            }

            $columns = [...$columns, 'radius_x' => $radiusX, 'radius_y' => $radiusY];
        } else {
            $errors = StorageGeometry::polygonErrors($data['points'] ?? null, $x, $y);
            $columns = [...$columns, 'points' => $data['points'] ?? null];
        }

        if ($errors !== []) {
            throw self::coded(self::INVALID_GEOMETRY, $errors);
        }

        return $columns;
    }

    /**
     * Empareja las hojas del árbol (o el espacio único de una elipse o un
     * polígono) con la lista `spaces`: cada hoja con exactamente un espacio y
     * ninguno de más; los `space_id` deben ser espacios vigentes de ESTA área.
     *
     * @param  array<string, mixed>  $geometry
     * @param  list<array<string, mixed>>  $spaces
     * @param  Collection<int, BranchLocation>  $current
     * @return list<array{space_id: int|null, key: string|null, x: int, y: int, w: int, h: int, properties: array<string, mixed>}>
     */
    private function matchSpaces(StorageArea $area, array $geometry, array $spaces, Collection $current): array
    {
        $errors = [];
        $byLeaf = [];

        foreach ($spaces as $index => $space) {
            $id = $space['id'] ?? null;
            $key = $space['key'] ?? null;
            $leaf = $id !== null ? 'id:'.$id : ($key !== null && $key !== '' ? 'key:'.$key : null);

            if ($leaf === null) {
                $errors["spaces.{$index}.id"] = 'Cada espacio necesita su id (existente) o su key (nuevo).';
            } elseif (isset($byLeaf[$leaf])) {
                $errors["spaces.{$index}.id"] = 'El espacio se repite en la lista.';
            } else {
                $byLeaf[$leaf] = $space;
            }
        }

        if ($area->shape === StorageArea::SHAPE_RECT) {
            $cells = StorageGeometry::leaves($geometry['layout'], $geometry['length'], $geometry['width']);
        } else {
            $only = $current->keys()->first();
            $cells = [['id' => 'id:'.$only, 'space_id' => $only, 'key' => null, 'x' => 0, 'y' => 0, 'w' => 0, 'h' => 0]];
        }

        foreach ($cells as $cell) {
            if ($cell['space_id'] !== null && ! $current->has($cell['space_id'])) {
                $errors['layout'] = "El espacio {$cell['space_id']} no pertenece a esta área.";
            }
        }

        if ($errors === [] && (count($byLeaf) !== count($cells) || array_diff(array_column($cells, 'id'), array_keys($byLeaf)) !== [])) {
            $errors['spaces'] = $area->shape === StorageArea::SHAPE_RECT
                ? 'Los espacios enviados no coinciden con las hojas del árbol de divisiones.'
                : 'Una forma libre o una elipse es un solo espacio: envíe el espacio actual.';
        }

        if ($errors !== []) {
            throw self::coded(self::INVALID_GEOMETRY, $errors);
        }

        return array_map(fn (array $cell) => [
            'space_id' => $cell['space_id'], 'key' => $cell['key'],
            'x' => $cell['x'], 'y' => $cell['y'], 'w' => $cell['w'], 'h' => $cell['h'],
            'properties' => array_intersect_key($byLeaf[$cell['id']], array_flip(self::SPACE_PROPERTIES)),
        ], $cells);
    }

    /**
     * @param  array<string, mixed>  $properties
     * @param  array{x: int, y: int, w: int, h: int}|null  $cell
     */
    private function createSpace(StorageArea $area, Branch $branch, array $properties, ?array $cell, User $actor): BranchLocation
    {
        $space = new BranchLocation;
        $space->forceFill([
            'location_type' => BranchLocation::TYPE_STORAGE,
            'tenant_organization_id' => $branch->organization_id,
            'branch_id' => $branch->id,
            'storage_area_id' => $area->id,
            'is_active' => true,
            'created_by' => $actor->id,
        ]);
        $this->fillSpace($space, $properties, $cell, $actor);

        // /code-review 026 hallazgo 2: el código es aleatorio y único por sede;
        // si choca se genera otro, dentro de un savepoint para no abortar la transacción.
        for ($attempt = 1; ; $attempt++) {
            $space->code = 'ESP-'.Str::upper(Str::random(8));

            try {
                DB::transaction(fn () => $space->save());

                return $space;
            } catch (UniqueConstraintViolationException $exception) {
                if ($attempt >= self::SPACE_CODE_ATTEMPTS) {
                    throw $exception;
                }
            }
        }
    }

    /**
     * @param  array<string, mixed>  $properties
     * @param  array{x: int, y: int, w: int, h: int}|null  $cell
     */
    private function fillSpace(BranchLocation $space, array $properties, ?array $cell, User $actor): BranchLocation
    {
        return $space->forceFill([
            'name' => $properties['name'],
            'height_m' => (int) $properties['height_m'],
            'max_capacity' => (string) $properties['max_capacity'],
            'capacity_unit' => $properties['capacity_unit'],
            'warn_pct' => (int) $properties['warn_pct'],
            'crit_pct' => (int) $properties['crit_pct'],
            'coordinate_x' => $cell['x'] ?? null,
            'coordinate_y' => $cell['y'] ?? null,
            'canvas_width' => $cell['w'] ?? null,
            'canvas_height' => $cell['h'] ?? null,
            'updated_by' => $actor->id,
        ]);
    }

    /**
     * FR-009 (research R4, T016; revisión de seguridad R3 y R7(c)): un espacio
     * con residuos sigue siendo una hoja con su mismo id, conserva la unidad,
     * su capacidad no baja de lo almacenado, su alto no baja y **no cambia de
     * forma**: RECT, la misma celda (posición y medidas dentro del área);
     * ELLIPSE, los mismos radios; POLYGON, los mismos `points`. Solo se mueve
     * si se traslada el área entera (la huella es relativa al área). Al no
     * cambiar su celda, tampoco absorbe un espacio que desaparece (unir).
     *
     * @param  array<string, mixed>  $geometry
     * @param  list<array{space_id: int|null, key: string|null, x: int, y: int, w: int, h: int, properties: array<string, mixed>}>  $cells
     * @param  Collection<int, BranchLocation>  $current
     */
    private function assertStockedSpacesPreserved(StorageArea $area, array $geometry, array $cells, Collection $current): void
    {
        $ids = $current->keys()->map(fn ($id) => (int) $id)->all();
        $stocked = $this->stockedSpaceIds($ids);
        $cellsById = collect($cells)->filter(fn (array $cell) => $cell['space_id'] !== null)->keyBy('space_id');
        $violations = [];

        // Spec 027 (revisión M1(a)): con residuo en un tratamiento sin finalizar que puede regresar, no cambia de unidad.
        foreach ($ids === [] ? [] : $this->usage->withPendingReturns($ids) as $spaceId) {
            $cell = $cellsById->get($spaceId);

            if ($cell !== null && $cell['properties']['capacity_unit'] !== $current[$spaceId]->capacity_unit) {
                $violations[] = $spaceId;
            }
        }

        if ($stocked === [] && $violations === []) {
            return;
        }

        foreach ($stocked as $spaceId) {
            $old = $current[$spaceId];
            $cell = $cellsById->get($spaceId);

            if ($cell === null
                || $cell['properties']['capacity_unit'] !== $old->capacity_unit
                || bccomp(self::decimal($cell['properties']['max_capacity']), $this->usage->storedQuantity($spaceId), 3) < 0
                || (int) $cell['properties']['height_m'] < (int) $old->height_m
                || ! self::keepsShape($area, $geometry, $cell, $old)) {
                $violations[] = $spaceId;
            }
        }

        if ($violations !== []) {
            throw self::stockViolation(array_values(array_unique($violations)));
        }
    }

    /**
     * @param  array<string, mixed>  $geometry
     * @param  array{x: int, y: int, w: int, h: int}  $cell
     */
    private static function keepsShape(StorageArea $area, array $geometry, array $cell, BranchLocation $old): bool
    {
        return match ($area->shape) {
            StorageArea::SHAPE_RECT => [$cell['x'], $cell['y'], $cell['w'], $cell['h']] === array_values(self::footprint($old)),
            StorageArea::SHAPE_ELLIPSE => $geometry['radius_x'] === $area->radius_x && $geometry['radius_y'] === $area->radius_y,
            default => $geometry['points'] === $area->points,
        };
    }

    /** @return array{x: int, y: int, w: int, h: int} */
    private static function footprint(BranchLocation $space): array
    {
        return ['x' => (int) $space->coordinate_x, 'y' => (int) $space->coordinate_y, 'w' => (int) $space->canvas_width, 'h' => (int) $space->canvas_height];
    }

    private static function decimal(mixed $value): string
    {
        return is_float($value) ? number_format($value, 3, '.', '') : (string) $value;
    }

    /** @param  list<int>  $spaceIds */
    private function assertNoStock(array $spaceIds): void
    {
        $stocked = $this->stockedSpaceIds($spaceIds);

        if ($stocked !== []) {
            throw self::stockViolation($stocked);
        }
    }

    /** @param  list<int>  $spaceIds */
    private static function stockViolation(array $spaceIds): CodedUnprocessable
    {
        return CodedUnprocessable::because(self::SPACE_HAS_STOCK, 'spaces',
            'Hay espacios con residuos almacenados: no se pueden dividir, unir, achicar, cambiar de unidad, bajar su capacidad por debajo de lo almacenado ni eliminar.',
            ['space_ids' => array_values($spaceIds)]);
    }

    /**
     * @param  array<string, mixed>  $node
     * @param  array<string, int>  $keyToId
     * @return array<string, mixed>
     */
    private static function resolveKeys(array $node, array $keyToId): array
    {
        if (array_key_exists('dir', $node)) {
            return ['dir' => $node['dir'], 'at' => $node['at'], 'a' => self::resolveKeys($node['a'], $keyToId), 'b' => self::resolveKeys($node['b'], $keyToId)];
        }

        return ['space_id' => $node['space_id'] ?? $keyToId[$node['key']]];
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @return array<string, array{from: mixed, to: mixed}>
     */
    private static function changedFields(array $before, array $after): array
    {
        $diff = [];

        foreach (self::AUDITED_SPACE_FIELDS as $field) {
            if ($before[$field] !== $after[$field]) {
                $diff[$field] = ['from' => $before[$field], 'to' => $after[$field]];
            }
        }

        return $diff;
    }

    /** R7(a): la fila desapareció en una carrera; se responde como inexistente. */
    private static function notFound(): never
    {
        abort(404, StorageLayoutPolicy::NOT_FOUND_MESSAGE);
    }

    /** @param  array<string, string|list<string>>  $errors */
    private static function coded(string $code, array $errors): CodedUnprocessable
    {
        $exception = CodedUnprocessable::withMessages($errors);
        $exception->apiCode = $code;

        return $exception;
    }
}
