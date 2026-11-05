<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Concerns\LogsSecurityEvents;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\BranchWasteExclusion;
use App\Models\Waste;
use App\Models\WasteType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Pestaña "Residuos" del detalle de la sede (spec 005, US1, contracts/api.md).
 *
 * Modelo por exclusión (research R1): un residuo aplica en todas las sedes de
 * su organización salvo donde tenga fila en `branch_waste_exclusions`
 * (FR-001). Excluir inserta la fila y volver a incluir la borra; ambas
 * operaciones son idempotentes y solo auditan cuando cambian algo (FR-010).
 *
 * Autorización (research R2): sin permiso propio. Ver la pestaña exige
 * `BranchPolicy::view` (`branches.read`) y modificarla `BranchPolicy::update`
 * (`branches.update`); ambas pasan por `Branch::isAccessibleBy()`, que deja
 * pasar al personal de EcoLink y acota al resto a su propia organización
 * (FR-007, FR-008, FR-009).
 */
class BranchWasteController extends Controller
{
    use LogsSecurityEvents;

    /**
     * FR-006/FR-008: todos los residuos de Generador de la organización de la
     * sede, en cualquier estado, con su estado en ESTA sede. Una sola
     * consulta con LEFT JOIN sobre las exclusiones (plan, Performance Goals).
     */
    public function index(Request $request, Branch $branch): JsonResponse
    {
        Gate::authorize('view', $branch);
        // Decisión del usuario 2026-11-05 (T028 B3): listar residuos exige
        // también `wastes.read`; `branches.read` solo no basta.
        abort_unless($request->user()->hasPermission('wastes.read'), 403, 'No tiene permiso para consultar residuos.');

        // T028 B1: un `search[]=x` no debe llegar al ILIKE como arreglo (500).
        $filters = $request->validate([
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            // `in` y no `boolean`: el contrato usa `excluded=true|false`, y la
            // regla `boolean` de Laravel rechaza esas cadenas en query string.
            'excluded' => ['sometimes', 'nullable', 'in:true,false,1,0'],
        ]);
        $search = $filters['search'] ?? null;
        $excluded = isset($filters['excluded']) ? $request->boolean('excluded') : null;

        $wastes = $this->generatorWastesOf($branch->organization_id)
            ->leftJoin('branch_waste_exclusions as exclusion', function ($join) use ($branch) {
                $join->on('exclusion.waste_id', '=', 'wastes.id')->where('exclusion.branch_id', $branch->id);
            })
            ->leftJoin('users as excluder', 'excluder.id', '=', 'exclusion.created_by')
            ->select([
                'wastes.id', 'wastes.code', 'wastes.name', 'wastes.status', 'wastes.waste_category_id',
                'exclusion.id as exclusion_id', 'exclusion.created_at as excluded_at',
                'excluder.id as excluded_by_id', 'excluder.username as excluded_by_username',
            ])
            ->when($search, function (Builder $query) use ($search) {
                $query->where(function (Builder $query) use ($search) {
                    $query->where('wastes.name', 'ILIKE', "%{$search}%")
                        ->orWhere('wastes.code', 'ILIKE', "%{$search}%");
                });
            })
            ->when($excluded === true, fn (Builder $query) => $query->whereNotNull('exclusion.id'))
            ->when($excluded === false, fn (Builder $query) => $query->whereNull('exclusion.id'))
            ->with('wasteCategory:id,name')
            ->orderBy('wastes.name')
            ->orderBy('wastes.id')
            // T028 M3: mismo tope que ContactController::index().
            ->paginate(max(1, min($request->integer('per_page', 15), 100)));

        return response()->json([
            'data' => $wastes->getCollection()->map(fn (Waste $waste) => [
                'id' => $waste->id,
                'code' => $waste->code,
                'name' => $waste->name,
                'status' => $waste->status,
                'waste_category' => $waste->wasteCategory
                    ? ['id' => $waste->wasteCategory->id, 'name' => $waste->wasteCategory->name]
                    : null,
                'is_excluded' => $waste->exclusion_id !== null,
                'excluded_at' => $waste->excluded_at !== null ? Carbon::parse($waste->excluded_at)->toJSON() : null,
                'excluded_by' => $waste->excluded_by_id !== null
                    ? ['id' => $waste->excluded_by_id, 'username' => $waste->excluded_by_username]
                    : null,
            ])->values(),
            // El frontend lo usa para mostrar u ocultar Excluir/Incluir (FR-008).
            'can_manage' => Gate::allows('update', $branch),
            'meta' => [
                'current_page' => $wastes->currentPage(),
                'last_page' => $wastes->lastPage(),
                'per_page' => $wastes->perPage(),
                'total' => $wastes->total(),
            ],
        ]);
    }

