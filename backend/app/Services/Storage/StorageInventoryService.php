<?php

namespace App\Services\Storage;

use App\Exceptions\CodedUnprocessable;
use App\Models\BranchLocation;
use App\Models\ReceivedLot;
use App\Models\StorageMovement;
use App\Models\StoragePlacement;
use App\Models\User;
use App\Services\Quantities\WasteQuantityLedger;
use App\Services\SecurityEventLogger;
use App\Services\Treatments\TreatmentBalance;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Spec 027 (T008, T011; research R1 a R4; FR-002 a FR-005, FR-008, FR-009,
 * FR-012, FR-013, FR-015, FR-021, FR-023): movimientos del inventario de
 * almacenamiento.
 *
 * ORDEN DE BLOQUEO GLOBAL (extiende el de la 028): distribuciones `FOR SHARE`
 * (solo los cierres de saldo) → `reception_group_handlings` del grupo del lote
 * `FOR UPDATE` (`TreatmentBalance::lockForLots()`) → `storage_areas` de los
 * espacios afectados `FOR UPDATE` en orden de id (un traslado entre dos áreas
 * bloquea ambas; contrato de `StorageSpaceUsage`, spec 026 R4) → ejecución
 * (solo tratamientos) → resumen de cantidades (`WasteQuantityLedger`). El
 * rediseño de la 026 solo toma `storage_areas`, así que no hay ciclo.
 *
 * Todo en una transacción: el movimiento se cumple completo o no se cumple
 * (FR-009). Cada movimiento queda en `storage_movements` con los saldos antes
 * y después de los espacios afectados, y en `security_logs` (FR-023). Después
 * de escribir, `StorageAlertLevel` revisa el nivel de los espacios (FR-021).
 *
 * Errores con `code`: `WRONG_BRANCH`, `LITERS_REQUIRED`, `UNPLACED_EXCEEDED`
 * (`unplaced_kg`), `CAPACITY_EXCEEDED` (`free`, en la unidad del espacio),
 * `QUANTITY_EXCEEDS_STORED` (`stored_kg`), `SAME_SPACE`,
 * `DESTINATION_REQUIRED`, `REASON_REQUIRED`, `BRANCH_INACTIVE`
 * (Clarification 21: en una sede inactiva no se ubica ni se traslada; las
 * salidas sí).
 */
final class StorageInventoryService
{
    public const WRONG_BRANCH = 'WRONG_BRANCH';

    public const LITERS_REQUIRED = 'LITERS_REQUIRED';

    public const UNPLACED_EXCEEDED = 'UNPLACED_EXCEEDED';

    public const CAPACITY_EXCEEDED = 'CAPACITY_EXCEEDED';

    public const QUANTITY_EXCEEDS_STORED = 'QUANTITY_EXCEEDS_STORED';

    public const SAME_SPACE = 'SAME_SPACE';

    public const DESTINATION_REQUIRED = 'DESTINATION_REQUIRED';

    public const REASON_REQUIRED = 'REASON_REQUIRED';

    /** Clarification 21: en una sede inactiva solo hay salidas (no se ubica ni se traslada). */
    public const BRANCH_INACTIVE = 'BRANCH_INACTIVE';

    /**
     * Contracts §2: ubicar desde Por ubicar (FR-002, FR-003, FR-005).
     *
     * @param  array{ip?: string|null, user_agent?: string|null}  $context
     */
    public static function place(User $actor, ReceivedLot $lot, BranchLocation $space, string $kg, ?string $liters, array $context = []): StoragePlacement
    {
        return DB::transaction(function () use ($actor, $lot, $space, $kg, $liters, $context) {
            TreatmentBalance::lockForLots([$lot->id]);
            self::lockAreas([$space->storage_area_id]);
            $space = self::freshSpace($space, $lot);
            self::assertActiveBranch($space);
            $kg = TreatmentBalance::kg($kg);
            $liters = self::litersIn($space, $liters, 'quantity_l');

            // Clarification 26: Por residuo, también el remanente propio del lote.
            $unplaced = UnplacedQuantity::forLots([$lot->id])[$lot->id];

            if (bccomp($kg, $unplaced, 3) === 1) {
                throw CodedUnprocessable::because(self::UNPLACED_EXCEEDED, 'quantity_kg', "Del residuo solo quedan {$unplaced} kg por ubicar.", ['unplaced_kg' => $unplaced]);
            }

            $before = self::assertFits($space, $kg, $liters);
            $placement = self::lockedPlacement($lot, $space, $actor);
            self::adjust($placement, $kg, $liters);

            $movement = self::record($actor, $lot, StorageMovement::PLACE, null, $space, $kg, null, $liters, balances: [
                'to' => self::balance($space, $before),
            ]);

            self::finish($context, 'STORAGE_PLACED', 'Residuo ubicado en un espacio de almacenamiento.', $actor, $movement, [$space->id]);

            return $placement->fresh();
        });
    }

