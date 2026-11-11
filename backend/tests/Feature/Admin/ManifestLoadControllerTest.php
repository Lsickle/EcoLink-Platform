<?php

use App\Models\Branch;
use App\Models\BusinessRole;
use App\Models\ManifestLoad;
use App\Models\Organization;
use App\Models\OrganizationBusinessRole;
use App\Models\OrganizationContact;
use App\Models\Person;
use App\Models\Role;
use App\Models\ServiceItemStatus;
use App\Models\TransportPersonnel;
use App\Models\TransportSchedule;
use App\Models\TransportScheduleItem;
use App\Models\TransportStatus;
use App\Models\User;
use App\Models\UserRole;
use App\Models\Vehicle;
use App\Models\Waste;
use App\Models\WasteServiceRequest;
use App\Models\WasteServiceRequestItem;
use App\Models\WasteTreatmentApproval;
use App\Models\WorkflowLog;
use Database\Seeders\BusinessRoleSeeder;
use Database\Seeders\ManifestLoadWorkflowSeeder;
use Database\Seeders\ManifestStatusSeeder;
use Database\Seeders\OrganizationStatusSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\PlatformOrganizationSeeder;
use Database\Seeders\RespelStatusSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\ServiceItemStatusSeeder;
use Database\Seeders\ServiceStatusSeeder;
use Database\Seeders\TransportScheduleWorkflowSeeder;
use Database\Seeders\TransportStatusSeeder;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;

// Módulo Manifiesto de Cargue, Fase 3 -- ManifestLoadController +
// ManifestLoadWorkflowService + ManifestLoadSignatureService. Mismo patrón de
// fixtures que TransportScheduleControllerTest (prefijo `ml`).

beforeEach(function () {
    $this->seed(OrganizationStatusSeeder::class);
    $this->seed(PlatformOrganizationSeeder::class);
    $this->seed(RoleSeeder::class);
    $this->seed(PermissionSeeder::class);
    $this->seed(RolePermissionSeeder::class);
    $this->seed(BusinessRoleSeeder::class);
    $this->seed(RespelStatusSeeder::class);
    $this->seed(ServiceStatusSeeder::class);
    $this->seed(ServiceItemStatusSeeder::class);
    $this->seed(TransportStatusSeeder::class);
    $this->seed(TransportScheduleWorkflowSeeder::class);
    $this->seed(ManifestStatusSeeder::class);
    $this->seed(ManifestLoadWorkflowSeeder::class);
});

function mlActor(array $codes = [], ?int $tenantOrganizationId = null): User
{
    $actor = User::factory()->create(['tenant_organization_id' => $tenantOrganizationId]);

    if ($codes !== []) {
        $role = Role::query()->where('code', 'LOGÍSTICA')->firstOrFail();

        UserRole::query()->create(['user_id' => $actor->id, 'role_id' => $role->id, 'is_active' => true]);
    }

    return $actor;
}

function mlPlatformStaffActor(array $codes = []): User
{
    $platform = Organization::query()->where('is_platform_tenant', true)->first()
        ?? Organization::factory()->create(['is_platform_tenant' => true]);

    return mlActor($codes, $platform->id);
}

function mlGeneratorOrganization(): Organization
{
    $organization = Organization::factory()->create();
    $generator = BusinessRole::query()->where('code', 'GENERATOR')->firstOrFail();

    OrganizationBusinessRole::query()->create([
        'organization_id' => $organization->id,
        'business_role_id' => $generator->id,
        'assigned_at' => now(),
        'is_active' => true,
    ]);

    return $organization->fresh();
}

function mlGestorOrganization(): Organization
{
    $organization = Organization::factory()->create();
    $gestor = BusinessRole::query()->where('code', 'GESTOR')->firstOrFail();

    OrganizationBusinessRole::query()->create([
        'organization_id' => $organization->id,
        'business_role_id' => $gestor->id,
        'assigned_at' => now(),
        'is_active' => true,
    ]);

    return $organization->fresh();
}

