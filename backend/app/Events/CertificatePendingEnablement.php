<?php

namespace App\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Spec 021 (T026; research R11, FR-016): un certificado emitido con Subgestor quedó "por habilitar" (FR-013); se dirige al Subgestor, `certificates.manage`.
 *
 * Evento de dominio DIRIGIDO POR PERMISO (como `WeightDistributionPending`):
 * la organización que debe enterarse y el permiso de sus usuarios, no
 * usuarios concretos; la futura bandeja de notificaciones agregará su propio
 * listener. No lleva notas ni motivos (Clarification 28). Después del commit.
 */
class CertificatePendingEnablement implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public readonly int $certificateId,
        public readonly int $organizationId,
        public readonly string $permission,
    ) {}
}
