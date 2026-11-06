<?php

use App\Models\BranchTreatment;
use App\Models\File;
use App\Models\GenerationFrequency;
use App\Models\GeneratorGestorRelationship;
use App\Models\GeneratorSubgestorRelationship;
use App\Models\HazardCharacteristic;
use App\Models\MeasurementUnit;
use App\Models\Organization;
use App\Models\Permission;
use App\Models\PhysicalState;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\SecurityLog;
use App\Models\SubgestorGestorRelationship;
use App\Models\UnCode;
use App\Models\User;
use App\Models\UserRole;
use App\Models\Waste;
use App\Models\WasteCategory;
use App\Models\WasteStream;
use App\Models\WasteTreatmentApproval;
use App\Models\WasteType;
use Database\Seeders\OrganizationStatusSeeder;
use Database\Seeders\PlatformOrganizationSeeder;
use Database\Seeders\RespelStatusSeeder;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

// Spec 004 — US2 (tarjeta "Residuo Preaprobado") y US3 (copia de la SDS).
// Endpoints `wastes/{waste}/preapproved-catalog` y
// `wastes/{waste}/preapproved-source` (contracts/api.md, research D4/D6/D7).

const WPS_APPLY_PERMISSIONS = ['wastes.read', 'wastes.update', 'treatment_approvals.create'];

beforeEach(function () {
    WasteType::query()->firstOrCreate(['code' => 'PREAPPROVED'], ['name' => 'Preaprobado', 'is_system' => true, 'is_active' => true]);
    MeasurementUnit::query()->firstOrCreate(['code' => 'KG'], ['name' => 'Kilogramo', 'is_system' => true, 'is_active' => true]);
    $this->seed(OrganizationStatusSeeder::class);
    $this->seed(PlatformOrganizationSeeder::class);
    $this->seed(RespelStatusSeeder::class);
    Storage::fake(config('filesystems.default'));
});

function wpsActor(array $codes = WPS_APPLY_PERMISSIONS, ?int $tenantOrganizationId = null): User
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

/**
 * Preaprobado de `$gestor` completo (datos, clasificación, peligrosidad) con
 * su evaluación técnica APPROVED y activa, y datos internos del Gestor que el
 * catálogo nunca debe exponer (precio, notas, restricciones).
 */
function wpsPreapproved(Organization $gestor, array $wasteAttributes = [], array $approvalAttributes = []): WasteTreatmentApproval
{
    $preapprovedType = WasteType::query()->where('code', 'PREAPPROVED')->firstOrFail();

    $waste = Waste::factory()->create(array_merge([
        'organization_id' => $gestor->id,
        'waste_type_id' => $preapprovedType->id,
        'name' => 'Aceite usado '.Str::random(4),
        'description' => 'Aceite lubricante usado de motores',
        'physical_state_id' => PhysicalState::factory()->create()->id,
        'status' => Waste::STATUS_CLASSIFIED,
    ], $wasteAttributes));

    $waste->wasteStreams()->sync([WasteStream::factory()->create(['tipo' => 'Y'])->id => [
        'tenant_organization_id' => $waste->tenant_organization_id, 'organization_id' => $gestor->id,
    ]]);
    $waste->unCodes()->sync([UnCode::factory()->create()->id => ['created_by' => null]]);
    $low = HazardCharacteristic::factory()->create(['risk_level' => 2]);
    $high = HazardCharacteristic::factory()->create(['risk_level' => 8]);
    $waste->hazardCharacteristics()->sync([$low->id => ['created_by' => null], $high->id => ['created_by' => null]]);
    $waste->recalculateWasteDanger();

    return WasteTreatmentApproval::factory()->create(array_merge([
        'organization_id' => $gestor->id,
        'waste_id' => $waste->id,
        'branch_treatment_id' => BranchTreatment::factory()->create(['organization_id' => $gestor->id])->id,
        'technical_status' => 'APPROVED',
        'technical_approved_at' => now()->subDays(3),
        'technical_approved_by' => User::factory()->create(['tenant_organization_id' => $gestor->id])->id,
        'unit_price' => 98765.43,
        'technical_notes' => 'Nota interna del Gestor',
        'restrictions' => 'Restricción interna del Gestor',
        'is_active' => true,
    ], $approvalAttributes));
}

/** SDS activa (archivo real en el disco fake) de un residuo. */
function wpsAttachSds(Waste $waste, string $name = 'sds-gestor.pdf'): File
{
    $disk = config('filesystems.default');
    $storedFilename = Str::uuid()->toString().'.pdf';
    $path = "files/waste/{$waste->id}/SDS/{$storedFilename}";
    $content = "%PDF-1.4\n% {$name} ".Str::random(16)."\n%%EOF";
    Storage::disk($disk)->put($path, $content);

    return File::factory()->create([
        'tenant_organization_id' => $waste->tenant_organization_id,
        'entity_type' => 'WASTE',
        'entity_id' => $waste->id,
        'file_category' => 'SDS',
        'original_filename' => $name,
        'stored_filename' => $storedFilename,
        'file_extension' => 'pdf',
        'mime_type' => 'application/pdf',
        'file_size_bytes' => strlen($content),
        'file_hash_sha256' => hash('sha256', $content),
        'storage_provider' => $disk,
        'storage_path' => $path,
        'description' => 'Descripción del Gestor',
        'is_active' => true,
    ]);
}

/**
 * Generador vinculado (relación directa activa) a un Gestor con un
 * preaprobado visible, y un Borrador del Generador.
 *
 * @return array{generator: Organization, gestor: Organization, waste: Waste, source: WasteTreatmentApproval, actor: User}
 */
function wpsScenario(array $draftAttributes = []): array
{
    $generator = Organization::factory()->create();
    $gestor = Organization::factory()->create();
    GeneratorGestorRelationship::factory()->create([
        'generator_organization_id' => $generator->id,
        'gestor_organization_id' => $gestor->id,
    ]);

    $waste = Waste::factory()->create(array_merge([
        'organization_id' => $generator->id,
        'status' => Waste::STATUS_DRAFT,
        'name' => 'Borrador provisional',
    ], $draftAttributes));

    return [
        'generator' => $generator,
        'gestor' => $gestor,
        'waste' => $waste,
        'source' => wpsPreapproved($gestor),
        'actor' => wpsActor(WPS_APPLY_PERMISSIONS, $generator->id),
    ];
}

/** @return array{streams: list<int>, uns: list<int>, hazards: list<int>} */
function wpsClassification(Waste $waste): array
{
    return [
        'streams' => $waste->wasteStreams()->pluck('waste_streams.id')->sort()->values()->all(),
        'uns' => $waste->unCodes()->pluck('un_codes.id')->sort()->values()->all(),
        'hazards' => $waste->hazardCharacteristics()->pluck('hazard_characteristics.id')->sort()->values()->all(),
    ];
}

