<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\ManifestLoad;
use App\Models\ManifestLoadDelivery;
use App\Models\ManifestLoadDeliveryRecipient;
use App\Models\ManifestLoadSignature;
use App\Models\PlantReceptionScheduleNotificationRecipient;
use App\Models\TransportRouteSegment;
use App\Models\TransportRouteStop;
use App\Models\User;
use App\Policies\ManifestLoadActorContext;
use App\Policies\ManifestLoadPolicy;

/**
 * Spec 013 (contracts "GET /manifest-loads/{id}", research R7.2; FR-018,
 * FR-019, D9/D10, P1, P9, P10, hallazgo 1): arma la respuesta campo por campo.
 * Nunca serializa el modelo: así la aprobación del tratamiento
 * (`items.approvedTreatment`, que trae el Gestor y la sede del tratamiento)
 * ni `destination_branch_id` llegan al Generador.
 *
 *   - Generador fuera del flujo directo (o sin poder probarlo: falla
 *     cerrado): sin `destination_plant`.
 *   - Transportador, planta, Gestor de la cadena y personal de EcoLink: con
 *     la planta.
 *   - IP y user agent de las firmas: solo el personal de EcoLink (P10).
 *   - Nunca la imagen de la firma (ni su id, ruta o URL): solo vive en el PDF.
 */
final class ManifestLoadPresenter
{
    public const DETAIL_RELATIONS = [
        'manifestStatus:id,code,name',
        'generatorBranch:id,name,address,organization_id,municipality_id',
        'generatorBranch.organization:id,legal_name,tax_id',
        'generatorBranch.municipality:id,name',
        'carrierOrganization:id,legal_name,tax_id,timezone',
        'vehicle:id,plate_number',
        'transportPersonnel:id,person_id',
        'transportPersonnel.person:id,full_name,document_type,document_number',
        'transportSchedule:id,schedule_number,waste_service_request_id,destination_branch_id',
        'transportSchedule.wasteServiceRequest:id,flow_type,gestor_organization_id',
        'transportSchedule.destinationBranch:id,name,address,organization_id,municipality_id',
        'transportSchedule.destinationBranch.municipality:id,name',
        'signatures.recordedBy:id,username,person_id',
        'signatures.recordedBy.person:id,full_name',
        'pdfFile:id,file_hash_sha256,file_size_bytes',
        'voidedBy:id,username,person_id',
        'voidedBy.person:id,full_name',
        'replacedBy:id,manifest_number,manifest_status_id',
        'replacedBy.manifestStatus:id,code,name',
        'replaces:id,manifest_number,manifest_status_id,replaced_by_manifest_load_id',
        'replaces.manifestStatus:id,code,name',
        'deliveries.requestedBy:id,username,person_id',
        'deliveries.recipients',
    ];

    public const ROW_RELATIONS = [
        'manifestStatus:id,code,name',
        'generatorBranch:id,name,organization_id',
        'generatorBranch.organization:id,legal_name',
        'carrierOrganization:id,legal_name',
        'vehicle:id,plate_number',
        'transportSchedule:id,schedule_number',
        'replacedBy:id,manifest_number',
    ];

