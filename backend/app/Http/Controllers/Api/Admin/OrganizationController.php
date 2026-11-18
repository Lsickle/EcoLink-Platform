<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\InvitationRequestController;
use App\Http\Controllers\Concerns\LogsSecurityEvents;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\BusinessRole;
use App\Models\Organization;
use App\Models\OrganizationBusinessRole;
use App\Models\OrganizationContact;
use App\Models\OrganizationStatus;
use App\Models\Person;
use App\Models\SecurityLog;
use App\Models\TransportSchedule;
use App\Models\User;
use App\Policies\CollectionRoutePolicy;
use App\Policies\TransportSchedulePolicy;
use App\Services\UnloadTolerance;
use App\Services\LinkedGeneratorOrganizationPresenter;
use App\Services\TaxIdNormalizer;
use Database\Seeders\PlatformOrganizationSeeder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * CRUD de Organizaciones vs. Figma -- pantalla EXCLUSIVA de platform staff
 * (mismo criterio que {@see InvitationRequestController}:
 * `$request->user()->isPlatformStaff()`, `abort_unless(...)`, SIN Policy de
 * modelo). Un admin de una organización cliente no gestiona el listado de
 * organizaciones -- solo el staff de la organización plataforma (EcoLink,
 * `organizations.is_platform_tenant=true`, D-CER-04).
 *
 * EXCEPCIÓN (pedido explícito del usuario, 2026-08-11): `show()` y
 * `users()` YA NO son exclusivos de platform staff -- un Subgestor/Gestor
 * con relación ACTIVA hacia un Generador (`User::
 * hasActiveGeneratorRelationshipWith()`) también puede consultarlos, con un
 * payload reducido en `show()` (ver `LinkedGeneratorOrganizationPresenter::present()`
 * más abajo). El resto de los métodos de esta clase siguen exclusivos de
 * platform staff sin cambios.
 *
 * "Tipo de Organización" (Figma) = `business_roles` YA CONSTRUIDO
 * (`BusinessRole`/`organization_business_roles`/`OrganizationBusinessRole`
 * -- SIN SoftDeletes, revocación solo vía `is_active=false`, ver AVISO en
 * `OrganizationBusinessRole`). `assignBusinessRole()`/`revokeBusinessRole()`
 * calcan EXACTAMENTE el patrón `PermissionController::assignToRole()`/
 * `revokeFromRole()`.
 *
 * `Zona Horaria`/`Moneda`/`Tipo de Identificación`/`Tamaño Empresarial`/
 * `Nivel de Riesgo` son listas de validación FIJAS, SIN tabla en BD --
 * validadas con `Rule::in([...])` contra arrays fijos en este controller,
 * no catálogos nuevos.
 *
 * GAP de esquema, declarado explícitamente (no reinterpretado en silencio):
 * `organizations.tax_id` NO tiene ninguna restricción UNIQUE a nivel de base
 * de datos hoy -- ni simple ni compuesta con `tax_id_type` (confirmado
 * leyendo la migración `create_organizations_table` y el docblock de
 * {@see PlatformOrganizationSeeder}, que documenta el
 * mismo hueco). RN-002/T-04 documentan la intención de unicidad compuesta
 * `(tax_id, tax_id_type)`, pero solo como regla de negocio, nunca aplicada
 * como constraint real. `store()`/`update()` validan esa unicidad SOLO a
 * nivel de aplicación (`Rule::unique('organizations', 'tax_id')->where(...)`
 * acotado por `tax_id_type`) -- queda una ventana de condición de carrera
 * entre dos requests concurrentes que el código de aplicación no puede
 * cerrar sin una migración que agregue el índice único compuesto real
 * (fuera de alcance de este lote, señalado en el resumen entregado).
 *
 * GAP de negocio, declarado explícitamente: `organizations.risk_level` tuvo
 * `DEFAULT 'BAJO'` (mayúscula) en la migración original, pero el resto del
 * sistema (`RoleController::riskLevel()`) usa `bajo/medio/alto/critico` en
 * minúscula para el mismo concepto. `store()`/`update()` normalizan
 * explícitamente a minúscula. Desde 2026-11-02 el campo es OPCIONAL y el
 * DEFAULT de la columna es NULL (migración
 * `2026_11_02_000003_make_organizations_risk_level_default_null`); las filas
 * viejas que ya tienen 'BAJO' en mayúscula siguen así -- el frontend las
 * normaliza al mostrarlas.
 */
class OrganizationController extends Controller
{
    use LogsSecurityEvents;

    private const TAX_ID_TYPES = ['NIT', 'CC', 'CE', 'Pasaporte', 'Tax ID'];

    private const COMPANY_SIZES = ['Micro', 'Pequeña', 'Mediana', 'Grande'];

    private const RISK_LEVELS = ['bajo', 'medio', 'alto', 'critico'];

    private const TIMEZONES = ['America/Bogota', 'America/Mexico_City', 'America/New_York', 'UTC'];

    private const CURRENCIES = ['COP', 'USD', 'EUR'];

    // Nombre heredado ("...BUSINESS_ROLE...") -- en realidad es la lista de
    // TODOS los tipos de evento que aparecen en el tab "Actividad" de una
    // organización (activity()), no solo los de business_roles. Se agregan
    // aquí SIDEBAR_MODULE_ENABLED/SIDEBAR_MODULE_DISABLED (2026-09-28,
    // SidebarModuleController) siguiendo el mismo mecanismo, sin renombrar
    // la constante para no ensanchar el diff de este lote.
    private const BUSINESS_ROLE_EVENTS = ['ORGANIZATION_CREATED', 'ORGANIZATION_UPDATED', 'ORGANIZATION_ACTIVATED', 'ORGANIZATION_DEACTIVATED', 'BUSINESS_ROLE_ASSIGNED', 'BUSINESS_ROLE_REVOKED', 'BUSINESS_ROLE_PRIMARY_CHANGED', 'SIDEBAR_MODULE_ENABLED', 'SIDEBAR_MODULE_DISABLED'];