// ---- GET wastes/{waste}/preapproved-catalog (FR-006, research D7) ----

test('FR-006/D7: el catálogo lista una fila por evaluación visible con la forma del contrato', function () {
    ['waste' => $waste, 'source' => $source, 'gestor' => $gestor, 'actor' => $actor] = wpsScenario();
    wpsAttachSds($source->waste);
    // Gestor sin relación con el Generador (FR-001).
    wpsPreapproved(Organization::factory()->create());

    $response = $this->actingAs($actor)
        ->getJson("/api/admin/wastes/{$waste->id}/preapproved-catalog")
        ->assertOk()
        ->assertJsonPath('total', 1)
        ->assertJsonPath('data.0.treatment_approval_id', $source->id)
        ->assertJsonPath('data.0.preapproved_waste.id', $source->waste_id)
        ->assertJsonPath('data.0.preapproved_waste.name', $source->waste->name)
        ->assertJsonPath('data.0.preapproved_waste.description', 'Aceite lubricante usado de motores')
        ->assertJsonPath('data.0.preapproved_waste.has_sds', true)
        ->assertJsonPath('data.0.organization.id', $gestor->id)
        ->assertJsonPath('data.0.branch_treatment.id', $source->branch_treatment_id)
        ->assertJsonStructure([
            'data' => [[
                'treatment_approval_id',
                'preapproved_waste' => [
                    'id', 'name', 'description', 'has_sds',
                    'waste_streams' => [['id', 'code', 'tipo']],
                    'un_codes' => [['id', 'code']],
                    'hazard_characteristics' => [['id', 'code', 'name']],
                ],
                'organization' => ['id', 'legal_name'],
                'branch_treatment' => ['id', 'treatment' => ['id', 'name'], 'branch' => ['id', 'name']],
            ]],
            'current_page', 'last_page', 'total', 'per_page',
        ]);

    expect($response->json('data.0.preapproved_waste.waste_streams'))->toHaveCount(1)
        ->and($response->json('data.0.preapproved_waste.hazard_characteristics'))->toHaveCount(2);

    // Sin precios, notas internas ni archivos (research D7).
    $body = json_encode($response->json());
    expect($body)->not->toContain('unit_price')
        ->and($body)->not->toContain('98765')
        ->and($body)->not->toContain('Nota interna del Gestor')
        ->and($body)->not->toContain('Restricción interna del Gestor')
        ->and($body)->not->toContain('storage_path')
        ->and($body)->not->toContain('sds-gestor.pdf');
});

test('FR-006: el catálogo busca por nombre sin distinguir mayúsculas (ILIKE)', function () {
    ['waste' => $waste, 'source' => $source, 'gestor' => $gestor, 'actor' => $actor] = wpsScenario();
    $source->waste->forceFill(['name' => 'Aceite Usado de Motor'])->save();
    wpsPreapproved($gestor, ['name' => 'Baterías plomo-ácido']);

    $this->actingAs($actor)
        ->getJson("/api/admin/wastes/{$waste->id}/preapproved-catalog?search=aceite")
        ->assertOk()
        ->assertJsonPath('total', 1)
        ->assertJsonPath('data.0.treatment_approval_id', $source->id);
});

test('B4: el catálogo valida search (texto de máximo 100 caracteres)', function () {
    ['waste' => $waste, 'actor' => $actor] = wpsScenario();

    $this->actingAs($actor)
        ->getJson("/api/admin/wastes/{$waste->id}/preapproved-catalog?search=".str_repeat('a', 101))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('search');

    $this->actingAs($actor)
        ->getJson("/api/admin/wastes/{$waste->id}/preapproved-catalog?search[]=x")
        ->assertUnprocessable()
        ->assertJsonValidationErrors('search');
});

test('D7: el catálogo pagina con per_page máximo 50', function () {
    ['waste' => $waste, 'actor' => $actor] = wpsScenario();

    $this->actingAs($actor)
        ->getJson("/api/admin/wastes/{$waste->id}/preapproved-catalog?per_page=500")
        ->assertOk()
        ->assertJsonPath('per_page', 50);
});

test('D7: el catálogo responde 422 si el residuo no está en Borrador', function () {
    ['waste' => $waste, 'actor' => $actor] = wpsScenario(['status' => Waste::STATUS_DECLARED]);

    $this->actingAs($actor)
        ->getJson("/api/admin/wastes/{$waste->id}/preapproved-catalog")
        ->assertUnprocessable()
        ->assertJsonValidationErrors('status');
});

test('D7: el catálogo responde 403 sin update sobre el residuo', function () {
    ['waste' => $waste, 'generator' => $generator] = wpsScenario();

    $this->actingAs(wpsActor(['wastes.read'], $generator->id))
        ->getJson("/api/admin/wastes/{$waste->id}/preapproved-catalog")
        ->assertForbidden();

    $this->actingAs(wpsActor(WPS_APPLY_PERMISSIONS, Organization::factory()->create()->id))
        ->getJson("/api/admin/wastes/{$waste->id}/preapproved-catalog")
        ->assertForbidden();
});

// ---- POST wastes/{waste}/preapproved-source (FR-007..FR-010, research D4) ----

