<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Concerns\LogsSecurityEvents;
use App\Http\Controllers\Controller;
use App\Models\Waste;
use App\Models\WasteTreatmentApproval;
use App\Services\PreapprovedCatalogPresenter;
use App\Services\PreapprovedSourceApplier;
use App\Services\PreapprovedVisibilityService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Tarjeta "Residuo Preaprobado" del asistente de declaración (spec 004, US2,
 * research D4/D7, contracts/api.md):
 *
 * - `GET wastes/{waste}/preapproved-catalog`: catálogo de preaprobados
 *   VISIBLES para la organización dueña del residuo (FR-001..FR-004, FR-006).
 *   Va con alcance de residuo para no aceptar un `organization_id` del
 *   cliente (riesgo de IDOR, D7).
 * - `POST wastes/{waste}/preapproved-source`: aplica un preaprobado al
 *   Borrador (copia en el servidor, clasificación fija, FR-007/FR-008).
 * - `DELETE wastes/{waste}/preapproved-source`: vuelve a "Residuo Nuevo"
 *   (FR-015).
 *
 * Los tres solo operan sobre un Borrador (422 si no) y exigen `update` sobre
 * el residuo (`WastePolicy::update()`).
 */
class WastePreapprovedSourceController extends Controller
{
    use LogsSecurityEvents;

    private const MAX_PER_PAGE = 50;

    public function catalog(Request $request, Waste $waste, PreapprovedVisibilityService $visibility, PreapprovedCatalogPresenter $presenter): JsonResponse
    {
        Gate::authorize('update', $waste);
        $this->assertDraft($waste);

        // Hallazgo B4 (especialista-seguridad, 2026-11-04).
        $search = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
        ])['search'] ?? null;
        $perPage = max(1, min($request->integer('per_page', 15), self::MAX_PER_PAGE));

        $approvals = $visibility->visibleApprovalsQuery($waste->organization_id)
            ->where('waste_id', '!=', $waste->id)
            // /code-review punto 10: `%`, `_` y `\` del texto son literales
            // (`\` es el escape por defecto de LIKE en PostgreSQL).
            ->when($search, fn ($query) => $query->whereHas('waste', fn ($query) => $query->where('name', 'ILIKE', '%'.addcslashes($search, '\\%_').'%')))
            ->with(PreapprovedCatalogPresenter::RELATIONS)
            ->orderBy(Waste::query()->select('name')->whereColumn('wastes.id', 'waste_treatment_approvals.waste_id'))
            ->orderBy('id')
            ->paginate($perPage);

        // Proyección explícita (D7, hallazgo A1): sin precios, notas internas,
        // restricciones ni archivos del Gestor -- solo `has_sds`.
        return response()->json([
            // Spec 006 US8 (T029c): el Generador ve al Subgestor, no al Gestor.
            'data' => $presenter->present($approvals->getCollection(), PreapprovedCatalogPresenter::generatorViewerOrganizationId($request->user(), $waste)),
            'current_page' => $approvals->currentPage(),
            'last_page' => $approvals->lastPage(),
            'total' => $approvals->total(),
            'per_page' => $approvals->perPage(),
        ]);
    }

    /**
     * Mismo doble requisito que `usePreapprovedMatch()`: `update` sobre el
     * residuo + `treatment_approvals.create` (al declarar se creará la
     * solicitud de evaluación heredada). FR-005: si la evaluación no existe
     * o no es visible para la organización dueña, el mismo 404 en ambos
     * casos.
     */
    public function store(Request $request, Waste $waste, PreapprovedVisibilityService $visibility, PreapprovedSourceApplier $applier): JsonResponse
    {
        Gate::authorize('update', $waste);
        abort_unless($request->user()->hasPermission('treatment_approvals.create'), 403, 'No tiene permiso para solicitar evaluaciones de tratamiento.');

        $data = $request->validate([
            'treatment_approval_id' => ['required', 'integer', 'min:1'],
        ]);

        $this->assertDraft($waste);

        $source = $visibility->visibleApprovalsQuery($waste->organization_id)
            ->whereKey($data['treatment_approval_id'])
            ->where('waste_id', '!=', $waste->id)
            ->first();

        if ($source === null) {
            // Hallazgo B5: el intento queda auditado (mismo registro para no
            // visible e inexistente; la respuesta tampoco los distingue).
            $this->logSecurityEvent(
                $request, 'WASTE_PREAPPROVED_ACCESS_DENIED', 'FAILURE',
                "Intento de usar como origen la evaluación '{$data['treatment_approval_id']}', inexistente o no visible para la organización del residuo '{$waste->name}'.", $request->user(),
                ['waste_id' => $waste->id, 'organization_id' => $waste->organization_id, 'treatment_approval_id' => (int) $data['treatment_approval_id']],
            );

            throw (new ModelNotFoundException)->setModel(WasteTreatmentApproval::class, [$data['treatment_approval_id']]);
        }

        $applier->apply($waste, $source, $request->user());

        return response()->json(['waste' => $this->wastePayload($waste, $request)]);
    }

    public function destroy(Request $request, Waste $waste, PreapprovedSourceApplier $applier): JsonResponse
    {
        Gate::authorize('update', $waste);
        $this->assertDraft($waste);

        $removed = $applier->clear($waste, $request->user());

        // `removed_classification`: corrientes/UN privados del Gestor que se
        // retiraron al quitar el origen (/code-review punto 1).
        return response()->json(['waste' => $this->wastePayload($waste, $request), 'removed_classification' => $removed]);
    }

    private function assertDraft(Waste $waste): void
    {
        if ($waste->status !== Waste::STATUS_DRAFT) {
            throw ValidationException::withMessages([
                'status' => ['Solo se puede usar un residuo preaprobado como origen de un residuo en Borrador.'],
            ]);
        }
    }

    /** Residuo con clasificación, SDS y origen (contracts/api.md, POST/DELETE). */
    private function wastePayload(Waste $waste, Request $request): Waste
    {
        $fresh = $waste->fresh([
            'wasteCategory',
            'physicalState',
            'measurementUnit',
            'generationFrequency',
            'wasteStreamAssignments.wasteStream',
            'wasteUnCodes.unCode',
            'wasteHazardCharacteristics.hazardCharacteristic',
            'wasteDangerCharacteristic:code,name',
        ]);

        $fresh->setAttribute('preapproved_source', $fresh->preapprovedSourceSummary($request->user()));
        $fresh->setAttribute('sds_file', $fresh->activeSdsSummary());

        return $fresh;
    }
}