    /**
     * @return array<string, mixed>
     */
    public static function for(ManifestLoad $manifest, User $actor): array
    {
        $manifest->loadMissing(self::DETAIL_RELATIONS);
        $policy = new ManifestLoadPolicy;
        // Hallazgo 6 (revisión de código): permisos, asignación, tripulación
        // y reemplazo del actor, una sola vez por respuesta.
        $context = new ManifestLoadActorContext($actor, $manifest);
        $isStaff = $actor->isPlatformStaff();
        $generatorSide = self::isGeneratorSide($manifest, $actor);
        $plantVisible = ! $generatorSide || ManifestLoadIssuer::flowIsDirect($manifest->transportSchedule?->wasteServiceRequest);
        $statusCode = $manifest->manifestStatus?->code;
        $signatures = $manifest->signatures->sortBy(fn (ManifestLoadSignature $signature) => array_search($signature->signer_role, ManifestLoadSignature::ROLES, true))->values();
        $nextSigner = self::nextSigner($statusCode, $signatures->pluck('signer_role')->all());
        $signableRoles = $policy->signableRoles($actor, $manifest, $context);
        $canSign = $nextSigner !== null && in_array($nextSigner, $signableRoles, true);
        $pdfAvailable = $manifest->pdf_file_id !== null;
        $snapshot = $manifest->content_snapshot ?? ManifestLoadIssuer::buildSnapshot($manifest);
        $person = $manifest->transportPersonnel?->person;
        $plant = $manifest->transportSchedule?->destinationBranch;

        return [
            'id' => $manifest->id,
            'manifest_number' => $manifest->manifest_number,
            'version' => $manifest->version,
            'status' => $manifest->manifestStatus?->only(['code', 'name']),
            'flow' => ['plant_masked' => (bool) ($snapshot['plant_masked'] ?? true)],
            'transport_schedule' => $manifest->transportSchedule === null ? null : ['id' => $manifest->transportSchedule->id, 'schedule_number' => $manifest->transportSchedule->schedule_number],
            'transport_route_stop_id' => $manifest->transport_route_stop_id,
            'generator' => self::organization($manifest->generatorBranch?->organization, true),
            'branch' => $manifest->generatorBranch === null ? null : [
                'id' => $manifest->generatorBranch->id,
                'name' => $manifest->generatorBranch->name,
                'address' => $manifest->generatorBranch->address,
                'municipality' => $manifest->generatorBranch->municipality?->name,
            ],
            'carrier' => self::organization($manifest->carrierOrganization, true),
            'vehicle' => ['plate_number' => $manifest->vehicle?->plate_number],
            'driver' => [
                'full_name' => $person?->full_name,
                'document_type' => $person?->document_type,
                'document_number' => $person?->document_number,
            ],
            'destination_plant' => $plantVisible && $plant !== null ? self::plant($plant) : null,
            // Spec 014 (FR-013, research R8): de la instantánea; null antes de la v3.
            'arrived_at' => $snapshot['arrived_at'] ?? null,
            'collected_at' => $manifest->collected_at?->toJSON(),
            'load_date' => $manifest->load_date?->toDateString(),
            'items' => array_map(fn (array $line) => [
                'line_number' => $line['line_number'] ?? null,
                'waste' => $line['waste'] ?? null,
                'classification' => $line['classification'] ?? null,
                'quantity' => $line['quantity'] ?? null,
                'unit' => $line['unit'] ?? null,
                'actual_weight_kg' => $line['actual_weight_kg'] ?? null,
                'actual_volume_m3' => $line['actual_volume_m3'] ?? null,
                // Spec 014 (US5, FR-033, contracts §3): de la instantánea.
                'added_on_site' => (bool) ($line['added_on_site'] ?? false),
            ], $snapshot['lines'] ?? []),
            'signatures' => $signatures->map(fn (ManifestLoadSignature $signature) => self::signature($signature, $isStaff))->all(),
            'next_signer' => $nextSigner,
            'preview' => $nextSigner !== null && $manifest->content_snapshot !== null && (! $generatorSide || $canSign) ? $manifest->content_snapshot : null,
            'content_hash' => $manifest->content_hash,
            'document' => [
                'document_hash' => $manifest->document_hash,
                'file_sha256' => $manifest->pdfFile?->file_hash_sha256,
                // "Huella del archivo": la de manifest_loads, bajo el trigger (M2).
                'pdf_sha256' => $manifest->pdf_sha256,
                'file_size_bytes' => $manifest->pdfFile?->file_size_bytes,
                'template_version' => $manifest->template_version,
                'pdf_available' => $pdfAvailable,
            ],
            'retention' => self::retention($manifest),
            'void' => $manifest->voided_at === null ? null : [
                'reason' => $manifest->void_reason,
                'voided_at' => $manifest->voided_at->toJSON(),
                'voided_by' => $manifest->voidedBy === null ? null : ['id' => $manifest->voidedBy->id, 'name' => ManifestLoadCanonical::userName($manifest->voidedBy)],
            ],
            'replaced_by' => self::link($manifest->replacedBy),
            'replaces' => self::link($manifest->replaces),
            // T061a (M5, aclaración 41): la web rotula la hora como "Hora de recolección".
            'is_replacement' => $manifest->replaces !== null,
            // Spec 016 (decisión 2, R5): transbordos posteriores a su generación,
            // como anexo trazable fuera de `content_snapshot` (huella y PDF no cambian).
            'transfers' => self::transfersAfterGeneration($manifest),
            'deliveries' => $manifest->deliveries->sortBy('requested_at')->values()->map(fn (ManifestLoadDelivery $delivery) => self::delivery($delivery, $isStaff || $generatorSide || self::isGeneratorOrganization($manifest, $actor)))->all(),
            // Quinta ronda: cómo firmaría el usuario actual (null si no firma ningún rol).
            // Spec 014 (T067/T068): el modo depende del rol (el del siguiente firmante si puede firmarlo).
            'signing_mode' => $signableRoles === [] ? null : $manifest->captureModeFor($actor, in_array($nextSigner, $signableRoles, true) ? $nextSigner : $signableRoles[0], $context),
            // Spec 014 (T067/T068): quién quedaría como firmante del transportador si firma el actor.
            'carrier_signer' => in_array(ManifestLoadSignature::ROLE_DRIVER, $signableRoles, true) ? ManifestLoadSignatureService::carrierSignerPreview($manifest, $actor, $context) : null,
            'signer_defaults' => $generatorSide && in_array(ManifestLoadSignature::ROLE_REPRESENTATIVE, $signableRoles, true) ? self::signerDefaults($actor) : null,
            'permissions' => [
                'can_sign' => $canSign,
                'signable_roles' => $signableRoles,
                'can_resend' => $pdfAvailable && $policy->resend($actor, $manifest, $context),
                'can_download' => $pdfAvailable && $policy->view($actor, $manifest, $context),
            ],
        ];
    }

