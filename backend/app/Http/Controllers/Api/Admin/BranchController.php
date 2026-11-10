<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Concerns\LogsSecurityEvents;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Department;
use App\Models\Locality;
use App\Models\Municipality;
use App\Models\Organization;
use App\Models\Person;
use App\Models\SecurityLog;
use App\Models\User;
use App\Services\BranchGeolocationService;
use App\Services\BranchPrimaryService;
use App\Services\Geo\Data\GeoPoint;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * CRUD de Sedes (Branches) vs. Figma. Acceso DUAL (a diferencia de
 * `OrganizationController`, exclusivo de platform staff): platform staff
 * gestiona TODAS las sedes de TODAS las organizaciones; un admin de tenant
 * gestiona SOLO las de su propia organización (`tenant_organization_id`) --
 * ver `Branch::isAccessibleBy()`/`BranchPolicy`. Sin variantes por tipo de
 * organización (`business_role` de la organización dueña) -- una sola
 * vista/lógica, decisión ya confirmada en el plan de este lote.
 *
 * Calca el patrón de tenant-scoping/anti-role-smuggling de
 * `OrganizationController::store()` y el estilo de filtros/sort/Gate de
 * `BranchTypeController`.
 */
class BranchController extends Controller
{
    use LogsSecurityEvents;

    private const BRANCH_EVENTS = [
        'BRANCH_CREATED', 'BRANCH_UPDATED', 'BRANCH_ACTIVATED', 'BRANCH_DEACTIVATED', 'BRANCH_SET_PRIMARY',
        // Spec 005 (FR-010): exclusiones de residuos desde la pestaña
        // Residuos (BranchWasteController), con `metadata.branch_id`.
        'BRANCH_WASTE_EXCLUDED', 'BRANCH_WASTE_INCLUDED',
        // Spec 012b (research R6.2): confirmación de la ubicación, también
        // la de la organización que programa, visible para la dueña.
        'BRANCH_LOCATION_CONFIRMED',
    ];

    /**
     * `organization_id` como filtro SOLO tiene efecto para platform staff --
     * un tenant admin ya está acotado a la suya, el parámetro se ignora si
     * lo manda (no es un error, simplemente no aporta nada nuevo).
     */
    public function index(Request $request)
    {
        Gate::authorize('viewAny', Branch::class);
        $actor = $request->user();

        $search = $request->input('search');
        $organizationId = $request->input('organization_id');
        $departmentId = $request->input('department_id');
        $municipalityId = $request->input('municipality_id');
        $status = $request->input('status');
        $branchTypeId = $request->input('branch_type_id');

        $sortableColumns = ['name', 'code', 'status', 'created_at'];
        $sort = in_array($request->input('sort'), $sortableColumns, true) ? $request->input('sort') : 'name';
        $direction = strtolower((string) $request->input('direction')) === 'desc' ? 'desc' : 'asc';

        $branches = Branch::query()
            ->when(! $actor->isPlatformStaff(), fn ($query) => $query->where('organization_id', $actor->tenant_organization_id))
            ->when($actor->isPlatformStaff() && $organizationId, fn ($query) => $query->where('organization_id', $organizationId))
            ->when($search, function ($query) use ($search) {
                $query->where(function ($query) use ($search) {
                    $query->where('name', 'ILIKE', "%{$search}%")
                        ->orWhere('code', 'ILIKE', "%{$search}%");
                });
            })
            ->when($departmentId, fn ($query) => $query->where('department_id', $departmentId))
            ->when($municipalityId, fn ($query) => $query->where('municipality_id', $municipalityId))
            ->when($status, fn ($query) => $query->where('status', $status))
            ->when($branchTypeId, fn ($query) => $query->where('branch_type_id', $branchTypeId))
            ->with(['organization:id,legal_name', 'municipality:id,name'])
            ->withCount('users')
            ->orderBy($sort, $direction)
            ->paginate($request->integer('per_page', 15));

        // Spec 012b (contracts "GET /branches"): `location` estándar.
        $branches->getCollection()->transform(fn (Branch $branch) => self::withLocation($branch));

        return response()->json([
            ...$branches->toArray(),
            'kpis' => $this->statusKpis($actor),
        ]);
    }

