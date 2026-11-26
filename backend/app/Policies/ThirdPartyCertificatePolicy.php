<?php

namespace App\Policies;

use App\Models\Organization;
use App\Models\ThirdPartyCertificate;
use App\Models\User;
use App\Models\WasteServiceRequest;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Spec 021 (T039; contracts §8; FR-026, FR-027; research R3, R10;
 * Clarifications 4, 15; RN-188): quién ve y quién sube el certificado del
 * tercero de una solicitud de servicio.
 *
 * Partes de la solicitud (sin mirar el permiso; deciden entre 403 y el 404
 * idéntico):
 *   - staff: todo, solo lectura;
 *   - transportadora: organización dueña (`tenant_organization_id`) de
 *     alguna recepción de descargue con ítems de la solicitud; ve los que
 *     ella subió;
 *   - generador (`waste_service_requests.organization_id`) y su **matriz**
 *     (hijas directas, RN-188, solo lectura): todos los de la solicitud;
 *   - Subgestor: la contraparte CHAIN/DELEGATED con el rol de negocio
 *     SUBGESTOR activo (como R4): todos los de la solicitud.
 * Ver exige `certificates.read`.
 *
 * Subir/reemplazar (`mayUpload`): transportadora de la solicitud, con
 * `certificates.manage`, rol ADMINISTRADOR, OPERACIONES o LOGÍSTICA (R10),
 * organización activa, nunca staff. Que haya un descargue EXTERNAL de ese
 * gestor y su distribución confirmada lo valida el servicio (422).
 */
class ThirdPartyCertificatePolicy
{
    /** Research R10: roles de la transportadora que suben el certificado del tercero. */
    public const UPLOAD_ROLE_CODES = ['ADMINISTRADOR', 'OPERACIONES', 'LOGÍSTICA'];

    public const NOT_FOUND_MESSAGE = 'No se encontró la solicitud de servicio.';

    /** Descargar un certificado del tercero (contracts §8). */
    public function view(User $actor, ThirdPartyCertificate $certificate): bool
    {
        return $actor->hasPermission(CertificatePolicy::READ_PERMISSION) && self::sees($actor, $certificate);
    }

    /** Reemplazar: el vigente, por quien puede subir. */
    public function replace(User $actor, ThirdPartyCertificate $certificate): bool
    {
        return $certificate->is_current
            && $certificate->tenant_organization_id === $actor->tenant_organization_id
            && self::mayUpload($actor, $certificate->serviceRequest);
    }

    /** Si el actor es parte de la solicitud (sin mirar el permiso). */
    public static function isPartyOf(User $actor, WasteServiceRequest $request): bool
    {
        if ($actor->isPlatformStaff()) {
            return true;
        }

        $organizationId = $actor->tenant_organization_id;

        if ($organizationId === null) {
            return false;
        }

        return $request->organization_id === $organizationId
            || self::isParentOf($organizationId, $request->organization_id)
            || self::isSubgestorOf($organizationId, $request)
            || self::isTransporterOf($organizationId, $request->id);
    }

    /** Contracts §8: subir o reemplazar. */
    public static function mayUpload(User $actor, ?WasteServiceRequest $request): bool
    {
        if ($request === null
            || $actor->isPlatformStaff()
            || $actor->tenantOrganization?->is_active !== true
            || ! $actor->hasPermission(CertificatePolicy::MANAGE_PERMISSION)
            || ! self::hasUploadRole($actor)) {
            return false;
        }

        return self::isTransporterOf((int) $actor->tenant_organization_id, $request->id);
    }

