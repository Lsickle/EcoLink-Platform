<?php

namespace App\Services;

use App\Models\PasswordHistory;
use App\Models\Person;
use App\Models\Role;
use App\Models\User;
use App\Models\UserInvitation;
use App\Models\UserRole;
use App\Models\UserStatus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Punto único de reutilización para "crear un usuario que nace
 * PENDING_ACTIVATION + emitir su invitación" -- extraído del bloque que
 * antes vivía inline en `UserManagementController::store()` (tarea 1 del
 * mecanismo de invitación) para que la tarea 2 (aprobación de solicitudes de
 * invitación, `InvitationRequestController::approve()`) reutilice EXACTAMENTE
 * el mismo patrón (Person+User+PasswordHistory+roles+UserInvitation::issueFor()
 * dentro de una transacción) en vez de duplicarlo de forma inconsistente.
 *
 * `tenant_organization_id` se toma de `$actor` (el usuario autenticado que
 * ejecuta la creación), nunca directamente de `$data` -- mismo hallazgo de
 * seguridad ya corregido en `store()` (evita que un admin cree usuarios
 * "fantasma" bajo el tenant de otra organización). ÚNICA excepción (gap de
 * staging 2026-08-08, alta del primer administrador de una organización
 * cliente nueva): cuando `$actor->isPlatformStaff()` es `true` Y
 * `$data['organization_id']` viene informado, ESE valor se usa como
 * `tenant_organization_id` del usuario nuevo -- solo el staff de la
 * organización Plataforma (EcoLink) puede "sembrar" el tenant de otra
 * organización, nunca un admin de tenant normal. Ver
 * `resolveTenantOrganizationId()`. Segunda excepción (spec 001, R10.1,
 * FR-024): `createInvitedAdminForOrganization()` fija el tenant al Generador
 * recién creado por la carga masiva, también con un actor no staff.
 *
 * AVISO -- desviación explícita de criterio propio, no confirmada con
 * negocio: `store()` exige `username` como input obligatorio del admin (no
 * está en el listado de "Datos de Entrada" de CU-006.1, pero es NOT NULL
 * UNIQUE en el esquema real). La solicitud de invitación pública (tarea 2)
 * NO pide `username` -- el formulario público solo captura los datos de la
 * persona, sin que el solicitante elija su propio nombre de usuario. Para no
 * bloquear la aprobación en un campo que ninguna spec fuente pide en ese
 * formulario, `username` se AUTO-GENERA a partir del correo cuando no se
 * provee explícitamente (ver `generateUniqueUsername()`), con sufijo
 * numérico si colisiona. Señalado para que el hilo principal confirme si el
 * negocio prefiere que el admin lo escriba a mano al aprobar.
 */
class UserProvisioningService
{
    /**
     * Dominio del correo placeholder que generaba el antiguo
     * `createActiveAdminForOrganization()` de la carga masiva -- TLD
     * `.invalid` reservado por RFC 2606, SIEMPRE rebota si se le envía correo
     * real. Spec 001 (aclaración 5, FR-012): ese método se eliminó y ya no se
     * generan correos ficticios; la constante se conserva para reconocer los
     * usuarios creados antes (solo datos de prueba), que todavía lo tienen. Expuesto aquí (junto a donde se genera) para que cualquier
     * llamador pueda reconocer un correo placeholder sin duplicar el dominio
     * mágico -- ver `hasPlaceholderEmail()` abajo, usado por
     * `GeneratorGestorRelationshipController`/
     * `GeneratorSubgestorRelationshipController::createOrReactivate()` para
     * decidir si el aviso de vínculo comercial debe caer en un respaldo.
     */
    public const PLACEHOLDER_EMAIL_DOMAIN = 'sin-correo.invalid';

    public static function hasPlaceholderEmail(User $user): bool
    {
        return str_ends_with((string) $user->email, '@'.self::PLACEHOLDER_EMAIL_DOMAIN);
    }