    public function show(Request $request, Branch $branch)
    {
        Gate::authorize('view', $branch);

        $branch->load([
            'organization:id,legal_name',
            'branchType',
            'country',
            'department',
            'municipality',
            'locality',
            'createdBy:id,username',
            'updatedBy:id,username',
        ]);
        $branch->loadCount('users');

        // Tipos de negocio activos de la organización dueña: el formulario de
        // edición los usa para mostrar solo los campos que aplican (licencia:
        // GESTOR; capacidad: GESTOR/SUBGESTOR) -- misma regla que
        // `stripFieldsNotApplicableToOrganization()` y que la creación.
        $branch->organization->setAttribute('business_role_codes', $branch->organization->activeBusinessRoleCodes());

        return response()->json(['branch' => self::withLocation($branch)]);
    }

    /**
     * Spec 012b (contracts): la sede serializada más el objeto `location`
     * estándar (lat/lng solo confirmadas). Las columnas crudas de ubicación
     * están ocultas en el modelo (`Branch::$hidden`).
     *
     * @return array<string, mixed>
     */
    private static function withLocation(Branch $branch): array
    {
        return [...$branch->toArray(), 'location' => $branch->locationPayload()];
    }

    public function store(Request $request)
    {
        Gate::authorize('create', Branch::class);
        $actor = $request->user();

        // Anti-role-smuggling (mismo criterio que
        // OrganizationController::store()): un tenant admin SIEMPRE crea en
        // SU propia organización, sin importar lo que venga en el payload.
        $organizationId = $actor->isPlatformStaff()
            ? $request->integer('organization_id')
            : $actor->tenant_organization_id;

        $rules = $this->validationRules($organizationId);

        if ($actor->isPlatformStaff()) {
            $rules['organization_id'] = ['required', 'integer', 'exists:organizations,id'];
        }

        // Spec 012b (contracts "POST /branches"): ubicación opcional. Si viene,
        // la sede nace CONFIRMED con el creador, con las mismas advertencias
        // de `confirm` (FR-007).
        $rules['location'] = ['sometimes', 'nullable', 'array'];
        $rules['location.latitude'] = ['required_with:location', 'numeric', 'between:-90,90'];
        $rules['location.longitude'] = ['required_with:location', 'numeric', 'between:-180,180'];
        $rules['location.acknowledge_warnings'] = ['sometimes', 'boolean'];

        $data = $request->validate($rules);
        $location = $data['location'] ?? null;
        unset($data['location']);
        $data['organization_id'] = $organizationId;
        $data = $this->stripFieldsNotApplicableToOrganization($data, $organizationId);

        $this->assertGeographyChainIsCoherent($data);
        $this->assertLocalityWhenRequired($data['municipality_id'], $data['locality_id'] ?? null);

        $geolocation = app(BranchGeolocationService::class);

        if ($location !== null) {
            $geolocation->assertWarningsAcknowledged(
                ['municipality_id' => $data['municipality_id'] ?? null],
                new GeoPoint((float) $location['latitude'], (float) $location['longitude']),
                (bool) ($location['acknowledge_warnings'] ?? false),
            );
        }

        // Una sede SIEMPRE nace activa (2026-08-14): el formulario dejó de
        // preguntar "Estado" y "Sucursal activa" al crear porque confundían,
        // y aquí se fuerza en vez de aceptar lo que llegue -- si no, un
        // cliente podría crear una sede SUSPENDIDA de entrada, sin que ningún
        // flujo de la aplicación lo permita. Ambos se siguen editando desde
        // el detalle de la sede (`update()`), donde sí tiene sentido.
        $data['status'] = 'ACTIVE';
        $data['is_active'] = true;
        $data['created_by'] = $actor->id;
        $data['updated_by'] = $actor->id;

        // Hallazgo Medio (especialista-seguridad, 2026-07-15): ventana
        // residual de carrera sobre el índice único parcial de `code` --
        // mismo patrón ya establecido en OrganizationController::store().
        try {
            $branch = Branch::query()->create($data);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages([
                'code' => ['Ya existe una sucursal con este código en la organización.'],
            ]);
        }

        // La primera sede activa de la organización nace principal; el cliente
        // no elige `is_primary` al crear (ver `BranchPrimaryService`).
        BranchPrimaryService::assignIfMissing($branch);

        if ($location !== null) {
            $geolocation->confirmOnCreate($branch, $actor, (float) $location['latitude'], (float) $location['longitude']);
        } else {
            BranchGeolocationService::dispatchSuggestion($branch);
        }

        $this->logSecurityEvent(
            $request, 'BRANCH_CREATED', 'SUCCESS',
            "Sucursal '{$branch->name}' creada.", $actor,
            ['branch_id' => $branch->id, 'organization_id' => $branch->organization_id],
        );

        return response()->json(['branch' => self::withLocation($branch->fresh(['organization:id,legal_name', 'branchType']))], 201);
    }

