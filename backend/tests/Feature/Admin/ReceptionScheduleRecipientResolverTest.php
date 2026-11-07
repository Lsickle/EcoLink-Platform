<?php

use App\Models\Branch;
use App\Models\Organization;
use App\Models\PlantReceptionScheduleNotificationRecipient as Recipient;
use App\Models\TransportPersonnel;
use App\Models\UnloadRequest;
use App\Models\User;
use App\Services\ReceptionScheduleRecipientResolver;
use App\Services\UserProvisioningService;
use Database\Seeders\OrganizationStatusSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\PlatformOrganizationSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\UnloadRequestStatusSeeder;
use Illuminate\Support\Facades\DB;

// Spec 010 (research R4, decisiones 9, 10 y 14): a quién le llega el correo
// de "Notificar agendamiento". El Generador es la organización dueña de la
// sede de origen de la solicitud. Prefijo `rsr`.

beforeEach(function () {
    $this->seed(OrganizationStatusSeeder::class);
    $this->seed(PlatformOrganizationSeeder::class);
    $this->seed(RoleSeeder::class);
    $this->seed(PermissionSeeder::class);
    $this->seed(RolePermissionSeeder::class);
    $this->seed(UnloadRequestStatusSeeder::class);
});

/** Usuario activo con los roles de sistema indicados y el correo dado. */
function rsrUser(Organization $organization, array $roleCodes, string $email): User
{
    $user = actorWithSeededRoles($roleCodes, $organization->id);
    $user->forceFill(['email' => $email])->save();

    return $user;
}

/**
 * Solicitud de autotransporte del Generador hacia la sede de un Gestor; con
 * `$intermediary`, la cadena Generador -> Subgestor -> sede del Gestor.
 *
 * @return array{request: UnloadRequest, generator: Organization, gestor: Organization}
 */
function rsrRequest(array $overrides = [], ?Organization $intermediary = null, string $modality = UnloadRequest::MODALITY_SELF_TRANSPORT): array
{
    $generator = Organization::factory()->create();
    $gestor = Organization::factory()->create();

    $request = UnloadRequest::factory()->create([
        'tenant_organization_id' => $generator->id,
        'carrier_organization_id' => $modality === UnloadRequest::MODALITY_SELF_TRANSPORT ? $generator->id : $gestor->id,
        'origin_branch_id' => Branch::factory()->create(['organization_id' => $generator->id])->id,
        'receiving_branch_id' => Branch::factory()->create(['organization_id' => $gestor->id])->id,
        'service_modality' => $modality,
        ...$overrides,
    ]);
    $request->forceFill(['target_organization_id' => $intermediary?->id ?? $gestor->id])->save();

    return ['request' => $request->fresh(), 'generator' => $generator, 'gestor' => $gestor];
}

/** @return array<string, string> correo => origen */
function rsrResolve(UnloadRequest $request): array
{
    return ReceptionScheduleRecipientResolver::resolve($request)
        ->mapWithKeys(fn (array $recipient) => [$recipient['email'] => $recipient['source']])
        ->all();
}

test('spec 010 decisión 9: creador, Logística y Administrador activos del Generador, cada uno con su origen', function () {
    ['request' => $request, 'generator' => $generator] = rsrRequest();
    $creator = rsrUser($generator, [], 'creador@generador.co');
    $request->forceFill(['created_by' => $creator->id])->save();
    $logistics = rsrUser($generator, ['LOGÍSTICA'], 'logistica@generador.co');
    rsrUser($generator, ['ADMINISTRADOR'], 'admin@generador.co');
    // Operaciones del Generador no está en la decisión 9.
    rsrUser($generator, ['OPERACIONES'], 'operaciones@generador.co');

    $recipients = ReceptionScheduleRecipientResolver::resolve($request->fresh());

    expect(rsrResolve($request->fresh()))->toBe([
        'creador@generador.co' => Recipient::SOURCE_CREATOR,
        'logistica@generador.co' => Recipient::SOURCE_LOGISTICS,
        'admin@generador.co' => Recipient::SOURCE_ADMIN,
    ])
        ->and($recipients->firstWhere('email', 'logistica@generador.co')['user_id'])->toBe($logistics->id);
});

test('spec 010 R4: el conductor asignado recibe el correo si tiene correo', function () {
    ['request' => $request, 'generator' => $generator] = rsrRequest();
    $driver = TransportPersonnel::factory()->create(['organization_id' => $generator->id]);
    $driver->person->forceFill(['email' => 'conductor@correo.co'])->save();
    $request->forceFill(['transport_personnel_id' => $driver->id])->save();

    $recipients = ReceptionScheduleRecipientResolver::resolve($request->fresh());

    expect(rsrResolve($request->fresh()))->toBe(['conductor@correo.co' => Recipient::SOURCE_DRIVER])
        ->and($recipients->first()['user_id'])->toBeNull();
});