    /**
     * Pestaña "Sucursales" del detalle del residuo (spec 005, US6, FR-023/
     * FR-024; contracts/api.md `GET /wastes/{waste}/branches`): todas las
     * sedes no borradas de la organización del residuo, activas e inactivas,
     * por nombre, con el estado del residuo en cada una. Sin paginación (una
     * organización tiene decenas de sedes). Excluir e incluir siguen en
     * `exclude()`/`include()`.
     *
     * Autorización: la de ver el residuo (`WastePolicy::view`) más
     * `branches.read` y, por decisión del 2026-11-05, ser la organización
     * dueña del residuo o personal de EcoLink (`Waste::isAccessibleBy()`): la
     * contraparte vinculada no ve las sedes del Generador. `can_manage` aplica la misma
     * regla que `exclude()`/`include()` (`branches.update` + acceso a las
     * sedes de esa organización).
     */
    public function wasteBranches(Request $request, Waste $waste): JsonResponse
    {
        Gate::authorize('view', $waste);
        $actor = $request->user();
        abort_unless($actor->hasPermission('branches.read'), 403, 'No tiene permiso para consultar sucursales.');
        // Decisión 2026-11-05: las sedes del Generador son configuración
        // interna y no se exponen a la contraparte. `WastePolicy::view` deja
        // ver el residuo a un Gestor/Subgestor vinculado; esta pestaña queda
        // solo para la organización dueña y el personal de EcoLink.
        abort_unless($waste->isAccessibleBy($actor), 403, 'Solo la organización dueña del residuo puede consultar sus sucursales.');

        // FR-004: solo residuos de Generador (mismo criterio que la pestaña Residuos).
        if (! $this->generatorWastesOf($waste->organization_id)->whereKey($waste->id)->exists()) {
            throw ValidationException::withMessages([
                'waste' => ['Las sucursales solo aplican a residuos de Generador, no a preaprobados de referencia ni a plantillas.'],
            ]);
        }

        $branches = Branch::query()
            ->where('branches.organization_id', $waste->organization_id)
            ->leftJoin('branch_waste_exclusions as exclusion', function ($join) use ($waste) {
                $join->on('exclusion.branch_id', '=', 'branches.id')->where('exclusion.waste_id', $waste->id);
            })
            ->leftJoin('users as excluder', 'excluder.id', '=', 'exclusion.created_by')
            ->select([
                'branches.id', 'branches.name', 'branches.code', 'branches.is_active', 'branches.is_primary',
                'exclusion.id as exclusion_id', 'exclusion.created_at as excluded_at',
                'excluder.id as excluded_by_id', 'excluder.username as excluded_by_username',
            ])
            ->orderBy('branches.name')
            ->orderBy('branches.id')
            ->get();

        // `isAccessibleBy()` de una sede solo depende de su organización, así
        // que vale lo mismo para todas las sedes de la lista.
        $canManage = $actor->hasPermission('branches.update')
            && ($actor->isPlatformStaff() || $waste->organization_id === $actor->tenant_organization_id);

        return response()->json([
            'data' => $branches->map(fn (Branch $branch) => [
                'id' => $branch->id,
                'name' => $branch->name,
                'code' => $branch->code,
                'is_active' => $branch->is_active,
                'is_primary' => $branch->is_primary,
                'is_excluded' => $branch->exclusion_id !== null,
                'excluded_at' => $branch->excluded_at !== null ? Carbon::parse($branch->excluded_at)->toJSON() : null,
                'excluded_by' => $branch->excluded_by_id !== null
                    ? ['id' => $branch->excluded_by_id, 'username' => $branch->excluded_by_username]
                    : null,
            ])->values(),
            'can_manage' => $canManage,
        ]);
    }

