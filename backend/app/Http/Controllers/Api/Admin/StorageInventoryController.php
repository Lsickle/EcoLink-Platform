<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\BranchLocation;
use App\Models\ReceivedLot;
use App\Models\StorageMovement;
use App\Models\StoragePlacement;
use App\Models\User;
use App\Policies\StorageInventoryPolicy;
use App\Policies\StorageLayoutPolicy;
use App\Services\SecurityEventLogger;
use App\Services\Storage\StorageInventoryQuery;
use App\Services\Storage\StorageInventoryService;
use App\Services\Storage\StorageLayoutPresenter;
use App\Services\Storage\StorageTreatFromMap;
use App\Services\Treatments\TreatmentPendingQuery;
use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Spec 027 (contracts §1 y §2; FR-001 a FR-023): inventario de
 * almacenamiento de una sede.
 *
 * Orden de las respuestas (como la 026):
 *   1. sin el permiso del endpoint (`storage_areas.read` para ver,
 *      `storage_inventory.operate` para mover) → 403, antes de buscar;
 *   2. validación de tipos → 422 por campo (no toca la base);
 *   3. sede, espacio, estancia o residuo inexistente, de otra organización
 *      o de una sede que no es de gestor o subgestor → el mismo 404;
 *   4. staff de EcoLink al mover → 403 (solo lee);
 *   5. el servicio, con los bloqueos: 422 de negocio con `code`.
 *
 * Las escrituras pasan por el limitador `storage-inventory-write`; cada
 * movimiento queda en `storage_movements` y en `security_logs` (FR-023).
 */
class StorageInventoryController extends Controller
{
    private const KG_RULES = ['required', 'numeric', 'decimal:0,3', 'gt:0', 'max:999999999'];

    private const LITERS_RULES = ['sometimes', 'nullable', 'numeric', 'decimal:0,3', 'gt:0', 'max:999999999'];

    public function __construct(private readonly StorageLayoutPresenter $presenter) {}

    /** Contracts §1: mapa con la ocupación. */
    public function show(Request $request, string $branch): JsonResponse
    {
        $actor = $this->reader($request);
        $model = $this->visibleBranch($actor, Branch::query()->find(self::id($branch)));
        $layout = $this->presenter->layout($model, StorageLayoutPolicy::manage($actor, $model)->allowed());

        return response()->json(['data' => [
            'branch' => $layout['branch'],
            'floors' => $layout['floors'],
            'spaces' => StorageInventoryQuery::spaces($model),
            'permissions' => [
                'operate' => StorageInventoryPolicy::operate($actor, $model)->allowed(),
                'manage' => $layout['permissions']['manage'],
            ],
        ]]);
    }

    /** Contracts §1: Por ubicar (FR-017). */
    public function unplaced(Request $request, string $branch): JsonResponse
    {
        $actor = $this->reader($request);
        $model = $this->visibleBranch($actor, Branch::query()->find(self::id($branch)));

        return response()->json(['data' => StorageInventoryQuery::unplaced($model)]);
    }

    /** Contracts §1: buscador (FR-018). */
    public function search(Request $request, string $branch): JsonResponse
    {
        $actor = $this->reader($request);
        $model = $this->visibleBranch($actor, Branch::query()->find(self::id($branch)));
        $data = $request->validate(['q' => ['required', 'string', 'min:2', 'max:100']]);

        return response()->json(['data' => StorageInventoryQuery::search($model, (string) $data['q'])]);
    }

    /** Contracts §1: contenido de un espacio. */
    public function contents(Request $request, string $space): JsonResponse
    {
        $actor = $this->reader($request);
        $model = $this->space($space);
        $this->visibleBranch($actor, $model?->branch);

        return response()->json(['data' => StorageInventoryQuery::contents($model)]);
    }

    /** Contracts §2 (FR-019): historial de un espacio. */
    public function spaceMovements(Request $request, string $space): JsonResponse
    {
        $actor = $this->reader($request);
        $model = $this->space($space);
        $this->visibleBranch($actor, $model?->branch);

        return $this->paginated(StorageInventoryQuery::movements(StorageMovement::query()
            ->where(fn ($query) => $query->where('from_location_id', $model->id)->orWhere('to_location_id', $model->id)), $this->page($request)));
    }

