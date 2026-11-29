<?php

namespace App\Services\Storage;

/**
 * Spec 026 (research R4, FR-009): ocupación de los espacios de
 * almacenamiento (filas STORAGE de `branch_locations`). La consulta
 * `StorageLayoutService` antes de rediseñar o borrar: un espacio con residuos
 * no se divide, no se une, no se achica, no cambia de unidad, no baja su
 * capacidad por debajo de lo almacenado y no se elimina.
 *
 * En la spec 026 se registraba {@see EmptyStorageSpaceUsage}. Desde la spec
 * 027 se registra {@see PlacementStorageSpaceUsage}, que lee
 * `storage_placements` y cumple `StorageSpaceUsageContractTest`.
 *
 * Contrato de bloqueo para la spec 027 (revisión de seguridad 026 R2): todo
 * ingreso, traslado o cambio de capacidad de un espacio toma
 * `lockForUpdate` sobre la fila de su área (`storage_areas`) ANTES de
 * escribir, dentro de la misma transacción. El rediseño
 * (`StorageLayoutService::updateArea()`/`deleteArea()`) ya bloquea esa fila
 * antes de consultar esta interfaz, así que ingreso y rediseño quedan en
 * serie: ni se guarda un residuo en un espacio que se está eliminando, ni se
 * achica un espacio que acaba de recibir uno. Un traslado entre áreas bloquea
 * las dos filas en orden de id para no interbloquearse.
 */
interface StorageSpaceUsage
{
    /**
     * De los ids pedidos, los que tienen residuos almacenados.
     *
     * @param  list<int>  $locationIds
     * @return list<int>
     */
    public function hasStock(array $locationIds): array;

    /** Cantidad almacenada en la unidad del espacio, decimal con 3 cifras ("0.000" si está vacío). */
    public function storedQuantity(int $locationId): string;

    /**
     * Spec 027 (revisión de seguridad M1(a)): de los ids pedidos, los que
     * tienen residuo salido hacia un tratamiento sin finalizar que puede
     * regresar (anular, bajar la cantidad o quitar el residuo). Esos espacios
     * no cambian de unidad.
     *
     * @param  list<int>  $locationIds
     * @return list<int>
     */
    public function withPendingReturns(array $locationIds): array;
}
