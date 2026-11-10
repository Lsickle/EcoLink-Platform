<?php

namespace App\Jobs;

use App\Models\Branch;
use App\Models\BranchGeolocationBatch;
use App\Services\BranchGeolocationService;
use App\Services\Geo\Exceptions\GeoException;
use App\Services\Geo\Exceptions\GeoQuotaExceeded;
use App\Services\Geo\Exceptions\GeoServiceBusy;
use App\Services\Geo\Exceptions\GeoServiceUnavailable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Spec 012b (FR-005, US6, research R3, T109): lote de sugerencias de ubicación,
 * secuencial y por bloques de hasta 40 sedes (~45 s, por debajo del
 * `retry_after` de 90 s), con cursor `last_branch_id`. Al terminar un bloque
 * se despacha el siguiente. Un solo hilo por lote. Solo escribe
 * `suggested_*` (SC-006, nunca confirma).
 *
 * Ante 429/503 del buscador el lote pasa a `PAUSED_RATE_LIMITED` y se
 * reanuda en 60 s.
 *
 * Decisión técnica (2026-11-09): la pausa vuelve a despachar el bloque con
 * `delay(60)` en vez de `release(60)`: con `--tries=3`, cada `release` cuenta
 * como intento y un lote largo fallaría a la tercera pausa (research R3). Y la
 * unicidad es `ShouldBeUniqueUntilProcessing` para que el bloque siguiente
 * pueda despacharse desde el bloque en curso.
 */
class SuggestBranchLocationsJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    /** B1 (revisión de seguridad 2026-11-10): lotes y sugerencias, aparte de los km. */
    public const QUEUE = 'geo-geocode';

    public const BLOCK_SIZE = 40;

    public const PAUSE_SECONDS = 60;

    public int $tries = 3;

    public int $timeout = 75;

    public function __construct(public readonly int $batchId)
    {
        $this->onQueue(self::QUEUE);
    }

    public function uniqueId(): string
    {
        return (string) $this->batchId;
    }

    public function handle(BranchGeolocationService $service): void
    {
        $batch = BranchGeolocationBatch::query()->find($this->batchId);

        if ($batch === null || ! $batch->isActive()) {
            return;
        }

        $batch->forceFill(['status' => BranchGeolocationBatch::RUNNING, 'started_at' => $batch->started_at ?? now(), 'message' => null])->save();

        $branches = BranchGeolocationBatch::targetBranches($batch->organization_id, $batch->include_not_found)
            ->when($batch->last_branch_id !== null, fn ($query) => $query->where('id', '>', $batch->last_branch_id))
            ->orderBy('id')
            ->limit(self::BLOCK_SIZE)
            ->get();

        foreach ($branches as $branch) {
            if (BranchGeolocationBatch::query()->whereKey($batch->id)->value('status') === BranchGeolocationBatch::CANCELLED) {
                return;
            }

            try {
                $result = $service->suggestInBackground($branch);
            } catch (GeoServiceBusy) {
                $this->pause($batch, 'El buscador está ocupado; el lote se reanuda en unos segundos.', 5);

                return;
            } catch (GeoQuotaExceeded|GeoServiceUnavailable) {
                $this->pause($batch, 'El buscador limitó las consultas o no responde; se reanuda en 60 s.', self::PAUSE_SECONDS);

                return;
            } catch (GeoException) {
                $result = null;
                $batch->failed++;
            }

            $batch->processed++;
            $batch->last_branch_id = $branch->id;

            if ($result !== null) {
                $result['status'] === Branch::SUGGESTION_FOUND ? $batch->found++ : $batch->not_found++;
                $batch->cache_hits += $result['from_cache'] ? 1 : 0;
            }

            $batch->save();
        }

        $remaining = BranchGeolocationBatch::targetBranches($batch->organization_id, $batch->include_not_found)
            ->when($batch->last_branch_id !== null, fn ($query) => $query->where('id', '>', $batch->last_branch_id))
            ->exists();

        if ($remaining && $branches->isNotEmpty()) {
            self::dispatch($batch->id);

            return;
        }

        $batch->forceFill(['status' => BranchGeolocationBatch::DONE, 'finished_at' => now()])->save();
    }

    private function pause(BranchGeolocationBatch $batch, string $message, int $seconds): void
    {
        $batch->forceFill(['status' => BranchGeolocationBatch::PAUSED, 'message' => $message])->save();

        // Con la cola `sync` (local sin worker) no hay espera posible: queda pausado.
        if ($this->job?->getConnectionName() === 'sync') {
            return;
        }

        self::dispatch($batch->id)->delay(now()->addSeconds($seconds));
    }
}
