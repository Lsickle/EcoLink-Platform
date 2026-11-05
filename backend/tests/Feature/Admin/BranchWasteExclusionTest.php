<?php

use App\Models\Branch;
use App\Models\GeneratorGestorRelationship;
use App\Models\BranchType;
use App\Models\BranchWasteExclusion;
use App\Models\Municipality;
use App\Models\Organization;
use App\Models\Permission;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use App\Models\UserRole;
use App\Models\SecurityLog;
use App\Models\Waste;
use App\Models\WasteCategory;
use App\Models\WasteTreatmentApproval;
use App\Models\WasteType;
use Database\Seeders\OrganizationStatusSeeder;
use Database\Seeders\PlatformOrganizationSeeder;
use Database\Seeders\RespelStatusSeeder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Spec 005 -- Residuos por sede mediante exclusiones. Un residuo aplica en
// todas las sedes de su organización salvo donde se excluya (FR-001): la
// AUSENCIA de fila en `branch_waste_exclusions` significa "aplica".

function bweActor(array $codes = [], ?int $tenantOrganizationId = null): User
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

function bwePlatformStaffActor(array $codes = []): User
{
    $platform = Organization::query()->where('is_platform_tenant', true)->first()
        ?? Organization::factory()->create(['is_platform_tenant' => true]);

    return bweActor($codes, $platform->id);
}

function bweExclude(Branch $branch, Waste $waste): BranchWasteExclusion
{
    return BranchWasteExclusion::factory()->create([
        'organization_id' => $branch->organization_id,
        'branch_id' => $branch->id,
        'waste_id' => $waste->id,
    ]);
}

// ---- Fundacional (T002): tabla, scope y cascadas ----

test('spec 005 FR-001: la tabla branch_waste_exclusions existe con UNIQUE (branch_id, waste_id)', function () {
    expect(Schema::hasTable('branch_waste_exclusions'))->toBeTrue()
        ->and(Schema::hasColumns('branch_waste_exclusions', [
            'id', 'uuid', 'tenant_organization_id', 'organization_id', 'branch_id', 'waste_id', 'created_at', 'updated_at', 'created_by',
        ]))->toBeTrue();

    $organization = Organization::factory()->create();
    $branch = Branch::factory()->create(['organization_id' => $organization->id]);
    $waste = Waste::factory()->create(['organization_id' => $organization->id]);

    bweExclude($branch, $waste);

    expect(fn () => bweExclude($branch, $waste))->toThrow(UniqueConstraintViolationException::class);
});

test('spec 005 FR-001: Waste::appliesToBranch devuelve solo los residuos sin exclusión en esa sede', function () {
    $organization = Organization::factory()->create();
    $branchA = Branch::factory()->create(['organization_id' => $organization->id]);
    $branchB = Branch::factory()->create(['organization_id' => $organization->id]);
    $r1 = Waste::factory()->create(['organization_id' => $organization->id]);
    $r2 = Waste::factory()->create(['organization_id' => $organization->id]);

    bweExclude($branchA, $r1);

    expect(Waste::query()->appliesToBranch($branchA->id)->pluck('id')->all())->toBe([$r2->id])
        ->and(Waste::query()->appliesToBranch($branchB->id)->orderBy('id')->pluck('id')->all())->toBe([$r1->id, $r2->id])
        ->and($branchA->excludedWastes()->pluck('wastes.id')->all())->toBe([$r1->id])
        ->and($r1->excludedBranches()->pluck('branches.id')->all())->toBe([$branchA->id]);
});

test('spec 005: borrar la sede o el residuo borra sus exclusiones en cascada', function () {
    $organization = Organization::factory()->create();
    $branch = Branch::factory()->create(['organization_id' => $organization->id]);
    $otherBranch = Branch::factory()->create(['organization_id' => $organization->id]);
    $waste = Waste::factory()->create(['organization_id' => $organization->id]);
    $otherWaste = Waste::factory()->create(['organization_id' => $organization->id]);

    bweExclude($branch, $waste);
    bweExclude($otherBranch, $otherWaste);

    $branch->forceDelete();
    expect(BranchWasteExclusion::query()->where('branch_id', $branch->id)->exists())->toBeFalse();

    $otherWaste->forceDelete();
    expect(BranchWasteExclusion::query()->count())->toBe(0);
});

// ---- US1 (T005): GET /branches/{branch}/wastes -- pestaña Residuos ----

function bwePreapprovedType(): WasteType
{
    return WasteType::query()->firstOrCreate(['code' => 'PREAPPROVED'], ['name' => 'Preaprobado', 'is_system' => true, 'is_active' => true]);
}

