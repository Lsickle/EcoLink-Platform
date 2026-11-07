<?php

use App\Models\Branch;
use App\Models\BranchTreatment;
use App\Models\BusinessRole;
use App\Models\File;
use App\Models\GenerationFrequency;
use App\Models\GeneratorGestorRelationship;
use App\Models\GeneratorSubgestorRelationship;
use App\Models\HazardCharacteristic;
use App\Models\MeasurementUnit;
use App\Models\Organization;
use App\Models\OrganizationBusinessRole;
use App\Models\Permission;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\SecurityLog;
use App\Models\UnCode;
use App\Models\User;
use App\Models\UserRole;
use App\Models\Waste;
use App\Models\WasteCategory;
use App\Models\WasteOperationalStatus;
use App\Models\WasteStream;
use App\Models\WasteTreatmentApproval;
use App\Models\WasteType;
use App\Notifications\WasteRejectedNotification;
use Database\Seeders\MeasurementUnitSeeder;
use Database\Seeders\OrganizationStatusSeeder;
use Database\Seeders\PlatformOrganizationSeeder;
use Database\Seeders\RespelStatusSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\WasteOperationalStatusSeeder;
use Database\Seeders\WasteTypeSeeder;
use Database\Seeders\WorkflowSeeder;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;

// Núcleo del Módulo Residuos (declaración + clasificación). Acceso DUAL,
// mismo patrón exacto que Sedes/Vehículos/Tratamientos por Sede -- ver
// Waste::isAccessibleBy()/WastePolicy. SIN restricción de business_role
// (confirmado por el usuario: "cualquier rol de negocio puede registrar
// residuos").

function wasteActor(array $codes = [], ?int $tenantOrganizationId = null): User
{
    $actor = User::factory()->create(['tenant_organization_id' => $tenantOrganizationId]);

    if ($codes !== []) {
        $role = Role::factory()->create();

        foreach ($codes as $code) {
            $permission = Permission::query()->firstOrCreate(['code' => $code], [
                'name' => $code, 'module' => explode('.', $code)[0], 'action' => explode('.', $code)[1] ?? $code,
                'scope' => 'tenant', 'is_system' => true, 'is_active' => true,
            ]);
            RolePermission::query()->create(['role_id' => $role->id, 'permission_id' => $permission->id, 'is_active' => true]);
        }

        UserRole::query()->create(['user_id' => $actor->id, 'role_id' => $role->id, 'is_active' => true]);
    }

    return $actor;
}

function wastePlatformStaffActor(array $codes = []): User
{
    $platform = Organization::query()->where('is_platform_tenant', true)->first()
        ?? Organization::factory()->create(['is_platform_tenant' => true]);

    return wasteActor($codes, $platform->id);
}

const WASTE_ALL_PERMISSIONS = ['wastes.read', 'wastes.create', 'wastes.update', 'wastes.activate', 'wastes.deactivate'];
const WASTE_WORKFLOW_PERMISSIONS = ['wastes.submit', 'wastes.review', 'wastes.classify', 'wastes.reject'];

// Defaults de aplicación de WasteController::store() (OPERATIONAL/KG/ACTIVE)
// -- necesarios en CUALQUIER test que llame a store() sin enviar
// waste_type_id/measurement_unit_id/operational_status_id explícitos.
// item 17/D-WF-02: RespelStatusSeeder (+ dependencias) necesario en CUALQUIER
// test que cree una WasteTreatmentApproval -- `technical_status`/
// `commercial_status` ya no son VARCHAR libres, resuelven su FK real
// (`technical_status_id`/`commercial_status_id`) contra este catálogo.
beforeEach(function () {
    WasteType::query()->firstOrCreate(['code' => 'OPERATIONAL'], ['name' => 'Operacional', 'is_system' => true, 'is_active' => true]);
    MeasurementUnit::query()->firstOrCreate(['code' => 'KG'], ['name' => 'Kilogramo', 'is_system' => true, 'is_active' => true]);
    WasteOperationalStatus::query()->firstOrCreate(['code' => 'ACTIVE'], ['name' => 'Activo', 'is_system' => true, 'is_active' => true]);
    $this->seed(OrganizationStatusSeeder::class);
    $this->seed(PlatformOrganizationSeeder::class);
    $this->seed(RespelStatusSeeder::class);
});

// ---- Aislamiento tenant vs. platform staff ----

test('todos los endpoints devuelven 403 sin el permiso wastes.* correspondiente', function () {
    $organization = Organization::factory()->create();
    $waste = Waste::factory()->create(['organization_id' => $organization->id]);
    $actor = wasteActor([], $organization->id);

    $this->actingAs($actor)->getJson('/api/admin/wastes')->assertForbidden();
    $this->actingAs($actor)->postJson('/api/admin/wastes', [])->assertForbidden();
    $this->actingAs($actor)->getJson("/api/admin/wastes/{$waste->id}")->assertForbidden();
    $this->actingAs($actor)->putJson("/api/admin/wastes/{$waste->id}", [])->assertForbidden();
    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/activate")->assertForbidden();
    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/deactivate")->assertForbidden();
    $this->actingAs($actor)->getJson("/api/admin/wastes/{$waste->id}/activity")->assertForbidden();
    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/submit")->assertForbidden();
    // start-review/classify se retiraron (decisión 2026-11-05): ver el test de 404.
    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/reject", ['reason' => 'x'])->assertForbidden();
});

test('un admin de tenant con permiso NO puede ver/editar residuos de OTRA organización', function () {
    $ownOrganization = Organization::factory()->create();
    $otherOrganization = Organization::factory()->create();
    $foreignWaste = Waste::factory()->create(['organization_id' => $otherOrganization->id]);

    $actor = wasteActor(WASTE_ALL_PERMISSIONS, $ownOrganization->id);

    $this->actingAs($actor)->getJson("/api/admin/wastes/{$foreignWaste->id}")->assertForbidden();
    $this->actingAs($actor)->putJson("/api/admin/wastes/{$foreignWaste->id}", ['name' => 'Hackeado'])->assertForbidden();
    $this->actingAs($actor)->postJson("/api/admin/wastes/{$foreignWaste->id}/activate")->assertForbidden();
    $this->actingAs($actor)->postJson("/api/admin/wastes/{$foreignWaste->id}/deactivate")->assertForbidden();
});

test('platform staff SÍ puede ver/editar residuos de CUALQUIER organización', function () {
    $organization = Organization::factory()->create();
    $waste = Waste::factory()->create(['organization_id' => $organization->id]);

    $actor = wastePlatformStaffActor(WASTE_ALL_PERMISSIONS);

    $this->actingAs($actor)->getJson("/api/admin/wastes/{$waste->id}")->assertOk();
    $this->actingAs($actor)->putJson("/api/admin/wastes/{$waste->id}", ['name' => 'Modificado'])->assertOk();
});

test('index acota el listado a la organización del actor cuando NO es platform staff, e ignora organization_id del query', function () {
    $ownOrganization = Organization::factory()->create();
    $otherOrganization = Organization::factory()->create();

    $ownWaste = Waste::factory()->create(['organization_id' => $ownOrganization->id]);
    $foreignWaste = Waste::factory()->create(['organization_id' => $otherOrganization->id]);

    $actor = wasteActor(['wastes.read'], $ownOrganization->id);

    $response = $this->actingAs($actor)
        ->getJson("/api/admin/wastes?organization_id={$otherOrganization->id}")
        ->assertOk();

    $ids = collect($response->json('data'))->pluck('id');
    expect($ids)->toContain($ownWaste->id)->not->toContain($foreignWaste->id);
});

// Gap de contrato encontrado por el agente de frontend (wizard de
// Solicitudes de Servicio, Paso 2): Waste::scopeWithViableTreatment() ya
// existía en el modelo, pero index() nunca lo exponía como filtro --
// obligaba a un workaround N+1 en el cliente. `with_viable_treatment=1`
// aplica el scope (ambos ejes de AL MENOS una aprobación activa en
// APPROVED); sin el filtro, el comportamiento es el mismo de siempre.
test('index filtra por with_viable_treatment cuando se pide, sin alterar el aislamiento de organización', function () {
    $organization = Organization::factory()->create();
    $actor = wasteActor(['wastes.read'], $organization->id);

    $wasteWithViableTreatment = Waste::factory()->create(['organization_id' => $organization->id]);
    WasteTreatmentApproval::factory()->viable()->create([
        'organization_id' => $organization->id,
        'waste_id' => $wasteWithViableTreatment->id,
    ]);

    $wasteWithoutViableTreatment = Waste::factory()->create(['organization_id' => $organization->id]);
    WasteTreatmentApproval::factory()->create([
        'organization_id' => $organization->id,
        'waste_id' => $wasteWithoutViableTreatment->id,
        'technical_status' => 'PENDING',
        'commercial_status' => 'DRAFT',
    ]);

    $withoutFilter = $this->actingAs($actor)->getJson('/api/admin/wastes')->assertOk();
    $idsWithoutFilter = collect($withoutFilter->json('data'))->pluck('id');
    expect($idsWithoutFilter)->toContain($wasteWithViableTreatment->id)->toContain($wasteWithoutViableTreatment->id);

    $withFilter = $this->actingAs($actor)->getJson('/api/admin/wastes?with_viable_treatment=1')->assertOk();
    $idsWithFilter = collect($withFilter->json('data'))->pluck('id');
    expect($idsWithFilter)->toContain($wasteWithViableTreatment->id)->not->toContain($wasteWithoutViableTreatment->id);
});

// ---- store(): defaults + anti-role-smuggling ----

test('store crea un residuo con los defaults correctos (waste_type OPERATIONAL, measurement_unit KG, operational_status ACTIVE, status BR)', function () {
    $this->seed(WasteTypeSeeder::class);
    $this->seed(MeasurementUnitSeeder::class);
    $this->seed(WasteOperationalStatusSeeder::class);

    $organization = Organization::factory()->create();
    $actor = wasteActor(['wastes.create'], $organization->id);

    $response = $this->actingAs($actor)->postJson('/api/admin/wastes', [
        'name' => 'Residuo de Prueba',
    ])->assertCreated();

    $waste = Waste::query()->where('name', 'Residuo de Prueba')->firstOrFail();

    expect($waste->organization_id)->toBe($organization->id)
        ->and($waste->wasteType->code)->toBe('OPERATIONAL')
        ->and($waste->measurementUnit->code)->toBe('KG')
        ->and($waste->operationalStatus->code)->toBe('ACTIVE')
        ->and($waste->status)->toBe('BR')
        ->and($waste->is_active)->toBeTrue()
        ->and($waste->waste_danger)->toBeNull();

    expect(SecurityLog::query()->where('event_type', 'WASTE_CREATED')->exists())->toBeTrue();
});

test('store fuerza organization_id del actor para un admin de tenant, ignorando el payload (rechaza role-smuggling)', function () {
    $ownOrganization = Organization::factory()->create();
    $otherOrganization = Organization::factory()->create();
    $actor = wasteActor(['wastes.create'], $ownOrganization->id);

    $response = $this->actingAs($actor)->postJson('/api/admin/wastes', [
        'organization_id' => $otherOrganization->id,
        'name' => 'Residuo Smuggled',
    ])->assertCreated();

    $response->assertJsonPath('waste.organization_id', $ownOrganization->id);
});

test('store con platform staff exige organization_id explícito (422 si falta)', function () {
    $actor = wastePlatformStaffActor(['wastes.create']);

    $this->actingAs($actor)->postJson('/api/admin/wastes', [
        'name' => 'Residuo Sin Organización',
    ])->assertUnprocessable()->assertJsonValidationErrors('organization_id');
});

test('store ignora waste_danger/status enviados por el cliente', function () {
    $organization = Organization::factory()->create();
    $actor = wasteActor(['wastes.create'], $organization->id);

    $response = $this->actingAs($actor)->postJson('/api/admin/wastes', [
        'name' => 'Residuo Blindado',
        'waste_danger' => 'TOXICO',
        'status' => 'CLS',
    ])->assertCreated();

    $response->assertJsonPath('waste.waste_danger', null)
        ->assertJsonPath('waste.status', 'BR');
});

// Spec 005 (FR-022, research R4): `wastes.branch_id` queda obsoleta para
// residuos de Generador. Reemplaza al test anterior "branch_id que no
// pertenece a la organización es rechazado": el campo ya no se valida porque
// se ignora, así que una sede ajena tampoco llega a guardarse.
test('spec 005 FR-022: store ignora branch_id, propio o ajeno, y no lo guarda', function () {
    $organization = Organization::factory()->create();
    $ownBranch = Branch::factory()->create(['organization_id' => $organization->id]);
    $foreignBranch = Branch::factory()->create();

    $actor = wasteActor(['wastes.create'], $organization->id);

    foreach ([$ownBranch, $foreignBranch] as $branch) {
        $id = $this->actingAs($actor)->postJson('/api/admin/wastes', [
            'name' => "Residuo con sede {$branch->id}",
            'branch_id' => $branch->id,
        ])->assertCreated()->json('waste.id');

        expect(Waste::query()->find($id)->branch_id)->toBeNull();
    }
});

test('spec 005 FR-022: update ignora branch_id y no lo guarda', function () {
    $organization = Organization::factory()->create();
    $branch = Branch::factory()->create(['organization_id' => $organization->id]);
    $waste = Waste::factory()->create(['organization_id' => $organization->id]);

    $this->actingAs(wasteActor(['wastes.update'], $organization->id))->putJson("/api/admin/wastes/{$waste->id}", [
        'name' => 'Nombre nuevo',
        'branch_id' => $branch->id,
    ])->assertOk()->assertJsonPath('waste.name', 'Nombre nuevo');

    expect($waste->fresh()->branch_id)->toBeNull();
});

// ECO-416: ya no hay columna `wastes.branch_id`; el dato viejo no existe.
test('spec 005 FR-022: index y show ya no devuelven la sede vieja del residuo', function () {
    $organization = Organization::factory()->create();
    $waste = Waste::factory()->create(['organization_id' => $organization->id]);
    $actor = wasteActor(['wastes.read'], $organization->id);

    $index = $this->actingAs($actor)->getJson('/api/admin/wastes')->assertOk();
    expect($index->json('data.0'))->not->toHaveKey('branch');

    $show = $this->actingAs($actor)->getJson("/api/admin/wastes/{$waste->id}")->assertOk();
    expect($show->json('waste'))->not->toHaveKey('branch');
});

test('spec 005 FR-022: index ya no filtra por branch_id', function () {
    $organization = Organization::factory()->create();
    $branch = Branch::factory()->create(['organization_id' => $organization->id]);
    // ECO-416: antes había un residuo con sede guardada (dato viejo); la
    // columna ya no existe, el filtro `branch_id` se sigue ignorando.
    $withOldBranch = Waste::factory()->create(['organization_id' => $organization->id]);
    $withoutBranch = Waste::factory()->create(['organization_id' => $organization->id]);

    $ids = $this->actingAs(wasteActor(['wastes.read'], $organization->id))
        ->getJson("/api/admin/wastes?branch_id={$branch->id}")
        ->assertOk()
        ->json('data.*.id');

    expect(collect($ids)->sort()->values()->all())->toBe(collect([$withOldBranch->id, $withoutBranch->id])->sort()->values()->all());
});

// ---- update(): organization_id no editable ----

test('update ignora cambios a organization_id (no editable tras creación)', function () {
    $organization = Organization::factory()->create();
    $otherOrganization = Organization::factory()->create();
    $waste = Waste::factory()->create(['organization_id' => $organization->id]);

    $actor = wasteActor(['wastes.update'], $organization->id);

    $this->actingAs($actor)->putJson("/api/admin/wastes/{$waste->id}", [
        'organization_id' => $otherOrganization->id,
        'name' => 'Nombre Actualizado',
    ])->assertOk()->assertJsonPath('waste.name', 'Nombre Actualizado');

    expect($waste->fresh()->organization_id)->toBe($organization->id);
});

// ---- activate()/deactivate(): permiso específico ----

