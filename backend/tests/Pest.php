<?php

use App\Models\Branch;
use App\Models\BusinessRole;
use App\Models\Certificate;
use App\Models\CertificateSignature;
use App\Models\GeneratorGestorRelationship;
use App\Models\GeneratorSubgestorRelationship;
use App\Models\MeasurementUnit;
use App\Models\Organization;
use App\Models\OrganizationBusinessRole;
use App\Models\Permission;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\ServiceStatus;
use App\Models\SubgestorGestorRelationship;
use App\Models\TransportPersonnel;
use App\Models\TransportSchedule;
use App\Models\User;
use App\Models\UserRole;
use App\Models\Vehicle;
use App\Models\Waste;
use App\Models\WasteServiceRequest;
use App\Models\WasteTreatmentApproval;
use App\Notifications\Contracts\InboxNotification as InboxNotificationContract;
use App\Notifications\Inbox\InboxMessage;
use App\Services\Certificates\CertificateService;
use App\Services\CollectionRouteCrew;
use Database\Seeders\BusinessRoleSeeder;
use Database\Seeders\CancellationReasonSeeder;
use Database\Seeders\CarteraStatusSeeder;
use Database\Seeders\NotificationEventSeeder;
use Database\Seeders\OrganizationStatusSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\PlatformOrganizationSeeder;
use Database\Seeders\RespelStatusSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\ServiceItemStatusSeeder;
use Database\Seeders\ServiceRequestWorkflowSeeder;
use Database\Seeders\ServiceStatusSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CollectionRouteScenario;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind different classes or traits.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature', 'Unit');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

function something()
{
    // ..
}

/**
 * Reparto por lado (decisión del usuario, 2026-10-12): LOGÍSTICA = lado
 * transportador, OPERACIONES = lado planta receptora. Devuelve el rol de
 * sistema REAL (tal como lo deja `RolePermissionSeeder`) que cubre todos los
 * `$codes` pedidos, o ambos si ninguno los cubre por sí solo (actor de una
 * organización que es transportadora y receptora a la vez).
 *
 * Lo usan los fixtures de descargue (`urActor()`/`muActor()`): antes
 * asignaban LOGÍSTICA a ciegas e ignoraban `$codes`, lo que dejó de ser
 * válido cuando el lado receptor pasó a OPERACIONES.
 *
 * @param  list<string>  $codes
 * @return list<string>
 */
function seededTransportSideRoleCodesFor(array $codes): array
{
    $sideRoleCodes = ['LOGÍSTICA', 'OPERACIONES'];

    foreach ($sideRoleCodes as $roleCode) {
        $granted = Role::query()->where('code', $roleCode)->firstOrFail()
            ->permissions()->wherePivot('is_active', true)->pluck('code')->all();

        if (array_diff($codes, $granted) === []) {
            return [$roleCode];
        }
    }

    return $sideRoleCodes;
}

/**
 * Usuario con EXACTAMENTE los roles de sistema indicados (ya sembrados), sin
 * permisos ad-hoc -- para probar el RBAC real de producción.
 *
 * @param  list<string>  $roleCodes
 */
function actorWithSeededRoles(array $roleCodes, ?int $tenantOrganizationId = null): User
{
    $actor = User::factory()->create(['tenant_organization_id' => $tenantOrganizationId]);

    foreach ($roleCodes as $roleCode) {
        UserRole::query()->create([
            'user_id' => $actor->id,
            'role_id' => Role::query()->where('code', $roleCode)->firstOrFail()->id,
            'is_active' => true,
        ]);
    }

    return $actor;
}

/**
 * Spec 009 (R5): la creación MANUAL de una solicitud de descargue es solo
 * autotransporte. Los módulos que se apoyan en una solicitud manual
 * (cita de recepción, manifiesto de descargue) arman con esto lo mínimo
 * para que `store()` la acepte: vínculo `$carrier` (Generador) -> dueño de
 * `$receivingBranch`, `$waste` del Generador en APR con una evaluación
 * técnicamente completa de ese dueño, y una sede de origen propia. El
 * payload resultante no cambia lo que esos tests verifican (FR-027).
 */
