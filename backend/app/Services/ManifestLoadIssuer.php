<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\ManifestLoad;
use App\Models\ManifestLoadItem;
use App\Models\ManifestStatus;
use App\Models\Organization;
use App\Models\TransportRouteCheckpoint;
use App\Models\TransportRouteStop;
use App\Models\TransportSchedule;
use App\Models\TransportPersonnel;
use App\Models\TransportScheduleItem;
use App\Models\User;
use App\Models\WasteServiceRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * Spec 013: emisión del manifiesto de cargue (research R2, R8).
 *
 *   - `issueForCollection()`: al marcar "Recogido" en un recorrido (FR-001),
 *     dentro de la transacción de `CollectionRouteExecution::collect()`. Un
 *     manifiesto por recolección (FR-002), con las cantidades reales y solo
 *     las líneas mayores que 0.
 *   - `createDraft()` + `generate()`: flujo viejo sin recorrido (FR-003, P12),
 *     con las cantidades programadas.
 *   - `voidAndReplace()` / `void()`: anulación (RN-195, P2–P4, FR-012).
 *
 * La instantánea (`content_snapshot`) congela exactamente lo que se imprime
 * (R1.3, FR-010): lo que cambie después en los catálogos no altera el
 * manifiesto. Fuera del flujo directo no lleva la planta (P1, D9/D10).
 */
final class ManifestLoadIssuer
{
    public const NOTHING_COLLECTED_MESSAGE = 'Si no se recogió nada, márquela No recogido.';

    /** FR-012 (research R2.6). */
    public const CANCELLED_REASON = 'Recolección cancelada';

    /** Spec 014 (FR-027): zona de la instantánea desde la plantilla v3. */
    public const SNAPSHOT_TIMEZONE = 'America/Bogota';

    private const VOIDABLE_STATUSES = [ManifestLoad::STATUS_DRAFT, ManifestLoad::STATUS_GENERATED, ManifestLoad::STATUS_PARTIALLY_SIGNED, ManifestLoad::STATUS_SIGNED, ManifestLoad::STATUS_IN_TRANSIT];

    /**
     * FR-001 (R2.1). Exige al menos una cantidad real mayor que 0; si no,
     * 422 en `items` (la transacción del llamador se revierte).
     */
    public static function issueForCollection(TransportSchedule $schedule, TransportRouteStop $stop, User $actor): ManifestLoad
    {
        $route = $stop->transportRoute()->firstOrFail();
        $items = $schedule->items()->where('is_active', true)
            ->with(['measurementUnit:id,code', 'wasteServiceRequestItem:id,waste_treatment_approval_id'])
            ->orderBy('id')->get()
            ->filter(fn (TransportScheduleItem $item) => (float) $item->actual_quantity > 0)
            ->values();

        if ($items->isEmpty()) {
            throw ValidationException::withMessages(['items' => [self::NOTHING_COLLECTED_MESSAGE]]);
        }

        $manifest = self::createHeader($schedule, [
            'transport_route_stop_id' => $stop->id,
            'vehicle_id' => $route->vehicle_id ?? $schedule->vehicle_id,
            'transport_personnel_id' => $route->transport_personnel_id ?? $schedule->transport_personnel_id,
            'collected_at' => $stop->executed_at ?? now(),
        ]);

        self::createLines($manifest, $items, fn (TransportScheduleItem $item) => [
            'declared_quantity' => $item->actual_quantity,
            'actual_weight_kg' => $item->actual_weight_kg,
            'actual_volume_m3' => $item->actual_volume_m3,
        ]);

        return self::generate($manifest, $actor);
    }

    /**
     * FR-003 (flujo viejo, P12): borrador con las cantidades programadas. El
     * número se asigna aquí (P5) y un borrador cancelado lo conserva.
     */
    public static function createDraft(TransportSchedule $schedule, ?string $loadDate = null, ?string $observations = null): ManifestLoad
    {
        $items = $schedule->items()->where('is_active', true)
            ->with(['measurementUnit:id,code', 'wasteServiceRequestItem:id,waste_treatment_approval_id'])
            ->orderBy('id')->get();

        $manifest = self::createHeader($schedule, [
            'vehicle_id' => $schedule->vehicle_id,
            'transport_personnel_id' => $schedule->transport_personnel_id,
            'load_date' => $loadDate ?? now()->toDateString(),
            'observations' => $observations,
        ]);

        self::createLines($manifest, $items, fn (TransportScheduleItem $item) => [
            'declared_quantity' => $item->scheduled_quantity,
            'actual_weight_kg' => null,
            'actual_volume_m3' => null,
        ]);

        return $manifest;
    }

