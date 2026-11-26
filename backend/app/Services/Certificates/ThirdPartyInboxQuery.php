<?php

namespace App\Services\Certificates;

use App\Models\Organization;
use App\Models\ThirdPartyCertificate;
use App\Models\UnloadReception;
use App\Models\User;
use App\Models\WasteServiceRequest;
use App\Policies\CertificatePolicy;
use App\Policies\ThirdPartyCertificatePolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Spec 021 (T039; contracts §1, fila `third_party`; FR-026; research R3):
 * pestaña `third_party` de la bandeja, una fila por solicitud de servicio.
 *
 *   - TRANSPORTER: solicitudes con algún descargue EXTERNAL de su
 *     organización con distribución confirmada no anulada (por certificado
 *     del tercero) o con un certificado del tercero que ella subió;
 *     `can_upload` si puede subir (`ThirdPartyCertificatePolicy::mayUpload`)
 *     y algún gestor externo está listo;
 *   - GENERATOR / PARENT (RN-188, solo lectura): sus solicitudes (o las de
 *     sus hijas directas) con algún certificado del tercero vigente;
 *     `can_upload` false.
 * Con las dos perspectivas, la unión. Filtros: `generator_id`, `branch_id`,
 * `service_request_id`, `service_request_code` (residuo y fechas no
 * aplican a esta pestaña).
 *
 * Fila: `{service_request{id,uuid,code}, generator{id,name}, branch{id,name},
 * external_gestors: [{id, name, has_current_certificate}], last_uploaded_at,
 * can_upload}`; los gestores externos son los de referencia de sus
 * descargues EXTERNAL (de la transportadora del actor, si solo la ve como
 * tal) más los que ya tienen certificado del tercero visible. Consultas
 * acotadas por página.
 */
final class ThirdPartyInboxQuery
{
    private const OWNER_PERSPECTIVES = [CertificatePolicy::PERSPECTIVE_GENERATOR, CertificatePolicy::PERSPECTIVE_PARENT];

    /** Si la organización es la transportadora de algún descargue EXTERNAL (spec 015). */
    public static function hasExternalReceptions(int $organizationId): bool
    {
        return DB::table('unload_receptions')
            ->where('tenant_organization_id', $organizationId)
            ->where('mode', UnloadReception::MODE_EXTERNAL)
            ->exists();
    }

    /**
     * @param  list<string>  $perspectives
     * @param  array<string, mixed>  $filters
     * @return Builder<WasteServiceRequest>
     */
    public static function rows(User $actor, array $perspectives, array $filters = []): Builder
    {
        $query = WasteServiceRequest::query();
        $organizationId = $actor->tenant_organization_id;
        $asTransporter = in_array(CertificateInboxQuery::PERSPECTIVE_TRANSPORTER, $perspectives, true);
        $asOwner = array_intersect(self::OWNER_PERSPECTIVES, $perspectives) !== [];

        if ($organizationId === null || $actor->isPlatformStaff() || ! $actor->hasPermission(CertificatePolicy::READ_PERMISSION) || (! $asTransporter && ! $asOwner)) {
            return $query->whereRaw('1 = 0');
        }

        $query->where(function (Builder $union) use ($asTransporter, $asOwner, $organizationId) {
            if ($asTransporter) {
                $union->orWhereExists(fn (QueryBuilder $external) => self::confirmedExternal($external, $organizationId))
                    ->orWhereExists(fn (QueryBuilder $uploaded) => $uploaded->select(DB::raw(1))->from('third_party_certificates as tpc')
                        ->whereColumn('tpc.service_request_id', 'waste_service_requests.id')
                        ->where('tpc.tenant_organization_id', $organizationId));
            }

            if ($asOwner) {
                $union->orWhere(fn (Builder $owned) => $owned
                    ->where(fn (Builder $owner) => $owner
                        ->where('waste_service_requests.organization_id', $organizationId)
                        ->orWhereIn('waste_service_requests.organization_id', fn (QueryBuilder $children) => $children
                            ->select('id')->from('organizations')->where('parent_organization_id', $organizationId)))
                    ->whereExists(fn (QueryBuilder $current) => $current->select(DB::raw(1))->from('third_party_certificates as tpc')
                        ->whereColumn('tpc.service_request_id', 'waste_service_requests.id')
                        ->where('tpc.is_current', true)));
            }
        });

        $query
            ->when(isset($filters['generator_id']), fn (Builder $q) => $q->where('waste_service_requests.organization_id', (int) $filters['generator_id']))
            ->when(isset($filters['branch_id']), fn (Builder $q) => $q->where('waste_service_requests.branch_id', (int) $filters['branch_id']))
            ->when(isset($filters['service_request_id']), fn (Builder $q) => $q->where('waste_service_requests.id', (int) $filters['service_request_id']))
            ->when(isset($filters['service_request_code']), fn (Builder $q) => $q->where('waste_service_requests.request_code', (string) $filters['service_request_code']));

        return $query->orderByDesc('waste_service_requests.id');
    }

