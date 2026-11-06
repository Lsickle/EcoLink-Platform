<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Services\LinkedOrganizationsQuery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Spec 007 -- Menú de vínculos comerciales por rol organizacional.
 *
 * `GET /api/admin/linked-organizations?counterparty=gestores|generadores|subgestores`:
 * vínculos de la organización del actor desde una perspectiva. La lógica de
 * fuentes, aislamiento y `can_revoke` vive en {@see LinkedOrganizationsQuery}.
 *
 * El personal de EcoLink recibe 403 (research R7): ellos siguen con las tres
 * listas completas (FR-019). Sin fuentes aplicables (sin rol o sin permiso)
 * la respuesta es 200 con la lista vacía, no 403 (contracts/api.md).
 *
 * Registrar y revocar se hacen con los tres endpoints de relaciones
 * existentes, que no cambian (R2, FR-016, FR-020).
 */
class LinkedOrganizationController extends Controller
{
    public function index(Request $request, LinkedOrganizationsQuery $query): JsonResponse
    {
        $actor = $request->user();
        abort_if($actor->isPlatformStaff(), 403, 'El personal de EcoLink consulta los vínculos desde las listas completas.');

        $data = $request->validate([
            'counterparty' => ['required', 'string', Rule::in(LinkedOrganizationsQuery::COUNTERPARTIES)],
            'active_only' => ['sometimes', 'boolean'],
            'per_page' => ['sometimes', 'integer', 'min:1'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);

        $perPage = min((int) ($data['per_page'] ?? LinkedOrganizationsQuery::DEFAULT_PER_PAGE), LinkedOrganizationsQuery::MAX_PER_PAGE);

        return response()->json(
            $query->paginate($actor, $data['counterparty'], $request->boolean('active_only'), $perPage),
        );
    }
}
