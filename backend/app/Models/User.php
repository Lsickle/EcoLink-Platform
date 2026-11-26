<?php

namespace App\Models;

use App\Models\Concerns\HasUuid;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\HasApiTokens;

// esquema-bd: users. Autenticación Sanctum (RN-181): cookie de sesión en
// web (stateful SPA), token Bearer en móvil (HasApiTokens).
// `created_by`/`updated_by` en el Fillable a propósito -- mismo criterio que
// Role (esquema-bd): siempre se fijan server-side desde
// `$request->user()->id` (UserProvisioningService::createPendingUser() /
// UserManagementController::update()), nunca como input del cliente.
#[Fillable(['tenant_organization_id', 'organization_id', 'person_id', 'username', 'email', 'password_hash', 'user_status_id', 'must_change_password', 'created_by', 'updated_by'])]
#[Hidden(['password_hash', 'mfa_secret'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, HasUuid, Notifiable, SoftDeletes;

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password_hash' => 'hashed',
            'last_login_at' => 'datetime',
            'locked_until' => 'datetime',
            'is_mfa_enabled' => 'boolean',
            'is_active' => 'boolean',
            'must_change_password' => 'boolean',
            'metadata' => 'array',
        ];
    }

    /**
     * El esquema de EcoLink usa `password_hash`, no `password`, como
     * columna de credencial (esquema-bd, tabla users).
     */
    public function getAuthPasswordName(): string
    {
        return 'password_hash';
    }

    /**
     * RN-181: email insensible a mayúsculas en toda la capa de identidad --
     * el login fallaba si el correo se escribía con distinta capitalización
     * a como quedó guardado. Se normaliza a minúsculas (+ trim) en cada
     * guardado, mismo criterio que ya usaba
     * `PasswordRecoveryController::normalizeEmail()`, ahora respaldado
     * también por el índice único funcional `UNIQUE (LOWER(email))` (ver
     * migración `2026_08_08_000001_replace_case_sensitive_email_unique_indexes`).
     * NO aplica a `username` -- mismo problema, fuera de alcance de este lote.
     */
    protected function email(): Attribute
    {
        return Attribute::make(
            set: fn (?string $value) => $value === null ? null : Str::lower(trim($value)),
        );
    }

    public function tenantOrganization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'tenant_organization_id');
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'organization_id');
    }

    public function person(): BelongsTo
    {
        return $this->belongsTo(Person::class);
    }

    public function status(): BelongsTo
    {
        return $this->belongsTo(UserStatus::class, 'user_status_id');
    }

    /**
     * Spec 014 (US3, T038, FR-020, research R6): ficha de personal de
     * transporte ligada a la cuenta Conductor/Auxiliar (1 a 1 por
     * `transport_personnel.user_id`). La alcance por asignación la decide
     * `CollectionRoutePolicy::isAssignedTo()`, que además exige ficha activa
     * de la organización del usuario.
     */
    public function transportPersonnel(): HasOne
    {
        return $this->hasOne(TransportPersonnel::class);
    }

    /**
     * esquema-bd: users.created_by/updated_by (auditoría estándar) -- mismo
     * patrón que Role::createdBy()/updatedBy(), usadas por
     * UserManagementController::show() (paridad con RoleController::show(),
     * Figma "Detalle de Usuario") para resolver quién creó/modificó el
     * usuario a `{id, username}` sin cargar un join adicional a Person.
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(self::class, 'created_by');
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(self::class, 'updated_by');
    }

    /**
     * RN-027 / CU-006.7 (D-U01): un usuario puede tener múltiples roles.
     */
    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class, 'user_roles')
            ->using(UserRole::class)
            ->withPivot(['assigned_by', 'assigned_at', 'expires_at', 'is_active'])
            ->withTimestamps();
    }

    /**
     * RN-039: histórico de contraseñas para impedir reutilización reciente.
     */
    public function passwordHistories(): HasMany
    {
        return $this->hasMany(PasswordHistory::class);
    }

    /**
     * RN-028: los permisos se asignan siempre vía roles, nunca directo al
     * usuario -- recorre user_roles -> roles -> role_permissions ->
     * permissions. Respeta `is_active`/`expires_at` en ambos pivotes y
     * `is_active`/soft-delete en roles/permissions (mismo criterio que
     * RolePolicy/PermissionPolicy/UserPolicy, que delegan aquí).
     *
     * Se implementa con un query builder explícito (en vez de
     * `$this->roles()->whereHas(...)`) porque `wherePivot()` no está
     * disponible dentro del closure de `whereHas()` sobre una relación
     * BelongsToMany -- solo expone el query builder del modelo
     * relacionado, no la relación misma.
     */
    /**
     * Revisión de código spec 015 (hallazgo 5): memo de `hasPermission()`
     * activo solo dentro de `rememberingPermissions()` (un listado que evalúa
     * permisos por fila). NULL = sin memo (cada llamada consulta).
     *
     * @var array<string, bool>|null
     */
    private ?array $permissionMemo = null;

    /**
     * Ejecuta `$callback` recordando los permisos ya consultados del usuario
     * (los permisos no cambian dentro de una petición de listado).
     *
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    public function rememberingPermissions(callable $callback): mixed
    {
        $previous = $this->permissionMemo;
        $this->permissionMemo ??= [];

        try {
            return $callback();
        } finally {
            $this->permissionMemo = $previous;
        }
    }

    public function hasPermission(string $code): bool
    {
        if ($this->permissionMemo !== null && array_key_exists($code, $this->permissionMemo)) {
            return $this->permissionMemo[$code];
        }

        $granted = $this->queryPermission($code);

        if ($this->permissionMemo !== null) {
            $this->permissionMemo[$code] = $granted;
        }

        return $granted;
    }

    private function queryPermission(string $code): bool
    {
        return self::grantedPermissionsQuery($this->id)
            ->where('permissions.code', $code)
            ->exists();
    }

    /**
     * Cadena de permisos VIGENTES de un usuario (RN-028): vínculo
     * `user_roles` activo, sin borrar y no vencido; rol activo y sin borrar;
     * `role_permissions` activo, sin borrar y no vencido; permiso activo y
     * sin borrar. Sin SELECT: `hasPermission()` le agrega el código y
     * `exists()`; la bandeja (spec 022, `InboxQuery`) la usa como subconsulta
     * de `permissions.code` (T022 H6: una sola definición para ambos).
     */
    public static function grantedPermissionsQuery(?int $userId): QueryBuilder
    {
        return DB::table('user_roles')
            ->join('roles', 'roles.id', '=', 'user_roles.role_id')
            ->join('role_permissions', 'role_permissions.role_id', '=', 'roles.id')
            ->join('permissions', 'permissions.id', '=', 'role_permissions.permission_id')
            ->where('user_roles.user_id', $userId)
            ->where('user_roles.is_active', true)
            ->whereNull('user_roles.deleted_at')
            ->where(fn ($q) => $q->whereNull('user_roles.expires_at')->orWhere('user_roles.expires_at', '>', now()))
            ->where('roles.is_active', true)
            ->whereNull('roles.deleted_at')
            ->where('role_permissions.is_active', true)
            ->whereNull('role_permissions.deleted_at')
            ->where(fn ($q) => $q->whereNull('role_permissions.expires_at')->orWhere('role_permissions.expires_at', '>', now()))
            ->where('permissions.is_active', true)
            ->whereNull('permissions.deleted_at');
    }

    /**
     * Motor de Workflow genérico (D-WF-01): `workflow_transition_roles.role_id`
     * autoriza por IDENTIDAD de rol (código), no por permiso -- distinto de
     * `hasPermission()` (RN-028, vía `role_permissions`). Mismos criterios de
     * estado/vigencia que `hasPermission()` (rol activo, sin soft-delete,
     * vínculo `user_roles` activo y no vencido), pero sin el join a
     * `role_permissions`/`permissions`.
     */
    public function hasRole(string $code): bool
    {
        return DB::table('user_roles')
            ->join('roles', 'roles.id', '=', 'user_roles.role_id')
            ->where('user_roles.user_id', $this->id)
            ->where('user_roles.is_active', true)
            ->whereNull('user_roles.deleted_at')
            ->where(fn ($q) => $q->whereNull('user_roles.expires_at')->orWhere('user_roles.expires_at', '>', now()))
            ->where('roles.code', $code)
            ->where('roles.is_active', true)
            ->whereNull('roles.deleted_at')
            ->exists();
    }

    /**
     * Hallazgo `especialista-seguridad` sobre el FRONTEND (2026-07-13): GET
     * /api/user solo exponía roles, no la lista de permisos efectivos, y el
     * frontend no podía decidir qué ocultar en el menú de administración.
     *
     * Devuelve la unión de códigos de permiso de todos los roles activos del
     * usuario -- mismo criterio y misma cadena de joins que hasPermission()
     * (RN-028), pero en una sola consulta en vez de invocar hasPermission()
     * una vez por permiso candidato.
     *
     * @return list<string>
     */
    public function effectivePermissionCodes(): array
    {
        return DB::table('user_roles')
            ->join('roles', 'roles.id', '=', 'user_roles.role_id')
            ->join('role_permissions', 'role_permissions.role_id', '=', 'roles.id')
            ->join('permissions', 'permissions.id', '=', 'role_permissions.permission_id')
            ->where('user_roles.user_id', $this->id)
            ->where('user_roles.is_active', true)
            ->whereNull('user_roles.deleted_at')
            ->where(fn ($q) => $q->whereNull('user_roles.expires_at')->orWhere('user_roles.expires_at', '>', now()))
            ->where('roles.is_active', true)
            ->whereNull('roles.deleted_at')
            ->where('role_permissions.is_active', true)
            ->whereNull('role_permissions.deleted_at')
            ->where(fn ($q) => $q->whereNull('role_permissions.expires_at')->orWhere('role_permissions.expires_at', '>', now()))
            ->where('permissions.is_active', true)
            ->whereNull('permissions.deleted_at')
            ->distinct()
            ->pluck('permissions.code')
            ->values()
            ->all();
    }

    /**
     * Aislamiento cross-tenant (hallazgo Crítico, especialista-seguridad
     * 2026-07-13): compara `tenant_organization_id` exacto -- incluyendo
     * NULL contra NULL como "mismo tenant" (usuarios sin tenant asignado
     * forman su propio grupo, no son visibles entre sí que usuarios CON
     * tenant ni viceversa). Sin jerarquía matriz-hija (RN-188) todavía --
     * señalado como pendiente explícito, no se replica aquí.
     */
    public function isSameTenantAs(User $other): bool
    {
        return $this->tenant_organization_id === $other->tenant_organization_id;
    }

    /**
     * Hallazgo Alto (especialista-seguridad, 2026-07-14, revisión del
     * mecanismo de invitación): `invitation_requests` es una cola global sin
     * frontera de tenant -- cualquier admin con `users.create` de cualquier
     * organización podía ver/aprobar/rechazar solicitudes de cualquier otra,
     * exponiendo PII de terceros sin relación con su tenant. Decisión
     * explícita del usuario del proyecto (no interpretación propia): solo el
     * staff de la organización PLATAFORMA (`organizations.is_platform_tenant
     * = true`, D-CER-04: "exactamente una fila TRUE en todo el sistema")
     * puede gestionar esa cola -- ver InvitationRequestController y
     * PlatformOrganizationSeeder (siembra la fila que hace este gate
     * satisfacible).
     */
    public function isPlatformStaff(): bool
    {
        return $this->tenantOrganization?->is_platform_tenant === true;
    }

    /**
     * Excepción de visibilidad cross-tenant DE UN SOLO SENTIDO: un actor
     * cuyo tenant es el lado Subgestor/Gestor de una relación ACTIVA
     * (`generator_subgestor_relationships`/`generator_gestor_relationships`,
     * ver `GeneratorSubgestorRelationship::isAccessibleBy()`) puede
     * consultar al Generador vinculado -- NO al revés (el Generador no gana
     * visibilidad nueva sobre su Subgestor/Gestor). Pedido explícito del
     * usuario, 2026-08-11: solo VER, no gestionar -- este método alimenta
     * `UserPolicy::view()` y `OrganizationController::show()`/`users()`,
     * nunca `update`/`activate`/`deactivate`/etc.
     */
    public function hasActiveGeneratorRelationshipWith(int $organizationId): bool
    {
        return GeneratorSubgestorRelationship::query()
            ->where('is_active', true)
            ->where('generator_organization_id', $organizationId)
            ->where('subgestor_organization_id', $this->tenant_organization_id)
            ->exists()
            || GeneratorGestorRelationship::query()
                ->where('is_active', true)
                ->where('generator_organization_id', $organizationId)
                ->where('gestor_organization_id', $this->tenant_organization_id)
                ->exists();
    }

    /**
     * Hallazgo Alto (especialista-seguridad, 2026-07-13): guarda para no
     * dejar un tenant sin ningún usuario activo capaz de gestionar el
     * ciclo de vida de otros usuarios -- usada por
     * UserManagementController::deactivate() antes de persistir, para
     * bloquear tanto la auto-desactivación del último administrador como
     * la desactivación directa de ese último administrador por otra
     * cuenta. `$excludeUserId` es el usuario que se está a punto de
     * desactivar (nunca cuenta como "otro" admin disponible).
     *
     * Mismo criterio de joins/estado que hasPermission(), pero sin atarse
     * a una instancia concreta -- es una pregunta sobre el TENANT, no
     * sobre "este" usuario.
     */
    public static function tenantHasOtherActiveUserWithPermission(?int $tenantId, int $excludeUserId, string $permissionCode): bool
    {
        $query = DB::table('users')
            ->join('user_roles', 'user_roles.user_id', '=', 'users.id')
            ->join('roles', 'roles.id', '=', 'user_roles.role_id')
            ->join('role_permissions', 'role_permissions.role_id', '=', 'roles.id')
            ->join('permissions', 'permissions.id', '=', 'role_permissions.permission_id')
            // Spec 001 T044: solo cuenta quien puede operar (estado ACTIVE);
            // un pendiente de activación no es un administrador activo.
            ->join('user_statuses', 'user_statuses.id', '=', 'users.user_status_id')
            ->where('user_statuses.code', 'ACTIVE')
            ->where('users.id', '!=', $excludeUserId)
            ->where('users.is_active', true)
            ->whereNull('users.deleted_at')
            ->where('user_roles.is_active', true)
            ->whereNull('user_roles.deleted_at')
            ->where(fn ($q) => $q->whereNull('user_roles.expires_at')->orWhere('user_roles.expires_at', '>', now()))
            ->where('roles.is_active', true)
            ->whereNull('roles.deleted_at')
            ->where('role_permissions.is_active', true)
            ->whereNull('role_permissions.deleted_at')
            ->where(fn ($q) => $q->whereNull('role_permissions.expires_at')->orWhere('role_permissions.expires_at', '>', now()))
            ->where('permissions.code', $permissionCode)
            ->where('permissions.is_active', true)
            ->whereNull('permissions.deleted_at');

        $query = $tenantId === null
            ? $query->whereNull('users.tenant_organization_id')
            : $query->where('users.tenant_organization_id', $tenantId);

        return $query->exists();
    }

    /**
     * Resuelve los usuarios ACTIVOS de una organización que tienen un
     * permiso dado -- mismo criterio de joins/estado que
     * `tenantHasOtherActiveUserWithPermission()` de arriba, pero devolviendo
     * los modelos `User` (para notificar) en vez de un booleano. Usado por
     * `GeneratorGestorRelationshipController`/
     * `GeneratorSubgestorRelationshipController::createOrReactivate()` para
     * avisarle al Generador cuando un Gestor/Subgestor se vincula a él
     * (hallazgo de `especialista-seguridad`, 2026-08-12: el vínculo se crea
     * hoy de forma unilateral, sin aviso).
     *
     * @return Collection<int, self>
     */
    public static function activeUsersInOrganizationWithPermission(int $organizationId, string $permissionCode): Collection
    {
        return static::activeUsersInOrganizationQuery($organizationId)
            ->join('role_permissions', 'role_permissions.role_id', '=', 'roles.id')
            ->join('permissions', 'permissions.id', '=', 'role_permissions.permission_id')
            ->where('role_permissions.is_active', true)
            ->whereNull('role_permissions.deleted_at')
            ->where(fn ($q) => $q->whereNull('role_permissions.expires_at')->orWhere('role_permissions.expires_at', '>', now()))
            ->where('permissions.code', $permissionCode)
            ->where('permissions.is_active', true)
            ->whereNull('permissions.deleted_at')
            ->select('users.*')
            ->distinct()
            ->get();
    }

    /**
     * Spec 010 (research R4): usuarios ACTIVOS de una organización con
     * alguno de los roles de sistema indicados (p. ej. `LOGÍSTICA`,
     * `ADMINISTRADOR`), con las mismas guardas de usuario, asignación y rol
     * que `activeUsersInOrganizationWithPermission()`. Destinatarios del
     * correo de "Notificar agendamiento".
     *
     * @param  list<string>  $roleCodes
     * @return Collection<int, self>
     */
    public static function activeUsersInOrganizationWithRoles(int $organizationId, array $roleCodes): Collection
    {
        return static::activeUsersInOrganizationQuery($organizationId)
            ->whereIn('roles.code', $roleCodes)
            ->select('users.*')
            ->distinct()
            ->orderBy('users.id')
            ->get();
    }

    /**
     * Base común: usuario activo de la organización, con una asignación de
     * rol activa y vigente sobre un rol activo.
     *
     * @return Builder<self>
     */
    private static function activeUsersInOrganizationQuery(int $organizationId): Builder
    {
        return static::query()
            ->join('user_roles', 'user_roles.user_id', '=', 'users.id')
            ->join('roles', 'roles.id', '=', 'user_roles.role_id')
            ->where('users.tenant_organization_id', $organizationId)
            ->where('users.is_active', true)
            ->whereNull('users.deleted_at')
            ->where('user_roles.is_active', true)
            ->whereNull('user_roles.deleted_at')
            ->where(fn ($q) => $q->whereNull('user_roles.expires_at')->orWhere('user_roles.expires_at', '>', now()))
            ->where('roles.is_active', true)
            ->whereNull('roles.deleted_at');
    }
}