// CORREGIDO (verificación E2E, 2026-07-20): el anti-IDOR de
// `assertPersonBelongsToOrganization()` pasó a validar pertenencia vía el
// pivote real `organization_contacts` (antes usaba la columna legacy
// `people.organization_id`, que queda NULL para contactos creados por el
// flujo vigente -- bug real reproducido en vivo). Este helper crea el
// vínculo real en vez de solo setear `Person.organization_id` -- mismo
// patrón que `tpPersonInOrganization()` en `TransportPersonnelControllerTest`.
function mlPersonInOrganization(int $organizationId): Person
{
    $person = Person::factory()->create(['organization_id' => $organizationId]);

    OrganizationContact::factory()->create([
        'contact_id' => $person->id,
        'organization_id' => $organizationId,
        'is_active' => true,
    ]);

    return $person;
}

/**
 * Construye una `TransportSchedule` CONFIRMADA (irrelevante para el
 * manifiesto qué `transport_status` tenga -- ManifestLoadController no lo
 * exige, mismo criterio que la tarea no lo pide) perteneciente a `$gestor`,
 * con 1 `transport_schedule_item`, `vehicle`/`transport_personnel` propios de
 * `$gestor`, `source_branch_id = $generatorBranch`.
 *
 * @return array{0: TransportSchedule, 1: TransportScheduleItem, 2: TransportPersonnel}
 */
function mlScheduleFixture(Organization $generator, Organization $gestor, Branch $generatorBranch): array
{
    $waste = Waste::factory()->create(['organization_id' => $generator->id]);
    $approval = WasteTreatmentApproval::factory()->viable()->create([
        'organization_id' => $gestor->id,
        'waste_id' => $waste->id,
    ]);

    $serviceRequest = WasteServiceRequest::factory()->create([
        'organization_id' => $generator->id,
        'branch_id' => $generatorBranch->id,
    ]);

    $acceptedStatusId = ServiceItemStatus::query()->where('code', 'ACCEPTED')->value('id');

    $requestItem = WasteServiceRequestItem::factory()->create([
        'service_request_id' => $serviceRequest->id,
        'waste_id' => $waste->id,
        'waste_treatment_approval_id' => $approval->id,
        'item_status_id' => $acceptedStatusId,
    ]);

    $vehicle = Vehicle::factory()->create(['organization_id' => $gestor->id]);
    $personnel = TransportPersonnel::factory()->create(['organization_id' => $gestor->id]);
    $destinationBranch = Branch::factory()->create(['organization_id' => $gestor->id]);

    $borStatusId = TransportStatus::query()->where('code', 'BOR')->value('id');

    $schedule = TransportSchedule::factory()->create([
        'organization_id' => $gestor->id,
        'waste_service_request_id' => $serviceRequest->id,
        'transport_status_id' => $borStatusId,
        'source_branch_id' => $generatorBranch->id,
        'destination_branch_id' => $destinationBranch->id,
        'vehicle_id' => $vehicle->id,
        'transport_personnel_id' => $personnel->id,
    ]);

    $item = TransportScheduleItem::factory()->create([
        'transport_schedule_id' => $schedule->id,
        'waste_service_request_item_id' => $requestItem->id,
        'waste_id' => $waste->id,
        'scheduled_quantity' => 100,
    ]);

    return [$schedule->fresh(), $item, $personnel];
}


// Spec 013 (FR-003, P12, T045): el flujo viejo sigue funcionando, ahora sin
// pedir el firmante al crear y con la firma con trazo (`/signatures`). Se
// reescribieron los tests de `sign()` (firma sin trazo, retirada: 410) y los
// que leían el modelo serializado (ahora responde el presenter).

function mlSignature(): string
{
    return 'data:image/png;base64,'.base64_encode(file_get_contents(base_path('tests/Fixtures/signatures/valid.png')));
}

function mlSignRepresentative(ManifestLoad $manifest, User $actor, int $personId)
{
    return test()->actingAs($actor)->postJson("/api/admin/manifest-loads/{$manifest->id}/signatures", [
        'expected_version' => $manifest->fresh()->version, 'role' => 'GENERATOR_REPRESENTATIVE', 'person_id' => $personId, 'signature_png' => mlSignature(),
        'content_hash' => $manifest->fresh()->content_hash,
    ]);
}