    /**
     * Spec 016 (decisión 2, R5; contracts "Cambios en respuestas existentes"):
     * los tramos `TRANSFER` del recorrido del manifiesto con `started_at`
     * posterior a su `created_at`. Vacío sin recorrido.
     *
     * Aclaración 10 (2026-11-15): sin el motivo, para todos los actores; el
     * transportador lo ve en `segments` del recorrido.
     *
     * @return list<array{from_plate: string|null, to_plate: string|null, at: string|null, new_driver_name: string|null}>
     */
    public static function transfersAfterGeneration(ManifestLoad $manifest): array
    {
        if ($manifest->transport_route_stop_id === null || $manifest->created_at === null) {
            return [];
        }

        $routeId = TransportRouteStop::query()->whereKey($manifest->transport_route_stop_id)->value('transport_route_id');

        return $routeId === null ? [] : array_map(
            fn (array $transfer) => [...$transfer, 'at' => $transfer['at']?->toJSON()],
            TransportRouteSegment::transfersOf((int) $routeId, $manifest->created_at),
        );
    }

    /**
     * Fila del listado (contracts "GET /manifest-loads"). No trae planta.
     *
     * @return array<string, mixed>
     */
    public static function row(ManifestLoad $manifest): array
    {
        return [
            'id' => $manifest->id,
            'manifest_number' => $manifest->manifest_number,
            'status' => $manifest->manifestStatus?->only(['code', 'name']),
            'transport_schedule' => $manifest->transportSchedule === null ? null : ['id' => $manifest->transportSchedule->id, 'schedule_number' => $manifest->transportSchedule->schedule_number],
            'generator' => self::organization($manifest->generatorBranch?->organization, false),
            'branch' => $manifest->generatorBranch === null ? null : ['id' => $manifest->generatorBranch->id, 'name' => $manifest->generatorBranch->name],
            'carrier' => self::organization($manifest->carrierOrganization, false),
            'vehicle' => ['plate_number' => $manifest->vehicle?->plate_number],
            'collected_at' => $manifest->collected_at?->toJSON(),
            'signed_at' => $manifest->signed_at?->toJSON(),
            'created_at' => $manifest->created_at?->toJSON(),
            'retention' => self::retention($manifest),
            'is_voided' => $manifest->voided_at !== null,
            'replaced_by' => $manifest->replacedBy === null ? null : ['id' => $manifest->replacedBy->id, 'manifest_number' => $manifest->replacedBy->manifest_number],
        ];
    }

    /**
     * Firmas: `next_signer` solo mientras se puede firmar (FR-005).
     *
     * @param  list<string>  $signedRoles
     */
    public static function nextSigner(?string $statusCode, array $signedRoles): ?string
    {
        if (! in_array($statusCode, [ManifestLoad::STATUS_GENERATED, ManifestLoad::STATUS_PARTIALLY_SIGNED], true)) {
            return null;
        }

        foreach (ManifestLoadSignature::ROLES as $role) {
            if (! in_array($role, $signedRoles, true)) {
                return $role;
            }
        }

        return null;
    }

    /**
     * Usuario del Generador que no es de la organización que programa ni del
     * personal de EcoLink (el lado que no ve la planta fuera del flujo directo).
     */
    public static function isGeneratorSide(ManifestLoad $manifest, User $actor): bool
    {
        return ! $actor->isPlatformStaff()
            && $actor->tenant_organization_id !== $manifest->carrier_organization_id
            && self::isGeneratorOrganization($manifest, $actor);
    }

