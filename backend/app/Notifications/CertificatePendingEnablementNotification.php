<?php

namespace App\Notifications;

/**
 * Spec 021 (T026; FR-016, research R11): aviso al Subgestor de que un certificado emitido le quedó por habilitar para el generador (FR-013, Clarification 24). Lo envía `NotifyCertificatePendingEnablement` por
 * `OrganizationNotifier`.
 */
class CertificatePendingEnablementNotification extends CertificateNotification
{
    protected function inboxCode(): string
    {
        return 'certificate.pending_enablement';
    }

    protected function subjectPrefix(): string
    {
        return 'Tienes un certificado por habilitar';
    }

    protected function intro(): string
    {
        return 'El gestor emitió un certificado de un servicio que usted intermedió. El generador no lo verá hasta que usted lo habilite.';
    }

    protected function actionLabel(): string
    {
        return 'Revisar el certificado';
    }

    protected function closingNote(): ?string
    {
        return 'Puede habilitarlo, retenerlo con una nota o pedir corrección al gestor.';
    }
}