test('spec 005 FR-006: la pestaña lista solo los residuos de Generador de la organización de la sede, con su estado en la sede', function () {
    $organization = Organization::factory()->create();
    $branch = Branch::factory()->create(['organization_id' => $organization->id]);
    $otherBranch = Branch::factory()->create(['organization_id' => $organization->id]);
    $category = WasteCategory::factory()->create(['name' => 'Industrial']);
    $r1 = Waste::factory()->create(['organization_id' => $organization->id, 'name' => 'Aceite usado', 'waste_category_id' => $category->id]);
    $r2 = Waste::factory()->create(['organization_id' => $organization->id, 'name' => 'Baterías']);
    // Spec 004 (US3-3) / FR-016 de la spec 005: el residuo del Generador
    // declarado desde un preaprobado queda con `is_preapproved = true` y
    // sigue siendo del Generador, así que aparece en la pestaña.
    $fromPreapproved = Waste::factory()->create(['organization_id' => $organization->id, 'name' => 'Cartón heredado', 'is_preapproved' => true]);
    // Fuera de la pestaña: el preaprobado del catálogo del Gestor, una
    // plantilla y el residuo de otra organización.
    Waste::factory()->create(['organization_id' => $organization->id, 'name' => 'Preaprobado del Gestor', 'waste_type_id' => bwePreapprovedType()->id]);
    Waste::factory()->create(['organization_id' => $organization->id, 'name' => 'Plantilla', 'is_template' => true]);
    Waste::factory()->create(['name' => 'Ajeno']);

    $admin = bweActor(['branches.read', 'branches.update', 'wastes.read'], $organization->id);
    $admin->forceFill(['username' => 'admin.sede'])->save();

    $this->actingAs($admin)->postJson("/api/admin/branches/{$branch->id}/wastes/{$r1->id}/exclusion")->assertCreated();
    bweExclude($otherBranch, $r2);

    $response = $this->actingAs($admin)->getJson("/api/admin/branches/{$branch->id}/wastes")->assertOk();

    expect(collect($response->json('data'))->pluck('name')->all())->toBe(['Aceite usado', 'Baterías', 'Cartón heredado'])
        ->and($response->json('can_manage'))->toBeTrue()
        ->and($response->json('meta.total'))->toBe(3)
        ->and($response->json('meta.current_page'))->toBe(1)
        ->and($response->json('meta.last_page'))->toBe(1);

    $response->assertJsonPath('data.0.id', $r1->id)
        ->assertJsonPath('data.0.code', $r1->code)
        ->assertJsonPath('data.0.status', $r1->fresh()->status)
        ->assertJsonPath('data.0.waste_category.id', $category->id)
        ->assertJsonPath('data.0.waste_category.name', 'Industrial')
        ->assertJsonPath('data.0.is_excluded', true)
        ->assertJsonPath('data.0.excluded_by.id', $admin->id)
        ->assertJsonPath('data.0.excluded_by.username', 'admin.sede')
        // Excluido de OTRA sede: en esta aplica.
        ->assertJsonPath('data.1.id', $r2->id)
        ->assertJsonPath('data.1.is_excluded', false)
        ->assertJsonPath('data.1.excluded_at', null)
        ->assertJsonPath('data.1.excluded_by', null)
        ->assertJsonPath('data.2.id', $fromPreapproved->id);

    expect($response->json('data.0.excluded_at'))->not->toBeNull();
});

test('spec 005 FR-006: la pestaña busca por nombre o código, filtra por excluded y pagina', function () {
    $organization = Organization::factory()->create();
    $branch = Branch::factory()->create(['organization_id' => $organization->id]);
    $aceite = Waste::factory()->create(['organization_id' => $organization->id, 'name' => 'Aceite usado', 'code' => 'RES-0100']);
    $bateria = Waste::factory()->create(['organization_id' => $organization->id, 'name' => 'Baterías', 'code' => 'XYZ-77']);
    Waste::factory()->create(['organization_id' => $organization->id, 'name' => 'Cartón', 'code' => 'RES-0200']);
    bweExclude($branch, $bateria);

    $actor = bweActor(['branches.read', 'wastes.read'], $organization->id);
    $url = "/api/admin/branches/{$branch->id}/wastes";

    expect($this->actingAs($actor)->getJson("{$url}?search=aceite")->json('data.*.id'))->toBe([$aceite->id])
        ->and($this->actingAs($actor)->getJson("{$url}?search=xyz")->json('data.*.id'))->toBe([$bateria->id])
        ->and($this->actingAs($actor)->getJson("{$url}?excluded=true")->json('data.*.id'))->toBe([$bateria->id])
        ->and($this->actingAs($actor)->getJson("{$url}?excluded=false")->json('data.*.name'))->toBe(['Aceite usado', 'Cartón']);

    $page = $this->actingAs($actor)->getJson("{$url}?per_page=2&page=2")->assertOk();
    expect($page->json('data.*.name'))->toBe(['Cartón'])
        ->and($page->json('meta.current_page'))->toBe(2)
        ->and($page->json('meta.last_page'))->toBe(2)
        ->and($page->json('meta.total'))->toBe(3);
});

