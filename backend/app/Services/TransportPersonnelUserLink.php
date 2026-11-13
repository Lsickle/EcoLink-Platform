<?php

namespace App\Services;

use App\Models\TransportPersonnel;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Spec 014 (US3, T034, FR-020, FR-022a, research R6, data-model §2): liga y
 * desliga la cuenta Conductor/Auxiliar de una ficha de personal de
 * transporte (`transport_personnel.user_id`, 1 a 1). Es el único camino que
 * escribe `user_id` (fuera de `$fillable` a propósito). La autorización
 * (`TransportPersonnelPolicy::update()`) y el evento de seguridad quedan en
 * el controlador.
 */
class TransportPersonnelUserLink
{
    public const ROLE_CODE = 'CONDUCTOR_AUXILIAR';

    /** Estados de cuenta que se pueden ligar: activa o invitada (R6). */
    private const LINKABLE_USER_STATUSES = ['ACTIVE', 'PENDING_ACTIVATION'];

    /**
     * @throws ValidationException 422 por cada regla de data-model §2
     */
    public static function link(TransportPersonnel $personnel, User $user, User $actor): TransportPersonnel
    {
        try {
            return DB::transaction(function () use ($personnel, $user, $actor) {
                $locked = TransportPersonnel::query()->whereKey($personnel->id)->lockForUpdate()->firstOrFail();

                if (! $locked->is_active) {
                    throw ValidationException::withMessages(['transport_personnel' => ['La ficha está inactiva: actívela antes de ligar una cuenta.']]);
                }

                if ($user->tenant_organization_id === null || (int) $user->tenant_organization_id !== (int) $locked->organization_id) {
                    throw ValidationException::withMessages(['user_id' => ['El usuario no pertenece a la organización de la ficha.']]);
                }

                if (! in_array($user->status()->value('code'), self::LINKABLE_USER_STATUSES, true) || ! $user->is_active) {
                    throw ValidationException::withMessages(['user_id' => ['Solo se puede ligar un usuario activo o pendiente de activar.']]);
                }

                if (! $user->hasRole(self::ROLE_CODE)) {
                    throw ValidationException::withMessages(['user_id' => ['El usuario no tiene el rol Conductor/Auxiliar.']]);
                }

                if ($locked->user_id !== null) {
                    throw ValidationException::withMessages(['user_id' => ['La ficha ya está ligada a otro usuario. Desligue la cuenta actual primero.']]);
                }

                if (TransportPersonnel::withTrashed()->where('user_id', $user->id)->exists()) {
                    throw ValidationException::withMessages(['user_id' => ['El usuario ya está ligado a otra ficha.']]);
                }

                $locked->forceFill(['user_id' => $user->id, 'updated_by' => $actor->id])->save();

                return $locked;
            });
        } catch (UniqueConstraintViolationException) {
            // Red de seguridad ante dos vínculos concurrentes del mismo usuario.
            throw ValidationException::withMessages(['user_id' => ['El usuario ya está ligado a otra ficha.']]);
        }
    }

    public static function unlink(TransportPersonnel $personnel, User $actor): TransportPersonnel
    {
        return DB::transaction(function () use ($personnel, $actor) {
            $locked = TransportPersonnel::query()->whereKey($personnel->id)->lockForUpdate()->firstOrFail();

            if ($locked->user_id !== null) {
                $locked->forceFill(['user_id' => null, 'updated_by' => $actor->id])->save();
            }

            return $locked;
        });
    }

    /**
     * Data-model §2: al revocar el rol CONDUCTOR_AUXILIAR se desliga la ficha
     * del usuario. Debe llamarse dentro de la transacción de la revocación.
     * Devuelve la ficha desligada, o null si no tenía.
     */
    public static function unlinkUser(User $user, User $actor): ?TransportPersonnel
    {
        $personnel = TransportPersonnel::withTrashed()->where('user_id', $user->id)->lockForUpdate()->first();

        if ($personnel === null) {
            return null;
        }

        $personnel->forceFill(['user_id' => null, 'updated_by' => $actor->id])->save();

        return $personnel;
    }
}
