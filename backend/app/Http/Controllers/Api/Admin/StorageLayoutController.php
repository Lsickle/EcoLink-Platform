<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Concerns\LogsSecurityEvents;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StorageAreaRequest;
use App\Http\Requests\Admin\StorageFloorRequest;
use App\Models\Branch;
use App\Models\StorageArea;
use App\Models\StorageFloor;
use App\Models\User;
use App\Policies\StorageLayoutPolicy;
use App\Services\Storage\StorageLayoutPresenter;
use App\Services\Storage\StorageLayoutService;
use Illuminate\Auth\Access\Response;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Spec 026 (contracts §1–§5; FR-001 a FR-013; CU-075–077 provisionales):
 * diseño de las áreas de almacenamiento de una sede.
 *
 * Orden de las respuestas (como la spec 025):
 *   1. sin el permiso del endpoint (`storage_areas.read` para ver,
 *      `.manage` para escribir) → 403, antes de buscar;
 *   2. id inexistente o no numérico, otra organización o una sede que no es
 *      de gestor o subgestor → el mismo 404 (`StorageLayoutPolicy`);
 *   3. dentro de la organización, sin `.manage` o con la sede inactiva → 403;
 *   4. validación de tipos (422 por campo, `StorageFloorRequest` y
 *      `StorageAreaRequest`, que corre antes del paso 2 pero no toca la base);
 *   5. el servicio, con la fila bloqueada: 422/409 de negocio con `code`.
 *
 * Cada cambio queda en `security_logs` (FR-011), con ids y versión, sin
 * nombres; el PUT de área guarda además el antes y el después de capacidad,
 * unidad, umbrales y alto de cada espacio que cambia (revisión R6). Las
 * escrituras pasan por el limitador `storage-layout-write` (R5).
 */
class StorageLayoutController extends Controller
{
    use LogsSecurityEvents;

    public function __construct(
        private readonly StorageLayoutService $service,
        private readonly StorageLayoutPresenter $presenter,
    ) {}