    /**
     * Contracts §2: traslado entre espacios (FR-009, FR-013). Con origen en
     * litros se indican los litros que salen (todos si salen todos los kg);
     * con destino en litros, los que entran.
     *
     * @param  array{ip?: string|null, user_agent?: string|null}  $context
     * @return array{from: StoragePlacement, to: StoragePlacement}
     */
    public static function transfer(User $actor, StoragePlacement $placement, BranchLocation $to, string $kg, ?string $litersOut, ?string $litersIn, array $context = []): array
    {
        return DB::transaction(function () use ($actor, $placement, $to, $kg, $litersOut, $litersIn, $context) {
            $lot = ReceivedLot::query()->findOrFail($placement->received_lot_id);
            $from = BranchLocation::query()->findOrFail($placement->branch_location_id);
            TreatmentBalance::lockForLots([$lot->id]);
            self::lockAreas([$from->storage_area_id, $to->storage_area_id]);

            if ($to->id === $from->id) {
                throw CodedUnprocessable::because(self::SAME_SPACE, 'to_space_id', 'El destino es el mismo espacio.');
            }

            $to = self::freshSpace($to, $lot);
            self::assertActiveBranch($from);
            $locked = StoragePlacement::query()->whereKey($placement->id)->lockForUpdate()->firstOrFail();
            $kg = TreatmentBalance::kg($kg);
            $out = self::litersOut($from, $locked, $kg, $litersOut, 'quantity_l_out');
            $in = self::litersIn($to, $litersIn, 'quantity_l_in');
            $fromBefore = StorageOccupancy::used([$from->id])[$from->id];
            $toBefore = self::assertFits($to, $kg, $in);

            self::adjust($locked, bcmul($kg, '-1', 3), $out === null ? null : bcmul($out, '-1', 3));
            $destination = self::lockedPlacement($lot, $to, $actor);
            self::adjust($destination, $kg, $in);

            $movement = self::record($actor, $lot, StorageMovement::TRANSFER, $from, $to, $kg, $out, $in, balances: [
                'from' => self::balance($from, $fromBefore),
                'to' => self::balance($to, $toBefore),
            ]);

            self::finish($context, 'STORAGE_TRANSFERRED', 'Residuo trasladado entre espacios de almacenamiento.', $actor, $movement, [$from->id, $to->id]);

            return ['from' => $locked->fresh(), 'to' => $destination->fresh()];
        });
    }