test('FR-007/D4: aplicar copia datos y clasificación, recalcula waste_danger y fija TEMPLATE', function () {
    ['waste' => $waste, 'source' => $source, 'gestor' => $gestor, 'actor' => $actor] = wpsScenario();
    $preapproved = $source->waste;

    $response = $this->actingAs($actor)
        ->postJson("/api/admin/wastes/{$waste->id}/preapproved-source", ['treatment_approval_id' => $source->id])
        ->assertOk()
        ->assertJsonPath('waste.id', $waste->id)
        ->assertJsonPath('waste.status', Waste::STATUS_DRAFT)
        ->assertJsonPath('waste.preapproved_source.mode', Waste::PREAPPROVED_SOURCE_TEMPLATE)
        ->assertJsonPath('waste.preapproved_source.treatment_approval_id', $source->id)
        ->assertJsonPath('waste.preapproved_source.preapproved_waste.id', $preapproved->id)
        ->assertJsonPath('waste.preapproved_source.preapproved_waste.name', $preapproved->name)
        ->assertJsonPath('waste.preapproved_source.organization.id', $gestor->id)
        ->assertJsonPath('waste.sds_file', null);

    expect($response->json('waste.waste_stream_assignments'))->toHaveCount(1)
        ->and($response->json('waste.waste_un_codes'))->toHaveCount(1)
        ->and($response->json('waste.waste_hazard_characteristics'))->toHaveCount(2);

    $fresh = $waste->fresh();
    expect($fresh->name)->toBe($preapproved->name)
        ->and($fresh->description)->toBe($preapproved->description)
        ->and($fresh->waste_category_id)->toBe($preapproved->waste_category_id)
        ->and($fresh->physical_state_id)->toBe($preapproved->physical_state_id)
        ->and($fresh->measurement_unit_id)->toBe($preapproved->measurement_unit_id)
        ->and($fresh->generation_frequency_id)->toBe($preapproved->generation_frequency_id)
        // SC-004: clasificación idéntica a la del preaprobado.
        ->and(wpsClassification($fresh))->toBe(wpsClassification($preapproved))
        ->and($fresh->waste_danger)->toBe($preapproved->fresh()->waste_danger)
        ->and($fresh->waste_danger)->not->toBeNull()
        ->and($fresh->preapproved_source_approval_id)->toBe($source->id)
        ->and($fresh->preapproved_source_mode)->toBe(Waste::PREAPPROVED_SOURCE_TEMPLATE)
        ->and($fresh->isClassificationLocked())->toBeTrue()
        // FR-014: sigue siendo un residuo ordinario del Generador.
        ->and($fresh->organization_id)->toBe($waste->organization_id)
        ->and($fresh->waste_type_id)->toBe($waste->waste_type_id)
        ->and($fresh->is_preapproved)->toBeFalse()
        // No se crea evaluación al aplicar: se hereda al declarar (research D3).
        ->and(WasteTreatmentApproval::query()->where('waste_id', $waste->id)->exists())->toBeFalse();

    // FR-019 / research D8.
    $log = SecurityLog::query()->where('event_type', 'WASTE_PREAPPROVED_SOURCE_SET')->sole();
    expect($log->user_id)->toBe($actor->id)
        ->and($log->metadata)->toMatchArray([
            'waste_id' => $waste->id,
            'mode' => Waste::PREAPPROVED_SOURCE_TEMPLATE,
            'source_approval_id' => $source->id,
            'source_waste_id' => $preapproved->id,
        ]);
});

test('Edge case: los catálogos inactivos del preaprobado se omiten; la clasificación se copia igual', function () {
    ['waste' => $waste, 'source' => $source, 'actor' => $actor] = wpsScenario();
    $preapproved = $source->waste;
    $originalUnitId = $waste->measurement_unit_id;

    WasteCategory::query()->whereKey($preapproved->waste_category_id)->update(['is_active' => false]);
    PhysicalState::query()->whereKey($preapproved->physical_state_id)->update(['is_active' => false]);
    GenerationFrequency::query()->whereKey($preapproved->generation_frequency_id)->update(['is_active' => false]);
    MeasurementUnit::query()->whereKey($preapproved->measurement_unit_id)->update(['is_active' => false]);
    // Spec, edge case: "La clasificación heredada (corrientes, UN, peligrosidad) no cambia".
    WasteStream::query()->whereKey($preapproved->wasteStreams()->pluck('waste_streams.id'))->update(['is_active' => false]);

    $this->actingAs($actor)
        ->postJson("/api/admin/wastes/{$waste->id}/preapproved-source", ['treatment_approval_id' => $source->id])
        ->assertOk();

    $fresh = $waste->fresh();
    expect($fresh->waste_category_id)->toBeNull()
        ->and($fresh->physical_state_id)->toBeNull()
        ->and($fresh->generation_frequency_id)->toBeNull()
        // `measurement_unit_id` es NOT NULL: si la del preaprobado está inactiva se conserva la actual.
        ->and($fresh->measurement_unit_id)->toBe($originalUnitId)
        ->and(wpsClassification($fresh))->toBe(wpsClassification($preapproved));
});

test('FR-005: aplicar una evaluación no visible responde 404 indistinguible de un id inexistente', function () {
    ['waste' => $waste, 'actor' => $actor] = wpsScenario();
    $hidden = wpsPreapproved(Organization::factory()->create());
    $missingId = WasteTreatmentApproval::query()->max('id') + 1000;

    $hiddenResponse = $this->actingAs($actor)
        ->postJson("/api/admin/wastes/{$waste->id}/preapproved-source", ['treatment_approval_id' => $hidden->id])
        ->assertNotFound();
    $missingResponse = $this->actingAs($actor)
        ->postJson("/api/admin/wastes/{$waste->id}/preapproved-source", ['treatment_approval_id' => $missingId])
        ->assertNotFound();

    expect(str_replace((string) $hidden->id, 'ID', $hiddenResponse->json('message')))
        ->toBe(str_replace((string) $missingId, 'ID', $missingResponse->json('message')))
        ->and($hiddenResponse->json('exception'))->toBe($missingResponse->json('exception'))
        ->and($waste->fresh()->preapproved_source_approval_id)->toBeNull()
        ->and($waste->fresh()->name)->toBe('Borrador provisional');
});

test('FR-004/FR-005: aplicar una evaluación inactiva o no aprobada de un Gestor visible responde 404', function () {
    ['waste' => $waste, 'gestor' => $gestor, 'actor' => $actor] = wpsScenario();
    $inactive = wpsPreapproved($gestor, approvalAttributes: ['is_active' => false]);
    $pending = wpsPreapproved($gestor, approvalAttributes: ['technical_status' => 'PENDING']);

    foreach ([$inactive, $pending] as $approval) {
        $this->actingAs($actor)
            ->postJson("/api/admin/wastes/{$waste->id}/preapproved-source", ['treatment_approval_id' => $approval->id])
            ->assertNotFound();
    }
});

test('D4: aplicar responde 422 si el residuo no está en Borrador', function () {
    ['waste' => $waste, 'source' => $source, 'actor' => $actor] = wpsScenario(['status' => Waste::STATUS_DECLARED]);

    $this->actingAs($actor)
        ->postJson("/api/admin/wastes/{$waste->id}/preapproved-source", ['treatment_approval_id' => $source->id])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('status');

    expect($waste->fresh()->preapproved_source_approval_id)->toBeNull();
});

test('D4: aplicar exige update sobre el residuo y treatment_approvals.create', function () {
    ['waste' => $waste, 'source' => $source, 'generator' => $generator] = wpsScenario();

    $this->actingAs(wpsActor(['wastes.read', 'wastes.update'], $generator->id))
        ->postJson("/api/admin/wastes/{$waste->id}/preapproved-source", ['treatment_approval_id' => $source->id])
        ->assertForbidden();

    $this->actingAs(wpsActor(['wastes.read', 'treatment_approvals.create'], $generator->id))
        ->postJson("/api/admin/wastes/{$waste->id}/preapproved-source", ['treatment_approval_id' => $source->id])
        ->assertForbidden();

    $this->actingAs(wpsActor(WPS_APPLY_PERMISSIONS, Organization::factory()->create()->id))
        ->postJson("/api/admin/wastes/{$waste->id}/preapproved-source", ['treatment_approval_id' => $source->id])
        ->assertForbidden();

    expect($waste->fresh()->preapproved_source_approval_id)->toBeNull();
});