test('activate/deactivate exigen el permiso específico -- wastes.update en exclusiva NO basta', function () {
    $organization = Organization::factory()->create();
    $waste = Waste::factory()->create(['organization_id' => $organization->id]);

    $actor = wasteActor(['wastes.update'], $organization->id);

    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/activate")->assertForbidden();
    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/deactivate")->assertForbidden();
});

test('activate/deactivate togglean is_active', function () {
    $organization = Organization::factory()->create();
    $waste = Waste::factory()->create(['organization_id' => $organization->id, 'is_active' => true]);

    $actor = wasteActor(['wastes.update', 'wastes.activate', 'wastes.deactivate'], $organization->id);

    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/deactivate")->assertOk()
        ->assertJsonPath('waste.is_active', false);

    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/activate")->assertOk()
        ->assertJsonPath('waste.is_active', true);
});

// ---- Workflow: submit()/reject() (start-review/classify retirados, decisión 2026-11-05) ----

// Ficha de seguridad (SDS) vigente del residuo (FileController: categoría SDS,
// máx. 1 activa por residuo).
function wasteAttachSds(Waste $waste, bool $isActive = true): void
{
    File::factory()->create([
        'entity_type' => 'WASTE',
        'entity_id' => $waste->id,
        'file_category' => 'SDS',
        'file_extension' => 'pdf',
        'mime_type' => 'application/pdf',
        'is_active' => $isActive,
    ]);
}

// RN-041 / D-R01, corregida por el usuario el 2026-11-05 para los residuos
// no peligrosos, y RN-044. Reemplaza al test anterior "submit rechaza sin al
// menos una corriente Y/A o código UN asignado": las corrientes Y/A son todas
// RESPEL, así que un residuo no peligroso no tiene ninguna aplicable y con la
// regla vieja no se podía declarar.
test('RN-041/D-R01 (corrección 2026-11-05): submit declara un residuo no peligroso sin corrientes, sin códigos UN y sin características', function () {
    $organization = Organization::factory()->create();
    $waste = Waste::factory()->create([
        'organization_id' => $organization->id,
        'quantity' => 10,
        'generation_date' => now()->toDateString(),
    ]);

    $this->actingAs(wasteActor(['wastes.submit'], $organization->id))
        ->postJson("/api/admin/wastes/{$waste->id}/submit")
        ->assertOk()
        ->assertJsonPath('waste.status', 'DEC');
});

test('RN-041/D-R01 R1: submit rechaza un residuo con característica de peligrosidad y sin corriente Y/A ni código UN', function () {
    $organization = Organization::factory()->create();
    $waste = Waste::factory()->create(['organization_id' => $organization->id, 'quantity' => 10]);
    $waste->hazardCharacteristics()->attach(HazardCharacteristic::factory()->create()->id);
    wasteAttachSds($waste);

    $this->actingAs(wasteActor(['wastes.submit'], $organization->id))
        ->postJson("/api/admin/wastes/{$waste->id}/submit")
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['waste_stream_ids' => 'Un residuo con características de peligrosidad debe tener al menos una corriente Y/A o un código UN.']);

    expect($waste->fresh()->status)->toBe('BR');
});

test('RN-044 R2: submit rechaza un residuo con corriente Y/A y sin características de peligrosidad', function () {
    $organization = Organization::factory()->create();
    $waste = Waste::factory()->create(['organization_id' => $organization->id, 'quantity' => 10]);
    $waste->wasteStreamAssignments()->create([
        'tenant_organization_id' => $waste->tenant_organization_id,
        'organization_id' => $waste->organization_id,
        'waste_stream_id' => WasteStream::factory()->create()->id,
    ]);
    wasteAttachSds($waste);

    $this->actingAs(wasteActor(['wastes.submit'], $organization->id))
        ->postJson("/api/admin/wastes/{$waste->id}/submit")
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['hazard_characteristic_ids' => 'Un residuo con corriente Y/A es peligroso: debe registrar al menos una característica de peligrosidad (RN-044).'])
        ->assertJsonMissingValidationErrors('waste_stream_ids');

    expect($waste->fresh()->status)->toBe('BR');
});

test('submit rechaza si faltan campos requeridos del wizard', function () {
    $organization = Organization::factory()->create();
    $waste = Waste::factory()->create([
        'organization_id' => $organization->id,
        'quantity' => null,
    ]);
    $waste->wasteStreamAssignments()->create([
        'tenant_organization_id' => $waste->tenant_organization_id,
        'organization_id' => $waste->organization_id,
        'waste_stream_id' => WasteStream::factory()->create()->id,
    ]);

    $actor = wasteActor(['wastes.submit'], $organization->id);

    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/submit")
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['quantity']);
});

test('submit transiciona BR->DEC cuando el residuo está completo', function () {
    $organization = Organization::factory()->create();
    $waste = Waste::factory()->create([
        'organization_id' => $organization->id,
        'quantity' => 100,
        'generation_date' => now()->toDateString(),
    ]);
    $waste->wasteStreamAssignments()->create([
        'tenant_organization_id' => $waste->tenant_organization_id,
        'organization_id' => $waste->organization_id,
        'waste_stream_id' => WasteStream::factory()->create()->id,
    ]);
    // RN-044 (regla del 2026-11-05): una corriente Y/A exige característica.
    $waste->hazardCharacteristics()->attach(HazardCharacteristic::factory()->create()->id);
    wasteAttachSds($waste); // corriente Y/A = peligroso: exige SDS al declarar

    $actor = wasteActor(['wastes.submit'], $organization->id);

    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/submit")
        ->assertOk()
        ->assertJsonPath('waste.status', 'DEC');

    expect(SecurityLog::query()->where('event_type', 'WASTE_SUBMITTED')->exists())->toBeTrue();
});

test('submit acepta un código UN como clasificación alternativa (sin corriente Y/A)', function () {
    $organization = Organization::factory()->create();
    $waste = Waste::factory()->create([
        'organization_id' => $organization->id,
        'quantity' => 100,
        'generation_date' => now()->toDateString(),
    ]);
    $waste->wasteUnCodes()->create(['un_code_id' => UnCode::factory()->create()->id]);

    $actor = wasteActor(['wastes.submit'], $organization->id);

    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/submit")->assertOk();
});

// Ficha de seguridad obligatoria para declarar un residuo PELIGROSO (decisión
// del usuario, 2026-11-03): peligroso = al menos una corriente Y/A o una
// característica de peligrosidad. Revierte en parte la decisión del
// 2026-08-13 (la SDS solo como exigencia del tratamiento): el Gestor puede
// seguir pidiéndola al evaluar (`waste_treatment_approvals.requires_sds`).
test('submit rechaza un residuo con corriente Y/A sin ficha de seguridad', function () {
    $organization = Organization::factory()->create();
    $waste = Waste::factory()->create(['organization_id' => $organization->id, 'quantity' => 100]);
    $waste->wasteStreamAssignments()->create([
        'tenant_organization_id' => $waste->tenant_organization_id,
        'organization_id' => $waste->organization_id,
        'waste_stream_id' => WasteStream::factory()->create(['tipo' => 'A'])->id,
    ]);
    // RN-044 (regla del 2026-11-05): una corriente Y/A exige característica.
    $waste->hazardCharacteristics()->attach(HazardCharacteristic::factory()->create()->id);

    $this->actingAs(wasteActor(['wastes.submit'], $organization->id))->postJson("/api/admin/wastes/{$waste->id}/submit")
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['sds' => 'La ficha de seguridad (SDS) es obligatoria para declarar un residuo peligroso (con corriente Y/A o característica de peligrosidad).']);

    expect($waste->fresh()->status)->toBe('BR');
});

test('submit rechaza un residuo con característica de peligrosidad sin ficha de seguridad, aunque solo tenga código UN', function () {
    $organization = Organization::factory()->create();
    $waste = Waste::factory()->create(['organization_id' => $organization->id, 'quantity' => 100]);
    $waste->wasteUnCodes()->create(['un_code_id' => UnCode::factory()->create()->id]);
    $waste->hazardCharacteristics()->attach(HazardCharacteristic::factory()->create()->id);

    $this->actingAs(wasteActor(['wastes.submit'], $organization->id))->postJson("/api/admin/wastes/{$waste->id}/submit")
        ->assertUnprocessable()->assertJsonValidationErrors('sds');
});

test('submit acepta un residuo peligroso con su ficha de seguridad vigente, y no cuenta una ficha reemplazada', function () {
    $organization = Organization::factory()->create();
    $waste = Waste::factory()->create(['organization_id' => $organization->id, 'quantity' => 100]);
    $waste->wasteUnCodes()->create(['un_code_id' => UnCode::factory()->create()->id]);
    $waste->hazardCharacteristics()->attach(HazardCharacteristic::factory()->create()->id);
    wasteAttachSds($waste, isActive: false);
    $actor = wasteActor(['wastes.submit'], $organization->id);

    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/submit")
        ->assertUnprocessable()->assertJsonValidationErrors('sds');

    wasteAttachSds($waste);

    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/submit")
        ->assertOk()->assertJsonPath('waste.status', 'DEC');
});

// ---- Spec 004: herencia del tratamiento preaprobado al declarar (US4, research D3) ----

/**
 * Residuo del Generador listo para declarar (no peligroso: solo un código UN),
 * con un origen preaprobado ya elegido en `$mode`. El preaprobado comparte ese
 * código UN salvo que `$sharesClassification` sea false.
 *
 * @return array{generator: Organization, gestor: Organization, waste: Waste, source: WasteTreatmentApproval, relationship: GeneratorGestorRelationship}
 */
function wasteWithPreapprovedSource(string $mode = Waste::PREAPPROVED_SOURCE_SUGGESTION, bool $sharesClassification = true, array $wasteAttributes = []): array
{
    $generator = Organization::factory()->create();
    $gestor = Organization::factory()->create();
    $relationship = GeneratorGestorRelationship::factory()->create([
        'generator_organization_id' => $generator->id,
        'gestor_organization_id' => $gestor->id,
    ]);

    $unCode = UnCode::factory()->create();
    $preapprovedType = WasteType::query()->firstOrCreate(['code' => 'PREAPPROVED'], ['name' => 'Preaprobado', 'is_system' => true, 'is_active' => true]);
    $sourceWaste = Waste::factory()->create(['organization_id' => $gestor->id, 'waste_type_id' => $preapprovedType->id]);
    $sourceWaste->wasteUnCodes()->create(['un_code_id' => $sharesClassification ? $unCode->id : UnCode::factory()->create()->id]);

    $source = WasteTreatmentApproval::factory()->create([
        'organization_id' => $gestor->id,
        'waste_id' => $sourceWaste->id,
        'branch_treatment_id' => BranchTreatment::factory()->create(['organization_id' => $gestor->id])->id,
        'technical_status' => 'APPROVED',
        'technical_approved_at' => now()->subWeek(),
        'technical_approved_by' => User::factory()->create(['tenant_organization_id' => $gestor->id])->id,
        'restrictions' => 'Máximo 500 kg/mes',
        'is_active' => true,
    ]);

    $waste = Waste::factory()->create(array_merge(['organization_id' => $generator->id, 'quantity' => 100], $wasteAttributes));
    $waste->wasteUnCodes()->create(['un_code_id' => $unCode->id]);
    $waste->forceFill(['preapproved_source_approval_id' => $source->id, 'preapproved_source_mode' => $mode])->save();

    return ['generator' => $generator, 'gestor' => $gestor, 'waste' => $waste, 'source' => $source, 'relationship' => $relationship];
}

// Spec 008 (T013): antes quedaba Clasificado; la herencia directa ya deja Aprobado.
test('FR-017b / spec 008 T013: submit con origen SUGGESTION válido hereda la aprobación técnica y deja el residuo Aprobado', function () {
    ['gestor' => $gestor, 'waste' => $waste, 'source' => $source] = wasteWithPreapprovedSource();
    $actor = wasteActor(['wastes.submit'], $waste->organization_id);

    $response = $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/submit")
        ->assertOk()
        ->assertJsonPath('waste.status', Waste::STATUS_APPROVED)
        ->assertJsonPath('preapproved_warning', null)
        ->assertJsonPath('inherited_treatment_approval.technical_status', 'APPROVED')
        ->assertJsonPath('inherited_treatment_approval.commercial_status', 'DRAFT')
        ->assertJsonPath('inherited_treatment_approval.organization_id', $gestor->id)
        ->assertJsonPath('inherited_treatment_approval.branch_treatment_id', $source->branch_treatment_id)
        ->assertJsonPath('inherited_treatment_approval.restrictions', 'Máximo 500 kg/mes');

    $inherited = WasteTreatmentApproval::query()->where('waste_id', $waste->id)->sole();
    expect($response->json('inherited_treatment_approval.id'))->toBe($inherited->id)
        // Quién y cuándo salen del ORIGEN, no de quien declara (FR-011).
        ->and($inherited->technical_approved_by)->toBe($source->technical_approved_by)
        ->and($inherited->technical_approved_by)->not->toBe($actor->id)
        ->and($inherited->technical_approved_at->toIso8601String())->toBe($source->technical_approved_at->toIso8601String())
        ->and($inherited->metadata)->toMatchArray(['preapproved_match_source_id' => $source->id]);

    $fresh = $waste->fresh();
    expect($fresh->status)->toBe(Waste::STATUS_APPROVED)
        ->and($fresh->is_preapproved)->toBeTrue()
        ->and($fresh->preapproved_by_organization_id)->toBe($gestor->id)
        // FR-014: el origen se conserva después de declarar.
        ->and($fresh->preapproved_source_approval_id)->toBe($source->id)
        ->and($fresh->preapproved_source_mode)->toBe(Waste::PREAPPROVED_SOURCE_SUGGESTION);

    // FR-019: la declaración y la herencia quedan registradas.
    expect(SecurityLog::query()->where('event_type', 'WASTE_SUBMITTED')->where('metadata->waste_id', $waste->id)->exists())->toBeTrue();
    $log = SecurityLog::query()->where('event_type', 'WASTE_TREATMENT_APPROVAL_PREAPPROVED_INHERITED')->sole();
    expect($log->user_id)->toBe($actor->id)
        ->and($log->metadata)->toMatchArray([
            'waste_id' => $waste->id,
            'waste_treatment_approval_id' => $inherited->id,
            'source_waste_treatment_approval_id' => $source->id,
            'source_waste_id' => $source->waste_id,
            'mode' => Waste::PREAPPROVED_SOURCE_SUGGESTION,
        ]);
});

// Spec 005 (US3, FR-016): un residuo se declara sin sede y aplica en todas
// las sedes de su organización (ninguna exclusión).
test('spec 005 FR-016: submit declara sin sede y el residuo aplica en todas las sedes de la organización', function () {
    $organization = Organization::factory()->create();
    $branches = Branch::factory()->count(2)->create(['organization_id' => $organization->id]);
    $waste = Waste::factory()->create([
        'organization_id' => $organization->id,
        'quantity' => 100,
        'generation_date' => now()->toDateString(),
    ]);
    $waste->wasteUnCodes()->create(['un_code_id' => UnCode::factory()->create()->id]);

    $this->actingAs(wasteActor(['wastes.submit'], $organization->id))
        ->postJson("/api/admin/wastes/{$waste->id}/submit")
        ->assertOk()
        ->assertJsonPath('waste.status', 'DEC');

    expect($waste->fresh()->branch_id)->toBeNull();
    foreach ($branches as $branch) {
        expect(Waste::query()->appliesToBranch($branch->id)->whereKey($waste->id)->exists())->toBeTrue();
    }
});

test('spec 005 FR-016 (spec 004 US3-3): el residuo declarado a partir de un preaprobado también aplica en todas las sedes', function () {
    ['generator' => $generator, 'waste' => $waste] = wasteWithPreapprovedSource();
    $branches = Branch::factory()->count(2)->create(['organization_id' => $generator->id]);

    $this->actingAs(wasteActor(['wastes.submit'], $generator->id))
        ->postJson("/api/admin/wastes/{$waste->id}/submit")
        ->assertOk()
        // Spec 008 (T013): antes Clasificado.
        ->assertJsonPath('waste.status', Waste::STATUS_APPROVED);

    foreach ($branches as $branch) {
        expect(Waste::query()->appliesToBranch($branch->id)->whereKey($waste->id)->exists())->toBeTrue();
    }
});