    /** Contracts §1. */
    public function show(Request $request, string $branch): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor->hasPermission(StorageLayoutPolicy::READ_PERMISSION), 403, 'No tiene permiso para consultar las áreas de almacenamiento.');

        $model = $this->visibleBranch($actor, Branch::query()->find(self::id($branch)));

        return response()->json(['data' => $this->presenter->layout($model, StorageLayoutPolicy::manage($actor, $model)->allowed())]);
    }

    /** Contracts §2: crear piso. */
    public function storeFloor(StorageFloorRequest $request, string $branch): JsonResponse
    {
        $actor = $request->user();
        $model = $this->managedBranch($actor, Branch::query()->find(self::id($branch)));

        $floor = $this->service->createFloor($model, $request->validated(), $actor);

        $this->audit($request, 'STORAGE_FLOOR_CREATED', 'Piso de almacenamiento creado.', $actor, $model, ['storage_floor_id' => $floor->id]);

        return response()->json(['data' => $this->presenter->floor($floor->fresh())], 201);
    }

    /** Contracts §2: renombrar o reordenar piso. */
    public function updateFloor(StorageFloorRequest $request, string $floor): JsonResponse
    {
        $actor = $request->user();
        $model = $this->floor($floor);
        $this->managedBranch($actor, $model?->branch);

        $updated = $this->service->updateFloor($model, $request->validated(), $actor);

        $this->audit($request, 'STORAGE_FLOOR_UPDATED', 'Piso de almacenamiento modificado.', $actor, $model->branch,
            ['storage_floor_id' => $updated->id, 'version' => $updated->version]);

        return response()->json(['data' => $this->presenter->floor($updated)]);
    }

    /** Contracts §2: eliminar piso (FLOOR_HAS_AREAS, SPACE_HAS_STOCK). */
    public function destroyFloor(Request $request, string $floor): \Illuminate\Http\Response
    {
        $actor = $this->manager($request);
        $model = $this->floor($floor);
        $this->managedBranch($actor, $model?->branch);

        $this->service->deleteFloor($model, $this->expectedVersion($request), $actor);

        $this->audit($request, 'STORAGE_FLOOR_DELETED', 'Piso de almacenamiento eliminado.', $actor, $model->branch, ['storage_floor_id' => $model->id]);

        return response()->noContent();
    }

    /** Contracts §3: crear área con su único espacio. */
    public function storeArea(StorageAreaRequest $request, string $floor): JsonResponse
    {
        $actor = $request->user();
        $model = $this->floor($floor);
        $this->managedBranch($actor, $model?->branch);

        $area = $this->service->createArea($model, $request->validated(), $actor);

        $this->audit($request, 'STORAGE_AREA_CREATED', 'Área de almacenamiento creada.', $actor, $model->branch, [
            'storage_floor_id' => $model->id, 'storage_area_id' => $area->id, 'shape' => $area->shape,
            'created_space_ids' => $area->spaces()->pluck('id')->all(),
        ]);

        return response()->json(['data' => $this->presenter->area($area)], 201);
    }

    /** Contracts §4: guardar el área completa (dividir, mover líneas, unir, propiedades). */
    public function updateArea(StorageAreaRequest $request, string $area): JsonResponse
    {
        $actor = $request->user();
        $model = $this->area($area);
        $branch = $this->managedBranch($actor, $model?->floor?->branch);

        $result = $this->service->updateArea($model, $request->validated(), $actor);

        $this->audit($request, 'STORAGE_AREA_UPDATED', 'Área de almacenamiento modificada.', $actor, $branch, [
            'storage_area_id' => $model->id, 'version' => $result['area']->version,
            'created_space_ids' => $result['created'], 'deleted_space_ids' => $result['deleted'],
            // Revisión de seguridad R6: antes y después por espacio, solo de los campos que cambiaron.
            'space_changes' => $result['changes'],
        ]);

        return response()->json(['data' => $this->presenter->area($result['area'])]);
    }

    /** Contracts §5: eliminar área (SPACE_HAS_STOCK). */
    public function destroyArea(Request $request, string $area): \Illuminate\Http\Response
    {
        $actor = $this->manager($request);
        $model = $this->area($area);
        $branch = $this->managedBranch($actor, $model?->floor?->branch);

        $spaceIds = $this->service->deleteArea($model, $this->expectedVersion($request), $actor);

        $this->audit($request, 'STORAGE_AREA_DELETED', 'Área de almacenamiento eliminada.', $actor, $branch,
            ['storage_area_id' => $model->id, 'deleted_space_ids' => $spaceIds]);

        return response()->noContent();
    }

    private function manager(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor->hasPermission(StorageLayoutPolicy::MANAGE_PERMISSION), 403, 'No tiene permiso para diseñar las áreas de almacenamiento.');

        return $actor;
    }

    private function visibleBranch(User $actor, ?Branch $branch): Branch
    {
        abort_if($branch === null, 404, StorageLayoutPolicy::NOT_FOUND_MESSAGE);
        self::authorize(StorageLayoutPolicy::view($actor, $branch));

        return $branch;
    }

    private function managedBranch(User $actor, ?Branch $branch): Branch
    {
        abort_if($branch === null, 404, StorageLayoutPolicy::NOT_FOUND_MESSAGE);
        self::authorize(StorageLayoutPolicy::manage($actor, $branch));

        return $branch;
    }

    private function floor(string $id): ?StorageFloor
    {
        return StorageFloor::query()->with('branch')->find(self::id($id));
    }

    private function area(string $id): ?StorageArea
    {
        return StorageArea::query()->with('floor.branch')->find(self::id($id));
    }

    private static function id(string $value): ?int
    {
        return ctype_digit($value) && strlen($value) <= 18 ? (int) $value : null;
    }

    private static function authorize(Response $response): void
    {
        if ($response->denied()) {
            abort($response->status() ?? 403, (string) $response->message());
        }
    }

    /** Revisión de seguridad R7(b): los DELETE exigen la versión que vio el usuario. */
    private function expectedVersion(Request $request): int
    {
        return (int) $request->validate(['expected_version' => ['required', 'integer', 'min:1']])['expected_version'];
    }

    /** @param  array<string, mixed>  $metadata */
    private function audit(Request $request, string $event, string $description, User $actor, Branch $branch, array $metadata): void
    {
        $this->logSecurityEvent($request, $event, 'SUCCESS', $description, $actor, ['branch_id' => $branch->id, ...$metadata]);
    }
}
