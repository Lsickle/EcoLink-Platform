<?php

use App\Models\Organization;
use App\Models\User;
use App\Models\UserStatus;
use App\Models\Waste;
use App\Models\WasteBulkImport;
use App\Models\WasteBulkImportItem;
use Illuminate\Support\Str;
use Tests\Support\WasteBulkImportFixtures as Fx;

// Spec 018 (T008, FR-006, FR-010, FR-011, aclaración 1, research R4, R7;
// contrato `GET /api/admin/wastes/bulk-imports[/{uuid}]`): historial y
// resultado de las cargas masivas de Residuos. Prefijo `wbiq`.

beforeEach(function () {
    UserStatus::query()->firstOrCreate(['code' => 'ACTIVE'], ['name' => 'Activo', 'is_system' => true, 'is_active' => true]);
});

const WBIQ_URL = '/api/admin/wastes/bulk-imports';

/**
 * Carga terminada que un Subgestor subió a nombre de un Generador: dos
 * residuos creados (filas 2 y 4, la segunda en todas las sedes), un error de
 * fila (fila 3) y un error de parseo (fila 6).
 *
 * @return array{import: WasteBulkImport, owner: User, uploader: Organization, generator: Organization, wastes: list<Waste>}
 */
function wbiqCompletedImport(): array
{
    $uploader = Organization::factory()->create(['legal_name' => 'Subgestor Uno S.A.S.']);
    $generator = Organization::factory()->create(['legal_name' => 'Generador S.A.S.']);
    $owner = Fx::actor(['wastes.create'], $uploader->id);
    $wastes = [Waste::factory()->create(['organization_id' => $generator->id]), Waste::factory()->create(['organization_id' => $generator->id])];

    $import = WasteBulkImport::factory()->completed()->create([
        'uploader_organization_id' => $uploader->id,
        'acting_organization_id' => $generator->id,
        'created_by' => $owner->id,
        'original_filename' => 'residuos-noviembre.xlsx',
        'total_rows' => 4,
        'total_valid_rows' => 3,
        'next_row_index' => 3,
        'processed_rows' => 4,
        'created_count' => 2,
        'error_count' => 2,
        'parse_errors' => [['row' => 6, 'message' => 'Fila 6: faltan cantidad.']],
    ]);
    WasteBulkImportItem::factory()->created()->create([
        'waste_bulk_import_id' => $import->id, 'row_index' => 2, 'excel_row' => 4, 'waste_id' => $wastes[1]->id,
        'waste_name' => 'Lodos', 'waste_code' => 'RES-0002', 'branch_name' => null, 'waste_danger_name' => null,
    ]);
    WasteBulkImportItem::factory()->error()->create([
        'waste_bulk_import_id' => $import->id, 'row_index' => 1, 'excel_row' => 3,
        'error_message' => "No existe una sede activa 'Sede Z' en esta organización.",
    ]);
    WasteBulkImportItem::factory()->created()->create([
        'waste_bulk_import_id' => $import->id, 'row_index' => 0, 'excel_row' => 2, 'waste_id' => $wastes[0]->id,
        'waste_name' => 'Aceite usado', 'waste_code' => 'RES-0001', 'branch_name' => 'Planta Norte', 'waste_danger_name' => 'Tóxico',
    ]);

    return ['import' => $import->fresh(), 'owner' => $owner, 'uploader' => $uploader, 'generator' => $generator, 'wastes' => $wastes];
}

// ---- FR-010 / aclaración 1: quién la ve ----

test('spec 018 FR-010 aclaración 1 ven la carga el dueño, la organización que la subió y la dueña de los residuos con wastes.create, y el staff', function (string $who) {
    $scenario = wbiqCompletedImport();
    $viewer = match ($who) {
        'dueño' => $scenario['owner'],
        'organización que subió con wastes.create' => Fx::actor(['wastes.create'], $scenario['uploader']->id),
        'Generador con wastes.create' => Fx::actor(['wastes.create'], $scenario['generator']->id),
        'staff' => Fx::staff([]),
    };

    $this->actingAs($viewer)->getJson(WBIQ_URL.'/'.$scenario['import']->uuid)
        ->assertOk()
        ->assertJsonPath('data.uuid', $scenario['import']->uuid);
})->with(['dueño', 'organización que subió con wastes.create', 'Generador con wastes.create', 'staff']);

