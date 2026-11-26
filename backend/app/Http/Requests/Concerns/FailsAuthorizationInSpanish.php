<?php

namespace App\Http\Requests\Concerns;

use Illuminate\Auth\Access\AuthorizationException;

/**
 * Spec 021: el 403 de `authorize()` de un Form Request responde en español en
 * vez del "This action is unauthorized." por defecto de Laravel.
 */
trait FailsAuthorizationInSpanish
{
    /**
     * @throws AuthorizationException
     */
    protected function failedAuthorization(): never
    {
        throw new AuthorizationException('No tiene permiso para realizar esta acción.');
    }
}