test('spec 005 FR-008: sin branches.update ve la pestaña con can_manage = false', function () {
    $organization = Organization::factory()->create();
    $branch = Branch::factory()->create(['organization_id' => $organization->id]);
    Waste::factory()->create(['organization_id' => $organization->id]);

    $this->actingAs(bweActor(['branches.read', 'wastes.read'], $organization->id))
        ->getJson("/api/admin/branches/{$branch->id}/wastes")
        ->assertOk()
        ->assertJsonPath('can_manage', false);
});

// Decisión del usuario (2026-11-05, hallazgo B3 de T028): ver la pestaña
// exige también `wastes.read`, para que un rol con solo `branches.read` no
// vea el catálogo de residuos de la organización (incluidos borradores).
test('spec 005 FR-008: ver la pestaña Residuos exige branches.read y wastes.read', function () {
    $organization = Organization::factory()->create();
    $branch = Branch::factory()->create(['organization_id' => $organization->id]);

    $this->actingAs(bweActor(['branches.read', 'branches.update'], $organization->id))
        ->getJson("/api/admin/branches/{$branch->id}/wastes")->assertForbidden();
    $this->actingAs(bweActor(['wastes.read'], $organization->id))
        ->getJson("/api/admin/branches/{$branch->id}/wastes")->assertForbidden();
    $this->actingAs(bweActor(['branches.read', 'wastes.read'], $organization->id))
        ->getJson("/api/admin/branches/{$branch->id}/wastes")->assertOk();
});

test('spec 005 FR-006: 403 sin branches.read o con una sede de otra organización', function () {
    $organization = Organization::factory()->create();
    $branch = Branch::factory()->create(['organization_id' => $organization->id]);
    $foreignBranch = Branch::factory()->create();

    $this->actingAs(bweActor([], $organization->id))->getJson("/api/admin/branches/{$branch->id}/wastes")->assertForbidden();
    $this->actingAs(bweActor(['branches.read', 'branches.update', 'wastes.read'], $organization->id))
        ->getJson("/api/admin/branches/{$foreignBranch->id}/wastes")->assertForbidden();
});

test('spec 005 FR-007: el personal de EcoLink ve la pestaña de la sede de cualquier organización', function () {
    $branch = Branch::factory()->create();
    $waste = Waste::factory()->create(['organization_id' => $branch->organization_id]);

    $this->actingAs(bwePlatformStaffActor(['branches.read', 'branches.update', 'wastes.read']))
        ->getJson("/api/admin/branches/{$branch->id}/wastes")
        ->assertOk()
        ->assertJsonPath('data.0.id', $waste->id)
        ->assertJsonPath('can_manage', true);
});

// ---- US1 (T006): POST/DELETE /branches/{branch}/wastes/{waste}/exclusion ----

test('spec 005 FR-007/FR-002: excluir es idempotente (201 y luego 200) y guarda created_by', function () {
    $organization = Organization::factory()->create();
    $branch = Branch::factory()->create(['organization_id' => $organization->id]);
    $waste = Waste::factory()->create(['organization_id' => $organization->id]);
    $admin = bweActor(['branches.read', 'branches.update', 'wastes.read'], $organization->id);
    $url = "/api/admin/branches/{$branch->id}/wastes/{$waste->id}/exclusion";

    $this->actingAs($admin)->postJson($url)->assertCreated()->assertExactJson(['is_excluded' => true]);
    $this->actingAs($admin)->postJson($url)->assertOk()->assertExactJson(['is_excluded' => true]);

    $exclusions = BranchWasteExclusion::query()->where('branch_id', $branch->id)->where('waste_id', $waste->id)->get();
    expect($exclusions)->toHaveCount(1)
        ->and($exclusions->first()->created_by)->toBe($admin->id)
        ->and($exclusions->first()->organization_id)->toBe($organization->id)
        ->and($exclusions->first()->tenant_organization_id)->toBe($organization->id);
});