test('spec 018 FR-010 SC-006 sin wastes.create en cualquiera de las dos organizaciones, o desde una tercera, el mismo 404 que una carga inexistente o un uuid mal formado', function () {
    $scenario = wbiqCompletedImport();
    $third = Fx::actor(['wastes.create'], Organization::factory()->create()->id);
    $hidden = [
        Fx::actor(['wastes.read'], $scenario['uploader']->id),
        Fx::actor(['wastes.read'], $scenario['generator']->id),
        $third,
    ];

    $missing = $this->actingAs($third)->getJson(WBIQ_URL.'/'.Str::uuid())->assertNotFound();
    $malformed = $this->actingAs($third)->getJson(WBIQ_URL.'/no-es-un-uuid')->assertNotFound();

    expect($missing->json('message'))->toBe(WasteBulkImport::NOT_FOUND_MESSAGE)
        ->and($malformed->json('message'))->toBe($missing->json('message'))
        ->and(array_keys($malformed->json()))->toBe(array_keys($missing->json()));

    foreach ($hidden as $viewer) {
        $response = $this->actingAs($viewer)->getJson(WBIQ_URL.'/'.$scenario['import']->uuid)->assertNotFound();

        // Con APP_DEBUG el cuerpo trae la traza; se comparan el mensaje y las claves.
        expect($response->json('message'))->toBe($missing->json('message'))
            ->and(array_keys($response->json()))->toBe(array_keys($missing->json()));
    }
});

// ---- show ----

test('spec 018 FR-006 una carga terminada trae los contadores, los errores ordenados por fila y solo los residuos creados', function () {
    $scenario = wbiqCompletedImport();

    $response = $this->actingAs($scenario['owner'])->getJson(WBIQ_URL.'/'.$scenario['import']->uuid)->assertOk();

    $response->assertJsonPath('data.status', 'COMPLETED')
        ->assertJsonPath('data.acting_organization', ['id' => $scenario['generator']->id, 'legal_name' => 'Generador S.A.S.'])
        ->assertJsonPath('data.original_filename', 'residuos-noviembre.xlsx')
        ->assertJsonPath('data.file_available', true)
        ->assertJsonPath('data.total_rows', 4)
        ->assertJsonPath('data.processed_rows', 4)
        ->assertJsonPath('data.created', 2)
        ->assertJsonPath('data.error_count', 2)
        ->assertJsonPath('data.failed_at_row', null)
        ->assertJsonPath('data.failure_reason', null)
        ->assertJsonPath('data.errors', [
            ['row' => 3, 'message' => "No existe una sede activa 'Sede Z' en esta organización."],
            ['row' => 6, 'message' => 'Fila 6: faltan cantidad.'],
        ]);

    expect(array_keys($response->json('data')))->toContain('uuid', 'created_at', 'started_at', 'finished_at', 'items')
        ->and($response->json('data'))->not->toHaveKey('id')
        ->and($response->json('data.items'))->toBe([
            ['row' => 2, 'waste_id' => $scenario['wastes'][0]->id, 'name' => 'Aceite usado', 'code' => 'RES-0001', 'branch_name' => 'Planta Norte', 'waste_danger_name' => 'Tóxico'],
            ['row' => 4, 'waste_id' => $scenario['wastes'][1]->id, 'name' => 'Lodos', 'code' => 'RES-0002', 'branch_name' => null, 'waste_danger_name' => null],
        ]);
});

test('spec 018 contrato una carga FAILED trae el motivo, la fila y lo creado hasta entonces', function () {
    $owner = Fx::actor(['wastes.create'], Organization::factory()->create()->id);
    $import = WasteBulkImport::factory()->failed()->create([
        'acting_organization_id' => $owner->tenant_organization_id, 'created_by' => $owner->id,
        'failure_reason' => 'La autorización de quien ejecutó la carga cambió', 'failed_at_row' => 202, 'created_count' => 1,
    ]);
    WasteBulkImportItem::factory()->created()->create(['waste_bulk_import_id' => $import->id, 'row_index' => 0, 'excel_row' => 2]);

    $this->actingAs($owner)->getJson(WBIQ_URL.'/'.$import->uuid)
        ->assertOk()
        ->assertJsonPath('data.status', 'FAILED')
        ->assertJsonPath('data.failure_reason', 'La autorización de quien ejecutó la carga cambió')
        ->assertJsonPath('data.failed_at_row', 202)
        ->assertJsonCount(1, 'data.items');
});

test('spec 018 contrato mientras la carga está en cola o procesando, items es null y se leen los contadores', function (string $status) {
    $owner = Fx::actor(['wastes.create'], Organization::factory()->create()->id);
    $import = WasteBulkImport::factory()->create([
        'acting_organization_id' => $owner->tenant_organization_id, 'created_by' => $owner->id, 'status' => $status,
        'total_rows' => $status === 'PROCESSING' ? 10 : null, 'processed_rows' => $status === 'PROCESSING' ? 4 : 0,
    ]);
    WasteBulkImportItem::factory()->created()->create(['waste_bulk_import_id' => $import->id, 'row_index' => 0]);

    $this->actingAs($owner)->getJson(WBIQ_URL.'/'.$import->uuid)
        ->assertOk()
        ->assertJsonPath('data.status', $status)
        ->assertJsonPath('data.items', null)
        ->assertJsonPath('data.processed_rows', $status === 'PROCESSING' ? 4 : 0)
        ->assertJsonPath('data.total_rows', $status === 'PROCESSING' ? 10 : null);
})->with(['QUEUED', 'PROCESSING']);