    /**
     * Campos que solo aplican según el ROL DE NEGOCIO de la organización dueña
     * (confirmado por el usuario, 2026-08-14):
     *   - licencia ambiental y su vencimiento: solo si es GESTOR.
     *   - capacidad operativa: si es GESTOR o SUBGESTOR.
     *
     * Se descartan en SILENCIO (mismo patrón que `organization_id` en
     * `update()`), no con un 422: una organización puede sumar el rol GESTOR
     * más adelante, y en ese momento los datos que ya tuviera cargados siguen
     * siendo válidos. Un rechazo duro además rompería la edición de las sedes
     * que hoy ya tienen estos campos poblados.
     *
     * Se compara por CÓDIGO de rol y no por capacidad porque `SUBGESTOR` y
     * `TRANSPORTER` comparten exactamente los mismos flags -- ver
     * {@see Organization::activeBusinessRoleCodes()}.
     *
     * La organización puede tener VARIOS roles (relación N:N): basta con que
     * tenga AL MENOS UNO de los que habilitan el grupo.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function stripFieldsNotApplicableToOrganization(array $data, ?int $organizationId): array
    {
        $roles = $organizationId === null
            ? []
            : (Organization::query()->find($organizationId)?->activeBusinessRoleCodes() ?? []);

        if (! in_array('GESTOR', $roles, true)) {
            unset($data['environmental_license'], $data['license_expiration_date']);
        }

        if (! in_array('GESTOR', $roles, true) && ! in_array('SUBGESTOR', $roles, true)) {
            unset($data['operational_capacity_kg'], $data['operational_capacity_liters'], $data['operational_capacity_m3']);
        }

        return $data;
    }

    /**
     * `organization_id` NO editable tras creación -- mismo criterio que
     * `tax_id`/`tax_id_type` de Organización: se descarta explícitamente de
     * los datos validados si viene en el payload, nunca falla por su
     * presencia.
     */
    public function update(Request $request, Branch $branch)
    {
        Gate::authorize('update', $branch);
        $actor = $request->user();

        $rules = $this->validationRules($branch->organization_id, $branch->id, sometimes: true);
        // `is_primary` solo existe en update() (al crear lo decide
        // `BranchPrimaryService`) y no es Fillable: se aplica aparte, abajo.
        $rules['is_primary'] = ['sometimes', 'boolean'];
        $data = $request->validate($rules);
        $wantsPrimary = $data['is_primary'] ?? null;
        unset($data['organization_id'], $data['is_primary']);

        // La principal no se desmarca directamente: se marca otra (decisión
        // del usuario, 2026-11-02).
        if ($wantsPrimary === false && $branch->is_primary) {
            throw ValidationException::withMessages([
                'is_primary' => ['La sucursal principal no se puede desmarcar. Marca otra sucursal como principal.'],
            ]);
        }
        $data = $this->stripFieldsNotApplicableToOrganization($data, $branch->organization_id);

        $geography = [
            'country_id' => array_key_exists('country_id', $data) ? $data['country_id'] : $branch->country_id,
            'department_id' => array_key_exists('department_id', $data) ? $data['department_id'] : $branch->department_id,
            'municipality_id' => array_key_exists('municipality_id', $data) ? $data['municipality_id'] : $branch->municipality_id,
            'locality_id' => array_key_exists('locality_id', $data) ? $data['locality_id'] : $branch->locality_id,
        ];
        $this->assertGeographyChainIsCoherent($geography);

        // Mismo criterio que el resto de la dirección: solo si la edición toca
        // el municipio o la localidad.
        if (array_key_exists('municipality_id', $data) || array_key_exists('locality_id', $data)) {
            $this->assertLocalityWhenRequired($geography['municipality_id'], $geography['locality_id']);
        }

        // `status` ya no se acepta del cliente (fuera de `validationRules()`):
        // la sede tiene un solo control visible, `is_active`, y `status` se
        // deriva de él -- decisión del usuario, 2026-11-02, con UX-12 abierto.
        // La columna queda reservada para una regla de negocio futura
        // (p. ej. una suspensión con efecto operativo real).
        if (array_key_exists('is_active', $data)) {
            $data['status'] = $data['is_active'] ? 'ACTIVE' : 'INACTIVE';
        }

        $wasActive = $branch->is_active;

        // Una sola transacción: si `setPrimary()` rechaza (sede inactiva en el
        // mismo payload), tampoco se guarda el resto de la edición.
        $locationReset = false;
        $wasConfirmed = $branch->location_status === Branch::LOCATION_CONFIRMED;

        DB::transaction(function () use ($branch, $data, $actor, $wasActive, $wantsPrimary, &$locationReset) {
            $signature = $branch->addressSignature();
            $branch->fill($data);
            $branch->updated_by = $actor->id;

            // Spec 012b (FR-004, US1-4): cambió la dirección -> la ubicación
            // vuelve a "por confirmar" y se pide una sugerencia nueva.
            // Revisión 2026-11-10: se compara la firma de la consulta al
            // buscador, no `isDirty()` de columnas; la localidad sola no cuenta.
            $locationReset = $branch->addressSignature() !== $signature;
            $branch->save();

            if ($locationReset) {
                app(BranchGeolocationService::class)->resetForAddressChange($branch);
                BranchGeolocationService::dispatchSuggestion($branch);
            }

            if ($wasActive && ! $branch->is_active) {
                BranchPrimaryService::reassignAfterDeactivation($branch);
            } elseif (! $wasActive && $branch->is_active) {
                BranchPrimaryService::assignIfMissing($branch);
            }

            if ($wantsPrimary === true) {
                BranchPrimaryService::setPrimary($branch);
            }
        });

        // Spec 012b (T072, revisión 2026-11-10): la sede dejó de estar
        // CONFIRMED, así que los km CALCULATED de sus recorridos activos se
        // invalidan igual que al confirmar (aviso BRANCH_LOCATION_CHANGED a
        // las demás organizaciones). Lo cobra la organización del actor.
        if ($locationReset && $wasConfirmed) {
            app(BranchGeolocationService::class)->recalculateRoutesUsing($branch->fresh(), $actor);
        }

        $this->logSecurityEvent(
            $request, 'BRANCH_UPDATED', 'SUCCESS',
            "Sucursal '{$branch->name}' modificada.", $actor,
            ['branch_id' => $branch->id, 'organization_id' => $branch->organization_id],
        );

        return response()->json([
            'branch' => self::withLocation($branch->fresh(['organization:id,legal_name', 'branchType'])),
            'location_reset' => $locationReset,
        ]);
    }