test('spec 005 FR-007: volver a incluir es idempotente (200 y 200) y borra la exclusión', function () {
    $organization = Organization::factory()->create();
    $branch = Branch::factory()->create(['organization_id' => $organization->id]);
    $waste = Waste::factory()->create(['organization_id' => $organization->id]);
    bweExclude($branch, $waste);
    $admin = bweActor(['branches.update'], $organization->id);
    $url = "/api/admin/branches/{$branch->id}/wastes/{$waste->id}/exclusion";

    $this->actingAs($admin)->deleteJson($url)->assertOk()->assertExactJson(['is_excluded' => false]);
    $this->actingAs($admin)->deleteJson($url)->assertOk()->assertExactJson(['is_excluded' => false]);

    expect(BranchWasteExclusion::query()->count())->toBe(0);
});

test('spec 005 FR-008: sin branches.update no se puede excluir ni incluir (403)', function () {
    $organization = Organization::factory()->create();
    $branch = Branch::factory()->create(['organization_id' => $organization->id]);
    $waste = Waste::factory()->create(['organization_id' => $organization->id]);
    $reader = bweActor(['branches.read', 'wastes.read'], $organization->id);
    $url = "/api/admin/branches/{$branch->id}/wastes/{$waste->id}/exclusion";

    $this->actingAs($reader)->postJson($url)->assertForbidden();
    $this->actingAs($reader)->deleteJson($url)->assertForbidden();
    expect(BranchWasteExclusion::query()->count())->toBe(0);
});

test('spec 005 FR-009: un administrador de otra organización no puede excluir ni incluir en una sede ajena (403)', function () {
    $branch = Branch::factory()->create();
    $waste = Waste::factory()->create(['organization_id' => $branch->organization_id]);
    $foreignAdmin = bweActor(['branches.read', 'branches.update', 'wastes.read'], Organization::factory()->create()->id);
    $url = "/api/admin/branches/{$branch->id}/wastes/{$waste->id}/exclusion";

    $this->actingAs($foreignAdmin)->postJson($url)->assertForbidden();
    bweExclude($branch, $waste);
    $this->actingAs($foreignAdmin)->deleteJson($url)->assertForbidden();
    expect(BranchWasteExclusion::query()->count())->toBe(1);
});

test('spec 005 FR-007/FR-009: el personal de EcoLink excluye e incluye en la sede de cualquier organización', function () {
    $branch = Branch::factory()->create();
    $waste = Waste::factory()->create(['organization_id' => $branch->organization_id]);
    $staff = bwePlatformStaffActor(['branches.update']);
    $url = "/api/admin/branches/{$branch->id}/wastes/{$waste->id}/exclusion";

    $this->actingAs($staff)->postJson($url)->assertCreated();
    expect(BranchWasteExclusion::query()->first()->organization_id)->toBe($branch->organization_id);
    $this->actingAs($staff)->deleteJson($url)->assertOk();
    expect(BranchWasteExclusion::query()->count())->toBe(0);
});

test('spec 005 FR-004: 422 con un residuo de otra organización, un preaprobado del Gestor o una plantilla', function (string $kind) {
    $organization = Organization::factory()->create();
    $branch = Branch::factory()->create(['organization_id' => $organization->id]);
    $waste = match ($kind) {
        'otra organización' => Waste::factory()->create(),
        'preaprobado' => Waste::factory()->create(['organization_id' => $organization->id, 'waste_type_id' => bwePreapprovedType()->id]),
        'plantilla' => Waste::factory()->create(['organization_id' => $organization->id, 'is_template' => true]),
    };
    $admin = bweActor(['branches.update'], $organization->id);
    $url = "/api/admin/branches/{$branch->id}/wastes/{$waste->id}/exclusion";

    $this->actingAs($admin)->postJson($url)->assertUnprocessable()->assertJsonValidationErrors('waste');
    $this->actingAs($admin)->deleteJson($url)->assertUnprocessable()->assertJsonValidationErrors('waste');
    expect(BranchWasteExclusion::query()->count())->toBe(0);
})->with(['otra organización', 'preaprobado', 'plantilla']);