// Spec 008 (T013) invierte FR-011 de la spec 004: sin "Aprobar Residuo", la
// herencia (evaluación directa, técnica aprobada) deja el residuo Aprobado.
test('spec 008 T013: submit con origen deja el residuo Aprobado (reemplaza FR-011 de la spec 004)', function (string $mode) {
    ['waste' => $waste] = wasteWithPreapprovedSource($mode);

    $this->actingAs(wasteActor(['wastes.submit'], $waste->organization_id))
        ->postJson("/api/admin/wastes/{$waste->id}/submit")->assertOk();

    expect($waste->fresh()->status)->toBe(Waste::STATUS_APPROVED);
})->with([Waste::PREAPPROVED_SOURCE_SUGGESTION, Waste::PREAPPROVED_SOURCE_TEMPLATE]);

test('FR-002: submit hereda según las relaciones del Generador dueño aunque declare personal de EcoLink', function () {
    ['waste' => $waste] = wasteWithPreapprovedSource();

    $this->actingAs(wastePlatformStaffActor(['wastes.submit']))
        ->postJson("/api/admin/wastes/{$waste->id}/submit")
        ->assertOk()
        // Spec 008 (T013): antes Clasificado.
        ->assertJsonPath('waste.status', Waste::STATUS_APPROVED);
});

test('US4 2c: si fallan las validaciones de la declaración no se hereda nada y el residuo sigue en Borrador', function () {
    ['waste' => $waste, 'source' => $source] = wasteWithPreapprovedSource(wasteAttributes: ['quantity' => null]);

    $this->actingAs(wasteActor(['wastes.submit'], $waste->organization_id))
        ->postJson("/api/admin/wastes/{$waste->id}/submit")
        ->assertUnprocessable()
        ->assertJsonValidationErrors('quantity');

    $fresh = $waste->fresh();
    expect($fresh->status)->toBe(Waste::STATUS_DRAFT)
        ->and($fresh->is_preapproved)->toBeFalse()
        ->and($fresh->preapproved_source_approval_id)->toBe($source->id)
        ->and(WasteTreatmentApproval::query()->where('waste_id', $waste->id)->exists())->toBeFalse()
        ->and(SecurityLog::query()->where('event_type', 'WASTE_TREATMENT_APPROVAL_PREAPPROVED_INHERITED')->exists())->toBeFalse();
});

test('FR-013: si el origen ya no es visible se declara sin heredar, se limpia el origen y se avisa', function () {
    ['waste' => $waste, 'relationship' => $relationship] = wasteWithPreapprovedSource();
    $relationship->forceFill(['is_active' => false])->save();

    $this->actingAs(wasteActor(['wastes.submit'], $waste->organization_id))
        ->postJson("/api/admin/wastes/{$waste->id}/submit")
        ->assertOk()
        ->assertJsonPath('waste.status', Waste::STATUS_DECLARED)
        ->assertJsonPath('waste.preapproved_source_approval_id', null)
        ->assertJsonPath('inherited_treatment_approval', null)
        ->assertJsonPath('preapproved_warning', 'El tratamiento preaprobado ya no está disponible. El residuo se declaró sin la solicitud automática.');

    expect($waste->fresh()->preapproved_source_mode)->toBeNull()
        ->and($waste->fresh()->is_preapproved)->toBeFalse()
        ->and(WasteTreatmentApproval::query()->where('waste_id', $waste->id)->exists())->toBeFalse();

    $log = SecurityLog::query()->where('event_type', 'WASTE_PREAPPROVED_INHERITANCE_SKIPPED')->sole();
    expect($log->metadata)->toMatchArray(['waste_id' => $waste->id, 'reason' => 'NOT_VISIBLE']);
});

test('FR-013: si el preaprobado de origen se inactivó se declara sin heredar', function () {
    ['waste' => $waste, 'source' => $source] = wasteWithPreapprovedSource();
    $source->waste->forceFill(['is_active' => false])->save();

    $this->actingAs(wasteActor(['wastes.submit'], $waste->organization_id))
        ->postJson("/api/admin/wastes/{$waste->id}/submit")
        ->assertOk()
        ->assertJsonPath('waste.status', Waste::STATUS_DECLARED)
        ->assertJsonPath('inherited_treatment_approval', null);

    expect(SecurityLog::query()->where('event_type', 'WASTE_PREAPPROVED_INHERITANCE_SKIPPED')->sole()->metadata)
        ->toMatchArray(['reason' => 'NOT_VISIBLE']);
});

test('US4 2d / FR-017b: con origen SUGGESTION que ya no comparte corriente ni código UN se declara sin heredar y se avisa', function () {
    ['waste' => $waste] = wasteWithPreapprovedSource(sharesClassification: false);

    $this->actingAs(wasteActor(['wastes.submit'], $waste->organization_id))
        ->postJson("/api/admin/wastes/{$waste->id}/submit")
        ->assertOk()
        ->assertJsonPath('waste.status', Waste::STATUS_DECLARED)
        ->assertJsonPath('inherited_treatment_approval', null)
        ->assertJsonPath('preapproved_warning', 'El residuo ya no comparte corrientes Y/A ni códigos UN con el preaprobado. Se declaró sin heredar su tratamiento.');

    expect($waste->fresh()->preapproved_source_approval_id)->toBeNull()
        ->and(SecurityLog::query()->where('event_type', 'WASTE_PREAPPROVED_INHERITANCE_SKIPPED')->sole()->metadata)
        ->toMatchArray(['reason' => 'NO_CLASSIFICATION_MATCH']);
});

// Spec 004, research D3/D4: con TEMPLATE la clasificación es la del origen
// (copiada y fija por POST preapproved-source), así que no se exige la
// coincidencia parcial de SUGGESTION. Aquí el modo se fija con forceFill para
// aislar submit().
test('submit con origen TEMPLATE y la misma clasificación que el preaprobado hereda', function () {
    ['waste' => $waste] = wasteWithPreapprovedSource(Waste::PREAPPROVED_SOURCE_TEMPLATE);

    $this->actingAs(wasteActor(['wastes.submit'], $waste->organization_id))
        ->postJson("/api/admin/wastes/{$waste->id}/submit")
        ->assertOk()
        // Spec 008 (T013): antes Clasificado.
        ->assertJsonPath('waste.status', Waste::STATUS_APPROVED)
        ->assertJsonPath('preapproved_warning', null)
        ->assertJsonPath('inherited_treatment_approval.technical_status', 'APPROVED');

    expect(SecurityLog::query()->where('event_type', 'WASTE_TREATMENT_APPROVAL_PREAPPROVED_INHERITED')->sole()->metadata)
        ->toMatchArray(['mode' => Waste::PREAPPROVED_SOURCE_TEMPLATE, 'waste_organization_id' => $waste->organization_id]);
});

// Hallazgo M1 (especialista-seguridad, 2026-11-04). Antes este caso (TEMPLATE
// con clasificación distinta de la del preaprobado) heredaba igual: si el
// Gestor cambiaba la clasificación del preaprobado después de que el
// Generador lo eligiera, el residuo heredaba la aprobación técnica con la
// clasificación vieja. Ahora exige identidad exacta (FR-013 como mecanismo).
test('M1: submit con TEMPLATE cuya clasificación ya no es la del preaprobado actual se declara sin heredar y avisa', function () {
    ['waste' => $waste, 'source' => $source] = wasteWithPreapprovedSource(Waste::PREAPPROVED_SOURCE_TEMPLATE);
    // El Gestor agrega después una característica de peligrosidad al preaprobado.
    $source->waste->hazardCharacteristics()->sync([HazardCharacteristic::factory()->create()->id => ['created_by' => null]]);

    $this->actingAs(wasteActor(['wastes.submit'], $waste->organization_id))
        ->postJson("/api/admin/wastes/{$waste->id}/submit")
        ->assertOk()
        ->assertJsonPath('waste.status', Waste::STATUS_DECLARED)
        ->assertJsonPath('inherited_treatment_approval', null)
        ->assertJsonPath('preapproved_warning', 'El residuo preaprobado cambió después de elegirlo. El residuo se declaró sin heredar su tratamiento; vuelve a elegirlo si quieres la clasificación actualizada.');

    expect($waste->fresh()->preapproved_source_approval_id)->toBeNull()
        ->and(WasteTreatmentApproval::query()->where('waste_id', $waste->id)->exists())->toBeFalse()
        ->and(SecurityLog::query()->where('event_type', 'WASTE_PREAPPROVED_INHERITANCE_SKIPPED')->sole()->metadata)
        ->toMatchArray(['reason' => 'SOURCE_CHANGED']);
});

test('M1: con TEMPLATE también se detecta un cambio de corrientes o de códigos UN del preaprobado', function (string $axis) {
    ['waste' => $waste, 'source' => $source] = wasteWithPreapprovedSource(Waste::PREAPPROVED_SOURCE_TEMPLATE);

    if ($axis === 'streams') {
        $source->waste->wasteStreams()->sync([WasteStream::factory()->create()->id => ['organization_id' => $source->organization_id]]);
    } else {
        $source->waste->wasteUnCodes()->create(['un_code_id' => UnCode::factory()->create()->id]);
    }

    $this->actingAs(wasteActor(['wastes.submit'], $waste->organization_id))
        ->postJson("/api/admin/wastes/{$waste->id}/submit")
        ->assertOk()
        ->assertJsonPath('waste.status', Waste::STATUS_DECLARED)
        ->assertJsonPath('inherited_treatment_approval', null);
})->with(['streams', 'uns']);

test('FR-012: submit no crea una evaluación duplicada si ya hay una activa del mismo tratamiento de sede', function () {
    ['waste' => $waste, 'source' => $source] = wasteWithPreapprovedSource();
    WasteTreatmentApproval::factory()->create([
        'organization_id' => $source->organization_id,
        'waste_id' => $waste->id,
        'branch_treatment_id' => $source->branch_treatment_id,
        'is_active' => true,
    ]);

    $this->actingAs(wasteActor(['wastes.submit'], $waste->organization_id))
        ->postJson("/api/admin/wastes/{$waste->id}/submit")
        ->assertOk()
        ->assertJsonPath('waste.status', Waste::STATUS_DECLARED)
        ->assertJsonPath('inherited_treatment_approval', null)
        ->assertJsonPath('preapproved_warning', 'El residuo ya tiene una solicitud de evaluación para ese tratamiento preaprobado. No se creó otra.');

    expect(WasteTreatmentApproval::query()->where('waste_id', $waste->id)->count())->toBe(1)
        ->and(SecurityLog::query()->where('event_type', 'WASTE_PREAPPROVED_INHERITANCE_SKIPPED')->sole()->metadata)
        ->toMatchArray(['reason' => 'DUPLICATE_APPROVAL']);
});

test('submit sin origen preaprobado responde con inherited_treatment_approval y preapproved_warning en null', function () {
    $organization = Organization::factory()->create();
    $waste = Waste::factory()->create(['organization_id' => $organization->id, 'quantity' => 100]);
    $waste->wasteUnCodes()->create(['un_code_id' => UnCode::factory()->create()->id]);

    $this->actingAs(wasteActor(['wastes.submit'], $organization->id))
        ->postJson("/api/admin/wastes/{$waste->id}/submit")
        ->assertOk()
        ->assertJsonPath('waste.status', Waste::STATUS_DECLARED)
        ->assertJsonPath('inherited_treatment_approval', null)
        ->assertJsonPath('preapproved_warning', null);
});

// /code-review punto 9: el id del tipo PREAPPROVED se memoiza, sin guardar un
// `null` (el tipo puede crearse después de la primera consulta).
test('isPreapprovedReference memoiza el tipo PREAPPROVED y reconoce uno creado después de consultar', function () {
    $ordinary = Waste::factory()->create();
    expect($ordinary->isPreapprovedReference())->toBeFalse();

    $preapproved = Waste::factory()->create(['waste_type_id' => wastePreapprovedTypeId()]);
    expect($preapproved->isPreapprovedReference())->toBeTrue();

    DB::enableQueryLog();
    $preapproved->isPreapprovedReference();
    $ordinary->isPreapprovedReference();
    $typeQueries = collect(DB::getQueryLog())->filter(fn ($query) => str_contains($query['query'], 'waste_types'));
    DB::disableQueryLog();

    expect($typeQueries)->toHaveCount(0);
});

// ---- Hallazgo M2(a), especialista-seguridad (2026-11-04): el tipo PREAPPROVED
// solo nace en PreapprovedWasteController::store() ----

function wastePreapprovedTypeId(): int
{
    return WasteType::query()->firstOrCreate(['code' => 'PREAPPROVED'], ['name' => 'Preaprobado', 'is_system' => true, 'is_active' => true])->id;
}

test('M2a: store rechaza waste_type_id PREAPPROVED', function () {
    $organization = Organization::factory()->create();

    $this->actingAs(wasteActor(WASTE_ALL_PERMISSIONS, $organization->id))
        ->postJson('/api/admin/wastes', ['name' => 'Intento', 'waste_type_id' => wastePreapprovedTypeId()])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('waste_type_id');

    expect(Waste::query()->where('name', 'Intento')->exists())->toBeFalse();
});

test('M2a: update no convierte un residuo ordinario en PREAPPROVED', function () {
    $organization = Organization::factory()->create();
    $waste = Waste::factory()->create(['organization_id' => $organization->id]);
    $originalTypeId = $waste->waste_type_id;

    $this->actingAs(wasteActor(WASTE_ALL_PERMISSIONS, $organization->id))
        ->putJson("/api/admin/wastes/{$waste->id}", ['waste_type_id' => wastePreapprovedTypeId()])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('waste_type_id');

    expect($waste->fresh()->waste_type_id)->toBe($originalTypeId);
});

// Antes este test esperaba 422 en `waste_type_id` y luego 404; desde el cierre
// en WastePolicy (/code-review, 2026-11-04) es 403.
test('M2a: update no cambia el tipo de un residuo PREAPPROVED', function () {
    $organization = Organization::factory()->create();
    $preapproved = Waste::factory()->create(['organization_id' => $organization->id, 'waste_type_id' => wastePreapprovedTypeId(), 'status' => Waste::STATUS_CLASSIFIED]);
    $operational = WasteType::query()->where('code', 'OPERATIONAL')->firstOrFail();

    $this->actingAs(wasteActor(WASTE_ALL_PERMISSIONS, $organization->id))
        ->putJson("/api/admin/wastes/{$preapproved->id}", ['waste_type_id' => $operational->id])
        ->assertForbidden();

    expect($preapproved->fresh()->waste_type_id)->toBe(wastePreapprovedTypeId());
});

// Bypass reportado (2026-11-04): un residuo PREAPPROVED solo se modifica por
// PreapprovedWasteController, con PreapprovedWastePolicy. Primero respondía
// 404 (guarda en WasteController); desde /code-review el cierre vive en
// WastePolicy, que deniega toda escritura sobre un preaprobado: 403, igual
// que para cualquier otro residuo que el actor no puede escribir.
function wasteWriteEndpoints(): array
{
    return [
        'update' => ['put', '', ['name' => 'Renombrado por WasteController']],
        'activate' => ['post', '/activate', []],
        'deactivate' => ['post', '/deactivate', []],
        'submit' => ['post', '/submit', []],
        // start-review/classify se retiraron (decisión 2026-11-05).
        'reject' => ['post', '/reject', ['reason' => 'x']],
        'waste-streams' => ['put', '/waste-streams', ['waste_stream_ids' => []]],
        'un-codes' => ['put', '/un-codes', ['un_code_ids' => []]],
        'hazard-characteristics' => ['put', '/hazard-characteristics', ['hazard_characteristic_ids' => []]],
    ];
}

