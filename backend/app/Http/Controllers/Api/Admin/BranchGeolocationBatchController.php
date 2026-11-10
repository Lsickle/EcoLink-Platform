<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Concerns\LogsSecurityEvents;
use App\Http\Controllers\Controller;
use App\Jobs\SuggestBranchLocationsJob;
use App\Models\BranchGeolocationBatch;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Spec 012b (FR-005, US6-1, P10, contracts "Lote de sugerencias"): lanzar,
 * seguir y cancelar el lote de sugerencias de ubicación.
 *
 *   - staff de EcoLink: todas las organizaciones (`organization_id` null) o una;
 *   - ADMINISTRADOR (`branches.update`): solo la suya; un `organization_id`
 *     ajeno es 422. La organización que programa no lanza lotes sobre sedes
 *     de sus clientes: las confirma una a una (P10);
 *   - un solo lote activo por alcance (índice único parcial, 409).
 */
class BranchGeolocationBatchController extends Controller
{
    use LogsSecurityEvents;

    public function store(Request $request): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor->isPlatformStaff() || $actor->hasPermission('branches.update'), 403, 'No tiene permiso para sugerir ubicaciones en lote.');

        $data = $request->validate([
            'organization_id' => ['sometimes', 'nullable', 'integer', 'exists:organizations,id'],
            'include_not_found' => ['sometimes', 'boolean'],
        ]);

        $organizationId = $actor->isPlatformStaff() ? ($data['organization_id'] ?? null) : $actor->tenant_organization_id;

        if (! $actor->isPlatformStaff() && isset($data['organization_id']) && (int) $data['organization_id'] !== (int) $actor->tenant_organization_id) {
            throw ValidationException::withMessages(['organization_id' => ['Solo puede sugerir ubicaciones para las sedes de su organización.']]);
        }

        abort_if(! $actor->isPlatformStaff() && $organizationId === null, 403, 'No tiene una organización asignada.');

        $includeNotFound = (bool) ($data['include_not_found'] ?? false);

        if (($active = $this->activeBatch($organizationId)) !== null) {
            return response()->json(['message' => 'Ya hay un lote de sugerencias en curso para este alcance.', 'data' => $active->present()], 409);
        }

        $total = BranchGeolocationBatch::targetBranches($organizationId, $includeNotFound)->count();

        if ($total === 0) {
            throw ValidationException::withMessages(['organization_id' => ['No hay sedes sin ubicación para sugerir.']]);
        }

        try {
            $batch = BranchGeolocationBatch::query()->create([
                'organization_id' => $organizationId,
                'include_not_found' => $includeNotFound,
                'total' => $total,
                'requested_by' => $actor->id,
            ]);
        } catch (UniqueConstraintViolationException) {
            return response()->json(['message' => 'Ya hay un lote de sugerencias en curso para este alcance.', 'data' => $this->activeBatch($organizationId)?->present()], 409);
        }

        $this->logSecurityEvent($request, 'BRANCH_LOCATION_BATCH_STARTED', 'SUCCESS', 'Lote de sugerencias de ubicación iniciado.', $actor, [
            'batch_id' => $batch->id, 'organization_id' => $organizationId, 'total' => $total,
        ]);

        SuggestBranchLocationsJob::dispatch($batch->id);

        return response()->json(['data' => $batch->fresh()->present()], 202);
    }

    /**
     * Hallazgo web 2026-11-10: lote ACTIVO del alcance del actor (o null),
     * con el mismo progreso que el `POST`, para retomar el seguimiento al
     * recargar la página. Mismo permiso y alcance que `store`: staff con
     * `organization_id` opcional (ausente = el lote global); ADMINISTRADOR
     * (`branches.update`) solo el de su organización (ajeno: 422).
     */
    public function active(Request $request): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor->isPlatformStaff() || $actor->hasPermission('branches.update'), 403, 'No tiene permiso para sugerir ubicaciones en lote.');

        $data = $request->validate(['organization_id' => ['sometimes', 'nullable', 'integer']]);

        if (! $actor->isPlatformStaff() && isset($data['organization_id']) && (int) $data['organization_id'] !== (int) $actor->tenant_organization_id) {
            throw ValidationException::withMessages(['organization_id' => ['Solo puede consultar los lotes de su organización.']]);
        }

        $organizationId = $actor->isPlatformStaff() ? ($data['organization_id'] ?? null) : $actor->tenant_organization_id;
        abort_if(! $actor->isPlatformStaff() && $organizationId === null, 403, 'No tiene una organización asignada.');

        return response()->json(['data' => $this->activeBatch($organizationId === null ? null : (int) $organizationId)?->present()]);
    }

    public function show(Request $request, BranchGeolocationBatch $batch): JsonResponse
    {
        $this->authorizeBatch($request->user(), $batch);

        return response()->json(['data' => $batch->present()]);
    }

    public function cancel(Request $request, BranchGeolocationBatch $batch): JsonResponse
    {
        $this->authorizeBatch($request->user(), $batch);

        if ($batch->isActive()) {
            $batch->forceFill(['status' => BranchGeolocationBatch::CANCELLED, 'finished_at' => now(), 'message' => 'Cancelado por el usuario.'])->save();
        }

        return response()->json(['data' => $batch->fresh()->present()]);
    }

    /** Mismo permiso que el que lo lanzó: staff, o `branches.update` de esa organización. 404 si no (no se revela). */
    private function authorizeBatch(User $actor, BranchGeolocationBatch $batch): void
    {
        $allowed = $actor->isPlatformStaff()
            || ($actor->hasPermission('branches.update') && $batch->organization_id !== null && (int) $batch->organization_id === (int) $actor->tenant_organization_id);

        abort_unless($allowed, 404);
    }

    private function activeBatch(?int $organizationId): ?BranchGeolocationBatch
    {
        return BranchGeolocationBatch::query()
            ->when($organizationId === null, fn ($query) => $query->whereNull('organization_id'), fn ($query) => $query->where('organization_id', $organizationId))
            ->whereIn('status', BranchGeolocationBatch::ACTIVE_STATUSES)
            ->first();
    }
}
