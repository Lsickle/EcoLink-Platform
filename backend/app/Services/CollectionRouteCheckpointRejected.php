<?php

namespace App\Services;

use App\Exceptions\CodedUnprocessable;

/**
 * Spec 014 (contracts §1, research R4): una marca de paso o una acción del
 * punto rechazada por el orden estricto (aclaración 4). Es un 422 normal
 * (`errors`) más `code` y, según el caso, datos para enlazar (`recorded_at`,
 * `manifest_load`).
 *
 * Revisión de código (hallazgo 10): la forma y la serialización viven en
 * `CodedUnprocessable` (se renderiza sola); esta clase solo agrupa los
 * códigos de la ejecución del recorrido y del residuo adicional.
 */
class CollectionRouteCheckpointRejected extends CodedUnprocessable
{
    public const ROUTE_NOT_EXECUTING = 'ROUTE_NOT_EXECUTING';

    public const STOP_NOT_PENDING = 'STOP_NOT_PENDING';

    public const ALREADY_RECORDED = 'ALREADY_RECORDED';

    public const ARRIVAL_REQUIRED = 'ARRIVAL_REQUIRED';

    public const OUTCOME_REQUIRED = 'OUTCOME_REQUIRED';

    public const MANIFEST_NOT_SIGNED = 'MANIFEST_NOT_SIGNED';

    /** Spec 014 (US4, contracts §1 "void", FR-014 a FR-018). */
    public const ROUTE_CLOSED = 'ROUTE_CLOSED';

    public const LATER_CHECKPOINT_EXISTS = 'LATER_CHECKPOINT_EXISTS';

    public const MANIFEST_EXISTS = 'MANIFEST_EXISTS';

    public const OUTCOME_EXISTS = 'OUTCOME_EXISTS';

    public const ALREADY_VOIDED = 'ALREADY_VOIDED';

    /** Spec 014 (US5, contracts §3, FR-028 a FR-035): residuo adicional en el punto. */
    public const NOT_ELIGIBLE = 'NOT_ELIGIBLE';

    public const ALREADY_IN_STOP = 'ALREADY_IN_STOP';

    public const INVALID_UNLOAD_STOP = 'INVALID_UNLOAD_STOP';

    public const NOT_ADDED_ON_SITE = 'NOT_ADDED_ON_SITE';

    public const ALREADY_WITHDRAWN = 'ALREADY_WITHDRAWN';

    /**
     * Spec 014 (T049, revisión de seguridad T048 H2): la organización que
     * programa ya no está autorizada para la solicitud del punto (p. ej. el
     * Gestor revocó la Modalidad 3).
     */
    public const CARRIER_NOT_AUTHORIZED = 'CARRIER_NOT_AUTHORIZED';

    /** Spec 015 (aclaración 8, FR-014a): salida de un descargue sin la recepción cerrada. */
    public const RECEPTION_NOT_CLOSED = 'RECEPTION_NOT_CLOSED';

    /** Spec 015 (US2, T015): corregir cantidades con el descargue ya declarado. */
    public const RECEPTION_DECLARED = 'RECEPTION_DECLARED';

    /** Spec 015 (ajuste): anular la llegada de un descargue con la recepción ya declarada. */
    public const RECEPTION_EXISTS = 'RECEPTION_EXISTS';
}