function mlSignDriver(ManifestLoad $manifest, User $actor)
{
    return test()->actingAs($actor)->postJson("/api/admin/manifest-loads/{$manifest->id}/signatures", [
        'expected_version' => $manifest->fresh()->version, 'role' => 'DRIVER', 'signature_png' => mlSignature(),
    ]);
}

// ---- store(): creación válida + anti-IDOR ----

test('FR-003: store crea la cabecera en DRAFT + items con las cantidades programadas (P12); el firmante ya no se pide', function () {
    Storage::fake('manifests');
    $generator = mlGeneratorOrganization();
    $gestor = mlGestorOrganization();
    $branch = Branch::factory()->create(['organization_id' => $generator->id]);
    [$schedule, $item, $personnel] = mlScheduleFixture($generator, $gestor, $branch);
    $actor = mlActor(['manifest_loads.create'], $gestor->id);

    $response = $this->actingAs($actor)->postJson('/api/admin/manifest-loads', ['transport_schedule_id' => $schedule->id])->assertCreated();

    $manifest = ManifestLoad::query()->findOrFail($response->json('manifest_load.id'));
    $response->assertJsonPath('manifest_load.status.code', 'DRAFT')
        ->assertJsonPath('manifest_load.carrier.id', $gestor->id)
        ->assertJsonPath('manifest_load.branch.id', $branch->id);

    expect($manifest->carrier_organization_id)->toBe($gestor->id)
        ->and($manifest->generator_branch_id)->toBe($branch->id)
        ->and($manifest->vehicle_id)->toBe($schedule->vehicle_id)
        ->and($manifest->transport_personnel_id)->toBe($schedule->transport_personnel_id)
        ->and($manifest->driver_signer_person_id)->toBe($personnel->person_id)
        ->and($manifest->generator_signer_person_id)->toBeNull()
        ->and($manifest->manifest_number)->toMatch('/^MAN-\d{4}-000001$/')
        ->and($manifest->items()->sole()->waste_id)->toBe($item->waste_id)
        ->and((float) $manifest->items()->sole()->declared_quantity)->toBe(100.0);
});

test('FR-003: si llega generator_signer_person_id se ignora', function () {
    $generator = mlGeneratorOrganization();
    $gestor = mlGestorOrganization();
    $branch = Branch::factory()->create(['organization_id' => $generator->id]);
    [$schedule] = mlScheduleFixture($generator, $gestor, $branch);
    $actor = mlActor(['manifest_loads.create'], $gestor->id);

    $this->actingAs($actor)->postJson('/api/admin/manifest-loads', [
        'transport_schedule_id' => $schedule->id,
        'generator_signer_person_id' => mlPersonInOrganization($gestor->id)->id,
    ])->assertCreated();

    expect(ManifestLoad::query()->sole()->generator_signer_person_id)->toBeNull();
});

test('store rechaza un actor que NO pertenece a la organización dueña del transport_schedule (anti-IDOR)', function () {
    $generator = mlGeneratorOrganization();
    $gestor = mlGestorOrganization();
    $foreignGestor = mlGestorOrganization();
    $branch = Branch::factory()->create(['organization_id' => $generator->id]);
    [$schedule] = mlScheduleFixture($generator, $gestor, $branch);
    $actor = mlActor(['manifest_loads.create'], $foreignGestor->id);

    $this->actingAs($actor)->postJson('/api/admin/manifest-loads', ['transport_schedule_id' => $schedule->id])->assertForbidden();

    expect(ManifestLoad::query()->count())->toBe(0);
});

// ---- generate(): DRAFT -> GENERATED ----

