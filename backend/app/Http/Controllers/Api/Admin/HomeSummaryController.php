<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Services\HomeSummary\HomeSummaryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Spec 017 (T003, contracts/api.md): `GET /api/admin/home-summary`, resumen
 * de pendientes de Inicio del usuario autenticado. Cualquier usuario con
 * sesión: la respuesta solo trae las tarjetas que le aplican.
 */
class HomeSummaryController extends Controller
{
    /**
     * Aclaraciones 19 y 21: sirve la caché de 5 minutos del usuario;
     * `refresh=1` recalcula y la reescribe (limitado a 10/min por usuario).
     */
    public function __invoke(Request $request, HomeSummaryService $service): JsonResponse
    {
        $request->validate(['refresh' => ['sometimes', 'boolean']]);

        return response()->json($service->cachedSummary($request->user(), $request->boolean('refresh')));
    }
}