test('FR-002: el personal de EcoLink aplica según las relaciones del Generador dueño', function () {
    ['waste' => $waste, 'source' => $source] = wpsScenario();
    $hidden = wpsPreapproved(Organization::factory()->create());
    $platform = Organization::query()->where('is_platform_tenant', true)->firstOrFail();
    $staff = wpsActor(WPS_APPLY_PERMISSIONS, $platform->id);

    $this->actingAs($staff)
        ->postJson("/api/admin/wastes/{$waste->id}/preapproved-source", ['treatment_approval_id' => $hidden->id])
        ->assertNotFound();

    $this->actingAs($staff)
        ->postJson("/api/admin/wastes/{$waste->id}/preapproved-source", ['treatment_approval_id' => $source->id])
        ->assertOk();
});

test('FR-015: volver a aplicar otro preaprobado reemplaza datos, clasificación y origen', function () {
    ['waste' => $waste, 'source' => $first, 'gestor' => $gestor, 'actor' => $actor] = wpsScenario();
    $second = wpsPreapproved($gestor, ['name' => 'Baterías plomo-ácido', 'description' => null]);

    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/preapproved-source", ['treatment_approval_id' => $first->id])->assertOk();
    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/preapproved-source", ['treatment_approval_id' => $second->id])->assertOk();

    $fresh = $waste->fresh();
    expect($fresh->name)->toBe('Baterías plomo-ácido')
        ->and($fresh->description)->toBeNull()
        ->and($fresh->waste_category_id)->toBe($second->waste->waste_category_id)
        ->and(wpsClassification($fresh))->toBe(wpsClassification($second->waste))
        ->and($fresh->waste_danger)->toBe($second->waste->fresh()->waste_danger)
        ->and($fresh->preapproved_source_approval_id)->toBe($second->id)
        ->and($fresh->preapproved_source_mode)->toBe(Waste::PREAPPROVED_SOURCE_TEMPLATE);
});

test('FR-015: aplicar sobre un origen SUGGESTION lo reemplaza por TEMPLATE', function () {
    ['waste' => $waste, 'source' => $source, 'gestor' => $gestor, 'actor' => $actor] = wpsScenario();
    $suggestion = wpsPreapproved($gestor);
    $waste->forceFill(['preapproved_source_approval_id' => $suggestion->id, 'preapproved_source_mode' => Waste::PREAPPROVED_SOURCE_SUGGESTION])->save();

    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/preapproved-source", ['treatment_approval_id' => $source->id])->assertOk();

    expect($waste->fresh()->preapproved_source_approval_id)->toBe($source->id)
        ->and($waste->fresh()->preapproved_source_mode)->toBe(Waste::PREAPPROVED_SOURCE_TEMPLATE);
});

test('FR-016: los cambios posteriores del Gestor sobre el preaprobado no modifican el residuo', function () {
    ['waste' => $waste, 'source' => $source, 'actor' => $actor] = wpsScenario();
    $preapproved = $source->waste;

    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/preapproved-source", ['treatment_approval_id' => $source->id])->assertOk();
    $before = wpsClassification($waste->fresh());
    $nameBefore = $waste->fresh()->name;

    $preapproved->forceFill(['name' => 'Renombrado por el Gestor', 'description' => 'Otra'])->save();
    $preapproved->wasteStreams()->sync([WasteStream::factory()->create()->id => ['organization_id' => $preapproved->organization_id]]);
    $preapproved->hazardCharacteristics()->sync([]);
    $preapproved->recalculateWasteDanger();

    $fresh = $waste->fresh();
    expect($fresh->name)->toBe($nameBefore)
        ->and(wpsClassification($fresh))->toBe($before)
        ->and($fresh->waste_danger)->not->toBeNull();
});

// ---- DELETE wastes/{waste}/preapproved-source (FR-015) ----

test('FR-015: quitar el origen lo limpia sin tocar los datos y la clasificación vuelve a ser editable', function () {
    ['waste' => $waste, 'source' => $source, 'actor' => $actor] = wpsScenario();
    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/preapproved-source", ['treatment_approval_id' => $source->id])->assertOk();
    $applied = $waste->fresh();
    $classification = wpsClassification($applied);

    $this->actingAs($actor)
        ->deleteJson("/api/admin/wastes/{$waste->id}/preapproved-source")
        ->assertOk()
        ->assertJsonPath('waste.id', $waste->id)
        ->assertJsonPath('waste.preapproved_source', null);

    $fresh = $waste->fresh();
    expect($fresh->preapproved_source_approval_id)->toBeNull()
        ->and($fresh->preapproved_source_mode)->toBeNull()
        ->and($fresh->name)->toBe($applied->name)
        ->and($fresh->waste_category_id)->toBe($applied->waste_category_id)
        ->and($fresh->waste_danger)->toBe($applied->waste_danger)
        ->and(wpsClassification($fresh))->toBe($classification);

    $log = SecurityLog::query()->where('event_type', 'WASTE_PREAPPROVED_SOURCE_CLEARED')->sole();
    expect($log->metadata)->toMatchArray([
        'waste_id' => $waste->id,
        'mode' => Waste::PREAPPROVED_SOURCE_TEMPLATE,
        'source_approval_id' => $source->id,
    ]);

    // FR-008 deja de aplicar: la clasificación vuelve a ser editable.
    $this->actingAs($actor)
        ->putJson("/api/admin/wastes/{$waste->id}/hazard-characteristics", ['hazard_characteristic_ids' => []])
        ->assertOk();
});

test('FR-015: quitar el origen responde 422 si el residuo no está en Borrador', function () {
    ['waste' => $waste, 'source' => $source, 'actor' => $actor] = wpsScenario(['status' => Waste::STATUS_DECLARED]);
    $waste->forceFill(['preapproved_source_approval_id' => $source->id, 'preapproved_source_mode' => Waste::PREAPPROVED_SOURCE_TEMPLATE])->save();

    $this->actingAs($actor)
        ->deleteJson("/api/admin/wastes/{$waste->id}/preapproved-source")
        ->assertUnprocessable()
        ->assertJsonValidationErrors('status');

    expect($waste->fresh()->preapproved_source_approval_id)->toBe($source->id);
});