test('las escrituras de WasteController sobre un residuo PREAPPROVED responden 403 y no lo modifican', function (string $method, string $suffix, array $payload) {
    $organization = Organization::factory()->create();
    $preapproved = Waste::factory()->create([
        'organization_id' => $organization->id,
        'waste_type_id' => wastePreapprovedTypeId(),
        'status' => Waste::STATUS_CLASSIFIED,
        'name' => 'Preaprobado original',
    ]);
    $preapproved->wasteUnCodes()->create(['un_code_id' => UnCode::factory()->create()->id]);
    $before = $preapproved->fresh()->only(['name', 'status', 'is_active', 'updated_at']);
    $actor = wasteActor([...WASTE_ALL_PERMISSIONS, ...WASTE_WORKFLOW_PERMISSIONS], $organization->id);

    $this->actingAs($actor)->json(strtoupper($method), "/api/admin/wastes/{$preapproved->id}{$suffix}", $payload)->assertForbidden();

    expect($preapproved->fresh()->only(['name', 'status', 'is_active', 'updated_at']))->toEqual($before)
        ->and($preapproved->wasteUnCodes()->count())->toBe(1);
})->with(wasteWriteEndpoints());

test('suspend/reactivate de WasteController sobre un residuo PREAPPROVED responden 403', function (string $status, string $path) {
    $preapproved = Waste::factory()->create(['waste_type_id' => wastePreapprovedTypeId(), 'status' => $status]);

    $this->actingAs(wastePlatformStaffActor(['wastes.suspend']))
        ->postJson("/api/admin/wastes/{$preapproved->id}/{$path}", ['reason' => 'x'])
        ->assertForbidden();

    expect($preapproved->fresh()->status)->toBe($status);
})->with([[Waste::STATUS_APPROVED, 'suspend'], [Waste::STATUS_SUSPENDED, 'reactivate']]);

test('sin permiso de escritura sobre un residuo PREAPPROVED la respuesta sigue siendo 403 (sin oráculo de tipo)', function () {
    $organization = Organization::factory()->create();
    $preapproved = Waste::factory()->create(['organization_id' => $organization->id, 'waste_type_id' => wastePreapprovedTypeId(), 'status' => Waste::STATUS_CLASSIFIED]);
    $ordinary = Waste::factory()->create(['organization_id' => $organization->id, 'status' => Waste::STATUS_CLASSIFIED]);
    $actor = wasteActor(['wastes.read'], $organization->id);

    $this->actingAs($actor)->putJson("/api/admin/wastes/{$preapproved->id}", ['name' => 'x'])->assertForbidden();
    $this->actingAs($actor)->putJson("/api/admin/wastes/{$ordinary->id}", ['name' => 'x'])->assertForbidden();
});

test('la lectura de WasteController sobre un residuo PREAPPROVED no cambia', function () {
    $organization = Organization::factory()->create();
    $preapproved = Waste::factory()->create(['organization_id' => $organization->id, 'waste_type_id' => wastePreapprovedTypeId(), 'status' => Waste::STATUS_CLASSIFIED]);

    $this->actingAs(wasteActor(['wastes.read'], $organization->id))
        ->getJson("/api/admin/wastes/{$preapproved->id}")
        ->assertOk();
});

test('M2a: update sigue aceptando otro tipo no PREAPPROVED en un residuo ordinario', function () {
    $organization = Organization::factory()->create();
    $waste = Waste::factory()->create(['organization_id' => $organization->id]);
    $operational = WasteType::query()->where('code', 'OPERATIONAL')->firstOrFail();

    $this->actingAs(wasteActor(WASTE_ALL_PERMISSIONS, $organization->id))
        ->putJson("/api/admin/wastes/{$waste->id}", ['waste_type_id' => $operational->id])
        ->assertOk();

    expect($waste->fresh()->waste_type_id)->toBe($operational->id);
});

// ---- Spec 004 (US2): clasificación fija con origen TEMPLATE (FR-008, research D5) ----

/**
 * Las tres rutas de clasificación con el payload válido de cada una.
 *
 * @return array<string, array{0: string, 1: string, 2: Closure(): array<int, int>}>
 */
function wasteClassificationEndpoints(): array
{
    return [
        'corrientes' => ['waste-streams', 'waste_stream_ids', fn () => [WasteStream::factory()->create()->id]],
        'códigos UN' => ['un-codes', 'un_code_ids', fn () => [UnCode::factory()->create()->id]],
        'peligrosidad' => ['hazard-characteristics', 'hazard_characteristic_ids', fn () => [HazardCharacteristic::factory()->create()->id]],
    ];
}

test('FR-008/D5: los sync de clasificación responden 422 con origen TEMPLATE, en Borrador y en Clasificado', function (string $status, string $path, string $field, Closure $ids) {
    ['waste' => $waste] = wasteWithPreapprovedSource(Waste::PREAPPROVED_SOURCE_TEMPLATE, wasteAttributes: ['status' => $status]);
    $before = $waste->wasteUnCodes()->pluck('un_code_id')->all();

    $this->actingAs(wasteActor(WASTE_ALL_PERMISSIONS, $waste->organization_id))
        ->putJson("/api/admin/wastes/{$waste->id}/{$path}", [$field => $ids()])
        ->assertUnprocessable()
        ->assertJsonPath("errors.{$field}.0", 'La clasificación viene de un residuo preaprobado y no se puede modificar.');

    expect($waste->wasteUnCodes()->pluck('un_code_id')->all())->toBe($before)
        ->and($waste->wasteStreamAssignments()->exists())->toBeFalse()
        ->and($waste->wasteHazardCharacteristics()->exists())->toBeFalse();
})->with([Waste::STATUS_DRAFT, Waste::STATUS_CLASSIFIED])->with(wasteClassificationEndpoints());

test('FR-008/D5: el personal de EcoLink tampoco puede cambiar una clasificación TEMPLATE, ni en Aprobado', function (string $path, string $field, Closure $ids) {
    ['waste' => $waste] = wasteWithPreapprovedSource(Waste::PREAPPROVED_SOURCE_TEMPLATE, wasteAttributes: ['status' => Waste::STATUS_APPROVED]);

    $this->actingAs(wastePlatformStaffActor(WASTE_ALL_PERMISSIONS))
        ->putJson("/api/admin/wastes/{$waste->id}/{$path}", [$field => $ids()])
        ->assertUnprocessable()
        ->assertJsonValidationErrors($field);
})->with(wasteClassificationEndpoints());

test('FR-008: sin permiso de edición el bloqueo no cambia la respuesta (sigue siendo 403)', function () {
    ['waste' => $waste] = wasteWithPreapprovedSource(Waste::PREAPPROVED_SOURCE_TEMPLATE);

    $this->actingAs(wasteActor(['wastes.read'], $waste->organization_id))
        ->putJson("/api/admin/wastes/{$waste->id}/un-codes", ['un_code_ids' => []])
        ->assertForbidden();
});

test('FR-017b: con origen SUGGESTION la clasificación sigue editable', function (string $path, string $field, Closure $ids) {
    ['waste' => $waste] = wasteWithPreapprovedSource(Waste::PREAPPROVED_SOURCE_SUGGESTION);

    $this->actingAs(wasteActor(WASTE_ALL_PERMISSIONS, $waste->organization_id))
        ->putJson("/api/admin/wastes/{$waste->id}/{$path}", [$field => $ids()])
        ->assertOk();
})->with(wasteClassificationEndpoints());

test('FR-014: GET wastes/{id} incluye preapproved_source y lo conserva después de declarar', function () {
    ['waste' => $waste, 'source' => $source, 'gestor' => $gestor] = wasteWithPreapprovedSource(Waste::PREAPPROVED_SOURCE_TEMPLATE);
    $actor = wasteActor(['wastes.read', 'wastes.submit'], $waste->organization_id);

    $expected = [
        'mode' => Waste::PREAPPROVED_SOURCE_TEMPLATE,
        'treatment_approval_id' => $source->id,
        'preapproved_waste' => ['id' => $source->waste_id, 'name' => $source->waste->name],
        'organization' => ['id' => $gestor->id, 'legal_name' => $gestor->legal_name],
    ];

    $this->actingAs($actor)->getJson("/api/admin/wastes/{$waste->id}")
        ->assertOk()
        ->assertJsonPath('waste.preapproved_source', $expected);

    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/submit")
        ->assertOk()
        // Spec 008 (T013): antes Clasificado.
        ->assertJsonPath('waste.status', Waste::STATUS_APPROVED);

    $this->actingAs($actor)->getJson("/api/admin/wastes/{$waste->id}")
        ->assertOk()
        ->assertJsonPath('waste.preapproved_source', $expected);
});

// /code-review punto 5: mismo criterio que A1. Un Gestor vinculado ve el
// residuo declarado (WastePolicy::view) pero no de qué preaprobado ni de qué
// Gestor (posible competidor) salió.
test('FR-014: preapproved_source es null para un Gestor vinculado que solo puede ver el residuo', function () {
    ['waste' => $waste, 'generator' => $generator] = wasteWithPreapprovedSource(Waste::PREAPPROVED_SOURCE_TEMPLATE, wasteAttributes: ['status' => Waste::STATUS_CLASSIFIED]);
    $linkedGestor = Organization::factory()->create();
    GeneratorGestorRelationship::factory()->create(['generator_organization_id' => $generator->id, 'gestor_organization_id' => $linkedGestor->id]);

    $this->actingAs(wasteActor(['wastes.read', 'wastes.update'], $linkedGestor->id))
        ->getJson("/api/admin/wastes/{$waste->id}")
        ->assertOk()
        ->assertJsonPath('waste.id', $waste->id)
        ->assertJsonPath('waste.preapproved_source', null);

    $this->actingAs(wastePlatformStaffActor(['wastes.read']))
        ->getJson("/api/admin/wastes/{$waste->id}")
        ->assertOk()
        ->assertJsonPath('waste.preapproved_source.treatment_approval_id', $waste->preapproved_source_approval_id);
});

test('FR-014: GET wastes/{id} devuelve preapproved_source null sin origen', function () {
    $organization = Organization::factory()->create();
    $waste = Waste::factory()->create(['organization_id' => $organization->id]);

    $this->actingAs(wasteActor(['wastes.read'], $organization->id))
        ->getJson("/api/admin/wastes/{$waste->id}")
        ->assertOk()
        ->assertJsonPath('waste.preapproved_source', null);
});

// Hallazgo B1 (especialista-seguridad, 2026-11-04): dos `submit` simultáneos.
// Se simula que otra petición declaró el residuo justo cuando esta abre su
// transacción (después de sus validaciones con la instancia en memoria).
test('B1: submit relee el residuo con bloqueo dentro de la transacción y rechaza si ya no está en Borrador', function () {
    ['waste' => $waste] = wasteWithPreapprovedSource();
    $actor = wasteActor(['wastes.submit'], $waste->organization_id);

    $declaredMeanwhile = false;
    Event::listen(TransactionBeginning::class, function () use ($waste, &$declaredMeanwhile) {
        if (! $declaredMeanwhile) {
            $declaredMeanwhile = true;
            DB::table('wastes')->where('id', $waste->id)->update(['status' => Waste::STATUS_DECLARED]);
        }
    });

    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/submit")
        ->assertUnprocessable()
        ->assertJsonValidationErrors('status');

    expect($declaredMeanwhile)->toBeTrue()
        ->and(SecurityLog::query()->where('event_type', 'WASTE_SUBMITTED')->exists())->toBeFalse()
        ->and(WasteTreatmentApproval::query()->where('waste_id', $waste->id)->exists())->toBeFalse();
});

test('submit rechaza si el residuo NO está en Borrador', function () {
    $organization = Organization::factory()->create();
    $waste = Waste::factory()->create(['organization_id' => $organization->id, 'status' => 'DEC']);

    $actor = wasteActor(['wastes.submit'], $organization->id);

    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/submit")
        ->assertUnprocessable()
        ->assertJsonValidationErrors('status');
});

// ---- business_role: SIN restricción -- cualquier rol de negocio declara y clasifica ----

// Antes también clasificaba por start-review/classify; desde la decisión del
// 2026-11-05 la clasificación la dispara la evaluación del Gestor (2026-08-14).
test('una organización SUBGESTOR (transporta pero no trata residuos) declara un residuo igual que cualquier otra', function () {
    $this->seed(WasteTypeSeeder::class);
    $this->seed(MeasurementUnitSeeder::class);
    $this->seed(WasteOperationalStatusSeeder::class);

    $organization = Organization::factory()->create();
    $subgestor = BusinessRole::factory()->create(['can_transport_waste' => true, 'can_treat_waste' => false]);
    OrganizationBusinessRole::query()->create([
        'organization_id' => $organization->id,
        'business_role_id' => $subgestor->id,
        'assigned_at' => now(),
        'is_active' => true,
    ]);

    $actor = wasteActor([...WASTE_ALL_PERMISSIONS, ...WASTE_WORKFLOW_PERMISSIONS], $organization->id);

    $response = $this->actingAs($actor)->postJson('/api/admin/wastes', [
        'name' => 'Residuo declarado por Subgestor',
        'quantity' => 50,
        'generation_date' => now()->toDateString(),
        'waste_category_id' => WasteCategory::factory()->create()->id,
        'generation_frequency_id' => GenerationFrequency::factory()->create()->id,
    ])->assertCreated();

    $waste = Waste::query()->findOrFail($response->json('waste.id'));
    expect($waste->organization_id)->toBe($organization->id)->and($waste->status)->toBe('BR');

    $waste->wasteStreamAssignments()->create([
        'tenant_organization_id' => $waste->tenant_organization_id,
        'organization_id' => $waste->organization_id,
        'waste_stream_id' => WasteStream::factory()->create()->id,
    ]);
    // RN-044 (regla del 2026-11-05): una corriente Y/A exige característica.
    $waste->hazardCharacteristics()->attach(HazardCharacteristic::factory()->create()->id);
    wasteAttachSds($waste); // corriente Y/A = peligroso: exige SDS al declarar

    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/submit")
        ->assertOk()->assertJsonPath('waste.status', 'DEC');
});

test('una organización COMERCIALIZADOR (sin ningún flag de capacidad) también puede declarar un residuo', function () {
    $this->seed(WasteTypeSeeder::class);
    $this->seed(MeasurementUnitSeeder::class);
    $this->seed(WasteOperationalStatusSeeder::class);

    $organization = Organization::factory()->create();
    $comercializador = BusinessRole::factory()->create([
        'can_generate_waste' => false, 'can_transport_waste' => false,
        'can_treat_waste' => false, 'can_approve_treatments' => false, 'can_issue_manifests' => false,
    ]);
    OrganizationBusinessRole::query()->create([
        'organization_id' => $organization->id,
        'business_role_id' => $comercializador->id,
        'assigned_at' => now(),
        'is_active' => true,
    ]);

    $actor = wasteActor(['wastes.create'], $organization->id);

    $this->actingAs($actor)->postJson('/api/admin/wastes', [
        'name' => 'Residuo declarado por Comercializador',
    ])->assertCreated()->assertJsonPath('waste.organization_id', $organization->id);
});

// ---- Cadena Generador -> Subgestor -> Gestor (confirmado por stakeholders reales, 2026-08-09) ----

function wasteSubgestorRelationship(int $generatorOrganizationId, int $subgestorOrganizationId): void
{
    $subgestorBusinessRole = BusinessRole::factory()->create(['can_transport_waste' => true]);
    OrganizationBusinessRole::query()->create([
        'organization_id' => $subgestorOrganizationId,
        'business_role_id' => $subgestorBusinessRole->id,
        'assigned_at' => now(),
        'is_active' => true,
    ]);

    GeneratorSubgestorRelationship::query()->create([
        'generator_organization_id' => $generatorOrganizationId,
        'subgestor_organization_id' => $subgestorOrganizationId,
        'authorized_at' => now(),
        'is_active' => true,
    ]);
}