    /**
     * Filas de una página (consultas acotadas: gestores, certificados y
     * nombres en lote).
     *
     * @param  Collection<int, WasteServiceRequest>  $requests
     * @param  list<string>  $perspectives
     * @return list<array<string, mixed>>
     */
    public static function present(Collection $requests, User $actor, array $perspectives): array
    {
        if ($requests->isEmpty()) {
            return [];
        }

        $organizationId = (int) $actor->tenant_organization_id;
        $asTransporter = in_array(CertificateInboxQuery::PERSPECTIVE_TRANSPORTER, $perspectives, true);
        $asOwner = array_intersect(self::OWNER_PERSPECTIVES, $perspectives) !== [];
        $ids = $requests->pluck('id')->all();
        $requests->loadMissing(['organization:id,legal_name,parent_organization_id', 'branch:id,name']);

        $appearances = ThirdPartyCertificateService::appearances($ids)->groupBy('service_request_id');
        $certificates = ThirdPartyCertificate::query()->whereIn('service_request_id', $ids)
            ->get(['id', 'service_request_id', 'external_gestor_organization_id', 'tenant_organization_id', 'is_current', 'created_at'])
            ->groupBy('service_request_id');
        $mayUpload = $asTransporter && ! $actor->isPlatformStaff()
            && $actor->tenantOrganization?->is_active === true
            && $actor->hasPermission(CertificatePolicy::MANAGE_PERMISSION)
            && ThirdPartyCertificatePolicy::hasUploadRole($actor);

        $rows = [];
        $gestorIds = [];

        foreach ($requests as $request) {
            // Sus solicitudes (o de sus hijas) las ve completas; como transportadora, solo lo suyo.
            $ownsRow = $asOwner && ($request->organization_id === $organizationId || $request->organization?->parent_organization_id === $organizationId);
            $requestAppearances = collect($appearances->get($request->id, []));
            $ownAppearances = $requestAppearances->where('tenant_organization_id', $organizationId);
            $visibleCertificates = collect($certificates->get($request->id, []))
                ->filter(fn (ThirdPartyCertificate $certificate) => $ownsRow || $certificate->tenant_organization_id === $organizationId);

            $gestors = ($ownsRow ? $requestAppearances : $ownAppearances)->pluck('gestor_organization_id')
                ->merge($visibleCertificates->pluck('external_gestor_organization_id'))
                ->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();
            $gestorIds = [...$gestorIds, ...$gestors];

            $rows[] = [
                'request' => $request,
                'gestors' => $gestors,
                'current' => $visibleCertificates->where('is_current', true)->pluck('external_gestor_organization_id')->map(fn ($id) => (int) $id)->all(),
                'last_uploaded_at' => $visibleCertificates->max('created_at'),
                'can_upload' => $mayUpload && $ownAppearances->isNotEmpty() && ThirdPartyCertificateService::anyReady($ownAppearances),
            ];
        }

        $names = Organization::query()->whereKey(array_values(array_unique($gestorIds)))->pluck('legal_name', 'id');

        return array_map(fn (array $row) => [
            'service_request' => ['id' => $row['request']->id, 'uuid' => $row['request']->uuid, 'code' => $row['request']->request_code],
            'generator' => $row['request']->organization === null ? null : ['id' => $row['request']->organization->id, 'name' => $row['request']->organization->legal_name],
            'branch' => $row['request']->branch === null ? null : ['id' => $row['request']->branch->id, 'name' => $row['request']->branch->name],
            'external_gestors' => array_map(fn (int $id) => [
                'id' => $id,
                'name' => $names->get($id),
                'has_current_certificate' => in_array($id, $row['current'], true),
            ], $row['gestors']),
            'last_uploaded_at' => $row['last_uploaded_at']?->toIso8601ZuluString(),
            'can_upload' => $row['can_upload'],
        ], $rows);
    }

    /**
     * Descargue EXTERNAL de la organización con ítems de la solicitud y
     * línea en una distribución confirmada no anulada.
     */
    private static function confirmedExternal(QueryBuilder $query, int $organizationId): void
    {
        $query->select(DB::raw(1))
            ->from('unload_reception_group_items as gi')
            ->join('unload_reception_groups as g', 'g.id', '=', 'gi.unload_reception_group_id')
            ->join('unload_receptions as r', 'r.id', '=', 'g.unload_reception_id')
            ->join('transport_schedule_items as tsi', 'tsi.id', '=', 'gi.transport_schedule_item_id')
            ->join('waste_service_request_items as wsri', 'wsri.id', '=', 'tsi.waste_service_request_item_id')
            ->join('weight_distribution_lines as l', 'l.unload_reception_group_item_id', '=', 'gi.id')
            ->join('weight_distributions as d', 'd.id', '=', 'l.weight_distribution_id')
            ->whereColumn('wsri.service_request_id', 'waste_service_requests.id')
            ->where('r.mode', UnloadReception::MODE_EXTERNAL)
            ->where('r.tenant_organization_id', $organizationId)
            ->whereNotNull('d.confirmed_at')
            ->whereNull('d.annulled_at');
    }
}