    /** ADMINISTRADOR, OPERACIONES o LOGÍSTICA (R10). */
    public static function hasUploadRole(User $actor): bool
    {
        foreach (self::UPLOAD_ROLE_CODES as $roleCode) {
            if ($actor->hasRole($roleCode)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Los certificados del tercero que el actor ve de una solicitud de la que
     * es parte: la transportadora solo los suyos, salvo que además sea
     * generador, matriz o Subgestor de la solicitud.
     *
     * @param  Builder<ThirdPartyCertificate>  $query
     */
    public static function applyVisibility(Builder $query, User $actor, WasteServiceRequest $request): void
    {
        $query->where('service_request_id', $request->id);

        if (! $actor->hasPermission(CertificatePolicy::READ_PERMISSION) || ! self::isPartyOf($actor, $request)) {
            $query->whereRaw('1 = 0');

            return;
        }

        if (! self::seesAllOf($actor, $request)) {
            $query->where('tenant_organization_id', $actor->tenant_organization_id);
        }
    }

    /** Si el actor ve este certificado del tercero (sin mirar el permiso). */
    public static function sees(User $actor, ThirdPartyCertificate $certificate): bool
    {
        $request = $certificate->serviceRequest;

        if ($request === null || ! self::isPartyOf($actor, $request)) {
            return false;
        }

        return self::seesAllOf($actor, $request) || $certificate->tenant_organization_id === $actor->tenant_organization_id;
    }

    /**
     * T042 H10 (decisión del usuario 2026-11-25; FR-027): el motivo del
     * reemplazo lo ven quien subió esa versión (la transportadora), el
     * Subgestor de la solicitud y el staff; el generador y la matriz ven el
     * certificado, pero no el motivo.
     */
    public static function seesReplacementReason(User $actor, ThirdPartyCertificate $certificate): bool
    {
        if ($actor->isPlatformStaff()) {
            return true;
        }

        $organizationId = $actor->tenant_organization_id;

        if ($organizationId === null) {
            return false;
        }

        return $certificate->tenant_organization_id === $organizationId
            || ($certificate->serviceRequest !== null && self::isSubgestorOf((int) $organizationId, $certificate->serviceRequest));
    }

    /** Staff, generador, matriz y Subgestor ven todos los de la solicitud. */
    private static function seesAllOf(User $actor, WasteServiceRequest $request): bool
    {
        if ($actor->isPlatformStaff()) {
            return true;
        }

        $organizationId = (int) $actor->tenant_organization_id;

        return $request->organization_id === $organizationId
            || self::isParentOf($organizationId, $request->organization_id)
            || self::isSubgestorOf($organizationId, $request);
    }

    private static function isParentOf(int $organizationId, ?int $generatorId): bool
    {
        return $generatorId !== null
            && Organization::query()->whereKey($generatorId)->where('parent_organization_id', $organizationId)->exists();
    }

    /** Research R4: la contraparte intermediaria con el rol SUBGESTOR activo. */
    private static function isSubgestorOf(int $organizationId, WasteServiceRequest $request): bool
    {
        return $request->counterparty_organization_id === $organizationId
            && in_array($request->effectiveFlowType(), [WasteServiceRequest::FLOW_CHAIN, WasteServiceRequest::FLOW_DELEGATED], true)
            && in_array('SUBGESTOR', Organization::query()->find($organizationId)?->activeBusinessRoleCodes() ?? [], true);
    }

    /** Dueña de alguna recepción de descargue (cualquier modo) con ítems de la solicitud. */
    private static function isTransporterOf(int $organizationId, int $serviceRequestId): bool
    {
        return DB::table('unload_receptions as r')
            ->join('unload_reception_groups as g', 'g.unload_reception_id', '=', 'r.id')
            ->join('unload_reception_group_items as gi', 'gi.unload_reception_group_id', '=', 'g.id')
            ->join('transport_schedule_items as tsi', 'tsi.id', '=', 'gi.transport_schedule_item_id')
            ->join('waste_service_request_items as wsri', 'wsri.id', '=', 'tsi.waste_service_request_item_id')
            ->where('r.tenant_organization_id', $organizationId)
            ->where('wsri.service_request_id', $serviceRequestId)
            ->exists();
    }
}