test('generate() transiciona DRAFT->GENERATED con la instantánea y escribe un WorkflowLog', function () {
    $generator = mlGeneratorOrganization();
    $gestor = mlGestorOrganization();
    $branch = Branch::factory()->create(['organization_id' => $generator->id]);
    [$schedule] = mlScheduleFixture($generator, $gestor, $branch);
    $actor = mlActor(['manifest_loads.create', 'manifest_loads.update'], $gestor->id);

    $response = $this->actingAs($actor)->postJson('/api/admin/manifest-loads', ['transport_schedule_id' => $schedule->id])->assertCreated();
    $manifest = ManifestLoad::query()->findOrFail($response->json('manifest_load.id'));

    $this->actingAs($actor)->postJson("/api/admin/manifest-loads/{$manifest->id}/generate")
        ->assertOk()
        ->assertJsonPath('manifest_load.status.code', 'GENERATED');

    $log = WorkflowLog::query()->where('process_type', 'MANIFEST_LOAD')->where('process_id', $manifest->id)->where('new_status', 'GENERATED')->first();

    expect($log)->not->toBeNull()
        ->and($log->previous_status)->toBe('DRAFT')
        ->and($log->tenant_organization_id)->toBe($gestor->id)
        ->and($manifest->fresh()->content_snapshot['lines'][0]['quantity'])->toBe('100.000')
        ->and($manifest->fresh()->content_hash)->toHaveLength(64);
});

test('generate() rechaza generar un manifiesto que ya está Generado', function () {
    [$manifest, , $gestor] = mlGeneratedManifestFixture();
    $actor = mlActor(['manifest_loads.update'], $gestor->id);

    $this->actingAs($actor)->postJson("/api/admin/manifest-loads/{$manifest->id}/generate")
        ->assertUnprocessable()
        ->assertJsonValidationErrors('manifest_status');
});

// ---- firmas (spec 013) ----

/**
 * @return array{0: ManifestLoad, 1: Organization, 2: Organization}
 */
function mlGeneratedManifestFixture(): array
{
    $generator = mlGeneratorOrganization();
    $gestor = mlGestorOrganization();
    $branch = Branch::factory()->create(['organization_id' => $generator->id]);
    [$schedule] = mlScheduleFixture($generator, $gestor, $branch);
    $actor = mlActor(['manifest_loads.create', 'manifest_loads.update'], $gestor->id);

    $response = test()->actingAs($actor)->postJson('/api/admin/manifest-loads', ['transport_schedule_id' => $schedule->id])->assertCreated();

    $manifest = ManifestLoad::query()->findOrFail($response->json('manifest_load.id'));
    test()->actingAs($actor)->postJson("/api/admin/manifest-loads/{$manifest->id}/generate")->assertOk();

    return [$manifest->fresh(), $generator, $gestor];
}

test('FR-003: firma con trazo del encargado y del conductor deja SIGNED con PDF (encargado primero)', function () {
    Storage::fake('manifests');
    Notification::fake();
    [$manifest, $generator, $gestor] = mlGeneratedManifestFixture();
    $carrierActor = mlActor(['manifest_loads.sign'], $gestor->id);

    mlSignRepresentative($manifest, $carrierActor, mlPersonInOrganization($generator->id)->id)
        ->assertOk()->assertJsonPath('manifest_load.status.code', 'PARTIALLY_SIGNED');
    mlSignDriver($manifest, $carrierActor)
        ->assertOk()->assertJsonPath('manifest_load.status.code', 'SIGNED')->assertJsonPath('manifest_load.document.pdf_available', true);

    $logs = WorkflowLog::query()->where('process_type', 'MANIFEST_LOAD')->where('process_id', $manifest->id)->orderBy('id')->get();
    expect($logs)->toHaveCount(3)
        ->and($logs[1]->new_status)->toBe('PARTIALLY_SIGNED')
        ->and($logs[2]->new_status)->toBe('SIGNED');

    $this->actingAs($carrierActor)->get("/api/admin/manifest-loads/{$manifest->id}/pdf")->assertOk();
});

test('firmas: un rol repetido -> 422', function () {
    Storage::fake('manifests');
    [$manifest, $generator, $gestor] = mlGeneratedManifestFixture();
    $carrierActor = mlActor(['manifest_loads.sign'], $gestor->id);
    $contact = mlPersonInOrganization($generator->id);

    mlSignRepresentative($manifest, $carrierActor, $contact->id)->assertOk();
    mlSignRepresentative($manifest, $carrierActor, $contact->id)->assertUnprocessable()->assertJsonValidationErrors('role');
});

