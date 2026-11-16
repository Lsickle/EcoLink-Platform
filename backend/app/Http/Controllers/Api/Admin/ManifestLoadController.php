<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Concerns\LogsSecurityEvents;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreManifestLoadSignatureRequest;
use App\Models\ManifestLoad;
use App\Models\ManifestLoadDeliveryRecipient;
use App\Models\ManifestLoadSignature;
use App\Models\TransportRoute;
use App\Models\TransportSchedule;
use App\Policies\ManifestLoadPolicy;
use App\Services\ManifestLoadDeliveryService;
use App\Services\ManifestLoadIssuer;
use App\Services\ManifestLoadPdfRenderer;
use App\Services\ManifestLoadPresenter;
use App\Services\ManifestLoadSignatureService;
use App\Services\ManifestLoadVersionConflict;
use App\Services\ManifestLoadWorkflowService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Módulo Manifiesto de Cargue (Fase 3) y spec 013 (manifiesto en PDF firmado).
 *
 * Grafo (`ManifestLoadWorkflowSeeder`):
 *   Draft ->(generate)-> Generated ->(firma)-> PartiallySigned ->(firma)->
 *   Signed ->(startTransit, solo flujo viejo, P11)-> InTransit.
 *   Cancelled desde Generated/PartiallySigned (flujo viejo). Voided ("Anulado")
 *   lo dispara solo `ManifestLoadIssuer` (corrección o cancelación, RN-195).
 *
 * Spec 013:
 *   - en un recorrido, el manifiesto lo genera "Recogido" (FR-001); `store()`
 *     queda para programaciones sin recorrido (FR-003, P12) y ya no pide el
 *     firmante (FR-006: se elige al firmar);
 *   - las firmas van por `POST /signatures` con trazo (FR-004 a FR-007,
 *     FR-020); `POST /sign` responde 410;
 *   - las respuestas salen de `ManifestLoadPresenter` (D9/D10, hallazgo 1:
 *     ya no se serializa `items.approvedTreatment`);
 *   - descarga del PDF guardado, reenvío del correo y listado de vencidos.
 */
class ManifestLoadController extends Controller
{
    use LogsSecurityEvents;

    private const MAX_PER_PAGE = 50;

    public function index(Request $request): JsonResponse
    {
        $actor = $request->user();
        abort_unless((new ManifestLoadPolicy)->viewAny($actor), 403, 'No tiene permiso para consultar manifiestos de cargue.');

        $data = $request->validate([
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'status' => ['sometimes', 'nullable', 'string', 'max:50'],
            'retention' => ['sometimes', 'nullable', Rule::in(['active', 'expired'])],
            'organization_id' => ['sometimes', 'nullable', 'integer'],
            'per_page' => ['sometimes', 'integer', 'min:1'],
        ]);

        $manifests = $this->filtered(ManifestLoad::query()->accessibleBy($actor)->withinAssignment($actor), $data, $actor->isPlatformStaff())
            ->with(ManifestLoadPresenter::ROW_RELATIONS)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(min((int) ($data['per_page'] ?? 15), self::MAX_PER_PAGE))
            ->through(fn (ManifestLoad $manifest) => ManifestLoadPresenter::row($manifest));

        return response()->json($manifests);
    }

    /**
     * Spec 013 (FR-022, R6): manifiestos con conservación vencida, incluidos
     * los anulados. Solo el personal de EcoLink. Nada se borra.
     */
    public function retentionExpired(Request $request): JsonResponse
    {
        $actor = $request->user();
        abort_unless((new ManifestLoadPolicy)->viewRetentionExpired($actor), 403, 'Solo el personal de EcoLink consulta los manifiestos con conservación vencida.');

        $data = $request->validate([
            'organization_id' => ['sometimes', 'nullable', 'integer'],
            'year' => ['sometimes', 'nullable', 'integer', 'between:2000,9999'],
            'per_page' => ['sometimes', 'integer', 'min:1'],
        ]);

        $manifests = ManifestLoad::query()
            ->whereNotNull('retention_until')
            ->where(fn (Builder $query) => $query->whereNotNull('pdf_file_id')->orWhereNotNull('voided_at'))
            ->where('retention_until', '<', CarbonImmutable::now(ManifestLoad::RETENTION_TIMEZONE)->toDateString())
            ->when($data['organization_id'] ?? null, fn (Builder $query, $organizationId) => $query->where('carrier_organization_id', $organizationId))
            ->when($data['year'] ?? null, fn (Builder $query, $year) => $query->whereYear('retention_until', $year))
            ->with(ManifestLoadPresenter::ROW_RELATIONS)
            ->orderBy('retention_until')
            ->orderBy('id')
            ->paginate(min((int) ($data['per_page'] ?? 15), self::MAX_PER_PAGE))
            ->through(fn (ManifestLoad $manifest) => ManifestLoadPresenter::row($manifest));

        return response()->json($manifests);
    }