test('FR-015: quitar el origen exige update sobre el residuo', function () {
    ['waste' => $waste, 'source' => $source] = wpsScenario();
    $waste->forceFill(['preapproved_source_approval_id' => $source->id, 'preapproved_source_mode' => Waste::PREAPPROVED_SOURCE_TEMPLATE])->save();

    $this->actingAs(wpsActor(WPS_APPLY_PERMISSIONS, Organization::factory()->create()->id))
        ->deleteJson("/api/admin/wastes/{$waste->id}/preapproved-source")
        ->assertForbidden();

    expect($waste->fresh()->preapproved_source_approval_id)->toBe($source->id);
});

// ---- US3: copia de la SDS al aplicar (FR-010, FR-010b, research D6) ----

test('FR-010b/D6: aplicar un preaprobado con SDS le da al residuo su propia copia independiente', function () {
    ['waste' => $waste, 'source' => $source, 'actor' => $actor] = wpsScenario();
    $original = wpsAttachSds($source->waste);
    $disk = config('filesystems.default');

    $response = $this->actingAs($actor)
        ->postJson("/api/admin/wastes/{$waste->id}/preapproved-source", ['treatment_approval_id' => $source->id])
        ->assertOk()
        ->assertJsonPath('waste.sds_file.original_filename', 'sds-gestor.pdf');

    $copy = File::query()->where('entity_type', 'WASTE')->where('entity_id', $waste->id)->where('file_category', 'SDS')->sole();
    expect($response->json('waste.sds_file.id'))->toBe($copy->id)
        ->and($copy->id)->not->toBe($original->id)
        ->and($copy->is_active)->toBeTrue()
        ->and($copy->storage_path)->not->toBe($original->storage_path)
        ->and($copy->storage_path)->toStartWith("files/waste/{$waste->id}/SDS/")
        ->and($copy->stored_filename)->not->toBe($original->stored_filename)
        ->and($copy->file_hash_sha256)->toBe($original->file_hash_sha256)
        ->and($copy->original_filename)->toBe($original->original_filename)
        ->and($copy->mime_type)->toBe('application/pdf')
        ->and($copy->file_size_bytes)->toBe($original->file_size_bytes)
        ->and($copy->storage_provider)->toBe($original->storage_provider)
        ->and($copy->uploaded_by_user_id)->toBe($actor->id)
        ->and($copy->description)->toBeNull()
        ->and($copy->tenant_organization_id)->toBe($waste->tenant_organization_id);

    Storage::disk($disk)->assertExists($copy->storage_path);
    expect(Storage::disk($disk)->get($copy->storage_path))->toBe(Storage::disk($disk)->get($original->storage_path));

    // research D8: FILE_UPLOADED con la trazabilidad de la copia.
    $log = SecurityLog::query()->where('event_type', 'FILE_UPLOADED')->sole();
    expect($log->user_id)->toBe($actor->id)
        ->and($log->metadata)->toMatchArray([
            'file_id' => $copy->id,
            'entity_type' => 'WASTE',
            'entity_id' => $waste->id,
            'file_category' => 'SDS',
            'copied_from_file_id' => $original->id,
        ]);

    // FR-010b: la del preaprobado no se toca.
    expect($original->fresh()->is_active)->toBeTrue();
});

test('FR-010b/US3-6: quitar o cambiar la SDS del preaprobado no afecta la copia del residuo', function () {
    ['waste' => $waste, 'source' => $source, 'actor' => $actor] = wpsScenario();
    $original = wpsAttachSds($source->waste);
    $disk = config('filesystems.default');

    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/preapproved-source", ['treatment_approval_id' => $source->id])->assertOk();
    $copy = File::query()->where('entity_id', $waste->id)->where('file_category', 'SDS')->sole();

    $original->forceFill(['is_active' => false])->save();
    $original->delete();
    Storage::disk($disk)->delete($original->storage_path);

    expect($copy->fresh()->is_active)->toBeTrue()
        ->and($waste->fresh()->hasActiveSds())->toBeTrue();
    Storage::disk($disk)->assertExists($copy->storage_path);
});

test('FR-015/D6: volver a aplicar reemplaza la copia anterior de la SDS', function () {
    ['waste' => $waste, 'source' => $first, 'gestor' => $gestor, 'actor' => $actor] = wpsScenario();
    wpsAttachSds($first->waste, 'sds-a.pdf');
    $second = wpsPreapproved($gestor);
    wpsAttachSds($second->waste, 'sds-b.pdf');

    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/preapproved-source", ['treatment_approval_id' => $first->id])->assertOk();
    $firstCopy = File::query()->where('entity_id', $waste->id)->where('file_category', 'SDS')->sole();

    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/preapproved-source", ['treatment_approval_id' => $second->id])->assertOk();

    $active = File::query()->where('entity_type', 'WASTE')->where('entity_id', $waste->id)->where('file_category', 'SDS')->where('is_active', true)->sole();
    $previous = File::withTrashed()->findOrFail($firstCopy->id);
    expect($active->original_filename)->toBe('sds-b.pdf')
        // FR-016e: la anterior queda inactiva, no se borra la fila.
        ->and($previous->is_active)->toBeFalse()
        ->and($previous->deleted_at)->not->toBeNull();
});

test('D6: sin SDS en el preaprobado el residuo no recibe ficha', function () {
    ['waste' => $waste, 'source' => $source, 'actor' => $actor] = wpsScenario();

    $this->actingAs($actor)
        ->postJson("/api/admin/wastes/{$waste->id}/preapproved-source", ['treatment_approval_id' => $source->id])
        ->assertOk()
        ->assertJsonPath('waste.sds_file', null);

    expect(File::query()->where('entity_id', $waste->id)->where('file_category', 'SDS')->exists())->toBeFalse()
        ->and(SecurityLog::query()->where('event_type', 'FILE_UPLOADED')->exists())->toBeFalse();
});

test('FR-015: reaplicar uno sin SDS retira la copia heredada del anterior pero conserva una SDS propia del usuario', function () {
    ['waste' => $waste, 'source' => $first, 'gestor' => $gestor, 'actor' => $actor] = wpsScenario();
    wpsAttachSds($first->waste);
    $withoutSds = wpsPreapproved($gestor);

    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/preapproved-source", ['treatment_approval_id' => $first->id])->assertOk();
    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/preapproved-source", ['treatment_approval_id' => $withoutSds->id])->assertOk();

    expect($waste->fresh()->hasActiveSds())->toBeFalse();

    // SDS subida por el usuario: no es heredada, aplicar uno sin SDS no la toca.
    $own = wpsAttachSds($waste, 'propia.pdf');
    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/preapproved-source", ['treatment_approval_id' => $withoutSds->id])->assertOk();

    expect($own->fresh()->is_active)->toBeTrue();
});

