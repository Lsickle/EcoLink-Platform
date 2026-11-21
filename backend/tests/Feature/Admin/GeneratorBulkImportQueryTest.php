<?php

use App\Models\GeneratorBulkImport;
use App\Models\GeneratorBulkImportItem;
use App\Models\Organization;
use App\Models\User;
use App\Models\UserStatus;
use App\Services\TransportPersonnelUserLink;
use Illuminate\Support\Str;
use Tests\Support\GeneratorBulkImportFixtures as Fx;

// Spec 001 (T027, FR-006, FR-008, FR-009, aclaración 6, research R7;
// contrato `GET /api/admin/generators/bulk-imports[/{uuid}]`): historial y
// resultado de las cargas masivas. Prefijo `gbiq`.

beforeEach(function () {
    UserStatus::query()->firstOrCreate(['code' => 'ACTIVE'], ['name' => 'Activo', 'is_system' => true, 'is_active' => true]);
    UserStatus::query()->firstOrCreate(['code' => 'PENDING_ACTIVATION'], ['name' => 'Pendiente de activación', 'is_system' => true, 'is_active' => true]);
});

const GBIQ_URL = '/api/admin/generators/bulk-imports';

/**
 * Carga terminada de la organización `$acting`, subida por `$owner`, con un
 * Generador creado (fila 2, admin pendiente), uno vinculado (fila 4) y un
 * error de fila (fila 3) más un error de parseo (fila 6).
 *
 * @return array{import: GeneratorBulkImport, owner: User, acting: Organization, admin: User}
 */
function gbiqCompletedImport(?Organization $acting = null, ?User $owner = null): array
{
    $acting ??= Organization::factory()->create(['legal_name' => 'Subgestor Uno S.A.S.']);
    $owner ??= Fx::actor([], $acting->id);
    $generator = Organization::factory()->create();
    $admin = User::factory()->create([
        'tenant_organization_id' => $generator->id,
        'organization_id' => $generator->id,
        'user_status_id' => UserStatus::query()->where('code', 'PENDING_ACTIVATION')->value('id'),
    ]);

    $import = GeneratorBulkImport::factory()->completed()->create([
        'acting_organization_id' => $acting->id,
        'tenant_organization_id' => $acting->id,
        'created_by' => $owner->id,
        'link_as' => 'subgestor',
        'original_filename' => 'clientes-noviembre.xlsx',
        'total_rows' => 5,
        'total_groups' => 3,
        'next_group_index' => 3,
        'processed_rows' => 5,
        'created_count' => 1,
        'linked_existing_count' => 1,
        'error_count' => 2,
        'parse_errors' => [['row' => 6, 'message' => 'Las columnas identificacion, tipo_identificacion, razon_social, nombre_sede son requeridas.']],
    ]);
    GeneratorBulkImportItem::factory()->created()->create([
        'generator_bulk_import_id' => $import->id, 'group_index' => 0, 'first_row' => 2, 'tax_id' => '900111222', 'legal_name' => 'Generador Nuevo S.A.S.',
        'organization_id' => $generator->id, 'branches_created' => 2, 'invited_user_id' => $admin->id,
        'invited_username' => 'generador.nuevo', 'invited_email' => 'contacto@generador.example.com',
    ]);
    GeneratorBulkImportItem::factory()->error()->create([
        'generator_bulk_import_id' => $import->id, 'group_index' => 1, 'first_row' => 3, 'error_message' => 'Fila 3: municipio es obligatorio.',
    ]);
    GeneratorBulkImportItem::factory()->linkedExisting()->create([
        'generator_bulk_import_id' => $import->id, 'group_index' => 2, 'first_row' => 4, 'tax_id' => '800222333', 'legal_name' => '(del archivo)',
    ]);

    return ['import' => $import->fresh(), 'owner' => $owner, 'acting' => $acting, 'admin' => $admin];
}

// ---- FR-008 / aclaración 6: quién la ve ----

