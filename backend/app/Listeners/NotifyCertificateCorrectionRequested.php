<?php

namespace App\Listeners;

use App\Events\CertificateCorrectionRequested;
use App\Models\Certificate;
use App\Notifications\CertificateCorrectionRequestedNotification;
use App\Notifications\CertificateNotification;
use App\Policies\CertificatePolicy;
use App\Services\OrganizationNotifier;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * Spec 021 (T026; FR-016, research R11): correo a los usuarios activos de
 * el gestor emisor con el permiso del evento, vía `OrganizationNotifier` (con el respaldo
 * al correo de la organización). Solo si el certificado sigue en el estado
 * que dio origen al aviso y la organización del evento es la que
 * corresponde (defensa en profundidad). Spec 029 (I2): la corrección pedida
 * llega además a quienes tienen algún permiso de firma del gestor.
 *
 * En cola y después del commit: un fallo del correo no toca el certificado.
 * Registrado por el descubrimiento automático de listeners.
 */
class NotifyCertificateCorrectionRequested implements ShouldQueue
{
    public bool $afterCommit = true;

    public function handle(CertificateCorrectionRequested $event): void
    {
        $certificate = Certificate::query()->find($event->certificateId);

        if ($certificate === null || $certificate->isRevoked() || $certificate->delivery_status !== Certificate::DELIVERY_CORRECTION_REQUESTED || $certificate->gestor_organization_id !== $event->organizationId) {
            return;
        }

        // Spec 029 (I2): también a quienes pueden firmar (responden la corrección, Clarification 12).
        OrganizationNotifier::notifyAny(
            $event->organizationId,
            [$event->permission, ...array_values(CertificatePolicy::SLOT_PERMISSIONS)],
            new CertificateCorrectionRequestedNotification(CertificateNotification::detailsFor($certificate, $event->deliveryEventId)),
        );
    }
}