    /**
     * @param  array{first_name: string, middle_name?: ?string, last_name: string, second_last_name?: ?string, document_type: string, document_number: string, email: string, phone?: ?string, username?: ?string, role_ids: array<int, int>, organization_id?: ?int}  $data
     */
    public static function createPendingUser(array $data, User $actor): User
    {
        return DB::transaction(function () use ($data, $actor) {
            // Hallazgo Crítico (especialista-seguridad, 2026-07-14):
            // `role_ids.*` solo se validaba con `exists:roles,id`
            // (existencia global) en los controllers que llaman a este
            // servicio -- sin comprobar `Role::isAccessibleBy($actor)`. Un
            // admin de un tenant podía crear un usuario en su propio tenant
            // y asignarle un rol personalizado de OTRO tenant (conociendo o
            // adivinando su id), obteniendo permisos efectivos de una
            // organización ajena ("role smuggling" cross-tenant). Mismo
            // patrón ya corregido en `RoleController::assignToUser()` (ver
            // `Role::isAccessibleBy()`) -- se valida aquí, en el servicio
            // compartido, para proteger automáticamente tanto `store()`
            // como `approve()` sin duplicar el chequeo en los dos
            // controllers.
            self::assertRolesAccessibleBy($data['role_ids'], $actor);
            self::assertOrganizationInActorScope(isset($data['organization_id']) ? (int) $data['organization_id'] : null, $actor);

            $person = Person::query()->create([
                'document_type' => $data['document_type'],
                'document_number' => $data['document_number'],
                'first_name' => $data['first_name'],
                'middle_name' => $data['middle_name'] ?? null,
                'last_name' => $data['last_name'],
                'second_last_name' => $data['second_last_name'] ?? null,
                'email' => $data['email'],
                'phone' => $data['phone'] ?? null,
            ]);

            return self::createPendingUserRecord($person, $data, $actor);
        });
    }

    /**
     * Spec 014 (US6, T065, aclaración 29): "Crear cuenta desde la ficha".
     * Igual que `createPendingUser()` (PENDING_ACTIVATION, historial de
     * contraseña, roles e invitación por correo) pero REUTILIZA una persona
     * existente -- la de la ficha de personal de transporte -- en vez de
     * crear otra (una cuenta por persona). Las reglas propias del flujo
     * (persona sin usuario, correo, ficha) las valida el llamador
     * (`TransportPersonnelUserInvitation`); aquí se mantienen los chequeos de
     * roles y organización del flujo general. Debe llamarse dentro de una
     * transacción si el llamador escribe algo más.
     *
     * @param  array{email: string, username?: ?string, role_ids: array<int, int>, organization_id?: ?int}  $data
     */
    public static function createPendingUserForPerson(Person $person, array $data, User $actor): User
    {
        return DB::transaction(function () use ($person, $data, $actor) {
            self::assertRolesAccessibleBy($data['role_ids'], $actor);
            self::assertOrganizationInActorScope(isset($data['organization_id']) ? (int) $data['organization_id'] : null, $actor);

            return self::createPendingUserRecord($person, $data, $actor);
        });
    }

    /**
     * Usuario PENDING_ACTIVATION + historial + roles + invitación, sobre una
     * persona ya resuelta (compartido por `createPendingUser()` y
     * `createPendingUserForPerson()`).
     *
     * Spec 001 (research R10.1, FR-024): `$forcedTenantOrganizationId` solo
     * lo pasa `createInvitedAdminForOrganization()`: fija el tenant sin pasar
     * por `resolveTenantOrganizationId()`, que para un actor no staff
     * devolvería el tenant del ACTOR. `$invitationTtlDays` y `$mailContext`
     * van tal cual a `UserInvitation::issueFor()` (FR-011, FR-022).
     *
     * @param  array<string, mixed>  $data
     * @param  array{generator_legal_name: string, generator_tax_id: string, registered_by: string}|null  $mailContext
     */
    private static function createPendingUserRecord(
        Person $person,
        array $data,
        User $actor,
        ?int $forcedTenantOrganizationId = null,
        int $invitationTtlDays = UserInvitation::INVITATION_TTL_DAYS,
        ?array $mailContext = null,
    ): User {
        // Mecanismo de invitación: el usuario SIEMPRE nace
        // PENDING_ACTIVATION. `password_hash` es un placeholder
        // aleatorio, NUNCA comunicado -- inutilizable hasta que se
        // acepte la invitación (ver UserInvitation::issueFor()).
        $pendingStatus = UserStatus::query()->where('code', 'PENDING_ACTIVATION')->firstOrFail();

        $user = User::query()->create([
            // Hallazgo Crítico (ver UserManagementController): del actor
            // autenticado por defecto, nunca de un input del cliente sin
            // control -- salvo la excepción de platform staff, ver
            // resolveTenantOrganizationId() y el docblock de clase.
            'tenant_organization_id' => $forcedTenantOrganizationId ?? self::resolveTenantOrganizationId($data, $actor),
            'organization_id' => $data['organization_id'] ?? null,
            'person_id' => $person->id,
            'username' => $data['username'] ?? self::generateUniqueUsername($data['email']),
            'email' => $data['email'],
            'password_hash' => Str::random(64),
            'user_status_id' => $pendingStatus->id,
            // esquema-bd: users.created_by/updated_by (auditoría
            // estándar) -- mismo criterio que RoleController::store(),
            // resuelto por UserManagementController::show() a
            // {id, username} vía User::createdBy()/updatedBy().
            'created_by' => $actor->id,
            'updated_by' => $actor->id,
        ]);

        PasswordHistory::query()->create([
            'user_id' => $user->id,
            'password_hash' => $user->password_hash,
        ]);

        // RN-027/CU-006.7: todo usuario debe tener al menos un rol.
        foreach (array_unique($data['role_ids']) as $roleId) {
            UserRole::query()->create([
                'user_id' => $user->id,
                'role_id' => $roleId,
                'assigned_by' => $actor->id,
                'assigned_at' => now(),
                'is_active' => true,
            ]);
        }

        UserInvitation::issueFor($user, $actor, $invitationTtlDays, $mailContext);

        return $user;
    }

