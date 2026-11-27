<?php

namespace App\Notifications\Contracts;

/**
 * Spec 024 (research R3; FR-003, RN-NOT-157, RTX-006, Clarification 6): un
 * correo de cuenta y seguridad declara los valores EXACTOS que nunca pueden
 * quedar en el historial (token de activación, código de verificación,
 * contraseña temporal). `MailHistoryRecorder` los reemplaza por "••••" en el
 * asunto y el texto antes de guardar, y además aplica el filtro genérico de
 * `SecretMasker` (URLs con token/firma/código y códigos de 6 dígitos). El
 * HTML de estos correos no se guarda.
 */
interface MasksMailHistory
{
    /**
     * @return list<string>
     */
    public function mailSecrets(): array;
}
