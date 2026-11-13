<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Revisión de código spec 014 (hallazgo 10): 422 de regla de negocio con un
 * `code` estable para el cliente -- un 422 normal (`message`, `errors`) más
 * `code` y, según el caso, datos para enlazar (`recorded_at`,
 * `manifest_load`, `missing_crew`, …). Se serializa sola (`render()`), así
 * que los controladores no la traducen con try/catch.
 *
 * Sigue siendo una `ValidationException`: quien hoy la captura como tal
 * (p. ej. la vista previa del firmante) no cambia.
 */
class CodedUnprocessable extends ValidationException
{
    public string $apiCode = '';

    /** @var array<string, mixed> */
    public array $extra = [];

    /**
     * @param  array<string, mixed>  $extra
     */
    public static function because(string $code, string $field, string $message, array $extra = []): static
    {
        $exception = static::withMessages([$field => [$message]]);
        $exception->apiCode = $code;
        $exception->extra = $extra;

        return $exception;
    }

    /** @return array<string, mixed> */
    public function body(): array
    {
        return ['message' => $this->getMessage(), 'errors' => $this->errors(), 'code' => $this->apiCode, ...$this->extra];
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json($this->body(), 422);
    }
}
