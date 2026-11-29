<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Resources\TreatmentExecutionResource;
use App\Models\File;
use App\Models\ReceivedLot;
use App\Models\TreatmentExecutionStatus;
use App\Models\User;
use App\Models\WasteTreatmentBalanceClosure;
use App\Models\WasteTreatmentExecution;
use App\Models\WasteTreatmentOutput;
use App\Policies\WasteTreatmentExecutionPolicy;
use App\Services\PdfDocumentRenderer;
use App\Services\SecurityEventLogger;
use App\Services\Storage\StorageTreatmentSources;
use App\Services\Treatments\TreatmentBalance;
use App\Services\Treatments\TreatmentExecutionService;
use App\Services\Treatments\TreatmentPendingQuery;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Spec 025 (T010; contracts §1 a §9; CU-039, CU-040): registro de
 * tratamientos del gestor.
 *
 * Orden de las respuestas (como las specs 020 y 021):
 *   1. sin el permiso del endpoint (`.read` para ver, `.manage` para
 *      registrar, `.close_balance` para cerrar saldo) → 403, antes de buscar;
 *   2. quien no es el gestor dueño, un tratamiento inexistente o un uuid mal
 *      formado → el mismo 404 (FR-017). El staff de EcoLink consulta en solo
 *      lectura (decisión 1, 2026-11-27): 403 a sus acciones sobre un
 *      tratamiento que ve; 404 al crear o cerrar saldo;
 *   3. validación del cuerpo (422 por campo);
 *   4. el servicio, con la fila bloqueada: 422/409 de negocio con `code`.
 */
class TreatmentExecutionController extends Controller
{
    /** Spec 028: el 404 idéntico de las evidencias de cierre (ajena, inexistente o sin acceso). */
    public const CLOSURE_EVIDENCE_NOT_FOUND = 'La evidencia no existe.';

