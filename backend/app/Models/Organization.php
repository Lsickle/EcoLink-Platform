<?php

namespace App\Models;

use App\Models\Concerns\HasUuid;
use Database\Factories\OrganizationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

// esquema-bd: organizations.
// Hallazgo Bajo (especialista-seguridad, 2026-07-14): `is_platform_tenant`
// se retira deliberadamente de $fillable -- D-CER-04 exige exactamente una
// fila TRUE en todo el sistema, y ningún mass-assignment futuro (p. ej. un
// Organization::create($request->validated()) en un controller de
// Organizaciones todavía no escrito) debe poder tocarlo por accidente. Se
// asigna solo vía forceFill()/asignación directa de propiedad (ver
// PlatformOrganizationSeeder), nunca vía $fillable. Reforzado además por un
// índice único parcial de Postgres a nivel de esquema (ver migración
// add_unique_single_platform_tenant_index_to_organizations_table).
// `created_by`/`updated_by` van en el Fillable a propósito -- mismo criterio
// que `Role`/`User`: siempre se fijan server-side desde
// `$request->user()->id` en OrganizationController, nunca como input del
// cliente.
#[Fillable([
    'legal_name', 'trade_name', 'tax_id', 'tax_id_type', 'email', 'phone', 'website',
    'organization_status_id', 'registration_date', 'observations',
    'economic_activity_code', 'economic_activity_name', 'environmental_authority',
    'environmental_registration', 'billing_email', 'support_email', 'timezone',
    'country_code', 'currency_code', 'company_size', 'employee_count', 'customer_since',
    'risk_level', 'parent_organization_id', 'contract_expiration_date', 'storage_quota_gb',
    'is_active', 'custom_fields_enabled', 'created_by', 'updated_by',
])]
class Organization extends Model
{
    /** @use HasFactory<OrganizationFactory> */
    use HasFactory, HasUuid, SoftDeletes;

    /** Zona por defecto de `organizations.timezone` (T035: punto único; specs 010 y 011). */
    public const DEFAULT_TIMEZONE = 'America/Bogota';

    protected static function booted(): void
    {
        // organizations es la única tabla con un segundo UUID propio
        // (traceability_uuid, además de uuid) -- ver HasUuid para el porqué
        // de generarlo en PHP en vez de confiar en el DEFAULT de Postgres.
        static::creating(function (self $organization) {
            $organization->traceability_uuid ??= (string) Str::uuid();
        });
    }

    protected function casts(): array
    {
        return [
            'registration_date' => 'date',
            'is_active' => 'boolean',
            // D-CER-04: exactamente una fila TRUE (EcoLink) en todo el sistema.
            'is_platform_tenant' => 'boolean',
            'custom_fields_enabled' => 'boolean',
            'metadata_json' => 'array',
            'storage_quota_gb' => 'decimal:2',
            'storage_used_gb' => 'decimal:2',
            'last_activity_at' => 'datetime',
            'contract_expiration_date' => 'date',
            'customer_since' => 'date',
        ];
    }

    public function status(): BelongsTo
    {
        return $this->belongsTo(OrganizationStatus::class, 'organization_status_id');
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'parent_organization_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(Organization::class, 'parent_organization_id');
    }