    /**
     * Contracts §2: entrega a otro gestor (destino y referencia) o merma o
     * ajuste (justificación) (FR-012, Clarification 16). La entrega suma a la
     * entregada a otro gestor del lote (resumen de la 028, origen STORAGE).
     *
     * @param  array{type: string, quantity_kg: string, quantity_l?: ?string, destination?: ?string, reference?: ?string, reason?: ?string}  $data
     * @param  array{ip?: string|null, user_agent?: string|null}  $context
     */
    public static function withdraw(User $actor, StoragePlacement $placement, array $data, array $context = []): StoragePlacement
    {
        $type = $data['type'];
        $destination = trim((string) ($data['destination'] ?? ''));
        $reference = trim((string) ($data['reference'] ?? ''));
        $reason = trim((string) ($data['reason'] ?? ''));

        if ($type === StorageMovement::DELIVERY && ($destination === '' || $reference === '')) {
            throw CodedUnprocessable::because(self::DESTINATION_REQUIRED, $destination === '' ? 'destination' : 'reference', 'Indique el gestor de destino y la referencia de la entrega.');
        }

        if ($type === StorageMovement::SHRINKAGE && $reason === '') {
            throw CodedUnprocessable::because(self::REASON_REQUIRED, 'reason', 'Escriba la justificación de la merma o el ajuste.');
        }

        return DB::transaction(function () use ($actor, $placement, $data, $type, $destination, $reference, $reason, $context) {
            $lot = ReceivedLot::query()->findOrFail($placement->received_lot_id);
            $from = BranchLocation::query()->findOrFail($placement->branch_location_id);
            TreatmentBalance::lockForLots([$lot->id]);
            self::lockAreas([$from->storage_area_id]);
            $locked = StoragePlacement::query()->whereKey($placement->id)->lockForUpdate()->firstOrFail();
            $kg = TreatmentBalance::kg($data['quantity_kg']);
            $out = self::litersOut($from, $locked, $kg, $data['quantity_l'] ?? null, 'quantity_l');
            $before = StorageOccupancy::used([$from->id])[$from->id];

            self::adjust($locked, bcmul($kg, '-1', 3), $out === null ? null : bcmul($out, '-1', 3));

            $movement = self::record($actor, $lot, $type, $from, null, $kg, $out, null,
                destination: $type === StorageMovement::DELIVERY ? mb_substr($destination, 0, 200) : null,
                reference: $type === StorageMovement::DELIVERY ? mb_substr($reference, 0, 100) : null,
                reason: $type === StorageMovement::SHRINKAGE ? mb_substr($reason, 0, 1000) : null,
                balances: ['from' => self::balance($from, $before)],
            );

            if ($type === StorageMovement::DELIVERY) {
                WasteQuantityLedger::onStorageDelivered($lot, $actor, ['storage_movement_id' => $movement->id]);
            }

            self::finish($context, $type === StorageMovement::DELIVERY ? 'STORAGE_DELIVERED' : 'STORAGE_SHRINKAGE',
                $type === StorageMovement::DELIVERY ? 'Residuo entregado a otro gestor desde el almacenamiento.' : 'Merma o ajuste del almacenamiento.', $actor, $movement, [$from->id]);

            return $locked->fresh();
        });
    }

    /**
     * Áreas `FOR UPDATE` en orden de id (contrato de bloqueo de la 026).
     *
     * @param  list<int|null>  $areaIds
     */
    public static function lockAreas(array $areaIds): void
    {
        $areaIds = array_values(array_unique(array_filter($areaIds)));

        if ($areaIds !== []) {
            DB::table('storage_areas')->whereIn('id', $areaIds)->orderBy('id')->lockForUpdate()->pluck('id');
        }
    }

    /**
     * Cupo del espacio para lo que entra (kg o litros, según su unidad); 422
     * `CAPACITY_EXCEEDED` si no cabe. Devuelve lo usado antes.
     */
    public static function assertFits(BranchLocation $space, string $kg, ?string $liters): string
    {
        $used = StorageOccupancy::used([$space->id])[$space->id];
        $amount = $space->capacity_unit === BranchLocation::UNIT_LITERS ? (string) $liters : $kg;
        $free = StorageOccupancy::free($used, $space->max_capacity);

        if (bccomp($amount, $free, 3) === 1) {
            $unit = $space->capacity_unit === BranchLocation::UNIT_LITERS ? 'L' : 'kg';

            throw CodedUnprocessable::because(self::CAPACITY_EXCEEDED, 'quantity_kg', "El espacio {$space->name} solo tiene {$free} {$unit} libres.", ['free' => $free, 'unit' => $space->capacity_unit]);
        }

        return $used;
    }