    public function show(Request $request, ManifestLoad $manifestLoad): JsonResponse
    {
        $actor = $request->user();
        abort_unless((new ManifestLoadPolicy)->view($actor, $manifestLoad), 403, 'No tiene acceso a este manifiesto de cargue.');

        return response()->json(['manifest_load' => ManifestLoadPresenter::for($manifestLoad, $actor)]);
    }

    /**
     * Flujo viejo (FR-003, P12): borrador con las cantidades programadas, para
     * programaciones SIN recorrido. El firmante ya no se pide (si llega, se
     * ignora). El número es el consecutivo del transportador (P5).
     */
    public function store(Request $request): JsonResponse
    {
        $actor = $request->user();

        $data = $request->validate([
            'transport_schedule_id' => ['required', 'integer', 'exists:transport_schedules,id'],
            'load_date' => ['sometimes', 'nullable', 'date'],
            'observations' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);

        $transportSchedule = TransportSchedule::query()->with(['transportPersonnel', 'routeStop.transportRoute'])->findOrFail($data['transport_schedule_id']);

        abort_unless((new ManifestLoadPolicy)->create($actor, $transportSchedule), 403, 'No tiene permiso para crear un manifiesto de cargue para esta programación.');

        if ($transportSchedule->routeStop?->transportRoute?->route_kind === TransportRoute::KIND_TRIP) {
            throw ValidationException::withMessages([
                'transport_schedule_id' => ['El manifiesto de esta recolección se genera al marcarla Recogido en el recorrido.'],
            ]);
        }

        if ($transportSchedule->vehicle_id === null || $transportSchedule->transportPersonnel === null) {
            throw ValidationException::withMessages([
                'transport_schedule_id' => ['La programación necesita vehículo y conductor asignados para generar el manifiesto.'],
            ]);
        }

        if ($this->manifestAlreadyActiveForSchedule($transportSchedule->id)) {
            throw ValidationException::withMessages([
                'transport_schedule_id' => ['Ya existe un manifiesto de cargue activo para esta programación de transporte. Cancele el manifiesto anterior antes de crear uno de reemplazo.'],
            ]);
        }

        try {
            $manifestLoad = DB::transaction(fn () => ManifestLoadIssuer::createDraft($transportSchedule, $data['load_date'] ?? null, $data['observations'] ?? null));
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages([
                'transport_schedule_id' => ['Ya existe un manifiesto de cargue activo para esta programación de transporte. Intente nuevamente.'],
            ]);
        }

        $this->logSecurityEvent(
            $request, 'MANIFEST_LOAD_CREATED', 'SUCCESS',
            "Manifiesto de cargue '{$manifestLoad->manifest_number}' creado.", $actor,
            ['manifest_load_id' => $manifestLoad->id, 'carrier_organization_id' => $manifestLoad->carrier_organization_id],
        );

        return response()->json(['manifest_load' => ManifestLoadPresenter::for($manifestLoad->fresh(), $actor)], 201);
    }

    /**
     * Draft -> Generated (flujo viejo): arma la instantánea y el
     * `content_hash` (R1.3). Conserva la autorización del workflow (LOGÍSTICA).
     */
    public function generate(Request $request, ManifestLoad $manifestLoad): JsonResponse
    {
        $actor = $request->user();
        abort_unless((new ManifestLoadPolicy)->manage($actor, $manifestLoad), 403, 'No tiene acceso a este manifiesto de cargue.');

        if ($manifestLoad->statusCode() !== ManifestLoad::STATUS_DRAFT) {
            throw ValidationException::withMessages([
                'manifest_status' => ['Solo se puede generar un manifiesto en estado Borrador.'],
            ]);
        }

        $manifestLoad = DB::transaction(function () use ($manifestLoad, $actor) {
            $locked = ManifestLoad::query()->whereKey($manifestLoad->id)->lockForUpdate()->firstOrFail();

            return ManifestLoadIssuer::generate($locked, $actor, authorizeActor: true);
        });

        $this->logSecurityEvent(
            $request, 'MANIFEST_LOAD_GENERATED', 'SUCCESS',
            "Manifiesto de cargue '{$manifestLoad->manifest_number}' generado.", $actor,
            ['manifest_load_id' => $manifestLoad->id, 'carrier_organization_id' => $manifestLoad->carrier_organization_id],
        );

        return response()->json(['manifest_load' => ManifestLoadPresenter::for($manifestLoad->fresh(), $actor)]);
    }

    /**
     * RN-193: no hay tránsito sin firma completa. Solo flujo viejo (P11): en
     * un recorrido el manifiesto queda Firmado.
     */
    public function startTransit(Request $request, ManifestLoad $manifestLoad): JsonResponse
    {
        $actor = $request->user();
        abort_unless((new ManifestLoadPolicy)->manage($actor, $manifestLoad), 403, 'No tiene acceso a este manifiesto de cargue.');
        // P11 (revisión de código): en un recorrido el manifiesto queda Firmado.
        $this->assertLegacyFlow($manifestLoad, 'En un recorrido el manifiesto queda Firmado: no pasa a En tránsito.');

        if ($manifestLoad->statusCode() !== ManifestLoad::STATUS_SIGNED || $manifestLoad->pdf_file_id === null
            || $manifestLoad->generator_signed_at === null || $manifestLoad->driver_signed_at === null) {
            throw ValidationException::withMessages([
                'manifest_status' => ['No puede iniciarse el tránsito sin que ambas firmas (encargado y conductor) estén completas.'],
            ]);
        }

        $manifestLoad = ManifestLoadWorkflowService::transition($manifestLoad, $actor, ManifestLoad::STATUS_IN_TRANSIT, attributes: ['version' => $manifestLoad->version + 1]);

        $this->logSecurityEvent(
            $request, 'MANIFEST_LOAD_IN_TRANSIT', 'SUCCESS',
            "Manifiesto de cargue '{$manifestLoad->manifest_number}' inició tránsito.", $actor,
            ['manifest_load_id' => $manifestLoad->id, 'carrier_organization_id' => $manifestLoad->carrier_organization_id],
        );

        return response()->json(['manifest_load' => ManifestLoadPresenter::for($manifestLoad->fresh(), $actor)]);
    }

    /** Spec 013 (contracts): la firma sin trazo se retiró. Se borra al cerrar. */
    public function sign(): JsonResponse
    {
        return response()->json(['message' => 'Use /signatures.'], Response::HTTP_GONE);
    }

    /**
     * Spec 013 (FR-004 a FR-008, FR-020; R3). Ver `ManifestLoadSignatureService`.
     */
    public function storeSignature(StoreManifestLoadSignatureRequest $request, ManifestLoad $manifestLoad): JsonResponse
    {
        $actor = $request->user();
        abort_unless((new ManifestLoadPolicy)->view($actor, $manifestLoad), 403, 'No tiene acceso a este manifiesto de cargue.');

        try {
            $outcome = ManifestLoadSignatureService::record($manifestLoad, $actor, $request->validated(), $request->ip(), $request->userAgent());
        } catch (ManifestLoadVersionConflict $conflict) {
            return response()->json([
                'message' => $conflict->getMessage(),
                'manifest_load' => ManifestLoadPresenter::for($conflict->manifestLoad->fresh(), $actor),
            ], 409);
        } catch (UniqueConstraintViolationException) {
            // Red de seguridad: UNIQUE (manifest_load_id, signer_role).
            return response()->json([
                'message' => 'El manifiesto cambió mientras lo firmaba. Recárguelo e intente de nuevo.',
                'manifest_load' => ManifestLoadPresenter::for($manifestLoad->fresh(), $actor),
            ], 409);
        }

        $role = $request->validated('role');
        $signed = $outcome->manifestLoad;
        // Spec 016 (aclaración 18, T020; revisión de seguridad N1): el modo es
        // el de la firma guardada y lo que habilitó la remota (un reemplazo
        // o el tramo de reasignación) lo decidió el servicio dentro de la
        // transacción; no se recalcula tras el commit.
        $metadata = ['manifest_load_id' => $signed->id, 'signer_role' => $role, 'capture_mode' => $outcome->signature->capture_mode, 'status' => $signed->statusCode()];

        if ($outcome->remoteEnabledBy !== null) {
            $metadata['remote_enabled_by'] = $outcome->remoteEnabledBy;
        }

        if ($outcome->remoteEnabledBySegmentId !== null) {
            $metadata['remote_enabled_by_segment_id'] = $outcome->remoteEnabledBySegmentId;
        }

        // Sin la imagen ni el documento completo del firmante.
        $this->logSecurityEvent(
            $request, 'MANIFEST_LOAD_SIGNED', 'SUCCESS',
            "Manifiesto de cargue '{$signed->manifest_number}' firmado ({$role}).", $actor, $metadata,
        );

        return response()->json(['manifest_load' => ManifestLoadPresenter::for($signed->fresh(), $actor)]);
    }

    /**
     * Spec 013 (US1-5, SC-003, R7.4): sirve los bytes guardados, nunca
     * regenera. 404 sin PDF; 409 si los bytes no coinciden con su huella.
     */
    public function pdf(Request $request, ManifestLoad $manifestLoad): Response
    {
        $actor = $request->user();
        abort_unless((new ManifestLoadPolicy)->view($actor, $manifestLoad), 403, 'No tiene acceso a este manifiesto de cargue.');

        $file = $manifestLoad->pdfFile;
        abort_if($file === null, 404, 'El manifiesto todavía no tiene PDF: se genera al completar las dos firmas.');

        // Cuarta ronda (M2): contra `pdf_sha256` (bajo el trigger) y la fila `files`.
        $bytes = ManifestLoadPdfRenderer::verifiedBytes($manifestLoad);

        if ($bytes === null) {
            report(new \RuntimeException("Integridad del PDF del manifiesto {$manifestLoad->id} no verificada."));

            return response()->json(['message' => 'El PDF guardado no coincide con su huella. Se reportó el incidente.'], 409);
        }

        $this->logSecurityEvent(
            $request, 'MANIFEST_LOAD_PDF_DOWNLOADED', 'SUCCESS',
            "PDF del manifiesto de cargue '{$manifestLoad->manifest_number}' descargado.", $actor,
            ['manifest_load_id' => $manifestLoad->id, 'file_id' => $file->id],
        );

        $filename = (preg_replace('/[^A-Za-z0-9._-]/', '_', (string) $manifestLoad->manifest_number) ?: 'manifiesto').'.pdf';

        return response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
            'X-Document-Hash' => (string) $manifestLoad->document_hash,
        ]);
    }

    /**
     * Spec 013 (FR-017, US3-3, US3-4, R5.6, P7): reenvío del PDF firmado.
     */
    public function resend(Request $request, ManifestLoad $manifestLoad): JsonResponse
    {
        $actor = $request->user();
        abort_unless((new ManifestLoadPolicy)->resend($actor, $manifestLoad), 403, 'No tiene permiso para reenviar este manifiesto.');

        $data = $request->validate(['recipient_id' => ['sometimes', 'nullable', 'integer']]);

        if ($manifestLoad->pdf_file_id === null) {
            throw ValidationException::withMessages(['manifest_status' => ['El manifiesto todavía no tiene el PDF firmado.']]);
        }

        $recipient = null;

        if (! empty($data['recipient_id'])) {
            $recipient = ManifestLoadDeliveryRecipient::query()
                ->whereKey($data['recipient_id'])
                ->whereHas('delivery', fn (Builder $query) => $query->where('manifest_load_id', $manifestLoad->id))
                ->first();

            if ($recipient === null || $recipient->email === null) {
                throw ValidationException::withMessages(['recipient_id' => ['El destinatario indicado no es de este manifiesto o no tiene correo.']]);
            }
        }

        $delivery = ManifestLoadDeliveryService::resend($manifestLoad, $actor, $recipient);

        $this->logSecurityEvent(
            $request, 'MANIFEST_LOAD_RESENT', 'SUCCESS',
            "Reenvío del manifiesto de cargue '{$manifestLoad->manifest_number}'.", $actor,
            ['manifest_load_id' => $manifestLoad->id, 'delivery_id' => $delivery->id, 'recipient_id' => $recipient?->id],
        );

        $presented = collect(ManifestLoadPresenter::for($manifestLoad->fresh(), $actor)['deliveries'])->firstWhere('id', $delivery->id);

        return response()->json(['delivery' => $presented], 201);
    }

    /**
     * -> Cancelled, alcanzable SOLO desde Generated/PartiallySigned (flujo
     * viejo antes de firmar, P2).
     */
    public function cancel(Request $request, ManifestLoad $manifestLoad): JsonResponse
    {
        $actor = $request->user();
        abort_unless((new ManifestLoadPolicy)->cancel($actor, $manifestLoad), 403, 'No tiene acceso a este manifiesto de cargue.');
        // P2 (revisión de código): "Cancelado" es solo del flujo viejo; en un
        // recorrido el manifiesto se anula al corregir o cancelar la recolección.
        $this->assertLegacyFlow($manifestLoad, 'Un manifiesto de recorrido no se cancela a mano: se anula al corregir las cantidades o al cancelar la recolección.');

        $manifestLoad = ManifestLoadWorkflowService::transition($manifestLoad, $actor, ManifestLoad::STATUS_CANCELLED, attributes: ['version' => $manifestLoad->version + 1]);

        $this->logSecurityEvent(
            $request, 'MANIFEST_LOAD_CANCELLED', 'SUCCESS',
            "Manifiesto de cargue '{$manifestLoad->manifest_number}' cancelado.", $actor,
            ['manifest_load_id' => $manifestLoad->id, 'carrier_organization_id' => $manifestLoad->carrier_organization_id],
        );

        return response()->json(['manifest_load' => ManifestLoadPresenter::for($manifestLoad->fresh(), $actor)]);
    }

    /**
     * @param  Builder<ManifestLoad>  $query
     * @param  array<string, mixed>  $data
     * @return Builder<ManifestLoad>
     */
    private function filtered(Builder $query, array $data, bool $isStaff): Builder
    {
        $today = CarbonImmutable::now(ManifestLoad::RETENTION_TIMEZONE)->toDateString();

        return $query
            ->when($isStaff && ! empty($data['organization_id']), fn (Builder $query) => $query->where('carrier_organization_id', $data['organization_id']))
            ->when(! empty($data['search']), fn (Builder $query) => $query->where('manifest_number', 'ILIKE', '%'.addcslashes((string) $data['search'], '%_\\').'%'))
            ->when(! empty($data['status']), fn (Builder $query) => $query->whereHas('manifestStatus', fn (Builder $query) => $query->where('code', $data['status'])))
            ->when(($data['retention'] ?? null) === 'expired', fn (Builder $query) => $query->whereNotNull('retention_until')->where('retention_until', '<', $today))
            ->when(($data['retention'] ?? null) === 'active', fn (Builder $query) => $query->where(fn (Builder $query) => $query->whereNull('retention_until')->orWhere('retention_until', '>=', $today)));
    }

    /** P2/P11: acciones manuales solo del flujo viejo (programaciones sin recorrido). */
    private function assertLegacyFlow(ManifestLoad $manifestLoad, string $message): void
    {
        if ($manifestLoad->transport_route_stop_id !== null) {
            throw ValidationException::withMessages(['manifest_status' => [$message]]);
        }
    }

    private function manifestAlreadyActiveForSchedule(int $transportScheduleId): bool
    {
        return ManifestLoad::query()
            ->where('transport_schedule_id', $transportScheduleId)
            ->where('is_active', true)
            ->exists();
    }
}
