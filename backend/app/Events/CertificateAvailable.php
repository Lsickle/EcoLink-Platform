<?php

namespace App\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Spec 021 (T026; research R11, FR-016): un certificado le quedó disponible al generador (FR-012, al emitir sin Subgestor, o FR-014, al habilitarse); se dirige al generador, `certificates.read`.
 *
 * Evento de dominio DIRIGIDO POR PERMISO (como `WeightDistributionPending`):
 * la organización que debe enterarse y el permiso de sus usuarios, no
 * usuarios concretos; la futura bandeja de notificaciones agregará su propio
 * listener. No lleva notas ni motivos (Clarification 28). Después del commit.
 */
class CertificateAvailable implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public readonly int $certificateId,
        public readonly int $organizationId,
        public readonly string $permission,
    ) {}
}
