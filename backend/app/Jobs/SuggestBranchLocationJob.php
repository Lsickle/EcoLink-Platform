<?php

namespace App\Jobs;

use App\Models\Branch;
use App\Services\BranchGeolocationService;
use App\Services\Geo\Exceptions\GeoException;
use App\Services\Geo\Exceptions\GeoServiceBusy;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Spec 012b (FR-004, FR-005, research R3/R6.1, T053): sugerencia de ubicación
 * de UNA sede en segundo plano (alta sin ubicación o cambio de dirección).
 * Cola `geo-geocode` (B1), mismo throttle global de Nominatim. Solo escribe `suggested_*`
 * y NONE -> PENDING; nunca confirma (SC-006). Si el servicio cae, la sede
 * queda con `location_suggestion_status = FAILED`.
 */
class SuggestBranchLocationJob implements ShouldQueue
{
    use Queueable;

    /** B1 (revisión de seguridad 2026-11-10): misma cola que los lotes. */
    public const QUEUE = SuggestBranchLocationsJob::QUEUE;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [10, 60];

    public int $timeout = 30;

    public function __construct(public readonly int $branchId)
    {
        $this->onQueue(self::QUEUE);
    }

    public function handle(BranchGeolocationService $service): void
    {
        $branch = Branch::query()->find($this->branchId);

        if ($branch === null || $branch->location_status === Branch::LOCATION_CONFIRMED) {
            return;
        }

        try {
            $service->suggestInBackground($branch);
        } catch (GeoServiceBusy) {
            // Un lote ocupa el throttle: se reintenta más tarde.
            if ($this->job !== null && $this->job->getConnectionName() !== 'sync') {
                $this->release(10);
            }
        } catch (GeoException) {
            // Queda FAILED (lo escribió el servicio); la persona puede marcar a mano.
        }
    }
}