    /**
     * `update` autoriza el acceso a ESTA sede; `branches.activate` es el
     * permiso ESPECÍFICO que gobierna la acción (no basta con
     * `branches.update` en exclusiva, mismo criterio granular ya usado en
     * `users.activate`/`users.deactivate`).
     */
    public function activate(Request $request, Branch $branch)
    {
        Gate::authorize('update', $branch);
        abort_unless($request->user()->hasPermission('branches.activate'), 403, 'No tiene permiso para activar sucursales.');

        DB::transaction(function () use ($request, $branch) {
            $branch->forceFill(['status' => 'ACTIVE', 'is_active' => true, 'updated_by' => $request->user()->id])->save();
            BranchPrimaryService::assignIfMissing($branch);
        });

        $this->logSecurityEvent(
            $request, 'BRANCH_ACTIVATED', 'SUCCESS',
            "Sucursal '{$branch->name}' activada.", $request->user(),
            ['branch_id' => $branch->id, 'organization_id' => $branch->organization_id],
        );

        return response()->json(['branch' => $branch->fresh()]);
    }

    public function deactivate(Request $request, Branch $branch)
    {
        Gate::authorize('update', $branch);
        abort_unless($request->user()->hasPermission('branches.deactivate'), 403, 'No tiene permiso para inactivar sucursales.');

        DB::transaction(function () use ($request, $branch) {
            $branch->forceFill(['status' => 'INACTIVE', 'is_active' => false, 'updated_by' => $request->user()->id])->save();
            BranchPrimaryService::reassignAfterDeactivation($branch);
        });

        $this->logSecurityEvent(
            $request, 'BRANCH_DEACTIVATED', 'SUCCESS',
            "Sucursal '{$branch->name}' inactivada.", $request->user(),
            ['branch_id' => $branch->id, 'organization_id' => $branch->organization_id],
        );

        return response()->json(['branch' => $branch->fresh()]);
    }

