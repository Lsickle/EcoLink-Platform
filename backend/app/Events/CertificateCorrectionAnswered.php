<?php

namespace App\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Spec 021 (T026; research R11, FR-016): el gestor respondió la corrección sin revocar (Clarification 26) y el certificado volvió a "por habilitar"; se dirige al Subgestor, `certificates.manage`.
 *
 * Evento de dominio DIRIGIDO POR PERMISO (como `WeightDistributionPending`):
 * la organización que debe enterarse y el permiso de sus usuarios, no
 * usuarios concretos; la futura bandeja de notificaciones agregará su propio
 * listener. No lleva notas ni motivos (Clarification 28). Después del commit.
 */
class CertificateCorrectionAnswered implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public readonly int $certificateId,
        public readonly int $organizationId,
        public readonly string $permission,
        // Spec 022 (T023, FR-003): el `certificate_delivery_events` que originó el aviso; la clave de la bandeja se arma con él.
        public readonly int $deliveryEventId,
    ) {}
}