test('firmas: otra organización (Generador o Gestor ajeno) -> 403', function () {
    Storage::fake('manifests');
    [$manifest, $generator] = mlGeneratedManifestFixture();
    $contact = mlPersonInOrganization($generator->id);

    mlSignRepresentative($manifest, mlActor(['manifest_loads.sign'], mlGeneratorOrganization()->id), $contact->id)->assertForbidden();
    mlSignDriver($manifest, mlActor(['manifest_loads.sign'], mlGestorOrganization()->id))->assertForbidden();
});

test('firmas: un manifiesto todavía en DRAFT no se firma', function () {
    Storage::fake('manifests');
    $generator = mlGeneratorOrganization();
    $gestor = mlGestorOrganization();
    $branch = Branch::factory()->create(['organization_id' => $generator->id]);
    [$schedule] = mlScheduleFixture($generator, $gestor, $branch);
    $actor = mlActor(['manifest_loads.create', 'manifest_loads.sign'], $gestor->id);

    $response = $this->actingAs($actor)->postJson('/api/admin/manifest-loads', ['transport_schedule_id' => $schedule->id])->assertCreated();
    $manifest = ManifestLoad::query()->findOrFail($response->json('manifest_load.id'));

    mlSignRepresentative($manifest, $actor, mlPersonInOrganization($generator->id)->id)
        ->assertUnprocessable()->assertJsonValidationErrors('manifest_status');
});

// ---- startTransit(): RN-193 ----

test('startTransit() rechaza (422) mientras falte cualquiera de las 2 firmas (RN-193)', function () {
    Storage::fake('manifests');
    [$manifest, $generator, $gestor] = mlGeneratedManifestFixture();
    $carrierActor = mlActor(['manifest_loads.sign', 'manifest_loads.update'], $gestor->id);

    mlSignRepresentative($manifest, $carrierActor, mlPersonInOrganization($generator->id)->id)->assertOk();

    $this->actingAs($carrierActor)->postJson("/api/admin/manifest-loads/{$manifest->id}/start-transit")
        ->assertUnprocessable()
        ->assertJsonValidationErrors('manifest_status');
});

test('startTransit() transiciona Signed->InTransit una vez completadas AMBAS firmas', function () {
    Storage::fake('manifests');
    Notification::fake();
    [$manifest, $generator, $gestor] = mlGeneratedManifestFixture();
    $carrierActor = mlActor(['manifest_loads.sign', 'manifest_loads.update'], $gestor->id);

    mlSignRepresentative($manifest, $carrierActor, mlPersonInOrganization($generator->id)->id)->assertOk();
    mlSignDriver($manifest, $carrierActor)->assertOk();

    $this->actingAs($carrierActor)->postJson("/api/admin/manifest-loads/{$manifest->id}/start-transit")
        ->assertOk()
        ->assertJsonPath('manifest_load.status.code', 'IN_TRANSIT');
});

// ---- cancel(): solo desde Generated/PartiallySigned ----

test('cancel() alcanzable desde Generated y escribe WorkflowLog', function () {
    [$manifest, , $gestor] = mlGeneratedManifestFixture();
    $actor = mlActor(['manifest_loads.cancel'], $gestor->id);

    $this->actingAs($actor)->postJson("/api/admin/manifest-loads/{$manifest->id}/cancel")
        ->assertOk()
        ->assertJsonPath('manifest_load.status.code', 'CANCELLED');

    $log = WorkflowLog::query()->where('process_type', 'MANIFEST_LOAD')->where('process_id', $manifest->id)->where('new_status', 'CANCELLED')->first();

    expect($log)->not->toBeNull()->and($log->previous_status)->toBe('GENERATED');
});

test('cancel() alcanzable desde PartiallySigned', function () {
    Storage::fake('manifests');
    [$manifest, $generator, $gestor] = mlGeneratedManifestFixture();
    $carrierActor = mlActor(['manifest_loads.sign', 'manifest_loads.cancel'], $gestor->id);

    mlSignRepresentative($manifest, $carrierActor, mlPersonInOrganization($generator->id)->id)->assertOk();

    $this->actingAs($carrierActor)->postJson("/api/admin/manifest-loads/{$manifest->id}/cancel")
        ->assertOk()
        ->assertJsonPath('manifest_load.status.code', 'CANCELLED');
});

