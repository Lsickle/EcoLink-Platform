<?php

namespace App\Listeners;

use App\Events\WeightDistributionPending;
use App\Models\WeightDistribution;
use App\Notifications\WeightDistributionPendingNotification;
use App\Services\OrganizationNotifier;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * Spec 020 (US4, T041; research R9, FR-020b): correo "Tienes un descargue por
 * distribuir" a los usuarios activos de la transportadora con el permiso del
 * evento (`weight_distributions.manage`), vía `OrganizationNotifier` (con el
 * respaldo al correo de la organización). Nunca a los generadores
 * (Clarification 8) ni a la receptora: el destinatario es solo
 * `organizationId`.
 *
 * En cola y después del commit: un fallo del correo no toca la distribución.
 * Registrado por el descubrimiento automático de listeners (`app/Listeners`).
 */
class NotifyWeightDistributionPending implements ShouldQueue
{
    public bool $afterCommit = true;

    public function handle(WeightDistributionPending $event): void
    {
        $distribution = WeightDistribution::query()
            ->with(['reception:id,transport_route_id,receiving_branch_id,weighed_at', 'reception.route:id,route_code', 'reception.receivingBranch:id,name', 'receivingOrganization:id,legal_name'])
            ->withSum('groups as total_base_kg', 'base_kg')
            ->find($event->distributionId);

        if ($distribution === null || $distribution->isConfirmed() || $distribution->carrier_organization_id !== $event->organizationId) {
            return;
        }

        OrganizationNotifier::notify($event->organizationId, $event->permission, new WeightDistributionPendingNotification([
            'uuid' => $distribution->uuid,
            'route_code' => $distribution->reception?->route?->route_code,
            'plant' => $distribution->reception?->receivingBranch?->name,
            'receiving_organization' => $distribution->receivingOrganization?->legal_name,
            'weighed_at' => $distribution->reception?->weighed_at?->toIso8601ZuluString(),
            'total_base_kg' => bcadd((string) ($distribution->total_base_kg ?? '0'), '0', 3),
        ]));
    }
}
