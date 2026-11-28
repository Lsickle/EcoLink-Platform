<?php

namespace App\Services\Storage;

use App\Models\Branch;
use App\Models\BranchLocation;
use App\Models\StorageArea;
use App\Models\StorageFloor;
use Illuminate\Support\Collection;

/**
 * Spec 026 (contracts §1): forma JSON del diseño. Superficie y volumen
 * (FR-008) se calculan aquí con `StorageGeometry`, redondeados a 2 decimales;
 * `has_stock` y `stored_quantity` vienen de `StorageSpaceUsage` (false y
 * "0.000" hasta la spec 027).
 * Los espacios de una RECT salen en el orden de las hojas del árbol.
 */
class StorageLayoutPresenter
{
    public function __construct(private readonly StorageSpaceUsage $usage) {}

    /** @return array<string, mixed> */
    public function layout(Branch $branch, bool $canManage): array
    {
        $floors = StorageFloor::query()->where('branch_id', $branch->id)
            ->with(['areas' => fn ($query) => $query->orderBy('id'), 'areas.spaces'])
            ->orderBy('sort_order')->orderBy('id')->get();

        $stocked = $this->stocked($floors->flatMap(fn (StorageFloor $floor) => $floor->areas->flatMap(fn (StorageArea $area) => $area->spaces)));

        return [
            'branch' => ['id' => $branch->id, 'name' => $branch->name, 'is_active' => (bool) $branch->is_active],
            'floors' => $floors->map(fn (StorageFloor $floor) => $this->floorWith($floor, $stocked))->values()->all(),
            'permissions' => ['manage' => $canManage],
        ];
    }

    /** @return array<string, mixed> */
    public function floor(StorageFloor $floor): array
    {
        $floor->load(['areas' => fn ($query) => $query->orderBy('id'), 'areas.spaces']);

        return $this->floorWith($floor, $this->stocked($floor->areas->flatMap(fn (StorageArea $area) => $area->spaces)));
    }

    /** @return array<string, mixed> */
    public function area(StorageArea $area): array
    {
        $area->load('spaces');

        return $this->areaWith($area, $this->stocked($area->spaces));
    }

    /**
     * @param  array<int, true>  $stocked
     * @return array<string, mixed>
     */
    private function floorWith(StorageFloor $floor, array $stocked): array
    {
        return [
            'id' => $floor->id,
            'name' => $floor->name,
            'sort_order' => $floor->sort_order,
            'version' => $floor->version,
            'areas' => $floor->areas->map(fn (StorageArea $area) => $this->areaWith($area, $stocked))->values()->all(),
        ];
    }

    /**
     * @param  array<int, true>  $stocked
     * @return array<string, mixed>
     */
    private function areaWith(StorageArea $area, array $stocked): array
    {
        $spaces = $area->spaces->keyBy('id');

        if ($area->shape === StorageArea::SHAPE_RECT && is_array($area->layout)) {
            $order = array_column(StorageGeometry::leaves($area->layout, $area->length, $area->width), 'space_id');
            $spaces = collect($order)->map(fn ($id) => $spaces->get($id))->filter()->merge($spaces->except($order));
        }

        return [
            'id' => $area->id,
            'name' => $area->name,
            'shape' => $area->shape,
            'x' => $area->x,
            'y' => $area->y,
            'width' => $area->width,
            'length' => $area->length,
            'radius_x' => $area->radius_x,
            'radius_y' => $area->radius_y,
            'points' => $area->points,
            'layout' => $area->layout,
            'version' => $area->version,
            'spaces' => $spaces->map(fn (BranchLocation $space) => $this->space($area, $space, isset($stocked[$space->id])))->values()->all(),
        ];
    }

    /** @return array<string, mixed> */
    private function space(StorageArea $area, BranchLocation $space, bool $hasStock): array
    {
        $surface = match ($area->shape) {
            StorageArea::SHAPE_RECT => (float) ($space->canvas_width * $space->canvas_height),
            StorageArea::SHAPE_ELLIPSE => StorageGeometry::ellipseArea($area->radius_x, $area->radius_y),
            default => StorageGeometry::polygonArea($area->points ?? []),
        };

        return [
            'id' => $space->id,
            'name' => $space->name,
            'height_m' => $space->height_m,
            'max_capacity' => $space->max_capacity,
            'capacity_unit' => $space->capacity_unit,
            'warn_pct' => $space->warn_pct,
            'crit_pct' => $space->crit_pct,
            'area_m2' => round($surface, 2),
            'volume_m3' => round(StorageGeometry::volume($surface, (int) $space->height_m), 2),
            'has_stock' => $hasStock,
            // Acuerdo con la web (2026-11-28): para validar "capacidad por debajo de lo almacenado".
            'stored_quantity' => $hasStock ? $this->usage->storedQuantity($space->id) : '0.000',
        ];
    }

    /**
     * @param  Collection<int, BranchLocation>  $spaces
     * @return array<int, true>
     */
    private function stocked(Collection $spaces): array
    {
        $ids = $spaces->pluck('id')->map(fn ($id) => (int) $id)->values()->all();

        return array_fill_keys($ids === [] ? [] : $this->usage->hasStock($ids), true);
    }
}
