<?php

namespace App\Http\Controllers\Api\Admin;

use App\Exceptions\CodedUnprocessable;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AnnulWeightDistributionRequest;
use App\Http\Requests\Admin\ImportWeightDistributionRequest;
use App\Http\Requests\Admin\SaveWeightDistributionRequest;
use App\Http\Resources\WeightDistributionResource;
use App\Http\Resources\WeightDistributionRowResource;
use App\Models\UnloadReception;
use App\Models\User;
use App\Models\WeightDistribution;
use App\Policies\WeightDistributionPolicy;
use App\Services\SecurityEventLogger;
use App\Services\WeightDistribution\WeightDistributionImporter;
use App\Services\WeightDistribution\WeightDistributionInboxQuery;
use App\Services\WeightDistribution\WeightDistributionReadiness;
use App\Services\WeightDistribution\WeightDistributionService;
use App\Services\WeightDistribution\WeightDistributionTemplate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Spec 020 (US1, T016, y US3, T025b; contracts §1b a §4; CU-073.8): distribución de pesos de
 * un descargue.
 *
 * Orden de las respuestas (FR-017, FR-018):
 *   1. sin el permiso del endpoint (`.read` para ver, `.manage` para
 *      actuar) → 403, antes de buscar nada;
 *   2. no visible, inexistente o uuid mal formado → el mismo 404
 *      (`WeightDistribution::findVisibleOrFail`);
 *   3. confirmada y el actor podría gestionarla → 422 `CONFIRMED_IMMUTABLE`;
 *   4. `WeightDistributionPolicy::manage()` → 403 (staff, receptora, rol
 *      fuera de la transición, modo AUTOMATIC);
 *   5. el servicio, con la fila bloqueada: 422/409 de negocio.
 */