    /**
     * DRAFT -> GENERATED con la instantánea y `content_hash` (R1.3). Los
     * servicios pasan `authorizeActor: false` (hallazgo 2); la ruta manual del
     * flujo viejo conserva la autorización del workflow.
     */
    public static function generate(ManifestLoad $manifest, User $actor, bool $authorizeActor = false): ManifestLoad
    {
        $snapshot = self::buildSnapshot($manifest->fresh());

        return ManifestLoadWorkflowService::transition($manifest->fresh(), $actor, ManifestLoad::STATUS_GENERATED, $authorizeActor, [
            'content_snapshot' => $snapshot,
            'content_hash' => ManifestLoadCanonical::contentHash($snapshot),
            'template_version' => ManifestLoad::TEMPLATE_VERSION,
            'collected_at' => $manifest->collected_at ?? Carbon::parse($manifest->load_date?->toDateString() ?? now()->toDateString(), self::carrierTimezone($manifest))->startOfDay(),
        ]);
    }

    /**
     * Instantánea de lo que se imprime (R1.3). Falla cerrado: sin un
     * `flow_type` DIRECT demostrable, la planta no va (P1).
     *
     * @return array<string, mixed>
     */
    public static function buildSnapshot(ManifestLoad $manifest): array
    {
        $manifest->loadMissing([
            'generatorBranch.organization', 'generatorBranch.municipality', 'carrierOrganization', 'vehicle',
            'transportPersonnel.person', 'transportSchedule.wasteServiceRequest', 'transportSchedule.destinationBranch.municipality',
            'items' => fn ($query) => $query->where('is_active', true)->orderBy('line_number'),
            'items.waste.wasteStreams', 'items.waste.hazardCharacteristics',
            // Spec 014 (US5, FR-033, data-model §4): la marca del residuo agregado en el punto.
            'items.transportScheduleItem.wasteServiceRequestItem:id,added_on_site_at',
        ]);

        $plantVisible = self::flowIsDirect($manifest->transportSchedule?->wasteServiceRequest);
        $plant = $manifest->transportSchedule?->destinationBranch;
        $person = $manifest->transportPersonnel?->person;

        return [
            'template_version' => ManifestLoad::TEMPLATE_VERSION,
            'manifest_number' => $manifest->manifest_number,
            'generator' => [
                'legal_name' => $manifest->generatorBranch?->organization?->legal_name,
                'tax_id' => $manifest->generatorBranch?->organization?->tax_id,
            ],
            'branch' => self::branchPayload($manifest->generatorBranch),
            'carrier' => [
                'legal_name' => $manifest->carrierOrganization?->legal_name,
                'tax_id' => $manifest->carrierOrganization?->tax_id,
            ],
            'vehicle' => ['plate_number' => $manifest->vehicle?->plate_number],
            'driver' => [
                'full_name' => $person?->full_name,
                'document_type' => $person?->document_type,
                'document_number' => $person?->document_number,
            ],
            'destination_plant' => $plantVisible && $plant !== null ? ['name' => $plant->name, 'address' => self::branchPayload($plant)['address_line']] : null,
            'plant_masked' => ! $plantVisible,
            'lines' => $manifest->items->values()->map(fn (ManifestLoadItem $item) => self::withAddedOnSite($item, [
                'line_number' => $item->line_number,
                'waste' => ['name' => $item->waste?->name, 'code' => $item->waste?->code],
                'classification' => [
                    'stream' => ($streams = ($item->waste?->wasteStreams ?? collect())->whereIn('tipo', ['Y', 'A'])->pluck('code')->sort()->values()->implode(', ')) === '' ? null : $streams,
                    'hazard' => ($item->waste?->hazardCharacteristics ?? collect())->sortByDesc('risk_level')->pluck('name')->values()->all(),
                ],
                'quantity' => ManifestLoadCanonical::quantity($item->declared_quantity),
                'unit' => $item->unit_of_measure,
                'actual_weight_kg' => ManifestLoadCanonical::quantity($item->actual_weight_kg),
                'actual_volume_m3' => ManifestLoadCanonical::quantity($item->actual_volume_m3),
            ]))->all(),
            // Spec 014 (FR-011, research R8, plantilla v3): la llegada vigente al
            // punto, congelada. Null fuera de un recorrido (flujo viejo).
            'arrived_at' => ManifestLoadCanonical::utc(self::activeArrivalAt($manifest)),
            'collected_at' => ManifestLoadCanonical::utc($manifest->collected_at ?? $manifest->load_date),
            // Spec 014 (FR-027, aclaración 11): siempre Bogotá, no la de la organización.
            'timezone' => self::SNAPSHOT_TIMEZONE,
        ];
    }

