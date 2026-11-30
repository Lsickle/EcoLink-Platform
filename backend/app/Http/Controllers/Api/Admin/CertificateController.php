<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\CertificateNoteRequest;
use App\Http\Requests\Admin\IssueCertificateRequest;
use App\Http\Requests\Admin\RevokeCertificateRequest;
use App\Http\Requests\Admin\SaveCertificateRequest;
use App\Http\Resources\CertificateResource;
use App\Http\Resources\CertificateRowResource;
use App\Models\Certificate;
use App\Models\CertificateDownload;
use App\Models\User;
use App\Policies\CertificatePolicy;
use App\Services\Certificates\CertificateDeliveryService;
use App\Services\Certificates\CertificateInboxQuery;
use App\Services\Certificates\CertificateLotAvailability;
use App\Services\Certificates\CertificatePdfRenderer;
use App\Services\Certificates\CertificateService;
use App\Services\Certificates\ThirdPartyInboxQuery;
use App\Services\SecurityEventLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Spec 021 (T018, T026, T027; contracts §1 a §6; CU-042 a CU-044):
 * certificados de tratamiento y disposición.
 *
 * Orden de las respuestas (como la spec 020):
 *   1. sin el permiso del endpoint (`.read` para ver y descargar, `.manage`
 *      para actuar) → 403, antes de buscar nada;
 *   2. no visible, inexistente o uuid mal formado → el mismo 404
 *      (`Certificate::findVisibleOrFail`);
 *   3. si el actor podría actuar salvo por el estado → el servicio responde
 *      el 422 con código (`NOT_DRAFT`, `INVALID_DELIVERY_STATE`, …);
 *   4. si no, la policy → 403;
 *   5. el servicio, con la fila bloqueada: 422/409 de negocio.
 */
