<?php

namespace App\Services;

use App\Models\ManifestLoad;
use App\Models\ManifestLoadSignature;

/**
 * Spec 016 (aclaración 18, T020; revisión de seguridad N1): resultado de
 * `ManifestLoadSignatureService::record()`. Lleva lo que se decidió DENTRO de
 * la transacción de la firma (modo de captura guardado y qué habilitó la
 * firma remota del transportador), para que la auditoría no lo recalcule
 * después del commit, cuando una reasignación o un traspaso ya pudo
 * cambiarlo.
 */
final readonly class ManifestLoadSignatureOutcome
{
    public const ENABLED_BY_REPLACEMENT = 'replacement';

    public const ENABLED_BY_SEGMENT = 'segment';

    public function __construct(
        public ManifestLoad $manifestLoad,
        public ManifestLoadSignature $signature,
        /** `replacement` | `segment` | null (firma en sitio o sin habilitación remota). */
        public ?string $remoteEnabledBy = null,
        public ?int $remoteEnabledBySegmentId = null,
    ) {}
}