test('spec 005 FR-010: excluir e incluir registran SecurityLog solo cuando cambian algo, y salen en la auditoría de la sede', function () {
    $organization = Organization::factory()->create();
    $branch = Branch::factory()->create(['organization_id' => $organization->id]);
    $waste = Waste::factory()->create(['organization_id' => $organization->id]);
    $admin = bweActor(['branches.update', 'audit.read'], $organization->id);
    $url = "/api/admin/branches/{$branch->id}/wastes/{$waste->id}/exclusion";

    $this->actingAs($admin)->postJson($url)->assertCreated();
    $this->actingAs($admin)->postJson($url)->assertOk();
    $this->actingAs($admin)->deleteJson($url)->assertOk();
    $this->actingAs($admin)->deleteJson($url)->assertOk();

    $excluded = SecurityLog::query()->where('event_type', 'BRANCH_WASTE_EXCLUDED')->get();
    $included = SecurityLog::query()->where('event_type', 'BRANCH_WASTE_INCLUDED')->get();

    expect($excluded)->toHaveCount(1)
        ->and($included)->toHaveCount(1)
        ->and($excluded->first()->metadata['branch_id'])->toBe($branch->id)
        ->and($excluded->first()->metadata['waste_id'])->toBe($waste->id)
        ->and($included->first()->metadata['branch_id'])->toBe($branch->id)
        ->and($included->first()->metadata['waste_id'])->toBe($waste->id)
        ->and($excluded->first()->user_id)->toBe($admin->id);

    $activity = $this->actingAs($admin)->getJson("/api/admin/branches/{$branch->id}/activity")->assertOk();
    expect(collect($activity->json('data'))->pluck('event_type')->sort()->values()->all())
        ->toBe(['BRANCH_WASTE_EXCLUDED', 'BRANCH_WASTE_INCLUDED']);
});

test('spec 005 FR-005: excluir no modifica las aprobaciones de tratamiento del residuo', function () {
    $this->seed(OrganizationStatusSeeder::class);
    $this->seed(PlatformOrganizationSeeder::class);
    $this->seed(RespelStatusSeeder::class);
    $organization = Organization::factory()->create();
    $branch = Branch::factory()->create(['organization_id' => $organization->id]);
    $waste = Waste::factory()->create(['organization_id' => $organization->id]);
    $approval = WasteTreatmentApproval::factory()->viable()->create(['waste_id' => $waste->id]);
    $before = DB::table('waste_treatment_approvals')->where('id', $approval->id)->first();

    $this->actingAs(bweActor(['branches.update'], $organization->id))
        ->postJson("/api/admin/branches/{$branch->id}/wastes/{$waste->id}/exclusion")->assertCreated();

    expect(DB::table('waste_treatment_approvals')->where('id', $approval->id)->first())->toEqual($before)
        ->and(DB::table('waste_treatment_approvals')->count())->toBe(1);
});

// ---- US5 (T027): una sede nueva recibe todos los residuos ----

/**
 * Residuo APROBADO con una evaluación técnica aprobada y vigente de `$gestor`
 * (vía directa: la contraparte es el propio Gestor).
 */
function bweApprovedWaste(Organization $generator, Organization $gestor): Waste
{
    $waste = Waste::factory()->create(['organization_id' => $generator->id, 'status' => Waste::STATUS_APPROVED]);
    WasteTreatmentApproval::factory()->viable()->create(['organization_id' => $gestor->id, 'waste_id' => $waste->id]);

    return $waste;
}

/** @return list<int> */
function bweEligibleWasteIds($test, User $actor, Organization $gestor, Branch $branch): array
{
    return collect($test->actingAs($actor)
        ->getJson("/api/admin/service-requests/eligible-wastes?counterparty_organization_id={$gestor->id}&branch_id={$branch->id}")
        ->assertOk()
        ->json('wastes'))
        ->pluck('waste.id')->sort()->values()->all();
}

test('spec 005 FR-003 (US5): una sede creada por la API recibe todos los residuos, incluidos los excluidos de otras sedes', function () {
    $this->seed(OrganizationStatusSeeder::class);
    $this->seed(PlatformOrganizationSeeder::class);
    $this->seed(RespelStatusSeeder::class);

    $generator = Organization::factory()->create();
    $gestor = Organization::factory()->create();
    $branchA = Branch::factory()->create(['organization_id' => $generator->id]);
    $branchB = Branch::factory()->create(['organization_id' => $generator->id]);
    $r1 = bweApprovedWaste($generator, $gestor);
    $r2 = bweApprovedWaste($generator, $gestor);
    // R1 cargado "solo para A" (carga masiva): excluido de B. R2 excluido de A y B.
    bweExclude($branchB, $r1);
    bweExclude($branchA, $r2);
    bweExclude($branchB, $r2);

    $municipality = Municipality::factory()->create();
    $actor = bweActor(['branches.create', 'branches.read', 'service_requests.read', 'wastes.read'], $generator->id);

    $newBranchId = $this->actingAs($actor)->postJson('/api/admin/branches', [
        'branch_type_id' => BranchType::factory()->create()->id,
        'name' => 'Sede Nueva',
        'address' => 'Calle 1 # 2-3',
        'country_id' => $municipality->department->country_id,
        'department_id' => $municipality->department_id,
        'municipality_id' => $municipality->id,
    ])->assertCreated()->json('branch.id');
    $newBranch = Branch::query()->findOrFail($newBranchId);

    $tab = $this->actingAs($actor)->getJson("/api/admin/branches/{$newBranch->id}/wastes")->assertOk();
    expect(collect($tab->json('data'))->pluck('id')->sort()->values()->all())->toBe(collect([$r1->id, $r2->id])->sort()->values()->all())
        ->and(collect($tab->json('data'))->pluck('is_excluded')->unique()->all())->toBe([false])
        ->and(bweEligibleWasteIds($this, $actor, $gestor, $newBranch))->toBe(collect([$r1->id, $r2->id])->sort()->values()->all());
});