    /**
     * esquema-bd: organization_contacts (D-P02 / L-08) -- pivote N:N real
     * Contacto<->Organización, reemplaza el `people(): HasMany` viejo
     * (basado en `people.organization_id`, 1:1). Una misma persona puede
     * ser contacto de VARIAS organizaciones a la vez, cada vínculo con su
     * propio cargo (`position_title`, texto libre -- ver AVISO en la
     * migración `create_organization_contacts_table` sobre por qué no es un
     * FK a un catálogo `positions`) y, opcionalmente, acotado a una sede
     * concreta de esa organización (`branch_id`).
     */
    public function contacts(): BelongsToMany
    {
        return $this->belongsToMany(Person::class, 'organization_contacts', 'organization_id', 'contact_id')
            ->using(OrganizationContact::class)
            ->withPivot(['id', 'branch_id', 'position_title', 'relationship_type', 'is_primary', 'start_date', 'is_active'])
            ->withTimestamps();
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function branches(): HasMany
    {
        return $this->hasMany(Branch::class);
    }

    /**
     * Los tratamientos que esta organización ofrece, en cualquiera de sus
     * sedes. `branch_treatments.organization_id` está desnormalizado (existe
     * además de `branch_id`), así que se cuelga directo de la organización sin
     * pasar por `branches`.
     *
     * Existe para el checklist de alta de `OrganizationController::show()`: un
     * Gestor de referencia sin ningún tratamiento registrado no le sirve a
     * nadie -- no hay qué asignarle a un residuo por delegación.
     */
    public function branchTreatments(): HasMany
    {
        return $this->hasMany(BranchTreatment::class);
    }

    /**
     * Los Subgestores vinculados a esta organización EN SU PAPEL DE GESTOR
     * (`subgestor_gestor_relationships.gestor_organization_id`), no al revés.
     * Es el tercer requisito del checklist de alta: sin al menos un Subgestor
     * vinculado, un Gestor de referencia no tiene quién registre sus
     * evaluaciones por delegación.
     */
    public function linkedSubgestorRelationships(): HasMany
    {
        return $this->hasMany(SubgestorGestorRelationship::class, 'gestor_organization_id');
    }

    /**
     * esquema-bd: organizations.created_by/updated_by (auditoría estándar)
     * -- mismo patrón que Role::createdBy()/updatedBy(), usadas por
     * OrganizationController::show() para resolver quién creó/modificó la
     * organización a `{id, username}`.
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /**
     * "Ciudad Principal" (Figma, columna+filtro de `index()` y card de
     * info de `show()`): `organizations` no tiene columnas de ubicación
     * propias (esquema-bd), así que sale de la sede MARCADA como principal
     * (`branches.is_primary`, decisión del usuario 2026-11-02 -- antes era
     * la sede activa de menor id, una convención implícita). Una sola por
     * organización (índice único parcial) y siempre activa (ver
     * `BranchPrimaryService`). Eager-cargable en `index()` sin N+1.
     */
    public function primaryBranch(): HasOne
    {
        return $this->hasOne(Branch::class)->where('is_primary', true);
    }

    /**
     * Eje 2 de autorización: los business_roles de una organización (tipo de
     * organización -- GENERATOR/GESTOR/SUBGESTOR/TRANSPORTER/
     * COMERCIALIZADOR), independiente del RBAC del usuario individual.
     */
    public function businessRoles(): BelongsToMany
    {
        return $this->belongsToMany(BusinessRole::class, 'organization_business_roles')
            ->using(OrganizationBusinessRole::class)
            ->withPivot(['assigned_by', 'assigned_at', 'is_active', 'is_primary_role', 'operates_in_platform', 'unload_tolerance_percent'])
            ->withTimestamps();
    }

    /**
     * Los 7 grupos temáticos del sidebar del frontend habilitados/
     * deshabilitados para ESTA organización individual (Organización/
     * Residuos/Servicios/Logística/Operaciones/Certificados/Administración)
     * -- a diferencia de `businessRoles()` (eje 2, por TIPO de
     * organización), este mecanismo es puramente por organización, sin
     * relación con `business_roles`.
     */
    public function sidebarModules(): BelongsToMany
    {
        return $this->belongsToMany(SidebarModule::class, 'organization_sidebar_modules')
            ->using(OrganizationSidebarModule::class)
            ->withPivot(['enabled_by', 'enabled_at', 'is_enabled'])
            ->withTimestamps();
    }

    /**
     * Códigos de los módulos de sidebar HABILITADOS para esta organización
     * (pivote `is_enabled=true` y catálogo `is_active=true`). El frontend
     * los usa para decidir qué grupos del sidebar mostrarle al usuario --
     * un grupo solo se muestra si SU organización tiene ese módulo
     * habilitado.
     *
     * @return list<string>
     */
    public function enabledSidebarModuleCodes(): array
    {
        return $this->sidebarModules()
            ->wherePivot('is_enabled', true)
            ->where('sidebar_modules.is_active', true)
            ->pluck('sidebar_modules.code')
            ->all();
    }

    /**
     * Deja a esta organización con los 7 módulos de sidebar ACTIVOS del
     * catálogo en `is_enabled=true` -- mismo criterio con el que la
     * migración de backfill (`2026_09_28_000003_backfill_organization_
     * sidebar_modules_table`) dejó a TODAS las organizaciones existentes al
     * momento del despliegue (pedido explícito del usuario, 2026-09-28: una
     * organización nueva no debe nacer sin sidebar -- el admin de EcoLink
     * los desactiva después si no corresponden).
     *
     * Se invoca justo después de crear la organización
     * ({@see \App\Http\Controllers\Api\Admin\OrganizationController::store()}),
     * cuando `$this` todavía no tiene ninguna fila en el pivote -- por eso
     * usa `firstOrCreate()` (crea la fila que falte, sin tocar la que ya
     * exista) en vez de `sync()`/`syncWithoutDetaching()`: estos últimos, al
     * ir vía `BelongsToMany::attach()`, hacen un INSERT crudo por SQL que NO
     * dispara el evento `creating` de Eloquent (`HasUuid` de
     * `OrganizationSidebarModule` no se ejecutaría, dejando el UUID en
     * manos exclusivas del DEFAULT de Postgres, en vez de generarse en PHP
     * como el resto del código asume) y además, si se llamara sobre una
     * organización que YA tuviera filas (no es el caso de este flujo, pero
     * sí lo sería si esto se reutiliza en un seeder idempotente), `sync()`
     * sobreescribiría `is_enabled` de módulos que un admin ya hubiera
     * desactivado explícitamente. `firstOrCreate()` sobre el modelo pivote
     * directo evita ambos problemas y calca el patrón ya usado por
     * `AssignBusinessRoleCommand`/`SidebarModuleController::enable()`
     * (`OrganizationXxx::query()->...Create(...)` directo, no vía relación).
     */
    public function enableAllSidebarModulesByDefault(): void
    {
        $activeSidebarModuleIds = SidebarModule::query()->where('is_active', true)->pluck('id');

        foreach ($activeSidebarModuleIds as $sidebarModuleId) {
            OrganizationSidebarModule::query()->firstOrCreate(
                ['organization_id' => $this->id, 'sidebar_module_id' => $sidebarModuleId],
                ['is_enabled' => true, 'enabled_at' => now()],
            );
        }
    }

    /** Organizaciones con el estado de código `$code` (`organization_statuses.code`). */
    public function scopeWithStatusCode(Builder $query, string $code): Builder
    {
        return $query->whereHas('status', fn (Builder $query) => $query->where('code', $code));
    }

    private const CAPABILITY_FLAGS = [
        'can_generate_waste', 'can_transport_waste', 'can_treat_waste',
        'can_approve_treatments', 'can_issue_manifests',
        'can_issue_disposal_certificates', 'requires_environmental_license',
        'requires_transport_authorization',
    ];

    /**
     * El chequeo se hace sobre la organización OPERATIVA (`$this`, vía la FK
     * `organization_id` que tendría un `User`), no sobre
     * `tenant_organization_id` -- esa es la columna de aislamiento de
     * seguridad multi-tenant (ya usada por `User::isSameTenantAs()`),
     * semánticamente distinta de "qué puede hacer esta organización según su
     * tipo de negocio" (RN aplicable a la organización dueña del recurso,
     * no al grupo de aislamiento del actor).
     *
     * AVISO (mismo criterio que `Role::isAccessibleBy()`, especialista-
     * seguridad 2026-07-14): este método NO valida aislamiento multi-tenant
     * ni jerarquía de organizaciones (matriz→hija, RN-188) -- solo responde
     * si ESTA organización, en abstracto, tiene la capacidad de negocio
     * pedida. Es responsabilidad del llamador (futuro Controller/Policy)
     * garantizar que el actor tiene visibilidad legítima sobre `$this` antes
     * de invocarlo.
     */
    /**
     * Scope de consulta equivalente a hasCapability(), para filtrar un
     * listado (ej. selector de organizaciones Gestor en el formulario de
     * Tratamiento de Sucursal) en vez de evaluar una instancia ya cargada.
     */
    public function scopeWithCapability(Builder $query, string $flag): Builder
    {
        if (! in_array($flag, self::CAPABILITY_FLAGS, true)) {
            throw new InvalidArgumentException("Flag de capacidad desconocido: {$flag}");
        }

        return $query->whereHas('businessRoles', function ($query) use ($flag) {
            $query->where('organization_business_roles.is_active', true)
                ->where('business_roles.is_active', true)
                ->where($flag, true);
        });
    }

    public function hasCapability(string $flag): bool
    {
        if (! in_array($flag, self::CAPABILITY_FLAGS, true)) {
            throw new InvalidArgumentException("Flag de capacidad desconocido: {$flag}");
        }

        return $this->businessRoles()
            ->wherePivot('is_active', true)
            ->where('business_roles.is_active', true)
            ->where($flag, true)
            ->exists();
    }

    /**
     * Spec 008 (decisión del usuario, 2026-11-06): puede recibir los permisos
     * de `Permission::TREATMENT_EVALUATION_CODES` -- es Gestor
     * (`can_treat_waste`) o Subgestor (rol de negocio SUBGESTOR activo, que
     * se identifica por código: comparte capacidades con TRANSPORTER).
     */
    public function canEvaluateTreatments(): bool
    {
        return $this->hasCapability('can_treat_waste')
            || in_array('SUBGESTOR', $this->activeBusinessRoleCodes(), true);
    }

    /**
     * Gestor OPERATIVO: trata residuos Y lo hace DENTRO de EcoLink (Fase 2,
     * 2026-08-15). Es a quien se le puede SOLICITAR una evaluacion, porque
     * tiene usuarios que van a entrar a resolverla.
     *
     * La marca vive en el pivote (`organization_business_roles`), no en la
     * organizacion: una organizacion Generador+Gestor puede operar aqui como
     * Generador y ser de referencia en su faceta de Gestor.
     */
    public function isOperationalGestor(): bool
    {
        return $this->businessRoles()
            ->wherePivot('is_active', true)
            ->wherePivot('operates_in_platform', true)
            ->where('business_roles.is_active', true)
            ->where('can_treat_waste', true)
            ->exists();
    }

    /**
     * Gestor DE REFERENCIA: trata residuos pero maneja todo en su propia
     * plataforma -- no tiene usuarios aqui. Su evaluacion solo puede entrar al
     * sistema como asignacion DELEGADA, registrada por EcoLink o por un
     * Subgestor vinculado.
     *
     * NO es la negacion de `isOperationalGestor()`: una organizacion que no
     * trata residuos no es ninguna de las dos cosas.
     */
    public function isReferenceGestor(): bool
    {
        return $this->businessRoles()
            ->wherePivot('is_active', true)
            ->wherePivot('operates_in_platform', false)
            ->where('business_roles.is_active', true)
            ->where('can_treat_waste', true)
            ->exists();
    }

    /**
     * Las dos de arriba condensadas en un solo valor para la API: `null` si no
     * trata residuos (la marca no le aplica), si no el booleano
     * operativo/referencia.
     *
     * Se resuelve SOBRE LA RELACIÓN YA CARGADA en vez de con dos `->exists()`,
     * y esa es toda su razón de existir: `transformOrganization()` la llama una
     * vez por fila del listado, donde aquellas dos consultas habrían sido un
     * N+1 de hasta 2×per_page queries. `index()` y `show()` ya traen
     * `businessRoles` eager-cargada con su pivote (`withPivot([...,
     * 'operates_in_platform'])`), así que aquí no se toca la base.
     */
    public function gestorOperatingMode(): ?bool
    {
        $treatingRoles = $this->businessRoles->filter(
            fn (BusinessRole $role) => $role->is_active
                && $role->can_treat_waste
                && (bool) $role->pivot->is_active,
        );

        if ($treatingRoles->isEmpty()) {
            return null;
        }

        return $treatingRoles->contains(fn (BusinessRole $role) => (bool) $role->pivot->operates_in_platform);
    }

    /**
     * Spec 015 (US5, research R5): tolerancia de descargue configurada en el
     * rol activo que trata residuos, sobre la relación ya cargada (mismo
     * criterio que `gestorOperatingMode()`). NULL = sin configurar o no trata
     * residuos.
     */
    public function gestorUnloadTolerancePercent(): ?string
    {
        // T029 (hallazgo T8): mismo orden que `UnloadTolerance::treatingRoleQuery()`.
        $value = $this->businessRoles
            ->filter(fn (BusinessRole $role) => $role->is_active && $role->can_treat_waste && (bool) $role->pivot->is_active)
            ->sortBy([fn (BusinessRole $a, BusinessRole $b) => (int) (bool) $b->pivot->is_primary_role <=> (int) (bool) $a->pivot->is_primary_role, fn (BusinessRole $a, BusinessRole $b) => $a->id <=> $b->id])
            ->first()
            ?->pivot->unload_tolerance_percent;

        return $value === null ? null : bcadd((string) $value, '0', 2);
    }

    /**
     * Spec 015 (T014a, aclaración 10): tolerancia de descargue del rol activo
     * SUBGESTOR, sobre la relación ya cargada. NULL = sin configurar o no es
     * Subgestor.
     */
    public function subgestorUnloadTolerancePercent(): ?string
    {
        $value = $this->businessRoles
            ->first(fn (BusinessRole $role) => $role->is_active && $role->code === 'SUBGESTOR' && (bool) $role->pivot->is_active)
            ?->pivot->unload_tolerance_percent;

        return $value === null ? null : bcadd((string) $value, '0', 2);
    }

    /**
     * Códigos de los roles de negocio ACTIVOS de la organización.
     *
     * Se expone por CÓDIGO y no por capacidad (`hasCapability()`) a propósito:
     * en el catálogo real `SUBGESTOR` y `TRANSPORTER` tienen exactamente los
     * mismos flags (solo `can_transport_waste`), así que ninguna combinación
     * de capacidades puede distinguirlos. Las reglas que dependen de "es
     * Gestor" o "es Subgestor" -- p. ej. qué campos aplican en una sede --
     * necesitan el código.
     *
     * La relación es N:N: una organización puede ser Generador Y Gestor a la
     * vez, y en ese caso cuenta con AMBOS (confirmado por el usuario,
     * 2026-08-14) -- por eso devuelve una lista, no un valor único.
     *
     * @return list<string>
     */
    public function activeBusinessRoleCodes(): array
    {
        return $this->businessRoles()
            ->wherePivot('is_active', true)
            ->where('business_roles.is_active', true)
            ->pluck('business_roles.code')
            ->all();
    }

    /**
     * El tipo de negocio "primario" de la organización, para que el frontend
     * lo combine con el rol de sistema del usuario en la UI (ej.
     * "Administrador - Generador"). Entre los business_roles ACTIVOS (pivote
     * y catálogo), gana el marcado `is_primary_role=true`; si ninguno está
     * marcado (fila fresca sin backfill, o dato inconsistente), cae al de
     * menor `sort_order` -- mismo criterio de desempate que el backfill de la
     * migración `add_is_primary_role_to_organization_business_roles_table`.
     * `null` si la organización no tiene ningún business_role activo (caso
     * organización de plataforma/staff EcoLink, ver `User::isPlatformStaff()`).
     */
    public function primaryBusinessRole(): ?BusinessRole
    {
        // Cuando `businessRoles` ya viene eager-cargada (ej.
        // `transformOrganization()` en `OrganizationController::index()`/
        // `show()`, que YA filtra `wherePivot('is_active', true)` al
        // cargarla) se resuelve SOBRE LA RELACIÓN YA CARGADA -- mismo
        // criterio que `gestorOperatingMode()` -- para no convertir un
        // listado paginado en un N+1 (una query de más por fila). Si no
        // está cargada (ej. llamado suelto desde AuthController/
        // UserManagementController sobre un solo `Organization`), cae a la
        // query original.
        if ($this->relationLoaded('businessRoles')) {
            $activeRoles = $this->businessRoles
                ->filter(fn (BusinessRole $role) => $role->is_active && (bool) $role->pivot->is_active)
                ->values();

            if ($activeRoles->isEmpty()) {
                return null;
            }

            return $activeRoles
                ->sort(function (BusinessRole $a, BusinessRole $b) {
                    $primaryComparison = (int) (bool) $b->pivot->is_primary_role <=> (int) (bool) $a->pivot->is_primary_role;

                    return $primaryComparison !== 0 ? $primaryComparison : $a->sort_order <=> $b->sort_order;
                })
                ->first();
        }

        return $this->businessRoles()
            ->wherePivot('is_active', true)
            ->where('business_roles.is_active', true)
            ->orderByDesc('organization_business_roles.is_primary_role')
            ->orderBy('business_roles.sort_order')
            ->first();
    }

    /**
     * Garantiza la invariante "si una organización tiene ≥1 business_role
     * ACTIVO, exactamente uno tiene `is_primary_role=true`", sin
     * intervención manual en BD. Se invoca después de CUALQUIER mutación de
     * `organization_business_roles` (asignar/revocar/sincronizar) -- ver
     * `AssignBusinessRoleCommand` y `OrganizationController::
     * assignBusinessRole()/revokeBusinessRole()/syncBusinessRoles()`.
     *
     * Es un NO-OP si ya hay un marcado primario entre los activos (no
     * reemplaza una elección explícita, ver `setPrimaryBusinessRole()`) o si
     * la organización no tiene ningún business_role activo (nada que
     * garantizar). Cuando ninguno está marcado, promueve al de menor
     * `sort_order` -- mismo criterio de desempate que
     * `primaryBusinessRole()` y el backfill de
     * `add_is_primary_role_to_organization_business_roles_table`.
     *
     * Siempre consulta la BD directamente (no la relación eager-cargada,
     * a diferencia de `primaryBusinessRole()`): se llama justo después de un
     * `UPDATE`/`updateOrCreate` sobre esta misma tabla, así que una
     * colección en memoria podría estar desactualizada.
     */
    public function ensurePrimaryBusinessRole(): void
    {
        $activeRoles = $this->businessRoles()
            ->wherePivot('is_active', true)
            ->where('business_roles.is_active', true)
            ->orderByDesc('organization_business_roles.is_primary_role')
            ->orderBy('business_roles.sort_order')
            ->get();

        if ($activeRoles->isEmpty()) {
            return;
        }

        if ($activeRoles->contains(fn (BusinessRole $role) => (bool) $role->pivot->is_primary_role)) {
            return;
        }

        OrganizationBusinessRole::query()
            ->where('organization_id', $this->id)
            ->where('business_role_id', $activeRoles->first()->id)
            ->update(['is_primary_role' => true]);
    }

    /**
     * Cambio EXPLÍCITO de business_role primario (checkboxes del panel
     * admin que gestiona los tipos de organización) -- a diferencia de
     * `ensurePrimaryBusinessRole()` (automático, solo actúa cuando ninguno
     * está marcado), esto siempre reemplaza al primario vigente por
     * `$businessRole`.
     *
     * @throws ValidationException si `$businessRole` no está ACTIVO para
     *                              esta organización -- no tiene sentido
     *                              marcar como primario un tipo que ni
     *                              siquiera tiene asignado.
     */
    public function setPrimaryBusinessRole(BusinessRole $businessRole): void
    {
        $isActiveForOrganization = OrganizationBusinessRole::query()
            ->where('organization_id', $this->id)
            ->where('business_role_id', $businessRole->id)
            ->where('is_active', true)
            ->exists();

        if (! $isActiveForOrganization) {
            throw ValidationException::withMessages([
                'business_role_id' => ['Esta organización no tiene ese tipo asignado.'],
            ]);
        }

        DB::transaction(function () use ($businessRole) {
            OrganizationBusinessRole::query()
                ->where('organization_id', $this->id)
                ->update(['is_primary_role' => false]);

            OrganizationBusinessRole::query()
                ->where('organization_id', $this->id)
                ->where('business_role_id', $businessRole->id)
                ->update(['is_primary_role' => true]);
        });
    }
}
