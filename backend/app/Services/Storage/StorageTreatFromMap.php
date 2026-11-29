<?php

namespace App\Services\Storage;

use App\Exceptions\CodedUnprocessable;
use App\Models\BranchLocation;
use App\Models\ReceivedLot;
use App\Models\StoragePlacement;
use App\Models\User;
use App\Models\WasteTreatmentExecution;
use App\Models\WasteTreatmentExecutionInput;
use App\Policies\WasteTreatmentExecutionPolicy;
use App\Services\Treatments\TreatmentBalance;
use App\Services\Treatments\TreatmentExecutionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Spec 027 (T014; contracts §2 "treat"; US5; FR-010, Clarifications 10 y 19):
 * arrastrar un residuo almacenado a "Tratar". Crea un tratamiento nuevo o
 * agrega (o aumenta) el residuo en uno sin finalizar de la misma sede, y en
 * la misma transacción saca la cantidad del espacio (TREATMENT).
 *
 * Reutiliza `TreatmentExecutionService` (tope del grupo, mezcla, sede
 * habilitada, mismo tratamiento; sin exigir distribución) con
 * `storage_sources` = esta estancia: el orden de bloqueo es el del servicio.
 * El tratamiento debe ser de la sede del espacio (422 `WRONG_BRANCH`), salvo
 * que esa sede esté inactiva (Clarification 23): entonces `new.branch_id` es
 * obligatorio y puede ser otra sede del gestor con el tratamiento habilitado
 * (lo valida `TreatmentExecutionService::create`), o se agrega a un
 * tratamiento sin finalizar de cualquier sede del gestor. Pasa por
 * `WasteTreatmentExecutionPolicy` (revisión B1).
 * Exige además `treatments.executions.manage` (403): operar el inventario no
 * basta para registrar tratamientos.
 */
final class StorageTreatFromMap
{
    /**
     * @param  array{quantity_kg: string, quantity_l: ?string, execution_uuid?: ?string, new?: ?array{branch_id?: ?int, treatment_id: int, started_on?: ?string}}  $data
     * @param  array{ip?: string|null, user_agent?: string|null}  $context
     */
    public static function treat(User $actor, StoragePlacement $placement, array $data, array $context = []): WasteTreatmentExecution
    {
        abort_unless($actor->hasPermission(WasteTreatmentExecutionPolicy::MANAGE_PERMISSION), 403, 'No tiene permiso para registrar tratamientos.');

        return DB::transaction(function () use ($actor, $placement, $data, $context) {
            $lot = ReceivedLot::query()->findOrFail($placement->received_lot_id);
            $space = BranchLocation::query()->findOrFail($placement->branch_location_id);
            $kg = TreatmentBalance::kg($data['quantity_kg']);
            $source = array_filter(['placement_uuid' => $placement->uuid, 'quantity_kg' => $kg, 'quantity_l' => $data['quantity_l'] ?? null], fn ($value) => $value !== null);

            // Clarification 23: con la sede del espacio inactiva, el tratamiento puede ser de otra sede (activa, habilitada).
            $spaceBranchActive = StorageInventoryService::branchIsActive($space);

            if (! empty($data['execution_uuid'])) {
                $execution = Str::isUuid((string) $data['execution_uuid']) ? WasteTreatmentExecution::query()->where('uuid', $data['execution_uuid'])->first() : null;
                abort_if($execution === null, 404, WasteTreatmentExecution::NOT_FOUND_MESSAGE);
                // Revisión B1: la misma policy que editar un tratamiento (404 ajeno, 403 sin permiso).
                Gate::forUser($actor)->authorize('manage', $execution);

                if ($spaceBranchActive) {
                    self::assertSameBranch((int) $execution->branch_id, $space);
                }

                $current = WasteTreatmentExecutionInput::query()->where('waste_treatment_execution_id', $execution->id)->where('received_lot_id', $lot->id)->value('quantity_kg');
                $payload = [
                    'expected_version' => $execution->version,
                    'inputs' => [['lot_uuid' => $lot->uuid, 'quantity_kg' => bcadd($current === null ? '0' : TreatmentBalance::kg($current), $kg, 3)]],
                    'storage_sources' => [$source],
                ];

                if ($current === null) {
                    $payload['add_lot_uuids'] = [$lot->uuid];
                }

                return TreatmentExecutionService::update($execution, $actor, $payload, $context);
            }

            // Revisión B1: crear exige actuar como gestor (como `POST treatment-executions`).
            abort_unless(WasteTreatmentExecutionPolicy::actsAsGestor($actor), 403, 'No puede registrar tratamientos.');

            if ($spaceBranchActive) {
                $branchId = (int) ($data['new']['branch_id'] ?? $space->branch_id);
                self::assertSameBranch($branchId, $space);
            } elseif (empty($data['new']['branch_id'])) {
                throw ValidationException::withMessages(['new.branch_id' => 'La sede del almacenamiento está inactiva: elija la sede donde se tratará.']);
            } else {
                $branchId = (int) $data['new']['branch_id'];
            }

            return TreatmentExecutionService::create($actor, [
                'branch_id' => $branchId,
                'treatment_id' => (int) $data['new']['treatment_id'],
                'lot_uuids' => [$lot->uuid],
                'started_on' => $data['new']['started_on'] ?? null,
                'quantities' => [$lot->uuid => $kg],
                'storage_sources' => [$source],
            ], $context);
        });
    }

    /** Clarification 19: el tratamiento es de la sede del espacio. */
    private static function assertSameBranch(int $branchId, BranchLocation $space): void
    {
        if ($branchId !== (int) $space->branch_id) {
            throw CodedUnprocessable::because(StorageInventoryService::WRONG_BRANCH, 'execution_uuid', 'El tratamiento debe ser de la sede del almacenamiento; para tratar en otra sede use la pantalla de Tratamientos o una entrega.');
        }
    }
}