test('spec 005 (caso límite): un residuo excluido de todas las sedes no se ofrece en ninguna', function () {
    $this->seed(OrganizationStatusSeeder::class);
    $this->seed(PlatformOrganizationSeeder::class);
    $this->seed(RespelStatusSeeder::class);

    $generator = Organization::factory()->create();
    $gestor = Organization::factory()->create();
    $branches = Branch::factory()->count(2)->create(['organization_id' => $generator->id]);
    $everywhereExcluded = bweApprovedWaste($generator, $gestor);
    $applies = bweApprovedWaste($generator, $gestor);
    $branches->each(fn (Branch $branch) => bweExclude($branch, $everywhereExcluded));
    $actor = bweActor(['service_requests.read'], $generator->id);

    foreach ($branches as $branch) {
        expect(bweEligibleWasteIds($this, $actor, $gestor, $branch))->toBe([$applies->id]);
    }
});

test('spec 005 (caso límite): una sede inactivada y reactivada conserva sus exclusiones', function () {
    $organization = Organization::factory()->create();
    $branch = Branch::factory()->create(['organization_id' => $organization->id]);
    $waste = Waste::factory()->create(['organization_id' => $organization->id]);
    bweExclude($branch, $waste);
    $actor = bweActor(['branches.read', 'branches.update', 'branches.activate', 'branches.deactivate', 'wastes.read'], $organization->id);

    $this->actingAs($actor)->postJson("/api/admin/branches/{$branch->id}/deactivate")->assertOk();
    $this->actingAs($actor)->postJson("/api/admin/branches/{$branch->id}/activate")->assertOk();

    $this->actingAs($actor)->getJson("/api/admin/branches/{$branch->id}/wastes")
        ->assertOk()
        ->assertJsonPath('data.0.id', $waste->id)
        ->assertJsonPath('data.0.is_excluded', true);
});

// ---- Revisión de seguridad (T028) ----

test('T028 M2: si la auditoría de excluir falla, la exclusión no queda guardada (misma transacción)', function () {
    $organization = Organization::factory()->create();
    $branch = Branch::factory()->create(['organization_id' => $organization->id]);
    $waste = Waste::factory()->create(['organization_id' => $organization->id]);
    SecurityLog::creating(function (SecurityLog $log) {
        if ($log->event_type === 'BRANCH_WASTE_EXCLUDED') {
            throw new RuntimeException('auditoría caída');
        }
    });

    $this->actingAs(bweActor(['branches.update'], $organization->id))
        ->postJson("/api/admin/branches/{$branch->id}/wastes/{$waste->id}/exclusion")
        ->assertServerError();

    expect(BranchWasteExclusion::query()->count())->toBe(0);
});

test('T028 M2: si la auditoría de incluir falla, la exclusión se conserva (misma transacción)', function () {
    $organization = Organization::factory()->create();
    $branch = Branch::factory()->create(['organization_id' => $organization->id]);
    $waste = Waste::factory()->create(['organization_id' => $organization->id]);
    bweExclude($branch, $waste);
    SecurityLog::creating(function (SecurityLog $log) {
        if ($log->event_type === 'BRANCH_WASTE_INCLUDED') {
            throw new RuntimeException('auditoría caída');
        }
    });

    $this->actingAs(bweActor(['branches.update'], $organization->id))
        ->deleteJson("/api/admin/branches/{$branch->id}/wastes/{$waste->id}/exclusion")
        ->assertServerError();

    expect(BranchWasteExclusion::query()->count())->toBe(1);
});

