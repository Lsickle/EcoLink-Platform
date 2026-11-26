<?php

namespace App\Jobs;

use App\Models\User;
use App\Models\WeightDistribution;
use App\Services\Certificates\CertificateReadiness;
use App\Services\SecurityEventLogger;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Spec 021 (T015; research R2): prepara los borradores de certificado de los
 * pares (solicitud, gestor) de una distribución recién confirmada, fuera de
 * la transacción de la confirmación (`WeightDistributionService::confirm()`
 * y la confirmación automática de `WeightDistributionReadiness`). Copia de
 * `PrepareWeightDistribution`:
 *
 *   - se encola después del commit ({@see self::dispatchAfterCommit()}); si
 *     la confirmación se revierte, no sale; un fallo al encolar se reporta;
 *   - `CertificateReadiness` es idempotente: reintentar (3 intentos) no
 *     duplica;
 *   - agotados los intentos, `failed()` audita `CERTIFICATE_PREPARE_FAILED`
 *     sin el mensaje de la excepción (puede llevar datos personales). Se
 *     recupera con `certificates:backfill`.
 */
class PrepareCertificates implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [10, 60];

    public int $timeout = 120;

    public function __construct(public readonly int $distributionId, public readonly ?int $triggerUserId)
    {
        $this->afterCommit();
    }

    public static function dispatchAfterCommit(int $distributionId, ?int $triggerUserId): void
    {
        DB::afterCommit(function () use ($distributionId, $triggerUserId) {
            try {
                dispatch(new self($distributionId, $triggerUserId));
            } catch (Throwable $exception) {
                report($exception);
            }
        });
    }

    public function handle(CertificateReadiness $readiness): void
    {
        $distribution = WeightDistribution::query()->find($this->distributionId);

        if ($distribution === null || ! $distribution->isConfirmed() || $distribution->isAnnulled()) {
            return;
        }

        $readiness->evaluateDistribution($distribution, $this->triggerUserId === null ? null : User::query()->find($this->triggerUserId));
    }

    public function failed(?Throwable $exception): void
    {
        $trigger = $this->triggerUserId === null ? null : User::query()->find($this->triggerUserId);

        SecurityEventLogger::log([], 'CERTIFICATE_PREPARE_FAILED', 'FAILURE', 'No se pudieron preparar los certificados de la distribución.', $trigger, [
            'weight_distribution_id' => $this->distributionId,
            'tenant_organization_id' => WeightDistribution::query()->whereKey($this->distributionId)->value('tenant_organization_id'),
            'exception' => $exception === null ? null : $exception::class,
        ]);
    }
}
