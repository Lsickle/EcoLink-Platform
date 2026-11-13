<?php

namespace App\Services;

use App\Exceptions\CodedUnprocessable;
use App\Models\Person;
use App\Models\Role;
use App\Models\TransportPersonnel;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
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

    /**
     * T064 (aclaración 29, reemplaza el aviso de T049/H3): la cuenta es de
     * otra persona que la ficha -> 422 con este `code`.
     */
    public const PERSON_MISMATCH = 'PERSON_MISMATCH';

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

                // T064 (aclaración 29): una cuenta por persona; la de otra persona se rechaza.
                if (self::personMismatch($locked, $user)) {
                    throw CodedUnprocessable::because(self::PERSON_MISMATCH, 'user_id', self::personMismatchMessage($locked, $user));
                }

                $locked->forceFill(['user_id' => $user->id, 'updated_by' => $actor->id])->save();

                return $locked;
            });
        } catch (UniqueConstraintViolationException) {
            // Red de seguridad ante dos vínculos concurrentes del mismo usuario.
            throw ValidationException::withMessages(['user_id' => ['El usuario ya está ligado a otra ficha.']]);
        }
    }

    /**
     * T064 (aclaración 29): la cuenta es de otra persona que la ficha
     * (`users.person_id` distinto de `transport_personnel.person_id`, o sin
     * persona).
     */
    public static function personMismatch(TransportPersonnel $personnel, User $user): bool
    {
        return $user->person_id === null || (int) $user->person_id !== (int) $personnel->person_id;
    }

    private static function personMismatchMessage(TransportPersonnel $personnel, User $user): string
    {
        $accountName = $user->person()->value('full_name') ?? 'sin persona registrada';
        $personnelName = $personnel->person()->value('full_name') ?? 'sin persona registrada';

        return "La cuenta pertenece a otra persona que la ficha: la cuenta es de {$accountName} y la ficha, de {$personnelName}. Cada conductor o auxiliar debe tener su propia cuenta; puede crearla desde la ficha.";
    }

    /**
     * Spec 014 (US6, T065, aclaración 29, contracts §4 "user-invitation"):
     * crea la cuenta de la MISMA persona de la ficha -- usuario
     * PENDING_ACTIVATION con el rol CONDUCTOR_AUXILIAR, con la invitación por
     * correo de siempre -- y la liga, todo en una transacción. 422 si la
     * ficha está inactiva o ya tiene cuenta, si la persona ya tiene usuario,
     * por el correo (obligatorio si la persona no tiene; único global en
     * `people.email` y `users.email`) o el `username`.
     *
     * @param  array{username?: ?string, email?: ?string}  $data
     * Revisión de seguridad US6 (M2): 422 si la persona ya no tiene vínculo
     * activo con la organización de la ficha; devuelve además el correo
     * destino y si se fijó en `people.email` en este momento.
     *
     * @return array{personnel: TransportPersonnel, user: User, email: string, person_email_set: bool}
     *
     * @throws ValidationException
     */
    public static function invite(TransportPersonnel $personnel, array $data, User $actor): array
    {
        try {
            return DB::transaction(function () use ($personnel, $data, $actor) {
                $locked = TransportPersonnel::query()->whereKey($personnel->id)->lockForUpdate()->firstOrFail();

                if (! $locked->is_active) {
                    throw ValidationException::withMessages(['transport_personnel' => ['La ficha está inactiva: actívela antes de crear su cuenta.']]);
                }

                if ($locked->user_id !== null) {
                    throw ValidationException::withMessages(['transport_personnel' => ['La ficha ya tiene una cuenta ligada.']]);
                }

                $person = Person::query()->whereKey($locked->person_id)->lockForUpdate()->first()
                    ?? throw ValidationException::withMessages(['transport_personnel' => ['La ficha no tiene una persona asociada.']]);

                // Revisión de seguridad US6 (M2): la persona debe seguir vinculada
                // (organization_contacts activo) con la organización de la ficha,
                // la misma regla que al registrar la ficha.
                if (! $person->hasActiveLinkWith((int) $locked->organization_id)) {
                    throw ValidationException::withMessages(['transport_personnel' => ['La persona de la ficha ya no tiene un vínculo activo con la organización: reactive su vínculo como contacto antes de crear su cuenta.']]);
                }

                if (User::withTrashed()->where('person_id', $person->id)->exists()) {
                    throw ValidationException::withMessages(['transport_personnel' => ['Esta persona ya tiene una cuenta en EcoLink: ligue esa cuenta a la ficha en vez de crear otra.']]);
                }

                $email = self::resolveInvitationEmail($person, $data['email'] ?? null);
                $username = filled($data['username'] ?? null) ? trim((string) $data['username']) : null;

                if ($username !== null && User::withTrashed()->where('username', $username)->exists()) {
                    throw ValidationException::withMessages(['username' => ["El nombre de usuario '{$username}' ya está en uso."]]);
                }

                $personEmailSet = $person->email === null;

                if ($personEmailSet) {
                    $person->forceFill(['email' => $email])->save();
                }

                $user = UserProvisioningService::createPendingUserForPerson($person, [
                    'email' => $email,
                    'username' => $username,
                    'role_ids' => [Role::query()->where('code', self::ROLE_CODE)->firstOrFail()->id],
                    'organization_id' => (int) $locked->organization_id,
                ], $actor);

                $locked->forceFill(['user_id' => $user->id, 'updated_by' => $actor->id])->save();

                return ['personnel' => $locked, 'user' => $user, 'email' => $email, 'person_email_set' => $personEmailSet];
            });
        } catch (UniqueConstraintViolationException) {
            // Red de seguridad ante una carrera con otro alta del mismo correo, usuario o ficha.
            throw ValidationException::withMessages(['email' => ['El correo o el nombre de usuario ya está en uso, o la ficha ya tiene cuenta. Recargue e intente de nuevo.']]);
        }
    }

    /**
     * T065: el correo de la persona si lo tiene (otro distinto en el cuerpo
     * -> 422); si no, el del cuerpo, obligatorio y libre en `people` y
     * `users` (comparación sin mayúsculas, como los índices `LOWER(email)`).
     */
    private static function resolveInvitationEmail(Person $person, ?string $requested): string
    {
        $requested = filled($requested) ? Str::lower(trim((string) $requested)) : null;

        if ($person->email !== null) {
            $email = Str::lower((string) $person->email);

            if ($requested !== null && $requested !== $email) {
                throw ValidationException::withMessages(['email' => ['La persona de la ficha ya tiene un correo registrado: la invitación se envía a ese correo.']]);
            }
        } else {
            if ($requested === null) {
                throw ValidationException::withMessages(['email' => ['La persona de la ficha no tiene correo: escriba el correo al que se enviará la invitación.']]);
            }

            if (Person::query()->whereRaw('LOWER(email) = ?', [$requested])->exists()) {
                throw ValidationException::withMessages(['email' => ['Ese correo ya pertenece a otra persona registrada.']]);
            }

            $email = $requested;
        }

        if (User::withTrashed()->whereRaw('LOWER(email) = ?', [$email])->exists()) {
            throw ValidationException::withMessages(['email' => ['Ese correo ya lo usa otra cuenta de EcoLink.']]);
        }

        return $email;
    }

    /**
     * Revisión de seguridad US6 (M2): correo enmascarado para la respuesta,
     * las dos primeras letras del usuario y el dominio completo
     * (`juan.perez@dominio.com` -> `ju***@dominio.com`).
     */
    public static function maskEmail(string $email): string
    {
        [$local, $domain] = array_pad(explode('@', $email, 2), 2, '');

        return Str::substr($local, 0, 2).'***@'.$domain;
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
