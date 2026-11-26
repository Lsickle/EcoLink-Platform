<?php

namespace App\Listeners;

use App\Events\CertificateCorrectionAnswered;
use App\Models\Certificate;
use App\Notifications\CertificateCorrectionAnsweredNotification;
use App\Notifications\CertificateNotification;
use App\Services\OrganizationNotifier;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * Spec 021 (T026; FR-016, research R11): correo a los usuarios activos de
 * el Subgestor con el permiso del evento, vía `OrganizationNotifier` (con el respaldo
 * al correo de la organización). Solo si el certificado sigue en el estado
 * que dio origen al aviso y la organización del evento es la que
 * corresponde (defensa en profundidad).
 *
 * En cola y después del commit: un fallo del correo no toca el certificado.
 * Registrado por el descubrimiento automático de listeners.
 */
class NotifyCertificateCorrectionAnswered implements ShouldQueue
{
    public bool $afterCommit = true;

    public function handle(CertificateCorrectionAnswered $event): void
    {
        $certificate = Certificate::query()->find($event->certificateId);

        if ($certificate === null || $certificate->isRevoked() || $certificate->delivery_status !== Certificate::DELIVERY_PENDING_ENABLEMENT || $certificate->subgestor_organization_id !== $event->organizationId) {
            return;
        }

        OrganizationNotifier::notify($event->organizationId, $event->permission, new CertificateCorrectionAnsweredNotification(CertificateNotification::detailsFor($certificate, $event->deliveryEventId)));
    }
}
