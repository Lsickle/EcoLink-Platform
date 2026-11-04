<?php

use App\Models\BranchType;
use App\Models\BusinessRole;
use App\Models\Branch;
use App\Models\Country;
use App\Models\Department;
use App\Models\Locality;
use App\Models\Municipality;
use App\Models\GeneratorGestorRelationship;
use App\Models\GeneratorSubgestorRelationship;
use App\Models\Organization;
use App\Models\OrganizationBusinessRole;
use App\Models\Permission;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\SecurityLog;
use App\Models\User;
use App\Models\UserRole;
use App\Models\UserStatus;
use App\Notifications\GeneratorRelationshipCreatedNotification;
use App\Services\GeneratorBulkImportService;
use App\Services\GeneratorBulkImportTemplate;
use Database\Seeders\BranchTypeSeeder;
use Database\Seeders\BusinessRoleSeeder;
use Database\Seeders\OrganizationStatusSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

// Carga Masiva de Generadores (CSV) por Subgestor/Gestor -- autoservicio
// confirmado por el usuario, 2026-08-11. Ver docblock de
// GeneratorBulkImportController/GeneratorBulkImportService.
//
// `GeneratorBulkImportService`/`UserProvisioningService::createActiveAdminForOrganization()`
// resuelven varios catálogos por código real (OrganizationStatus 'ACT',
// BusinessRole 'GENERATOR', BranchType 'ADM', UserStatus 'ACTIVE', Role
// 'ADMINISTRADOR') -- se seedan/crean explícitamente aquí, mismo criterio
// liviano que CreateAdminCommandTest (sin correr el seeder pesado completo
// de roles/permisos).
beforeEach(function () {
    $this->seed(OrganizationStatusSeeder::class);
    $this->seed(BusinessRoleSeeder::class);
    $this->seed(BranchTypeSeeder::class);
    UserStatus::query()->firstOrCreate(['code' => 'ACTIVE'], ['name' => 'Activo', 'is_system' => true, 'is_active' => true]);
    Role::query()->firstOrCreate(['code' => 'ADMINISTRADOR'], ['name' => 'Administrador', 'is_system' => true, 'is_active' => true]);

    // Ubicación obligatoria por sede desde 2026-11-02: un catálogo mínimo con
    // un municipio sin localidades (Medellín) y Bogotá con una localidad.
    $colombia = Country::query()->firstOrCreate(['iso_code' => 'CO'], ['name' => 'Colombia', 'is_active' => true]);
    $antioquia = Department::factory()->create(['country_id' => $colombia->id, 'name' => 'ANTIOQUIA']);
    Municipality::factory()->create(['department_id' => $antioquia->id, 'name' => 'MEDELLÍN']);
    Municipality::factory()->create(['department_id' => $antioquia->id, 'name' => 'ENVIGADO']);
    $bogotaDepartment = Department::factory()->create(['country_id' => $colombia->id, 'name' => 'BOGOTÁ D.C.']);
    $bogota = Municipality::factory()->create(['department_id' => $bogotaDepartment->id, 'name' => 'BOGOTA D.C.']);
    Locality::factory()->create(['municipality_id' => $bogota->id, 'name' => 'CHAPINERO']);
});

function gbiActor(array $codes = [], ?int $tenantOrganizationId = null): User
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

function gbiOrganizationWithBusinessRole(string $flag): Organization
{
    $organization = Organization::factory()->create();
    $businessRole = BusinessRole::factory()->create([$flag => true]);

    OrganizationBusinessRole::query()->create([
        'organization_id' => $organization->id,
        'business_role_id' => $businessRole->id,
        'assigned_at' => now(),
        'is_active' => true,
    ]);

    return $organization->fresh();
}

function gbiSubgestorOrganization(): Organization
{
    return gbiOrganizationWithBusinessRole('can_transport_waste');
}

function gbiGeneratorOrganization(string $taxId): Organization
{
    $organization = Organization::factory()->create(['tax_id' => $taxId, 'tax_id_type' => 'NIT']);
    $businessRole = BusinessRole::factory()->create(['can_generate_waste' => true]);

    OrganizationBusinessRole::query()->create([
        'organization_id' => $organization->id,
        'business_role_id' => $businessRole->id,
        'assigned_at' => now(),
        'is_active' => true,
    ]);

    return $organization->fresh();
}

/**
 * La carga lee .xlsx desde 2026-11-02 (decisión del usuario: plantilla Excel
 * con listas desplegables, sin CSV). Los tests siguen describiendo las filas
 * como líneas separadas por comas -- más legible -- y aquí se vuelcan a la
 * hoja de captura de un .xlsx real.
 *
 * @param  array<int, array<int, mixed>>  $extraCells  [fila => [columna => valor]] celdas con tipo propio (números, fechas)
 */