function selfTransportUnloadRequestPayload(Organization $carrier, Branch $receivingBranch, Waste $waste, array $overrides = []): array
{
    ensureGeneratorBusinessRole($carrier);

    GeneratorGestorRelationship::query()->firstOrCreate([
        'generator_organization_id' => $carrier->id,
        'gestor_organization_id' => $receivingBranch->organization_id,
    ]);

    $waste->forceFill(['organization_id' => $carrier->id, 'status' => Waste::STATUS_APPROVED])->save();

    if (! WasteTreatmentApproval::query()->where('waste_id', $waste->id)->where('organization_id', $receivingBranch->organization_id)->exists()) {
        WasteTreatmentApproval::factory()->viable()->create([
            'organization_id' => $receivingBranch->organization_id,
            'waste_id' => $waste->id,
        ]);
    }

    return array_replace([
        'target_organization_id' => $receivingBranch->organization_id,
        'receiving_branch_id' => $receivingBranch->id,
        'origin_branch_id' => Branch::factory()->create(['organization_id' => $carrier->id])->id,
        'items' => [['waste_id' => $waste->id, 'requested_quantity' => 100, 'unit_of_measure' => 'KG']],
    ], $overrides);
}

/**
 * Vehículo y conductor activos de `$carrier`, obligatorios para enviar una
 * solicitud manual (spec 009, FR-017).
 *
 * @return array{vehicle_id: int, transport_personnel_id: int}
 */
function selfTransportResources(Organization $carrier): array
{
    return [
        'vehicle_id' => Vehicle::factory()->create(['organization_id' => $carrier->id])->id,
        'transport_personnel_id' => TransportPersonnel::factory()->create(['organization_id' => $carrier->id])->id,
    ];
}

/**
 * Spec 009 (T044e): `UnloadRequestController::store()` exige que el
 * transportador sea Generador (`can_generate_waste`), igual que la solicitud
 * de cargue. Asigna el rol de negocio GENERATOR si falta.
 */
function ensureGeneratorBusinessRole(Organization $organization): void
{
    if ($organization->hasCapability('can_generate_waste')) {
        return;
    }

    OrganizationBusinessRole::query()->create([
        'organization_id' => $organization->id,
        'business_role_id' => BusinessRole::query()->where('code', 'GENERATOR')->firstOrFail()->id,
        'assigned_at' => now(),
        'is_active' => true,
    ]);
}

/*
|--------------------------------------------------------------------------
| Spec 011 -- Solicitud de Cargue (aprobación completa, directa y en cadena)
|--------------------------------------------------------------------------
|
| Fixtures compartidos por `ServiceRequestDecisionFoundationTest`,
| `ServiceRequestDecisionTest` y `ServiceRequestConditionsTest`.
|
*/

function scrSeedCatalogs(): void
{
    test()->seed(OrganizationStatusSeeder::class);
    test()->seed(PlatformOrganizationSeeder::class);
    test()->seed(RoleSeeder::class);
    test()->seed(PermissionSeeder::class);
    test()->seed(RolePermissionSeeder::class);
    test()->seed(BusinessRoleSeeder::class);
    test()->seed(RespelStatusSeeder::class);
    test()->seed(ServiceStatusSeeder::class);
    test()->seed(ServiceItemStatusSeeder::class);
    test()->seed(CancellationReasonSeeder::class);
    test()->seed(CarteraStatusSeeder::class);
    test()->seed(ServiceRequestWorkflowSeeder::class);
}

/** Organización con el business_role REAL indicado (GENERATOR, GESTOR, SUBGESTOR). */
function scrOrganization(string $businessRoleCode): Organization
{
    $organization = Organization::factory()->create();

    OrganizationBusinessRole::query()->create([
        'organization_id' => $organization->id,
        'business_role_id' => BusinessRole::query()->where('code', $businessRoleCode)->firstOrFail()->id,
        'assigned_at' => now(),
        'is_active' => true,
    ]);

    return $organization->fresh();
}

