<?php

namespace App\Services\ReceivedLots;

use App\Exceptions\CodedConflict;
use App\Exceptions\CodedUnprocessable;
use App\Models\ReceptionGroupHandling;
use App\Models\User;
use App\Services\SecurityEventLogger;
use Illuminate\Support\Facades\DB;

/**
 * Spec 028 (T007; contracts §1; FR-001 a FR-003, FR-016, FR-017): cambiar el
 * manejo de un grupo recibido (Agrupado o Por residuo) y el nombre del
 * agrupado.
 *
 * Orden de bloqueo global de la spec 028 (el mismo en tratamientos, cierres
 * de saldo, emisión y revocación de certificados): distribuciones `FOR
 * SHARE` → `reception_group_handlings` `FOR UPDATE` (en orden de id) →
 * ejecución o certificado `FOR UPDATE`. Aquí solo se toma el manejo: así un
 * tratamiento, un cierre o una emisión sobre el mismo grupo esperan o ya
 * terminaron, y el bloqueo por movimiento (FR-003) se evalúa con lo último.
 *
 * Orden de respuestas: `expected_version` distinta → 409 `HANDLING_CHANGED`;
 * cambio de modo con movimiento → 422 `HANDLING_LOCKED`; Agrupado sin nombre
 * → 422 `NAME_REQUIRED`. Renombrar un agrupado sin cambiar el modo se puede
 * aunque tenga movimiento (FR-003 restringe solo la elección). Quién puede lo
 * decide antes el controlador.
 */
final class ReceptionGroupHandlingService
{
    public const HANDLING_CHANGED = 'HANDLING_CHANGED';

    public const HANDLING_LOCKED = 'HANDLING_LOCKED';

    public const NAME_REQUIRED = 'NAME_REQUIRED';

    /**
     * @param  array{ip?: string|null, user_agent?: string|null}  $context
     */
    public static function update(ReceptionGroupHandling $handling, User $actor, int $expectedVersion, string $mode, ?string $groupedName, array $context = []): ReceptionGroupHandling
    {
        return DB::transaction(function () use ($handling, $actor, $expectedVersion, $mode, $groupedName, $context) {
            $locked = ReceptionGroupHandling::query()->whereKey($handling->id)->lockForUpdate()->firstOrFail();

            if ($expectedVersion !== $locked->version) {
                throw CodedConflict::because(self::HANDLING_CHANGED, 'expected_version', 'El manejo del grupo cambió mientras lo editaba. Recárguelo e intente de nuevo.');
            }

            $fromMode = $locked->mode;
            $changesMode = $mode !== $fromMode;

            if ($changesMode && ($reason = self::lockedReason($locked)) !== null) {
                throw CodedUnprocessable::because(self::HANDLING_LOCKED, 'mode', $reason);
            }

            $name = null;

            if ($mode === ReceptionGroupHandling::MODE_GROUPED) {
                $name = trim((string) ($groupedName ?? ($changesMode ? '' : $locked->grouped_name)));

                if ($name === '') {
                    throw CodedUnprocessable::because(self::NAME_REQUIRED, 'grouped_name', 'Escriba el nombre del residuo agrupado.', [
                        'proposed_name' => ReceivedLotProvisioner::proposedName($locked->group),
                    ]);
                }

                $name = mb_substr($name, 0, 150);
            }

            $fromName = $locked->grouped_name;

            // B7: sin cambios, ni auditoría ni versión nueva.
            if (! $changesMode && $name === $fromName) {
                return $locked;
            }

            $locked->forceFill([
                'mode' => $mode,
                'grouped_name' => $name,
                'chosen_by' => $actor->id,
                'chosen_at' => now(),
                'version' => $locked->version + 1,
            ])->save();

            if ($changesMode) {
                ReceivedLotProvisioner::rebuildLots($locked, $actor);
            }

            SecurityEventLogger::log($context, 'RECEPTION_GROUP_HANDLING_CHANGED', 'SUCCESS', 'Manejo del grupo recibido actualizado.', $actor, [
                'reception_group_handling_id' => $locked->id,
                'unload_reception_group_id' => $locked->unload_reception_group_id,
                'from_mode' => $fromMode,
                'to_mode' => $mode,
                'renamed' => $name !== $fromName,
                'from_name' => $fromName,
                'to_name' => $name,
                'version' => $locked->version,
                'acting_organization_id' => $actor->tenant_organization_id,
            ]);

            return $locked->fresh();
        });
    }

    /**
     * FR-003: por qué no se puede cambiar el modo (algún lote del grupo con
     * entradas de tratamiento —también de uno anulado, que conserva sus
     * filas—, cierres de saldo, compromisos de certificado o, desde la spec
     * 027, almacenamiento), o null.
     */
    public static function lockedReason(ReceptionGroupHandling $handling): ?string
    {
        $lots = DB::table('received_lots')->where('reception_group_handling_id', $handling->id)->select('id');

        return match (true) {
            DB::table('waste_treatment_execution_inputs')->whereIn('received_lot_id', $lots)->exists() => 'El grupo ya tiene tratamientos registrados; ya no se puede cambiar entre Agrupado y Por residuo.',
            DB::table('waste_treatment_balance_closures')->whereIn('received_lot_id', $lots)->exists() => 'El grupo ya tiene saldo cerrado; ya no se puede cambiar entre Agrupado y Por residuo.',
            DB::table('certificate_lot_commitments')->whereIn('received_lot_id', $lots)->exists() => 'El grupo ya tiene kilos certificados; ya no se puede cambiar entre Agrupado y Por residuo.',
            // Spec 027 (FR-020, Clarification 17): el almacenamiento también cuenta como movimiento.
            DB::table('storage_movements')->whereIn('received_lot_id', $lots)->exists()
                || DB::table('storage_placements')->whereIn('received_lot_id', $lots)->where('quantity_kg', '>', 0)->exists() => 'El grupo tiene residuos en el almacenamiento; ya no se puede cambiar entre Agrupado y Por residuo.',
            default => null,
        };
    }
}
