<?php

namespace App\Services;

use App\Models\UnloadReception;
use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * Spec 015 (contracts: 409 si cambió la versión): la recepción cambió entre
 * la consulta y la acción (declarar o pesar). Se serializa sola con la
 * versión vigente para que el cliente recargue.
 */
class UnloadReceptionVersionConflict extends RuntimeException
{
    public function __construct(public readonly UnloadReception $reception, string $message = 'El descargue cambió mientras lo registraba. Recárguelo e intente de nuevo.')
    {
        parent::__construct($message);
    }

    public function render(): JsonResponse
    {
        return response()->json(['message' => $this->getMessage(), 'current_version' => $this->reception->version], 409);
    }
}
