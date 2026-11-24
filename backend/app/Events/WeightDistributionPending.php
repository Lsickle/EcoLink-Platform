<?php

namespace App\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Spec 020 (US4, T041; research R9, contracts §8, FR-020b): una distribución
 * de pesos con Subgestor quedó "Por distribuir". Evento de dominio DIRIGIDO
 * POR PERMISO: lleva la organización que debe actuar y el permiso de quienes
 * deben enterarse, no usuarios concretos. Hoy lo escucha
 * `NotifyWeightDistributionPending` (correo); el futuro sistema de
 * notificaciones con bandeja agregará su propio listener sin tocar esto.
 *
 * Se despacha después del commit (`ShouldDispatchAfterCommit`): si la
 * preparación se revierte, no sale.
 */
class WeightDistributionPending implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public readonly int $distributionId,
        public readonly int $organizationId,
        public readonly string $permission,
    ) {}
}