test('FR-010: declarar un peligroso con la SDS heredada pasa la validación y hereda el tratamiento', function () {
    ['waste' => $waste, 'source' => $source, 'generator' => $generator] = wpsScenario(['quantity' => 50]);
    wpsAttachSds($source->waste);
    $actor = wpsActor([...WPS_APPLY_PERMISSIONS, 'wastes.submit'], $generator->id);

    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/preapproved-source", ['treatment_approval_id' => $source->id])->assertOk();
    expect($waste->fresh()->isHazardous())->toBeTrue();

    $this->actingAs($actor)
        ->postJson("/api/admin/wastes/{$waste->id}/submit")
        ->assertOk()
        // Spec 008 (T013): antes Clasificado; la herencia directa deja Aprobado.
        ->assertJsonPath('waste.status', Waste::STATUS_APPROVED)
        ->assertJsonPath('inherited_treatment_approval.branch_treatment_id', $source->branch_treatment_id)
        ->assertJsonPath('preapproved_warning', null);
});

test('FR-010: declarar un peligroso desde un preaprobado sin SDS exige adjuntarla', function () {
    ['waste' => $waste, 'source' => $source, 'generator' => $generator] = wpsScenario(['quantity' => 50]);
    $actor = wpsActor([...WPS_APPLY_PERMISSIONS, 'wastes.submit'], $generator->id);

    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/preapproved-source", ['treatment_approval_id' => $source->id])->assertOk();

    $this->actingAs($actor)
        ->postJson("/api/admin/wastes/{$waste->id}/submit")
        ->assertUnprocessable()
        ->assertJsonValidationErrors('sds');

    expect($waste->fresh()->status)->toBe(Waste::STATUS_DRAFT);
});

// Hallazgo M1: de punta a punta, con la clasificación copiada por el endpoint.
test('M1: si el Gestor cambia la clasificación del preaprobado después de aplicarlo, declarar no hereda', function () {
    ['waste' => $waste, 'source' => $source, 'generator' => $generator] = wpsScenario(['quantity' => 50]);
    wpsAttachSds($source->waste);
    $actor = wpsActor([...WPS_APPLY_PERMISSIONS, 'wastes.submit'], $generator->id);

    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/preapproved-source", ['treatment_approval_id' => $source->id])->assertOk();
    $source->waste->hazardCharacteristics()->sync([]);

    $this->actingAs($actor)
        ->postJson("/api/admin/wastes/{$waste->id}/submit")
        ->assertOk()
        ->assertJsonPath('waste.status', Waste::STATUS_DECLARED)
        ->assertJsonPath('inherited_treatment_approval', null)
        ->assertJsonPath('preapproved_warning', 'El residuo preaprobado cambió después de elegirlo. El residuo se declaró sin heredar su tratamiento; vuelve a elegirlo si quieres la clasificación actualizada.');
});

// ---- Hallazgos de especialista-seguridad (2026-11-04) ----

test('M3: POST preapproved-source tiene límite de tasa por usuario (10/min)', function () {
    ['waste' => $waste, 'actor' => $actor] = wpsScenario();
    $missingId = WasteTreatmentApproval::query()->max('id') + 1000;

    for ($i = 0; $i < 10; $i++) {
        $this->actingAs($actor)
            ->postJson("/api/admin/wastes/{$waste->id}/preapproved-source", ['treatment_approval_id' => $missingId])
            ->assertNotFound();
    }

    $this->actingAs($actor)
        ->postJson("/api/admin/wastes/{$waste->id}/preapproved-source", ['treatment_approval_id' => $missingId])
        ->assertStatus(429);
});

test('M3: volver a aplicar el mismo preaprobado no vuelve a copiar su SDS', function () {
    ['waste' => $waste, 'source' => $source, 'actor' => $actor] = wpsScenario();
    wpsAttachSds($source->waste);

    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/preapproved-source", ['treatment_approval_id' => $source->id])->assertOk();
    $copy = File::query()->where('entity_id', $waste->id)->where('file_category', 'SDS')->sole();

    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/preapproved-source", ['treatment_approval_id' => $source->id])->assertOk();

    expect(File::withTrashed()->where('entity_type', 'WASTE')->where('entity_id', $waste->id)->where('file_category', 'SDS')->count())->toBe(1)
        ->and($copy->fresh()->is_active)->toBeTrue()
        ->and(SecurityLog::query()->where('event_type', 'FILE_UPLOADED')->count())->toBe(1)
        ->and(Storage::disk(config('filesystems.default'))->files("files/waste/{$waste->id}/SDS"))->toHaveCount(1);
});