    /**
     * @return array{until: string|null, expired: bool}
     */
    public static function retention(ManifestLoad $manifest): array
    {
        return ['until' => $manifest->retention_until?->toDateString(), 'expired' => $manifest->retentionExpired()];
    }

    private static function isGeneratorOrganization(ManifestLoad $manifest, User $actor): bool
    {
        return $actor->tenant_organization_id !== null && $manifest->generatorOrganizationId() === $actor->tenant_organization_id;
    }

    /**
     * @return array<string, mixed>
     */
    private static function signature(ManifestLoadSignature $signature, bool $isStaff): array
    {
        $presented = [
            'role' => $signature->signer_role,
            'signer_name' => $signature->signer_name,
            'signer_document_type' => $signature->signer_document_type,
            'signer_document_number' => $signature->signer_document_number,
            'is_registered_contact' => $signature->is_registered_contact,
            'signed_at' => $signature->signed_at?->toJSON(),
            'capture_mode' => $signature->capture_mode,
            // Spec 014 (T067): CONDUCTOR | AUXILIAR en la firma del transportador en sitio; si no, null.
            'signer_capacity' => $signature->signer_capacity,
            'recorded_by' => $signature->recordedBy === null ? null : ['id' => $signature->recordedBy->id, 'name' => ManifestLoadCanonical::userName($signature->recordedBy)],
        ];

        if ($isStaff) {
            $presented['ip_address'] = $signature->ip_address;
            $presented['user_agent'] = $signature->user_agent;
        }

        return $presented;
    }

    /**
     * Los destinatarios son del lado del Generador: el transportador ve su
     * correo enmascarado (contracts).
     *
     * @return array<string, mixed>
     */
    private static function delivery(ManifestLoadDelivery $delivery, bool $showEmails): array
    {
        return [
            'id' => $delivery->id,
            'kind' => $delivery->kind,
            'requested_at' => $delivery->requested_at?->toJSON(),
            'requested_by' => $delivery->requestedBy === null ? null : ['id' => $delivery->requestedBy->id, 'name' => ManifestLoadCanonical::userName($delivery->requestedBy)],
            'recipients' => $delivery->recipients->sortBy('id')->values()->map(fn (ManifestLoadDeliveryRecipient $recipient) => [
                'id' => $recipient->id,
                'display_name' => $recipient->display_name,
                'email' => $recipient->email === null ? null : ($showEmails ? $recipient->email : PlantReceptionScheduleNotificationRecipient::maskEmail($recipient->email)),
                'source' => $recipient->source,
                'status' => $recipient->status,
                'sent_at' => $recipient->sent_at?->toJSON(),
                'failed_at' => $recipient->failed_at?->toJSON(),
                'error' => $recipient->error,
            ])->all(),
        ];
    }

    /**
     * P9: datos de la persona del usuario para precargar la firma remota.
     *
     * @return array{person_id: int|null, signer_name: string|null, signer_document_type: string|null, signer_document_number: string|null}
     */
    private static function signerDefaults(User $actor): array
    {
        $actor->loadMissing('person:id,full_name,document_type,document_number');

        return [
            'person_id' => $actor->person?->id,
            'signer_name' => $actor->person?->full_name,
            'signer_document_type' => $actor->person?->document_type,
            'signer_document_number' => $actor->person?->document_number,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function organization(mixed $organization, bool $withTaxId): ?array
    {
        if ($organization === null) {
            return null;
        }

        return $withTaxId
            ? ['id' => $organization->id, 'legal_name' => $organization->legal_name, 'tax_id' => $organization->tax_id]
            : ['id' => $organization->id, 'legal_name' => $organization->legal_name];
    }

    /**
     * @return array{name: string, address: string|null}
     */
    private static function plant(Branch $plant): array
    {
        $address = collect([$plant->address, $plant->municipality?->name])->filter(fn ($part) => filled($part))->implode(', ');

        return ['name' => $plant->name, 'address' => $address === '' ? null : $address];
    }

    /**
     * @return array{id: int, manifest_number: string, status: array<string, string>|null}|null
     */
    private static function link(?ManifestLoad $manifest): ?array
    {
        return $manifest === null ? null : [
            'id' => $manifest->id,
            'manifest_number' => $manifest->manifest_number,
            'status' => $manifest->manifestStatus?->only(['code', 'name']),
        ];
    }
}
