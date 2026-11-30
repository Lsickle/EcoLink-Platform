<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Spec 029 (N2): 503 con un `code` estable y el mismo cuerpo
 * `{ message, errors, code, …extra }` que {@see CodedUnprocessable}: una
 * dependencia (p. ej. el almacenamiento de archivos) no respondió; se puede
 * reintentar sin cambiar nada. Ejemplo: `SIGNATURE_STORAGE_UNAVAILABLE`.
 */
class CodedServiceUnavailable extends CodedUnprocessable
{
    public function render(Request $request): JsonResponse
    {
        return response()->json($this->body(), 503, ['Retry-After' => '30']);
    }
}