test('spec 001 FR-008 aclaración 6 ven la carga el dueño, la organización actora con users.update y el staff', function (string $who) {
    $scenario = gbiqCompletedImport();
    $viewer = match ($who) {
        'dueño' => $scenario['owner'],
        'organización con users.update' => Fx::actor(['users.update'], $scenario['acting']->id),
        'staff' => Fx::actor([], Fx::platformOrganization()->id),
    };

    $this->actingAs($viewer)->getJson(GBIQ_URL.'/'.$scenario['import']->uuid)
        ->assertOk()
        ->assertJsonPath('data.uuid', $scenario['import']->uuid);
})->with(['dueño', 'organización con users.update', 'staff']);

test('spec 001 FR-008 aclaración 6 la misma organización sin users.update y otro tenant reciben el mismo 404 que una carga inexistente', function () {
    $scenario = gbiqCompletedImport();
    $sameOrganization = Fx::actor(['users.read'], $scenario['acting']->id);
    $otherTenant = Fx::actor(['users.update'], Organization::factory()->create()->id);

    $missing = $this->actingAs($otherTenant)->getJson(GBIQ_URL.'/'.Str::uuid())->assertNotFound();
    $malformed = $this->actingAs($otherTenant)->getJson(GBIQ_URL.'/no-es-un-uuid')->assertNotFound();
    $hiddenSame = $this->actingAs($sameOrganization)->getJson(GBIQ_URL.'/'.$scenario['import']->uuid)->assertNotFound();
    $hiddenOther = $this->actingAs($otherTenant)->getJson(GBIQ_URL.'/'.$scenario['import']->uuid)->assertNotFound();

    // Con APP_DEBUG el cuerpo trae la traza; se comparan el mensaje y las claves.
    expect($missing->json('message'))->toBe(GeneratorBulkImport::NOT_FOUND_MESSAGE);
    foreach ([$malformed, $hiddenSame, $hiddenOther] as $hidden) {
        expect($hidden->json('message'))->toBe($missing->json('message'))
            ->and(array_keys($hidden->json()))->toBe(array_keys($missing->json()));
    }
});

test('spec 001 aclaración 6 la corrección de correo usa la misma regla: la organización sin users.update recibe 404 y el dueño sin el permiso, 403', function () {
    $scenario = gbiqCompletedImport();
    $url = GBIQ_URL.'/'.$scenario['import']->uuid.'/items/2/invited-email';
    $sameOrganization = Fx::actor(['users.read'], $scenario['acting']->id);

    $this->actingAs($sameOrganization)->putJson($url, ['email' => 'nuevo@generador.example.com'])
        ->assertNotFound()
        ->assertJsonPath('message', GeneratorBulkImport::NOT_FOUND_MESSAGE);
    $this->actingAs($scenario['owner'])->putJson($url, ['email' => 'nuevo@generador.example.com'])->assertForbidden();
});

// ---- show ----

