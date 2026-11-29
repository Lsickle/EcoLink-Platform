<?php

namespace App\Services\Storage;

/** Spec 026 (research R4): sin inventario (spec 027), ningún espacio tiene residuos. */
final class EmptyStorageSpaceUsage implements StorageSpaceUsage
{
    public function hasStock(array $locationIds): array
    {
        return [];
    }

    public function storedQuantity(int $locationId): string
    {
        return '0.000';
    }

    public function withPendingReturns(array $locationIds): array
    {
        return [];
    }
}