    /** Contracts §1 (FR-001, FR-002): residuos pendientes de tratar. */
    public function pending(Request $request): JsonResponse
    {
        $actor = $this->reader($request);

        $data = $request->validate([
            'branch_id' => ['sometimes', 'integer', 'min:1'],
            'treatment_id' => ['sometimes', 'integer', 'min:1'],
            'generator_organization_id' => ['sometimes', 'integer', 'min:1'],
            'received_from' => ['sometimes', 'date_format:Y-m-d'],
            'received_to' => ['sometimes', 'date_format:Y-m-d'],
            'gestor_organization_id' => ['sometimes', 'integer', 'min:1'],
            // /code-review 6: líneas que se pueden tratar en esa sede, y solo con saldo disponible.
            'eligible_branch_id' => ['sometimes', 'integer', 'min:1'],
            'available_only' => ['sometimes', 'boolean'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $organizationId = $this->scopeOf($actor, $data);
        $filters = array_diff_key(array_intersect_key($data, array_flip(TreatmentPendingQuery::FILTERS)), ['gestor_organization_id' => true]);
        $page = TreatmentPendingQuery::pending($organizationId, $filters)->paginate((int) ($data['per_page'] ?? 25));
        $balances = TreatmentBalance::forLots($page->getCollection()->pluck('lot_id')->map(fn ($id) => (int) $id)->all());
        $eligible = TreatmentPendingQuery::eligibleBranches($page->getCollection()
            ->map(fn (object $lot) => ['gestor' => (int) $lot->gestor_organization_id, 'treatment' => (int) $lot->treatment_id])->unique()->values()->all());

        // Spec 027 (contracts §3): lo almacenado de cada lote y en cuántos espacios.
        $stored = DB::table('storage_placements')->whereIn('received_lot_id', $page->getCollection()->pluck('lot_id')->all())->where('quantity_kg', '>', 0)
            ->groupBy('received_lot_id')->selectRaw('received_lot_id, SUM(quantity_kg) as kg, COUNT(*) as spaces')->get()->keyBy('received_lot_id');

        // Spec 028 (contracts §2): una fila por lote (agrupado o por residuo).
        $rows = $page->getCollection()->map(fn (object $lot) => [
            ...TreatmentExecutionResource::lotFields($lot),
            'gestor_organization_id' => (int) $lot->gestor_organization_id,
            'treatment' => ['id' => (int) $lot->treatment_id, 'name' => $lot->treatment_name],
            // `branch` se conserva como alias de la sede de recepción (contrato inicial).
            'branch' => ['id' => (int) $lot->branch_id, 'name' => $lot->branch_name],
            'receiving_branch' => ['id' => (int) $lot->branch_id, 'name' => $lot->branch_name],
            // Decisión 2 (2026-11-27): sedes del gestor con el tratamiento vigente.
            'eligible_branches' => $eligible[$lot->gestor_organization_id.'|'.$lot->treatment_id] ?? [],
            ...TreatmentExecutionResource::balanceFields($balances[(int) $lot->lot_id]),
            'stored_kg' => TreatmentBalance::kg($stored[$lot->lot_id]->kg ?? '0'),
            'placements_count' => (int) ($stored[$lot->lot_id]->spaces ?? 0),
        ])->values()->all();

        return response()->json(['data' => $rows, 'meta' => $this->meta($page, $actor, $organizationId)]);
    }

    /** Contracts §2 (FR-015): tratamientos del gestor con filtros. */
    public function index(Request $request): JsonResponse
    {
        $actor = $this->reader($request);

        $data = $request->validate([
            'status' => ['sometimes', 'string', Rule::in([TreatmentExecutionStatus::PENDING, TreatmentExecutionStatus::IN_PROGRESS, TreatmentExecutionStatus::FINALIZED, TreatmentExecutionStatus::CANCELLED])],
            'branch_id' => ['sometimes', 'integer', 'min:1'],
            'treatment_id' => ['sometimes', 'integer', 'min:1'],
            'from' => ['sometimes', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'date_format:Y-m-d'],
            'gestor_organization_id' => ['sometimes', 'integer', 'min:1'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $organizationId = $this->scopeOf($actor, $data);
        $page = WasteTreatmentExecution::query()
            ->when($organizationId !== null, fn ($query) => $query->where('organization_id', $organizationId))
            ->with(['status', 'branch:id,name', 'treatment:id,name'])
            ->withCount('inputs')
            ->withSum('inputs as total_kg', 'quantity_kg')
            ->when($data['status'] ?? null, fn ($query, $code) => $query->whereHas('status', fn ($status) => $status->where('code', $code)))
            ->when($data['branch_id'] ?? null, fn ($query, $id) => $query->where('branch_id', $id))
            ->when($data['treatment_id'] ?? null, fn ($query, $id) => $query->where('treatment_id', $id))
            // /code-review 4: `created_at` se compara con los límites del día de Bogotá en UTC.
            ->when($data['from'] ?? null, fn ($query, $date) => $query->where(fn ($range) => $range->where('finished_on', '>=', $date)
                ->orWhere(fn ($open) => $open->whereNull('finished_on')->where('created_at', '>=', self::bogotaDayStart($date)))))
            ->when($data['to'] ?? null, fn ($query, $date) => $query->where(fn ($range) => $range->where('started_on', '<=', $date)
                ->orWhere(fn ($open) => $open->whereNull('started_on')->where('created_at', '<', self::bogotaDayStart($date)->addDay()))))
            ->orderByDesc('created_at')->orderByDesc('id')
            ->paginate((int) ($data['per_page'] ?? 25));

        $rows = $page->getCollection()->map(fn (WasteTreatmentExecution $execution) => [
            'uuid' => $execution->uuid,
            'code' => $execution->code,
            'gestor_organization_id' => $execution->organization_id,
            'status' => ['code' => $execution->status?->code, 'name' => $execution->status?->name],
            'branch' => ['id' => $execution->branch_id, 'name' => $execution->branch?->name],
            'treatment' => ['id' => $execution->treatment_id, 'name' => $execution->treatment?->name],
            'started_on' => $execution->started_on?->toDateString(),
            'finished_on' => $execution->finished_on?->toDateString(),
            'total_kg' => TreatmentBalance::kg($execution->total_kg),
            'inputs_count' => (int) $execution->inputs_count,
        ])->values()->all();

        return response()->json(['data' => $rows, 'meta' => $this->meta($page, $actor, $organizationId)]);
    }

    /**
     * Spec 027 (contracts §3, FR-011): de qué estancias sale lo que crece.
     * Ausente = no se indicó (422 `STORAGE_SOURCES_REQUIRED` si el residuo
     * está almacenado); `[]` = todo sale de Por ubicar.
     */
    private const STORAGE_SOURCES_RULES = [
        'storage_sources' => ['sometimes', 'array', 'max:100'],
        'storage_sources.*.placement_uuid' => ['required', 'string', 'uuid', 'distinct'],
        'storage_sources.*.quantity_kg' => ['required', 'numeric', 'decimal:0,3', 'gt:0', 'max:999999999'],
        'storage_sources.*.quantity_l' => ['sometimes', 'nullable', 'numeric', 'decimal:0,3', 'gt:0', 'max:999999999'],
    ];

    /** Contracts §3 (FR-003). */
    public function store(Request $request): JsonResponse
    {
        $actor = $this->gestor($request, WasteTreatmentExecutionPolicy::MANAGE_PERMISSION);

        $data = $request->validate([
            'branch_id' => ['required', 'integer', 'min:1'],
            'treatment_id' => ['required', 'integer', 'min:1'],
            'lot_uuids' => ['required', 'array', 'min:1', 'max:100'],
            'lot_uuids.*' => ['required', 'string', 'uuid', 'distinct'],
            'started_on' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            // Spec 027 (Clarification 22): cantidad inicial de cada residuo; sin ella, todo su saldo.
            'quantities' => ['sometimes', 'array', 'max:100'],
            'quantities.*.lot_uuid' => ['required', 'string', 'uuid', 'distinct', Rule::in(array_values(array_filter((array) $request->input('lot_uuids', []), 'is_string')))],
            'quantities.*.quantity_kg' => ['required', 'numeric', 'decimal:0,3', 'gt:0', 'max:999999999'],
            ...self::STORAGE_SOURCES_RULES,
        ]);

        if (array_key_exists('quantities', $data)) {
            $data['quantities'] = collect($data['quantities'])->mapWithKeys(fn (array $row) => [(string) $row['lot_uuid'] => (string) $row['quantity_kg']])->all();
        }

        $execution = TreatmentExecutionService::create($actor, $data, SecurityEventLogger::contextFromRequest($request));

        return $this->detail($execution, $request, withStorageReturns: true)->setStatusCode(201);
    }

    /** Contracts §4. */
    public function show(Request $request, string $execution): JsonResponse
    {
        return $this->detail($this->find($request, $execution, 'view', WasteTreatmentExecutionPolicy::READ_PERMISSION), $request);
    }

    /** Contracts §5 (FR-004 a FR-006). */
    public function update(Request $request, string $execution): JsonResponse
    {
        $found = $this->find($request, $execution, 'manage', WasteTreatmentExecutionPolicy::MANAGE_PERMISSION);

        $data = $request->validate([
            'expected_version' => ['required', 'integer', 'min:1'],
            'started_on' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'method_applied' => ['sometimes', 'nullable', 'string', 'max:200'],
            'observations' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'inputs' => ['sometimes', 'array', 'max:100'],
            'inputs.*.lot_uuid' => ['required', 'string', 'uuid', 'distinct'],
            'inputs.*.quantity_kg' => ['required', 'numeric', 'decimal:0,3', 'min:0', 'max:999999999'],
            'add_lot_uuids' => ['sometimes', 'array', 'max:100'],
            'add_lot_uuids.*' => ['required', 'string', 'uuid', 'distinct'],
            'remove_lot_uuids' => ['sometimes', 'array', 'max:100'],
            'remove_lot_uuids.*' => ['required', 'string', 'uuid', 'distinct'],
            'outputs' => ['sometimes', 'array', 'max:50'],
            'outputs.*.kind' => ['required', 'string', Rule::in(WasteTreatmentOutput::KINDS)],
            'outputs.*.description' => ['required', 'string', 'max:300'],
            'outputs.*.quantity' => ['required', 'numeric', 'decimal:0,3', 'gt:0', 'max:999999999'],
            'outputs.*.measurement_unit_id' => ['required', 'integer', Rule::exists('measurement_units', 'id')->where('is_active', true)->whereNull('deleted_at')],
            'outputs.*.destination' => ['sometimes', 'nullable', 'string', 'max:300'],
            ...self::STORAGE_SOURCES_RULES,
        ]);

        return $this->detail(TreatmentExecutionService::update($found, $request->user(), $data, SecurityEventLogger::contextFromRequest($request)), $request, withStorageReturns: true);
    }

    /** Contracts §6 (FR-007): sube una evidencia (multipart `file`). */
    public function storeEvidence(Request $request, string $execution): JsonResponse
    {
        $found = $this->find($request, $execution, 'manage', WasteTreatmentExecutionPolicy::MANAGE_PERMISSION);

        $request->validate(['file' => ['required', 'file', 'max:10240', 'mimes:pdf,jpg,jpeg,png']]);

        $updated = TreatmentExecutionService::addEvidence($found, $request->user(), $request->file('file'), SecurityEventLogger::contextFromRequest($request));

        return $this->detail($updated, $request)->setStatusCode(201);
    }

    /** Contracts §6 (acuerdo con la web): descarga una evidencia; misma policy que el detalle. */
    public function downloadEvidence(Request $request, string $execution, string $file): StreamedResponse
    {
        $found = $this->find($request, $execution, 'view', WasteTreatmentExecutionPolicy::READ_PERMISSION);
        $evidence = $this->evidence($found, $file);

        return Storage::disk($evidence->storage_provider)->download($evidence->storage_path, $evidence->downloadFilename(), [
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => 'sandbox',
        ]);
    }

    /** Contracts §6: quita una evidencia (en proceso). */
    public function destroyEvidence(Request $request, string $execution, string $file): JsonResponse
    {
        $found = $this->find($request, $execution, 'manage', WasteTreatmentExecutionPolicy::MANAGE_PERMISSION);

        if (! $found->isEditable()) {
            throw TreatmentExecutionService::notEditable();
        }

        $updated = TreatmentExecutionService::removeEvidence($found, $request->user(), $this->evidence($found, $file), SecurityEventLogger::contextFromRequest($request));

        return $this->detail($updated, $request);
    }

    /** Contracts §7 (FR-007 a FR-009). */
    public function finalize(Request $request, string $execution): JsonResponse
    {
        $found = $this->find($request, $execution, 'manage', WasteTreatmentExecutionPolicy::MANAGE_PERMISSION);

        $data = $request->validate([
            'expected_version' => ['required', 'integer', 'min:1'],
            'finished_on' => ['required', 'date_format:Y-m-d'],
        ]);

        return $this->detail(TreatmentExecutionService::finalize($found, $request->user(), (int) $data['expected_version'], (string) $data['finished_on'], SecurityEventLogger::contextFromRequest($request)), $request);
    }

    /** Contracts §8 (FR-008, RN-199). */
    public function cancel(Request $request, string $execution): JsonResponse
    {
        $found = $this->find($request, $execution, 'manage', WasteTreatmentExecutionPolicy::MANAGE_PERMISSION);

        $data = $request->validate([
            'expected_version' => ['required', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'max:500'],
        ]);

        return $this->detail(TreatmentExecutionService::cancel($found, $request->user(), (int) $data['expected_version'], (string) $data['reason'], SecurityEventLogger::contextFromRequest($request)), $request, withStorageReturns: true);
    }

    /** Contracts §9 (FR-010); spec 028 (contracts §2, Clarifications 16 y 17): cierre por lote. */
    public function closeBalance(Request $request): JsonResponse
    {
        $actor = $this->gestor($request, WasteTreatmentExecutionPolicy::CLOSE_BALANCE_PERMISSION);

        $data = $request->validate([
            'lot_uuid' => ['required', 'string'],
            'quantity_kg' => ['sometimes', 'nullable', 'numeric', 'decimal:0,3', 'gt:0', 'max:999999999'],
            'justification' => ['required', 'string', 'max:500'],
            // Clarification 22: evidencias del cierre de un agrupado por encima del 5 % (como las de tratamiento).
            'evidences' => ['sometimes', 'array', 'max:10'],
            'evidences.*' => ['file', 'max:10240', 'mimes:pdf,jpg,jpeg,png'],
        ]);
        abort_unless(Str::isUuid($data['lot_uuid']), 404, TreatmentExecutionService::LINE_NOT_FOUND_MESSAGE);

        $balance = TreatmentExecutionService::closeBalance(
            $actor, (string) $data['lot_uuid'], isset($data['quantity_kg']) ? (string) $data['quantity_kg'] : null, (string) $data['justification'],
            SecurityEventLogger::contextFromRequest($request), array_values($request->file('evidences', [])),
        );

        return response()->json(['data' => ['lot_uuid' => (string) $data['lot_uuid'], ...TreatmentExecutionResource::balanceFields($balance)]]);
    }

    /**
     * Spec 028 (Clarification 22): cierres de saldo de un lote con sus
     * evidencias. Gestor dueño y staff (solo lectura); para los demás, el 404
     * idéntico.
     */
    public function lotClosures(Request $request, string $lot): JsonResponse
    {
        $actor = $this->closureReader($request);
        $found = Str::isUuid($lot) ? ReceivedLot::query()->where('uuid', $lot)->first() : null;
        abort_if($found === null || ! $this->ownsLot($actor, $found), 404, ReceivedLot::NOT_FOUND_MESSAGE);

        $closures = WasteTreatmentBalanceClosure::query()
            ->where('received_lot_id', $found->id)
            ->with(['evidences', 'closedBy:id,username,person_id', 'closedBy.person:id,full_name'])
            ->orderBy('created_at')->orderBy('id')
            ->get();

        return response()->json(['data' => $closures->map(fn (WasteTreatmentBalanceClosure $closure) => [
            'uuid' => $closure->uuid,
            'quantity_kg' => TreatmentBalance::kg($closure->quantity_kg),
            'justification' => $closure->justification,
            'closed_at' => $closure->created_at?->toIso8601ZuluString(),
            'closed_by' => ['name' => $closure->closedBy?->person?->full_name ?? $closure->closedBy?->username],
            'evidences' => $closure->evidences->sortBy('id')->values()->map(fn (File $file) => [
                'uuid' => $file->uuid,
                'name' => $file->original_filename,
                'size' => (int) $file->file_size_bytes,
                'uploaded_at' => Carbon::parse($file->pivot->created_at ?? $file->uploaded_at)->toIso8601ZuluString(),
            ])->all(),
        ])->values()->all()]);
    }

    /**
     * Spec 028 (Clarification 22): descarga de una evidencia de cierre, con
     * el patrón de `downloadEvidence()` (adjunto, `nosniff`, `sandbox`).
     * Gestor dueño y staff; para los demás, el 404 idéntico.
     */
    public function downloadClosureEvidence(Request $request, string $closure, string $file): StreamedResponse
    {
        $actor = $this->closureReader($request);
        $found = Str::isUuid($closure) ? WasteTreatmentBalanceClosure::query()->where('uuid', $closure)->first() : null;
        $lot = $found === null ? null : ReceivedLot::query()->find($found->received_lot_id);
        abort_if($lot === null || ! $this->ownsLot($actor, $lot), 404, self::CLOSURE_EVIDENCE_NOT_FOUND);

        $evidence = Str::isUuid($file) ? $found->evidences()->where('files.uuid', $file)->first() : null;
        abort_if($evidence === null, 404, self::CLOSURE_EVIDENCE_NOT_FOUND);

        return Storage::disk($evidence->storage_provider)->download($evidence->storage_path, $evidence->downloadFilename(), [
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => 'sandbox',
        ]);
    }

    /** 403 sin `.read`; el staff con `.read` o el gestor; los demás, 404 (mismo mensaje que la evidencia inexistente). */
    private function closureReader(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor->hasPermission(WasteTreatmentExecutionPolicy::READ_PERMISSION), 403, 'No tiene permiso para esta acción de tratamientos.');
        abort_unless(WasteTreatmentExecutionPolicy::readsAll($actor) || WasteTreatmentExecutionPolicy::actsAsGestor($actor), 404, self::CLOSURE_EVIDENCE_NOT_FOUND);

        return $actor;
    }

    private function ownsLot(User $actor, ReceivedLot $lot): bool
    {
        return WasteTreatmentExecutionPolicy::readsAll($actor) || $lot->gestor_organization_id === $actor->tenant_organization_id;
    }

    /**
     * 403 sin el permiso; 404 si el actor no es un gestor (FR-017: para los
     * demás el contenido no existe).
     */
    private function gestor(Request $request, string $permission): User
    {
        $actor = $request->user();
        abort_unless($actor->hasPermission($permission), 403, 'No tiene permiso para esta acción de tratamientos.');
        abort_unless(WasteTreatmentExecutionPolicy::actsAsGestor($actor), 404, WasteTreatmentExecution::NOT_FOUND_MESSAGE);

        return $actor;
    }

    /**
     * Pendientes y lista: el gestor (404 si no lo es) o el staff de EcoLink
     * en solo lectura (decisión 1, 2026-11-27).
     */
    private function reader(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor->hasPermission(WasteTreatmentExecutionPolicy::READ_PERMISSION), 403, 'No tiene permiso para esta acción de tratamientos.');

        if (WasteTreatmentExecutionPolicy::readsAll($actor)) {
            return $actor;
        }

        abort_unless(WasteTreatmentExecutionPolicy::actsAsGestor($actor), 404, WasteTreatmentExecution::NOT_FOUND_MESSAGE);

        return $actor;
    }

    /**
     * Gestor cuyas filas se muestran: el propio; para el staff, el filtro
     * `gestor_organization_id` o todos (`null`).
     *
     * @param  array<string, mixed>  $data
     */
    private function scopeOf(User $actor, array $data): ?int
    {
        if (WasteTreatmentExecutionPolicy::readsAll($actor)) {
            return isset($data['gestor_organization_id']) ? (int) $data['gestor_organization_id'] : null;
        }

        return (int) $actor->tenant_organization_id;
    }

    private function find(Request $request, string $uuid, string $ability, string $permission): WasteTreatmentExecution
    {
        $actor = $request->user();
        abort_unless($actor->hasPermission($permission), 403, 'No tiene permiso para esta acción de tratamientos.');

        $execution = Str::isUuid($uuid) ? WasteTreatmentExecution::query()->where('uuid', $uuid)->first() : null;
        abort_if($execution === null, 404, WasteTreatmentExecution::NOT_FOUND_MESSAGE);

        Gate::forUser($actor)->authorize($ability, $execution);

        return $execution;
    }

    private function evidence(WasteTreatmentExecution $execution, string $fileUuid): File
    {
        $file = Str::isUuid($fileUuid) ? $execution->evidences()->where('files.uuid', $fileUuid)->first() : null;
        abort_if($file === null, 404, 'La evidencia no existe.');

        return $file;
    }

    private static function bogotaDayStart(string $date): Carbon
    {
        return Carbon::createFromFormat('!Y-m-d', $date, PdfDocumentRenderer::DISPLAY_TIMEZONE)->utc();
    }

    /** @return array<string, mixed> */
    private function meta(LengthAwarePaginator $page, User $actor, ?int $organizationId): array
    {
        $isGestor = WasteTreatmentExecutionPolicy::actsAsGestor($actor);

        return [
            'current_page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
            'per_page' => $page->perPage(),
            'total' => $page->total(),
            'filters' => TreatmentPendingQuery::filterOptions($organizationId, withGestors: WasteTreatmentExecutionPolicy::readsAll($actor)),
            'permissions' => [
                'manage' => $isGestor && $actor->hasPermission(WasteTreatmentExecutionPolicy::MANAGE_PERMISSION),
                'close_balance' => $isGestor && $actor->hasPermission(WasteTreatmentExecutionPolicy::CLOSE_BALANCE_PERMISSION),
            ],
        ];
    }

    /**
     * Spec 027 (contracts §3): crear, editar y anular traen además
     * `storage_returns` (lo que regresó al almacenamiento o a Por ubicar).
     */
    private function detail(WasteTreatmentExecution $execution, Request $request, bool $withStorageReturns = false): JsonResponse
    {
        $resource = new TreatmentExecutionResource(TreatmentExecutionResource::loadFor($execution->fresh()));

        if ($withStorageReturns) {
            $resource->additional(['storage_returns' => StorageTreatmentSources::pullReturns()]);
        }

        return $resource->response($request);
    }
}