    /** Estancia del lote en el espacio (la crea en 0 si no existe), bloqueada. */
    public static function lockedPlacement(ReceivedLot $lot, BranchLocation $space, User $actor): StoragePlacement
    {
        $placement = StoragePlacement::query()->where('received_lot_id', $lot->id)->where('branch_location_id', $space->id)->lockForUpdate()->first();

        if ($placement !== null) {
            // Revisión M1(b): una estancia en 0 de un espacio que cambió de unidad se normaliza a la unidad actual.
            $liters = $space->capacity_unit === BranchLocation::UNIT_LITERS;

            if (bccomp(TreatmentBalance::kg($placement->quantity_kg), '0', 3) === 0 && $liters !== ($placement->quantity_l !== null)) {
                $placement->forceFill(['quantity_l' => $liters ? '0.000' : null])->save();
            }

            return $placement;
        }

        $placement = new StoragePlacement;
        $placement->forceFill([
            'received_lot_id' => $lot->id,
            'branch_location_id' => $space->id,
            'storage_area_id' => $space->storage_area_id,
            'organization_id' => $lot->gestor_organization_id,
            'quantity_kg' => '0.000',
            'quantity_l' => $space->capacity_unit === BranchLocation::UNIT_LITERS ? '0.000' : null,
            'first_placed_at' => now(),
            'last_moved_at' => now(),
            'first_placed_by' => $actor->id,
        ])->save();

        return $placement;
    }

    /** Suma (o resta, con negativos) a la estancia. */
    public static function adjust(StoragePlacement $placement, string $kg, ?string $liters): void
    {
        $newKg = bcadd(TreatmentBalance::kg($placement->quantity_kg), $kg, 3);
        $newLiters = $placement->quantity_l === null ? null : bcadd(TreatmentBalance::kg($placement->quantity_l), (string) ($liters ?? '0'), 3);

        // FR-013: si salen todos los kg, salen todos los litros.
        if (bccomp($newKg, '0', 3) === 0 && $newLiters !== null) {
            $newLiters = '0.000';
        }

        $placement->forceFill(['quantity_kg' => $newKg, 'quantity_l' => $newLiters, 'last_moved_at' => now()])->save();
    }

    /**
     * Litros que salen de una estancia (origen en litros): obligatorios salvo
     * que salgan todos los kg (entonces todos los litros). FR-013:
     * `QUANTITY_EXCEEDS_STORED` si se pide más de lo almacenado.
     */
    public static function litersOut(BranchLocation $from, StoragePlacement $placement, string $kg, ?string $liters, string $field): ?string
    {
        $storedKg = TreatmentBalance::kg($placement->quantity_kg);

        if (bccomp($kg, '0', 3) !== 1 || bccomp($kg, $storedKg, 3) === 1) {
            throw CodedUnprocessable::because(self::QUANTITY_EXCEEDS_STORED, 'quantity_kg', "En el espacio hay {$storedKg} kg de este residuo.", ['stored_kg' => $storedKg]);
        }

        if ($from->capacity_unit !== BranchLocation::UNIT_LITERS) {
            return null;
        }

        $storedLiters = TreatmentBalance::kg($placement->quantity_l);

        if (bccomp($kg, $storedKg, 3) === 0) {
            return $storedLiters;
        }

        if ($liters === null || bccomp(TreatmentBalance::kg($liters), '0', 3) !== 1) {
            throw CodedUnprocessable::because(self::LITERS_REQUIRED, $field, 'Indique los litros que salen del espacio.');
        }

        if (bccomp(TreatmentBalance::kg($liters), $storedLiters, 3) === 1) {
            throw CodedUnprocessable::because(self::QUANTITY_EXCEEDS_STORED, $field, "En el espacio hay {$storedLiters} L de este residuo.", ['stored_l' => $storedLiters]);
        }

        return TreatmentBalance::kg($liters);
    }

    /** Litros que entran a un espacio en litros (obligatorios y > 0); NULL en un espacio en kg. */
    public static function litersIn(BranchLocation $space, ?string $liters, string $field): ?string
    {
        if ($space->capacity_unit !== BranchLocation::UNIT_LITERS) {
            return null;
        }

        if ($liters === null || bccomp(TreatmentBalance::kg($liters), '0', 3) !== 1) {
            throw CodedUnprocessable::because(self::LITERS_REQUIRED, $field, 'El espacio es en litros: indique también los litros.');
        }

        return TreatmentBalance::kg($liters);
    }