/** Usuario de la organización con un rol REAL del seeder (ADMINISTRADOR, OPERACIONES, TECNICO_AMBIENTAL...). */
function scrUser(int $organizationId, string $roleCode = 'ADMINISTRADOR'): User
{
    return actorWithSeededRoles([$roleCode], $organizationId);
}

/**
 * Escenario listo para crear una solicitud: Generador con vínculo activo al
 * destinatario y un residuo APR con evaluación técnicamente completa.
 *   - directo: destinatario = Gestor;
 *   - cadena: destinatario = Subgestor, evaluación reenviada al Gestor, con
 *     vínculo activo Subgestor <-> Gestor.
 *
 * Con `$delegated` (implica cadena), la evaluación la registró el Subgestor
 * por DELEGACIÓN a nombre del Gestor de referencia (decisión del usuario
 * 2026-11-09: si TODOS los residuos son delegados, un solo paso).
 *
 * @return array{generator: Organization, counterparty: Organization, gestor: Organization, waste: Waste, approval: WasteTreatmentApproval, branch: Branch, creator: User, unit_id: int}
 */
function scrScenario(bool $chain = false, bool $delegated = false): array
{
    $chain = $chain || $delegated;
    $generator = scrOrganization('GENERATOR');
    $gestor = scrOrganization('GESTOR');
    $counterparty = $chain ? scrOrganization('SUBGESTOR') : $gestor;

    $waste = Waste::factory()->create(['status' => Waste::STATUS_APPROVED, 'organization_id' => $generator->id]);
    $approval = WasteTreatmentApproval::factory()->viable()->create([
        'organization_id' => $gestor->id,
        'waste_id' => $waste->id,
        'forwarded_by_organization_id' => $chain && ! $delegated ? $counterparty->id : null,
        'delegated_by_organization_id' => $delegated ? $counterparty->id : null,
    ]);

    if ($chain) {
        $approval->forceFill(['intermediary_technical_status' => 'APPROVED'])->save();

        GeneratorSubgestorRelationship::query()->create([
            'generator_organization_id' => $generator->id,
            'subgestor_organization_id' => $counterparty->id,
        ]);
        SubgestorGestorRelationship::factory()->create([
            'subgestor_organization_id' => $counterparty->id,
            'gestor_organization_id' => $gestor->id,
        ]);
    } else {
        GeneratorGestorRelationship::query()->create([
            'generator_organization_id' => $generator->id,
            'gestor_organization_id' => $gestor->id,
        ]);
    }

    return [
        'generator' => $generator,
        'counterparty' => $counterparty,
        'gestor' => $gestor,
        'waste' => $waste,
        'approval' => $approval,
        'branch' => Branch::factory()->create(['organization_id' => $generator->id]),
        'creator' => scrUser($generator->id, 'ADMINISTRADOR'),
        'unit_id' => MeasurementUnit::factory()->create()->id,
    ];
}

/** Cuerpo de `POST /service-requests` para el escenario. */
function scrStorePayload(array $scenario, array $overrides = []): array
{
    return array_replace([
        'branch_id' => $scenario['branch']->id,
        'counterparty_organization_id' => $scenario['counterparty']->id,
        'items' => [[
            'waste_id' => $scenario['waste']->id,
            'waste_treatment_approval_id' => $scenario['approval']->id,
            'estimated_quantity' => 50,
            'measurement_unit_id' => $scenario['unit_id'],
        ]],
    ], $overrides);
}

/** Borrador creado por API. */
function scrDraft(array $scenario, array $overrides = []): WasteServiceRequest
{
    $id = test()->actingAs($scenario['creator'])
        ->postJson('/api/admin/service-requests', scrStorePayload($scenario, $overrides))
        ->assertCreated()
        ->json('service_request.id');

    return WasteServiceRequest::query()->findOrFail($id);
}