test('un Subgestor con relación ACTIVA puede VER (show) el residuo de su Generador cliente', function () {
    $generatorOrganization = Organization::factory()->create();
    $subgestorOrganization = Organization::factory()->create();
    wasteSubgestorRelationship($generatorOrganization->id, $subgestorOrganization->id);

    // 'status' => 'DEC': la visibilidad cruzada arranca en "Declarado", no
    // mientras el residuo sigue en Borrador (corrección 2026-08-12, ver
    // `Waste::isForwardableBySubgestor()`).
    $waste = Waste::factory()->create(['organization_id' => $generatorOrganization->id, 'status' => 'DEC']);
    $actor = wasteActor(['wastes.read'], $subgestorOrganization->id);

    $this->actingAs($actor)->getJson("/api/admin/wastes/{$waste->id}")->assertOk();
});

test('un Subgestor SIN relación activa NO puede ver el residuo de un Generador ajeno', function () {
    $generatorOrganization = Organization::factory()->create();
    $subgestorOrganization = Organization::factory()->create();
    // Sin wasteSubgestorRelationship() -- ninguna relación registrada.

    $waste = Waste::factory()->create(['organization_id' => $generatorOrganization->id]);
    $actor = wasteActor(['wastes.read'], $subgestorOrganization->id);

    $this->actingAs($actor)->getJson("/api/admin/wastes/{$waste->id}")->assertForbidden();
});

test('un Subgestor CON relación activa NO puede ver un residuo que sigue en Borrador (BR) -- la visibilidad cruzada arranca en Declarado', function () {
    $generatorOrganization = Organization::factory()->create();
    $subgestorOrganization = Organization::factory()->create();
    wasteSubgestorRelationship($generatorOrganization->id, $subgestorOrganization->id);

    $waste = Waste::factory()->create(['organization_id' => $generatorOrganization->id, 'status' => 'BR']);
    $actor = wasteActor(['wastes.read'], $subgestorOrganization->id);

    $this->actingAs($actor)->getJson("/api/admin/wastes/{$waste->id}")->assertForbidden();

    $response = $this->actingAs($actor)->getJson('/api/admin/wastes')->assertOk();
    expect(collect($response->json('data'))->pluck('id'))->not->toContain($waste->id);
});

test('un Subgestor con relación activa NO puede editar/clasificar/rechazar el residuo de su Generador cliente -- solo VER', function () {
    $generatorOrganization = Organization::factory()->create();
    $subgestorOrganization = Organization::factory()->create();
    wasteSubgestorRelationship($generatorOrganization->id, $subgestorOrganization->id);

    $waste = Waste::factory()->create(['organization_id' => $generatorOrganization->id, 'status' => 'DEC']);
    $actor = wasteActor([...WASTE_ALL_PERMISSIONS, ...WASTE_WORKFLOW_PERMISSIONS], $subgestorOrganization->id);

    $this->actingAs($actor)->putJson("/api/admin/wastes/{$waste->id}", ['name' => 'Editado por Subgestor'])->assertForbidden();
    // WF-WST-014 (decisión 2026-11-05): pedir corrección es del Gestor, no del Subgestor.
    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/reject", ['reason' => 'x'])->assertForbidden();
});

test('index() de un Subgestor incluye los residuos de sus Generadores clientes, además de los suyos propios', function () {
    $generatorOrganization = Organization::factory()->create();
    $subgestorOrganization = Organization::factory()->create();
    wasteSubgestorRelationship($generatorOrganization->id, $subgestorOrganization->id);

    Waste::factory()->create(['organization_id' => $generatorOrganization->id, 'name' => 'Residuo del Generador cliente', 'status' => 'DEC']);
    Waste::factory()->create(['organization_id' => $subgestorOrganization->id, 'name' => 'Residuo propio del Subgestor']);

    $otherOrganization = Organization::factory()->create();
    Waste::factory()->create(['organization_id' => $otherOrganization->id, 'name' => 'Residuo ajeno sin relación']);

    $actor = wasteActor(['wastes.read'], $subgestorOrganization->id);

    $response = $this->actingAs($actor)->getJson('/api/admin/wastes')->assertOk();
    $names = collect($response->json('data'))->pluck('name');

    expect($names)->toContain('Residuo del Generador cliente')
        ->toContain('Residuo propio del Subgestor')
        ->not->toContain('Residuo ajeno sin relación');
});

test('index() NO incluye residuos de un Generador cuya relación con el Subgestor fue REVOCADA', function () {
    $generatorOrganization = Organization::factory()->create();
    $subgestorOrganization = Organization::factory()->create();
    wasteSubgestorRelationship($generatorOrganization->id, $subgestorOrganization->id);
    GeneratorSubgestorRelationship::query()
        ->where('generator_organization_id', $generatorOrganization->id)
        ->update(['is_active' => false]);

    Waste::factory()->create(['organization_id' => $generatorOrganization->id, 'name' => 'Residuo del ex-cliente']);

    $actor = wasteActor(['wastes.read'], $subgestorOrganization->id);

    $response = $this->actingAs($actor)->getJson('/api/admin/wastes')->assertOk();
    expect(collect($response->json('data'))->pluck('name'))->not->toContain('Residuo del ex-cliente');
});

// Corrección del modelo de negocio, 2026-08-12: mismo bloque de arriba,
// espejado para Gestor (relación directa `generator_gestor_relationships`,
// SIN Subgestor de por medio) -- la declaración debe ser visible de
// inmediato, sin que nadie solicite evaluación primero.

function wasteGestorRelationship(int $generatorOrganizationId, int $gestorOrganizationId): void
{
    $gestorBusinessRole = BusinessRole::factory()->create(['can_treat_waste' => true]);
    OrganizationBusinessRole::query()->create([
        'organization_id' => $gestorOrganizationId,
        'business_role_id' => $gestorBusinessRole->id,
        'assigned_at' => now(),
        'is_active' => true,
    ]);

    GeneratorGestorRelationship::query()->create([
        'generator_organization_id' => $generatorOrganizationId,
        'gestor_organization_id' => $gestorOrganizationId,
        'authorized_at' => now(),
        'is_active' => true,
    ]);
}

test('un Gestor con relación ACTIVA puede VER (show) el residuo de su Generador cliente, SIN que nadie haya solicitado evaluación', function () {
    $generatorOrganization = Organization::factory()->create();
    $gestorOrganization = Organization::factory()->create();
    wasteGestorRelationship($generatorOrganization->id, $gestorOrganization->id);

    // 'status' => 'DEC': la visibilidad cruzada arranca en "Declarado", no
    // mientras el residuo sigue en Borrador (corrección 2026-08-12, ver
    // `Waste::isForwardableByGestor()`).
    $waste = Waste::factory()->create(['organization_id' => $generatorOrganization->id, 'status' => 'DEC']);
    $actor = wasteActor(['wastes.read'], $gestorOrganization->id);

    $this->actingAs($actor)->getJson("/api/admin/wastes/{$waste->id}")->assertOk();
});

test('un Gestor SIN relación activa NO puede ver el residuo de un Generador ajeno', function () {
    $generatorOrganization = Organization::factory()->create();
    $gestorOrganization = Organization::factory()->create();
    // Sin wasteGestorRelationship() -- ninguna relación registrada.

    $waste = Waste::factory()->create(['organization_id' => $generatorOrganization->id]);
    $actor = wasteActor(['wastes.read'], $gestorOrganization->id);

    $this->actingAs($actor)->getJson("/api/admin/wastes/{$waste->id}")->assertForbidden();
});

test('un Gestor CON relación activa NO puede ver un residuo que sigue en Borrador (BR) -- la visibilidad cruzada arranca en Declarado', function () {
    $generatorOrganization = Organization::factory()->create();
    $gestorOrganization = Organization::factory()->create();
    wasteGestorRelationship($generatorOrganization->id, $gestorOrganization->id);

    $waste = Waste::factory()->create(['organization_id' => $generatorOrganization->id, 'status' => 'BR']);
    $actor = wasteActor(['wastes.read'], $gestorOrganization->id);

    $this->actingAs($actor)->getJson("/api/admin/wastes/{$waste->id}")->assertForbidden();

    $response = $this->actingAs($actor)->getJson('/api/admin/wastes')->assertOk();
    expect(collect($response->json('data'))->pluck('id'))->not->toContain($waste->id);
});

// Antes también probaba que no podía rechazar; desde la decisión del
// 2026-11-05 (WF-WST-014) sí puede pedir corrección -- ver los tests de reject.
test('un Gestor con relación activa NO puede editar el residuo de su Generador cliente -- solo VER/ofrecer tratamiento', function () {
    $generatorOrganization = Organization::factory()->create();
    $gestorOrganization = Organization::factory()->create();
    wasteGestorRelationship($generatorOrganization->id, $gestorOrganization->id);

    $waste = Waste::factory()->create(['organization_id' => $generatorOrganization->id, 'status' => 'DEC']);
    $actor = wasteActor([...WASTE_ALL_PERMISSIONS, ...WASTE_WORKFLOW_PERMISSIONS], $gestorOrganization->id);

    $this->actingAs($actor)->putJson("/api/admin/wastes/{$waste->id}", ['name' => 'Editado por Gestor'])->assertForbidden();
});

test('index() de un Gestor incluye los residuos de sus Generadores clientes, además de los suyos propios', function () {
    $generatorOrganization = Organization::factory()->create();
    $gestorOrganization = Organization::factory()->create();
    wasteGestorRelationship($generatorOrganization->id, $gestorOrganization->id);

    Waste::factory()->create(['organization_id' => $generatorOrganization->id, 'name' => 'Residuo del Generador cliente (Gestor)', 'status' => 'DEC']);
    Waste::factory()->create(['organization_id' => $gestorOrganization->id, 'name' => 'Residuo propio del Gestor']);

    $otherOrganization = Organization::factory()->create();
    Waste::factory()->create(['organization_id' => $otherOrganization->id, 'name' => 'Residuo ajeno sin relación (Gestor)']);

    $actor = wasteActor(['wastes.read'], $gestorOrganization->id);

    $response = $this->actingAs($actor)->getJson('/api/admin/wastes')->assertOk();
    $names = collect($response->json('data'))->pluck('name');

    expect($names)->toContain('Residuo del Generador cliente (Gestor)')
        ->toContain('Residuo propio del Gestor')
        ->not->toContain('Residuo ajeno sin relación (Gestor)');
});

test('index() NO incluye residuos de un Generador cuya relación con el Gestor fue REVOCADA', function () {
    $generatorOrganization = Organization::factory()->create();
    $gestorOrganization = Organization::factory()->create();
    wasteGestorRelationship($generatorOrganization->id, $gestorOrganization->id);
    GeneratorGestorRelationship::query()
        ->where('generator_organization_id', $generatorOrganization->id)
        ->update(['is_active' => false]);

    Waste::factory()->create(['organization_id' => $generatorOrganization->id, 'name' => 'Residuo del ex-cliente (Gestor)']);

    $actor = wasteActor(['wastes.read'], $gestorOrganization->id);

    $response = $this->actingAs($actor)->getJson('/api/admin/wastes')->assertOk();
    expect(collect($response->json('data'))->pluck('name'))->not->toContain('Residuo del ex-cliente (Gestor)');
});

test('index() con pending_evaluation=1 excluye residuos que YA tienen un tratamiento viable', function () {
    $organization = Organization::factory()->create();
    $wasteWithTreatment = Waste::factory()->create(['organization_id' => $organization->id, 'name' => 'Residuo con tratamiento viable']);
    Waste::factory()->create(['organization_id' => $organization->id, 'name' => 'Residuo pendiente']);

    WasteTreatmentApproval::factory()->create([
        'waste_id' => $wasteWithTreatment->id,
        'technical_status' => 'APPROVED',
        'commercial_status' => 'APPROVED',
        'is_active' => true,
    ]);

    $actor = wasteActor(['wastes.read'], $organization->id);

    $response = $this->actingAs($actor)->getJson('/api/admin/wastes?pending_evaluation=1')->assertOk();
    $names = collect($response->json('data'))->pluck('name');

    expect($names)->toContain('Residuo pendiente')->not->toContain('Residuo con tratamiento viable');
});

// Reporte del usuario (2026-08-13): "marco el check de pendientes de
// evaluación y no aparece ningún residuo; al avanzar a la segunda página sí
// aparecen". Sintoma de un filtro aplicado DESPUÉS de paginar (solo sobre la
// página en curso). El filtro debe aplicarse sobre el conjunto COMPLETO
// ANTES de paginar -- se cubre con más residuos que los que caben en una
// página, y con el mismo valor `true` que manda el cliente (no `1`).
test('pending_evaluation filtra sobre TODO el listado antes de paginar, no solo sobre la página en curso', function () {
    $organization = Organization::factory()->create();
    $actor = wasteActor(['wastes.read'], $organization->id);

    // 3 residuos YA evaluados, creados de ÚLTIMO para que caigan al principio
    // del orden por defecto (created_at desc) -- es decir, en la página 1.
    // Si el filtro se aplicara después de paginar, la página 1 saldría vacía.
    $pendingIds = collect(range(1, 17))
        ->map(fn ($i) => Waste::factory()->create([
            'organization_id' => $organization->id,
            'name' => "Pendiente {$i}",
            'created_at' => now()->subDays(20 - $i),
        ])->id);

    $evaluatedIds = collect(range(1, 3))->map(function ($i) use ($organization) {
        $waste = Waste::factory()->create([
            'organization_id' => $organization->id,
            'name' => "Ya evaluado {$i}",
            'created_at' => now(),
        ]);
        WasteTreatmentApproval::factory()->viable()->create([
            'organization_id' => $organization->id,
            'waste_id' => $waste->id,
        ]);

        return $waste->id;
    });

    $page1 = $this->actingAs($actor)->getJson('/api/admin/wastes?pending_evaluation=true&per_page=15&page=1')->assertOk();

    expect($page1->json('total'))->toBe(17)
        ->and($page1->json('last_page'))->toBe(2)
        ->and($page1->json('data'))->toHaveCount(15);

    $page2 = $this->actingAs($actor)->getJson('/api/admin/wastes?pending_evaluation=true&per_page=15&page=2')->assertOk();
    expect($page2->json('data'))->toHaveCount(2);

    // Ningún residuo ya evaluado aparece en NINGUNA página, y entre ambas
    // páginas se devuelven exactamente los 17 pendientes.
    $returnedIds = collect($page1->json('data'))->pluck('id')
        ->merge(collect($page2->json('data'))->pluck('id'));

    expect($returnedIds->sort()->values()->all())->toBe($pendingIds->sort()->values()->all())
        ->and($returnedIds->intersect($evaluatedIds))->toBeEmpty();
});

// Spec 006 (research R3, contracts/api.md): antes owner/forward/offer. El
// dueño ya no elige tratamiento (abre el modal de contrapartes: `request`) y el
// Subgestor reenvía sobre su solicitud, no desde el residuo (`null`).
test('spec 006 R3: show expone treatment_approval_mode: request para el dueño, null para el Subgestor, offer para el Gestor', function () {
    $generatorOrganization = Organization::factory()->create();
    $subgestorOrganization = Organization::factory()->create();
    $gestorOrganization = Organization::factory()->create();
    wasteSubgestorRelationship($generatorOrganization->id, $subgestorOrganization->id);
    wasteGestorRelationship($generatorOrganization->id, $gestorOrganization->id);

    $waste = Waste::factory()->create(['organization_id' => $generatorOrganization->id, 'status' => 'DEC']);

    $owner = wasteActor(['wastes.read', 'wastes.update', 'treatment_approvals.create'], $generatorOrganization->id);
    $subgestor = wasteActor(['wastes.read', 'treatment_approvals.create'], $subgestorOrganization->id);
    $gestor = wasteActor(['wastes.read', 'treatment_approvals.create'], $gestorOrganization->id);

    $this->actingAs($owner)->getJson("/api/admin/wastes/{$waste->id}")->assertOk()->assertJsonPath('waste.treatment_approval_mode', 'request');
    $this->actingAs($subgestor)->getJson("/api/admin/wastes/{$waste->id}")->assertOk()->assertJsonPath('waste.treatment_approval_mode', null);
    $this->actingAs($gestor)->getJson("/api/admin/wastes/{$waste->id}")->assertOk()->assertJsonPath('waste.treatment_approval_mode', 'offer');

    // Sin permiso para solicitar, el dueño tampoco tiene modo.
    $reader = wasteActor(['wastes.read'], $generatorOrganization->id);
    $this->actingAs($reader)->getJson("/api/admin/wastes/{$waste->id}")->assertOk()->assertJsonPath('waste.treatment_approval_mode', null);
});

