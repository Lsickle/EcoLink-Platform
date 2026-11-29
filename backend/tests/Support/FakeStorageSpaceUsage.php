<?php

namespace Tests\Support;

use App\Services\Storage\StorageSpaceUsage;

/**
 * Spec 026 (T007, T015): ocupación falsa para probar el bloqueo de rediseño
 * (FR-009) antes de que exista el inventario (spec 027). Se configura con la
 * cantidad almacenada por espacio.
 */
final class FakeStorageSpaceUsage implements StorageSpaceUsage
{
    /** @param  array<int, string>  $stored  cantidad almacenada por id de `branch_locations` */
    public function __construct(public array $stored = []) {}

    public function hasStock(array $locationIds): array
    {
        return array_values(array_filter($locationIds, fn (int $id) => bccomp($this->stored[$id] ?? '0', '0', 3) > 0));
    }

    public function storedQuantity(int $locationId): string
    {
        return bcadd($this->stored[$locationId] ?? '0', '0', 3);
    }

    public function withPendingReturns(array $locationIds): array
    {
        return [];
    }
}