test('spec 001 FR-006 una carga terminada trae los contadores, los errores ordenados por fila y los ítems', function () {
    $scenario = gbiqCompletedImport();

    $response = $this->actingAs($scenario['owner'])->getJson(GBIQ_URL.'/'.$scenario['import']->uuid)->assertOk();

    $response->assertJsonPath('data.status', 'COMPLETED')
        ->assertJsonPath('data.acting_organization', ['id' => $scenario['acting']->id, 'legal_name' => 'Subgestor Uno S.A.S.'])
        ->assertJsonPath('data.link_as', 'subgestor')
        ->assertJsonPath('data.original_filename', 'clientes-noviembre.xlsx')
        ->assertJsonPath('data.file_available', true)
        ->assertJsonPath('data.total_rows', 5)
        ->assertJsonPath('data.processed_rows', 5)
        ->assertJsonPath('data.created', 1)
        ->assertJsonPath('data.linked_existing', 1)
        ->assertJsonPath('data.error_count', 2)
        ->assertJsonPath('data.failed_at_row', null)
        ->assertJsonPath('data.failure_reason', null)
        ->assertJsonPath('data.errors', [
            ['row' => 3, 'message' => 'Fila 3: municipio es obligatorio.'],
            ['row' => 6, 'message' => 'Las columnas identificacion, tipo_identificacion, razon_social, nombre_sede son requeridas.'],
        ]);

    expect(array_keys($response->json('data')))->toContain('uuid', 'created_at', 'started_at', 'finished_at', 'items')
        ->and($response->json('data'))->not->toHaveKey('id')
        ->and($response->json('data.items'))->toBe([
            [
                'row' => 2, 'outcome' => 'CREATED', 'legal_name' => 'Generador Nuevo S.A.S.', 'tax_id' => '900111222',
                'organization_id' => $scenario['admin']->organization_id, 'branches_created' => 2, 'invited_username' => 'generador.nuevo',
                'invited_email' => TransportPersonnelUserLink::maskEmail('contacto@generador.example.com'),
                'invitation_status' => 'PENDING', 'can_correct_email' => false,
            ],
            [
                'row' => 4, 'outcome' => 'LINKED_EXISTING', 'legal_name' => '(del archivo)', 'tax_id' => '800222333',
                'organization_id' => null, 'branches_created' => 0, 'invited_username' => null, 'invited_email' => null,
            ],
        ]);
    expect($response->getContent())->not->toContain('contacto@generador.example.com')
        ->not->toContain('password');
});

test('spec 001 FR-023 can_correct_email solo con el permiso y mientras el administrador siga pendiente; invitation_status ACCEPTED al activarse', function () {
    $scenario = gbiqCompletedImport();
    $manager = Fx::actor(['users.update'], $scenario['acting']->id);
    $url = GBIQ_URL.'/'.$scenario['import']->uuid;

    $this->actingAs($manager)->getJson($url)->assertJsonPath('data.items.0.can_correct_email', true)->assertJsonPath('data.items.0.invitation_status', 'PENDING');
    $this->actingAs(Fx::actor([], Fx::platformOrganization()->id))->getJson($url)->assertJsonPath('data.items.0.can_correct_email', true);

    $scenario['admin']->forceFill(['user_status_id' => UserStatus::query()->where('code', 'ACTIVE')->value('id')])->save();

    $this->actingAs($manager)->getJson($url)
        ->assertJsonPath('data.items.0.invitation_status', 'ACCEPTED')
        ->assertJsonPath('data.items.0.can_correct_email', false);
});

test('spec 001 contrato mientras la carga está en cola o procesando, items es null y se leen los contadores', function (string $status) {
    $acting = Organization::factory()->create();
    $owner = Fx::actor([], $acting->id);
    $import = GeneratorBulkImport::factory()->create([
        'acting_organization_id' => $acting->id, 'created_by' => $owner->id, 'status' => $status,
        'total_rows' => $status === 'PROCESSING' ? 10 : null, 'processed_rows' => $status === 'PROCESSING' ? 4 : 0,
    ]);

    $this->actingAs($owner)->getJson(GBIQ_URL.'/'.$import->uuid)
        ->assertOk()
        ->assertJsonPath('data.status', $status)
        ->assertJsonPath('data.items', null)
        ->assertJsonPath('data.processed_rows', $status === 'PROCESSING' ? 4 : 0)
        ->assertJsonPath('data.total_rows', $status === 'PROCESSING' ? 10 : null);
})->with(['QUEUED', 'PROCESSING']);

test('spec 001 R3 file_available es falso cuando el archivo ya se purgó', function () {
    $scenario = gbiqCompletedImport();
    $scenario['import']->forceFill(['stored_path' => null, 'file_purged_at' => now()])->save();

    $this->actingAs($scenario['owner'])->getJson(GBIQ_URL.'/'.$scenario['import']->uuid)->assertJsonPath('data.file_available', false);
});

// ---- index (FR-009) ----

