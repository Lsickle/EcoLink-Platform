<?php

namespace App\Http\Resources;

use App\Models\Certificate;
use App\Models\CertificateDeliveryEvent;
use App\Models\CertificateItem;
use App\Models\CertificateSignature;
use App\Models\SecurityLog;
use App\Models\User;
use App\Policies\CertificatePolicy;
use App\Services\Certificates\CertificateService;
use App\Services\Certificates\CertificateTreatmentSummary;
use Carbon\CarbonInterface;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Spec 021 (T018; contracts §2; FR-017, FR-018; Clarification 28): detalle
 * de un certificado.
 *
 *   - `items`: residuo (con corriente RESPEL y peligrosidad, como
 *     `ManifestLoadIssuer`), cantidad, tratamiento, método, primera
 *     recepción (R5), fechas de tratamiento y `sources` (recepción, ruta y
 *     kg de cada línea de distribución sumada, R1).
 *   - `signer` (emitido): `{name, document_type, document_number,
 *     signed_at}`; `signed_at` = `issued_at` (no hay columna propia: la firma
 *     y la emisión son el mismo instante del servidor, R8).
 *   - `timeline` (FR-018): DRAFT_CREATED, DRAFT_SAVED (auditoría),
 *     ISSUED, eventos de entrega (ENABLED, RETAINED, CORRECTION_REQUESTED,
 *     CORRECTION_ANSWERED), REVOKED, NEW_VERSION y DOWNLOADED, en orden.
 *     Clarification 28: las notas (`detail.note`) y el motivo de
 *     revocación (`detail.reason`) solo para gestor, Subgestor y staff. El
 *     generador y la matriz ven la línea de tiempo desde que el certificado
 *     les quedó disponible, sin los eventos de entrega previos; de las
 *     descargas, solo las de su propia organización (el gestor y el staff
 *     las ven todas).
 *   - `permissions` por la policy.
 *
 * Cargar con {@see self::loadFor()}.
 *
 * @mixin Certificate
 */
class CertificateResource extends JsonResource
{
    /** @var list<string> */
    public const RELATIONS = [
        'status:id,code,name',
        'serviceRequest:id,uuid,request_code',
        'generatorOrganization:id,legal_name,parent_organization_id',
        'generatorBranch:id,name',
        'gestorOrganization:id,legal_name,is_active',
        'subgestorOrganization:id,legal_name,is_active',
        'replaces',
        'replaces.generatorOrganization:id,parent_organization_id',
        'replacedBy',
        'replacedBy.generatorOrganization:id,parent_organization_id',
        'signatures',
        'signedBy:id,username,person_id',
        'signedBy.person:id,full_name',
        'revokedBy:id,username,person_id',
        'revokedBy.person:id,full_name',
        'items.waste:id,name',
        'items.waste.wasteStreams',
        'items.waste.hazardCharacteristics',
        'items.treatment:id,name',
        'deliveryEvents.user:id,username,person_id',
        'deliveryEvents.user.person:id,full_name',
        'deliveryEvents.organization:id,legal_name',
        'downloads.user:id,username,person_id',
        'downloads.user.person:id,full_name',
        'downloads.organization:id,legal_name',
    ];

    /** Orden entre eventos del mismo instante. */
    private const TIMELINE_RANK = [
        'DRAFT_CREATED' => 0, 'DRAFT_SAVED' => 1, 'ISSUED' => 2, 'ENABLED' => 3, 'RETAINED' => 3,
        'CORRECTION_REQUESTED' => 3, 'CORRECTION_ANSWERED' => 3, 'DOWNLOADED' => 4, 'REVOKED' => 5, 'NEW_VERSION' => 6,
    ];