    /**
     * Spec 001 (research R4, R10.1, R10.2; FR-010 a FR-015, FR-022, FR-024):
     * administrador de un Generador NUEVO de la carga masiva. Reemplaza al
     * antiguo `createActiveAdminForOrganization()` (contraseña temporal y
     * correo ficticio, eliminado por la aclaración 5): ahora nace
     * `PENDING_ACTIVATION` con el correo de la organización y recibe una
     * invitación por el mismo camino que cualquier usuario pendiente
     * (`createPendingUserRecord()`), sin `must_change_password`.
     *
     * - Tenant (R10.1, crítico): `tenant_organization_id = organization_id =
     *   $organizationId` (el Generador), forzado. Nunca el del actor.
     * - Correo (R10.2): se guarda normalizado (`lower(trim)`) en `users` y
     *   `people`. Que esté libre lo valida el llamador con el mensaje único de
     *   FR-014 (`GeneratorBulkImportService`); las UNIQUE de la base quedan
     *   como defensa ante una carrera.
     * - Nombre de usuario (FR-015): si viene y está ocupado es error; si no
     *   viene se genera desde la razón social.
     *
     * Reservado a `GeneratorBulkImportService`: el llamador es responsable de
     * la autorización y de que la organización acabe de crearse.
     *
     * @param  array{generator_legal_name: string, generator_tax_id: string, registered_by: string}  $invitationContext
     */
    public static function createInvitedAdminForOrganization(
        int $organizationId,
        string $legalName,
        string $email,
        ?string $username,
        User $actor,
        int $invitationTtlDays,
        array $invitationContext,
    ): User {
        return DB::transaction(function () use ($organizationId, $legalName, $email, $username, $actor, $invitationTtlDays, $invitationContext) {
            $role = Role::query()->where('code', 'ADMINISTRADOR')->firstOrFail();
            $normalizedEmail = self::normalizeEmail($email);
            $resolvedUsername = $username !== null && $username !== ''
                ? self::assertUsernameAvailable($username)
                : self::generateUniqueUsernameFromSeed($legalName);

            $person = Person::query()->create([
                'document_type' => 'CC',
                'document_number' => 'GEN-'.Str::upper(Str::random(10)),
                'first_name' => 'Administrador',
                'last_name' => Str::limit($legalName, 95, ''),
                'email' => $normalizedEmail,
            ]);

            return self::createPendingUserRecord(
                $person,
                [
                    'organization_id' => $organizationId,
                    'username' => $resolvedUsername,
                    'email' => $normalizedEmail,
                    'role_ids' => [$role->id],
                ],
                $actor,
                forcedTenantOrganizationId: $organizationId,
                invitationTtlDays: $invitationTtlDays,
                mailContext: $invitationContext,
            );
        });
    }