class WeightDistributionController extends Controller
{
    /**
     * Contracts §1 (T040, FR-020, R10): bandeja por pestaña (por defecto
     * `pending`), con los conteos de las cuatro en `meta.counts`. Una pestaña
     * que el actor no tiene (la receptora en `pending`) llega vacía; solo una
     * pestaña desconocida es 422.
     */
    public function index(Request $request): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor->hasPermission(WeightDistributionPolicy::READ_PERMISSION), 403, 'No tiene permiso para consultar distribuciones de pesos.');

        $data = $request->validate([
            'tab' => ['sometimes', 'string', Rule::in(WeightDistributionInboxQuery::TABS)],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ]);
        $tab = $data['tab'] ?? WeightDistributionInboxQuery::TAB_PENDING;

        return $actor->rememberingPermissions(function () use ($actor, $tab, $data, $request) {
            $page = WeightDistributionInboxQuery::order(WeightDistributionInboxQuery::withRowColumns(WeightDistributionInboxQuery::tab($actor, $tab)))
                ->with(WeightDistributionRowResource::RELATIONS)
                ->paginate((int) ($data['per_page'] ?? 15));

            return response()->json([
                'data' => $page->getCollection()->map(fn (UnloadReception $reception) => (new WeightDistributionRowResource($reception))->forTab($tab)->resolve($request))->values()->all(),
                'meta' => [
                    'current_page' => $page->currentPage(),
                    'last_page' => $page->lastPage(),
                    'per_page' => $page->perPage(),
                    'total' => $page->total(),
                    'counts' => WeightDistributionInboxQuery::counts($actor),
                ],
            ]);
        });
    }

    /** Contracts §2. */
    public function show(Request $request, string $distribution): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor->hasPermission(WeightDistributionPolicy::READ_PERMISSION), 403, 'No tiene permiso para consultar distribuciones de pesos.');

        return $this->detail(WeightDistribution::findVisibleOrFail($distribution, $actor), $request);
    }

    /** Contracts §3: guardar el borrador (reemplazo completo). */
    public function update(SaveWeightDistributionRequest $request, string $distribution): JsonResponse
    {
        $actor = $request->user();
        $found = $this->manageable($distribution, $actor);

        $saved = WeightDistributionService::saveDraft(
            $found, $actor,
            $request->integer('expected_version'),
            $request->validated('cells'),
            SecurityEventLogger::contextFromRequest($request),
        );

        return $this->detail($saved, $request);
    }

    /** Contracts §4. */
    public function confirm(Request $request, string $distribution): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor->hasPermission(WeightDistributionPolicy::MANAGE_PERMISSION), 403, 'No tiene permiso para gestionar distribuciones de pesos.');

        $data = $request->validate(['expected_version' => ['required', 'integer', 'min:1']]);
        $found = $this->manageable($distribution, $actor);

        $confirmed = WeightDistributionService::confirm($found, $actor, (int) $data['expected_version'], SecurityEventLogger::contextFromRequest($request));

        return $this->detail($confirmed, $request);
    }

    /**
     * Contracts §4b (T055, FR-025, Clarification 21): anular una confirmada.
     * Sin `.annul`, 403 antes de buscar (la petición); no visible, el mismo
     * 404; quien podría anularla salvo por el estado pasa al servicio (422
     * `NOT_CONFIRMED` / `ALREADY_ANNULLED`, 409); los demás (staff,
     * receptora, rol fuera de la transición), 403 de
     * `WeightDistributionPolicy::annul()`. La respuesta es el detalle de la
     * anulada (`replaced_by_uuid` null hasta que corra la preparación).
     */
    public function annul(AnnulWeightDistributionRequest $request, string $distribution): JsonResponse
    {
        $actor = $request->user();
        $found = WeightDistribution::findVisibleOrFail($distribution, $actor);

        if (! WeightDistributionPolicy::mayAnnulIgnoringState($actor, $found)) {
            Gate::forUser($actor)->authorize('annul', $found);
        }

        $annulled = WeightDistributionService::annul(
            $found, $actor,
            $request->integer('expected_version'),
            (string) $request->validated('reason'),
            SecurityEventLogger::contextFromRequest($request),
        );

        return $this->detail($annulled->fresh(), $request);
    }

    /**
     * Contracts §1b (T025b, FR-024): "Solicitar distribución". Prepara de
     * forma síncrona e idempotente con `WeightDistributionReadiness`: 201 si
     * la crea (AUTOMATIC llega CONFIRMED), 200 si ya existía, 422 `NOT_READY`
     * si el descargue todavía no tiene base. Sin `.manage`, 403 antes de
     * buscar; descargue no visible, el mismo 404; staff o receptora, 403.
     */
    public function request(Request $request, WeightDistributionReadiness $readiness, string $reception): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor->hasPermission(WeightDistributionPolicy::MANAGE_PERMISSION), 403, 'No tiene permiso para gestionar distribuciones de pesos.');

        $found = Str::isUuid($reception) ? UnloadReception::query()->where('uuid', $reception)->first() : null;
        abort_if($found === null, 404, WeightDistributionPolicy::RECEPTION_NOT_FOUND_MESSAGE);
        Gate::forUser($actor)->authorize('request', [WeightDistribution::class, $found]);

        $context = SecurityEventLogger::contextFromRequest($request);
        $result = $readiness->evaluate($found, $actor, $context);
        $outcome = $result['distribution'] === null ? WeightDistributionReadiness::NOT_READY : ($result['created'] ? 'CREATED' : 'EXISTING');

        SecurityEventLogger::log($context, 'WEIGHT_DISTRIBUTION_REQUESTED', $result['distribution'] === null ? 'FAILURE' : 'SUCCESS', 'Solicitud de la distribución de pesos de un descargue.', $actor, [
            'unload_reception_id' => $found->id,
            'weight_distribution_id' => $result['distribution']?->id,
            'outcome' => $outcome,
            'acting_organization_id' => $actor->tenant_organization_id,
        ]);

        if ($result['distribution'] === null) {
            throw CodedUnprocessable::because(WeightDistributionReadiness::NOT_READY, 'reception', 'El descargue todavía no se puede distribuir: debe estar cerrado y con todos sus grupos con base (conciliaciones acordadas).');
        }

        return $this->detail($result['distribution'], $request)->setStatusCode($result['created'] ? 201 : 200);
    }

    /**
     * Contracts §5 (T033, FR-013, R7): la plantilla .xlsx pre-llenada. Mismo
     * orden que guardar: sin `.manage`, 403; no visible, 404; confirmada,
     * 422 `CONFIRMED_IMMUTABLE`; sin poder gestionarla, 403.
     */
    public function template(Request $request, string $distribution): StreamedResponse
    {
        $actor = $request->user();
        abort_unless($actor->hasPermission(WeightDistributionPolicy::MANAGE_PERMISSION), 403, 'No tiene permiso para gestionar distribuciones de pesos.');

        $found = $this->manageable($distribution, $actor);
        $spreadsheet = WeightDistributionTemplate::build($found, $actor);

        return response()->streamDownload(
            fn () => (new Xlsx($spreadsheet))->save('php://output'),
            WeightDistributionTemplate::filename($found, $actor),
            ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
        );
    }

    /**
     * Contracts §6 (T033, FR-014, FR-015): carga de la plantilla. Mismo orden
     * de respuestas que guardar; el importador valida el archivo entero y, si
     * es válido, reemplaza el borrador.
     */
    public function import(ImportWeightDistributionRequest $request, WeightDistributionImporter $importer, string $distribution): JsonResponse
    {
        $actor = $request->user();
        $found = $this->manageable($distribution, $actor);

        $result = $importer->import($found, $actor, $request->file('file'), SecurityEventLogger::contextFromRequest($request));
        $import = $result['import'];

        return response()->json(['data' => [
            'import' => ['uuid' => $import->uuid, 'status' => $import->status, 'error_count' => $import->error_count],
            'distribution' => (new WeightDistributionResource(WeightDistributionResource::loadFor($result['distribution'])))->resolve($request),
        ]]);
    }

    private function manageable(string $uuid, User $actor): WeightDistribution
    {
        $distribution = WeightDistribution::findVisibleOrFail($uuid, $actor);

        if ($distribution->isConfirmed() && WeightDistributionPolicy::mayActOn($actor, $distribution)) {
            throw WeightDistributionService::immutable();
        }

        Gate::forUser($actor)->authorize('manage', $distribution);

        return $distribution;
    }

    private function detail(WeightDistribution $distribution, Request $request): JsonResponse
    {
        return (new WeightDistributionResource(WeightDistributionResource::loadFor($distribution)))->response($request);
    }
}
