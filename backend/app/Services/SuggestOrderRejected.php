<?php

namespace App\Services;

use RuntimeException;

/**
 * Spec 012b (US4-5, US4-6, contracts "suggest-order" 422): "Sugerir orden" no
 * propone nada y dice la causa. Se responde
 * `{ message, code, errors: { <field>: [message] }, ...extra }`.
 */
class SuggestOrderRejected extends RuntimeException
{
    /** @param  array<string, mixed>  $extra */
    public function __construct(public readonly string $reason, public readonly string $field, string $message, public readonly array $extra = [])
    {
        parent::__construct($message);
    }

    /** @return array<string, mixed> */
    public function toResponseBody(): array
    {
        return ['message' => $this->getMessage(), 'code' => $this->reason, 'errors' => [$this->field => [$this->getMessage()]], ...$this->extra];
    }
}