/** Solicitud creada y enviada por API (queda en UNDER_REVIEW). */
function scrSubmitted(array $scenario, array $overrides = []): WasteServiceRequest
{
    $serviceRequest = scrDraft($scenario, $overrides);

    test()->actingAs($scenario['creator'])
        ->postJson("/api/admin/service-requests/{$serviceRequest->id}/submit")
        ->assertOk();

    return $serviceRequest->fresh();
}

/** Fuerza el estado de cabecera (no fillable) sin pasar por el workflow. */
function scrForceStatus(WasteServiceRequest $serviceRequest, string $code): WasteServiceRequest
{
    $serviceRequest->forceFill([
        'service_status_id' => ServiceStatus::query()->whereNull('organization_id')->where('code', $code)->value('id'),
    ])->save();

    return $serviceRequest->fresh();
}

/**
 * Ítem adicional del mismo Generador, evaluado por el mismo Gestor a través
 * del Subgestor del escenario: por delegación o por reenvío.
 *
 * @return array{waste_id: int, waste_treatment_approval_id: int, estimated_quantity: int, measurement_unit_id: int}
 */
function scrExtraChainItem(array $scenario, bool $delegated): array
{
    $waste = Waste::factory()->create(['status' => Waste::STATUS_APPROVED, 'organization_id' => $scenario['generator']->id]);
    $approval = WasteTreatmentApproval::factory()->viable()->create([
        'organization_id' => $scenario['gestor']->id,
        'waste_id' => $waste->id,
        'forwarded_by_organization_id' => $delegated ? null : $scenario['counterparty']->id,
        'delegated_by_organization_id' => $delegated ? $scenario['counterparty']->id : null,
    ]);
    $approval->forceFill(['intermediary_technical_status' => 'APPROVED'])->save();

    return [
        'waste_id' => $waste->id,
        'waste_treatment_approval_id' => $approval->id,
        'estimated_quantity' => 10,
        'measurement_unit_id' => $scenario['unit_id'],
    ];
}

/**
 * Texto de un correo renderizado con las entidades HTML ya decodificadas.
 * El inliner de CSS reescribe el HTML y no conserva la entidad de `e()`
 * (un apóstrofo sale literal, `&` como `&amp;`), así que comparar contra
 * `e($nombre)` falla con razones sociales de faker como "O'Connell".
 */
