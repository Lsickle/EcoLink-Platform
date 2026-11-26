<?php

namespace App\Notifications;

/**
 * Spec 021 (T026; FR-016, research R11): aviso al Subgestor de que el gestor respondió una corrección y el certificado volvió a quedar por habilitar (Clarification 26). Lo envía `NotifyCertificateCorrectionAnswered` por
 * `OrganizationNotifier`.
 */
class CertificateCorrectionAnsweredNotification extends CertificateNotification
{
    protected function inboxCode(): string
    {
        return 'certificate.correction_answered';
    }

    protected function inboxKeysByDeliveryEvent(): bool
    {
        return true;
    }

    protected function subjectPrefix(): string
    {
        return 'El gestor respondió la corrección';
    }

    protected function intro(): string
    {
        return 'El gestor respondió la corrección que pidió. El certificado volvió a quedar por habilitar; la respuesta está en el detalle.';
    }

    protected function actionLabel(): string
    {
        return 'Revisar el certificado';
    }

    protected function closingNote(): ?string
    {
        return null;
    }
}