test('spec 010 R4: el conductor sin correo o inactivo no recibe nada', function () {
    ['request' => $request, 'generator' => $generator] = rsrRequest();
    $driver = TransportPersonnel::factory()->create(['organization_id' => $generator->id]);
    $driver->person->forceFill(['email' => null])->save();
    $request->forceFill(['transport_personnel_id' => $driver->id])->save();

    expect(rsrResolve($request->fresh()))->toBe([]);

    $driver->person->forceFill(['email' => 'conductor@correo.co', 'is_active' => false])->save();

    expect(rsrResolve($request->fresh()))->toBe([]);
});

test('spec 010 decisiones 10 y 14: en la cadena reciben Logística, Administrador y Operaciones del Subgestor', function () {
    $subgestor = Organization::factory()->create();
    ['request' => $request] = rsrRequest([], $subgestor);
    rsrUser($subgestor, ['LOGÍSTICA'], 'logistica@subgestor.co');
    rsrUser($subgestor, ['ADMINISTRADOR'], 'admin@subgestor.co');
    rsrUser($subgestor, ['OPERACIONES'], 'operaciones@subgestor.co');

    expect(rsrResolve($request))->toBe([
        'logistica@subgestor.co' => Recipient::SOURCE_INTERMEDIARY,
        'admin@subgestor.co' => Recipient::SOURCE_INTERMEDIARY,
        'operaciones@subgestor.co' => Recipient::SOURCE_INTERMEDIARY,
    ]);
});

test('spec 010 R4: sin cadena, los usuarios del Gestor receptor no reciben el correo', function () {
    ['request' => $request, 'gestor' => $gestor] = rsrRequest();
    rsrUser($gestor, ['LOGÍSTICA', 'ADMINISTRADOR', 'OPERACIONES'], 'planta@gestor.co');

    expect(rsrResolve($request))->toBe([]);
});

test('spec 010 FR-014: sin direcciones repetidas (sin distinguir mayúsculas); gana el primer origen', function () {
    ['request' => $request, 'generator' => $generator] = rsrRequest();
    $creator = rsrUser($generator, ['LOGÍSTICA', 'ADMINISTRADOR'], 'Ana@Generador.co');
    $request->forceFill(['created_by' => $creator->id])->save();
    // `users.email` se guarda en minúsculas y es único: la repetición
    // viene de un mismo usuario en varios orígenes y del correo del conductor.
    $driver = TransportPersonnel::factory()->create(['organization_id' => $generator->id]);
    $driver->person->forceFill(['email' => 'ANA@generador.co'])->save();
    $request->forceFill(['transport_personnel_id' => $driver->id])->save();

    expect(rsrResolve($request->fresh()))->toBe(['ana@generador.co' => Recipient::SOURCE_CREATOR]);
});

test('spec 010 R4: se descartan los correos de relleno y los usuarios inactivos', function () {
    ['request' => $request, 'generator' => $generator] = rsrRequest();
    rsrUser($generator, ['LOGÍSTICA'], 'sin-correo-1@'.UserProvisioningService::PLACEHOLDER_EMAIL_DOMAIN);
    rsrUser($generator, ['ADMINISTRADOR'], 'inactivo@generador.co')->forceFill(['is_active' => false])->save();
    $driver = TransportPersonnel::factory()->create(['organization_id' => $generator->id]);
    $driver->person->forceFill(['email' => 'x@'.UserProvisioningService::PLACEHOLDER_EMAIL_DOMAIN])->save();
    $request->forceFill(['transport_personnel_id' => $driver->id])->save();

    expect(rsrResolve($request->fresh()))->toBe([]);
});

test('spec 010 R4: en recolección, el creador del Gestor no entra; sí los del Generador real', function () {
    ['request' => $request, 'generator' => $generator, 'gestor' => $gestor] = rsrRequest([], null, UnloadRequest::MODALITY_COLLECTION);
    $gestorCreator = rsrUser($gestor, ['LOGÍSTICA'], 'creador@gestor.co');
    $request->forceFill(['created_by' => $gestorCreator->id])->save();
    rsrUser($generator, ['LOGÍSTICA'], 'logistica@generador.co');

    expect(rsrResolve($request->fresh()))->toBe(['logistica@generador.co' => Recipient::SOURCE_LOGISTICS]);
});

test('spec 010 R4: User::activeUsersInOrganizationWithRoles ignora roles inactivos o vencidos', function () {
    $organization = Organization::factory()->create();
    $active = rsrUser($organization, ['LOGÍSTICA'], 'activa@org.co');
    $expired = rsrUser($organization, ['LOGÍSTICA'], 'vencida@org.co');
    DB::table('user_roles')->where('user_id', $expired->id)->update(['expires_at' => now()->subDay()]);
    rsrUser(Organization::factory()->create(), ['LOGÍSTICA'], 'otra@org.co');

    expect(User::activeUsersInOrganizationWithRoles($organization->id, ['LOGÍSTICA'])->pluck('id')->all())->toBe([$active->id]);
});
