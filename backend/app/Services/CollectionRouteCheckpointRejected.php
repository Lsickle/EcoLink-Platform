<?php

namespace App\Services;

use Illuminate\Validation\ValidationException;

/**
 * Spec 014 (contracts §1, research R4): una marca de paso o una acción del
 * punto rechazada por el orden estricto (aclaración 4). Es un 422 normal
 * (`errors`) más `code` y, según el caso, datos para enlazar (`recorded_at`,
 * `manifest_load`). El controlador lo serializa en `execute()`.
 */
class CollectionRouteCheckpointRejected extends ValidationException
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

    public string $apiCode = '';

    /** @var array<string, mixed> */
    public array $extra = [];

    /**
     * @param  array<string, mixed>  $extra
     */
    public static function because(string $code, string $field, string $message, array $extra = []): self
    {
        $exception = self::withMessages([$field => [$message]]);
        $exception->apiCode = $code;
        $exception->extra = $extra;

        return $exception;
    }

    /** @return array<string, mixed> */
    public function body(): array
    {
        return ['message' => $this->getMessage(), 'errors' => $this->errors(), 'code' => $this->apiCode, ...$this->extra];
    }
}