    /**
     * Marca ESTA sede como la principal de su organización y desmarca la
     * anterior (regla nueva, decisión del usuario 2026-11-02 -- ver
     * `BranchPrimaryService`). Mismo permiso que editar la sede: no se
     * crea un permiso nuevo para una propiedad de la propia sede.
     */
    public function setPrimary(Request $request, Branch $branch)
    {
        Gate::authorize('update', $branch);

        BranchPrimaryService::setPrimary($branch);

        $this->logSecurityEvent(
            $request, 'BRANCH_SET_PRIMARY', 'SUCCESS',
            "Sucursal '{$branch->name}' marcada como principal.", $request->user(),
            ['branch_id' => $branch->id, 'organization_id' => $branch->organization_id],
        );

        return response()->json(['branch' => $branch->fresh()]);
    }

    /**
     * Tab "Usuarios" -- mismo shape que
     * `OrganizationController::users()`/`UserManagementController::index()`.
     */
    public function users(Request $request, Branch $branch)
    {
        Gate::authorize('view', $branch);

        $users = User::query()
            ->where('branch_id', $branch->id)
            ->with(['person', 'status', 'roles'])
            ->paginate($request->integer('per_page', 15));

        return response()->json($users);
    }

    /**
     * Tab "Contactos" -- mismo shape que `OrganizationController::contacts()`.
     */
    public function contacts(Request $request, Branch $branch)
    {
        Gate::authorize('view', $branch);

        $contacts = $branch->contacts()->with('user:id,person_id')->paginate($request->integer('per_page', 15));

        $contacts->getCollection()->transform(function (Person $person) {
            $data = $person->toArray();
            $data['has_user_account'] = $person->user !== null;
            $data['organization_contact_id'] = $person->pivot->id;
            $data['organization_id'] = $person->pivot->organization_id;
            $data['position_title'] = $person->pivot->position_title;
            $data['relationship_type'] = $person->pivot->relationship_type;
            $data['is_primary'] = $person->pivot->is_primary;
            unset($data['user'], $data['pivot']);

            return $data;
        });

        return response()->json($contacts);
    }

    /**
     * Tab "Actividad" -- mismo patrón que
     * `OrganizationController::activity()`/`RoleController::activity()`:
     * exige `audit.read` Y que la sede sea accesible por el actor.
     */
    public function activity(Request $request, Branch $branch)
    {
        abort_unless($request->user()->hasPermission('audit.read'), 403, 'No tiene permiso para consultar la auditoría de sucursales.');
        abort_unless($branch->isAccessibleBy($request->user()), 403, 'No tiene acceso a esta sucursal.');

        $logs = SecurityLog::query()
            ->whereIn('event_type', self::BRANCH_EVENTS)
            ->where('metadata->branch_id', $branch->id)
            ->with('user:id,username')
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->paginate($request->integer('per_page', 15));

        $logs->getCollection()->transform(fn ($log) => [
            'event_type' => $log->event_type,
            'description' => $log->description,
            'actor' => $log->user,
            'created_at' => $log->occurred_at,
        ]);

        return response()->json($logs);
    }

    /**
     * KPIs del listado: activas/inactivas por `is_active` + total, con la
     * MISMA visibilidad/scoping que `index()` -- si es tenant admin, los KPIs
     * son solo de su organización. Se cuenta por `is_active` y no por
     * `status` porque es el único control visible de la sede (ver `update()`).
     */
    private function statusKpis(User $actor): array
    {
        $base = Branch::query()->when(
            ! $actor->isPlatformStaff(),
            fn ($query) => $query->where('organization_id', $actor->tenant_organization_id),
        );

        return [
            'total' => (clone $base)->count(),
            'active' => (clone $base)->where('is_active', true)->count(),
            'inactive' => (clone $base)->where('is_active', false)->count(),
        ];
    }

