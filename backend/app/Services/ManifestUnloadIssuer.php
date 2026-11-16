<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\ManifestStatus;
use App\Models\ManifestUnload;
use App\Models\Organization;
use App\Models\TransportRoute;
use App\Models\TransportRouteCheckpoint;
use App\Models\TransportRouteSegment;
use App\Models\Treatment;
use App\Models\UnloadReception;
use App\Models\UnloadReceptionGroup;
use App\Models\User;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * Spec 015 (US2, T021, aclaración 6, FR-014, research R6, data-model §4):
 * emite el manifiesto de descargue MDE de una recepción PLATFORM al registrar
 * el peso, dentro de la transacción de `UnloadReceptionService::weigh()`.
 *
 *   - Número `MDE-{año}-{000001}` (`DocumentSequence::MANIFEST_UNLOAD`) por
 *     organización receptora y año en su zona horaria. Los manifiestos de la
 *     Fase 5 conservan su número aleatorio.
 *   - Nace en DRAFT y pasa a GENERATED en la misma escritura que la
 *     instantánea (`content_snapshot`, plantilla v1), su `content_hash` y la
 *     plantilla; la transición la dispara el servicio (sin rol humano).
 *   - Las personas firmantes (`receiver_person_id`, `driver_signer_person_id`)
 *     quedan NULL hasta las firmas (migración `2026_11_14_000006`).
 *
 * D9/D10 (FR-018): la instantánea es un documento que ven la receptora y el
 * transportador. Solo lleva lo de esta planta: los grupos (tratamiento,
 * gestor, conteos y pesos), sin Generadores, sus sedes, sus residuos ni otras
 * paradas del recorrido.
 */
final class ManifestUnloadIssuer
{
    /**
     * v2 (spec 016, aclaración 10): el anexo `transfers` va sin el motivo. Los
     * MDE ya emitidos conservan su `template_version`.
     */
    public const TEMPLATE_VERSION = 'v2';

    public const SNAPSHOT_TIMEZONE = 'America/Bogota';

    public static function issueForReception(UnloadReception $reception, User $actor): ManifestUnload
    {
        $reception->loadMissing(['route', 'receivingOrganization', 'receivingBranch.municipality']);
        $route = $reception->route ?? throw new LogicException('La recepción no tiene recorrido.');
        $receiving = $reception->receivingOrganization;
        $timezone = $receiving->timezone ?: Organization::DEFAULT_TIMEZONE;
        $arrivedAt = self::arrivalAt($reception);

        $manifest = new ManifestUnload;
        $manifest->fill([
            'tenant_organization_id' => $receiving->id,
            'manifest_number' => self::generateManifestNumber($receiving),
            'unload_request_id' => $reception->unload_request_id,
            'receiving_branch_id' => $reception->receiving_branch_id,
            'receiving_organization_id' => $receiving->id,
            'vehicle_id' => $route->vehicle_id,
            'transport_personnel_id' => $route->transport_personnel_id,
            'unload_date' => Carbon::now()->setTimezone($timezone)->toDateString(),
            'unload_started_at' => $arrivedAt,
            'unload_completed_at' => $reception->weighed_at,
            'received_total_weight_kg' => self::sum($reception, 'received_weight_kg'),
            'rejected_total_weight_kg' => '0',
            'received_as_expected' => ! $reception->requires_conciliation,
            'is_active' => true,
        ]);
        $manifest->forceFill([
            'manifest_status_id' => self::statusId('DRAFT'),
            'transport_route_stop_id' => $reception->transport_route_stop_id,
        ])->save();

        $snapshot = self::buildSnapshot($manifest, $reception, $route, $arrivedAt);

        return ManifestUnloadWorkflowService::transition($manifest, $actor, 'GENERATED', authorizeActor: false, attributes: [
            'content_snapshot' => $snapshot,
            'content_hash' => ManifestLoadCanonical::contentHash($snapshot),
            'template_version' => self::TEMPLATE_VERSION,
        ]);
    }

    /**
     * Spec 015 (T029, aclaración 15): pasa el MDE vigente a VOIDED (apaga
     * `is_active`, libera el índice de la parada) con motivo, quién y cuándo;
     * conserva su instantánea y sus firmas. Conservación: anulación + 5 años
     * (sin firmas completas no hay `signed_at`; patrón P6 de la 013).
     */
    public static function void(ManifestUnload $manifest, string $reason, User $actor): ManifestUnload
    {
        $voidedAt = Carbon::now()->startOfSecond();

        return ManifestUnloadWorkflowService::transition($manifest, $actor, 'VOIDED', authorizeActor: false, attributes: [
            'voided_at' => $voidedAt,
            'voided_by' => $actor->id,
            'void_reason' => $reason,
            'retention_until' => ManifestUnloadSignatureService::retentionFrom($voidedAt),
            'version' => $manifest->version + 1,
        ]);
    }