function gbiCsvFile(string $csvContent, string $sheetTitle = GeneratorBulkImportTemplate::CAPTURE_SHEET, array $extraCells = []): UploadedFile
{
    $spreadsheet = new Spreadsheet;
    $sheet = $spreadsheet->getActiveSheet()->setTitle($sheetTitle);

    foreach (array_values(array_filter(explode("\n", $csvContent), fn ($line) => $line !== '')) as $index => $line) {
        foreach (str_getcsv($line, ',', '"', '') as $column => $value) {
            if ($value !== '') {
                $sheet->setCellValueExplicit([$column + 1, $index + 1], $value, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
            }
        }
    }

    foreach ($extraCells as $row => $cells) {
        foreach ($cells as $column => $value) {
            $sheet->setCellValue([$column, $row], $value);
        }
    }

    $path = tempnam(sys_get_temp_dir(), 'gbi').'.xlsx';
    (new Xlsx($spreadsheet))->save($path);

    return new UploadedFile($path, 'generadores.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
}

// Mismos encabezados que la plantilla oficial.
const GBI_CSV_COLUMNS = GeneratorBulkImportTemplate::COLUMNS;

/**
 * Arma una fila a partir de un mapa columna=>valor (columnas omitidas quedan
 * vacías). La ubicación es obligatoria desde 2026-11-02: si el test no la da,
 * va Medellín (Antioquia) con dirección -- pasar `null` la deja vacía.
 */
function gbiCsvRow(array $values): string
{
    $values += ['departamento' => 'ANTIOQUIA', 'municipio' => 'MEDELLÍN', 'direccion_sede' => 'Calle 1 #2-3'];

    return implode(',', array_map(fn ($column) => (string) ($values[$column] ?? ''), GBI_CSV_COLUMNS));
}

function gbiColumn(string $header): int
{
    return array_search($header, GBI_CSV_COLUMNS, true) + 1;
}

// `correo_organizacion` (2026-08-13): obligatorio SOLO para la primera fila
// de un Generador NUEVO -- ver `GeneratorBulkImportService::assertOrganizationEmailProvided()`.
function gbiOneNewGeneratorCsv(string $taxId = '900111222', ?string $organizationEmail = 'contacto@generador-nuevo.example.com'): string
{
    return implode("\n", [
        implode(',', GBI_CSV_COLUMNS),
        gbiCsvRow(['identificacion' => $taxId, 'tipo_identificacion' => 'NIT', 'razon_social' => 'Generador Nuevo S.A.S.', 'correo_organizacion' => $organizationEmail, 'nombre_sede' => 'Sede Principal', 'codigo_sede' => 'SP01', 'direccion_sede' => 'Calle 1 #2-3']),
        gbiCsvRow(['identificacion' => $taxId, 'tipo_identificacion' => 'NIT', 'razon_social' => 'Generador Nuevo S.A.S.', 'nombre_sede' => 'Sede Norte', 'codigo_sede' => 'SN01', 'direccion_sede' => 'Calle 4 #5-6']),
    ]);
}

// ---- Autorización ----

test('store rechaza a un actor cuya organización NO tiene can_transport_waste ni can_treat_waste', function () {
    $actingOrganization = Organization::factory()->create();
    $actor = gbiActor(['generator_subgestor_relationships.create', 'generator_gestor_relationships.create'], $actingOrganization->id);

    $this->actingAs($actor)->postJson('/api/admin/generators/bulk-import', [
        'file' => gbiCsvFile(gbiOneNewGeneratorCsv()),
    ])->assertForbidden();
});

test('store rechaza a un actor sin el permiso correspondiente aunque su organización tenga la capacidad', function () {
    $subgestor = gbiSubgestorOrganization();
    $actor = gbiActor([], $subgestor->id); // sin generator_subgestor_relationships.create

    $this->actingAs($actor)->postJson('/api/admin/generators/bulk-import', [
        'file' => gbiCsvFile(gbiOneNewGeneratorCsv()),
    ])->assertForbidden();
});

// Decisión del usuario (2026-10-12, hallazgo de seguridad): la carga masiva
// está gateada por los mismos `.create` de relaciones comerciales que se le
// retiraron a OPERACIONES -- consecuencia aceptada: OPERACIONES pierde también
// la carga masiva de Generadores.
test('store rechaza (403) a un usuario con SOLO el rol OPERACIONES sembrado, sea su organización Subgestor o Gestor', function (string $capabilityFlag) {
    $this->seed(PermissionSeeder::class);
    $this->seed(RoleSeeder::class);
    $this->seed(RolePermissionSeeder::class);

    $organization = gbiOrganizationWithBusinessRole($capabilityFlag);
    $operaciones = actorWithSeededRoles(['OPERACIONES'], $organization->id);

    $this->actingAs($operaciones)->postJson('/api/admin/generators/bulk-import', [
        'file' => gbiCsvFile(gbiOneNewGeneratorCsv()),
    ])->assertForbidden();

    expect(Organization::query()->where('tax_id', '900111222')->exists())->toBeFalse()
        ->and(GeneratorSubgestorRelationship::query()->count())->toBe(0)
        ->and(GeneratorGestorRelationship::query()->count())->toBe(0);
})->with(['can_transport_waste', 'can_treat_waste']);

test('store (anti-role-smuggling): un tenant admin NO puede indicar on_behalf_of_organization_id -- siempre actúa desde su propio tenant', function () {
    $subgestor = gbiSubgestorOrganization();
    $otherSubgestor = gbiSubgestorOrganization();
    $actor = gbiActor(['generator_subgestor_relationships.create'], $subgestor->id);

    $this->actingAs($actor)->postJson('/api/admin/generators/bulk-import', [
        'on_behalf_of_organization_id' => $otherSubgestor->id,
        'file' => gbiCsvFile(gbiOneNewGeneratorCsv()),
    ])->assertOk();

    expect(GeneratorSubgestorRelationship::query()->where('subgestor_organization_id', $subgestor->id)->exists())->toBeTrue()
        ->and(GeneratorSubgestorRelationship::query()->where('subgestor_organization_id', $otherSubgestor->id)->exists())->toBeFalse();
});

// ---- Creación de Generador nuevo (organización + sedes + usuario) ----

test('crea la organización, sus sedes y un usuario ADMINISTRADOR ACTIVE con credenciales cuando el NIT no existe', function () {
    $subgestor = gbiSubgestorOrganization();
    $actor = gbiActor(['generator_subgestor_relationships.create'], $subgestor->id);

    $response = $this->actingAs($actor)->postJson('/api/admin/generators/bulk-import', [
        'file' => gbiCsvFile(gbiOneNewGeneratorCsv('900111222')),
    ])->assertOk();

    $response->assertJsonPath('created', 1)
        ->assertJsonPath('linked_existing', 0)
        ->assertJsonPath('errors', []);

    $generator = Organization::query()->where('tax_id', '900111222')->firstOrFail();
    expect($generator->legal_name)->toBe('Generador Nuevo S.A.S.')
        ->and($generator->hasCapability('can_generate_waste'))->toBeTrue()
        ->and($generator->branches()->count())->toBe(2);

    $user = $generator->users()->firstOrFail();
    expect($user->status->code)->toBe('ACTIVE')
        ->and($user->roles()->where('code', 'ADMINISTRADOR')->exists())->toBeTrue()
        // Cambio de contraseña obligatorio en el primer login (2026-08-11):
        // el actor que subió el CSV conoce esta contraseña, el Generador
        // debe cambiarla antes de poder usar el resto de la aplicación.
        ->and($user->must_change_password)->toBeTrue();

    $payload = $response->json('generators.0');
    expect($payload['user_created'])->toBeTrue()
        ->and($payload['username'])->toBe($user->username)
        ->and($payload['temporary_password'])->not->toBeEmpty();

    expect(GeneratorSubgestorRelationship::query()
        ->where('generator_organization_id', $generator->id)
        ->where('subgestor_organization_id', $subgestor->id)
        ->where('is_active', true)
        ->exists())->toBeTrue();
});

test('el usuario creado puede loguearse de verdad con el username y la contraseña temporal devueltos', function () {
    $subgestor = gbiSubgestorOrganization();
    $actor = gbiActor([], $subgestor->id);

    $file = gbiCsvFile(gbiOneNewGeneratorCsv('900111222'));

    $result = (new GeneratorBulkImportService)->import($file, $subgestor, $actor, null);
    $payload = $result['generators'][0];

    // EnsureFrontendRequestsAreStateful solo activa la sesión (necesaria
    // para el login web -- ver AuthController::login()) si detecta un
    // Referer/Origin en SANCTUM_STATEFUL_DOMAINS -- mismo criterio que
    // AuthTest.php > 'web login (sin device_name) autentica por sesión'.
    $this->withHeaders(['Referer' => 'http://localhost:3000'])
        ->postJson('/api/login', [
            'login' => $payload['username'],
            'password' => $payload['temporary_password'],
        ])->assertOk()->assertJsonPath('user.username', $payload['username']);
});

test('la contraseña temporal nunca se persiste en claro (password_hash queda hasheado)', function () {
    $subgestor = gbiSubgestorOrganization();
    $actor = gbiActor(['generator_subgestor_relationships.create'], $subgestor->id);

    $response = $this->actingAs($actor)->postJson('/api/admin/generators/bulk-import', [
        'file' => gbiCsvFile(gbiOneNewGeneratorCsv('900111222')),
    ])->assertOk();

    $payload = $response->json('generators.0');
    $generator = Organization::query()->where('tax_id', '900111222')->firstOrFail();
    $user = $generator->users()->firstOrFail();

    expect($user->getRawOriginal('password_hash'))->not->toBe($payload['temporary_password'])
        ->and(Hash::check($payload['temporary_password'], $user->getRawOriginal('password_hash')))->toBeTrue();
});

// ---- Deduplicación ----

// La plantilla marca los obligatorios con un `*` en el encabezado (decisión
// del usuario, 2026-11-03): la carga debe reconocer la columna igual.
test('reconoce los encabezados marcados como obligatorios con asterisco', function () {
    $subgestor = gbiSubgestorOrganization();
    $actor = gbiActor(['generator_subgestor_relationships.create'], $subgestor->id);

    $lines = explode("\n", gbiOneNewGeneratorCsv('900111222'));
    $lines[0] = implode(',', array_map(
        fn ($column) => in_array($column, GeneratorBulkImportTemplate::REQUIRED_COLUMNS, true) ? "{$column} *" : $column,
        GBI_CSV_COLUMNS,
    ));

    $this->actingAs($actor)->postJson('/api/admin/generators/bulk-import', [
        'file' => gbiCsvFile(implode("\n", $lines)),
    ])->assertOk()
        ->assertJsonPath('created', 1)
        ->assertJsonPath('errors', []);

    expect(Organization::query()->where('tax_id', '900111222')->firstOrFail()->branches()->count())->toBe(2);
});

test('si el NIT YA existe como Generador, NO se tocan sus datos/sedes -- solo se crea el vínculo', function () {
    $subgestor = gbiSubgestorOrganization();
    $actor = gbiActor(['generator_subgestor_relationships.create'], $subgestor->id);
    $existingGenerator = gbiGeneratorOrganization('900111222');
    $originalLegalName = $existingGenerator->legal_name;

    $response = $this->actingAs($actor)->postJson('/api/admin/generators/bulk-import', [
        'file' => gbiCsvFile(gbiOneNewGeneratorCsv('900111222')),
    ])->assertOk();

    $response->assertJsonPath('created', 0)->assertJsonPath('linked_existing', 1);

    $existingGenerator->refresh();
    expect($existingGenerator->legal_name)->toBe($originalLegalName) // NO se sobrescribió con "Generador Nuevo S.A.S."
        ->and($existingGenerator->branches()->count())->toBe(0); // NO se crearon sedes del CSV

    expect(GeneratorSubgestorRelationship::query()
        ->where('generator_organization_id', $existingGenerator->id)
        ->where('subgestor_organization_id', $subgestor->id)
        ->where('is_active', true)
        ->exists())->toBeTrue();
});

test('un NIT existente que YA tiene un usuario no recibe un usuario duplicado', function () {
    $subgestor = gbiSubgestorOrganization();
    $actor = gbiActor(['generator_subgestor_relationships.create'], $subgestor->id);
    $existingGenerator = gbiGeneratorOrganization('900111222');
    User::factory()->create(['tenant_organization_id' => $existingGenerator->id, 'organization_id' => $existingGenerator->id]);

    $response = $this->actingAs($actor)->postJson('/api/admin/generators/bulk-import', [
        'file' => gbiCsvFile(gbiOneNewGeneratorCsv('900111222')),
    ])->assertOk();

    expect($response->json('generators.0.user_created'))->toBeFalse()
        ->and($existingGenerator->users()->count())->toBe(1);
});

test('hallazgo Crítico corregido (especialista-seguridad, 2026-08-11): un NIT existente SIN ningún usuario NUNCA recibe uno nuevo por esta vía -- evita que cualquier Subgestor/Gestor tome el primer acceso de un Generador ajeno', function () {
    $subgestor = gbiSubgestorOrganization();
    $actor = gbiActor(['generator_subgestor_relationships.create'], $subgestor->id);
    $existingGenerator = gbiGeneratorOrganization('900111222');

    $response = $this->actingAs($actor)->postJson('/api/admin/generators/bulk-import', [
        'file' => gbiCsvFile(gbiOneNewGeneratorCsv('900111222')),
    ])->assertOk();

    expect($response->json('generators.0.user_created'))->toBeFalse()
        ->and($response->json('generators.0.username'))->toBeNull()
        ->and($response->json('generators.0.temporary_password'))->toBeNull()
        ->and($existingGenerator->users()->count())->toBe(0);
});

test('un NIT existente que NO es de tipo Generador se reporta como error de fila, sin vincularse', function () {
    $subgestor = gbiSubgestorOrganization();
    $actor = gbiActor(['generator_subgestor_relationships.create'], $subgestor->id);
    $nonGenerator = Organization::factory()->create(['tax_id' => '900111222', 'tax_id_type' => 'NIT']);

    $response = $this->actingAs($actor)->postJson('/api/admin/generators/bulk-import', [
        'file' => gbiCsvFile(gbiOneNewGeneratorCsv('900111222')),
    ])->assertOk();

    $response->assertJsonPath('created', 0)->assertJsonPath('linked_existing', 0);
    expect($response->json('errors'))->toHaveCount(1);
    expect(GeneratorSubgestorRelationship::query()->where('generator_organization_id', $nonGenerator->id)->exists())->toBeFalse();
});

test('recargar el mismo CSV es idempotente -- no falla, no duplica organización/usuario/vínculo', function () {
    $subgestor = gbiSubgestorOrganization();
    $actor = gbiActor(['generator_subgestor_relationships.create'], $subgestor->id);
    $csv = gbiOneNewGeneratorCsv('900111222');

    $this->actingAs($actor)->postJson('/api/admin/generators/bulk-import', ['file' => gbiCsvFile($csv)])->assertOk();
    $second = $this->actingAs($actor)->postJson('/api/admin/generators/bulk-import', ['file' => gbiCsvFile($csv)])->assertOk();

    $second->assertJsonPath('created', 0)->assertJsonPath('linked_existing', 1)->assertJsonPath('errors', []);

    $generator = Organization::query()->where('tax_id', '900111222')->firstOrFail();
    expect($generator->users()->count())->toBe(1)
        ->and(GeneratorSubgestorRelationship::query()->where('generator_organization_id', $generator->id)->count())->toBe(1);
});

// ---- Filas inválidas no bloquean el resto del archivo ----

test('una fila con columnas faltantes se reporta como error sin bloquear los demás Generadores del archivo', function () {
    $subgestor = gbiSubgestorOrganization();
    $actor = gbiActor(['generator_subgestor_relationships.create'], $subgestor->id);

    $csv = implode("\n", [
        implode(',', GBI_CSV_COLUMNS),
        gbiCsvRow(['tipo_identificacion' => 'NIT', 'razon_social' => 'Sin NIT', 'nombre_sede' => 'Sede']), // fila inválida (identificacion vacía)
        gbiCsvRow(['identificacion' => '900333444', 'tipo_identificacion' => 'NIT', 'razon_social' => 'Generador Válido S.A.S.', 'correo_organizacion' => 'contacto@generador-valido.example.com', 'nombre_sede' => 'Sede Única']),
    ]);

    $response = $this->actingAs($actor)->postJson('/api/admin/generators/bulk-import', [
        'file' => gbiCsvFile($csv),
    ])->assertOk();

    $response->assertJsonPath('created', 1);
    expect($response->json('errors'))->toHaveCount(1);
    expect(Organization::query()->where('tax_id', '900333444')->exists())->toBeTrue();
});

// ---- correo_organizacion obligatorio SOLO para Generador NUEVO (2026-08-13) ----

test('una fila de Generador NUEVO sin correo_organizacion se reporta como error de esa fila, sin bloquear otros Generadores del archivo', function () {
    $subgestor = gbiSubgestorOrganization();
    $actor = gbiActor(['generator_subgestor_relationships.create'], $subgestor->id);

    $csv = implode("\n", [
        implode(',', GBI_CSV_COLUMNS),
        gbiCsvRow(['identificacion' => '900333555', 'tipo_identificacion' => 'NIT', 'razon_social' => 'Sin Correo S.A.S.', 'nombre_sede' => 'Sede']), // sin correo_organizacion
        gbiCsvRow(['identificacion' => '900333444', 'tipo_identificacion' => 'NIT', 'razon_social' => 'Generador Válido S.A.S.', 'correo_organizacion' => 'contacto@generador-valido.example.com', 'nombre_sede' => 'Sede Única']),
    ]);

    $response = $this->actingAs($actor)->postJson('/api/admin/generators/bulk-import', [
        'file' => gbiCsvFile($csv),
    ])->assertOk();

    $response->assertJsonPath('created', 1);
    expect($response->json('errors'))->toHaveCount(1);
    expect(Organization::query()->where('tax_id', '900333555')->exists())->toBeFalse();
    expect(Organization::query()->where('tax_id', '900333444')->exists())->toBeTrue();
});

test('una fila de Generador YA EXISTENTE (dedup) sigue sin exigir correo_organizacion', function () {
    $subgestor = gbiSubgestorOrganization();
    $actor = gbiActor(['generator_subgestor_relationships.create'], $subgestor->id);
    gbiGeneratorOrganization('900111222');

    $csv = implode("\n", [
        implode(',', GBI_CSV_COLUMNS),
        gbiCsvRow(['identificacion' => '900111222', 'tipo_identificacion' => 'NIT', 'razon_social' => 'Generador Nuevo S.A.S.', 'nombre_sede' => 'Sede Principal']), // sin correo_organizacion -- dedupe, no debería exigirlo
    ]);

    $response = $this->actingAs($actor)->postJson('/api/admin/generators/bulk-import', [
        'file' => gbiCsvFile($csv),
    ])->assertOk();

    $response->assertJsonPath('created', 0)->assertJsonPath('linked_existing', 1)->assertJsonPath('errors', []);
});

// ---- Respaldo del aviso de vínculo cuando el admin autoprovisionado tiene correo placeholder (2026-08-13) ----

test('Generador nuevo por Carga Masiva: el aviso de vínculo cae en Organization.email, NO en el admin con correo placeholder', function () {
    Notification::fake();

    // El admin autoprovisionado (`UserProvisioningService::createActiveAdminForOrganization()`)
    // recibe el rol REAL 'ADMINISTRADOR' -- se le agrega el permiso de
    // lectura directamente a ESE rol (no a uno ad hoc de `gbiActor()`) para
    // que `User::activeUsersInOrganizationWithPermission()` lo resuelva
    // como destinatario, igual que en producción (`RolePermissionSeeder`).
    $administrador = Role::query()->where('code', 'ADMINISTRADOR')->firstOrFail();
    $permission = Permission::query()->firstOrCreate(['code' => 'generator_subgestor_relationships.read'], [
        'name' => 'generator_subgestor_relationships.read', 'module' => 'generator_subgestor_relationships', 'action' => 'read',
        'scope' => 'tenant', 'is_system' => true, 'is_active' => true,
    ]);
    RolePermission::query()->create(['role_id' => $administrador->id, 'permission_id' => $permission->id, 'is_active' => true]);

    $subgestor = gbiSubgestorOrganization();
    $actor = gbiActor(['generator_subgestor_relationships.create'], $subgestor->id);

    $this->actingAs($actor)->postJson('/api/admin/generators/bulk-import', [
        'file' => gbiCsvFile(gbiOneNewGeneratorCsv('900111222', 'contacto@generador-nuevo.example.com')),
    ])->assertOk();

    $generator = Organization::query()->where('tax_id', '900111222')->firstOrFail();
    $adminUser = $generator->users()->firstOrFail();
    expect($adminUser->email)->toEndWith('@sin-correo.invalid');

    Notification::assertNotSentTo($adminUser, GeneratorRelationshipCreatedNotification::class);
    Notification::assertSentOnDemand(
        GeneratorRelationshipCreatedNotification::class,
        fn ($notification, $channels, $notifiable) => $notifiable->routes['mail'] === 'contacto@generador-nuevo.example.com'
    );
});

// ---- Gestor directo (sin Subgestor de por medio) ----

test('cuando la organización actora es Gestor, se crea generator_gestor_relationships en vez de generator_subgestor_relationships', function () {
    $gestor = gbiOrganizationWithBusinessRole('can_treat_waste');
    $actor = gbiActor(['generator_gestor_relationships.create'], $gestor->id);

    $this->actingAs($actor)->postJson('/api/admin/generators/bulk-import', [
        'file' => gbiCsvFile(gbiOneNewGeneratorCsv('900555666')),
    ])->assertOk();

    $generator = Organization::query()->where('tax_id', '900555666')->firstOrFail();
    expect(GeneratorGestorRelationship::query()->where('generator_organization_id', $generator->id)->where('gestor_organization_id', $gestor->id)->exists())->toBeTrue()
        ->and(GeneratorSubgestorRelationship::query()->where('generator_organization_id', $generator->id)->exists())->toBeFalse();
});

// ---- Rate limiting (especialista-seguridad, 2026-08-11) ----

test('el rate limiter de carga masiva (5/hora por actor) responde 429 al superarse', function () {
    $subgestor = gbiSubgestorOrganization();
    $actor = gbiActor(['generator_subgestor_relationships.create'], $subgestor->id);

    foreach (range(1, 5) as $attempt) {
        $this->actingAs($actor)->postJson('/api/admin/generators/bulk-import', [
            'file' => gbiCsvFile(gbiOneNewGeneratorCsv("90000000{$attempt}")),
        ])->assertOk();
    }

    $this->actingAs($actor)->postJson('/api/admin/generators/bulk-import', [
        'file' => gbiCsvFile(gbiOneNewGeneratorCsv('900999999')),
    ])->assertStatus(429);
});

// ---- Trazabilidad por registro ----
// Pedido del usuario (2026-08-14): la carga masiva registraba UN solo evento
// agregado con los totales, así que la organización, las sedes y el usuario
// creados quedaban sin historia propia -- sus pestañas "Actividad" salían
// vacías, sin quién ni cuándo.

test('cada organización, sede y usuario creados por carga masiva queda con su propio evento', function () {
    $subgestor = gbiSubgestorOrganization();
    $actor = gbiActor(['generator_subgestor_relationships.create'], $subgestor->id);

    $this->actingAs($actor)->postJson('/api/admin/generators/bulk-import', [
        'file' => gbiCsvFile(gbiOneNewGeneratorCsv('900111222')),
    ])->assertOk()->assertJsonPath('created', 1);

    $generator = Organization::query()->where('tax_id', '900111222')->firstOrFail();

    // Cada evento usa la MISMA clave de metadata por la que filtra el
    // `activity()` de su módulo -- si no, no aparecería en la pestaña.
    $organizationLog = SecurityLog::query()
        ->where('event_type', 'ORGANIZATION_CREATED')
        ->where('metadata->organization_id', $generator->id)
        ->first();
    expect($organizationLog)->not->toBeNull()
        ->and($organizationLog->user_id)->toBe($actor->id)
        ->and($organizationLog->metadata['source'])->toBe('BULK_IMPORT');

    // El CSV de prueba trae 2 sedes.
    foreach ($generator->branches as $branch) {
        expect(SecurityLog::query()
            ->where('event_type', 'BRANCH_CREATED')
            ->where('metadata->branch_id', $branch->id)
            ->exists())->toBeTrue();
    }

    $user = $generator->users()->firstOrFail();
    expect(SecurityLog::query()
        ->where('event_type', 'USER_CREATED_BY_ADMIN')
        ->where('metadata->user_id', $user->id)
        ->exists())->toBeTrue();

    // El evento agregado del lote se conserva, no se reemplaza.
    expect(SecurityLog::query()->where('event_type', 'GENERATOR_BULK_IMPORT_EXECUTED')->exists())->toBeTrue();
});

test('un Generador YA EXISTENTE no genera un evento de creación de organización', function () {
    $subgestor = gbiSubgestorOrganization();
    $actor = gbiActor(['generator_subgestor_relationships.create'], $subgestor->id);
    // Helper del propio archivo: crea la organización YA con el rol GENERATOR,
    // que es lo que la deduplicación busca.
    $existing = gbiGeneratorOrganization('900111222');

    $this->actingAs($actor)->postJson('/api/admin/generators/bulk-import', [
        'file' => gbiCsvFile(gbiOneNewGeneratorCsv('900111222')),
    ])->assertOk()->assertJsonPath('linked_existing', 1);

    expect(SecurityLog::query()
        ->where('event_type', 'ORGANIZATION_CREATED')
        ->where('metadata->organization_id', $existing->id)
        ->exists())->toBeFalse();
});

// ---- Formato .xlsx y ubicación obligatoria (decisión del usuario, 2026-11-02) ----

function gbiImportAsSubgestor($test, UploadedFile $file)
{
    $subgestor = gbiSubgestorOrganization();
    $actor = gbiActor(['generator_subgestor_relationships.create'], $subgestor->id);

    return $test->actingAs($actor)->post('/api/admin/generators/bulk-import', ['file' => $file], ['Accept' => 'application/json']);
}

function gbiNewGeneratorRow(array $values = []): string
{
    return gbiCsvRow($values + [
        'identificacion' => '900555666', 'tipo_identificacion' => 'NIT', 'razon_social' => 'Generador Ubicado S.A.S.',
        'correo_organizacion' => 'contacto@ubicado.example.com', 'nombre_sede' => 'Sede Principal',
    ]);
}

test('rechaza un archivo CSV: solo se acepta la plantilla Excel', function () {
    $csv = UploadedFile::fake()->createWithContent('generadores.csv', implode(',', GBI_CSV_COLUMNS)."\n".gbiNewGeneratorRow());

    gbiImportAsSubgestor($this, $csv)->assertUnprocessable()
        ->assertJsonValidationErrors(['file' => 'El archivo no es un Excel (.xlsx) válido. Descarga la plantilla y vuelve a intentarlo.']);
});

test('rechaza un Excel sin la hoja Generadores', function () {
    $file = gbiCsvFile(implode(',', GBI_CSV_COLUMNS)."\n".gbiNewGeneratorRow(), 'Hoja1');

    gbiImportAsSubgestor($this, $file)->assertUnprocessable()->assertJsonValidationErrors('file');
});

test('crea la sede con país, departamento, municipio y dirección resueltos desde el Excel', function () {
    $response = gbiImportAsSubgestor($this, gbiCsvFile(implode(',', GBI_CSV_COLUMNS)."\n".gbiNewGeneratorRow()))->assertOk();

    expect($response->json('created'))->toBe(1);
    $branch = Branch::query()->where('name', 'Sede Principal')->latest('id')->firstOrFail();
    $medellin = Municipality::query()->where('name', 'MEDELLÍN')->firstOrFail();
    expect($branch->municipality_id)->toBe($medellin->id)
        ->and($branch->department_id)->toBe($medellin->department_id)
        ->and($branch->country_id)->toBe(Country::query()->where('iso_code', 'CO')->value('id'))
        ->and($branch->locality_id)->toBeNull()
        ->and($branch->address)->toBe('Calle 1 #2-3');
});

test('compara departamento y municipio sin importar mayúsculas ni tildes', function () {
    $file = gbiCsvFile(implode(',', GBI_CSV_COLUMNS)."\n".gbiNewGeneratorRow(['departamento' => 'antioquia', 'municipio' => 'Medellin']));

    expect(gbiImportAsSubgestor($this, $file)->assertOk()->json('created'))->toBe(1);
});

test('exige departamento, municipio y dirección en cada sede de un Generador nuevo', function (string $column) {
    $file = gbiCsvFile(implode(',', GBI_CSV_COLUMNS)."\n".gbiNewGeneratorRow([$column => null]));

    $response = gbiImportAsSubgestor($this, $file)->assertOk();

    expect($response->json('created'))->toBe(0)
        ->and($response->json('errors.0.row'))->toBe(2)
        ->and($response->json('errors.0.message'))->toContain($column);
    expect(Organization::query()->where('tax_id', '900555666')->exists())->toBeFalse();
})->with(['departamento', 'municipio', 'direccion_sede']);

test('rechaza un municipio que no pertenece al departamento', function () {
    $file = gbiCsvFile(implode(',', GBI_CSV_COLUMNS)."\n".gbiNewGeneratorRow(['departamento' => 'BOGOTÁ D.C.', 'municipio' => 'MEDELLÍN']));

    $response = gbiImportAsSubgestor($this, $file)->assertOk();

    expect($response->json('created'))->toBe(0)
        ->and($response->json('errors.0.message'))->toContain('MEDELLÍN', 'BOGOTÁ D.C.');
});

test('en Bogotá la localidad es obligatoria y se guarda', function () {
    $withoutLocality = gbiCsvFile(implode(',', GBI_CSV_COLUMNS)."\n".gbiNewGeneratorRow(['departamento' => 'BOGOTÁ D.C.', 'municipio' => 'BOGOTA D.C.']));
    $response = gbiImportAsSubgestor($this, $withoutLocality)->assertOk();
    expect($response->json('created'))->toBe(0)
        ->and($response->json('errors.0.message'))->toContain('localidad');

    $withLocality = gbiCsvFile(implode(',', GBI_CSV_COLUMNS)."\n".gbiNewGeneratorRow([
        'departamento' => 'BOGOTÁ D.C.', 'municipio' => 'BOGOTA D.C.', 'localidad' => 'Chapinero',
    ]));
    expect(gbiImportAsSubgestor($this, $withLocality)->assertOk()->json('created'))->toBe(1);
    expect(Branch::query()->latest('id')->first()->locality_id)->toBe(Locality::query()->where('name', 'CHAPINERO')->value('id'));
});

test('una sede inválida hace fallar a su Generador completo, sin dejar sedes a medias', function () {
    $file = gbiCsvFile(implode(',', GBI_CSV_COLUMNS)."\n".implode("\n", [
        gbiNewGeneratorRow(),
        gbiNewGeneratorRow(['nombre_sede' => 'Sede Sin Municipio', 'municipio' => null]),
    ]));

    $response = gbiImportAsSubgestor($this, $file)->assertOk();

    expect($response->json('errors.0.message'))->toContain('Fila 3')
        ->and(Organization::query()->where('tax_id', '900555666')->exists())->toBeFalse();
});

test('lee como texto una identificación que Excel guardó como número', function () {
    $file = gbiCsvFile(
        implode(',', GBI_CSV_COLUMNS)."\n".gbiNewGeneratorRow(['identificacion' => null]),
        GeneratorBulkImportTemplate::CAPTURE_SHEET,
        [2 => [gbiColumn('identificacion') => 900777888]],
    );

    expect(gbiImportAsSubgestor($this, $file)->assertOk()->json('created'))->toBe(1);
    expect(Organization::query()->where('tax_id', '900777888')->exists())->toBeTrue();
});

test('ignora las filas vacías que Excel deja al borrar contenido', function () {
    $file = gbiCsvFile(implode(',', GBI_CSV_COLUMNS)."\n".gbiNewGeneratorRow(), GeneratorBulkImportTemplate::CAPTURE_SHEET, [
        5 => [gbiColumn('razon_social') => ''],
    ]);

    $response = gbiImportAsSubgestor($this, $file)->assertOk();

    expect($response->json('created'))->toBe(1)->and($response->json('errors'))->toBe([]);
});

// Licencia ambiental fuera de la carga (decisión del usuario, 2026-11-02): no
// es un dato que diligencie un Generador, y el formulario de organizaciones
// tampoco la pide. Un archivo armado con la plantilla vieja no la cuela.
test('ignora licencia ambiental y su vencimiento aunque el archivo traiga esas columnas', function () {
    $columns = [...GBI_CSV_COLUMNS, 'licencia_ambiental', 'fecha_vencimiento_licencia'];
    $file = gbiCsvFile(implode(',', $columns)."\n".gbiNewGeneratorRow().',LIC-123,2027-12-31');

    expect(gbiImportAsSubgestor($this, $file)->assertOk()->json('created'))->toBe(1);
    $branch = Branch::query()->where('name', 'Sede Principal')->latest('id')->firstOrFail();
    expect($branch->environmental_license)->toBeNull()
        ->and($branch->license_expiration_date)->toBeNull();
});

// ---- Revisión de seguridad (especialista-seguridad, 2026-11-03) ----

test('hallazgo #3: solo se leen las columnas de la plantilla, aunque el archivo tenga una celda en la última columna de Excel', function () {
    $file = gbiCsvFile(implode(',', GBI_CSV_COLUMNS)."\n".gbiNewGeneratorRow(), GeneratorBulkImportTemplate::CAPTURE_SHEET, [
        3 => [16384 => 'XFD'],
    ]);

    $readCaptureSheet = new ReflectionMethod(GeneratorBulkImportService::class, 'readCaptureSheet');
    $rows = $readCaptureSheet->invoke(new GeneratorBulkImportService, $file->getRealPath());

    foreach ($rows as $row) {
        expect(count($row))->toBeLessThanOrEqual(count(GBI_CSV_COLUMNS));
    }
});

test('una fórmula se lee como su texto, nunca se calcula', function () {
    $file = gbiCsvFile(
        implode(',', GBI_CSV_COLUMNS)."\n".gbiNewGeneratorRow(['identificacion' => null]),
        GeneratorBulkImportTemplate::CAPTURE_SHEET,
        [2 => [gbiColumn('identificacion') => '=900555000+666']],
    );

    gbiImportAsSubgestor($this, $file)->assertOk();

    expect(Organization::query()->where('tax_id', '900555666')->exists())->toBeFalse();
});

test('hallazgo #4: el archivo admite como máximo 1000 filas de datos', function () {
    // Filas incompletas: cuentan para el tope sin crear nada (más rápido).
    $rows = array_fill(0, 1001, gbiCsvRow(['identificacion' => '900000001']));
    $file = gbiCsvFile(implode(',', GBI_CSV_COLUMNS)."\n".implode("\n", $rows));

    $errors = gbiImportAsSubgestor($this, $file)->assertOk()->json('errors');

    expect(collect($errors)->pluck('message'))->toContain('Se alcanzó el máximo de 1000 filas por archivo; el resto no se procesó.');
});

test('rechaza un archivo comprimido que se infla por encima del tope (zip bomb)', function () {
    $file = gbiCsvFile(implode(',', GBI_CSV_COLUMNS)."\n".gbiNewGeneratorRow());
    $zip = new ZipArchive;
    $zip->open($file->getRealPath());
    $zip->addFromString('xl/media/relleno.bin', str_repeat("\0", 51 * 1024 * 1024));
    $zip->close();

    gbiImportAsSubgestor($this, $file)->assertUnprocessable()->assertJsonValidationErrors('file');
    expect(Organization::query()->where('tax_id', '900555666')->exists())->toBeFalse();
});

test('hallazgo #4: si no se puede registrar la auditoría de un Generador, ese Generador no se crea', function () {
    SecurityLog::creating(function (SecurityLog $log) {
        if ($log->event_type === 'ORGANIZATION_CREATED') {
            throw new RuntimeException('auditoría caída');
        }
    });

    $response = gbiImportAsSubgestor($this, gbiCsvFile(implode(',', GBI_CSV_COLUMNS)."\n".gbiNewGeneratorRow()))->assertOk();

    expect($response->json('created'))->toBe(0)
        ->and($response->json('errors'))->toHaveCount(1)
        ->and(Organization::query()->where('tax_id', '900555666')->exists())->toBeFalse();
});

test('hallazgo #5: cada vínculo creado por la carga deja su propio evento, y el lote registra el archivo de origen', function () {
    $subgestor = gbiSubgestorOrganization();
    $actor = gbiActor(['generator_subgestor_relationships.create'], $subgestor->id);
    $existing = gbiGeneratorOrganization('900111222');
    $file = gbiCsvFile(gbiOneNewGeneratorCsv('900111222'));
    $sha256 = hash_file('sha256', $file->getRealPath());

    $this->actingAs($actor)->postJson('/api/admin/generators/bulk-import', ['file' => $file])->assertOk();

    $linkLog = SecurityLog::query()
        ->where('event_type', 'GENERATOR_SUBGESTOR_RELATIONSHIP_CREATED')
        ->where('metadata->generator_organization_id', $existing->id)
        ->first();
    expect($linkLog)->not->toBeNull()
        ->and($linkLog->metadata['subgestor_organization_id'])->toBe($subgestor->id)
        ->and($linkLog->metadata['source'])->toBe('BULK_IMPORT');

    $batchLog = SecurityLog::query()->where('event_type', 'GENERATOR_BULK_IMPORT_EXECUTED')->firstOrFail();
    expect($batchLog->metadata['file_sha256'])->toBe($sha256)
        ->and($batchLog->metadata['file_name'])->toBe('generadores.xlsx');

    // Recargar el archivo no crea un vínculo nuevo: no hay un segundo evento.
    $this->actingAs($actor)->postJson('/api/admin/generators/bulk-import', ['file' => gbiCsvFile(gbiOneNewGeneratorCsv('900111222'))])->assertOk();
    expect(SecurityLog::query()->where('event_type', 'GENERATOR_SUBGESTOR_RELATIONSHIP_CREATED')->count())->toBe(1);
});

test('hallazgo #1: para un Generador que ya existía, la respuesta solo repite lo que vino en el archivo', function () {
    $subgestor = gbiSubgestorOrganization();
    $actor = gbiActor(['generator_subgestor_relationships.create'], $subgestor->id);
    gbiGeneratorOrganization('900111222')->update(['legal_name' => 'Razón Social Registrada S.A.']);

    $response = $this->actingAs($actor)->postJson('/api/admin/generators/bulk-import', [
        'file' => gbiCsvFile(gbiOneNewGeneratorCsv('900111222')),
    ])->assertOk();

    expect($response->json('generators.0.was_existing'))->toBeTrue()
        ->and($response->json('generators.0.organization_id'))->toBeNull()
        ->and($response->json('generators.0.legal_name'))->toBe('Generador Nuevo S.A.S.')
        ->and($response->json('generators.0.tax_id'))->toBe('900111222');
    expect($response->getContent())->not->toContain('Registrada');
});

test('hallazgo #2: un NIT de una organización que no es Generador da el mismo error que un NIT nuevo con la misma fila inválida', function (array $invalidValues) {
    $subgestor = gbiSubgestorOrganization();
    $actor = gbiActor(['generator_subgestor_relationships.create'], $subgestor->id);
    Organization::factory()->create(['tax_id' => '900111222', 'tax_id_type' => 'NIT']);

    $import = fn (string $taxId) => $this->actingAs($actor)->postJson('/api/admin/generators/bulk-import', [
        'file' => gbiCsvFile(implode(',', GBI_CSV_COLUMNS)."\n".gbiNewGeneratorRow(['identificacion' => $taxId] + $invalidValues)),
    ])->assertOk()->json('errors');

    expect($import('900111222'))->toBe($import('900333444'));
})->with([
    'sin correo' => [['correo_organizacion' => null]],
    'municipio inexistente' => [['municipio' => 'GOTHAM']],
]);

test('hallazgo #2: el nombre de usuario ocupado da el mismo error para un NIT de otra organización que para uno nuevo', function () {
    $subgestor = gbiSubgestorOrganization();
    $actor = gbiActor(['generator_subgestor_relationships.create'], $subgestor->id);
    Organization::factory()->create(['tax_id' => '900111222', 'tax_id_type' => 'NIT']);
    User::factory()->create(['username' => 'usuario.tomado']);

    $import = fn (string $taxId) => $this->actingAs($actor)->postJson('/api/admin/generators/bulk-import', [
        'file' => gbiCsvFile(implode(',', GBI_CSV_COLUMNS)."\n".gbiNewGeneratorRow(['identificacion' => $taxId, 'nombre_usuario' => 'usuario.tomado'])),
    ])->assertOk()->json('errors');

    expect($import('900111222'))->toBe($import('900333444'));
});

test('hallazgo #8: la organización que ejecuta la carga no puede vincularse a sí misma como Generador', function () {
    $subgestor = gbiSubgestorOrganization();
    $subgestor->update(['tax_id' => '900111222', 'tax_id_type' => 'NIT']);
    OrganizationBusinessRole::query()->create([
        'organization_id' => $subgestor->id,
        'business_role_id' => BusinessRole::factory()->create(['can_generate_waste' => true])->id,
        'assigned_at' => now(),
        'is_active' => true,
    ]);
    $actor = gbiActor(['generator_subgestor_relationships.create'], $subgestor->id);

    $response = $this->actingAs($actor)->postJson('/api/admin/generators/bulk-import', [
        'file' => gbiCsvFile(gbiOneNewGeneratorCsv('900111222')),
    ])->assertOk();

    expect($response->json('linked_existing'))->toBe(0)
        ->and($response->json('errors'))->toHaveCount(1)
        ->and(GeneratorSubgestorRelationship::query()->where('generator_organization_id', $subgestor->id)->exists())->toBeFalse();
});

test('hallazgo #9: el límite de cargas también cuenta por organización, no solo por usuario', function () {
    $subgestor = gbiSubgestorOrganization();
    $firstActor = gbiActor(['generator_subgestor_relationships.create'], $subgestor->id);
    $secondActor = gbiActor(['generator_subgestor_relationships.create'], $subgestor->id);
    $thirdActor = gbiActor(['generator_subgestor_relationships.create'], $subgestor->id);
    // Archivo sin filas: cuenta como carga sin crear nada.
    $emptyFile = fn () => gbiCsvFile(implode(',', GBI_CSV_COLUMNS));

    foreach ([$firstActor, $secondActor] as $actor) {
        foreach (range(1, 5) as $attempt) {
            $this->actingAs($actor)->postJson('/api/admin/generators/bulk-import', ['file' => $emptyFile()])->assertOk();
        }
    }

    $this->actingAs($thirdActor)->postJson('/api/admin/generators/bulk-import', ['file' => $emptyFile()])->assertStatus(429);
});

test('hallazgo #9: la descarga de la plantilla tiene límite de frecuencia', function () {
    $subgestor = gbiSubgestorOrganization();
    $actor = gbiActor(['generator_subgestor_relationships.create'], $subgestor->id);

    foreach (range(1, 10) as $attempt) {
        $this->actingAs($actor)->get('/api/admin/generators/bulk-import/template')->assertOk();
    }

    $this->actingAs($actor)->get('/api/admin/generators/bulk-import/template')->assertStatus(429);
});

// ---- Normalización de la identificación (spec 002-normalizacion-nit, RN-002) ----

test('filas con el mismo NIT escrito con distinto formato forman un solo Generador', function () {
    $file = gbiCsvFile(implode(',', GBI_CSV_COLUMNS)."\n".implode("\n", [
        gbiNewGeneratorRow(['identificacion' => '900.555.666']),
        gbiNewGeneratorRow(['identificacion' => '900555666', 'nombre_sede' => 'Sede Norte']),
    ]));

    $response = gbiImportAsSubgestor($this, $file)->assertOk();

    expect($response->json('created'))->toBe(1)
        ->and($response->json('generators.0.tax_id'))->toBe('900555666');
    $organization = Organization::query()->where('tax_id', '900555666')->firstOrFail();
    expect($organization->branches()->count())->toBe(2);
});

test('un Generador existente escrito con puntos y dígito de verificación se reconoce y solo se vincula', function () {
    $subgestor = gbiSubgestorOrganization();
    $actor = gbiActor(['generator_subgestor_relationships.create'], $subgestor->id);
    $existing = gbiGeneratorOrganization('900123456');

    $response = $this->actingAs($actor)->postJson('/api/admin/generators/bulk-import', [
        'file' => gbiCsvFile(gbiOneNewGeneratorCsv('900.123.456-8')),
    ])->assertOk();

    expect($response->json('linked_existing'))->toBe(1)
        ->and(Organization::query()->where('tax_id', 'like', '900123456%')->count())->toBe(1)
        ->and(GeneratorSubgestorRelationship::query()->where('generator_organization_id', $existing->id)->exists())->toBeTrue();
});

test('una identificación inválida es un error de fila con el mismo mensaje del formulario', function () {
    $file = gbiCsvFile(implode(',', GBI_CSV_COLUMNS)."\n".gbiNewGeneratorRow(['identificacion' => '900555666-2']));

    $response = gbiImportAsSubgestor($this, $file)->assertOk();

    expect($response->json('created'))->toBe(0)
        ->and($response->json('errors'))->toBe([['row' => 2, 'message' => 'El dígito de verificación no corresponde a este NIT.']]);
    expect(Organization::query()->where('tax_id', 'like', '900555666%')->exists())->toBeFalse();
});

test('hallazgo #2: el error de formato de la identificación no distingue un NIT registrado de uno nuevo', function () {
    Organization::factory()->create(['tax_id' => '900111222', 'tax_id_type' => 'NIT']);
    $import = fn (string $taxId) => gbiImportAsSubgestor($this, gbiCsvFile(implode(',', GBI_CSV_COLUMNS)."\n".gbiNewGeneratorRow(['identificacion' => $taxId])))
        ->assertOk()->json('errors');

    // Mismo dígito de verificación equivocado (5) para ambos.
    expect($import('900111222-5'))->toBe($import('900333444-5'));
});

// Hallazgo C (especialista-seguridad, 2026-11-03; decisión del usuario): la
// carga masiva solo acepta NIT, CC y CE. Con Pasaporte o Tax ID, el mismo
// número creaba otro Generador distinto del NIT.
test('hallazgo C: la carga masiva rechaza Pasaporte y Tax ID como error de fila', function (string $type) {
    $file = gbiCsvFile(implode(',', GBI_CSV_COLUMNS)."\n".gbiNewGeneratorRow(['identificacion' => '900555666', 'tipo_identificacion' => $type]));

    $response = gbiImportAsSubgestor($this, $file)->assertOk();

    expect($response->json('created'))->toBe(0)
        ->and($response->json('errors'))->toBe([['row' => 2, 'message' => 'tipo_identificacion debe ser uno de: NIT, CC, CE.']]);
})->with(['Pasaporte', 'Tax ID']);

// Hallazgo B: el NIT con el dígito pegado no crea un Generador "sombra" y
// responde igual que un NIT de una organización que no es Generadora (sin
// confirmar que el número existe).
test('hallazgo B: un NIT con el dígito de verificación pegado de un Generador existente no crea otro Generador', function () {
    $subgestor = gbiSubgestorOrganization();
    $actor = gbiActor(['generator_subgestor_relationships.create'], $subgestor->id);
    $existing = gbiGeneratorOrganization('900111222');
    Organization::factory()->create(['tax_id' => '900333444', 'tax_id_type' => 'NIT']);

    $import = fn (string $taxId) => $this->actingAs($actor)->postJson('/api/admin/generators/bulk-import', [
        'file' => gbiCsvFile(gbiOneNewGeneratorCsv($taxId)),
    ])->assertOk();

    $attached = $import('9001112221');
    expect($attached->json('created'))->toBe(0)
        ->and($attached->json('linked_existing'))->toBe(0)
        ->and(Organization::query()->where('tax_id', '9001112221')->exists())->toBeFalse()
        ->and(GeneratorSubgestorRelationship::query()->where('generator_organization_id', $existing->id)->exists())->toBeFalse();

    expect($attached->json('errors'))->toBe($import('900333444')->json('errors'));
});
