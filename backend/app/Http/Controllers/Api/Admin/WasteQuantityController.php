<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\ReceivedLot;
use App\Models\User;
use App\Models\WasteQuantityEvent;
use App\Models\WasteServiceRequestItem;
use App\Policies\WasteTreatmentExecutionPolicy;
use App\Services\Quantities\WasteQuantityAccess;
use App\Services\Quantities\WasteQuantityCorrection;
use App\Services\SecurityEventLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Spec 028 (T014; contracts §5; FR-019, FR-023 a FR-025): historial del
 * resumen de cantidades de un residuo de solicitud y de un lote recibido, y
 * corrección a mano.
 *
 * Orden de respuestas: sin el permiso del endpoint → 403 antes de buscar;
 * inexistente o que el actor no ve → el mismo 404; validación → 422 por
 * campo; después el servicio. El nombre de quien hizo cada cambio solo se
 * muestra a su propia organización y al staff.
 */
class WasteQuantityController extends Controller
{
    public const NOT_FOUND_MESSAGE = 'El residuo no existe.';

    /** `GET service-request-items/{item}/quantity-history`. */
    public function itemHistory(Request $request, string $item): JsonResponse
    {
        $actor = $request->user();
        [$found, $stages] = $this->visibleItem($actor, $item);

        $events = WasteQuantityEvent::query()
            ->where('subject_type', WasteQuantityEvent::SUBJECT_REQUEST_ITEM)
            ->where('subject_id', $found->id)
            ->whereIn('stage', $stages)
            ->with(['user:id,username,person_id,tenant_organization_id', 'user.person:id,full_name'])
            ->orderBy('created_at')->orderBy('id')
            ->get();

        return response()->json(['data' => self::present($events, $actor)]);
    }

    /** `GET received-lots/{uuid}/quantity-history`: gestor dueño y staff. */
    public function lotHistory(Request $request, string $lot): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor->hasPermission(WasteTreatmentExecutionPolicy::READ_PERMISSION), 403, 'No tiene permiso para consultar los residuos recibidos.');

        $found = Str::isUuid($lot) ? ReceivedLot::query()->where('uuid', $lot)->first() : null;
        abort_if($found === null || (! $actor->isPlatformStaff() && $actor->tenant_organization_id !== $found->gestor_organization_id), 404, ReceivedLot::NOT_FOUND_MESSAGE);

        $events = WasteQuantityEvent::query()
            ->where('subject_type', WasteQuantityEvent::SUBJECT_RECEIVED_LOT)
            ->where('subject_id', $found->id)
            ->with(['user:id,username,person_id,tenant_organization_id', 'user.person:id,full_name'])
            ->orderBy('created_at')->orderBy('id')
            ->get();

        return response()->json(['data' => self::present($events, $actor)]);
    }

    /** `POST service-request-items/{item}/quantity-corrections`. */
    public function correct(Request $request, string $item): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor->hasPermission(WasteQuantityAccess::PERMISSION), 403, 'No tiene permiso para corregir cantidades.');
        [$found] = $this->visibleItem($actor, $item);

        $data = $request->validate([
            'stage' => ['required', 'string', Rule::in(WasteQuantityAccess::ITEM_STAGES)],
            'value_kg' => ['required', 'numeric', 'decimal:0,3', 'min:0', 'max:999999999.999'],
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        $updated = WasteQuantityCorrection::correct($found, $actor, (string) $data['stage'], (string) $data['value_kg'], $data['reason'] ?? null, SecurityEventLogger::contextFromRequest($request));

        return response()->json(['data' => [
            'id' => $updated->id,
            ...self::itemQuantities($actor, $updated),
        ]]);
    }

    /**
     * Contracts §5: `quantities` (solo las etapas visibles) y `can_correct`.
     *
     * `$access` = la entrada del ítem de `WasteQuantityAccess::forItems()`
     * (code-review 5: calculada una vez para todos los ítems del detalle).
     *
     * @param  array{visible: list<string>, correctable: list<string>}|null  $access
     * @return array{quantities: array<string, ?string>, can_correct: list<string>}
     */
    public static function itemQuantities(User $actor, WasteServiceRequestItem $item, ?array $access = null): array
    {
        $access ??= WasteQuantityAccess::forItems($actor, $item->serviceRequest, [$item])[$item->id];
        $stages = $access['visible'];
        $quantities = [];

        foreach ($stages as $stage) {
            $column = WasteQuantityEvent::STAGE_COLUMNS[$stage];
            $raw = $item->getRawOriginal($column);
            $quantities[$column] = $raw === null ? null : bcadd((string) $raw, '0', 3);
        }

        return ['quantities' => $quantities, 'can_correct' => $access['correctable']];
    }

    /**
     * @return array{0: WasteServiceRequestItem, 1: list<string>}
     */
    private function visibleItem(User $actor, string $item): array
    {
        $found = ctype_digit($item) && strlen($item) <= 18 ? WasteServiceRequestItem::query()->with('serviceRequest')->find((int) $item) : null;
        $stages = $found === null || $found->serviceRequest === null ? [] : WasteQuantityAccess::visibleStages($actor, $found->serviceRequest, $found);
        abort_if($stages === [], 404, self::NOT_FOUND_MESSAGE);

        return [$found, $stages];
    }

    /**
     * @param  Collection<int, WasteQuantityEvent>  $events
     * @return list<array<string, mixed>>
     */
    public static function present(Collection $events, User $actor): array
    {
        return $events->map(fn (WasteQuantityEvent $event) => [
            ...self::userFields($event, $actor),
            'stage' => $event->stage,
            'old_kg' => $event->old_kg,
            'new_kg' => $event->new_kg,
            'source' => $event->source,
            'reason' => $event->reason,
            'created_at' => $event->created_at?->toIso8601ZuluString(),
        ])->map(fn (array $row) => [
            'stage' => $row['stage'], 'old_kg' => $row['old_kg'], 'new_kg' => $row['new_kg'], 'source' => $row['source'],
            'reason' => $row['reason'], 'user' => $row['user'], 'user_hidden' => $row['user_hidden'], 'created_at' => $row['created_at'],
        ])->values()->all();
    }

    /**
     * `user` = quién lo hizo (su organización y el staff lo ven); `null` con
     * `user_hidden = false` es el sistema o la carga inicial; `user_hidden =
     * true`, alguien de otra organización.
     *
     * @return array{user: ?array{name: string}, user_hidden: bool}
     */
    private static function userFields(WasteQuantityEvent $event, User $actor): array
    {
        if ($event->user === null) {
            return ['user' => null, 'user_hidden' => $event->user_id !== null];
        }

        $visible = $actor->isPlatformStaff() || $event->user->tenant_organization_id === $actor->tenant_organization_id;

        return [
            'user' => $visible ? ['name' => $event->user->person?->full_name ?? $event->user->username] : null,
            'user_hidden' => ! $visible,
        ];
    }
}