test('cancel() RECHAZA (422) desde Signed (transición inexistente)', function () {
    Storage::fake('manifests');
    Notification::fake();
    [$manifest, $generator, $gestor] = mlGeneratedManifestFixture();
    $carrierActor = mlActor(['manifest_loads.sign', 'manifest_loads.cancel'], $gestor->id);

    mlSignRepresentative($manifest, $carrierActor, mlPersonInOrganization($generator->id)->id)->assertOk();
    mlSignDriver($manifest, $carrierActor)->assertOk();

    $this->actingAs($carrierActor)->postJson("/api/admin/manifest-loads/{$manifest->id}/cancel")
        ->assertUnprocessable()
        ->assertJsonValidationErrors('manifest_status');
});

test('cancel() RECHAZA (422) desde Draft (transición inexistente, RN de esta tarea)', function () {
    $generator = mlGeneratorOrganization();
    $gestor = mlGestorOrganization();
    $branch = Branch::factory()->create(['organization_id' => $generator->id]);
    [$schedule] = mlScheduleFixture($generator, $gestor, $branch);
    $actor = mlActor(['manifest_loads.create', 'manifest_loads.cancel'], $gestor->id);

    $response = $this->actingAs($actor)->postJson('/api/admin/manifest-loads', ['transport_schedule_id' => $schedule->id])->assertCreated();
    $manifest = ManifestLoad::query()->findOrFail($response->json('manifest_load.id'));

    $this->actingAs($actor)->postJson("/api/admin/manifest-loads/{$manifest->id}/cancel")
        ->assertUnprocessable()
        ->assertJsonValidationErrors('manifest_status');
});

// ---- store(): unicidad de manifiesto activo por transport_schedule_id ----

test('store() rechaza (422) un segundo manifiesto para el mismo transport_schedule_id mientras exista uno ACTIVO', function () {
    $generator = mlGeneratorOrganization();
    $gestor = mlGestorOrganization();
    $branch = Branch::factory()->create(['organization_id' => $generator->id]);
    [$schedule] = mlScheduleFixture($generator, $gestor, $branch);
    $actor = mlActor(['manifest_loads.create'], $gestor->id);

    $this->actingAs($actor)->postJson('/api/admin/manifest-loads', ['transport_schedule_id' => $schedule->id])->assertCreated();
    $this->actingAs($actor)->postJson('/api/admin/manifest-loads', ['transport_schedule_id' => $schedule->id])
        ->assertUnprocessable()->assertJsonValidationErrors('transport_schedule_id');

    expect(ManifestLoad::query()->where('transport_schedule_id', $schedule->id)->count())->toBe(1);
});

test('store() SÍ permite crear un manifiesto de reemplazo si el anterior para la misma programación fue CANCELLED; P5: toma el siguiente número', function () {
    $generator = mlGeneratorOrganization();
    $gestor = mlGestorOrganization();
    $branch = Branch::factory()->create(['organization_id' => $generator->id]);
    [$schedule] = mlScheduleFixture($generator, $gestor, $branch);
    $actor = mlActor(['manifest_loads.create', 'manifest_loads.update', 'manifest_loads.cancel'], $gestor->id);

    $first = $this->actingAs($actor)->postJson('/api/admin/manifest-loads', ['transport_schedule_id' => $schedule->id])->assertCreated();
    $firstManifest = ManifestLoad::query()->findOrFail($first->json('manifest_load.id'));
    $this->actingAs($actor)->postJson("/api/admin/manifest-loads/{$firstManifest->id}/generate")->assertOk();
    $this->actingAs($actor)->postJson("/api/admin/manifest-loads/{$firstManifest->id}/cancel")->assertOk()->assertJsonPath('manifest_load.status.code', 'CANCELLED');

    expect($firstManifest->fresh()->is_active)->toBeFalse();

    $second = $this->actingAs($actor)->postJson('/api/admin/manifest-loads', ['transport_schedule_id' => $schedule->id])->assertCreated();

    expect(ManifestLoad::query()->where('transport_schedule_id', $schedule->id)->count())->toBe(2)
        ->and(ManifestLoad::query()->where('transport_schedule_id', $schedule->id)->where('is_active', true)->count())->toBe(1)
        ->and($second->json('manifest_load.manifest_number'))->toEndWith('-000002');
});