// Un residuo retirado de circulacion no debe volver a ofrecerse a un Gestor.
// Un Aprobado si puede reenviarse: una evaluacion adicional no lo hace
// retroceder.
test('un residuo Suspendido ya no es reenviable, pero uno Aprobado si', function () {
    $generatorOrganization = Organization::factory()->create();
    $subgestorOrganization = Organization::factory()->create();
    wasteSubgestorRelationship($generatorOrganization->id, $subgestorOrganization->id);

    $subgestor = wasteActor(['wastes.read', 'treatment_approvals.create'], $subgestorOrganization->id);

    $approved = Waste::factory()->create([
        'organization_id' => $generatorOrganization->id,
        'status' => Waste::STATUS_APPROVED,
    ]);
    $suspended = Waste::factory()->create([
        'organization_id' => $generatorOrganization->id,
        'status' => Waste::STATUS_SUSPENDED,
    ]);

    expect($approved->isForwardableBySubgestor($subgestor))->toBeTrue()
        ->and($suspended->isForwardableBySubgestor($subgestor))->toBeFalse();
});

// startReview/classify (DEC->REV, REV->CLS manuales) se eliminaron junto con
// sus rutas (decisión 2026-11-05): ver el test de 404. Desde la decisión del
// 2026-08-14 esas transiciones las dispara la evaluación del Gestor.

// WF-WST-014 (decisión 2026-11-05): el actor es el Gestor vinculado; antes
// estos tests usaban al dueño del residuo.
test('WF-WST-014: reject revierte DEC o REV a BR y guarda la razón en security_logs', function () {
    $generatorOrganization = Organization::factory()->create();
    $gestorOrganization = Organization::factory()->create();
    wasteGestorRelationship($generatorOrganization->id, $gestorOrganization->id);
    $waste = Waste::factory()->create(['organization_id' => $generatorOrganization->id, 'status' => 'REV']);
    // En REV, solo el Gestor que lo está evaluando (ajuste 2026-11-05).
    wasteActiveEvaluation($waste, $gestorOrganization);

    $actor = wasteActor(['wastes.reject'], $gestorOrganization->id);

    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/reject", [
        'reason' => 'Documentación incompleta',
    ])->assertOk()->assertJsonPath('waste.status', 'BR');

    $log = SecurityLog::query()->where('event_type', 'WASTE_REJECTED')->latest('id')->first();
    expect($log)->not->toBeNull()
        ->and($log->metadata['reason'])->toBe('Documentación incompleta');
});

test('WF-WST-014: reject exige el motivo (reason)', function () {
    $generatorOrganization = Organization::factory()->create();
    $gestorOrganization = Organization::factory()->create();
    wasteGestorRelationship($generatorOrganization->id, $gestorOrganization->id);
    $waste = Waste::factory()->create(['organization_id' => $generatorOrganization->id, 'status' => 'DEC']);

    $actor = wasteActor(['wastes.reject'], $gestorOrganization->id);

    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/reject", [])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('reason');
});

test('workflow: reject NO requiere wastes.update, solo wastes.reject (WF-WST-014)', function () {
    $generatorOrganization = Organization::factory()->create();
    $gestorOrganization = Organization::factory()->create();
    wasteGestorRelationship($generatorOrganization->id, $gestorOrganization->id);
    $waste = Waste::factory()->create(['organization_id' => $generatorOrganization->id, 'status' => 'DEC']);

    // Sin wastes.update, SÍ puede pedir corrección con solo wastes.reject.
    $this->actingAs(wasteActor(['wastes.reject'], $gestorOrganization->id))
        ->postJson("/api/admin/wastes/{$waste->id}/reject", ['reason' => 'Corregir cantidad'])
        ->assertOk();
});

// ---- Características especiales: las marca el Gestor, no el Generador ----
// Corrección del modelo de negocio (confirmada por el usuario, 2026-08-13):
// SDS, caracterización química, transporte especial y EPP son exigencias del
// TRATAMIENTO que asigna el Gestor al evaluar, no propiedades que declare el
// Generador. El endpoint de declaración dejó de aceptarlas.

test('store ignora las características especiales enviadas por el Generador', function () {
    $this->seed(WasteTypeSeeder::class);
    $this->seed(MeasurementUnitSeeder::class);
    $this->seed(WasteOperationalStatusSeeder::class);

    $organization = Organization::factory()->create();
    $actor = wasteActor(['wastes.create'], $organization->id);

    $this->actingAs($actor)->postJson('/api/admin/wastes', [
        'name' => 'Residuo con especiales coladas',
        'requires_sds' => true,
        'requires_characterization' => true,
        'requires_special_transport' => true,
        'requires_special_ppe' => true,
    ])->assertCreated();

    $waste = Waste::query()->where('name', 'Residuo con especiales coladas')->firstOrFail();

    expect($waste->requires_sds)->toBeFalse()
        ->and($waste->requires_characterization)->toBeFalse()
        ->and($waste->requires_special_transport)->toBeFalse()
        ->and($waste->requires_special_ppe)->toBeFalse();
});

test('update tampoco permite al Generador cambiar las características especiales', function () {
    $organization = Organization::factory()->create();
    $waste = Waste::factory()->create([
        'organization_id' => $organization->id,
        'requires_special_ppe' => false,
        'requires_special_transport' => false,
    ]);
    $actor = wasteActor(['wastes.update'], $organization->id);

    $this->actingAs($actor)->putJson("/api/admin/wastes/{$waste->id}", [
        'name' => $waste->name,
        'requires_special_ppe' => true,
        'requires_special_transport' => true,
    ])->assertOk();

    expect($waste->fresh()->requires_special_ppe)->toBeFalse()
        ->and($waste->fresh()->requires_special_transport)->toBeFalse();
});

// ---- Clasificación N:M: syncWasteStreams/syncUnCodes/syncHazardCharacteristics ----

test('syncWasteStreams reemplaza la pivote completa', function () {
    $organization = Organization::factory()->create();
    $waste = Waste::factory()->create(['organization_id' => $organization->id]);
    $streamA = WasteStream::factory()->create();
    $streamB = WasteStream::factory()->create();

    $actor = wasteActor(['wastes.update'], $organization->id);

    $this->actingAs($actor)->putJson("/api/admin/wastes/{$waste->id}/waste-streams", [
        'waste_stream_ids' => [$streamA->id, $streamB->id],
    ])->assertOk();

    expect($waste->wasteStreams()->count())->toBe(2);
});

test('syncUnCodes reemplaza la pivote completa', function () {
    $organization = Organization::factory()->create();
    $waste = Waste::factory()->create(['organization_id' => $organization->id]);
    $unCode = UnCode::factory()->create();

    $actor = wasteActor(['wastes.update'], $organization->id);

    $this->actingAs($actor)->putJson("/api/admin/wastes/{$waste->id}/un-codes", [
        'un_code_ids' => [$unCode->id],
    ])->assertOk();

    expect($waste->wasteUnCodes()->count())->toBe(1);
});

test('syncHazardCharacteristics reemplaza la pivote Y recalcula waste_danger (mayor risk_level)', function () {
    $organization = Organization::factory()->create();
    $waste = Waste::factory()->create(['organization_id' => $organization->id]);
    $low = HazardCharacteristic::factory()->create(['code' => 'IRRITANTE', 'risk_level' => 1]);
    $high = HazardCharacteristic::factory()->create(['code' => 'TOXICO', 'risk_level' => 7]);

    $actor = wasteActor(['wastes.update'], $organization->id);

    $this->actingAs($actor)->putJson("/api/admin/wastes/{$waste->id}/hazard-characteristics", [
        'hazard_characteristic_ids' => [$low->id, $high->id],
    ])->assertOk()->assertJsonPath('waste.waste_danger', 'TOXICO');

    expect($waste->fresh()->waste_danger)->toBe('TOXICO');
});

test('syncHazardCharacteristics con arreglo vacío deja waste_danger en NULL', function () {
    $organization = Organization::factory()->create();
    $waste = Waste::factory()->create(['organization_id' => $organization->id]);
    $characteristic = HazardCharacteristic::factory()->create(['risk_level' => 5]);
    $waste->hazardCharacteristics()->sync([$characteristic->id]);
    $waste->recalculateWasteDanger();
    expect($waste->fresh()->waste_danger)->not->toBeNull();

    $actor = wasteActor(['wastes.update'], $organization->id);

    $this->actingAs($actor)->putJson("/api/admin/wastes/{$waste->id}/hazard-characteristics", [
        'hazard_characteristic_ids' => [],
    ])->assertOk()->assertJsonPath('waste.waste_danger', null);
});

// Pedido explícito del usuario: la peligrosidad debe leerse siempre con la
// palabra completa en la UI, no con el `code` corto cacheado en
// `waste_danger` -- ver Waste::wasteDangerCharacteristic().
test('index/show/syncHazardCharacteristics exponen waste_danger_characteristic.name (no solo el code corto)', function () {
    $organization = Organization::factory()->create();
    $waste = Waste::factory()->create(['organization_id' => $organization->id]);
    $characteristic = HazardCharacteristic::factory()->create(['code' => 'TOX', 'name' => 'TOXICO', 'risk_level' => 7]);

    $actor = wasteActor(['wastes.update', 'wastes.read'], $organization->id);

    $this->actingAs($actor)->putJson("/api/admin/wastes/{$waste->id}/hazard-characteristics", [
        'hazard_characteristic_ids' => [$characteristic->id],
    ])->assertOk()
        ->assertJsonPath('waste.waste_danger', 'TOX')
        ->assertJsonPath('waste.waste_danger_characteristic.name', 'TOXICO');

    $this->actingAs($actor)->getJson("/api/admin/wastes/{$waste->id}")
        ->assertOk()
        ->assertJsonPath('waste.waste_danger_characteristic.name', 'TOXICO');

    $this->actingAs($actor)->getJson('/api/admin/wastes')
        ->assertOk()
        ->assertJsonPath('data.0.waste_danger_characteristic.name', 'TOXICO');
});

// ---- Hallazgo Baja (especialista-seguridad): cobertura de IDOR cross-tenant en syncWasteStreams/syncUnCodes ----
// La lógica de assertWasteStreamsAccessibleBy()/assertUnCodesAccessibleBy() ya existe y es
// correcta (replicada del fix aplicado en BranchTreatmentController) -- estos tests solo agregan
// la cobertura que faltaba. Mismo patrón exacto que BranchTreatmentControllerTest.

test('syncWasteStreams rechaza un waste_stream_id privado de OTRO tenant (IDOR)', function () {
    $ownOrganization = Organization::factory()->create();
    $otherOrganization = Organization::factory()->create();
    $waste = Waste::factory()->create(['organization_id' => $ownOrganization->id]);
    $foreignWasteStream = WasteStream::factory()->create(['tenant_organization_id' => $otherOrganization->id]);

    $actor = wasteActor(['wastes.update'], $ownOrganization->id);

    $this->actingAs($actor)->putJson("/api/admin/wastes/{$waste->id}/waste-streams", [
        'waste_stream_ids' => [$foreignWasteStream->id],
    ])->assertUnprocessable()->assertJsonValidationErrors('waste_stream_ids');

    expect($waste->wasteStreams()->count())->toBe(0);
});

test('syncUnCodes rechaza un un_code_id privado de OTRO tenant (IDOR)', function () {
    $ownOrganization = Organization::factory()->create();
    $otherOrganization = Organization::factory()->create();
    $waste = Waste::factory()->create(['organization_id' => $ownOrganization->id]);
    $foreignUnCode = UnCode::factory()->create(['tenant_organization_id' => $otherOrganization->id]);

    $actor = wasteActor(['wastes.update'], $ownOrganization->id);

    $this->actingAs($actor)->putJson("/api/admin/wastes/{$waste->id}/un-codes", [
        'un_code_ids' => [$foreignUnCode->id],
    ])->assertUnprocessable()->assertJsonValidationErrors('un_code_ids');

    expect($waste->wasteUnCodes()->count())->toBe(0);
});

// ---- show(): eager-load de relaciones ----

test('show carga las relaciones esperadas', function () {
    $organization = Organization::factory()->create();
    $waste = Waste::factory()->create(['organization_id' => $organization->id]);

    $actor = wasteActor(['wastes.read'], $organization->id);

    $response = $this->actingAs($actor)->getJson("/api/admin/wastes/{$waste->id}")->assertOk();

    $response->assertJsonStructure([
        'waste' => [
            'id', 'organization', 'waste_type', 'measurement_unit', 'operational_status',
        ],
    ]);
});

// Gap de contrato de API (frontend Residuos): show() debe exponer
// has_viable_treatment (Waste::hasViableTreatment() ya existía como método
// del modelo, pero nunca se serializaba en la respuesta JSON).
test('show incluye has_viable_treatment: true solo cuando existe una aprobación con AMBOS ejes APPROVED', function () {
    $organization = Organization::factory()->create();
    $waste = Waste::factory()->create(['organization_id' => $organization->id]);

    $actor = wasteActor(['wastes.read'], $organization->id);

    $this->actingAs($actor)->getJson("/api/admin/wastes/{$waste->id}")
        ->assertOk()
        ->assertJsonPath('waste.has_viable_treatment', false);

    WasteTreatmentApproval::factory()->viable()->create(['waste_id' => $waste->id]);

    $this->actingAs($actor)->getJson("/api/admin/wastes/{$waste->id}")
        ->assertOk()
        ->assertJsonPath('waste.has_viable_treatment', true);
});

// ---- activity() ----

// Reporte del usuario (2026-08-14): como Gestor evaluando un residuo, la
// pestaña Actividad devolvía "No tiene acceso a este residuo". `activity()`
// usaba `isAccessibleBy()` (dueño o platform staff) mientras `show()` usa
// `WastePolicy::view()`, que sí contempla al Gestor/Subgestor vinculado.
// Incoherente: si puede ver el residuo, puede ver su trazabilidad.

test('activity: un Gestor con relación ACTIVA hacia el Generador puede ver la trazabilidad', function () {
    $generatorOrganization = Organization::factory()->create();
    $gestorOrganization = Organization::factory()->create();
    wasteGestorRelationship($generatorOrganization->id, $gestorOrganization->id);

    $waste = Waste::factory()->create(['organization_id' => $generatorOrganization->id, 'status' => 'CLS']);
    $actor = wasteActor(['audit.read'], $gestorOrganization->id);

    $this->actingAs($actor)->getJson("/api/admin/wastes/{$waste->id}/activity")->assertOk();
});

test('activity: un Subgestor con relación ACTIVA también puede verla', function () {
    $generatorOrganization = Organization::factory()->create();
    $subgestorOrganization = Organization::factory()->create();
    wasteSubgestorRelationship($generatorOrganization->id, $subgestorOrganization->id);

    $waste = Waste::factory()->create(['organization_id' => $generatorOrganization->id, 'status' => 'CLS']);
    $actor = wasteActor(['audit.read'], $subgestorOrganization->id);

    $this->actingAs($actor)->getJson("/api/admin/wastes/{$waste->id}/activity")->assertOk();
});

test('activity: sigue DENEGANDO a un actor sin relación con el Generador', function () {
    $generatorOrganization = Organization::factory()->create();
    $waste = Waste::factory()->create(['organization_id' => $generatorOrganization->id, 'status' => 'CLS']);

    $actor = wasteActor(['audit.read'], Organization::factory()->create()->id);

    $this->actingAs($actor)->getJson("/api/admin/wastes/{$waste->id}/activity")->assertForbidden();
});

