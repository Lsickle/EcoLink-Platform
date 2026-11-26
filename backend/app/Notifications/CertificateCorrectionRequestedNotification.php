<?php

namespace App\Notifications;

/**
 * Spec 021 (T026; FR-016, research R11): aviso al gestor emisor de que el Subgestor pidió corregir un certificado (FR-015). Lo envía `NotifyCertificateCorrectionRequested` por
 * `OrganizationNotifier`.
 */
class CertificateCorrectionRequestedNotification extends CertificateNotification
{
    protected function inboxCode(): string
    {
        return 'certificate.correction_requested';
    }

    protected function inboxKeysByDeliveryEvent(): bool
    {
        return true;
    }

    protected function subjectPrefix(): string
    {
        return 'Te pidieron corregir un certificado';
    }

    protected function intro(): string
    {
        return 'El Subgestor pidió una corrección de un certificado emitido por su organización. El motivo está en el detalle del certificado.';
    }

    protected function actionLabel(): string
    {
        return 'Ver la corrección';
    }

    protected function closingNote(): ?string
    {
        return 'Puede revocarlo y emitir una nueva versión, o responder con una nota sin revocar.';
    }
}
