<?php

namespace App\Http\Controllers\Api\Admin;

use App\Exceptions\CodedUnprocessable;
use App\Http\Controllers\Controller;
use App\Models\TransportRoute;
use App\Models\TransportRouteStop;
use App\Models\TransportScheduleItem;
use App\Models\User;
use App\Models\WasteQuantityEvent;
use App\Models\WasteServiceRequestItem;
use App\Policies\CollectionRoutePolicy;
use App\Services\Quantities\WasteQuantityAccess;
use App\Services\Quantities\WasteQuantityCorrection;
use App\Services\SecurityEventLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Spec 028 (Clarification 21; contracts §5; FR-024): el transportador
 * corrige la cargada de los residuos que recogió desde la parada de
 * recolección de su recorrido (specs 012 y 014), donde ya los ve, y lee el
 * historial de esa etapa. No expone nada más de la solicitud.
 *
 * Orden de respuestas: quien no ve el recorrido → 403 "No tiene acceso a
 * este recorrido." (como el resto de `collection-routes`); quien lo ve pero no
 * es de la organización del recorrido (ni staff) → 403; la parada no es de
 * recolección o el residuo no es de su programación → 404; para corregir,
 * además `waste_quantities.correct` y el rol ADMINISTRADOR (o staff) → 403;
 * la parada no está Recogida (o Descargada) → 422 `STOP_NOT_COLLECTED` (B4);
 * validación → 422 por campo; motivo vacío → 422 `REASON_REQUIRED`.
 */
class CollectionStopQuantityController extends Controller
{
    /** B4: la cargada se corrige solo en una parada Recogida (o Descargada). */
    public const CORRECTABLE_STOP_STATUSES = [TransportRouteStop::STATUS_COLLECTED, TransportRouteStop::STATUS_UNLOADED];

    public const STOP_NOT_COLLECTED = 'STOP_NOT_COLLECTED';

    public function __construct(private readonly CollectionRoutePolicy $policy) {}

    /** `GET collection-routes/{route}/stops/{stop}/items/{scheduleItem}/loaded-history`. */
    public function loadedHistory(Request $request, TransportRoute $route, TransportRouteStop $stop, string $scheduleItem): JsonResponse
    {
        $actor = $request->user();
        $item = $this->carriedItem($actor, $route, $stop, $scheduleItem);

        $events = WasteQuantityEvent::query()
            ->where('subject_type', WasteQuantityEvent::SUBJECT_REQUEST_ITEM)
            ->where('subject_id', $item->id)
            ->where('stage', WasteQuantityEvent::STAGE_LOADED)
            ->with(['user:id,username,person_id,tenant_organization_id', 'user.person:id,full_name'])
            ->orderBy('created_at')->orderBy('id')
            ->get();

        return response()->json(['data' => WasteQuantityController::present($events, $actor)]);
    }

    /** `POST collection-routes/{route}/stops/{stop}/items/{scheduleItem}/loaded-correction`. */
    public function correctLoaded(Request $request, TransportRoute $route, TransportRouteStop $stop, string $scheduleItem): JsonResponse
    {
        $actor = $request->user();
        $item = $this->carriedItem($actor, $route, $stop, $scheduleItem);

        abort_unless(self::mayCorrectLoaded($actor, $route), 403, 'Solo el Administrador del transportador (o el personal de EcoLink) corrige la cantidad cargada.');

        if (! in_array($stop->execution_status, self::CORRECTABLE_STOP_STATUSES, true)) {
            throw CodedUnprocessable::because(self::STOP_NOT_COLLECTED, 'stop', 'La cantidad cargada se corrige cuando la recolección ya está Recogida.');
        }

        $data = $request->validate([
            'value_kg' => ['required', 'numeric', 'decimal:0,3', 'min:0', 'max:999999999.999'],
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        $updated = WasteQuantityCorrection::correctLoadedFromRoute($item, $actor, (string) $data['value_kg'], $data['reason'] ?? null, $route->id, SecurityEventLogger::contextFromRequest($request));
        $loaded = $updated->getRawOriginal('loaded_kg');

        return response()->json(['data' => [
            'transport_schedule_item_id' => (int) $scheduleItem,
            'loaded_kg' => $loaded === null ? null : bcadd((string) $loaded, '0', 3),
        ]]);
    }

    /**
     * Quién corrige la cargada en el recorrido: el ADMINISTRADOR de su
     * organización con `waste_quantities.correct`, o el staff con el permiso.
     */
    public static function mayCorrectLoaded(?User $actor, TransportRoute $route): bool
    {
        return $actor !== null
            && $actor->hasPermission(WasteQuantityAccess::PERMISSION)
            && ($actor->isPlatformStaff() || ($actor->tenant_organization_id === $route->organization_id && $actor->hasRole('ADMINISTRADOR')));
    }

    /** El residuo de solicitud de un ítem programado de la parada de recolección del recorrido del actor. */
    private function carriedItem(User $actor, TransportRoute $route, TransportRouteStop $stop, string $scheduleItem): WasteServiceRequestItem
    {
        // La parada debe pertenecer al recorrido de la URL: sin esto, un transportador con acceso a su
        // propio recorrido podría usar una parada de otro recorrido (IDOR, revisión de seguridad 028).
        abort_unless((int) $stop->transport_route_id === (int) $route->id, 404, 'El residuo no existe en esta parada.');
        abort_unless($this->policy->view($actor, $route), 403, 'No tiene acceso a este recorrido.');
        abort_unless($actor->isPlatformStaff() || $actor->tenant_organization_id === $route->organization_id, 403, 'No tiene permiso para esta acción.');
        abort_unless($stop->isPickup() && $stop->transport_schedule_id !== null && ctype_digit($scheduleItem) && strlen($scheduleItem) <= 18, 404, 'El residuo no existe en esta parada.');

        $tsi = TransportScheduleItem::query()
            ->whereKey((int) $scheduleItem)
            ->where('transport_schedule_id', $stop->transport_schedule_id)
            ->where('is_active', true)
            ->first();
        abort_if($tsi === null, 404, 'El residuo no existe en esta parada.');

        return WasteServiceRequestItem::query()->findOrFail($tsi->waste_service_request_item_id);
    }
}