// Segunda mitad del mismo reporte: la evaluación ya resuelta (con tratamiento
// asignado) no dejaba rastro en la Actividad del residuo. Faltaban DOS cosas:
// los eventos no estaban en WASTE_EVENTS, y no llevaban `waste_id` en su
// metadata, así que tampoco habrían cruzado el filtro.
test('activity incluye los eventos de EVALUACIÓN del residuo, no solo los de declaración', function () {
    // El motor de Workflow gobierna las transiciones de la evaluación y
    // autoriza por ROL (`workflow_transition_roles`), no por permiso -- de ahí
    // el seed y el rol ADMINISTRADOR, misma equivalencia que documenta
    // `treatmentApprovalActor()` en WasteTreatmentApprovalControllerTest.
    $this->seed(RoleSeeder::class);
    $this->seed(RespelStatusSeeder::class);
    $this->seed(WorkflowSeeder::class);

    $organization = Organization::factory()->create();
    // Spec 008, revisión T031 (M2): un residuo en Borrador no admite acciones
    // de evaluación; antes el factory lo dejaba en BR y la acción pasaba.
    $waste = Waste::factory()->create(['organization_id' => $organization->id, 'status' => Waste::STATUS_IN_REVIEW]);
    $approval = WasteTreatmentApproval::factory()->create([
        'organization_id' => $organization->id,
        'waste_id' => $waste->id,
    ]);

    $actor = wasteActor(['audit.read', 'treatment_approvals.evaluate', 'treatment_approvals.update'], $organization->id);
    UserRole::query()->create([
        'user_id' => $actor->id,
        'role_id' => Role::query()->where('code', 'ADMINISTRADOR')->firstOrFail()->id,
        'is_active' => true,
    ]);

    $this->actingAs($actor)->postJson("/api/admin/treatment-approvals/{$approval->id}/approve-technical")->assertOk();

    $response = $this->actingAs($actor)->getJson("/api/admin/wastes/{$waste->id}/activity")->assertOk();

    expect(collect($response->json('data'))->pluck('event_type'))
        ->toContain('WASTE_TREATMENT_APPROVAL_TECHNICAL_APPROVED');
});

test('activity exige AMBOS: audit.read Y accesibilidad del residuo', function () {
    $organization = Organization::factory()->create();
    $waste = Waste::factory()->create(['organization_id' => $organization->id]);

    $noAuditRead = wasteActor(['wastes.update', 'wastes.activate', 'wastes.deactivate'], $organization->id);
    $this->actingAs($noAuditRead)->getJson("/api/admin/wastes/{$waste->id}/activity")->assertForbidden();

    $actor = wasteActor(['wastes.update', 'wastes.activate', 'wastes.deactivate', 'audit.read'], $organization->id);
    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/deactivate")->assertOk();

    $response = $this->actingAs($actor)->getJson("/api/admin/wastes/{$waste->id}/activity")->assertOk();
    $events = collect($response->json('data'))->pluck('event_type');
    expect($events)->toContain('WASTE_DEACTIVATED');
});

// ---- Fase 1: suspender / reactivar (APR <-> SUS), exclusivo de EcoLink ----
//
// Un residuo Aprobado ya arrastra solicitudes, programaciones y certificados:
// no retrocede a Borrador ni lo edita libremente su dueño. Retirarlo de
// circulación conservando la trazabilidad es SUS, y solo lo hace EcoLink.

test('el staff de EcoLink suspende un residuo Aprobado y luego lo reactiva', function () {
    $waste = Waste::factory()->create(['status' => Waste::STATUS_APPROVED]);
    $actor = wastePlatformStaffActor(['wastes.suspend']);

    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/suspend", [
        'reason' => 'Licencia ambiental del Gestor vencida.',
    ])->assertOk()->assertJsonPath('waste.status', Waste::STATUS_SUSPENDED);

    // El motivo queda en la trazabilidad, no solo en la respuesta.
    $log = SecurityLog::query()->where('event_type', 'WASTE_SUSPENDED')->first();
    expect($log)->not->toBeNull()
        ->and($log->metadata['waste_id'] ?? null)->toBe($waste->id)
        ->and($log->metadata['reason'] ?? null)->toContain('Licencia');

    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/reactivate")
        ->assertOk()->assertJsonPath('waste.status', Waste::STATUS_APPROVED);
});

test('suspender exige un motivo', function () {
    $waste = Waste::factory()->create(['status' => Waste::STATUS_APPROVED]);
    $actor = wastePlatformStaffActor(['wastes.suspend']);

    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/suspend")
        ->assertUnprocessable()->assertJsonValidationErrors('reason');

    expect($waste->fresh()->status)->toBe(Waste::STATUS_APPROVED);
});

test('una organización cliente NO puede suspender, aunque tenga el permiso', function () {
    $organization = Organization::factory()->create();
    $waste = Waste::factory()->create([
        'organization_id' => $organization->id,
        'status' => Waste::STATUS_APPROVED,
    ]);

    // Doble barrera: el permiso solo no alcanza, hace falta ser staff de la
    // plataforma. Ni siquiera sobre un residuo propio.
    $actor = wasteActor(['wastes.suspend'], $organization->id);

    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/suspend", [
        'reason' => 'Ya no lo generamos.',
    ])->assertForbidden();

    expect($waste->fresh()->status)->toBe(Waste::STATUS_APPROVED);
});

test('el staff de EcoLink sin el permiso wastes.suspend tampoco puede suspender', function () {
    $waste = Waste::factory()->create(['status' => Waste::STATUS_APPROVED]);
    $actor = wastePlatformStaffActor(['wastes.read']);

    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/suspend", [
        'reason' => 'Motivo cualquiera.',
    ])->assertForbidden();

    expect($waste->fresh()->status)->toBe(Waste::STATUS_APPROVED);
});

test('solo se suspende desde Aprobado: un residuo Clasificado no es suspendible', function () {
    $waste = Waste::factory()->create(['status' => Waste::STATUS_CLASSIFIED]);
    $actor = wastePlatformStaffActor(['wastes.suspend']);

    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/suspend", [
        'reason' => 'Motivo cualquiera.',
    ])->assertUnprocessable()->assertJsonValidationErrors('status');

    expect($waste->fresh()->status)->toBe(Waste::STATUS_CLASSIFIED);
});

// ---- Fase 3: blindaje posterior a la aprobación (2026-08-15) ----
//
// Un residuo APROBADO o SUSPENDIDO ya arrastra solicitudes, programaciones y
// certificados: editarlo dejaría esos documentos describiendo algo distinto.
// El camino previsto es crear un residuo NUEVO; las correcciones puntuales las
// ejecuta EcoLink por soporte.

test('el dueño NO puede editar un residuo Aprobado', function () {
    $organization = Organization::factory()->create();
    $waste = Waste::factory()->create([
        'organization_id' => $organization->id,
        'status' => Waste::STATUS_APPROVED,
        'name' => 'Nombre original',
    ]);

    $actor = wasteActor(['wastes.read', 'wastes.update'], $organization->id);

    $this->actingAs($actor)->putJson("/api/admin/wastes/{$waste->id}", [
        'name' => 'Nombre cambiado',
    ])->assertForbidden();

    expect($waste->fresh()->name)->toBe('Nombre original');
});

test('tampoco un residuo Suspendido', function () {
    $organization = Organization::factory()->create();
    $waste = Waste::factory()->create([
        'organization_id' => $organization->id,
        'status' => Waste::STATUS_SUSPENDED,
        'name' => 'Nombre original',
    ]);

    $actor = wasteActor(['wastes.read', 'wastes.update'], $organization->id);

    $this->actingAs($actor)->putJson("/api/admin/wastes/{$waste->id}", [
        'name' => 'Nombre cambiado',
    ])->assertForbidden();

    expect($waste->fresh()->name)->toBe('Nombre original');
});

// El camino de soporte: las correcciones puntuales las ejecuta EcoLink.
test('el staff de EcoLink SÍ puede corregir un residuo Aprobado', function () {
    $waste = Waste::factory()->create([
        'status' => Waste::STATUS_APPROVED,
        'name' => 'Nombre original',
    ]);

    $actor = wastePlatformStaffActor(['wastes.read', 'wastes.update']);

    $this->actingAs($actor)->putJson("/api/admin/wastes/{$waste->id}", [
        'name' => 'Nombre corregido por soporte',
    ])->assertOk();

    expect($waste->fresh()->name)->toBe('Nombre corregido por soporte');
});

test('un residuo en Clasificado sigue siendo editable por su dueño', function () {
    $organization = Organization::factory()->create();
    $waste = Waste::factory()->create([
        'organization_id' => $organization->id,
        'status' => Waste::STATUS_CLASSIFIED,
        'name' => 'Nombre original',
    ]);

    $actor = wasteActor(['wastes.read', 'wastes.update'], $organization->id);

    $this->actingAs($actor)->putJson("/api/admin/wastes/{$waste->id}", [
        'name' => 'Nombre cambiado',
    ])->assertOk();

    expect($waste->fresh()->name)->toBe('Nombre cambiado');
});

// Desactivar un residuo aprobado es "retirarlo de circulación" por otro
// nombre, y eso quedó reservado a EcoLink vía suspensión. El mismo gate
// `update` cubre `deactivate()`, así que la puerta es una sola.
test('el dueño NO puede desactivar un residuo Aprobado: eso es suspender, y es de EcoLink', function () {
    $organization = Organization::factory()->create();
    $waste = Waste::factory()->create([
        'organization_id' => $organization->id,
        'status' => Waste::STATUS_APPROVED,
        'is_active' => true,
    ]);

    $actor = wasteActor(['wastes.read', 'wastes.deactivate', 'wastes.update'], $organization->id);

    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/deactivate")->assertForbidden();

    expect($waste->fresh()->is_active)->toBeTrue();
});

test('tampoco puede cambiarle las corrientes asignadas', function () {
    $organization = Organization::factory()->create();
    $waste = Waste::factory()->create([
        'organization_id' => $organization->id,
        'status' => Waste::STATUS_APPROVED,
    ]);

    $actor = wasteActor(['wastes.read', 'wastes.update'], $organization->id);

    $this->actingAs($actor)->putJson("/api/admin/wastes/{$waste->id}/waste-streams", [
        'waste_stream_ids' => [],
    ])->assertForbidden();
});

// Un residuo ya APROBADO no es trabajo pendiente. Antes se quedaba para
// siempre en la bandeja del Gestor como si nadie lo hubiera evaluado, porque
// el filtro solo miraba `withoutViableTreatment()` (decisión del usuario,
// 2026-08-18).
test('pendientes de evaluación excluye los residuos ya Aprobados o Suspendidos', function () {
    $organization = Organization::factory()->create();

    $pending = Waste::factory()->create([
        'organization_id' => $organization->id,
        'status' => Waste::STATUS_DECLARED,
    ]);
    $approved = Waste::factory()->create([
        'organization_id' => $organization->id,
        'status' => Waste::STATUS_APPROVED,
    ]);
    $suspended = Waste::factory()->create([
        'organization_id' => $organization->id,
        'status' => Waste::STATUS_SUSPENDED,
    ]);

    $actor = wasteActor(['wastes.read'], $organization->id);

    $ids = collect($this->actingAs($actor)->getJson('/api/admin/wastes?pending_evaluation=1')
        ->assertOk()->json('data'))->pluck('id');

    expect($ids)->toContain($pending->id)
        ->and($ids)->not->toContain($approved->id)
        ->and($ids)->not->toContain($suspended->id);

    // Y siguen siendo consultables aparte, por estado -- no desaparecen.
    $approvedIds = collect($this->actingAs($actor)->getJson('/api/admin/wastes?status=APR')
        ->assertOk()->json('data'))->pluck('id');

    expect($approvedIds)->toContain($approved->id);
});

// Fichas de un clic del listado (pedido del usuario, 2026-11-03): un conteo
// por estado del flujo y otro de "Pendientes de evaluación", con la MISMA
// visibilidad que el listado y la MISMA regla que el filtro pending_evaluation.
test('index() cuenta los residuos por estado del flujo y los pendientes de evaluación', function () {
    $organization = Organization::factory()->create();
    $otherOrganization = Organization::factory()->create();

    Waste::factory()->count(2)->create(['organization_id' => $organization->id, 'status' => Waste::STATUS_DECLARED]);
    Waste::factory()->create(['organization_id' => $organization->id, 'status' => Waste::STATUS_IN_REVIEW]);
    $evaluated = Waste::factory()->create(['organization_id' => $organization->id, 'status' => Waste::STATUS_CLASSIFIED]);
    Waste::factory()->create(['organization_id' => $organization->id, 'status' => Waste::STATUS_APPROVED]);
    Waste::factory()->count(4)->create(['organization_id' => $otherOrganization->id, 'status' => Waste::STATUS_DECLARED]);

    WasteTreatmentApproval::factory()->create([
        'waste_id' => $evaluated->id,
        'technical_status' => 'APPROVED',
        'commercial_status' => 'APPROVED',
        'is_active' => true,
    ]);

    $actor = wasteActor(['wastes.read'], $organization->id);
    $kpis = $this->actingAs($actor)->getJson('/api/admin/wastes')->assertOk()->json('kpis');

    expect($kpis['total'])->toBe(5)
        ->and($kpis['by_status'])->toBe(['BR' => 0, 'DEC' => 2, 'REV' => 1, 'CLS' => 1, 'APR' => 1, 'SUS' => 0])
        // DEC x2 + REV: el CLS ya tiene tratamiento viable y el APR no es trabajo pendiente.
        ->and($kpis['pending_evaluation'])->toBe(3);
});

// RN-047 ("todo residuo deberá poseer un código interno único") -- el
// sistema PROPONE un consecutivo RES-0001 por organización y el usuario
// puede cambiarlo (decisión del usuario, 2026-11-03, opción 3).

test('store sin código asigna el consecutivo RES-0001 de la organización (RN-047)', function () {
    $organization = Organization::factory()->create();
    $actor = wasteActor(['wastes.create'], $organization->id);

    $this->actingAs($actor)->postJson('/api/admin/wastes', ['name' => 'Primero'])
        ->assertCreated()->assertJsonPath('waste.code', 'RES-0001');
    $this->actingAs($actor)->postJson('/api/admin/wastes', ['name' => 'Segundo', 'code' => ''])
        ->assertCreated()->assertJsonPath('waste.code', 'RES-0002');
});

test('el consecutivo sigue al mayor RES-NNNN de la organización e ignora otros formatos y otras organizaciones (RN-047)', function () {
    $organization = Organization::factory()->create();
    $otherOrganization = Organization::factory()->create();
    Waste::factory()->create(['organization_id' => $organization->id, 'code' => 'RES-0007']);
    Waste::factory()->create(['organization_id' => $organization->id, 'code' => 'LOTE-9999']);
    Waste::factory()->create(['organization_id' => $otherOrganization->id, 'code' => 'RES-0050']);
    $actor = wasteActor(['wastes.create'], $organization->id);

    $this->actingAs($actor)->postJson('/api/admin/wastes', ['name' => 'Siguiente'])
        ->assertCreated()->assertJsonPath('waste.code', 'RES-0008');
});

test('el consecutivo no reutiliza el número de un residuo eliminado (RN-047)', function () {
    $organization = Organization::factory()->create();
    Waste::factory()->create(['organization_id' => $organization->id, 'code' => 'RES-0003'])->delete();
    $actor = wasteActor(['wastes.create'], $organization->id);

    $this->actingAs($actor)->postJson('/api/admin/wastes', ['name' => 'Tras eliminado'])
        ->assertCreated()->assertJsonPath('waste.code', 'RES-0004');
});

