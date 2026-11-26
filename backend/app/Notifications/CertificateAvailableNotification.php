<?php

namespace App\Notifications;

/**
 * Spec 021 (T026; FR-016, research R11): aviso al generador de que un certificado le quedó disponible (FR-012, FR-014). Lo envía `NotifyCertificateAvailable` por
 * `OrganizationNotifier`.
 */
class CertificateAvailableNotification extends CertificateNotification
{
    protected function inboxCode(): string
    {
        return 'certificate.available';
    }

    protected function subjectPrefix(): string
    {
        return 'Tienes un certificado disponible';
    }

    protected function intro(): string
    {
        return 'Ya puede consultar y descargar el certificado de tratamiento y disposición final de su solicitud de servicio.';
    }

    protected function actionLabel(): string
    {
        return 'Ver el certificado';
    }

    protected function closingNote(): ?string
    {
        return null;
    }
}