    /** Contracts §2 (FR-019): historial de una estancia (su residuo en su espacio). */
    public function placementMovements(Request $request, string $placement): JsonResponse
    {
        $actor = $this->reader($request);
        $model = $this->placement($placement);
        $this->visibleBranch($actor, $model?->space?->branch);

        return $this->paginated(StorageInventoryQuery::movements(StorageMovement::query()
            ->where('received_lot_id', $model->received_lot_id)
            ->where(fn ($query) => $query->where('from_location_id', $model->branch_location_id)->orWhere('to_location_id', $model->branch_location_id)), $this->page($request)));
    }

    /** Contracts §2 (FR-019): historial de un residuo recibido. */
    public function lotMovements(Request $request, string $lot): JsonResponse
    {
        $model = $this->visibleLot($this->reader($request), $lot);

        return $this->paginated(StorageInventoryQuery::movements(StorageMovement::query()->where('received_lot_id', $model->id), $this->page($request)));
    }

    /** Pedido de la web: estancias con cantidad de un residuo recibido ("¿De qué espacio sale?"). */
    public function lotPlacements(Request $request, string $lot): JsonResponse
    {
        $model = $this->visibleLot($this->reader($request), $lot);

        return response()->json(['data' => StorageInventoryQuery::lotPlacements($model)]);
    }

    /** Residuo recibido visible por la sede que lo recibió (de su misma organización); si no, el mismo 404. */
    private function visibleLot(User $actor, string $uuid): ReceivedLot
    {
        $model = Str::isUuid($uuid) ? ReceivedLot::query()->where('uuid', $uuid)->first() : null;
        $branch = $model === null ? null : Branch::query()->find($model->receiving_branch_id);
        abort_if($model !== null && $branch !== null && (int) $model->gestor_organization_id !== (int) $branch->organization_id, 404, StorageInventoryPolicy::NOT_FOUND_MESSAGE);
        $this->visibleBranch($actor, $branch);

        return $model;
    }

    /** Contracts §2: ubicar desde Por ubicar (FR-002 a FR-005). */
    public function place(Request $request): JsonResponse
    {
        $actor = $this->operator($request);
        $data = $request->validate([
            'lot_uuid' => ['required', 'string', 'uuid'],
            'space_id' => ['required', 'integer', 'min:1'],
            'quantity_kg' => self::KG_RULES,
            'quantity_l' => self::LITERS_RULES,
        ]);

        $space = BranchLocation::query()->storageSpaces()->with('branch')->find((int) $data['space_id']);
        $this->operableBranch($actor, $space?->branch);
        $lot = $this->ownLot($actor, (string) $data['lot_uuid']);

        $placement = StorageInventoryService::place($actor, $lot, $space, (string) $data['quantity_kg'], self::liters($data, 'quantity_l'), SecurityEventLogger::contextFromRequest($request));

        return response()->json(['data' => StorageInventoryQuery::placement($placement)], 201);
    }

    /** Contracts §2: traslado (FR-009, FR-013). */
    public function transfer(Request $request, string $placement): JsonResponse
    {
        $actor = $this->operator($request);
        $data = $request->validate([
            'to_space_id' => ['required', 'integer', 'min:1'],
            'quantity_kg' => self::KG_RULES,
            'quantity_l_out' => self::LITERS_RULES,
            'quantity_l_in' => self::LITERS_RULES,
        ]);

        $model = $this->placement($placement);
        $this->operableBranch($actor, $model?->space?->branch);
        $to = BranchLocation::query()->storageSpaces()->with('branch')->find((int) $data['to_space_id']);
        $this->operableBranch($actor, $to?->branch);

        $result = StorageInventoryService::transfer($actor, $model, $to, (string) $data['quantity_kg'], self::liters($data, 'quantity_l_out'), self::liters($data, 'quantity_l_in'), SecurityEventLogger::contextFromRequest($request));

        return response()->json(['data' => [
            'from' => StorageInventoryQuery::placement($result['from']),
            'to' => StorageInventoryQuery::placement($result['to']),
        ]]);
    }