    /**
     * `organization_id` se maneja aparte (`store()`/`update()`, distinto
     * criterio de required/forzado según platform staff vs. tenant admin) --
     * este set cubre el resto del formulario. `code` es OPCIONAL
     * (esquema-bd: `branches.code VARCHAR(50) NULL`) y único COMPUESTO con
     * `organization_id` cuando se provee (esquema-bd: índice único parcial
     * `(organization_id, code) WHERE deleted_at IS NULL`), excluyendo
     * soft-deletes desde el inicio (mismo criterio ya aplicado en
     * `OrganizationController` para `tax_id`). Postgres no colisiona
     * múltiples `NULL` en un índice único, así que varias sedes sin `code`
     * en la misma organización coexisten sin conflicto.
     */
    private function validationRules(?int $organizationId, ?int $ignoreBranchId = null, bool $sometimes = false): array
    {
        $required = $sometimes ? 'sometimes' : 'required';
        // Dirección completa OBLIGATORIA al crear y al editar (decisión del
        // usuario, 2026-11-02): se usará en certificados, manifiestos y en la
        // programación de servicios. Al editar, un campo AUSENTE conserva su
        // valor (ediciones parciales de sedes viejas incompletas, p. ej. solo
        // el nombre por la API), pero si viene no puede venir vacío -- y el
        // formulario de edición siempre lo envía. La localidad se exige aparte
        // (`assertLocalityWhenRequired()`), solo si el municipio tiene.
        $address = $sometimes ? ['sometimes', 'required'] : ['required'];

        return [
            'branch_type_id' => [$required, 'integer', 'exists:branch_types,id'],
            'code' => [
                'sometimes', 'nullable', 'string', 'max:50',
                Rule::unique('branches', 'code')
                    ->where(fn ($query) => $query->where('organization_id', $organizationId))
                    ->whereNull('deleted_at')
                    ->ignore($ignoreBranchId),
            ],
            'name' => [$required, 'string', 'max:255'],
            'country_id' => [...$address, 'integer', 'exists:countries,id'],
            'department_id' => [...$address, 'integer', 'exists:departments,id'],
            'municipality_id' => [...$address, 'integer', 'exists:municipalities,id'],
            'locality_id' => ['sometimes', 'nullable', 'integer', 'exists:localities,id'],
            'address' => [...$address, 'string'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:50'],
            'email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'environmental_license' => ['sometimes', 'nullable', 'string', 'max:255'],
            'license_expiration_date' => ['sometimes', 'nullable', 'date'],
            'operational_capacity_kg' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'operational_capacity_liters' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'operational_capacity_m3' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'observations' => ['sometimes', 'nullable', 'string'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * Coherencia de la cadena geográfica (país->departamento->municipio->
     * localidad) -- `exists:*,id` por sí solo no puede expresar que un
     * departamento pertenezca al país dado, ni que un municipio pertenezca
     * al departamento dado, etc. Cada eslabón solo se valida si AMBOS
     * extremos vienen presentes (no obliga a completar toda la cadena).
     */
    /**
     * Localidad obligatoria SOLO si el municipio tiene localidades activas
     * (hoy solo Bogotá, esquema-bd: `localities`) -- dato, no una lista fija
     * de municipios. Mismo criterio que ya aplicaba el formulario de creación.
     */
    private function assertLocalityWhenRequired(?int $municipalityId, ?int $localityId): void
    {
        if ($municipalityId === null || $localityId !== null) {
            return;
        }

        $hasLocalities = Locality::query()
            ->where('municipality_id', $municipalityId)
            ->where('is_active', true)
            ->exists();

        if ($hasLocalities) {
            throw ValidationException::withMessages([
                'locality_id' => ['El campo localidad es obligatorio para el municipio seleccionado.'],
            ]);
        }
    }

    private function assertGeographyChainIsCoherent(array $data): void
    {
        if (! empty($data['department_id']) && ! empty($data['country_id'])) {
            $department = Department::query()->find($data['department_id']);
            if ($department && (int) $department->country_id !== (int) $data['country_id']) {
                throw ValidationException::withMessages([
                    'department_id' => ['El departamento indicado no pertenece al país seleccionado.'],
                ]);
            }
        }

        if (! empty($data['municipality_id']) && ! empty($data['department_id'])) {
            $municipality = Municipality::query()->find($data['municipality_id']);
            if ($municipality && (int) $municipality->department_id !== (int) $data['department_id']) {
                throw ValidationException::withMessages([
                    'municipality_id' => ['El municipio indicado no pertenece al departamento seleccionado.'],
                ]);
            }
        }

        if (! empty($data['locality_id']) && ! empty($data['municipality_id'])) {
            $locality = Locality::query()->find($data['locality_id']);
            if ($locality && (int) $locality->municipality_id !== (int) $data['municipality_id']) {
                throw ValidationException::withMessages([
                    'locality_id' => ['La localidad indicada no pertenece al municipio seleccionado.'],
                ]);
            }
        }
    }
}