    /**
     * Spec 014 (US5, FR-033, data-model §4): `added_on_site: true` SOLO en la
     * línea de un residuo agregado en el punto; en las demás la clave no
     * aparece, así su forma canónica (y su huella) no cambia.
     *
     * @param  array<string, mixed>  $line
     * @return array<string, mixed>
     */
    private static function withAddedOnSite(ManifestLoadItem $item, array $line): array
    {
        return $item->transportScheduleItem?->wasteServiceRequestItem?->added_on_site_at === null ? $line : [...$line, 'added_on_site' => true];
    }

    /**
     * Spec 014 (FR-011): `recorded_at` de la llegada vigente a la parada del
     * manifiesto. "Corregir" (`voidAndReplace`) reconstruye la instantánea
     * desde la misma parada, así que el reemplazo hereda la misma llegada.
     */
    private static function activeArrivalAt(ManifestLoad $manifest): ?Carbon
    {
        if ($manifest->transport_route_stop_id === null) {
            return null;
        }

        return TransportRouteCheckpoint::query()
            ->where('transport_route_stop_id', $manifest->transport_route_stop_id)
            ->where('checkpoint_type', TransportRouteCheckpoint::TYPE_ARRIVAL)
            ->active()
            ->first(['id', 'recorded_at'])?->recorded_at;
    }

    /**
     * RN-195 (FR-011, FR-013, P2, P3): anula el manifiesto vigente y genera
     * uno nuevo con las cantidades reales actuales, con el siguiente número
     * de la secuencia (P5). El anterior conserva su PDF, sus firmas y sus
     * envíos, y queda enlazado con `replaced_by_manifest_load_id`.
     *
     * @return array{0: ManifestLoad, 1: ManifestLoad}  [anulado, nuevo]
     */
    public static function voidAndReplace(ManifestLoad $manifest, TransportSchedule $schedule, TransportRouteStop $stop, string $reason, User $actor): array
    {
        $voided = self::void($manifest, $reason, $actor);
        $replacement = self::issueForCollection($schedule->fresh(), $stop->fresh(), $actor);

        // No toca el documento ni sus huellas: el trigger lo permite (RN-MAN-019).
        $voided->forceFill(['replaced_by_manifest_load_id' => $replacement->id])->save();

        return [$voided->fresh(), $replacement];
    }

    /**
     * P2: pasa a VOIDED, apaga `is_active` (libera el índice de la
     * programación) y fija la conservación: firma + 5 años si quedó firmado;
     * si no, anulación + 5 años (P6).
     */
    public static function void(ManifestLoad $manifest, string $reason, User $actor): ManifestLoad
    {
        $voidedAt = Carbon::now()->startOfSecond();

        return ManifestLoadWorkflowService::transition($manifest, $actor, ManifestLoad::STATUS_VOIDED, authorizeActor: false, attributes: [
            'voided_at' => $voidedAt,
            'voided_by' => $actor->id,
            'void_reason' => $reason,
            'retention_until' => $manifest->retention_until?->toDateString() ?? ManifestLoadSignatureService::retentionFrom($manifest->signed_at ?? $voidedAt),
            'version' => $manifest->version + 1,
        ]);
    }

    /**
     * FR-012: anula el manifiesto vigente de una programación cancelada,
     * también un borrador (decisión del usuario 2026-11-10; conservación desde
     * la anulación, P6). Uno ya cancelado no está activo.
     */
    public static function voidActiveForSchedule(TransportSchedule $schedule, User $actor, string $reason): ?ManifestLoad
    {
        $manifest = ManifestLoad::query()->where('transport_schedule_id', $schedule->id)->where('is_active', true)->lockForUpdate()->first();

        if ($manifest === null || ! in_array($manifest->statusCode(), self::VOIDABLE_STATUSES, true)) {
            return null;
        }

        return self::void($manifest, $reason, $actor);
    }