test('B3: si la transacción revierte después de copiar la SDS, se borra la copia física', function () {
    ['waste' => $waste, 'source' => $source, 'actor' => $actor] = wpsScenario();
    wpsAttachSds($source->waste);
    $this->withoutExceptionHandling();

    // Falla justo después de crear la fila de la copia (log FILE_UPLOADED).
    SecurityLog::creating(function (SecurityLog $log) {
        if ($log->event_type === 'FILE_UPLOADED') {
            throw new RuntimeException('Fallo simulado');
        }
    });

    expect(fn () => $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/preapproved-source", ['treatment_approval_id' => $source->id]))
        ->toThrow(RuntimeException::class, 'Fallo simulado');

    expect(Storage::disk(config('filesystems.default'))->files("files/waste/{$waste->id}/SDS"))->toBe([])
        ->and(File::withTrashed()->where('entity_id', $waste->id)->where('file_category', 'SDS')->exists())->toBeFalse()
        ->and($waste->fresh()->preapproved_source_approval_id)->toBeNull();
});

test('B5: el 404 de POST preapproved-source queda auditado, igual para no visible e inexistente', function () {
    ['waste' => $waste, 'actor' => $actor] = wpsScenario();
    $hidden = wpsPreapproved(Organization::factory()->create());
    $missingId = WasteTreatmentApproval::query()->max('id') + 1000;

    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/preapproved-source", ['treatment_approval_id' => $hidden->id])->assertNotFound();
    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/preapproved-source", ['treatment_approval_id' => $missingId])->assertNotFound();

    $logs = SecurityLog::query()->where('event_type', 'WASTE_PREAPPROVED_ACCESS_DENIED')->orderBy('id')->get();
    expect($logs)->toHaveCount(2)
        ->and($logs[0]->result)->toBe('FAILURE')
        ->and($logs[0]->user_id)->toBe($actor->id)
        ->and($logs[0]->metadata)->toMatchArray(['waste_id' => $waste->id, 'organization_id' => $waste->organization_id, 'treatment_approval_id' => $hidden->id])
        ->and($logs[1]->metadata)->toMatchArray(['treatment_approval_id' => $missingId]);
});

test('B5: la SDS que reemplaza la copia heredada queda auditada como FILE_DELETED', function () {
    ['waste' => $waste, 'source' => $first, 'gestor' => $gestor, 'actor' => $actor] = wpsScenario();
    $own = wpsAttachSds($waste, 'propia.pdf');
    wpsAttachSds($first->waste, 'sds-a.pdf');

    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/preapproved-source", ['treatment_approval_id' => $first->id])->assertOk();
    $copy = File::query()->where('entity_id', $waste->id)->where('file_category', 'SDS')->where('is_active', true)->sole();

    $log = SecurityLog::query()->where('event_type', 'FILE_DELETED')->sole();
    expect($log->user_id)->toBe($actor->id)
        ->and($log->metadata)->toMatchArray([
            'file_id' => $own->id,
            'entity_type' => 'WASTE',
            'entity_id' => $waste->id,
            'file_category' => 'SDS',
            'replaced_by_file_id' => $copy->id,
        ]);
});

test('B2: las rutas nuevas solo aceptan ids numéricos', function () {
    foreach (['wastes.preapproved-catalog.index', 'wastes.preapproved-source.store', 'wastes.preapproved-source.destroy', 'wastes.preapproved-matches.index', 'wastes.preapproved-matches.use'] as $name) {
        $route = Route::getRoutes()->getByName("admin.{$name}");
        expect($route)->not->toBeNull();
        expect($route->wheres['waste'] ?? null)->toBe('[0-9]+');

        if (in_array('treatmentApproval', $route->parameterNames(), true)) {
            expect($route->wheres['treatmentApproval'] ?? null)->toBe('[0-9]+');
        }
    }

    ['actor' => $actor] = wpsScenario();
    $this->actingAs($actor)->getJson('/api/admin/wastes/abc/preapproved-catalog')->assertNotFound();
});

// ---- /code-review (2026-11-04) ----

// Punto 10: `%`, `_` y `\` del texto buscado son literales, no comodines.
test('el catálogo escapa los comodines de ILIKE en search', function (string $search, string $expectedName) {
    ['waste' => $waste, 'source' => $source, 'gestor' => $gestor, 'actor' => $actor] = wpsScenario();
    $source->waste->forceFill(['name' => 'Aceite 100% puro'])->save();
    foreach (['Aceite 1000 puro', 'Lodo_seco', 'LodoXseco', 'Ruta C:\\tmp', 'Ruta C:tmp'] as $name) {
        wpsPreapproved($gestor, ['name' => $name]);
    }

    $response = $this->actingAs($actor)
        ->getJson("/api/admin/wastes/{$waste->id}/preapproved-catalog?".http_build_query(['search' => $search]))
        ->assertOk();

    expect(collect($response->json('data'))->pluck('preapproved_waste.name')->all())->toBe([$expectedName]);
})->with([
    'porcentaje' => ['100%', 'Aceite 100% puro'],
    'guion bajo' => ['Lodo_', 'Lodo_seco'],
    'barra invertida' => ['C:\\', 'Ruta C:\\tmp'],
]);

// Punto 1: la copia TEMPLATE es idéntica (SC-004/M1), aunque incluya catálogos
// privados del tenant Gestor. Al volver a "Residuo Nuevo" esas filas se quitan,
// porque el residuo del Generador no podría volver a guardarlas (el sync las
// rechaza como "no accesibles") y el Borrador quedaría atascado.
test('FR-015: quitar el origen retira las corrientes y UN privados del Gestor y lo informa', function () {
    ['waste' => $waste, 'source' => $source, 'gestor' => $gestor, 'actor' => $actor] = wpsScenario();
    $preapproved = $source->waste;
    $privateStream = WasteStream::factory()->create(['tenant_organization_id' => $gestor->id, 'tipo' => 'Y']);
    $privateUnCode = UnCode::factory()->create(['tenant_organization_id' => $gestor->id]);
    $publicStreamIds = $preapproved->wasteStreams()->pluck('waste_streams.id')->all();
    $publicUnCodeIds = $preapproved->unCodes()->pluck('un_codes.id')->all();
    $preapproved->wasteStreams()->attach($privateStream->id, ['organization_id' => $gestor->id]);
    $preapproved->unCodes()->attach($privateUnCode->id);

    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/preapproved-source", ['treatment_approval_id' => $source->id])->assertOk();
    // SC-004: la copia sigue siendo idéntica.
    expect(wpsClassification($waste->fresh()))->toBe(wpsClassification($preapproved));
    $hazardsBefore = wpsClassification($waste->fresh())['hazards'];

    $this->actingAs($actor)
        ->deleteJson("/api/admin/wastes/{$waste->id}/preapproved-source")
        ->assertOk()
        ->assertJsonPath('waste.preapproved_source', null)
        ->assertJsonPath('removed_classification.waste_stream_ids', [$privateStream->id])
        ->assertJsonPath('removed_classification.un_code_ids', [$privateUnCode->id]);

    $fresh = wpsClassification($waste->fresh());
    expect($fresh['streams'])->toEqualCanonicalizing($publicStreamIds)
        ->and($fresh['uns'])->toEqualCanonicalizing($publicUnCodeIds)
        ->and($fresh['hazards'])->toBe($hazardsBefore);

    expect(SecurityLog::query()->where('event_type', 'WASTE_PREAPPROVED_SOURCE_CLEARED')->sole()->metadata)
        ->toMatchArray(['removed_waste_stream_ids' => [$privateStream->id], 'removed_un_code_ids' => [$privateUnCode->id]]);

    // El Borrador ya no queda atascado: guardar la clasificación restante funciona.
    $this->actingAs($actor)->putJson("/api/admin/wastes/{$waste->id}/waste-streams", ['waste_stream_ids' => $fresh['streams']])->assertOk();
    $this->actingAs($actor)->putJson("/api/admin/wastes/{$waste->id}/un-codes", ['un_code_ids' => $fresh['uns']])->assertOk();
});

test('FR-015: quitar el origen sin catálogos privados no retira nada', function () {
    ['waste' => $waste, 'source' => $source, 'actor' => $actor] = wpsScenario();
    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/preapproved-source", ['treatment_approval_id' => $source->id])->assertOk();
    $before = wpsClassification($waste->fresh());

    $this->actingAs($actor)
        ->deleteJson("/api/admin/wastes/{$waste->id}/preapproved-source")
        ->assertOk()
        ->assertJsonPath('removed_classification.waste_stream_ids', [])
        ->assertJsonPath('removed_classification.un_code_ids', []);

    expect(wpsClassification($waste->fresh()))->toBe($before);
});

// ---- Spec 006 US8 (T029c): el Generador nunca ve con qué Gestores trabaja su Subgestor ----

/**
 * Generador que llega al Gestor del preaprobado SOLO a través de un Subgestor.
 *
 * @return array{generator: Organization, subgestor: Organization, gestor: Organization, waste: Waste, source: WasteTreatmentApproval, actor: User}
 */
function wpsScenarioThroughSubgestor(array $draftAttributes = []): array
{
    $generator = Organization::factory()->create();
    $subgestor = Organization::factory()->create(['legal_name' => 'Subgestor Visible S.A.S.']);
    $gestor = Organization::factory()->create(['legal_name' => 'Gestor Oculto S.A.S.']);
    GeneratorSubgestorRelationship::factory()->create(['generator_organization_id' => $generator->id, 'subgestor_organization_id' => $subgestor->id, 'is_active' => true]);
    SubgestorGestorRelationship::factory()->create(['subgestor_organization_id' => $subgestor->id, 'gestor_organization_id' => $gestor->id, 'is_active' => true]);

    $waste = Waste::factory()->create(array_merge([
        'organization_id' => $generator->id,
        'status' => Waste::STATUS_DRAFT,
        'name' => 'Borrador provisional',
    ], $draftAttributes));

    $source = wpsPreapproved($gestor);
    $source->branchTreatment->branch->forceFill(['name' => 'Sede Oculta del Gestor'])->save();

    return [
        'generator' => $generator,
        'subgestor' => $subgestor,
        'gestor' => $gestor,
        'waste' => $waste,
        'source' => $source,
        'actor' => wpsActor([...WPS_APPLY_PERMISSIONS, 'wastes.submit'], $generator->id),
    ];
}

function wpsExpectNoGestor(mixed $payload, Organization $gestor): void
{
    expect(json_encode($payload))->not->toContain('Gestor Oculto S.A.S.')
        ->not->toContain('Sede Oculta del Gestor')
        ->not->toContain('"preapproved_by_organization_id"');
}

test('T029c: en el catálogo, el Generador que llega vía Subgestor ve al Subgestor y no la sede del Gestor', function () {
    ['subgestor' => $subgestor, 'gestor' => $gestor, 'waste' => $waste, 'source' => $source, 'actor' => $actor] = wpsScenarioThroughSubgestor();

    $item = $this->actingAs($actor)->getJson("/api/admin/wastes/{$waste->id}/preapproved-catalog")->assertOk()->json('data.0');

    expect($item['treatment_approval_id'])->toBe($source->id)
        ->and($item['organization'])->toBe(['id' => $subgestor->id, 'legal_name' => 'Subgestor Visible S.A.S.'])
        ->and($item['branch_treatment']['branch'])->toBeNull()
        ->and($item['branch_treatment']['treatment']['id'])->toBe($source->branchTreatment->treatment_id);
    wpsExpectNoGestor($item, $gestor);
});

test('T029c: en la sugerencia pasiva (preapproved-matches) el Generador vía Subgestor no ve al Gestor', function () {
    ['subgestor' => $subgestor, 'gestor' => $gestor, 'source' => $source, 'generator' => $generator] = wpsScenarioThroughSubgestor();
    $waste = Waste::factory()->create(['organization_id' => $generator->id, 'status' => Waste::STATUS_DECLARED]);
    $waste->wasteStreams()->sync([$source->waste->wasteStreams()->first()->id => ['tenant_organization_id' => $waste->tenant_organization_id, 'organization_id' => $generator->id]]);

    $matches = $this->actingAs(wpsActor(WPS_APPLY_PERMISSIONS, $generator->id))
        ->getJson("/api/admin/wastes/{$waste->id}/preapproved-matches")->assertOk()->json('matches');

    expect($matches)->toHaveCount(1)
        ->and($matches[0]['organization']['id'])->toBe($subgestor->id)
        ->and($matches[0]['branch_treatment']['branch'])->toBeNull();
    wpsExpectNoGestor($matches, $gestor);
});

test('T029c: en preapproved_source y en el residuo, el Generador vía Subgestor ve al Subgestor y no recibe preapproved_by_organization_id', function () {
    ['subgestor' => $subgestor, 'gestor' => $gestor, 'waste' => $waste, 'source' => $source, 'actor' => $actor] = wpsScenarioThroughSubgestor();

    $applied = $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/preapproved-source", ['treatment_approval_id' => $source->id])
        ->assertOk()->json('waste');
    expect($applied['preapproved_source']['organization'])->toBe(['id' => $subgestor->id, 'legal_name' => 'Subgestor Visible S.A.S.']);
    wpsExpectNoGestor($applied, $gestor);

    $waste->forceFill(['preapproved_by_organization_id' => $gestor->id, 'is_preapproved' => true])->save();

    $shown = $this->actingAs($actor)->getJson("/api/admin/wastes/{$waste->id}")->assertOk()->json('waste');
    expect($shown['preapproved_source']['organization']['id'])->toBe($subgestor->id);
    wpsExpectNoGestor($shown, $gestor);

    $listed = $this->actingAs($actor)->getJson('/api/admin/wastes')->assertOk()->json('data');
    wpsExpectNoGestor($listed, $gestor);
});

test('T029c: con vínculo directo Generador-Gestor el Generador sigue viendo al Gestor y su sede', function () {
    ['gestor' => $gestor, 'waste' => $waste, 'actor' => $actor] = wpsScenario();

    $item = $this->actingAs($actor)->getJson("/api/admin/wastes/{$waste->id}/preapproved-catalog")->assertOk()->json('data.0');

    expect($item['organization']['id'])->toBe($gestor->id)
        ->and($item['branch_treatment']['branch'])->not->toBeNull();
});

test('T029c: el personal de EcoLink declarando a nombre del Generador ve al Gestor', function () {
    ['gestor' => $gestor, 'waste' => $waste, 'source' => $source] = wpsScenarioThroughSubgestor();
    $staff = wpsActor(WPS_APPLY_PERMISSIONS, Organization::query()->where('is_platform_tenant', true)->value('id'));

    $item = $this->actingAs($staff)->getJson("/api/admin/wastes/{$waste->id}/preapproved-catalog")->assertOk()->json('data.0');
    expect($item['organization']['id'])->toBe($gestor->id)
        ->and($item['branch_treatment']['branch']['name'])->toBe('Sede Oculta del Gestor');

    $applied = $this->actingAs($staff)->postJson("/api/admin/wastes/{$waste->id}/preapproved-source", ['treatment_approval_id' => $source->id])
        ->assertOk()->json('waste');
    expect($applied['preapproved_source']['organization']['id'])->toBe($gestor->id);
});
