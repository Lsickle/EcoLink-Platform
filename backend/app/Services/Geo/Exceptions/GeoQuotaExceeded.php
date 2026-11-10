<?php

namespace App\Services\Geo\Exceptions;

/** Spec 012b (R8, edge case "cuota agotada"): 429, o 403 por cuota. */
class GeoQuotaExceeded extends GeoException
{
    public function __construct(string $service, string $message, private readonly ?int $retryAfterSeconds = null)
    {
        parent::__construct($service, $message);
    }

    public static function for(string $service, ?int $retryAfter = null): self
    {
        return new self($service, 'Se agotó la cuota diaria del servicio gratuito. Intente más tarde.', $retryAfter);
    }

    public function apiCode(): string
    {
        return $this->prefix().'_QUOTA_EXCEEDED';
    }

    public function retryAfter(): ?int
    {
        return $this->retryAfterSeconds;
    }
}