    /** Contracts §2: entrega a otro gestor o merma (FR-012). */
    public function withdraw(Request $request, string $placement): JsonResponse
    {
        $actor = $this->operator($request);
        $data = $request->validate([
            'type' => ['required', 'string', Rule::in([StorageMovement::DELIVERY, StorageMovement::SHRINKAGE])],
            'quantity_kg' => self::KG_RULES,
            'quantity_l' => self::LITERS_RULES,
            'destination' => ['sometimes', 'nullable', 'string', 'max:200'],
            'reference' => ['sometimes', 'nullable', 'string', 'max:100'],
            'reason' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ]);

        $model = $this->placement($placement);
        $this->operableBranch($actor, $model?->space?->branch);

        $updated = StorageInventoryService::withdraw($actor, $model, [...$data, 'quantity_kg' => (string) $data['quantity_kg'], 'quantity_l' => self::liters($data, 'quantity_l')], SecurityEventLogger::contextFromRequest($request));

        return response()->json(['data' => StorageInventoryQuery::placement($updated)]);
    }

    /** Contracts §2: tratar desde el mapa (FR-010, Clarification 19). */
    public function treat(Request $request, string $placement): JsonResponse
    {
        $actor = $this->operator($request);
        $data = $request->validate([
            'quantity_kg' => self::KG_RULES,
            'quantity_l' => self::LITERS_RULES,
            'execution_uuid' => ['required_without:new', 'prohibits:new', 'nullable', 'string', 'uuid'],
            'new' => ['required_without:execution_uuid', 'nullable', 'array'],
            'new.branch_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'new.treatment_id' => ['required_with:new', 'integer', 'min:1'],
            'new.started_on' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
        ]);

        $model = $this->placement($placement);
        $this->operableBranch($actor, $model?->space?->branch);

        $result = StorageTreatFromMap::treat($actor, $model, [...$data, 'quantity_kg' => (string) $data['quantity_kg'], 'quantity_l' => self::liters($data, 'quantity_l')], SecurityEventLogger::contextFromRequest($request));

        return response()->json(['data' => ['execution_uuid' => $result->uuid, 'execution_code' => $result->code]]);
    }

    private function reader(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor->hasPermission(StorageInventoryPolicy::READ_PERMISSION), 403, 'No tiene permiso para consultar el inventario de almacenamiento.');

        return $actor;
    }

    private function operator(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor->hasPermission(StorageInventoryPolicy::OPERATE_PERMISSION), 403, 'No tiene permiso para operar el inventario de almacenamiento.');

        return $actor;
    }

    private function visibleBranch(User $actor, ?Branch $branch): Branch
    {
        abort_if($branch === null, 404, StorageInventoryPolicy::NOT_FOUND_MESSAGE);
        self::authorize(StorageInventoryPolicy::view($actor, $branch));

        return $branch;
    }

    private function operableBranch(User $actor, ?Branch $branch): Branch
    {
        abort_if($branch === null, 404, StorageInventoryPolicy::NOT_FOUND_MESSAGE);
        self::authorize(StorageInventoryPolicy::operate($actor, $branch));

        return $branch;
    }

    /** Residuo recibido de la organización del actor (descargue PLATFORM cerrado); si no, el mismo 404. */
    private function ownLot(User $actor, string $uuid): ReceivedLot
    {
        $id = TreatmentPendingQuery::idsByUuid((int) $actor->tenant_organization_id, [$uuid])[$uuid] ?? null;
        abort_if($id === null, 404, StorageInventoryPolicy::NOT_FOUND_MESSAGE);

        return ReceivedLot::query()->findOrFail($id);
    }

    private function space(string $id): ?BranchLocation
    {
        $id = self::id($id);

        return $id === null ? null : BranchLocation::query()->storageSpaces()->with('branch')->find($id);
    }

    private function placement(string $uuid): ?StoragePlacement
    {
        return Str::isUuid($uuid) ? StoragePlacement::query()->with('space.branch')->where('uuid', $uuid)->first() : null;
    }

    private function page(Request $request): int
    {
        return (int) ($request->validate(['page' => ['sometimes', 'integer', 'min:1', 'max:100000']])['page'] ?? 1);
    }

    private function paginated(LengthAwarePaginator $page): JsonResponse
    {
        return response()->json([
            'data' => $page->items(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    /** @param  array<string, mixed>  $data */
    private static function liters(array $data, string $key): ?string
    {
        return isset($data[$key]) ? (string) $data[$key] : null;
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
}