test('spec 018 R6 file_available es falso cuando el archivo ya se purgó', function () {
    $scenario = wbiqCompletedImport();
    $scenario['import']->forceFill(['stored_path' => null, 'file_purged_at' => now()])->save();

    $this->actingAs($scenario['owner'])->getJson(WBIQ_URL.'/'.$scenario['import']->uuid)->assertJsonPath('data.file_available', false);
});

// ---- index (FR-011) ----

test('spec 018 FR-011 el historial trae solo los últimos 30 días, del más reciente al más antiguo, sin items ni errors', function () {
    $owner = Fx::actor(['wastes.create'], Organization::factory()->create()->id);
    $make = fn (int $daysAgo) => WasteBulkImport::factory()->create([
        'acting_organization_id' => $owner->tenant_organization_id, 'created_by' => $owner->id, 'created_at' => now()->subDays($daysAgo),
    ]);
    $old = $make(31);
    $middle = $make(10);
    $recent = $make(1);

    $response = $this->actingAs($owner)->getJson(WBIQ_URL)->assertOk();

    expect(collect($response->json('data'))->pluck('uuid')->all())->toBe([$recent->uuid, $middle->uuid])
        ->and($response->json('data.0'))->not->toHaveKey('items')
        ->and($response->json('data.0'))->not->toHaveKey('errors')
        ->and($response->json('data.0.acting_organization.id'))->toBe($owner->tenant_organization_id)
        ->and($response->json('meta.total'))->toBe(2)
        ->and($response->json('meta.per_page'))->toBe(20)
        ->and($response->json('meta.current_page'))->toBe(1)
        ->and($response->json('meta.last_page'))->toBe(1);
    expect(collect($response->json('data'))->pluck('uuid'))->not->toContain($old->uuid);
});

test('spec 018 FR-011 aclaración 1 el historial tiene el mismo alcance que view', function () {
    $scenario = wbiqCompletedImport();
    $own = WasteBulkImport::factory()->create(['acting_organization_id' => $scenario['generator']->id]);
    $foreign = WasteBulkImport::factory()->create();
    $uploaderColleague = Fx::actor(['wastes.create'], $scenario['uploader']->id);
    $generatorUser = Fx::actor(['wastes.create'], $scenario['generator']->id);
    $generatorReader = Fx::actor(['wastes.read'], $scenario['generator']->id);

    $uuids = fn (User $viewer) => collect($this->actingAs($viewer)->getJson(WBIQ_URL)->assertOk()->json('data'))->pluck('uuid')->sort()->values()->all();
    $sorted = fn (WasteBulkImport ...$imports) => collect($imports)->pluck('uuid')->sort()->values()->all();

    expect($uuids($scenario['owner']))->toBe($sorted($scenario['import']))
        ->and($uuids($uploaderColleague))->toBe($sorted($scenario['import']))
        ->and($uuids($generatorUser))->toBe($sorted($scenario['import'], $own))
        ->and($uuids($generatorReader))->toBe([])
        ->and($uuids($generatorUser))->not->toContain($foreign->uuid);
});

test('spec 018 FR-011 el staff ve todas y puede filtrar por organización destino', function () {
    $first = WasteBulkImport::factory()->create();
    $second = WasteBulkImport::factory()->create();
    $staff = Fx::staff([]);

    $all = collect($this->actingAs($staff)->getJson(WBIQ_URL)->assertOk()->json('data'))->pluck('uuid');
    $filtered = collect($this->actingAs($staff)->getJson(WBIQ_URL.'?on_behalf_of_organization_id='.$second->acting_organization_id)->assertOk()->json('data'))->pluck('uuid');

    expect($all)->toContain($first->uuid, $second->uuid)
        ->and($filtered->all())->toBe([$second->uuid]);
});

test('spec 018 FR-011 per_page admite como máximo 50', function () {
    $owner = Fx::actor(['wastes.create'], Organization::factory()->create()->id);

    $this->actingAs($owner)->getJson(WBIQ_URL.'?per_page=50')->assertOk()->assertJsonPath('meta.per_page', 50);
    $this->actingAs($owner)->getJson(WBIQ_URL.'?per_page=51')->assertUnprocessable()->assertJsonValidationErrors('per_page');
});
