<?php

namespace App\Services\Storage;

use App\Models\BranchLocation;
use App\Notifications\StorageSpaceLevelReachedNotification;
use App\Services\Notifications\InboxNotifier;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Spec 027 (T016; research R6; FR-021, SC-005): tras cada movimiento, en la
 * misma transacción, el nivel de los espacios afectados se compara con el
 * último avisado (`branch_locations.storage_alert_level`, NULL = verde). Si
 * sube a amarillo o a rojo, se guarda y se programa el aviso a la bandeja
 * DESPUÉS del commit, a OPERACIONES y ADMINISTRADOR de la organización dueña
 * de la sede (los que tienen `storage_inventory.operate`). Si baja, solo se
 * guarda (así el siguiente cruce vuelve a avisar). Un aviso por cruce, pero
 * no el mismo espacio y nivel antes de 1 hora (revisión B3;
 * `storage_alert_yellow_at` / `storage_alert_red_at`).
 */
final class StorageAlertLevel
{
    public const PERMISSION = 'storage_inventory.operate';

    /** Revisión B3: enfriamiento por espacio y nivel. */
    public const COOLDOWN_MINUTES = 60;

    private const NOTIFIED_AT = [StorageOccupancy::YELLOW => 'storage_alert_yellow_at', StorageOccupancy::RED => 'storage_alert_red_at'];

    /**
     * @param  list<int>  $spaceIds
     */
    public static function afterMovement(array $spaceIds, string $movementUuid): void
    {
        $spaceIds = array_values(array_unique(array_filter($spaceIds)));

        if ($spaceIds === []) {
            return;
        }

        $used = StorageOccupancy::used($spaceIds);
        $spaces = BranchLocation::query()->whereIn('id', $spaceIds)->with(['storageArea:id,name,storage_floor_id', 'storageArea.floor:id,name', 'branch:id,name,organization_id'])->get();

        foreach ($spaces as $space) {
            $current = $used[$space->id] ?? '0.000';
            $level = StorageOccupancy::level($current, $space);
            $saved = $space->storage_alert_level ?? StorageOccupancy::GREEN;

            if ($level === $saved) {
                continue;
            }

            DB::table('branch_locations')->where('id', $space->id)->update(['storage_alert_level' => $level]);

            if (StorageOccupancy::RANK[$level] <= StorageOccupancy::RANK[$saved]) {
                continue;
            }

            // Revisión B3: el mismo espacio y nivel no se avisa otra vez antes de 1 hora.
            $column = self::NOTIFIED_AT[$level];
            $last = $space->{$column};

            if ($last !== null && Carbon::parse($last)->gt(now()->subMinutes(self::COOLDOWN_MINUTES))) {
                continue;
            }

            DB::table('branch_locations')->where('id', $space->id)->update([$column => now()]);

            $notification = new StorageSpaceLevelReachedNotification([
                'space_uuid' => (string) $space->uuid,
                'branch_id' => (int) $space->branch_id,
                'movement_uuid' => $movementUuid,
                'space_name' => (string) $space->name,
                'area_name' => (string) $space->storageArea?->name,
                'floor_name' => (string) $space->storageArea?->floor?->name,
                'branch_name' => (string) $space->branch?->name,
                'level' => $level,
                'percent' => StorageOccupancy::percent($current, $space->max_capacity),
            ]);
            $organizationId = (int) $space->branch->organization_id;

            DB::afterCommit(fn () => InboxNotifier::deliverToOrganization($organizationId, self::PERMISSION, $notification));
        }
    }
}