    /**
     * Filtros: `search` (ILIKE legal_name/trade_name/tax_id), `status`
     * (código de organization_statuses), `business_role` (código, vía
     * `whereHas` referenciando la columna del pivote ya unida -- NUNCA
     * `wherePivot()` dentro de `whereHas()`, ver AVISO ya documentado en
     * `RoleController::index()`/`PermissionController` sobre por qué
     * `wherePivot()` no existe ahí), `department`/`municipality` (vía
     * sedes activas), `sort`/`direction` con whitelist. `primary_branch`
     * se resuelve sin N+1 vía `Organization::primaryBranch()` (`hasOne`
     * `ofMany`), eager-cargada una sola vez para toda la página.
     */
    public function index(Request $request)
    {
        abort_unless($request->user()->isPlatformStaff(), 403, 'Solo el staff de la plataforma puede gestionar organizaciones.');

        // Tope de longitud (hallazgo J, especialista-seguridad, 2026-11-03).
        // Spec 017 (T029, aclaración 4): `active` (booleano) combinable con `status`.
        $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'active' => ['sometimes', 'boolean'],
            // Hallazgo #5 (revisión T033): `status[]=x` daba 500.
            'status' => ['sometimes', 'nullable', 'string', 'max:30'],
        ]);

        $search = $request->input('search');
        $status = $request->input('status');
        $businessRole = $request->input('business_role');
        $department = $request->input('department');
        $municipality = $request->input('municipality');

        $sortableColumns = ['legal_name', 'tax_id', 'created_at', 'is_active'];
        $sort = in_array($request->input('sort'), $sortableColumns, true) ? $request->input('sort') : 'legal_name';
        $direction = strtolower((string) $request->input('direction')) === 'desc' ? 'desc' : 'asc';

        $organizations = Organization::query()
            ->with([
                'status',
                'businessRoles' => fn ($query) => $query->wherePivot('is_active', true),
                'primaryBranch.municipality',
                'primaryBranch.department',
            ])
            // Mismos 3 conteos que `show()`, en la MISMA consulta (subselects,
            // sin N+1): sin ellos las columnas Sucursales/Contactos/Usuarios
            // del listado salían siempre vacías.
            ->withCount($this->summaryCounts())
            ->when($search, function ($query) use ($search) {
                $query->where(function ($query) use ($search) {
                    $query->where('legal_name', 'ILIKE', "%{$search}%")
                        ->orWhere('trade_name', 'ILIKE', "%{$search}%")
                        ->orWhere('tax_id', 'ILIKE', "%{$search}%")
                        // `900.123.456-8` encuentra `900123456` (spec
                        // 002-normalizacion-nit).
                        ->when(TaxIdNormalizer::searchKey($search), fn ($query, $taxIdKey) => $query->orWhere('tax_id', 'ILIKE', "%{$taxIdKey}%"));
                });
            })
            ->when($status, fn ($query) => $query->withStatusCode($status))
            ->when($request->has('active'), fn ($query) => $query->where('is_active', $request->boolean('active')))
            ->when(
                $businessRole,
                fn ($query) => $query->whereHas(
                    'businessRoles',
                    fn ($query) => $query->where('code', $businessRole)->where('organization_business_roles.is_active', true),
                ),
            )
            ->when(
                $department,
                fn ($query) => $query->whereHas('branches', fn ($query) => $query->where('is_active', true)->where('department_id', $department)),
            )
            ->when(
                $municipality,
                fn ($query) => $query->whereHas('branches', fn ($query) => $query->where('is_active', true)->where('municipality_id', $municipality)),
            )
            ->orderBy($sort, $direction)
            ->paginate($request->integer('per_page', 15));

        $organizations->getCollection()->transform(fn (Organization $organization) => $this->transformOrganization($organization));

        return response()->json([
            ...$organizations->toArray(),
            'kpis' => $this->statusKpis(),
        ]);
    }

    /**
     * Pedido explícito del usuario, 2026-08-11: un Subgestor/Gestor con
     * relación ACTIVA hacia este Generador puede consultarlo, pero SOLO un
     * subconjunto acotado de campos -- `LinkedGeneratorOrganizationPresenter::present()`
     * más abajo, deliberadamente SIN `billing_email`/`support_email`/
     * `risk_level`/`storage_quota_gb`/`storage_used_gb`/`economic_activity_*`/
     * `environmental_*`/`contract_expiration_date`/`customer_since`/
     * `company_size`/`employee_count`/`observations`/`created_by`/
     * `updated_by` -- son datos internos de EcoLink, no de la relación
     * comercial entre las dos empresas. El staff de plataforma sigue
     * recibiendo el detalle completo, sin cambios.
     */
    public function show(Request $request, Organization $organization, LinkedGeneratorOrganizationPresenter $linkedGeneratorPresenter)
    {
        $actor = $request->user();

        if (! $actor->isPlatformStaff()) {
            abort_unless($actor->hasActiveGeneratorRelationshipWith($organization->id), 403, 'No tiene acceso a esta organización.');

            return response()->json(['organization' => $linkedGeneratorPresenter->present($organization)]);
        }

        $organization->load([
            'status',
            'businessRoles' => fn ($query) => $query->wherePivot('is_active', true),
            'createdBy:id,username',
            'primaryBranch.municipality',
            'primaryBranch.department',
        ]);

        $organization->loadCount([
            ...$this->summaryCounts(),
            // Los dos conteos que faltaban para saber si el alta de un Gestor
            // DE REFERENCIA quedó completa: sin tratamiento no hay qué
            // asignarle a un residuo, y sin Subgestor vinculado no hay quién
            // registre la evaluación por delegación. La UI los usa para el
            // checklist del detalle; antes esa alta a medias solo se descubría
            // por un selector vacío del otro lado.
            'branchTreatments' => fn ($query) => $query->where('is_active', true),
            'linkedSubgestorRelationships' => fn ($query) => $query->where('is_active', true),
        ]);

        // `createdBy` eager-cargada arriba -- $organization->toArray()
        // (dentro de transformOrganization()) ya sobreescribe la columna
        // cruda `created_by` (FK entera) con el objeto `{id, username}`,
        // porque `relationsToArray()` se mezcla DESPUÉS de
        // `attributesToArray()` en `Model::toArray()`.
        $data = $this->transformOrganization($organization);
        $data['branches_count'] = $organization->branches_count;
        $data['contacts_count'] = $organization->contacts_count;
        $data['users_count'] = $organization->users_count;
        $data['branch_treatments_count'] = $organization->branch_treatments_count;
        $data['linked_subgestores_count'] = $organization->linked_subgestor_relationships_count;

        return response()->json(['organization' => $data]);
    }

    public function store(Request $request)
    {
        abort_unless($request->user()->isPlatformStaff(), 403, 'Solo el staff de la plataforma puede gestionar organizaciones.');

        // RN-002 compara números, no formatos (spec 002-normalizacion-nit):
        // la identificación se normaliza ANTES de validar, así la regla de
        // unicidad de abajo ve `900123456` aunque se haya escrito
        // `900.123.456-8`. Un valor inválido se deja tal cual para que la
        // regla `tax_id` lo rechace con su mensaje.
        if (is_string($request->input('tax_id')) && is_string($request->input('tax_id_type'))) {
            $normalizedTaxId = TaxIdNormalizer::normalize($request->input('tax_id_type'), $request->input('tax_id'));

            if ($normalizedTaxId !== null) {
                $request->merge(['tax_id' => $normalizedTaxId]);
            }
        }

        $rules = $this->validationRules($request);
        // RN-003: "toda organización debe pertenecer a una categoría
        // previamente definida" -- obligatorio AL CREAR (decisión del usuario,
        // 2026-11-02). En `update()` sigue opcional: los tipos se gestionan
        // aparte en el detalle (assign/revoke).
        $rules['business_role_ids'] = ['required', 'array', 'min:1'];
        $data = $request->validate($rules);

        // Nivel de riesgo OPCIONAL (decisión del usuario, 2026-11-02): no tiene
        // regla de negocio asociada, así que sin valor queda NULL -- ya no
        // 'bajo' implícito. Se fija explícitamente (también el NULL) para no
        // depender del DEFAULT de la columna; normalizado a minúscula, mismo
        // criterio que `update()` (ver GAP en el docblock de clase).
        $data['risk_level'] = isset($data['risk_level']) ? strtolower($data['risk_level']) : null;
        // Una organización SIEMPRE nace activa (decisión del usuario,
        // 2026-11-02): el formulario dejó de mostrar el checkbox, redundante
        // con el select de Estado -- mismo criterio que `BranchController::store()`.
        // Se sigue editando desde el detalle (activate/deactivate).
        $data['is_active'] = true;
        // Mismo DEFAULT que la columna real (migración) y que el mock de
        // Figma (toggle "Campos Personalizados" encendido por defecto).
        $data['custom_fields_enabled'] = $data['custom_fields_enabled'] ?? true;

        $businessRoleIds = $data['business_role_ids'] ?? [];
        unset($data['business_role_ids']);

        // `null` (o ausente) = dejar el DEFAULT de la columna (`true`). Solo
        // tiene efecto sobre los roles que tratan residuos; ver
        // `syncBusinessRoles()`.
        $gestorOperatesInPlatform = array_key_exists('gestor_operates_in_platform', $data)
            ? $data['gestor_operates_in_platform']
            : null;
        unset($data['gestor_operates_in_platform']);

        // Hallazgo Bajo (especialista-seguridad, 2026-07-15): `Rule::unique()`
        // arriba cierra el caso normal con un 422 legible, pero deja la
        // ventana real de carrera (dos requests concurrentes pasan la
        // validación antes de que cualquiera haga INSERT) sin capturar --
        // sin este catch, la segunda request recibiría un 500 genérico de
        // violación del índice único parcial en vez de un 422 consistente
        // con el resto de la validación de este mismo campo.
        try {
            $organization = DB::transaction(function () use ($data, $businessRoleIds, $gestorOperatesInPlatform, $request) {
                $organization = Organization::query()->create([
                    ...$data,
                    'created_by' => $request->user()->id,
                    'updated_by' => $request->user()->id,
                ]);

                $this->syncBusinessRoles($organization, $businessRoleIds, $request->user(), $gestorOperatesInPlatform);

                // Gap cerrado 2026-09-28 (pedido explícito del usuario): una
                // organización nueva nace con los 7 módulos de sidebar
                // habilitados, mismo criterio con el que el backfill dejó a
                // todas las organizaciones existentes al momento del
                // despliegue -- ver Organization::enableAllSidebarModulesByDefault().
                $organization->enableAllSidebarModulesByDefault();

                return $organization;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages([
                'tax_id' => ['Ya existe una organización con este NIT/identificación tributaria.'],
            ]);
        }

        // La marca operativo/referencia se registra en la metadata SOLO si vino
        // explícita: si no, no hubo decisión que auditar, apenas el DEFAULT.
        // Mismo dato que deja `setBusinessRoleOperatingMode()` cuando se cambia
        // después, para que las dos vías se lean igual en la Actividad.
        $this->logSecurityEvent(
            $request, 'ORGANIZATION_CREATED', 'SUCCESS',
            "Organización '{$organization->legal_name}' creada.", $request->user(),
            $gestorOperatesInPlatform === null
                ? ['organization_id' => $organization->id]
                : ['organization_id' => $organization->id, 'operates_in_platform' => (bool) $gestorOperatesInPlatform],
        );

        $organization->load(['status', 'businessRoles' => fn ($query) => $query->wherePivot('is_active', true)]);

        return response()->json(['organization' => $this->transformOrganization($organization)], 201);
    }

    /**
     * Mismas reglas que `store()` MENOS `tax_id`/`tax_id_type` -- no
     * editables tras creación. Al no estar en `$rules`, `validate()` las
     * ignora en silencio si vienen en el payload (nunca falla por su
     * presencia, nunca las persiste).
     */
    public function update(Request $request, Organization $organization)
    {
        abort_unless($request->user()->isPlatformStaff(), 403, 'Solo el staff de la plataforma puede gestionar organizaciones.');

        $rules = $this->validationRules($request);
        // `gestor_operates_in_platform` sale junto a `tax_id`/`tax_id_type`, y
        // por la misma mecánica: al no estar en `$rules`, `validate()` lo
        // ignora en silencio si viene en el payload. Cambiar la marca sobre una
        // organización ya existente es exclusivo de
        // `setBusinessRoleOperatingMode()` -- si se aceptara aquí, el cambio
        // pasaría sin su evento de auditoría dedicado.
        unset($rules['tax_id'], $rules['tax_id_type'], $rules['gestor_operates_in_platform']);
        // `email` vuelve a `nullable` aquí -- la obligatoriedad es solo para
        // el ALTA (ver docblock de `validationRules()`), no se le exige
        // retroactivamente a una organización ya existente que no lo tenga.
        $rules['email'] = ['nullable', 'email', 'max:255'];
        $rules['parent_organization_id'][] = Rule::notIn([$organization->id]);

        $data = $request->validate($rules);

        // Hallazgo Medio (especialista-seguridad, 2026-07-15): la
        // autorreferencia directa ya la bloquea `Rule::notIn()` arriba,
        // pero un ciclo INDIRECTO (A es matriz de B, B es matriz de A; o
        // cadenas más largas) no estaba cubierto -- relevante porque RN-188
        // (visibilidad matriz→hijas, todavía sin implementar) recorrerá
        // esta cadena, y un ciclo la volvería infinita. Tope de 20 niveles:
        // suficiente para cualquier jerarquía real, evita que este propio
        // chequeo entre en bucle si ya existiera un ciclo previo a este fix.
        if (! empty($data['parent_organization_id'])) {
            $ancestorId = $data['parent_organization_id'];
            for ($depth = 0; $depth < 20 && $ancestorId !== null; $depth++) {
                if ($ancestorId === $organization->id) {
                    throw ValidationException::withMessages([
                        'parent_organization_id' => ['La organización matriz seleccionada crearía un ciclo de jerarquía.'],
                    ]);
                }

                $ancestorId = Organization::query()->whereKey($ancestorId)->value('parent_organization_id');
            }
        }

        if (array_key_exists('risk_level', $data) && $data['risk_level'] !== null) {
            $data['risk_level'] = strtolower($data['risk_level']);
        }

        $businessRoleIds = $data['business_role_ids'] ?? null;
        unset($data['business_role_ids']);

        DB::transaction(function () use ($organization, $data, $businessRoleIds, $request) {
            $organization->fill($data);
            $organization->updated_by = $request->user()->id;
            $organization->save();

            if ($businessRoleIds !== null) {
                $this->syncBusinessRoles($organization, $businessRoleIds, $request->user());
            }
        });

        $this->logSecurityEvent(
            $request, 'ORGANIZATION_UPDATED', 'SUCCESS',
            "Organización '{$organization->legal_name}' modificada.", $request->user(),
            ['organization_id' => $organization->id],
        );

        $organization->load(['status', 'businessRoles' => fn ($query) => $query->wherePivot('is_active', true)]);

        return response()->json(['organization' => $this->transformOrganization($organization)]);
    }

    /**
     * `is_active` es una columna booleana INDEPENDIENTE de
     * `organization_status_id` (esquema-bd: `organizations.is_active` no
     * deriva de la fila de `organization_statuses`) -- togglearla aquí no
     * cambia el estado del catálogo.
     */
    public function activate(Request $request, Organization $organization)
    {
        abort_unless($request->user()->isPlatformStaff(), 403, 'Solo el staff de la plataforma puede gestionar organizaciones.');

        $organization->forceFill(['is_active' => true, 'updated_by' => $request->user()->id])->save();

        $this->logSecurityEvent(
            $request, 'ORGANIZATION_ACTIVATED', 'SUCCESS',
            "Organización '{$organization->legal_name}' activada.", $request->user(),
            ['organization_id' => $organization->id],
        );

        return response()->json(['organization' => $organization->fresh()]);
    }

    public function deactivate(Request $request, Organization $organization)
    {
        abort_unless($request->user()->isPlatformStaff(), 403, 'Solo el staff de la plataforma puede gestionar organizaciones.');

        $organization->forceFill(['is_active' => false, 'updated_by' => $request->user()->id])->save();

        $this->logSecurityEvent(
            $request, 'ORGANIZATION_DEACTIVATED', 'SUCCESS',
            "Organización '{$organization->legal_name}' desactivada.", $request->user(),
            ['organization_id' => $organization->id],
        );

        return response()->json(['organization' => $organization->fresh()]);
    }

    /**
     * Tab "Sedes" -- solo lectura, ya gateada a platform staff arriba. Sin
     * filtro adicional (pedido explícito del plan).
     */
    /**
     * Tab "Sucursales". Acceso DUAL con shape distinto según quién pregunta,
     * mismo criterio que `show()`/`users()`:
     *   - platform staff: el registro completo de cada sede.
     *   - Subgestor/Gestor con relación ACTIVA hacia este Generador
     *     (pedido del usuario, 2026-08-14): shape OPERATIVO reducido --
     *     nombre, tipo, dirección, municipio/departamento y estado. Se dejan
     *     fuera licencia ambiental, capacidades operativas y campos de
     *     auditoría: son información interna del Generador, no de la
     *     relación comercial (mismo criterio de recorte que
     *     `LinkedGeneratorOrganizationPresenter::present()`).
     *
     * No se abre `BranchController::index()` para esto a propósito: ese
     * listado filtra por `tenant_organization_id` y dejarlo pasar
     * cross-tenant abriría la visibilidad para TODA la aplicación, no solo
     * para esta pantalla.
     */
    public function branches(Request $request, Organization $organization)
    {
        $actor = $request->user();
        $isLinkedCounterparty = ! $actor->isPlatformStaff() && $actor->hasActiveGeneratorRelationshipWith($organization->id);

        abort_unless(
            $actor->isPlatformStaff() || $isLinkedCounterparty,
            403,
            'Solo el staff de la plataforma puede gestionar organizaciones.',
        );

        $branches = $organization->branches()
            ->with(['branchType', 'municipality:id,name', 'department:id,name'])
            ->paginate($request->integer('per_page', 15));

        if ($isLinkedCounterparty) {
            $branches->getCollection()->transform(fn (Branch $branch) => [
                'id' => $branch->id,
                'name' => $branch->name,
                'code' => $branch->code,
                'branch_type' => $branch->branchType,
                'address' => $branch->address,
                'municipality' => $branch->municipality,
                'department' => $branch->department,
                'status' => $branch->status,
                'is_active' => $branch->is_active,
                'is_primary' => $branch->is_primary,
            ]);
        }

        return response()->json($branches);
    }

    /**
     * Tab "Contactos" (D-P02 / L-08). A DIFERENCIA del resto de este
     * controller, acceso DUAL -- platform staff ve los contactos de
     * CUALQUIER organización, un admin de tenant solo los de la SUYA
     * (`$actor->tenant_organization_id`). `has_user_account` se deriva de
     * `Person::user()` (HasOne) precargada con `with('user:id,person_id')`
     * -- evita una query `exists()` por fila (N+1). Expone también los
     * atributos del vínculo (`organization_contact_id`, `branch_id`,
     * `position_title`, `relationship_type`, `is_primary`) desde el pivote.
     */
    public function contacts(Request $request, Organization $organization)
    {
        $actor = $request->user();
        // Hallazgo Alto (especialista-seguridad, 2026-07-15): faltaba el
        // chequeo de permiso RBAC -- BranchController::contacts() y
        // searchContacts() sí lo tienen, este método quedaba abierto a
        // cualquier usuario autenticado del tenant sin importar sus
        // permisos asignados.
        Gate::authorize('viewAny', OrganizationContact::class);
        // Subgestor/Gestor con relación ACTIVA hacia este Generador (pedido
        // del usuario, 2026-08-14): puede VER los contactos para coordinar
        // recolecciones, con shape REDUCIDO -- ver abajo.
        $isLinkedCounterparty = ! $actor->isPlatformStaff()
            && $organization->id !== $actor->tenant_organization_id
            && $actor->hasActiveGeneratorRelationshipWith($organization->id);

        abort_unless(
            $actor->isPlatformStaff() || $organization->id === $actor->tenant_organization_id || $isLinkedCounterparty,
            403,
            'No tiene acceso a los contactos de esta organización.',
        );

        $contacts = $organization->contacts()->with('user:id,person_id')->paginate($request->integer('per_page', 15));

        if ($isLinkedCounterparty) {
            // DATOS PERSONALES DE TERCEROS: la contraparte solo recibe lo
            // necesario para contactar (nombre, cargo, correo, teléfono).
            // Se omiten deliberadamente documento de identidad, fecha de
            // nacimiento, género, dirección y cualquier otro campo de
            // `people` -- confirmado con el usuario, 2026-08-14, mismo
            // criterio de recorte que `LinkedGeneratorOrganizationPresenter::present()`.
            $contacts->getCollection()->transform(fn (Person $person) => [
                'id' => $person->id,
                'full_name' => $person->full_name,
                'position_title' => $person->pivot->position_title,
                'email' => $person->email,
                'phone' => $person->phone,
                'is_primary' => $person->pivot->is_primary,
                'link_is_active' => $person->pivot->is_active,
            ]);

            return response()->json($contacts);
        }

        $contacts->getCollection()->transform(function (Person $person) {
            $data = $person->toArray();
            $data['has_user_account'] = $person->user !== null;
            $data['organization_contact_id'] = $person->pivot->id;
            $data['branch_id'] = $person->pivot->branch_id;
            $data['position_title'] = $person->pivot->position_title;
            $data['relationship_type'] = $person->pivot->relationship_type;
            $data['is_primary'] = $person->pivot->is_primary;
            $data['start_date'] = $person->pivot->start_date;
            $data['link_is_active'] = $person->pivot->is_active;
            unset($data['user'], $data['pivot']);

            return $data;
        });

        return response()->json($contacts);
    }

    /**
     * Vincula un contacto NUEVO o EXISTENTE a la organización -- CU-003.5 /
     * D-P02. `existing_contact_id` reutiliza una `Person` ya registrada
     * (permite que la MISMA persona sea contacto de varias organizaciones a
     * la vez, cada vínculo con su propio cargo/sede); si no viene, crea una
     * `Person` nueva dentro de la misma transacción. `branch_id`, si viene,
     * DEBE pertenecer a esta organización -- se valida explícitamente
     * (rechaza con 422 si no) porque `exists:branches,id` por sí solo no
     * puede expresar esa restricción compuesta.
     */
    public function storeContact(Request $request, Organization $organization)
    {
        $actor = $request->user();
        Gate::authorize('create', OrganizationContact::class);
        abort_unless(
            $actor->isPlatformStaff() || $organization->id === $actor->tenant_organization_id,
            403,
            'No tiene acceso a los contactos de esta organización.',
        );

        $data = $request->validate([
            'existing_contact_id' => ['nullable', 'integer', 'exists:people,id'],
            'document_type' => ['required_without:existing_contact_id', 'string', 'max:20'],
            'document_number' => ['required_without:existing_contact_id', 'string', 'max:50'],
            'first_name' => ['required_without:existing_contact_id', 'string', 'max:100'],
            'last_name' => ['required_without:existing_contact_id', 'string', 'max:100'],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'position_title' => ['nullable', 'string', 'max:150'],
            'relationship_type' => ['nullable', 'string', Rule::in(['Empleado', 'Consultor', 'Externo'])],
            'is_primary' => ['sometimes', 'boolean'],
        ]);

        $this->assertBranchBelongsToOrganization($data['branch_id'] ?? null, $organization);

        // Hallazgo Crítico (especialista-seguridad, 2026-07-15): `exists:people,id`
        // solo confirma que la Person existe en TODO el sistema, no que el
        // actor tenga algún derecho sobre ella -- un admin de tenant podía
        // iterar ids secuenciales y vincular (y luego leer la PII completa
        // de) cualquier persona, incluida una vinculada exclusivamente a
        // OTRO tenant. Mismo criterio de "conocida" que ya usa
        // `searchContacts()`: solo se puede reutilizar una persona que YA
        // tiene al menos un vínculo con una organización del tenant del
        // actor (o cualquiera, si es platform staff).
        if (! empty($data['existing_contact_id']) && ! $actor->isPlatformStaff()) {
            $isKnownContact = Person::query()
                ->whereKey($data['existing_contact_id'])
                ->whereHas('organizationLinks', fn ($query) => $query->where('organization_id', $actor->tenant_organization_id))
                ->exists();

            if (! $isKnownContact) {
                throw ValidationException::withMessages([
                    'existing_contact_id' => ['La persona indicada no pertenece a su organización.'],
                ]);
            }
        }

        try {
            $organizationContact = DB::transaction(function () use ($data, $organization, $actor) {
                if (! empty($data['existing_contact_id'])) {
                    $person = Person::query()->findOrFail($data['existing_contact_id']);
                } else {
                    $person = new Person([
                        'document_type' => $data['document_type'],
                        'document_number' => $data['document_number'],
                        'first_name' => $data['first_name'],
                        'last_name' => $data['last_name'],
                        'email' => $data['email'] ?? null,
                        'phone' => $data['phone'] ?? null,
                    ]);
                    $person->created_by = $actor->id;
                    $person->updated_by = $actor->id;
                    $person->save();
                }

                // Hallazgo Medio (especialista-seguridad, 2026-07-15): los
                // índices únicos parciales de `organization_contacts` no
                // filtran por `is_active` -- revocar un vínculo y luego
                // volver a vincular a la misma persona con la misma
                // organización/sede (escenario normal de negocio: un
                // consultor que vuelve) violaba la constraint con un
                // `create()` ciego. Se reactiva la fila existente
                // (activa o inactiva) en vez de crear una nueva.
                $existingLink = OrganizationContact::query()
                    ->where('contact_id', $person->id)
                    ->where('organization_id', $organization->id)
                    ->where('branch_id', $data['branch_id'] ?? null)
                    ->first();

                $attributes = [
                    'tenant_organization_id' => $organization->id,
                    'position_title' => $data['position_title'] ?? null,
                    'relationship_type' => $data['relationship_type'] ?? null,
                    'is_primary' => $data['is_primary'] ?? false,
                    'start_date' => now()->toDateString(),
                    'is_active' => true,
                    'updated_by' => $actor->id,
                ];

                if ($existingLink) {
                    $existingLink->fill($attributes)->save();

                    return $existingLink;
                }

                return OrganizationContact::query()->create([
                    ...$attributes,
                    'contact_id' => $person->id,
                    'organization_id' => $organization->id,
                    'branch_id' => $data['branch_id'] ?? null,
                    'created_by' => $actor->id,
                ]);
            });
        } catch (UniqueConstraintViolationException) {
            // Hallazgo Medio (especialista-seguridad, 2026-07-15): ventana
            // residual de carrera (dos requests concurrentes) -- mismo
            // patrón ya establecido en OrganizationController::store().
            throw ValidationException::withMessages([
                'existing_contact_id' => ['Ya existe un vínculo activo para esta persona, organización y sucursal.'],
            ]);
        }

        $this->logSecurityEvent(
            $request, 'CONTACT_LINKED', 'SUCCESS',
            "Contacto vinculado a la organización '{$organization->legal_name}'.", $actor,
            ['organization_id' => $organization->id, 'contact_id' => $organizationContact->contact_id, 'organization_contact_id' => $organizationContact->id, 'branch_id' => $organizationContact->branch_id],
        );

        return response()->json(['organization_contact' => $organizationContact], 201);
    }

    /**
     * Edita SOLO campos del vínculo (`branch_id`/`position_title`/
     * `relationship_type`/`is_primary`), NUNCA datos de `Person` -- esos se
     * editan en su propio CRUD (fuera de alcance de este lote).
     */
    public function updateContact(Request $request, Organization $organization, OrganizationContact $organizationContact)
    {
        Gate::authorize('update', $organizationContact);

        if ($organizationContact->organization_id !== $organization->id) {
            throw ValidationException::withMessages([
                'organization_contact' => ['El vínculo indicado no pertenece a esta organización.'],
            ]);
        }

        $data = $request->validate([
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'position_title' => ['nullable', 'string', 'max:150'],
            'relationship_type' => ['nullable', 'string', Rule::in(['Empleado', 'Consultor', 'Externo'])],
            'is_primary' => ['sometimes', 'boolean'],
        ]);

        if (array_key_exists('branch_id', $data)) {
            $this->assertBranchBelongsToOrganization($data['branch_id'], $organization);
        }

        $organizationContact->fill($data);
        $organizationContact->updated_by = $request->user()->id;
        $organizationContact->save();

        $this->logSecurityEvent(
            $request, 'CONTACT_LINK_UPDATED', 'SUCCESS',
            "Vínculo de contacto modificado en la organización '{$organization->legal_name}'.", $request->user(),
            ['organization_id' => $organization->id, 'contact_id' => $organizationContact->contact_id, 'organization_contact_id' => $organizationContact->id, 'branch_id' => $organizationContact->branch_id],
        );

        return response()->json(['organization_contact' => $organizationContact->fresh()]);
    }

    /**
     * Revoca el vínculo (`is_active=false`) -- NUNCA borra la fila
     * `organization_contacts` ni la `Person` ni la organización. Idempotente
     * (revocar un vínculo ya inactivo sigue siendo éxito).
     */
    public function revokeContact(Request $request, Organization $organization, OrganizationContact $organizationContact)
    {
        Gate::authorize('update', $organizationContact);

        if ($organizationContact->organization_id !== $organization->id) {
            throw ValidationException::withMessages([
                'organization_contact' => ['El vínculo indicado no pertenece a esta organización.'],
            ]);
        }

        $organizationContact->forceFill(['is_active' => false, 'updated_by' => $request->user()->id])->save();

        $this->logSecurityEvent(
            $request, 'CONTACT_UNLINKED', 'SUCCESS',
            "Vínculo de contacto revocado en la organización '{$organization->legal_name}'.", $request->user(),
            ['organization_id' => $organization->id, 'contact_id' => $organizationContact->contact_id, 'organization_contact_id' => $organizationContact->id, 'branch_id' => $organizationContact->branch_id],
        );

        return response()->json(['organization_contact' => $organizationContact->fresh()]);
    }

    /**
     * Selector "Contacto Existente" del formulario de vinculación
     * (`existing_contact_id`). Acotado a personas que YA tienen al menos un
     * vínculo `organization_contacts` con una organización accesible por el
     * actor (si no es platform staff) -- evita que un admin de tenant
     * descubra PII de personas sin ninguna relación con su organización. Sin
     * acotar si es platform staff.
     *
     * Incluye `position_title`, el cargo (texto libre) que la persona tiene
     * en su vínculo `organization_contacts` -- necesario para que
     * consumidores como el alta de Conductores (Programación/Dispatch)
     * puedan distinguir el cargo de cada contacto. Una misma `Person` puede
     * tener varios vínculos (N:N, distintas organizaciones/sedes, cada uno
     * con su propio `position_title`), así que el valor mostrado es
     * SIEMPRE el del vínculo específico resuelto así:
     * - Actor NO platform staff, sin `transport_schedule_id`: el vínculo con
     *   la organización del actor (única organización visible para él).
     * - Con `transport_schedule_id` (ver abajo): el vínculo con la
     *   organización Generadora resuelta, para CUALQUIER actor (incluido
     *   platform staff).
     * - Platform staff sin `transport_schedule_id` (sin organización de
     *   referencia): el vínculo activo más reciente entre todas las
     *   organizaciones de la persona (`is_active` desc, `is_primary` desc,
     *   `created_at` desc) -- criterio razonable sin sobre-ingeniería, ya
     *   soportado por el modelo.
     *
     * `transport_schedule_id` (opcional, Manifiesto de Cargue/CU de
     * transporte): permite que el actor del Gestor/Transportador
     * (`transport_schedules.organization_id`, quien programó el transporte)
     * busque contactos de la organización GENERADORA real de esa
     * programación -- caso de uso real de `generator_signer_person_id` al
     * crear un manifiesto, donde Gestor != Generador y el actor NUNCA
     * pertenece al tenant del Generador. Deliberadamente ACOTADO a esta
     * única relación (no es un endpoint genérico de "buscar contactos de
     * cualquier organización", eso sería una superficie de IDOR mucho más
     * amplia):
     * 1. Se valida que el actor pueda OPERAR esa programación --
     *    {@see TransportSchedulePolicy::view()} (platform
     *    staff O dueño de `transport_schedules.organization_id`, el Gestor
     *    que la programó, Y con permiso `transport_schedules.read` --
     *    hallazgo Media de `especialista-seguridad`, 2026-07-19: antes se
     *    llamaba directamente a {@see TransportSchedule::isAccessibleBy()},
     *    sin pasar por la Policy, lo que omitía el chequeo de
     *    `transport_schedules.read`). Si no, 403.
     * 2. La organización Generadora real se resuelve vía
     *    `transport_schedule->sourceBranch->organization_id` (la sede de
     *    origen/recolección pertenece SIEMPRE al Generador, a diferencia de
     *    `transport_schedules.organization_id`, que es quien PROGRAMA --
     *    Gestor/Subgestor en Modalidad 1, D-PRG-01) -- NO
     *    `wasteServiceRequest->organization_id` (mismo valor en la práctica,
     *    pero `sourceBranch` es la fuente de verdad más directa del lugar
     *    físico de recolección).
     * 3. La búsqueda se acota a ESA organización Generadora, reemplazando la
     *    acotación por defecto (organización del actor / sin acotar para
     *    platform staff).
     * Sin `transport_schedule_id`, el comportamiento es EXACTAMENTE el
     * anterior -- no rompe `OrganizationContactsPanel` ni los formularios de
     * Área Organizacional.
     *
     * Hallazgo Alta (`especialista-seguridad`, 2026-07-19, sobre-exposición
     * de PII): con `transport_schedule_id` presente, el propósito es elegir
     * UN firmante puntual del Generador -- no descargar su directorio
     * completo de contactos (nombre/cédula/email/cargo, paginable sin
     * límite, incluyendo vínculos `is_active=false` ya revocados). Por eso,
     * en ese modo:
     * (a) `q` pasa a ser OBLIGATORIO y no vacío (422 si falta) -- evita el
     *     "listado completo" por paginación silenciosa sin término de
     *     búsqueda.
     * (b) el filtro de acotación por organización exige
     *     `organization_contacts.is_active = true` (antes solo se aplicaba
     *     en la subquery de `position_title`, no en el `whereHas()`
     *     principal -- un ex-contacto revocado igual aparecía en los
     *     resultados).
     * Sin `transport_schedule_id`, `q` sigue siendo opcional -- caso de uso
     * distinto (el actor ya conoce/gestiona sus propios contactos).
     */
    public function searchContacts(Request $request)
    {
        $actor = $request->user();
        // Spec 014 (T061a, B1, aclaraciones 31 y 34): el Conductor/Auxiliar no
        // tiene `contacts.read`; solo entra con `transport_schedule_id` de una
        // programación a la que está asignado (ver `crewCanSearchContactsFor()`).
        $readsContacts = $actor->hasPermission('contacts.read');
        abort_unless($readsContacts || $actor->hasPermission('transport_routes.read_assigned'), 403, 'No tiene permiso para buscar contactos.');
        // Sin organización propia no hay con qué acotar: `$scopedOrganizationId`
        // quedaría en null y la búsqueda devolvería a TODAS las personas del
        // sistema, igual que para platform staff.
        abort_if(! $actor->isPlatformStaff() && $actor->tenant_organization_id === null, 403, 'No tiene permiso para buscar contactos.');

        $data = $request->validate([
            'q' => ['nullable', 'string'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:20'],
            'transport_schedule_id' => ['nullable', 'integer'],
        ]);

        // B1: sin `contacts.read`, solo el modo acotado a una programación.
        abort_unless($readsContacts || ($data['transport_schedule_id'] ?? null), 403, 'No tiene permiso para buscar contactos.');

        $scopedOrganizationId = $actor->isPlatformStaff() ? null : $actor->tenant_organization_id;
        $requireActiveLink = false;

        if ($data['transport_schedule_id'] ?? null) {
            if (trim($data['q'] ?? '') === '') {
                throw ValidationException::withMessages([
                    'q' => ['Debe indicar un término de búsqueda (q) para buscar contactos de la organización Generadora.'],
                ]);
            }

            $transportSchedule = TransportSchedule::query()->find($data['transport_schedule_id']);
            // B1: sin `contacts.read` la inexistencia también es 403 (no revela qué ids existen).
            abort_if($transportSchedule === null && ! $readsContacts, 403, 'No tiene acceso a esta programación de transporte.');
            abort_if($transportSchedule === null, 404, 'La programación de transporte indicada no existe.');
            abort_unless(
                ($readsContacts && (new TransportSchedulePolicy)->view($actor, $transportSchedule))
                    || self::crewCanSearchContactsFor($actor, $transportSchedule),
                403,
                'No tiene acceso a esta programación de transporte.',
            );

            $scopedOrganizationId = $transportSchedule->sourceBranch()->withTrashed()->value('organization_id');
            $requireActiveLink = true;
        }

        $positionTitleSubquery = OrganizationContact::query()
            ->select('position_title')
            ->whereColumn('organization_contacts.contact_id', 'people.id')
            ->when(
                $scopedOrganizationId !== null,
                fn ($query) => $query->where('organization_id', $scopedOrganizationId),
            )
            ->orderByDesc('is_active')
            ->orderByDesc('is_primary')
            ->orderByDesc('created_at')
            ->limit(1);

        $people = Person::query()
            ->select(['id', 'first_name', 'last_name', 'document_number', 'email'])
            ->addSelect(['position_title' => $positionTitleSubquery])
            ->when(
                $scopedOrganizationId !== null,
                fn ($query) => $query->whereHas(
                    'organizationLinks',
                    fn ($query) => $query->where('organization_id', $scopedOrganizationId)
                        ->when($requireActiveLink, fn ($query) => $query->where('is_active', true)),
                ),
            )
            ->when($data['q'] ?? null, function ($query) use ($data) {
                $query->where(function ($query) use ($data) {
                    $query->where('first_name', 'ILIKE', "%{$data['q']}%")
                        ->orWhere('last_name', 'ILIKE', "%{$data['q']}%")
                        ->orWhere('document_number', 'ILIKE', "%{$data['q']}%")
                        ->orWhere('email', 'ILIKE', "%{$data['q']}%");
                });
            })
            ->orderBy('first_name')
            ->paginate($data['per_page'] ?? 20);

        return response()->json($people);
    }

    /**
     * Spec 014 (T061a, B1, aclaraciones 31 y 34): la tripulación
     * (`transport_routes.read_assigned`) registra en sitio la firma del
     * encargado del Generador, así que busca sus contactos -- solo para una
     * programación a la que su ficha (misma persona) está asignada: por el
     * recorrido que la incluye (`CollectionRoutePolicy::isAssignedTo()`) o,
     * si es suelta, por la programación misma (`isAssignedToSchedule()`).
     */
    private static function crewCanSearchContactsFor(User $actor, TransportSchedule $transportSchedule): bool
    {
        if (! $actor->hasPermission('transport_routes.read_assigned')) {
            return false;
        }

        $route = $transportSchedule->routeStop()->first()?->transportRoute()->first();

        return $route !== null
            ? CollectionRoutePolicy::isAssignedTo($actor, $route)
            : CollectionRoutePolicy::isAssignedToSchedule($actor, $transportSchedule);
    }

    /**
     * `branch_id` de un vínculo/sede DEBE pertenecer a la organización dada
     * -- `exists:branches,id` por sí solo no puede expresar esa restricción
     * compuesta. `null`/`0` (branch_id ausente) no dispara la validación.
     */
    private function assertBranchBelongsToOrganization(?int $branchId, Organization $organization): void
    {
        if ($branchId === null) {
            return;
        }

        $belongsToOrganization = Branch::query()
            ->whereKey($branchId)
            ->where('organization_id', $organization->id)
            ->exists();

        if (! $belongsToOrganization) {
            throw ValidationException::withMessages([
                'branch_id' => ['La sucursal indicada no pertenece a esta organización.'],
            ]);
        }
    }

    /**
     * Tab "Usuarios" -- mismo shape que `UserManagementController::index()`.
     * Mismo criterio relajado que `show()`: un Subgestor/Gestor con relación
     * ACTIVA hacia este Generador también puede listar sus usuarios (punto
     * de entrada "Ver usuarios" desde la relación) -- sin cambios en el
     * shape de la respuesta, ya es `{person, status, roles}` por usuario,
     * nada sensible de la organización.
     */
    public function users(Request $request, Organization $organization)
    {
        $actor = $request->user();
        abort_unless(
            $actor->isPlatformStaff() || $actor->hasActiveGeneratorRelationshipWith($organization->id),
            403, 'No tiene acceso a esta organización.',
        );

        $users = User::query()
            ->where('tenant_organization_id', $organization->id)
            ->with(['person', 'status', 'roles'])
            ->paginate($request->integer('per_page', 15));

        return response()->json($users);
    }

    /**
     * Tab "Actividad" -- exige AMBOS: el gate de plataforma (ya aplicado
     * arriba) Y el permiso RBAC `audit.read` (dos chequeos distintos, no se
     * fusionan). Sin filtro de tenant adicional -- ya gateado a platform
     * staff arriba, mismo criterio que `RoleController::activity()` para
     * un rol GLOBAL visto por platform staff.
     */
    public function activity(Request $request, Organization $organization)
    {
        abort_unless($request->user()->isPlatformStaff(), 403, 'Solo el staff de la plataforma puede gestionar organizaciones.');
        abort_unless($request->user()->hasPermission('audit.read'), 403, 'No tiene permiso para consultar la auditoría de organizaciones.');

        $logs = SecurityLog::query()
            ->whereIn('event_type', self::BUSINESS_ROLE_EVENTS)
            ->where('metadata->organization_id', $organization->id)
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
     * Calca EXACTAMENTE `PermissionController::assignToRole()` -- pivote
     * idempotente vía `updateOrCreate`, nunca borra la fila.
     */
    public function assignBusinessRole(Request $request, Organization $organization, BusinessRole $businessRole)
    {
        abort_unless($request->user()->isPlatformStaff(), 403, 'Solo el staff de la plataforma puede gestionar organizaciones.');

        OrganizationBusinessRole::query()->updateOrCreate(
            ['organization_id' => $organization->id, 'business_role_id' => $businessRole->id],
            ['assigned_by' => $request->user()->id, 'assigned_at' => now(), 'is_active' => true],
        );

        // esquema-bd (2026-09-28): garantiza la invariante "≥1 activo ⇒
        // exactamente uno primario" sin intervención manual en BD -- ver
        // Organization::ensurePrimaryBusinessRole().
        $organization->ensurePrimaryBusinessRole();

        $this->logSecurityEvent(
            $request, 'BUSINESS_ROLE_ASSIGNED', 'SUCCESS',
            "Tipo de organización '{$businessRole->name}' asignado a '{$organization->legal_name}'.", $request->user(),
            ['organization_id' => $organization->id, 'business_role_id' => $businessRole->id],
        );

        return response()->json(['message' => 'Tipo de organización asignado.']);
    }

    /**
     * Fase 2 (2026-08-15): marca si el Gestor OPERA dentro de EcoLink o es de
     * REFERENCIA (maneja todo en su propia plataforma, sin usuarios aqui).
     *
     * Gobierna las dos barreras del cruce: a un Gestor de referencia no se le
     * puede SOLICITAR una evaluacion (se quedaria colgada), y sobre uno
     * operativo no se puede DELEGAR (podria desmentirla).
     *
     * Solo aplica a roles con `can_treat_waste`; para el resto la columna no
     * significa nada. Solo platform staff, igual que el resto de la gestion de
     * organizaciones.
     */
    public function setBusinessRoleOperatingMode(Request $request, Organization $organization, BusinessRole $businessRole)
    {
        abort_unless($request->user()->isPlatformStaff(), 403, 'Solo el staff de la plataforma puede gestionar organizaciones.');

        if (! $businessRole->can_treat_waste) {
            throw ValidationException::withMessages([
                'business_role_id' => ['Solo aplica a tipos de organización que tratan residuos.'],
            ]);
        }

        $data = $request->validate([
            'operates_in_platform' => ['required', 'boolean'],
        ]);

        $updated = OrganizationBusinessRole::query()
            ->where('organization_id', $organization->id)
            ->where('business_role_id', $businessRole->id)
            ->where('is_active', true)
            ->update(['operates_in_platform' => $data['operates_in_platform']]);

        if ($updated === 0) {
            throw ValidationException::withMessages([
                'business_role_id' => ['Esta organización no tiene ese tipo asignado.'],
            ]);
        }

        $this->logSecurityEvent(
            $request, 'BUSINESS_ROLE_OPERATING_MODE_CHANGED', 'SUCCESS',
            "'{$organization->legal_name}' marcada como Gestor ".($data['operates_in_platform'] ? 'operativo en EcoLink' : 'de referencia').'.', $request->user(),
            ['organization_id' => $organization->id, 'business_role_id' => $businessRole->id, 'operates_in_platform' => $data['operates_in_platform']],
        );

        return response()->json([
            'message' => 'Modalidad del Gestor actualizada.',
            'operates_in_platform' => (bool) $data['operates_in_platform'],
        ]);
    }

    /**
     * Spec 015 (US5, T014, FR-009, decisión 4, contracts §3): tolerancia de
     * descargue (0-100 %, NULL = sin configurar, se aplica 0 %) en la fila
     * activa del rol que trata residuos.
     *   - Gestor que opera en EcoLink: su ADMINISTRADOR (`organizations.update_unload_tolerance`
     *     y misma organización) o el staff.
     *   - Gestor de referencia (`operates_in_platform = false`): solo el staff
     *     (no tiene usuarios propios; research R5).
     *   - T014a (aclaración 10): también el rol SUBGESTOR (receptora en la
     *     delegada), que edita su ADMINISTRADOR o el staff.
     * Los descargues ya evaluados conservan la suya (FR-012: se copia al grupo).
     */
    public function setBusinessRoleUnloadTolerance(Request $request, Organization $organization, BusinessRole $businessRole)
    {
        $actor = $request->user();
        $row = OrganizationBusinessRole::query()
            ->where('organization_id', $organization->id)
            ->where('business_role_id', $businessRole->id)
            ->where('is_active', true)
            ->first();

        $isOwnOperationalAdmin = UnloadTolerance::ownAdminCanEdit($actor, (int) $organization->id, $businessRole, $row);

        abort_unless($actor->isPlatformStaff() || $isOwnOperationalAdmin, 403, 'No tiene permiso para configurar la tolerancia de esta organización.');

        if (! UnloadTolerance::roleAccepts($businessRole)) {
            throw ValidationException::withMessages([
                'business_role_id' => ['Solo aplica a tipos de organización que tratan residuos o al Subgestor.'],
            ]);
        }

        if ($row === null) {
            throw ValidationException::withMessages([
                'business_role_id' => ['Esta organización no tiene ese tipo asignado.'],
            ]);
        }

        $data = $request->validate([
            'unload_tolerance_percent' => ['present', 'nullable', 'numeric', 'decimal:0,2', 'between:0,100'],
        ]);

        $previous = $row->unload_tolerance_percent;
        $row->forceFill(['unload_tolerance_percent' => $data['unload_tolerance_percent']])->save();
        $current = $row->fresh()->unload_tolerance_percent;

        $this->logSecurityEvent(
            $request, 'BUSINESS_ROLE_UNLOAD_TOLERANCE_CHANGED', 'SUCCESS',
            "Tolerancia de descargue de '{$organization->legal_name}': ".($current === null ? 'sin configurar' : "{$current} %").'.', $actor,
            ['organization_id' => $organization->id, 'business_role_id' => $businessRole->id, 'previous' => $previous, 'unload_tolerance_percent' => $current],
        );

        return response()->json([
            'message' => 'Tolerancia de descargue actualizada.',
            'unload_tolerance_percent' => $current,
        ]);
    }

    /**
     * Spec 015 (US5, FR-009, T014a / aclaración 10, contracts §3): tolerancia
     * de descargue de la organización PROPIA del usuario. Lista las filas
     * activas de sus roles que admiten tolerancia (el que trata residuos y
     * SUBGESTOR) con `can_edit` = puede usar el PUT de arriba.
     *
     * El staff no tiene organización propia de gestor: 403 (consulta el
     * detalle de la organización). Sin `organizations.update_unload_tolerance`: 403.
     */
    public function myUnloadTolerances(Request $request)
    {
        $actor = $request->user();

        abort_if($actor->isPlatformStaff() || ! $actor->hasPermission('organizations.update_unload_tolerance') || $actor->tenant_organization_id === null,
            403, 'No tiene permiso para consultar la tolerancia de descargue.');

        $organizationId = (int) $actor->tenant_organization_id;

        $roles = BusinessRole::query()
            ->where('is_active', true)
            ->where(fn ($query) => $query->where('can_treat_waste', true)->orWhere('code', UnloadTolerance::SUBGESTOR_ROLE_CODE))
            ->get(['id', 'code', 'name', 'can_treat_waste'])
            ->keyBy('id');

        $rows = OrganizationBusinessRole::query()
            ->where('organization_id', $organizationId)
            ->where('is_active', true)
            ->whereIn('business_role_id', $roles->keys())
            ->orderByDesc('is_primary_role')
            ->orderBy('business_role_id')
            ->get();

        return response()->json([
            'data' => $rows->map(fn (OrganizationBusinessRole $row) => [
                'business_role_id' => $row->business_role_id,
                'code' => $roles[$row->business_role_id]->code,
                'name' => $roles[$row->business_role_id]->name,
                'unload_tolerance_percent' => $row->unload_tolerance_percent,
                'can_edit' => UnloadTolerance::ownAdminCanEdit($actor, $organizationId, $roles[$row->business_role_id], $row),
            ])->values(),
        ]);
    }

    /**
     * Calca EXACTAMENTE `PermissionController::revokeFromRole()` -- pone
     * `is_active=false`, idempotente (revocar algo ya inactivo o nunca
     * asignado sigue siendo éxito).
     */
    public function revokeBusinessRole(Request $request, Organization $organization, BusinessRole $businessRole)
    {
        abort_unless($request->user()->isPlatformStaff(), 403, 'Solo el staff de la plataforma puede gestionar organizaciones.');

        // `is_primary_role=false` explícito en la fila que se revoca -- sin
        // esto quedaría un "primario fantasma" inactivo (is_active=false,
        // is_primary_role=true) que `ensurePrimaryBusinessRole()`/
        // `primaryBusinessRole()` ya ignoran (filtran por `is_active=true`),
        // pero es dato inconsistente que no debe persistir sin necesidad.
        OrganizationBusinessRole::query()
            ->where('organization_id', $organization->id)
            ->where('business_role_id', $businessRole->id)
            ->update(['is_active' => false, 'is_primary_role' => false]);

        // Si la fila revocada era la primaria, esto promueve automáticamente
        // otra activa (la de menor sort_order) -- ver
        // Organization::ensurePrimaryBusinessRole().
        $organization->ensurePrimaryBusinessRole();

        $this->logSecurityEvent(
            $request, 'BUSINESS_ROLE_REVOKED', 'SUCCESS',
            "Tipo de organización '{$businessRole->name}' revocado de '{$organization->legal_name}'.", $request->user(),
            ['organization_id' => $organization->id, 'business_role_id' => $businessRole->id],
        );

        return response()->json(['message' => 'Tipo de organización revocado.']);
    }

    /**
     * Cambio EXPLÍCITO de cuál business_role activo es el "primario" de la
     * organización -- distinto de la promoción automática de
     * `ensurePrimaryBusinessRole()` (solo actúa cuando ninguno está
     * marcado). Usado por el panel admin que administra los tipos de
     * organización con checkboxes, para una organización con varios tipos
     * activos a la vez (ej. Generador y Gestor).
     *
     * 422 (no 500) si `$businessRole` no está activo para esta organización
     * -- ver `Organization::setPrimaryBusinessRole()`.
     */
    public function setPrimaryBusinessRole(Request $request, Organization $organization, BusinessRole $businessRole)
    {
        abort_unless($request->user()->isPlatformStaff(), 403, 'Solo el staff de la plataforma puede gestionar organizaciones.');

        $organization->setPrimaryBusinessRole($businessRole);

        $this->logSecurityEvent(
            $request, 'BUSINESS_ROLE_PRIMARY_CHANGED', 'SUCCESS',
            "Tipo de organización primario de '{$organization->legal_name}' cambiado a '{$businessRole->name}'.", $request->user(),
            ['organization_id' => $organization->id, 'business_role_id' => $businessRole->id],
        );

        return response()->json(['message' => 'Tipo de organización primario actualizado.']);
    }

    /**
     * Selector "Organización Matriz" (`parent_organization_id`).
     * `exclude_id` evita que el formulario de edición se ofrezca a sí mismo
     * como su propia matriz.
     */
    public function search(Request $request)
    {
        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'exclude_id' => ['nullable', 'integer', 'exists:organizations,id'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
            // Filtra por capacidad de negocio (ej. 'can_treat_waste' para el
            // selector de organizaciones Gestor en Tratamiento de Sucursal) --
            // mismo mecanismo que Organization::hasCapability(), vía scope.
            'capability' => ['nullable', 'string', 'in:can_generate_waste,can_transport_waste,can_treat_waste,can_approve_treatments,can_issue_manifests,can_issue_disposal_certificates,requires_environmental_license,requires_transport_authorization'],
        ]);

        // Hallazgo real (verificación E2E de la cadena Generador->Subgestor->
        // Gestor, 2026-08-09, encontrado en un recorrido manual en
        // navegador -- los tests de frontend mockean `searchOrganizations()`
        // y nunca ejercitan el backend real, por eso no se había detectado):
        // este endpoint nació SOLO para el selector "Organización Matriz"
        // (platform-staff-only, ver docblock del método), pero YA se reusaba
        // (`GestorCarrierAuthorizationsListScreen`, ahora también
        // `GeneratorSubgestorRelationshipsListScreen`) para que un tenant
        // admin busque una organización CONTRAPARTE por capacidad de
        // negocio (Transportador/Generador/etc.) -- el backend nunca se
        // actualizó para permitirlo, dejando esos flujos rotos para
        // cualquier actor que no fuera platform staff. Se abre para
        // CUALQUIER actor autenticado SOLO cuando filtra por `capability`
        // (selector operativo acotado, campos ya mínimos: id/legal_name/
        // tax_id) -- navegar el catálogo completo SIN filtrar (el caso real
        // de "Organización Matriz") sigue siendo exclusivo de platform staff.
        abort_unless(
            $request->user()->isPlatformStaff() || ($data['capability'] ?? null) !== null,
            403,
            'Solo el staff de la plataforma puede buscar organizaciones sin filtrar por capacidad de negocio.'
        );

        // `businessRoles` eager-cargado (2026-08-14): quien elige una
        // organización en un formulario necesita saber qué roles tiene para
        // decidir qué campos aplican (licencia ambiental solo si es GESTOR,
        // capacidad si es GESTOR o SUBGESTOR). Sin esto el frontend elegía a
        // ciegas. Se limita a `id, code` -- no se expone el catálogo completo.
        $isPlatformStaff = $request->user()->isPlatformStaff();

        $organizations = Organization::query()
            ->select(['id', 'legal_name', 'tax_id'])
            ->with(['businessRoles' => fn ($query) => $query
                ->select(['business_roles.id', 'business_roles.code'])
                ->wherePivot('is_active', true)
                ->where('business_roles.is_active', true)])
            ->when($data['q'] ?? null, function ($query) use ($data, $isPlatformStaff) {
                $query->where(function ($query) use ($data, $isPlatformStaff) {
                    $query->where('legal_name', 'ILIKE', "%{$data['q']}%")
                        ->orWhere('trade_name', 'ILIKE', "%{$data['q']}%")
                        // Búsqueda por NIT, en cualquier formato (spec
                        // 002-normalizacion-nit), SOLO para platform staff
                        // (hallazgo D, especialista-seguridad, 2026-11-03):
                        // este endpoint también lo usan tenants filtrando por
                        // capacidad, y para ellos sería una consulta directa
                        // "¿este NIT es Generador y cómo se llama?".
                        ->when($isPlatformStaff ? TaxIdNormalizer::searchKey($data['q']) : null, fn ($query, $taxIdKey) => $query->orWhere('tax_id', 'ILIKE', "%{$taxIdKey}%"));
                });
            })
            ->when($data['exclude_id'] ?? null, fn ($query) => $query->where('id', '!=', $data['exclude_id']))
            ->when($data['capability'] ?? null, fn ($query, $flag) => $query->withCapability($flag))
            ->orderBy('legal_name')
            ->paginate($data['per_page'] ?? 10);

        // El pivote se oculta: `organization_business_roles` arrastra
        // `assigned_by`/`assigned_at`/`is_active`, datos internos de
        // administración que este selector no necesita y que no deben viajar
        // por un endpoint abierto a cualquier actor autenticado (ver arriba).
        $organizations->getCollection()->each(
            fn (Organization $organization) => $organization->businessRoles->each->makeHidden('pivot')
        );

        return response()->json($organizations);
    }

    /**
     * `business_role_ids`/`tax_id`/`tax_id_type` se manejan aparte
     * (`store()`/`update()`) -- este set cubre el resto del formulario,
     * compartido entre ambos.
     */
    private function validationRules(Request $request): array
    {
        return [
            'legal_name' => ['required', 'string', 'max:255'],
            'trade_name' => ['nullable', 'string', 'max:255'],
            'tax_id' => [
                'required', 'string', 'max:30',
                // Formato según el tipo y dígito de verificación del NIT (spec
                // 002-normalizacion-nit). `store()` ya normalizó el valor si
                // era válido.
                function (string $attribute, mixed $value, \Closure $fail) use ($request) {
                    $type = (string) $request->input('tax_id_type');
                    $error = is_string($value) ? TaxIdNormalizer::errorFor($type, $value) : null;

                    if ($error !== null) {
                        $fail($error);

                        return;
                    }

                    // Hallazgo B (especialista-seguridad, 2026-11-03;
                    // decisión del usuario): `9001234568` es `900123456`
                    // con el dígito pegado si ese NIT ya existe.
                    $base = is_string($value) ? TaxIdNormalizer::attachedCheckDigitBase($type, $value) : null;

                    if ($base !== null && Organization::query()->where('tax_id', $base)->where('tax_id_type', 'NIT')->exists()) {
                        $fail("Ya existe una organización con el NIT {$base}: el último dígito parece ser su dígito de verificación. Escríbelo con guion ({$base}-".TaxIdNormalizer::checkDigit($base).').');
                    }
                },
                // Hallazgo Medio (especialista-seguridad, 2026-07-15): sin
                // `whereNull('deleted_at')`, `Rule::unique()` NO excluye
                // filas soft-eliminadas por defecto -- contradiría la
                // intención del índice único parcial de la migración
                // `add_unique_tax_id_index_to_organizations_table`
                // (`WHERE deleted_at IS NULL`), que sí permite reutilizar
                // un tax_id de una organización eliminada.
                Rule::unique('organizations', 'tax_id')
                    ->where(fn ($query) => $query->where('tax_id_type', $request->input('tax_id_type')))
                    ->whereNull('deleted_at'),
            ],
            'tax_id_type' => ['required', 'string', Rule::in(self::TAX_ID_TYPES)],
            'company_size' => ['nullable', 'string', Rule::in(self::COMPANY_SIZES)],
            'employee_count' => ['nullable', 'integer', 'min:0'],
            'parent_organization_id' => ['nullable', 'integer', 'exists:organizations,id'],
            'customer_since' => ['nullable', 'date'],
            'economic_activity_code' => ['nullable', 'string', 'max:20'],
            'economic_activity_name' => ['nullable', 'string', 'max:255'],
            // Obligatorio SOLO al crear (ver `update()`, que lo devuelve a
            // `nullable` -- mismo patrón que ya excluye `tax_id`/
            // `tax_id_type`): decisión del usuario, 2026-08-13, tras el
            // hallazgo de que el aviso de vínculo comercial
            // (`GeneratorRelationshipCreatedNotification`) no tenía a dónde
            // llegar para un Generador recién creado por Carga Masiva -- su
            // admin autoprovisionado nace con un correo placeholder
            // (`UserProvisioningService::PLACEHOLDER_EMAIL_DOMAIN`). Con esto,
            // toda organización NUEVA (por esta vía o por `store()`) tiene
            // garantizado un correo de contacto real desde el alta.
            'email' => ['required', 'email', 'max:255'],
            'billing_email' => ['nullable', 'email', 'max:255'],
            'support_email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:30'],
            'website' => ['nullable', 'string', 'max:255'],
            'environmental_authority' => ['nullable', 'string', 'max:255'],
            'environmental_registration' => ['nullable', 'string', 'max:100'],
            'risk_level' => ['sometimes', 'nullable', 'string', Rule::in(self::RISK_LEVELS)],
            'contract_expiration_date' => ['nullable', 'date'],
            'organization_status_id' => ['required', 'integer', 'exists:organization_statuses,id'],
            'timezone' => ['required', 'string', Rule::in(self::TIMEZONES)],
            'country_code' => ['required', 'string', 'exists:countries,iso_code'],
            'currency_code' => ['required', 'string', Rule::in(self::CURRENCIES)],
            'storage_quota_gb' => ['nullable', 'numeric', 'min:0'],
            'is_active' => ['sometimes', 'boolean'],
            'custom_fields_enabled' => ['sometimes', 'boolean'],
            'observations' => ['nullable', 'string'],
            'business_role_ids' => ['nullable', 'array'],
            'business_role_ids.*' => ['integer', 'exists:business_roles,id'],
            // Espeja el nombre que `show()`/`transformOrganization()` ya emiten
            // en LECTURA -- misma palabra en los dos sentidos. Solo lo acepta
            // `store()`: `update()` lo retira de estas reglas, porque cambiarlo
            // después es competencia exclusiva de
            // `setBusinessRoleOperatingMode()`, que tiene su propia auditoría.
            'gestor_operates_in_platform' => ['sometimes', 'nullable', 'boolean'],
        ];
    }

    /**
     * `$operatesInPlatform` distingue al Gestor OPERATIVO (sus usuarios entran
     * aquí y resuelven las evaluaciones) del Gestor DE REFERENCIA (trata el
     * residuo en su propia plataforma y no tiene usuarios en EcoLink). Solo
     * aplica a los roles que tratan residuos: al resto la marca no les
     * significa nada.
     *
     * `null` deja el DEFAULT de la columna (`true`, ver migración
     * `2026_08_15_000001_add_operates_in_platform_to_organization_business_roles_table`).
     * Sin esta ruta, un Gestor de referencia solo se podía marcar como tal en
     * un SEGUNDO paso desde el detalle, y olvidarlo fallaba en silencio: no
     * aparecía en el selector de asignación delegada (que filtra por
     * `operates_in_platform = false`) y, peor, se le podían pedir evaluaciones
     * que nadie iba a atender.
     *
     * @param  list<int>  $businessRoleIds
     */
    private function syncBusinessRoles(
        Organization $organization,
        array $businessRoleIds,
        User $actor,
        ?bool $operatesInPlatform = null,
    ): void {
        // Se resuelve por la CAPACIDAD, no por el código del rol -- mismo
        // criterio que `BranchTreatmentController::available()`.
        $treatsWasteRoleIds = $operatesInPlatform === null || $businessRoleIds === []
            ? []
            : BusinessRole::query()
                ->whereIn('id', $businessRoleIds)
                ->where('can_treat_waste', true)
                ->pluck('id')
                ->all();

        foreach ($businessRoleIds as $businessRoleId) {
            $values = ['assigned_by' => $actor->id, 'assigned_at' => now(), 'is_active' => true];

            if (in_array((int) $businessRoleId, array_map('intval', $treatsWasteRoleIds), true)) {
                $values['operates_in_platform'] = $operatesInPlatform;
            }

            OrganizationBusinessRole::query()->updateOrCreate(
                ['organization_id' => $organization->id, 'business_role_id' => $businessRoleId],
                $values,
            );
        }

        // esquema-bd (2026-09-28): garantiza la invariante "≥1 activo ⇒
        // exactamente uno primario" sin intervención manual en BD -- único
        // punto de entrada que puede asignar VARIOS tipos a la vez (alta con
        // checkboxes), ver Organization::ensurePrimaryBusinessRole().
        $organization->ensurePrimaryBusinessRole();
    }

    /**
     * `type` (nombres de business_roles activos) y `primary_branch`
     * (`{municipality, department}` o `null`) -- forma compartida entre
     * `index()` y `show()`. Requiere que `businessRoles`/`primaryBranch`
     * ya vengan eager-cargadas en `$organization` (no dispara queries
     * nuevas aquí).
     */
    /**
     * Conteos de sedes/contactos/usuarios que comparten `index()` (columnas
     * del listado) y `show()` (tarjeta de resumen), para que ambos cuenten
     * con el MISMO criterio.
     *
     * - `branches`: solo sedes activas.
     * - `contacts`: D-P02 / L-08 -- `people()` (HasMany sobre
     *   `people.organization_id`, 1:1) se reemplazó por `contacts()`
     *   (BelongsToMany vía `organization_contacts`); se cuenta por vínculo
     *   ACTIVO del pivote, no por `Person.is_active` (ese booleano describe a
     *   la persona, no la vigencia del vínculo).
     * - `users`: esquema-bd -- users tiene tanto `is_active` (booleano) como
     *   `user_status_id`; se cuenta por ESTADO (código ACTIVE), no por el
     *   booleano, a pedido explícito del plan del lote.
     *
     * @return array<string, \Closure>
     */
    private function summaryCounts(): array
    {
        return [
            'branches' => fn ($query) => $query->where('is_active', true),
            'contacts' => fn ($query) => $query->where('organization_contacts.is_active', true),
            'users' => fn ($query) => $query->whereHas('status', fn ($query) => $query->where('code', 'ACTIVE')),
        ];
    }

    private function transformOrganization(Organization $organization): array
    {
        $data = $organization->toArray();
        unset($data['business_roles'], $data['primary_branch']);

        $data['type'] = $organization->businessRoles->pluck('name')->values()->all();
        // `id` del tipo de negocio primario (2026-09-28) -- para que el panel
        // admin de tipos de organización (checkboxes) pueda marcar cuál de
        // los activos es el principal y ofrecer el control de "marcar como
        // principal" (`setPrimaryBusinessRole()`/endpoint `set-primary`).
        // Deliberadamente el id y no el nombre: ese ya existe por separado
        // como `primary_business_role` (nombre) en AuthController/
        // UserManagementController, para consumo distinto (combinarlo con el
        // rol de sistema del usuario en la UI); aquí el frontend necesita
        // matchear contra el catálogo de business_roles ya cargado, no un
        // string. Se resuelve SOBRE LA RELACIÓN YA CARGADA (ver
        // `Organization::primaryBusinessRole()`), sin query nueva.
        $data['primary_business_role_id'] = $organization->primaryBusinessRole()?->id;
        // La marca operativo/referencia solo tiene sentido para roles que
        // tratan residuos: `null` = esta organización no es Gestor, así que la
        // UI no ofrece el interruptor.
        //
        // Vive aquí (y no solo en `show()`, donde estaba hasta 2026-08-18) para
        // que el LISTADO también pueda distinguir un Gestor de referencia sin
        // entrar al detalle. No agrega queries: tanto `index()` como `show()`
        // ya traen `businessRoles` eager-cargada con su pivote.
        $data['gestor_operates_in_platform'] = $organization->gestorOperatingMode();
        // Spec 015 (US5, contracts §3): tolerancia de descargue del rol que
        // trata residuos (NULL = sin configurar o no es Gestor), sin query
        // nueva: sale del pivote ya cargado.
        $data['gestor_unload_tolerance_percent'] = $organization->gestorUnloadTolerancePercent();
        // T014a (aclaración 10): la del rol Subgestor, cuando recibe en la delegada.
        $data['subgestor_unload_tolerance_percent'] = $organization->subgestorUnloadTolerancePercent();
        $data['primary_branch'] = $organization->primaryBranch
            ? [
                'municipality' => $organization->primaryBranch->municipality,
                'department' => $organization->primaryBranch->department,
            ]
            : null;

        return $data;
    }

    /**
     * KPIs del listado: un conteo por cada una de las 5 filas REALES de
     * `organization_statuses` (no 4 agrupados) -- una sola query de
     * agregación (`GROUP BY organization_status_id`) para los conteos, más
     * una query para las 5 filas del catálogo (nunca una query por
     * estado).
     */
    private function statusKpis(): array
    {
        $counts = Organization::query()
            ->selectRaw('organization_status_id, count(*) as aggregate')
            ->groupBy('organization_status_id')
            ->pluck('aggregate', 'organization_status_id');

        return OrganizationStatus::query()
            ->orderBy('sort_order')
            ->get(['id', 'code', 'name', 'color_hex'])
            ->map(fn (OrganizationStatus $status) => [
                'code' => $status->code,
                'name' => $status->name,
                'color_hex' => $status->color_hex,
                'count' => (int) ($counts->get($status->id) ?? 0),
            ])
            ->values()
            ->all();
    }
}
