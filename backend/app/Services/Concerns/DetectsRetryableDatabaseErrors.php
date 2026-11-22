<?php

namespace App\Services\Concerns;

use Illuminate\Database\DeadlockException;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Database\DetectsLostConnections;
use Throwable;

/**
 * Spec 001 (aclaración 1, FR-005) y spec 018 (FR-005), hallazgo de la revisión
 * de código (2026-11-21): errores de la base que no son de la fila o del
 * grupo, sino transitorios. Las cargas masivas los relanzan para que el job
 * reintente el bloque en vez de guardarlos como ERROR permanente:
 *
 * - conexión perdida (`DetectsLostConnections`);
 * - deadlock (40P01) y fallo de serialización (40001)
 *   (`DetectsConcurrencyErrors`); dentro de una transacción anidada Laravel
 *   los envuelve en `DeadlockException`;
 * - lock timeout de PostgreSQL (55P03, `lock_timeout`), que el detector de
 *   Laravel no reconoce.
 */
trait DetectsRetryableDatabaseErrors
{
    use DetectsConcurrencyErrors, DetectsLostConnections;

    protected function isRetryableDatabaseError(Throwable $e): bool
    {
        return $e instanceof DeadlockException
            || $this->causedByLostConnection($e)
            || $this->causedByConcurrencyError($e)
            || (string) $e->getCode() === '55P03'
            || str_contains($e->getMessage(), 'canceling statement due to lock timeout');
    }
}