function mailText(string $html): string
{
    return html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

/**
 * Spec 014 (US6, T070, aclaraciones 30 y 34): la programación suelta no se
 * confirma sin la cuenta activa de su conductor y de su auxiliar (si lo
 * tiene). Para los tests anteriores a T070 que confirman programaciones:
 * liga a cada ficha que no la tenga una cuenta Conductor/Auxiliar de la
 * misma persona (`CollectionRouteScenario::crewAccount`).
 */
function linkScheduleCrewAccounts(TransportSchedule $schedule): void
{
    $schedule = $schedule->fresh();

    foreach (array_filter([$schedule->transport_personnel_id, $schedule->assistant_personnel_id]) as $personnelId) {
        $personnel = TransportPersonnel::query()->find($personnelId);

        if ($personnel !== null && ! CollectionRouteCrew::accountReady($personnel)) {
            CollectionRouteScenario::crewAccount($personnel);
        }
    }
}

/*
|--------------------------------------------------------------------------
| Spec 022 -- Bandeja de notificaciones
|--------------------------------------------------------------------------
*/

/** Aviso de prueba: certificado disponible. */
function inboxTestNotification(string $eventKey = 'certificate.available:abc:v1', ?Throwable $failure = null): InboxNotificationContract
{
    return new class($eventKey, $failure) implements InboxNotificationContract
    {
        public function __construct(private string $eventKey, private ?Throwable $failure) {}

        public function toInbox(): InboxMessage
        {
            if ($this->failure !== null) {
                throw $this->failure;
            }

            return new InboxMessage(
                eventCode: 'certificate.available',
                params: ['certificate_code' => 'CER-2026-000001', 'gestor' => 'Gestor Norte'],
                entityType: 'CERTIFICATE',
                entityUuid: '9b1c7c5e-6f0a-4b1e-9d1a-1c2b3d4e5f60',
                href: '/admin/certificates/9b1c7c5e-6f0a-4b1e-9d1a-1c2b3d4e5f60',
                eventKey: $this->eventKey,
            );
        }
    };
}

/** Usuario activo de `$organization` con un rol que tiene `$permissionCode`. */
function inboxUserWithPermission(Organization $organization, string $permissionCode, array $attributes = []): User
{
    $permission = Permission::query()->where('code', $permissionCode)->first() ?? Permission::factory()->create(['code' => $permissionCode]);
    $role = Role::factory()->create();
    RolePermission::query()->create(['role_id' => $role->id, 'permission_id' => $permission->id, 'is_active' => true]);
    $user = User::factory()->create(['tenant_organization_id' => $organization->id, ...$attributes]);
    UserRole::query()->create(['user_id' => $user->id, 'role_id' => $role->id, 'is_active' => true]);

    return $user;
}

/*
|--------------------------------------------------------------------------
| Spec 023 -- Administración de la bandeja de notificaciones
|--------------------------------------------------------------------------
*/

/** Siembra RBAC real y el catálogo de avisos (con sus plantillas v1). */
function nt23Seed(): void
{
    test()->seed(PermissionSeeder::class);
    test()->seed(RoleSeeder::class);
    test()->seed(RolePermissionSeeder::class);
    test()->seed(NotificationEventSeeder::class);
}

/** La organización de la plataforma del seeder real (compatible con `scrSeedCatalogs()`). */
function nt23PlatformOrganization(): Organization
{
    if (! Organization::query()->where('is_platform_tenant', true)->exists()) {
        test()->seed(OrganizationStatusSeeder::class);
        test()->seed(PlatformOrganizationSeeder::class);
    }

    return Organization::query()->where('is_platform_tenant', true)->firstOrFail();
}

/** Staff ADMINISTRADOR de EcoLink (único con acceso, FR-016). */
function nt23Staff(array $roleCodes = ['ADMINISTRADOR']): User
{
    return actorWithSeededRoles($roleCodes, nt23PlatformOrganization()->id);
}

/** ADMINISTRADOR de una organización cliente: tiene el permiso por rol pero no es staff. */
function nt23ClientAdmin(): User
{
    return actorWithSeededRoles(['ADMINISTRADOR'], Organization::factory()->create()->id);
}

/**
 * Spec 029 (FR-003): firma por la API las tres casillas del certificado con
 * el mismo actor (Clarification 3; el ADMINISTRADOR tiene las tres), en orden,
 * saltando las ya firmadas, y devuelve la última respuesta (o la primera que no sea 200).
 *
 * @param  array<string, mixed>  $body  sin `slot` ni `expected_version`
 */
function certificateSignAllHttp($test, User $actor, Certificate $certificate, array $body)
{
    $response = null;

    foreach (array_keys(CertificateSignature::SLOTS) as $slot) {
        // Las casillas ya firmadas sobre el contenido vigente (p. ej. tras un
        // reintento) no se vuelven a firmar; las de otro contenido sí (Clarification 14).
        if (! isset($body['slot']) && CertificateSignature::query()->where('certificate_id', $certificate->id)->where('slot', $slot)
            ->where('signed_content_hash', CertificateService::draftContentHash($certificate->fresh()))->exists()) {
            continue;
        }

        $response = $test->actingAs($actor)->postJson("/api/admin/certificates/{$certificate->uuid}/issue", [
            'expected_version' => $certificate->fresh()->version,
            // Spec 029 (N1): la huella del detalle que vio el firmante.
            'content_hash' => CertificateService::draftContentHash($certificate->fresh()),
            ...$body, 'slot' => $body['slot'] ?? $slot,
        ]);

        if ($response->status() !== 200 || $response->json('data.status.code') !== 'DRAFT' || isset($body['slot'])) {
            return $response;
        }
    }

    return $response;
}