    /**
     * FR-007: excluye el residuo de la sede. 201 si crea la exclusión, 200 si
     * ya existía (idempotente). FR-002: guarda quién excluyó.
     */
    public function exclude(Request $request, Branch $branch, Waste $waste): JsonResponse
    {
        Gate::authorize('update', $branch);
        $this->assertWasteBelongsToBranchOrganization($branch, $waste);

        $actor = $request->user();

        // T028 M2: la exclusión y su auditoría (FR-010) se confirman juntas.
        // `createOrFirst` resuelve en la base la carrera de dos exclusiones
        // simultáneas del mismo par (UNIQUE branch_id, waste_id); dentro de la
        // transacción usa un savepoint, así que la violación UNIQUE no aborta
        // la transacción de PostgreSQL.
        $created = DB::transaction(function () use ($request, $branch, $waste, $actor) {
            $exclusion = BranchWasteExclusion::query()->createOrFirst(
                ['branch_id' => $branch->id, 'waste_id' => $waste->id],
                [
                    'tenant_organization_id' => $branch->organization_id,
                    'organization_id' => $branch->organization_id,
                    'created_by' => $actor->id,
                ],
            );

            if (! $exclusion->wasRecentlyCreated) {
                return false;
            }

            // FR-010: auditoría de la sede (BranchController::BRANCH_EVENTS).
            $this->logSecurityEvent(
                $request, 'BRANCH_WASTE_EXCLUDED', 'SUCCESS',
                "Residuo '{$waste->name}' excluido de la sucursal '{$branch->name}'.", $actor,
                ['branch_id' => $branch->id, 'waste_id' => $waste->id, 'organization_id' => $branch->organization_id],
            );

            return true;
        });

        return response()->json(['is_excluded' => true], $created ? 201 : 200);
    }

    /**
     * FR-007: vuelve a incluir el residuo en la sede. Siempre 200
     * (idempotente); solo audita si había una exclusión que borrar.
     */
    public function include(Request $request, Branch $branch, Waste $waste): JsonResponse
    {
        Gate::authorize('update', $branch);
        $this->assertWasteBelongsToBranchOrganization($branch, $waste);

        // T028 M2: el borrado y su auditoría (FR-010) se confirman juntos.
        DB::transaction(function () use ($request, $branch, $waste) {
            $deleted = BranchWasteExclusion::query()
                ->where('branch_id', $branch->id)
                ->where('waste_id', $waste->id)
                ->delete();

            if ($deleted > 0) {
                $this->logSecurityEvent(
                    $request, 'BRANCH_WASTE_INCLUDED', 'SUCCESS',
                    "Residuo '{$waste->name}' incluido de nuevo en la sucursal '{$branch->name}'.", $request->user(),
                    ['branch_id' => $branch->id, 'waste_id' => $waste->id, 'organization_id' => $branch->organization_id],
                );
            }
        });

        return response()->json(['is_excluded' => false]);
    }

    /**
     * Residuos de Generador de la organización: ni plantillas ni preaprobados
     * del catálogo del Gestor (tipo `PREAPPROVED`, mismo criterio que
     * `Waste::isPreapprovedReference()`). Un residuo del Generador declarado
     * desde un preaprobado (`is_preapproved = true`, spec 004) SÍ entra: sigue
     * siendo del Generador y aplica en todas sus sedes (FR-016).
     *
     * @return Builder<Waste>
     */
    private function generatorWastesOf(int $organizationId): Builder
    {
        $preapprovedTypeId = WasteType::preapprovedTypeId();

        return Waste::query()
            ->where('wastes.organization_id', $organizationId)
            ->where('wastes.is_template', false)
            ->when($preapprovedTypeId !== null, fn (Builder $query) => $query->where('wastes.waste_type_id', '!=', $preapprovedTypeId));
    }

    /**
     * FR-004: la exclusión solo relaciona una sede y un residuo de Generador
     * de la MISMA organización. Se evalúa después de la Policy, así que un
     * actor sin acceso a la sede recibe 403 sin enterarse de nada del residuo.
     */
    private function assertWasteBelongsToBranchOrganization(Branch $branch, Waste $waste): void
    {
        $isGeneratorWasteOfBranch = $this->generatorWastesOf($branch->organization_id)->whereKey($waste->id)->exists();

        if (! $isGeneratorWasteOfBranch) {
            throw ValidationException::withMessages([
                'waste' => ['El residuo indicado no es un residuo de la organización de esta sede.'],
            ]);
        }
    }
}