class CertificateController extends Controller
{
    /**
     * Contracts §1 (T027, FR-018): bandeja por pestaña de la perspectiva del
     * actor (sin `tab`, la primera), con los conteos de sus pestañas. Una
     * pestaña de otra perspectiva llega vacía; una desconocida, 422.
     */
    public function index(Request $request): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor->hasPermission(CertificatePolicy::READ_PERMISSION), 403, 'No tiene permiso para consultar certificados.');

        $data = $request->validate([
            'tab' => ['sometimes', 'string', Rule::in(CertificateInboxQuery::TABS)],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
            'generator_id' => ['sometimes', 'integer', 'min:1'],
            'branch_id' => ['sometimes', 'integer', 'min:1'],
            'service_request_id' => ['sometimes', 'integer', 'min:1'],
            'service_request_code' => ['sometimes', 'string', 'max:100'],
            'waste_id' => ['sometimes', 'integer', 'min:1'],
            'from' => ['sometimes', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'date_format:Y-m-d'],
            // Spec 028 (FR-012, contracts §3): solo borradores listos para emitir.
            'ready_to_issue' => ['sometimes', 'boolean'],
        ]);

        return $actor->rememberingPermissions(function () use ($actor, $data, $request) {
            $perspectives = CertificateInboxQuery::perspectivesOf($actor);
            $tab = $data['tab'] ?? CertificateInboxQuery::tabsForAll($perspectives)[0];
            $filters = array_intersect_key($data, array_flip(CertificateInboxQuery::FILTERS));

            $perPage = (int) ($data['per_page'] ?? 15);

            if ($tab === 'third_party') {
                // US5 (T039): una fila por solicitud con certificado del tercero.
                $page = ThirdPartyInboxQuery::rows($actor, $perspectives, $filters)->paginate($perPage);
                $rows = ThirdPartyInboxQuery::present($page->getCollection(), $actor, $perspectives);
            } else {
                $page = CertificateInboxQuery::order(CertificateInboxQuery::withRowColumns(CertificateInboxQuery::tab($actor, $perspectives, $tab, $filters)))
                    ->with(CertificateRowResource::RELATIONS)
                    ->paginate($perPage);
                // Spec 029 (code-review 7): la huella de los borradores firmados, de una vez para la página.
                $hashes = CertificateService::draftContentHashes($page->getCollection()->filter(fn (Certificate $certificate) => $certificate->isDraft() && $certificate->signatures->isNotEmpty())->pluck('id')->all());
                $rows = $page->getCollection()->map(fn (Certificate $certificate) => (new CertificateRowResource($certificate))->withDraftContentHash($hashes[$certificate->id] ?? null)->resolve($request))->values()->all();

                // Spec 028 (FR-012): en borradores, si hoy se puede emitir.
                if ($tab === 'drafts') {
                    $ready = CertificateLotAvailability::readyCertificateIds($page->getCollection()->pluck('id')->all());
                    $rows = array_map(fn (array $row, Certificate $certificate) => [...$row, 'ready_to_issue' => in_array($certificate->id, $ready, true)], $rows, $page->getCollection()->values()->all());
                }
            }

            return response()->json([
                'data' => $rows,
                'meta' => [
                    'current_page' => $page->currentPage(),
                    'last_page' => $page->lastPage(),
                    'per_page' => $page->perPage(),
                    'total' => $page->total(),
                    'perspective' => $perspectives[0],
                    'perspectives' => $perspectives,
                    'counts' => CertificateInboxQuery::counts($actor, $perspectives, $filters),
                    // Spec 028 (B6): el filtro "listos para emitir" evalúa hasta un límite de borradores.
                    ...($tab === 'drafts' && filter_var($filters['ready_to_issue'] ?? false, FILTER_VALIDATE_BOOLEAN) ? [
                        'ready_to_issue_limit' => CertificateInboxQuery::$readyToIssueLimit,
                        'ready_to_issue_truncated' => CertificateInboxQuery::readyToIssueTruncated($actor, $perspectives, $filters),
                    ] : []),
                ],
            ]);
        });
    }

    /** Contracts §1b: opciones de los filtros, solo de lo visible. */
    public function filters(Request $request): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor->hasPermission(CertificatePolicy::READ_PERMISSION), 403, 'No tiene permiso para consultar certificados.');

        return response()->json(['data' => CertificateInboxQuery::filterOptions($actor)]);
    }

    /** Contracts §2. */
    public function show(Request $request, string $certificate): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor->hasPermission(CertificatePolicy::READ_PERMISSION), 403, 'No tiene permiso para consultar certificados.');

        return $this->detail(Certificate::findVisibleOrFail($certificate, $actor), $request);
    }

    /** Contracts §3 (FR-005, Clarification 29): guardar el borrador. */
    public function update(SaveCertificateRequest $request, string $certificate): JsonResponse
    {
        $actor = $request->user();
        $found = $this->draftFor($certificate, $actor, 'edit', CertificatePolicy::mayEditIgnoringState(...));

        $saved = CertificateService::saveDraft(
            $found, $actor,
            $request->integer('expected_version'),
            $request->validated('items'),
            SecurityEventLogger::contextFromRequest($request),
        );

        return $this->detail($saved, $request);
    }

    /**
     * Contracts §4 (FR-007 a FR-010) y spec 029 (FR-003 a FR-005): firmar una
     * casilla; la última emite. Sin el permiso de la casilla, 403; casilla ya
     * firmada, 422 `SLOT_ALREADY_SIGNED` (servicio).
     */
    public function issue(IssueCertificateRequest $request, string $certificate): JsonResponse
    {
        $actor = $request->user();
        $found = $this->draftFor($certificate, $actor, 'issue', CertificatePolicy::mayIssueIgnoringState(...));
        $slot = (string) $request->validated('slot');
        Gate::forUser($actor)->authorize('signSlot', [$found, $slot]);

        $issued = CertificateService::sign($found, $actor, [
            'expected_version' => $request->integer('expected_version'),
            'slot' => $slot,
            'signature' => (string) $request->validated('signature'),
            'content_hash' => $request->validated('content_hash'),
        ], SecurityEventLogger::contextFromRequest($request));

        return $this->detail($issued, $request);
    }

    /** Contracts §6 (FR-014): el Subgestor habilita para el generador. */
    public function enable(Request $request, string $certificate): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor->hasPermission(CertificatePolicy::MANAGE_PERMISSION), 403, 'No tiene permiso para gestionar certificados.');
        $data = $request->validate(['expected_version' => ['required', 'integer', 'min:1']]);
        $found = $this->deliverable($certificate, $actor, 'enable', CertificatePolicy::mayDeliverIgnoringState(...));

        return $this->detail(CertificateDeliveryService::enable($found, $actor, (int) $data['expected_version'], SecurityEventLogger::contextFromRequest($request)), $request);
    }

    /** Contracts §6 (FR-014, Clarification 23): el Subgestor retiene con nota. */
    public function retain(CertificateNoteRequest $request, string $certificate): JsonResponse
    {
        $actor = $request->user();
        $found = $this->deliverable($certificate, $actor, 'retain', CertificatePolicy::mayDeliverIgnoringState(...));

        return $this->detail(CertificateDeliveryService::retain($found, $actor, $request->integer('expected_version'), (string) $request->validated('note'), SecurityEventLogger::contextFromRequest($request)), $request);
    }

    /** Contracts §6 (FR-014): el Subgestor pide corrección al gestor. */
    public function requestCorrection(CertificateNoteRequest $request, string $certificate): JsonResponse
    {
        $actor = $request->user();
        $found = $this->deliverable($certificate, $actor, 'requestCorrection', CertificatePolicy::mayDeliverIgnoringState(...));

        return $this->detail(CertificateDeliveryService::requestCorrection($found, $actor, $request->integer('expected_version'), (string) $request->validated('note'), SecurityEventLogger::contextFromRequest($request)), $request);
    }

    /** Contracts §6 (FR-015, Clarification 26): el gestor responde sin revocar. */
    public function answerCorrection(CertificateNoteRequest $request, string $certificate): JsonResponse
    {
        $actor = $request->user();
        $found = $this->deliverable($certificate, $actor, 'answerCorrection', CertificatePolicy::mayAnswerCorrectionIgnoringState(...));

        return $this->detail(CertificateDeliveryService::answerCorrection($found, $actor, $request->integer('expected_version'), (string) $request->validated('note'), SecurityEventLogger::contextFromRequest($request)), $request);
    }

    /**
     * Contracts §7 (FR-020, FR-021, D-CER-04): revocar con motivo; nace el
     * borrador de la nueva versión en la misma transacción. Sin
     * `certificates.revoke`, 403 (el FormRequest); no visible, 404; quien
     * podría revocar salvo por el estado, 422 `NOT_ISSUED` del
     * servicio; los demás, 403 de la policy.
     */
    public function revoke(RevokeCertificateRequest $request, string $certificate): JsonResponse
    {
        $actor = $request->user();
        $found = Certificate::findVisibleOrFail($certificate, $actor);

        if (! CertificatePolicy::mayRevokeIgnoringState($actor, $found)) {
            Gate::forUser($actor)->authorize('revoke', $found);
        }

        $revoked = CertificateService::revoke(
            $found, $actor,
            $request->integer('expected_version'),
            (string) $request->validated('reason'),
            SecurityEventLogger::contextFromRequest($request),
        );

        return $this->detail($revoked, $request);
    }

    /**
     * Contracts §5 (FR-019, RN-136): el PDF emitido, verificado contra su
     * huella; cada descarga queda en `certificate_downloads` y en la
     * auditoría. Un borrador, o un generador sin habilitar, el mismo 404.
     */
    public function pdf(Request $request, string $certificate): Response|JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor->hasPermission(CertificatePolicy::READ_PERMISSION), 403, 'No tiene permiso para consultar certificados.');

        $found = Certificate::findVisibleOrFail($certificate, $actor);
        Gate::forUser($actor)->authorize('download', $found);

        $bytes = CertificatePdfRenderer::verifiedBytes($found->loadMissing('pdfFile'));

        if ($bytes === null) {
            report(new \RuntimeException("Integridad del PDF del certificado {$found->id} no verificada."));

            return response()->json(['message' => 'El PDF guardado no coincide con su huella. Se reportó el incidente.'], 409);
        }

        DB::transaction(function () use ($found, $actor, $request) {
            CertificateDownload::query()->create([
                'certificate_id' => $found->id,
                'user_id' => $actor->id,
                'organization_id' => $actor->tenant_organization_id,
            ]);

            SecurityEventLogger::log(SecurityEventLogger::contextFromRequest($request), 'CERTIFICATE_DOWNLOADED', 'SUCCESS', 'PDF del certificado descargado.', $actor, [
                'certificate_id' => $found->id,
                'file_id' => $found->pdf_file_id,
                'acting_organization_id' => $actor->tenant_organization_id,
            ]);
        });

        $filename = (preg_replace('/[^A-Za-z0-9._-]/', '_', (string) $found->certificate_code) ?: 'certificado').'.pdf';

        return response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /**
     * Emitido sobre el que el actor puede `$ability` de entrega; quien podría
     * salvo por el estado pasa al servicio (422 `NOT_ISSUED` /
     * `INVALID_DELIVERY_STATE`); los demás, 403 de la policy.
     *
     * @param  callable(User, Certificate): bool  $mayIgnoringState
     */
    private function deliverable(string $uuid, User $actor, string $ability, callable $mayIgnoringState): Certificate
    {
        $found = Certificate::findVisibleOrFail($uuid, $actor);

        if (! $mayIgnoringState($actor, $found)) {
            Gate::forUser($actor)->authorize($ability, $found);
        }

        return $found;
    }

    /**
     * Borrador sobre el que el actor puede `$ability`; un emitido responde
     * 422 `NOT_DRAFT` a quien podría sobre un borrador.
     *
     * @param  callable(User, Certificate): bool  $mayIgnoringState
     */
    private function draftFor(string $uuid, User $actor, string $ability, callable $mayIgnoringState): Certificate
    {
        $found = Certificate::findVisibleOrFail($uuid, $actor);

        if (! $found->isDraft() && $mayIgnoringState($actor, $found)) {
            throw CertificateService::notDraft();
        }

        Gate::forUser($actor)->authorize($ability, $found);

        return $found;
    }

    private function detail(Certificate $certificate, Request $request): JsonResponse
    {
        return (new CertificateResource(CertificateResource::loadFor($certificate->fresh())))->response($request);
    }
}