    public static function loadFor(Certificate $certificate): Certificate
    {
        return $certificate->load(self::RELATIONS);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var Certificate $certificate */
        $certificate = $this->resource;
        $actor = $request->user();
        $perspective = $actor === null ? null : CertificatePolicy::perspectiveOf($actor, $certificate);
        $sources = self::sources($certificate);
        // Spec 025 (contracts §10, FR-012, FR-016): lo tratado por residuo; los
        // tratamientos solo para el gestor emisor y el staff (decisión 1, 2026-11-27).
        $treatments = CertificateTreatmentSummary::forCertificate($certificate);
        // Spec 029 (Clarification 14): huella vigente del borrador; la firma la reenvía.
        $contentHash = $certificate->isDraft() ? CertificateService::draftContentHashWith($certificate, $treatments) : null;
        $showsExecutions = in_array($perspective, [CertificatePolicy::PERSPECTIVE_GESTOR, CertificatePolicy::PERSPECTIVE_STAFF], true);

        return [
            'uuid' => $certificate->uuid,
            'certificate_code' => $certificate->certificate_code,
            'status' => $certificate->status === null ? null : ['code' => $certificate->status->code, 'name' => $certificate->status->name],
            'delivery_status' => $certificate->delivery_status,
            'version' => $certificate->version,
            'version_number' => $certificate->version_number,
            'service_request' => ['uuid' => $certificate->serviceRequest?->uuid, 'code' => $certificate->serviceRequest?->request_code],
            'generator' => self::organization($certificate->generatorOrganization),
            'branch' => $certificate->generatorBranch === null ? null : ['id' => $certificate->generatorBranch->id, 'name' => $certificate->generatorBranch->name],
            'gestor' => self::organization($certificate->gestorOrganization),
            'subgestor' => self::organization($certificate->subgestorOrganization),
            'items' => $certificate->items->map(fn (CertificateItem $item) => [
                'id' => $item->id,
                'waste' => [
                    'id' => $item->waste_id,
                    'name' => $item->waste?->name,
                    'streams' => CertificateService::streams($item),
                    'hazard' => CertificateService::hazard($item),
                ],
                'quantity_kg' => bcadd((string) $item->quantity_kg, '0', 3),
                'treatment' => ['id' => $item->treatment_id, 'name' => $item->treatment?->name ?? $item->treatment_name_snapshot],
                'disposal_method' => $item->disposal_method,
                'first_received_on' => $item->first_received_on?->toDateString(),
                'treated_from' => $item->treated_from?->toDateString(),
                'treated_until' => $item->treated_until?->toDateString(),
                'sources' => $sources[$item->id] ?? [],
                'treatment_summary' => self::treatmentSummary($treatments[$item->id] ?? null, $showsExecutions),
            ])->values()->all(),
            'issued_at' => $certificate->issued_at?->toIso8601ZuluString(),
            // Spec 029 (FR-003, FR-004): las tres casillas; vacío en los emitidos antes (firma única en `signer`).
            'signatures' => self::signatures($certificate, $actor, $contentHash),
            // Spec 029 (Clarification 14): lo que se firma (null en un emitido).
            'content_hash' => $contentHash,
            'signer' => $certificate->isIssued() && $certificate->signer_name !== null ? [
                'name' => $certificate->signer_name,
                'document_type' => $certificate->signer_document_type,
                'document_number' => $certificate->signer_document_number,
                'signed_at' => $certificate->issued_at?->toIso8601ZuluString(),
            ] : null,
            'replaces' => ($replaces = self::visibleLinked($certificate->replaces, $actor)) === null ? null : ['uuid' => $replaces->uuid, 'certificate_code' => $replaces->certificate_code],
            'replaced_by' => ($replacedBy = self::visibleLinked($certificate->replacedBy, $actor)) === null ? null : ['uuid' => $replacedBy->uuid],
            'timeline' => self::timeline($certificate, $actor, $perspective),
            'permissions' => self::permissions($certificate, $actor),
        ];
    }

    /**
     * Spec 025 (contracts §10): `{treated_from, treated_until, methods,
     * executions, balance_kg, is_treated}`; `executions` solo para el gestor
     * emisor y el staff; vacío para generador, Subgestor y matriz. Spec 028
     * (contracts §3, FR-015, SC-005): `lots` (lote de origen, necesario,
     * disponible, faltante) y `ready`; `lots` también solo para el gestor y
     * el staff (el disponible de un agrupado suma kilos de otros generadores).
     *
     * @param  array<string, mixed>|null  $summary
     * @return array<string, mixed>
     */
    private static function treatmentSummary(?array $summary, bool $showsExecutions): array
    {
        $summary ??= ['lots' => [], 'ready' => false, 'treated_from' => null, 'treated_until' => null, 'methods' => [], 'executions' => [], 'balance_kg' => '0.000', 'is_treated' => false];

        return [
            ...$summary,
            'lots' => $showsExecutions ? $summary['lots'] : [],
            'executions' => $showsExecutions ? $summary['executions'] : [],
        ];
    }

