<?php

namespace App\Services\Quantities;

use App\Exceptions\CodedUnprocessable;
use App\Models\User;
use App\Models\WasteQuantityEvent;
use App\Models\WasteServiceRequestItem;
use App\Services\SecurityEventLogger;
use Illuminate\Support\Facades\DB;

/**
 * Spec 028 (T014; contracts §5; FR-024; Clarification 14; US7-7, US7-8):
 * corrección a mano de una cantidad anterior a la distribución, con motivo.
 * Queda en el resumen y en el historial (origen MANUAL); no cambia
 * manifiestos, grupos ni distribuciones. Un recálculo posterior de su
 * proceso la sobrescribe (y lo registra).
 *
 * Orden de respuestas (el controlador ya validó campos, permiso y
 * visibilidad): distribuida, tratada o certificada → 422
 * `STAGE_NOT_CORRECTABLE` (con el proceso que la cambia); sin motivo → 422
 * `REASON_REQUIRED`; sin ser el Administrador responsable de la etapa ni
 * staff → 403.
 */
final class WasteQuantityCorrection
{
    public const STAGE_NOT_CORRECTABLE = 'STAGE_NOT_CORRECTABLE';

    public const REASON_REQUIRED = 'REASON_REQUIRED';

    private const PROCESS_OF = [
        WasteQuantityEvent::STAGE_DISTRIBUTED => 'la distribución de pesos (anúlela y confírmela de nuevo)',
        WasteQuantityEvent::STAGE_TREATED => 'los tratamientos',
        WasteQuantityEvent::STAGE_CERTIFIED => 'la emisión o la revocación del certificado',
    ];

    /**
     * @param  array{ip?: string|null, user_agent?: string|null}  $context
     */
    public static function correct(WasteServiceRequestItem $item, User $actor, string $stage, string $valueKg, ?string $reason, array $context = []): WasteServiceRequestItem
    {
        $reason = self::assertCorrectable($stage, $reason);

        abort_unless(
            in_array($stage, WasteQuantityAccess::correctableStages($actor, $item->serviceRequest, $item), true),
            403, 'Solo el Administrador de la organización responsable de esa etapa (o el personal de EcoLink) la corrige.',
        );

        return self::apply($item, $actor, $stage, $valueKg, $reason, $context);
    }

    /**
     * Clarification 21: la cargada desde la parada de recolección del
     * recorrido; quién puede (ADMINISTRADOR de la organización del recorrido
     * o staff) y que el ítem sea de la parada lo valida el controlador.
     *
     * @param  array{ip?: string|null, user_agent?: string|null}  $context
     */
    public static function correctLoadedFromRoute(WasteServiceRequestItem $item, User $actor, string $valueKg, ?string $reason, int $transportRouteId, array $context = []): WasteServiceRequestItem
    {
        $reason = self::assertCorrectable(WasteQuantityEvent::STAGE_LOADED, $reason);

        return self::apply($item, $actor, WasteQuantityEvent::STAGE_LOADED, $valueKg, $reason, $context, ['transport_route_id' => $transportRouteId]);
    }

    /** `STAGE_NOT_CORRECTABLE` y `REASON_REQUIRED`; devuelve el motivo limpio. */
    private static function assertCorrectable(string $stage, ?string $reason): string
    {
        if (! in_array($stage, WasteQuantityAccess::CORRECTABLE, true)) {
            throw CodedUnprocessable::because(self::STAGE_NOT_CORRECTABLE, 'stage', 'Esta cantidad no se corrige a mano: la cambia '.(self::PROCESS_OF[$stage] ?? 'su proceso').'.', ['process' => $stage]);
        }

        $reason = trim((string) $reason);

        if ($reason === '') {
            throw CodedUnprocessable::because(self::REASON_REQUIRED, 'reason', 'Escriba el motivo de la corrección.');
        }

        return mb_substr($reason, 0, 1000);
    }

    /**
     * @param  array{ip?: string|null, user_agent?: string|null}  $context
     * @param  array<string, mixed>  $extra
     */
    private static function apply(WasteServiceRequestItem $item, User $actor, string $stage, string $valueKg, string $reason, array $context, array $extra = []): WasteServiceRequestItem
    {
        return DB::transaction(function () use ($item, $actor, $stage, $valueKg, $reason, $context, $extra) {
            $changed = WasteQuantityLedger::correct($item->id, $stage, $valueKg, $reason, $actor);

            // Code-review 2: corregir al mismo valor no registra nada.
            if (! $changed) {
                return $item->fresh();
            }

            // El motivo no va a la auditoría (puede traer datos personales; como las specs 019 y 021).
            SecurityEventLogger::log($context, 'WASTE_QUANTITY_CORRECTED', 'SUCCESS', 'Cantidad de un residuo corregida a mano.', $actor, [
                'waste_service_request_item_id' => $item->id,
                'stage' => $stage,
                'value_kg' => bcadd($valueKg, '0', 3),
                ...$extra,
                'acting_organization_id' => $actor->tenant_organization_id,
            ]);

            return $item->fresh();
        });
    }
}