    /**
     * Spec 001 (research R10.2, FR-013): forma canónica del correo en la
     * carga masiva y en la corrección de correo (minúsculas, sin espacios
     * alrededor).
     */
    public static function normalizeEmail(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    /**
     * Spec 001 (FR-013): el correo ya lo tiene algún usuario o alguna persona
     * de EcoLink, comparando en minúsculas. Incluye los eliminados (soft
     * delete), porque las UNIQUE de `users.email` y `people.email` también
     * los cuentan. `$exceptUserId` excluye al propio usuario y a su persona
     * (corrección de correo, FR-023).
     */
    public static function isEmailInUse(string $email, ?int $exceptUserId = null): bool
    {
        $normalized = self::normalizeEmail($email);
        $exceptUser = $exceptUserId === null ? null : User::withTrashed()->find($exceptUserId);

        return User::withTrashed()
            ->whereRaw('LOWER(email) = ?', [$normalized])
            ->when($exceptUser !== null, fn ($query) => $query->whereKeyNot($exceptUser->id))
            ->exists()
            || Person::withTrashed()
                ->whereRaw('LOWER(email) = ?', [$normalized])
                ->when($exceptUser?->person_id !== null, fn ($query) => $query->whereKeyNot($exceptUser->person_id))
                ->exists();
    }

    /**
     * Valida que un `username` explícito (columna opcional del CSV de Carga
     * Masiva) no colisione -- a diferencia de `generateUniqueUsernameFromSeed()`,
     * NO le agrega sufijo: si el CSV pide un username puntual y ya está
     * tomado, es un error de fila (se reporta en `GeneratorBulkImportService`),
     * no una sustitución silenciosa.
     */
    /**
     * La misma validación, sin crear nada, para un `username` opcional
     * (hallazgo #2 de la Carga Masiva, 2026-11-03: ver
     * `GeneratorBulkImportService::processGenerator()`).
     */
    public static function assertRequestedUsernameAvailable(?string $username): void
    {
        if ($username !== null && $username !== '') {
            self::assertUsernameAvailable($username);
        }
    }

    private static function assertUsernameAvailable(string $username): string
    {
        if (User::query()->where('username', $username)->exists()) {
            throw ValidationException::withMessages([
                'username' => ["El nombre de usuario '{$username}' ya está en uso."],
            ]);
        }

        return $username;
    }

    /**
     * Resuelve el `tenant_organization_id` del usuario nuevo (ver docblock
     * de clase). Por defecto, siempre el tenant del actor -- el único
     * desvío permitido es platform staff (`User::isPlatformStaff()`)
     * enviando `organization_id` explícito, caso reservado a sembrar el
     * primer usuario administrador de una organización cliente nueva. Un
     * admin de tenant normal NUNCA llega a esta rama aunque envíe
     * `organization_id` -- el hallazgo Crítico de aislamiento
     * (especialista-seguridad, 2026-07-13) sigue cerrado sin excepción para
     * ese caso.
     */
    private static function resolveTenantOrganizationId(array $data, User $actor): ?int
    {
        if ($actor->isPlatformStaff() && ($data['organization_id'] ?? null) !== null) {
            return (int) $data['organization_id'];
        }

        return $actor->tenant_organization_id;
    }

    /**
     * Hallazgo A1 (especialista-seguridad, revisión de la spec 007): defensa
     * en profundidad del mismo chequeo que `UserManagementController::
     * organizationScopeRule()` -- quien no es staff de EcoLink solo asocia
     * el usuario nuevo a su propia organización (o a ninguna).
     */
    private static function assertOrganizationInActorScope(?int $organizationId, User $actor): void
    {
        if ($organizationId === null || $actor->isPlatformStaff() || $organizationId === $actor->tenant_organization_id) {
            return;
        }

        throw ValidationException::withMessages([
            'organization_id' => ['Solo puede asociar el usuario a su propia organización.'],
        ]);
    }

    /**
     * Hallazgo Crítico (especialista-seguridad, 2026-07-14): rechaza TODA
     * la operación (422) si CUALQUIERA de los `role_ids` recibidos no es
     * accesible por el actor (`Role::isAccessibleBy()` -- global o del
     * mismo tenant). `whereIn` tolera ids ya inexistentes sin fallar aquí
     * porque `store()`/`approve()` ya los validan con `exists:roles,id`
     * antes de llegar a este servicio -- este método solo cierra el hueco
     * de aislamiento cross-tenant, no la existencia.
     */
    private static function assertRolesAccessibleBy(array $roleIds, User $actor): void
    {
        $roles = Role::query()->whereIn('id', array_unique($roleIds))->get();

        foreach ($roles as $role) {
            if (! $role->isAccessibleBy($actor)) {
                throw ValidationException::withMessages([
                    'role_ids' => ["El rol '{$role->name}' no pertenece a tu organización."],
                ]);
            }
        }
    }

    /**
     * Deriva un `username` único a partir de la parte local del correo (ver
     * aviso de clase). No colisiona con `users.username` (UNIQUE) --
     * intenta el slug base y agrega un sufijo numérico creciente.
     */
    private static function generateUniqueUsername(string $email): string
    {
        return self::generateUniqueUsernameFromSeed(Str::before($email, '@'));
    }

    /**
     * Misma lógica de `generateUniqueUsername()` pero seedable desde
     * cualquier texto (no solo la parte local de un correo) -- usada por
     * `createInvitedAdminForOrganization()` con la razón social del
     * Generador (spec 001, FR-015: mismo nombre que se generaba antes).
     */
    private static function generateUniqueUsernameFromSeed(string $seed): string
    {
        $base = Str::slug($seed, '.') ?: 'usuario';
        $candidate = $base;
        $suffix = 1;

        while (User::query()->where('username', $candidate)->exists()) {
            $candidate = $base.'.'.$suffix;
            $suffix++;
        }

        return $candidate;
    }
}