    /**
     * Spec 029: `[{slot, label, signed, signer:{name, document}, signed_at,
     * can_sign}]`. En un borrador, una firma cuyo contenido firmado ya no es
     * el del borrador cuenta como no firmada (se descarta al firmar o
     * guardar). Un emitido antes de la 029 (sin filas) responde `[]`.
     *
     * @return list<array<string, mixed>>
     */
    private static function signatures(Certificate $certificate, ?User $actor, ?string $hash): array
    {
        if ($certificate->isIssued() && $certificate->signatures->isEmpty()) {
            return [];
        }

        $bySlot = $certificate->signatures->filter(fn (CertificateSignature $signature) => $hash === null || $signature->signed_content_hash === $hash)->keyBy('slot');

        return collect(CertificateSignature::SLOTS)->map(function (string $label, string $slot) use ($bySlot, $certificate, $actor) {
            $signature = $bySlot->get($slot);

            return [
                'slot' => $slot,
                'label' => $label,
                'signed' => $signature !== null,
                'signer' => $signature === null ? null : ['name' => $signature->signer_name, 'document' => trim($signature->signer_document_type.' '.$signature->signer_document_number)],
                'signed_at' => $signature?->signed_at?->toIso8601ZuluString(),
                'can_sign' => $signature === null && $actor !== null && Gate::forUser($actor)->allows('signSlot', [$certificate, $slot]),
            ];
        })->values()->all();
    }

    /**
     * @return array<string, bool>
     */
    private static function permissions(Certificate $certificate, ?User $actor): array
    {
        $allows = fn (string $ability) => $actor !== null && Gate::forUser($actor)->allows($ability, $certificate);

        return [
            'edit' => $allows('edit'),
            'sign' => $allows('issue'),
            'enable' => $allows('enable'),
            'retain' => $allows('retain'),
            'request_correction' => $allows('requestCorrection'),
            'answer_correction' => $allows('answerCorrection'),
            'revoke' => $allows('revoke'),
            'download' => $allows('download'),
        ];
    }