    /** P1 (D9/D10): la planta solo se muestra al Generador en el flujo directo. */
    public static function flowIsDirect(?WasteServiceRequest $serviceRequest): bool
    {
        return $serviceRequest !== null && $serviceRequest->flow_type === WasteServiceRequest::FLOW_DIRECT;
    }

    /**
     * P5 (research R8): `MAN-{año}-{NNNNNN}` por organización transportadora y
     * año, en la zona horaria de la transportadora; reinicio anual. Se llama
     * dentro de la transacción que crea el manifiesto.
     */
    public static function generateManifestNumber(Organization $carrier): string
    {
        $year = (int) Carbon::now()->setTimezone($carrier->timezone ?: Organization::DEFAULT_TIMEZONE)->format('Y');

        return sprintf('MAN-%d-%06d', $year, DocumentSequence::next($carrier->id, DocumentSequence::MANIFEST_LOAD, $year));
    }

    public static function carrierTimezone(ManifestLoad $manifest): string
    {
        $manifest->loadMissing('carrierOrganization:id,timezone');

        return $manifest->carrierOrganization?->timezone ?: Organization::DEFAULT_TIMEZONE;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private static function createHeader(TransportSchedule $schedule, array $attributes): ManifestLoad
    {
        $schedule->loadMissing(['transportPersonnel:id,person_id', 'organization:id,timezone']);
        $carrier = $schedule->organization ?? throw new LogicException('La programación no tiene organización transportadora.');
        $personnelId = $attributes['transport_personnel_id'];
        $driverPersonId = $personnelId === $schedule->transport_personnel_id
            ? $schedule->transportPersonnel?->person_id
            : TransportPersonnel::query()->whereKey($personnelId)->value('person_id');

        $manifest = new ManifestLoad;
        $manifest->fill([
            'tenant_organization_id' => $carrier->id,
            'manifest_number' => self::generateManifestNumber($carrier),
            'transport_schedule_id' => $schedule->id,
            'generator_branch_id' => $schedule->source_branch_id,
            'carrier_organization_id' => $carrier->id,
            'vehicle_id' => $attributes['vehicle_id'],
            'transport_personnel_id' => $personnelId,
            'load_date' => $attributes['load_date'] ?? Carbon::parse($attributes['collected_at'] ?? now())->setTimezone($carrier->timezone ?: Organization::DEFAULT_TIMEZONE)->toDateString(),
            // RN-192: el conductor sale siempre de la programación o del recorrido.
            'driver_signer_person_id' => $driverPersonId,
            'observations' => $attributes['observations'] ?? null,
            'is_active' => true,
        ]);
        $manifest->forceFill([
            'manifest_status_id' => self::statusId(ManifestLoad::STATUS_DRAFT),
            'transport_route_stop_id' => $attributes['transport_route_stop_id'] ?? null,
            'collected_at' => $attributes['collected_at'] ?? null,
        ]);
        $manifest->save();

        return $manifest;
    }

    /**
     * @param  Collection<int, TransportScheduleItem>  $items
     * @param  callable(TransportScheduleItem): array<string, mixed>  $quantities
     */
    private static function createLines(ManifestLoad $manifest, Collection $items, callable $quantities): void
    {
        foreach ($items->values() as $index => $item) {
            ManifestLoadItem::query()->create([
                'tenant_organization_id' => $manifest->tenant_organization_id,
                'manifest_load_id' => $manifest->id,
                'transport_schedule_item_id' => $item->id,
                'waste_id' => $item->waste_id,
                'approved_treatment_id' => $item->wasteServiceRequestItem?->waste_treatment_approval_id,
                'unit_of_measure' => $item->measurementUnit?->code ?? 'KG',
                'line_number' => $index + 1,
                'is_active' => true,
                ...$quantities($item),
            ]);
        }
    }

    /**
     * @return array{name: string|null, address: string|null, municipality: string|null, address_line: string|null}
     */
    private static function branchPayload(?Branch $branch): array
    {
        $municipality = $branch?->municipality?->name;
        $line = collect([$branch?->address, $municipality])->filter(fn ($part) => filled($part))->implode(', ');

        return [
            'name' => $branch?->name,
            'address' => $branch?->address,
            'municipality' => $municipality,
            'address_line' => $line === '' ? null : $line,
        ];
    }

    private static function statusId(string $code): int
    {
        return ManifestStatus::query()->where('code', $code)->value('id')
            ?? throw new LogicException("Catálogo manifest_statuses sin el valor '{$code}' sembrado.");
    }
}