test('T028 M3: per_page de la pestaña Residuos queda acotado entre 1 y 100', function (int $requested, int $expected) {
    $organization = Organization::factory()->create();
    $branch = Branch::factory()->create(['organization_id' => $organization->id]);
    Waste::factory()->create(['organization_id' => $organization->id]);

    $this->actingAs(bweActor(['branches.read', 'wastes.read'], $organization->id))
        ->getJson("/api/admin/branches/{$branch->id}/wastes?per_page={$requested}")
        ->assertOk()
        ->assertJsonPath('meta.per_page', $expected);
})->with([
    'negativo' => [-1, 1],
    'enorme' => [1000000, 100],
]);

test('T028 B1: search y excluded con un tipo inválido responden 422 y no 500', function (string $query, string $field) {
    $organization = Organization::factory()->create();
    $branch = Branch::factory()->create(['organization_id' => $organization->id]);

    $this->actingAs(bweActor(['branches.read', 'wastes.read'], $organization->id))
        ->getJson("/api/admin/branches/{$branch->id}/wastes?{$query}")
        ->assertUnprocessable()
        ->assertJsonValidationErrors($field);
})->with([
    'search como arreglo' => ['search[]=x', 'search'],
    'search demasiado largo' => ['search='.str_repeat('a', 101), 'search'],
    'excluded no booleano' => ['excluded=quizas', 'excluded'],
]);

// ---- Revisión de código: scope y validación consultan la misma tabla ----

test('revisión de código: appliesToBranch respeta la exclusión de una sede borrada con soft delete, igual que la validación de solicitudes', function () {
    $this->seed(OrganizationStatusSeeder::class);
    $this->seed(PlatformOrganizationSeeder::class);
    $this->seed(RespelStatusSeeder::class);

    $generator = Organization::factory()->create();
    $gestor = Organization::factory()->create();
    $branch = Branch::factory()->create(['organization_id' => $generator->id]);
    $excluded = bweApprovedWaste($generator, $gestor);
    $applies = bweApprovedWaste($generator, $gestor);
    bweExclude($branch, $excluded);
    $branch->delete();

    expect(Waste::query()->appliesToBranch($branch->id)->whereKey($excluded->id)->exists())->toBeFalse()
        ->and(Waste::query()->appliesToBranch($branch->id)->whereKey($applies->id)->exists())->toBeTrue()
        ->and(bweEligibleWasteIds($this, bweActor(['service_requests.read'], $generator->id), $gestor, $branch))->toBe([$applies->id]);
});

// ---- US6 (T034): GET /wastes/{waste}/branches -- pestaña Sucursales del residuo ----

test('spec 005 FR-023 (US6): lista todas las sedes no borradas de la organización del residuo, activas e inactivas, por nombre, con su estado', function () {
    $organization = Organization::factory()->create();
    $bogota = Branch::factory()->create(['organization_id' => $organization->id, 'name' => 'Sede Bogotá', 'code' => 'BOG']);
    $cali = Branch::factory()->create(['organization_id' => $organization->id, 'name' => 'Sede Cali', 'is_active' => false, 'status' => 'INACTIVE']);
    $armenia = Branch::factory()->create(['organization_id' => $organization->id, 'name' => 'Sede Armenia']);
    Branch::factory()->create(['organization_id' => $organization->id, 'name' => 'Sede Borrada'])->delete();
    Branch::factory()->create(['name' => 'Sede Ajena']);
    $waste = Waste::factory()->create(['organization_id' => $organization->id]);

    $admin = bweActor(['branches.read', 'branches.update', 'wastes.read'], $organization->id);
    $admin->forceFill(['username' => 'admin.residuo'])->save();
    $this->actingAs($admin)->postJson("/api/admin/branches/{$bogota->id}/wastes/{$waste->id}/exclusion")->assertCreated();

    $response = $this->actingAs($admin)->getJson("/api/admin/wastes/{$waste->id}/branches")->assertOk();

    expect($response->json('data.*.name'))->toBe(['Sede Armenia', 'Sede Bogotá', 'Sede Cali'])
        ->and($response->json('can_manage'))->toBeTrue()
        ->and($response->json())->not->toHaveKey('meta');

    $response->assertJsonPath('data.0.id', $armenia->id)
        ->assertJsonPath('data.0.is_excluded', false)
        ->assertJsonPath('data.0.excluded_at', null)
        ->assertJsonPath('data.0.excluded_by', null)
        ->assertJsonPath('data.1.id', $bogota->id)
        ->assertJsonPath('data.1.code', 'BOG')
        ->assertJsonPath('data.1.is_active', true)
        ->assertJsonPath('data.1.is_excluded', true)
        ->assertJsonPath('data.1.excluded_by.id', $admin->id)
        ->assertJsonPath('data.1.excluded_by.username', 'admin.residuo')
        ->assertJsonPath('data.2.id', $cali->id)
        ->assertJsonPath('data.2.is_active', false)
        ->assertJsonPath('data.2.is_excluded', false);

    expect($response->json('data.1.excluded_at'))->not->toBeNull()
        ->and($response->json('data.0'))->toHaveKey('is_primary');
});

