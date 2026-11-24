<?php

namespace App\Jobs;

use App\Models\UnloadReception;
use App\Models\User;
use App\Services\SecurityEventLogger;
use App\Services\WeightDistribution\WeightDistributionReadiness;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Spec 020 (US3, T025; research R4, FR-024, Clarification 20): prepara la
 * distribución de pesos de un descargue fuera de la transacción del cierre
 * (`UnloadReceptionService::completeStop()`) o del acuerdo
 * (`ConciliationService::accept()` / `registerSingleParty()`).
 *
 *   - Se encola después del commit ({@see self::dispatchAfterCommit()}); si
 *     la acción se revierte, no sale. Un fallo al encolar se reporta sin
 *     romper la respuesta: el cierre o el acuerdo ya están hechos.
 *   - `WeightDistributionReadiness::evaluate()` es idempotente: reintentar
 *     (3 intentos con backoff) o correr dos veces deja una sola distribución.
 *   - Si se agotan los intentos, `failed()` registra
 *     `WEIGHT_DISTRIBUTION_PREPARE_FAILED` sin el mensaje de la excepción
 *     (puede llevar datos personales). Se reintenta con "Solicitar
 *     distribución" (contracts §1b) o `weight-distributions:backfill`.
 */
class PrepareWeightDistribution implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [10, 60];

    public int $timeout = 120;

    public function __construct(public readonly int $receptionId, public readonly ?int $triggerUserId)
    {
        $this->afterCommit();
    }

    /**
     * El único punto que usan los enganches: registra el despacho para
     * después del commit de la transacción en curso (o lo hace ya si no hay).
     */
    public static function dispatchAfterCommit(int $receptionId, ?int $triggerUserId): void
    {
        DB::afterCommit(function () use ($receptionId, $triggerUserId) {
            try {
                dispatch(new self($receptionId, $triggerUserId));
            } catch (Throwable $exception) {
                report($exception);
            }
        });
    }

    public function handle(WeightDistributionReadiness $readiness): void
    {
        $reception = UnloadReception::query()->find($this->receptionId);

        if ($reception === null) {
            return;
        }

        $readiness->evaluate($reception, $this->triggerUserId === null ? null : User::query()->find($this->triggerUserId));
    }

    public function failed(?Throwable $exception): void
    {
        $trigger = $this->triggerUserId === null ? null : User::query()->find($this->triggerUserId);

        SecurityEventLogger::log([], 'WEIGHT_DISTRIBUTION_PREPARE_FAILED', 'FAILURE', 'No se pudo preparar la distribución de pesos del descargue.', $trigger, [
            'unload_reception_id' => $this->receptionId,
            'tenant_organization_id' => UnloadReception::query()->whereKey($this->receptionId)->value('tenant_organization_id'),
            'exception' => $exception === null ? null : $exception::class,
        ]);
    }
}