test('spec 001 FR-009 el historial trae solo los últimos 30 días, del más reciente al más antiguo, sin items', function () {
    $acting = Organization::factory()->create();
    $owner = Fx::actor([], $acting->id);
    $make = fn (int $daysAgo) => GeneratorBulkImport::factory()->create([
        'acting_organization_id' => $acting->id, 'created_by' => $owner->id, 'created_at' => now()->subDays($daysAgo),
    ]);
    $old = $make(31);
    $middle = $make(10);
    $recent = $make(1);

    $response = $this->actingAs($owner)->getJson(GBIQ_URL)->assertOk();

    expect(collect($response->json('data'))->pluck('uuid')->all())->toBe([$recent->uuid, $middle->uuid])
        ->and($response->json('data.0'))->not->toHaveKey('items')
        ->and($response->json('data.0'))->not->toHaveKey('errors')
        ->and($response->json('meta.total'))->toBe(2)
        ->and($response->json('meta.per_page'))->toBe(20)
        ->and($response->json('meta.current_page'))->toBe(1)
        ->and($response->json('meta.last_page'))->toBe(1);
    expect(collect($response->json('data'))->pluck('uuid'))->not->toContain($old->uuid);
});

test('spec 001 FR-009 aclaración 6 el historial tiene el mismo alcance que view', function () {
    $acting = Organization::factory()->create();
    $owner = Fx::actor([], $acting->id);
    $colleague = Fx::actor([], $acting->id);
    $manager = Fx::actor(['users.update'], $acting->id);
    $mine = GeneratorBulkImport::factory()->create(['acting_organization_id' => $acting->id, 'created_by' => $owner->id]);
    $colleagues = GeneratorBulkImport::factory()->create(['acting_organization_id' => $acting->id, 'created_by' => $colleague->id]);
    $foreign = GeneratorBulkImport::factory()->create();

    $uuids = fn (User $viewer) => collect($this->actingAs($viewer)->getJson(GBIQ_URL)->assertOk()->json('data'))->pluck('uuid')->sort()->values()->all();

    expect($uuids($owner))->toBe([$mine->uuid])
        ->and($uuids($manager))->toBe(collect([$mine->uuid, $colleagues->uuid])->sort()->values()->all())
        ->and($uuids($manager))->not->toContain($foreign->uuid);
});

test('spec 001 FR-009 el staff ve todas y puede filtrar por organización', function () {
    $first = GeneratorBulkImport::factory()->create();
    $second = GeneratorBulkImport::factory()->create();
    $staff = Fx::actor([], Fx::platformOrganization()->id);

    $all = collect($this->actingAs($staff)->getJson(GBIQ_URL)->assertOk()->json('data'))->pluck('uuid');
    $filtered = collect($this->actingAs($staff)->getJson(GBIQ_URL.'?on_behalf_of_organization_id='.$second->acting_organization_id)->assertOk()->json('data'))->pluck('uuid');

    expect($all)->toContain($first->uuid, $second->uuid)
        ->and($filtered->all())->toBe([$second->uuid]);
});

test('spec 001 FR-009 per_page admite como máximo 50', function () {
    $owner = Fx::actor([], Organization::factory()->create()->id);

    $this->actingAs($owner)->getJson(GBIQ_URL.'?per_page=50')->assertOk()->assertJsonPath('meta.per_page', 50);
    $this->actingAs($owner)->getJson(GBIQ_URL.'?per_page=51')->assertUnprocessable()->assertJsonValidationErrors('per_page');
});

test('spec 001 FR-023 invitation_status INACTIVE si el administrador invitado quedó desactivado sin estar pendiente ni activo', function () {
    $scenario = gbiqCompletedImport();
    $manager = Fx::actor(['users.update'], $scenario['acting']->id);
    $inactive = UserStatus::query()->firstOrCreate(['code' => 'INACTIVE'], ['name' => 'Inactivo', 'is_system' => true, 'is_active' => true]);
    $scenario['admin']->forceFill(['user_status_id' => $inactive->id])->save();

    $this->actingAs($manager)->getJson(GBIQ_URL.'/'.$scenario['import']->uuid)
        ->assertJsonPath('data.items.0.invitation_status', 'INACTIVE')
        ->assertJsonPath('data.items.0.can_correct_email', false);
});