    /**
     * @param  array<string, mixed>  $balances
     */
    public static function record(User $actor, ReceivedLot $lot, string $type, ?BranchLocation $from, ?BranchLocation $to, string $kg, ?string $litersOut, ?string $litersIn, ?int $executionId = null, ?string $destination = null, ?string $reference = null, ?string $reason = null, array $balances = []): StorageMovement
    {
        $movement = new StorageMovement;
        $movement->forceFill([
            'uuid' => (string) Str::uuid(),
            'organization_id' => $lot->gestor_organization_id,
            'received_lot_id' => $lot->id,
            'type' => $type,
            'from_location_id' => $from?->id,
            'to_location_id' => $to?->id,
            'quantity_kg' => $kg,
            'quantity_l_out' => $litersOut,
            'quantity_l_in' => $litersIn,
            'waste_treatment_execution_id' => $executionId,
            'destination' => $destination,
            'reference' => $reference,
            'reason' => $reason,
            'balances' => self::withAfter($balances),
            'user_id' => $actor->id,
        ])->save();

        return $movement;
    }

    /** @return array{space_id: int, unit: string, before: string} */
    public static function balance(BranchLocation $space, string $before): array
    {
        return ['space_id' => $space->id, 'unit' => (string) $space->capacity_unit, 'before' => $before];
    }

    /**
     * Auditoría (FR-023) y nivel de aviso de los espacios (FR-021).
     *
     * @param  array{ip?: string|null, user_agent?: string|null}  $context
     * @param  list<int>  $spaceIds
     */
    public static function finish(array $context, string $event, string $description, User $actor, StorageMovement $movement, array $spaceIds): void
    {
        SecurityEventLogger::log($context, $event, 'SUCCESS', $description, $actor, [
            'storage_movement_id' => $movement->id,
            'received_lot_id' => $movement->received_lot_id,
            'type' => $movement->type,
            'quantity_kg' => (string) $movement->quantity_kg,
            'balances' => $movement->balances,
            'acting_organization_id' => $actor->tenant_organization_id,
        ]);

        StorageAlertLevel::afterMovement($spaceIds, $movement->uuid);
    }

    /** Clarification 21: la sede del espacio está activa. */
    public static function branchIsActive(BranchLocation $space): bool
    {
        return (bool) DB::table('branches')->where('id', $space->branch_id)->value('is_active');
    }

    /** Clarification 21: 422 `BRANCH_INACTIVE` si la sede del espacio está inactiva. */
    public static function assertActiveBranch(BranchLocation $space): void
    {
        if (! self::branchIsActive($space)) {
            throw CodedUnprocessable::because(self::BRANCH_INACTIVE, 'space_id', 'La sede está inactiva: solo se puede sacar residuos de su almacenamiento (tratar, entregar o registrar merma).');
        }
    }

    /** Espacio vigente, de almacenamiento y de la sede que recibió el lote; si no, 422 `WRONG_BRANCH`. */
    public static function freshSpace(BranchLocation $space, ReceivedLot $lot): BranchLocation
    {
        $fresh = BranchLocation::query()->storageSpaces()->whereKey($space->id)->first();

        if ($fresh === null || $fresh->branch_id !== $lot->receiving_branch_id) {
            throw CodedUnprocessable::because(self::WRONG_BRANCH, 'space_id', 'El espacio debe ser de almacenamiento de la sede que recibió el residuo.');
        }

        return $fresh;
    }

    /**
     * Completa los saldos con lo usado después del movimiento.
     *
     * @param  array<string, array{space_id: int, unit: string, before: string}>  $balances
     * @return array<string, array<string, mixed>>
     */
    private static function withAfter(array $balances): array
    {
        $after = StorageOccupancy::used(array_column($balances, 'space_id'));

        return array_map(fn (array $balance) => [...$balance, 'after' => $after[$balance['space_id']] ?? '0.000'], $balances);
    }
}