test('store respeta el código que el usuario escribe en vez del propuesto (RN-047)', function () {
    $organization = Organization::factory()->create();
    $actor = wasteActor(['wastes.create'], $organization->id);

    $this->actingAs($actor)->postJson('/api/admin/wastes', ['name' => 'Propio', 'code' => 'ACEITE-01'])
        ->assertCreated()->assertJsonPath('waste.code', 'ACEITE-01');
});

test('update no permite dejar el residuo sin código (RN-047)', function () {
    $organization = Organization::factory()->create();
    $waste = Waste::factory()->create(['organization_id' => $organization->id]);
    $actor = wasteActor(['wastes.update'], $organization->id);

    $this->actingAs($actor)->putJson("/api/admin/wastes/{$waste->id}", ['code' => ''])
        ->assertUnprocessable()->assertJsonValidationErrors('code');
    $this->actingAs($actor)->putJson("/api/admin/wastes/{$waste->id}", ['code' => 'NUEVO-1'])
        ->assertOk()->assertJsonPath('waste.code', 'NUEVO-1');
});

test('next-code propone el siguiente código de la organización del tenant, ignorando organization_id ajeno (RN-047)', function () {
    $organization = Organization::factory()->create();
    $otherOrganization = Organization::factory()->create();
    Waste::factory()->create(['organization_id' => $organization->id, 'code' => 'RES-0002']);
    $actor = wasteActor(['wastes.create'], $organization->id);

    $this->actingAs($actor)->getJson("/api/admin/wastes/next-code?organization_id={$otherOrganization->id}")
        ->assertOk()->assertExactJson(['code' => 'RES-0003']);
});

test('next-code con platform staff exige organization_id (RN-047)', function () {
    $organization = Organization::factory()->create();
    $actor = wastePlatformStaffActor(['wastes.create']);

    $this->actingAs($actor)->getJson('/api/admin/wastes/next-code')
        ->assertUnprocessable()->assertJsonValidationErrors('organization_id');
    $this->actingAs($actor)->getJson("/api/admin/wastes/next-code?organization_id={$organization->id}")
        ->assertOk()->assertExactJson(['code' => 'RES-0001']);
});

test('next-code exige permiso de crear residuos', function () {
    $organization = Organization::factory()->create();
    $actor = wasteActor(['wastes.read'], $organization->id);

    $this->actingAs($actor)->getJson('/api/admin/wastes/next-code')->assertForbidden();
});

// ---- Flujo del residuo: el actor de las transiciones es el Gestor (decisión 2026-11-05) ----
//
// Desde la decisión del 2026-08-14 el estado del residuo lo gobierna la
// evaluación del Gestor de forma automática (WasteEvaluationStatusService::
// syncWasteStatus: DEC->REV al iniciar una evaluación, REV->CLS con la
// aprobación técnica, CLS->APR con la final). Las transiciones manuales
// start-review y classify eran del flujo viejo y solo las podía usar el dueño,
// al revés del diagrama canónico (WF-WST-002/003): se retiran.

test('decisión 2026-11-05: las rutas manuales start-review y classify ya no existen (404)', function (string $suffix) {
    $organization = Organization::factory()->create();
    $waste = Waste::factory()->create(['organization_id' => $organization->id, 'status' => Waste::STATUS_DECLARED]);
    $actor = wastePlatformStaffActor([...WASTE_ALL_PERMISSIONS, ...WASTE_WORKFLOW_PERMISSIONS]);

    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}{$suffix}")->assertNotFound();

    expect($waste->fresh()->status)->toBe(Waste::STATUS_DECLARED);
})->with(['start-review' => '/start-review', 'classify' => '/classify']);

// WF-WST-014 (pedir corrección, DEC|REV -> BR): lo hacen el Gestor con relación
// activa con el Generador y el personal de EcoLink, no el dueño (decisión
// 2026-11-05).
// En REV ahora se exige además una evaluación activa propia (ajuste del
// 2026-11-05, ver los tests de "según el estado" más abajo).
test('WF-WST-014 (decisión 2026-11-05): un Gestor con relación activa devuelve a Borrador un residuo Declarado, aunque no lo esté evaluando', function (string $status) {
    $generatorOrganization = Organization::factory()->create();
    $gestorOrganization = Organization::factory()->create();
    wasteGestorRelationship($generatorOrganization->id, $gestorOrganization->id);
    $waste = Waste::factory()->create(['organization_id' => $generatorOrganization->id, 'status' => $status]);

    $this->actingAs(wasteActor(['wastes.reject'], $gestorOrganization->id))
        ->postJson("/api/admin/wastes/{$waste->id}/reject", ['reason' => 'Falta la ficha técnica'])
        ->assertOk()
        ->assertJsonPath('waste.status', Waste::STATUS_DRAFT);

    $log = SecurityLog::query()->where('event_type', 'WASTE_REJECTED')->sole();
    expect($log->metadata['reason'])->toBe('Falta la ficha técnica');
})->with([Waste::STATUS_DECLARED]);

test('WF-WST-014 (decisión 2026-11-05): un Gestor SIN relación activa con el Generador no puede devolver el residuo (403)', function () {
    $generatorOrganization = Organization::factory()->create();
    $gestorOrganization = Organization::factory()->create();
    $waste = Waste::factory()->create(['organization_id' => $generatorOrganization->id, 'status' => Waste::STATUS_DECLARED]);

    $this->actingAs(wasteActor(['wastes.reject'], $gestorOrganization->id))
        ->postJson("/api/admin/wastes/{$waste->id}/reject", ['reason' => 'x'])
        ->assertForbidden();

    expect($waste->fresh()->status)->toBe(Waste::STATUS_DECLARED);
});

test('WF-WST-014 (decisión 2026-11-05): el admin del Generador dueño, aun con wastes.reject, ya no puede devolver su propio residuo (403)', function () {
    $organization = Organization::factory()->create();
    $waste = Waste::factory()->create(['organization_id' => $organization->id, 'status' => Waste::STATUS_DECLARED]);

    $this->actingAs(wasteActor([...WASTE_ALL_PERMISSIONS, 'wastes.reject'], $organization->id))
        ->postJson("/api/admin/wastes/{$waste->id}/reject", ['reason' => 'x'])
        ->assertForbidden();

    expect($waste->fresh()->status)->toBe(Waste::STATUS_DECLARED);
});

test('WF-WST-014 (decisión 2026-11-05): el personal de EcoLink devuelve a Borrador el residuo de cualquier organización', function () {
    $waste = Waste::factory()->create(['status' => Waste::STATUS_IN_REVIEW]);

    $this->actingAs(wastePlatformStaffActor(['wastes.reject']))
        ->postJson("/api/admin/wastes/{$waste->id}/reject", ['reason' => 'Revisión de EcoLink'])
        ->assertOk()
        ->assertJsonPath('waste.status', Waste::STATUS_DRAFT);
});

test('WF-WST-014 (decisión 2026-11-05): show expone can_reject solo para quien puede devolver el residuo y en Declarado o En Revisión', function () {
    $generatorOrganization = Organization::factory()->create();
    $gestorOrganization = Organization::factory()->create();
    wasteGestorRelationship($generatorOrganization->id, $gestorOrganization->id);
    $declared = Waste::factory()->create(['organization_id' => $generatorOrganization->id, 'status' => Waste::STATUS_DECLARED]);
    $classified = Waste::factory()->create(['organization_id' => $generatorOrganization->id, 'status' => Waste::STATUS_CLASSIFIED]);

    $gestor = wasteActor(['wastes.read', 'wastes.reject'], $gestorOrganization->id);
    $owner = wasteActor(['wastes.read', 'wastes.reject'], $generatorOrganization->id);

    $this->actingAs($gestor)->getJson("/api/admin/wastes/{$declared->id}")->assertOk()->assertJsonPath('waste.can_reject', true);
    $this->actingAs($gestor)->getJson("/api/admin/wastes/{$classified->id}")->assertOk()->assertJsonPath('waste.can_reject', false);
    $this->actingAs($owner)->getJson("/api/admin/wastes/{$declared->id}")->assertOk()->assertJsonPath('waste.can_reject', false);
});

// ---- WF-WST-014 según el estado (ajuste del usuario, 2026-11-05) ----
//
// DEC: cualquier Gestor con relación activa. REV: solo el Gestor que tiene una
// evaluación ACTIVA de ese residuo, para que nadie interrumpa la evaluación de
// otro Gestor. EcoLink siempre.

/**
 * Evaluación ACTIVA del residuo por `$gestor` (`waste_treatment_approvals`).
 */
function wasteActiveEvaluation(Waste $waste, Organization $gestor): WasteTreatmentApproval
{
    return WasteTreatmentApproval::factory()->create([
        'organization_id' => $gestor->id,
        'waste_id' => $waste->id,
        'is_active' => true,
    ]);
}

/**
 * Generador con un residuo En Revisión y dos Gestores vinculados: el primero lo
 * evalúa, el segundo no.
 *
 * @return array{waste: Waste, evaluator: Organization, other: Organization, generator: Organization}
 */
function wasteInReviewWithTwoGestors(): array
{
    $generator = Organization::factory()->create();
    $evaluator = Organization::factory()->create();
    $other = Organization::factory()->create();
    wasteGestorRelationship($generator->id, $evaluator->id);
    wasteGestorRelationship($generator->id, $other->id);
    $waste = Waste::factory()->create(['organization_id' => $generator->id, 'status' => Waste::STATUS_IN_REVIEW]);
    wasteActiveEvaluation($waste, $evaluator);

    return compact('waste', 'evaluator', 'other', 'generator');
}

test('WF-WST-014 (ajuste 2026-11-05): en REV, el Gestor con una evaluación activa del residuo lo devuelve a Borrador', function () {
    ['waste' => $waste, 'evaluator' => $evaluator] = wasteInReviewWithTwoGestors();

    $this->actingAs(wasteActor(['wastes.reject'], $evaluator->id))
        ->postJson("/api/admin/wastes/{$waste->id}/reject", ['reason' => 'Falta caracterización'])
        ->assertOk()
        ->assertJsonPath('waste.status', Waste::STATUS_DRAFT);
});

test('WF-WST-014 (ajuste 2026-11-05): en REV, otro Gestor vinculado sin evaluación propia no puede devolverlo (403)', function () {
    ['waste' => $waste, 'other' => $other] = wasteInReviewWithTwoGestors();

    $this->actingAs(wasteActor(['wastes.reject'], $other->id))
        ->postJson("/api/admin/wastes/{$waste->id}/reject", ['reason' => 'x'])
        ->assertForbidden();

    expect($waste->fresh()->status)->toBe(Waste::STATUS_IN_REVIEW);
});

test('WF-WST-014 (ajuste 2026-11-05): en REV, una evaluación INACTIVA del Gestor no le permite devolverlo (403)', function () {
    ['waste' => $waste, 'evaluator' => $evaluator] = wasteInReviewWithTwoGestors();
    WasteTreatmentApproval::query()->where('waste_id', $waste->id)->update(['is_active' => false]);

    $this->actingAs(wasteActor(['wastes.reject'], $evaluator->id))
        ->postJson("/api/admin/wastes/{$waste->id}/reject", ['reason' => 'x'])
        ->assertForbidden();
});

test('WF-WST-014 (ajuste 2026-11-05): en DEC, un Gestor vinculado sin evaluación propia sí lo devuelve', function () {
    ['waste' => $waste, 'other' => $other] = wasteInReviewWithTwoGestors();
    $waste->forceFill(['status' => Waste::STATUS_DECLARED])->save();

    $this->actingAs(wasteActor(['wastes.reject'], $other->id))
        ->postJson("/api/admin/wastes/{$waste->id}/reject", ['reason' => 'Corregir cantidad'])
        ->assertOk()
        ->assertJsonPath('waste.status', Waste::STATUS_DRAFT);
});

test('WF-WST-014 (ajuste 2026-11-05): can_reject en REV coincide con la regla para los dos Gestores', function () {
    ['waste' => $waste, 'evaluator' => $evaluator, 'other' => $other] = wasteInReviewWithTwoGestors();

    $this->actingAs(wasteActor(['wastes.read', 'wastes.reject'], $evaluator->id))
        ->getJson("/api/admin/wastes/{$waste->id}")->assertOk()->assertJsonPath('waste.can_reject', true);
    $this->actingAs(wasteActor(['wastes.read', 'wastes.reject'], $other->id))
        ->getJson("/api/admin/wastes/{$waste->id}")->assertOk()->assertJsonPath('waste.can_reject', false);
});

// ---- Correo al Generador al pedir corrección (WF-WST-014, decisión 2026-11-05) ----

test('WF-WST-014 (decisión 2026-11-05): pedir corrección avisa por correo a los usuarios del Generador con wastes.update, y no a los demás', function () {
    Notification::fake();
    ['waste' => $waste, 'evaluator' => $evaluator, 'generator' => $generator] = wasteInReviewWithTwoGestors();
    $editor = wasteActor(['wastes.update'], $generator->id);
    $reader = wasteActor(['wastes.read'], $generator->id);
    $gestorEditor = wasteActor(['wastes.update'], $evaluator->id);

    $this->actingAs(wasteActor(['wastes.reject'], $evaluator->id))
        ->postJson("/api/admin/wastes/{$waste->id}/reject", ['reason' => 'Falta la hoja de seguridad'])
        ->assertOk();

    Notification::assertSentTo($editor, WasteRejectedNotification::class);
    Notification::assertNotSentTo($reader, WasteRejectedNotification::class);
    Notification::assertNotSentTo($gestorEditor, WasteRejectedNotification::class);
});

test('WF-WST-014 (decisión 2026-11-05): el correo de corrección incluye residuo, código, quién la pidió, el motivo y que volvió a Borrador', function () {
    Notification::fake();
    ['waste' => $waste, 'evaluator' => $evaluator, 'generator' => $generator] = wasteInReviewWithTwoGestors();
    $evaluator->forceFill(['legal_name' => 'EcoTrata S.A.S.'])->save();
    $waste->forceFill(['name' => 'Aceite usado', 'code' => 'RES-0042'])->save();
    $editor = wasteActor(['wastes.update'], $generator->id);

    $this->actingAs(wasteActor(['wastes.reject'], $evaluator->id))
        ->postJson("/api/admin/wastes/{$waste->id}/reject", ['reason' => 'Falta la hoja de seguridad'])
        ->assertOk();

    Notification::assertSentTo($editor, WasteRejectedNotification::class, function (WasteRejectedNotification $notification) use ($editor) {
        $mail = $notification->toMail($editor);
        $text = implode("\n", [$mail->subject, ...$mail->introLines, ...$mail->outroLines]);

        return str_contains($text, 'Aceite usado')
            && str_contains($text, 'RES-0042')
            && str_contains($text, 'EcoTrata S.A.S.')
            && str_contains($text, 'Falta la hoja de seguridad')
            && str_contains($text, 'Borrador')
            && str_contains($text, 'inactivarlo');
    });
});

test('WF-WST-014 (decisión 2026-11-05): si la corrección la pide el personal de EcoLink, el correo dice "EcoLink"', function () {
    Notification::fake();
    $generator = Organization::factory()->create();
    $waste = Waste::factory()->create(['organization_id' => $generator->id, 'status' => Waste::STATUS_DECLARED]);
    $editor = wasteActor(['wastes.update'], $generator->id);

    $this->actingAs(wastePlatformStaffActor(['wastes.reject']))
        ->postJson("/api/admin/wastes/{$waste->id}/reject", ['reason' => 'Revisión de plataforma'])
        ->assertOk();

    Notification::assertSentTo($editor, WasteRejectedNotification::class, function (WasteRejectedNotification $notification) use ($editor) {
        return str_contains(implode("\n", $notification->toMail($editor)->introLines), 'EcoLink');
    });
});

// ECO-416 (decisión del usuario 2026-11-06): la columna obsoleta desde la
// spec 005 se elimina sin conservar el valor viejo.
test('ECO-416: la tabla wastes ya no tiene la columna branch_id', function () {
    expect(\Illuminate\Support\Facades\Schema::hasColumn('wastes', 'branch_id'))->toBeFalse();
});