test('spec 005 FR-024 (US6): sin branches.update la pestaña Sucursales llega con can_manage = false', function () {
    $organization = Organization::factory()->create();
    Branch::factory()->create(['organization_id' => $organization->id]);
    $waste = Waste::factory()->create(['organization_id' => $organization->id]);

    $this->actingAs(bweActor(['branches.read', 'wastes.read'], $organization->id))
        ->getJson("/api/admin/wastes/{$waste->id}/branches")
        ->assertOk()
        ->assertJsonPath('can_manage', false);
});

test('spec 005 FR-023 (US6): 403 sin branches.read, sin wastes.read o con un residuo de otra organización', function () {
    $organization = Organization::factory()->create();
    $waste = Waste::factory()->create(['organization_id' => $organization->id]);
    $foreignWaste = Waste::factory()->create();

    $this->actingAs(bweActor(['wastes.read'], $organization->id))->getJson("/api/admin/wastes/{$waste->id}/branches")->assertForbidden();
    $this->actingAs(bweActor(['branches.read'], $organization->id))->getJson("/api/admin/wastes/{$waste->id}/branches")->assertForbidden();
    $this->actingAs(bweActor(['branches.read', 'branches.update', 'wastes.read'], $organization->id))
        ->getJson("/api/admin/wastes/{$foreignWaste->id}/branches")->assertForbidden();
});

test('spec 005 FR-023/FR-024 (US6): el personal de EcoLink ve las sedes del residuo de cualquier organización y puede gestionarlas', function () {
    $branch = Branch::factory()->create();
    $waste = Waste::factory()->create(['organization_id' => $branch->organization_id]);

    $this->actingAs(bwePlatformStaffActor(['branches.read', 'branches.update', 'wastes.read']))
        ->getJson("/api/admin/wastes/{$waste->id}/branches")
        ->assertOk()
        ->assertJsonPath('data.0.id', $branch->id)
        ->assertJsonPath('can_manage', true);
});

test('spec 005 FR-023 (US6): 422 con el preaprobado de referencia del Gestor o una plantilla', function (string $kind) {
    $organization = Organization::factory()->create();
    Branch::factory()->create(['organization_id' => $organization->id]);
    $waste = match ($kind) {
        'preaprobado' => Waste::factory()->create(['organization_id' => $organization->id, 'waste_type_id' => bwePreapprovedType()->id]),
        'plantilla' => Waste::factory()->create(['organization_id' => $organization->id, 'is_template' => true]),
    };

    $this->actingAs(bweActor(['branches.read', 'wastes.read'], $organization->id))
        ->getJson("/api/admin/wastes/{$waste->id}/branches")
        ->assertUnprocessable()
        ->assertJsonValidationErrors('waste');
})->with(['preaprobado', 'plantilla']);

// Decisión 2026-11-05: las sedes del Generador son configuración interna y no
// se exponen a la contraparte, aunque `WastePolicy::view` le deje ver el residuo.
test('spec 005 FR-023 (US6): un Gestor con relación activa que puede ver el residuo declarado NO ve sus sucursales (403)', function () {
    $generator = Organization::factory()->create();
    $gestor = Organization::factory()->create();
    GeneratorGestorRelationship::factory()->create([
        'generator_organization_id' => $generator->id,
        'gestor_organization_id' => $gestor->id,
    ]);
    Branch::factory()->create(['organization_id' => $generator->id]);
    $waste = Waste::factory()->create(['organization_id' => $generator->id]);
    $waste->forceFill(['status' => Waste::STATUS_DECLARED])->save();
    $gestorUser = bweActor(['wastes.read', 'branches.read'], $gestor->id);

    // Precondición: la política del residuo sí le deja verlo.
    $this->actingAs($gestorUser)->getJson("/api/admin/wastes/{$waste->id}")->assertOk();

    $this->actingAs($gestorUser)->getJson("/api/admin/wastes/{$waste->id}/branches")->assertForbidden();
});
