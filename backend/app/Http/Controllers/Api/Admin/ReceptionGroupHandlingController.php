<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Resources\ReceptionGroupHandlingResource;
use App\Models\ReceptionGroupHandling;
use App\Services\ReceivedLots\ReceptionGroupHandlingService;
use App\Services\SecurityEventLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Spec 028 (T007; contracts §1; FR-001 a FR-003, FR-016, US1-4): el gestor
 * receptor elige Agrupado o Por residuo para un grupo cerrado y nombra el
 * agrupado.
 *
 * Orden de respuestas (como la spec 025): sin `treatments.executions.manage`
 * → 403 antes de buscar; inexistente o de otra organización → el mismo 404;
 * el staff de EcoLink o un usuario del gestor sin rol Operaciones ni
 * Administrador → 403; validación → 422 por campo; después el servicio.
 */
class ReceptionGroupHandlingController extends Controller
{
    public const NOT_FOUND_MESSAGE = 'El grupo recibido no existe.';

    public function update(Request $request, string $handling): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor->hasPermission('treatments.executions.manage'), 403, 'No tiene permiso para cambiar el manejo de los residuos recibidos.');

        $found = ctype_digit($handling) && strlen($handling) <= 18 ? ReceptionGroupHandling::query()->find((int) $handling) : null;
        abort_if($found === null || (! $actor->isPlatformStaff() && $actor->tenant_organization_id !== $found->gestor_organization_id), 404, self::NOT_FOUND_MESSAGE);
        abort_unless(ReceptionGroupHandlingResource::mayChange($actor, $found), 403, 'Solo Operaciones o el Administrador del gestor receptor eligen cómo se maneja el grupo.');

        $data = $request->validate([
            'expected_version' => ['required', 'integer', 'min:1'],
            'mode' => ['required', 'string', Rule::in(ReceptionGroupHandling::MODES)],
            'grouped_name' => ['sometimes', 'nullable', 'string', 'max:150'],
        ]);

        $updated = ReceptionGroupHandlingService::update(
            $found, $actor, (int) $data['expected_version'], (string) $data['mode'], $data['grouped_name'] ?? null,
            SecurityEventLogger::contextFromRequest($request),
        );

        return response()->json(['data' => ReceptionGroupHandlingResource::present($updated, $actor)]);
    }
}
