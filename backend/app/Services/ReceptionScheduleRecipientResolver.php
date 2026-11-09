<?php

namespace App\Services;

use App\Models\PlantReceptionScheduleNotificationRecipient as Recipient;
use App\Models\UnloadRequest;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Spec 010 (research R4, decisiones 9, 10 y 14): destinatarios del correo de
 * "Notificar agendamiento" de una cita de recepción en planta.
 *
 * El "Generador" es la organización dueña de la SEDE DE ORIGEN de la
 * solicitud (en autotransporte coincide con el transportador; en recolección
 * es el Generador real). En orden, y gana el primer origen de cada correo:
 *   1. quien creó la solicitud, solo si es un usuario activo del Generador
 *      (en recolección lo crea el Gestor o el transportador: no entra);
 *   2. los usuarios activos del Generador con rol LOGÍSTICA;
 *   3. los usuarios activos del Generador con rol ADMINISTRADOR;
 *   4. el correo del conductor asignado, si existe y la persona está activa;
 *   5. en la cadena, los usuarios activos del Subgestor destinatario con rol
 *      LOGÍSTICA, ADMINISTRADOR u OPERACIONES (decisión 14).
 *
 * Sin repetir direcciones (comparando en minúsculas, FR-014) y sin los
 * correos de relleno de usuarios sin correo (`sin-correo.invalid`).
 */
class ReceptionScheduleRecipientResolver
{
    /** Códigos de rol de sistema (RoleSeeder); LOGÍSTICA lleva tilde. */
    private const ROLE_LOGISTICS = 'LOGÍSTICA';

    private const ROLE_ADMIN = 'ADMINISTRADOR';

    private const ROLE_OPERATIONS = 'OPERACIONES';

    /**
     * Revisión de seguridad 2026-11-09 (ALTO 1, D9/D10): una UR de recorrido
     * va SIEMPRE por el camino agrupado (nunca por la sede de origen de la
     * cabecera, que daría el correo con la planta). En una cancelación
     * (`$includeFormerGenerators`) también se avisa a los Generadores cuyas
     * líneas ya quedaron inactivas o borradas (No recogido, cancelación del
     * Generador): son los que conocían la cita.
     *
     * @return Collection<int, array{email: string, user_id: ?int, source: string}>
     */
    public static function resolve(UnloadRequest $unloadRequest, bool $includeFormerGenerators = false): Collection
    {
        if ($unloadRequest->transport_route_id !== null) {
            return self::resolveGrouped($unloadRequest, $includeFormerGenerators);
        }

        $unloadRequest->loadMissing(['createdBy', 'transportPersonnel.person']);

        /** @var array<string, array{email: string, user_id: ?int, source: string}> $recipients */
        $recipients = [];

        $add = function (?string $email, ?int $userId, string $source) use (&$recipients): void {
            $email = trim((string) $email);

            if ($email === '' || ! str_contains($email, '@') || self::isPlaceholder($email)) {
                return;
            }

            $recipients[mb_strtolower($email)] ??= ['email' => $email, 'user_id' => $userId, 'source' => $source];
        };

        $addUsers = function (Collection $users, string $source) use ($add): void {
            $users->reject(fn (User $user) => UserProvisioningService::hasPlaceholderEmail($user))
                ->each(fn (User $user) => $add($user->email, $user->id, $source));
        };

        $generatorId = $unloadRequest->generatorOrganizationId();

        if ($generatorId !== null) {
            $creator = $unloadRequest->createdBy;

            if ($creator !== null && $creator->is_active && $creator->deleted_at === null && $creator->tenant_organization_id === $generatorId) {
                $addUsers(collect([$creator]), Recipient::SOURCE_CREATOR);
            }

            $addUsers(User::activeUsersInOrganizationWithRoles($generatorId, [self::ROLE_LOGISTICS]), Recipient::SOURCE_LOGISTICS);
            $addUsers(User::activeUsersInOrganizationWithRoles($generatorId, [self::ROLE_ADMIN]), Recipient::SOURCE_ADMIN);
        }

        $driver = $unloadRequest->transportPersonnel?->person;

        if ($driver !== null && $driver->is_active && $driver->deleted_at === null) {
            $add($driver->email, null, Recipient::SOURCE_DRIVER);
        }

        if ($unloadRequest->requiresIntermediaryApproval()) {
            $addUsers(
                User::activeUsersInOrganizationWithRoles($unloadRequest->target_organization_id, [self::ROLE_LOGISTICS, self::ROLE_ADMIN, self::ROLE_OPERATIONS]),
                Recipient::SOURCE_INTERMEDIARY,
            );
        }

        return collect(array_values($recipients));
    }

    /**
     * Spec 012 (FR-018a, D4, research R16): UR agrupada de un recorrido. En
     * lugar del único "Generador = dueño de la sede de origen", se agregan
     * por CADA Generador incluido sus usuarios activos LOGÍSTICA y
     * ADMINISTRADOR, con `recipient_organization_id` para armar el correo de
     * cada uno con lo suyo. El criterio "quien creó la solicitud" no aplica
     * (la creó el transportador). La deduplicación es por organización: un
     * mismo correo en dos Generadores recibe dos correos. El conductor sigue
     * igual, sin organización.
     *
     * @return Collection<int, array{email: string, user_id: ?int, source: string, recipient_organization_id: ?int}>
     */
    private static function resolveGrouped(UnloadRequest $unloadRequest, bool $includeFormerGenerators): Collection
    {
        $unloadRequest->loadMissing('transportPersonnel.person');

        /** @var array<string, array{email: string, user_id: ?int, source: string, recipient_organization_id: ?int}> $recipients */
        $recipients = [];

        $add = function (?string $email, ?int $userId, string $source, ?int $organizationId) use (&$recipients): void {
            $email = trim((string) $email);

            if ($email === '' || ! str_contains($email, '@') || self::isPlaceholder($email)) {
                return;
            }

            $recipients[($organizationId ?? 0).'|'.mb_strtolower($email)] ??= [
                'email' => $email, 'user_id' => $userId, 'source' => $source, 'recipient_organization_id' => $organizationId,
            ];
        };

        $generatorIds = $includeFormerGenerators ? $unloadRequest->allGeneratorOrganizationIds() : $unloadRequest->includedGeneratorOrganizationIds();

        foreach ($generatorIds as $generatorId) {
            foreach ([self::ROLE_LOGISTICS => Recipient::SOURCE_LOGISTICS, self::ROLE_ADMIN => Recipient::SOURCE_ADMIN] as $role => $source) {
                User::activeUsersInOrganizationWithRoles($generatorId, [$role])
                    ->reject(fn (User $user) => UserProvisioningService::hasPlaceholderEmail($user))
                    ->each(fn (User $user) => $add($user->email, $user->id, $source, $generatorId));
            }
        }

        $driver = $unloadRequest->transportPersonnel?->person;

        if ($driver !== null && $driver->is_active && $driver->deleted_at === null) {
            $add($driver->email, null, Recipient::SOURCE_DRIVER, null);
        }

        return collect(array_values($recipients));
    }

    private static function isPlaceholder(string $email): bool
    {
        return str_ends_with(mb_strtolower($email), '@'.UserProvisioningService::PLACEHOLDER_EMAIL_DOMAIN);
    }
}