// ---- index()/show(): aislamiento ----

test('index(): la organización Transportadora y la Generadora ven el manifiesto; una tercera organización no', function () {
    [$manifest, $generator, $gestor] = mlGeneratedManifestFixture();

    expect($this->actingAs(mlActor(['manifest_loads.read'], $gestor->id))->getJson('/api/admin/manifest-loads')->assertOk()->json('total'))->toBe(1)
        ->and($this->actingAs(mlActor(['manifest_loads.read'], $generator->id))->getJson('/api/admin/manifest-loads')->assertOk()->json('total'))->toBe(1)
        ->and($this->actingAs(mlActor(['manifest_loads.read'], mlGestorOrganization()->id))->getJson('/api/admin/manifest-loads')->assertOk()->json('total'))->toBe(0);
});

test('show(): una organización ajena recibe 403 (IDOR)', function () {
    [$manifest] = mlGeneratedManifestFixture();

    $this->actingAs(mlActor(['manifest_loads.read'], mlGestorOrganization()->id))->getJson("/api/admin/manifest-loads/{$manifest->id}")->assertForbidden();
});

test('show(): el Generador (solo lectura) SÍ puede ver el manifiesto pero NO gestionar transiciones', function () {
    [$manifest, $generator] = mlGeneratedManifestFixture();

    $this->actingAs(mlActor(['manifest_loads.read'], $generator->id))->getJson("/api/admin/manifest-loads/{$manifest->id}")->assertOk();
    $this->actingAs(mlActor(['manifest_loads.update'], $generator->id))->postJson("/api/admin/manifest-loads/{$manifest->id}/generate")->assertForbidden();
});

// ---- LOGÍSTICA real (RolePermissionSeeder de producción) ----

test('un actor con SOLO el rol LOGÍSTICA real completa store->generate->firma encargado->firma conductor->startTransit', function () {
    Storage::fake('manifests');
    Notification::fake();
    $generator = mlGeneratorOrganization();
    $gestor = mlGestorOrganization();
    $branch = Branch::factory()->create(['organization_id' => $generator->id]);
    [$schedule] = mlScheduleFixture($generator, $gestor, $branch);

    $carrierActor = mlActor(['manifest_loads.create'], $gestor->id);
    $generatorActor = mlActor(['manifest_loads.sign'], $generator->id);

    expect($carrierActor->hasRole('LOGÍSTICA'))->toBeTrue()
        ->and($carrierActor->hasRole('ADMINISTRADOR'))->toBeFalse();

    $response = $this->actingAs($carrierActor)->postJson('/api/admin/manifest-loads', ['transport_schedule_id' => $schedule->id])->assertCreated();
    $manifest = ManifestLoad::query()->findOrFail($response->json('manifest_load.id'));

    $this->actingAs($carrierActor)->postJson("/api/admin/manifest-loads/{$manifest->id}/generate")
        ->assertOk()->assertJsonPath('manifest_load.status.code', 'GENERATED');

    // P9: el encargado firma de forma remota desde la cuenta del Generador.
    // Cuarta ronda: la remota es a nombre propio (persona del usuario) y lleva la huella.
    $ownPerson = mlPersonInOrganization($generator->id);
    $generatorActor->forceFill(['person_id' => $ownPerson->id])->save();
    mlSignRepresentative($manifest, $generatorActor, $ownPerson->id)
        ->assertOk()->assertJsonPath('manifest_load.status.code', 'PARTIALLY_SIGNED')
        ->assertJsonPath('manifest_load.signatures.0.capture_mode', 'REMOTE');

    mlSignDriver($manifest, $carrierActor)->assertOk()->assertJsonPath('manifest_load.status.code', 'SIGNED');

    $this->actingAs($carrierActor)->postJson("/api/admin/manifest-loads/{$manifest->id}/start-transit")
        ->assertOk()->assertJsonPath('manifest_load.status.code', 'IN_TRANSIT');
});