    /**
     * Data-model §4: lo que se imprime, congelado.
     *
     * @return array<string, mixed>
     */
    public static function buildSnapshot(ManifestUnload $manifest, UnloadReception $reception, TransportRoute $route, ?Carbon $arrivedAt): array
    {
        $route->loadMissing(['organization', 'vehicle', 'driver.person']);
        $groups = $reception->groups()->orderBy('id')->get();
        $treatments = Treatment::query()->whereIn('id', $groups->pluck('treatment_id')->unique()->all())->pluck('name', 'id');
        $gestors = Organization::query()->whereIn('id', $groups->pluck('gestor_organization_id')->unique()->all())->get(['id', 'legal_name', 'tax_id'])->keyBy('id');
        $person = $route->driver?->person;

        return [
            'template_version' => self::TEMPLATE_VERSION,
            'manifest_number' => $manifest->manifest_number,
            'plant' => ['name' => $reception->receivingBranch?->name, 'address' => self::address($reception->receivingBranch)],
            'receiving_organization' => ['legal_name' => $reception->receivingOrganization?->legal_name, 'tax_id' => $reception->receivingOrganization?->tax_id],
            'carrier' => ['legal_name' => $route->organization?->legal_name, 'tax_id' => $route->organization?->tax_id],
            'vehicle' => ['plate_number' => $route->vehicle?->plate_number],
            'driver' => [
                'full_name' => $person?->full_name,
                'document_type' => $person?->document_type,
                'document_number' => $person?->document_number,
            ],
            'route' => ['route_code' => $route->route_code],
            // Spec 016 (decisión 2, R5): menciona los transbordos del recorrido
            // (todos los tramos TRANSFER); vacío si no hubo. Sin el motivo
            // (aclaración 10): la planta es un tercero.
            'transfers' => array_map(
                fn (array $transfer) => [...$transfer, 'at' => ManifestLoadCanonical::utc($transfer['at'])],
                TransportRouteSegment::transfersOf((int) $route->id),
            ),
            // T029 (aclaración 13): la receptora es la misma organización transportadora.
            'receiver_is_carrier' => (int) $reception->receiving_organization_id === (int) $route->organization_id,
            'arrived_at' => ManifestLoadCanonical::utc($arrivedAt),
            'weighed_at' => ManifestLoadCanonical::utc($reception->weighed_at),
            'requires_conciliation' => (bool) $reception->requires_conciliation,
            'groups' => $groups->map(fn (UnloadReceptionGroup $group) => [
                'treatment' => ['name' => $treatments[$group->treatment_id] ?? null],
                'gestor' => ['legal_name' => $gestors->get($group->gestor_organization_id)?->legal_name],
                'waste_count' => $group->waste_count,
                'generator_count' => $group->generator_count,
                'missing_weight_count' => $group->missing_weight_count,
                'loaded_weight_kg' => ManifestLoadCanonical::quantity($group->loaded_weight_kg),
                'declared_unload_kg' => ManifestLoadCanonical::quantity($group->declared_unload_kg),
                'partial_reason' => $group->partial_reason,
                'received_weight_kg' => ManifestLoadCanonical::quantity($group->received_weight_kg),
                'discrepancy_kg' => ManifestLoadCanonical::quantity($group->discrepancy_kg),
                'discrepancy_percentage' => $group->discrepancy_percentage === null ? null : number_format((float) $group->discrepancy_percentage, 2, '.', ''),
                'tolerance_percent' => $group->tolerance_percent === null ? null : number_format((float) $group->tolerance_percent, 2, '.', ''),
                'requires_conciliation' => (bool) $group->requires_conciliation,
            ])->values()->all(),
            'timezone' => self::SNAPSHOT_TIMEZONE,
        ];
    }

    /** R6: `MDE-{año}-{NNNNNN}` por organización receptora y año (su zona horaria). */
    public static function generateManifestNumber(Organization $receiving): string
    {
        $year = (int) Carbon::now()->setTimezone($receiving->timezone ?: Organization::DEFAULT_TIMEZONE)->format('Y');

        return sprintf('MDE-%d-%06d', $year, DocumentSequence::next($receiving->id, DocumentSequence::MANIFEST_UNLOAD, $year));
    }

    /** Spec 014: la llegada vigente al punto de descargue. */
    private static function arrivalAt(UnloadReception $reception): ?Carbon
    {
        return TransportRouteCheckpoint::query()
            ->where('transport_route_stop_id', $reception->transport_route_stop_id)
            ->where('checkpoint_type', TransportRouteCheckpoint::TYPE_ARRIVAL)
            ->active()
            ->first(['id', 'recorded_at'])?->recorded_at;
    }

    private static function sum(UnloadReception $reception, string $column): string
    {
        return $reception->groups()->get()->reduce(fn (string $carry, UnloadReceptionGroup $group) => bcadd($carry, (string) ($group->{$column} ?? '0'), 3), '0');
    }

    private static function address(?Branch $branch): ?string
    {
        $line = collect([$branch?->address, $branch?->municipality?->name])->filter(fn ($part) => filled($part))->implode(', ');

        return $line === '' ? null : $line;
    }

    private static function statusId(string $code): int
    {
        return ManifestStatus::query()->where('code', $code)->value('id')
            ?? throw new LogicException("Catálogo manifest_statuses sin el valor '{$code}' sembrado.");
    }
}