    /**
     * Fuentes (R1) de todos los residuos en una consulta.
     *
     * @return array<int, list<array{reception_uuid: string, route_code: ?string, quantity_kg: string}>>
     */
    private static function sources(Certificate $certificate): array
    {
        $rows = DB::table('certificate_item_sources as s')
            ->join('certificate_items as i', 'i.id', '=', 's.certificate_item_id')
            ->join('weight_distribution_lines as l', 'l.id', '=', 's.weight_distribution_line_id')
            ->join('unload_reception_group_items as gi', 'gi.id', '=', 'l.unload_reception_group_item_id')
            ->join('unload_reception_groups as g', 'g.id', '=', 'gi.unload_reception_group_id')
            ->join('unload_receptions as r', 'r.id', '=', 'g.unload_reception_id')
            ->leftJoin('transport_routes as tr', 'tr.id', '=', 'r.transport_route_id')
            ->where('i.certificate_id', $certificate->id)
            ->orderBy('r.weighed_at')->orderBy('r.id')->orderBy('l.id')
            ->get(['s.certificate_item_id', 'r.uuid', 'tr.route_code', 's.quantity_kg']);

        $sources = [];

        foreach ($rows as $row) {
            $sources[(int) $row->certificate_item_id][] = [
                'reception_uuid' => $row->uuid,
                'route_code' => $row->route_code,
                'quantity_kg' => bcadd((string) $row->quantity_kg, '0', 3),
            ];
        }

        return $sources;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function timeline(Certificate $certificate, ?User $actor, ?string $perspective): array
    {
        $seesNotes = CertificatePolicy::seesDeliveryNotes($perspective);
        $gestorName = $certificate->gestorOrganization?->legal_name;
        $replaces = $actor === null ? null : self::visibleLinked($certificate->replaces, $actor);
        $events = [self::event('DRAFT_CREATED', $certificate->created_at, null, null, $replaces === null ? [] : ['replaces' => ['uuid' => $replaces->uuid]])];

        $saves = SecurityLog::query()
            ->where('event_type', 'CERTIFICATE_DRAFT_SAVED')
            ->where('metadata->certificate_id', $certificate->id)
            ->with(['user:id,username,person_id', 'user.person:id,full_name', 'tenantOrganization:id,legal_name'])
            ->orderBy('occurred_at')->orderBy('id')
            ->get(['id', 'user_id', 'tenant_organization_id', 'metadata', 'occurred_at']);

        foreach ($saves as $log) {
            $events[] = self::event('DRAFT_SAVED', $log->occurred_at, $log->user, $log->tenantOrganization?->legal_name, ['version' => $log->metadata['version'] ?? null]);
        }

        if ($certificate->isIssued()) {
            $events[] = self::event('ISSUED', $certificate->issued_at, $certificate->signedBy, $gestorName, ['certificate_code' => $certificate->certificate_code]);
        }

        foreach ($certificate->deliveryEvents as $deliveryEvent) {
            $detail = $seesNotes && $deliveryEvent->note !== null ? ['note' => $deliveryEvent->note] : [];
            $events[] = self::event($deliveryEvent->event_type, $deliveryEvent->created_at, $deliveryEvent->user, $deliveryEvent->organization?->legal_name, $detail);
        }

        foreach ($certificate->downloads as $download) {
            if (in_array($perspective, [CertificatePolicy::PERSPECTIVE_GESTOR, CertificatePolicy::PERSPECTIVE_STAFF], true) || $download->organization_id === $actor?->tenant_organization_id) {
                $events[] = self::event('DOWNLOADED', $download->created_at, $download->user, $download->organization?->legal_name, []);
            }
        }

        if ($certificate->isRevoked()) {
            $events[] = self::event('REVOKED', $certificate->revoked_at, $certificate->revokedBy, $gestorName, $seesNotes ? ['reason' => $certificate->revocation_reason] : []);
        }

        if ($certificate->replacedBy !== null) {
            $visibleSuccessor = $actor === null ? null : self::visibleLinked($certificate->replacedBy, $actor);
            $events[] = self::event('NEW_VERSION', $certificate->replacedBy->created_at, null, null, $visibleSuccessor === null ? [] : ['uuid' => $visibleSuccessor->uuid]);
        }

        // El generador y la matriz: desde que les quedó disponible, sin los eventos de entrega previos.
        if (in_array($perspective, [CertificatePolicy::PERSPECTIVE_GENERATOR, CertificatePolicy::PERSPECTIVE_PARENT], true)) {
            $since = $certificate->made_available_at?->getTimestamp() ?? PHP_INT_MAX;
            $events = array_values(array_filter($events, fn (array $event) => $event['sort'] >= $since
                && ! in_array($event['type'], [CertificateDeliveryEvent::RETAINED, CertificateDeliveryEvent::CORRECTION_REQUESTED, CertificateDeliveryEvent::CORRECTION_ANSWERED], true)));
        }

        usort($events, fn (array $a, array $b) => [$a['sort'], self::TIMELINE_RANK[$a['type']] ?? 9] <=> [$b['sort'], self::TIMELINE_RANK[$b['type']] ?? 9]);

        return array_map(function (array $event) {
            unset($event['sort']);

            return $event;
        }, $events);
    }

    /**
     * @param  array<string, mixed>  $detail
     * @return array<string, mixed>
     */
    private static function event(string $type, ?CarbonInterface $at, ?User $user, ?string $organization, array $detail): array
    {
        return [
            'type' => $type,
            'at' => $at?->toIso8601ZuluString(),
            'user' => $user === null ? null : ['name' => $user->person?->full_name ?? $user->username],
            'organization' => $organization === null ? null : ['name' => $organization],
            'detail' => $detail === [] ? (object) [] : $detail,
            'sort' => $at?->getTimestamp() ?? 0,
        ];
    }

    /**
     * La versión enlazada (`replaces`/`replacedBy`) solo si el actor la ve
     * (`CertificatePolicy::isVisibleTo`): p. ej. el borrador nuevo no se
     * enlaza al generador ni al Subgestor, que recibirían el 404 (US3-7).
     */
    private static function visibleLinked(?Certificate $linked, ?User $actor): ?Certificate
    {
        return $linked !== null && $actor !== null && CertificatePolicy::isVisibleTo($actor, $linked) ? $linked : null;
    }

    /**
     * @return array{id: int, name: ?string}|null
     */
    private static function organization(mixed $organization): ?array
    {
        return $organization === null ? null : ['id' => $organization->id, 'name' => $organization->legal_name];
    }
}
