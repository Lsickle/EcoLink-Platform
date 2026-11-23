<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Spec 019 (contracts §3 y §5, research R5): 409 de regla de negocio con un
 * `code` estable, con el mismo cuerpo `{ message, errors, code, …extra }` que
 * {@see CodedUnprocessable} (el contrato pide la misma forma para 422 y 409).
 * Ejemplos: `CONCILIATION_EXISTS` (+ `conciliation_uuid`) y
 * `CONCILIATION_CHANGED`.
 */
class CodedConflict extends CodedUnprocessable
{
    public function render(Request $request): JsonResponse
    {
        return response()->json($this->body(), 409);
    }
}
