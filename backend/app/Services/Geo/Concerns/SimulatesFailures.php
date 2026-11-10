<?php

namespace App\Services\Geo\Concerns;

use App\Services\Geo\Exceptions\GeoException;
use App\Services\Geo\Exceptions\GeoQuotaExceeded;
use App\Services\Geo\Exceptions\GeoRequestRejected;
use App\Services\Geo\Exceptions\GeoServiceUnavailable;

/**
 * Spec 012b (R8, T015, quickstart 16): modos de falla de los proveedores
 * falsos: `unavailable`, `timeout`, `quota` y `rejected`. Se fijan desde el
 * test (`failWith()`) o, en local, con `FAKE_ROUTING_MODE`.
 */
trait SimulatesFailures
{
    private ?string $mode = null;

    public function failWith(?string $mode): static
    {
        $this->mode = $mode;

        return $this;
    }

    private function currentMode(): ?string
    {
        $mode = $this->mode ?? config('services.geo.fake_mode');

        return $mode === null || $mode === '' ? null : (string) $mode;
    }

    private function simulateFailure(string $service): void
    {
        $exception = match ($this->currentMode()) {
            'unavailable', 'timeout' => GeoServiceUnavailable::for($service),
            'quota' => GeoQuotaExceeded::for($service, 1800),
            'rejected' => GeoRequestRejected::unroutable(1),
            default => null,
        };

        if ($exception === null) {
            return;
        }

        $this->onSimulatedFailure($exception);

        throw $exception;
    }

    protected function onSimulatedFailure(GeoException $exception): void {}
}
