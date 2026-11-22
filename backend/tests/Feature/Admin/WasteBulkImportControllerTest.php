<?php

use App\Models\Branch;
use App\Models\BranchWasteExclusion;
use App\Models\BusinessRole;
use App\Models\GenerationFrequency;
use App\Models\GeneratorGestorRelationship;
use App\Models\GeneratorSubgestorRelationship;
use App\Models\HazardCharacteristic;
use App\Models\MeasurementUnit;
use App\Models\Organization;
use App\Models\OrganizationBusinessRole;
use App\Models\Permission;
use App\Models\PhysicalState;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\SecurityLog;
use App\Models\UnCode;
use App\Models\User;
use App\Models\UserRole;
use App\Models\Waste;
use App\Models\WasteBulkImport;
use App\Models\WasteCategory;
use App\Models\WasteOperationalStatus;
use App\Models\WasteStream;
use App\Models\WasteType;
use App\Jobs\ProcessWasteBulkImportJob;
use App\Services\WasteBulkImportService;
use App\Services\WasteBulkImportStarter;
use App\Services\WasteBulkImportTemplate;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

// Carga Masiva de Residuos -- pedido explícito del usuario, 2026-08-11.
// Desde la spec 003-carga-masiva-residuos-excel (decisiones del usuario,
// 2026-11-03) lee la plantilla Excel (.xlsx), exige los datos de la
// declaración y resuelve sede y catálogos de un solo valor por NOMBRE.
// Prefijo `wbi` en los helpers para no colisionar con `wasteActor()`/`gbiActor()`
// de otros archivos de test (cada archivo de este proyecto declara los suyos).

function wbiActor(array $codes = [], ?int $tenantOrganizationId = null): User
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

function wbiPlatformStaffActor(array $codes = []): User
{
    $platform = Organization::query()->where('is_platform_tenant', true)->first()
        ?? Organization::factory()->create(['is_platform_tenant' => true]);

    return wbiActor($codes, $platform->id);
}

/**
 * Organización con la sede por defecto de las filas (`WBI_DEFAULT_ROW`): la
 * sede es obligatoria desde la spec 003 y se resuelve por nombre SOLO entre
 * las sedes de la organización para la que se carga.
 */
function wbiOrganization(array $attributes = []): Organization
{
    $organization = Organization::factory()->create($attributes);
    Branch::factory()->create(['organization_id' => $organization->id, 'name' => 'Planta Norte']);

    return $organization;
}

/**
 * La carga lee .xlsx desde la spec 003 (decisión 1 del usuario, 2026-11-03).
 * Los tests siguen describiendo las filas como líneas separadas por comas --
 * más legible, mismo criterio que `gbiCsvFile()` -- y aquí se vuelcan a la
 * hoja de captura de un .xlsx real, como texto.
 *
 * @param  array<int, array<int, mixed>>  $extraCells  [fila => [columna => valor]] celdas con tipo propio (números, fechas, fórmulas)
 */
function wbiXlsxFile(string $csvContent, string $sheetTitle = WasteBulkImportTemplate::CAPTURE_SHEET, array $extraCells = []): UploadedFile
{
    $spreadsheet = new Spreadsheet;
    $sheet = $spreadsheet->getActiveSheet()->setTitle($sheetTitle);

    foreach (array_values(array_filter(explode("\n", $csvContent), fn ($line) => $line !== '')) as $index => $line) {
        foreach (str_getcsv($line, ',', '"', '') as $column => $value) {
            if ($value !== '') {
                $sheet->setCellValueExplicit([$column + 1, $index + 1], $value, DataType::TYPE_STRING);
            }
        }
    }

    foreach ($extraCells as $row => $cells) {
        foreach ($cells as $column => $value) {
            $sheet->setCellValue([$column, $row], $value);
        }
    }

    $path = tempnam(sys_get_temp_dir(), 'wbi').'.xlsx';
    (new Xlsx($spreadsheet))->save($path);

    return new UploadedFile($path, 'residuos.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
}

// Mismos encabezados que la plantilla oficial (data-model.md).
const WBI_COLUMNS = WasteBulkImportTemplate::COLUMNS;

/**
 * Fila COMPLETA por defecto (los datos de la declaración, decisión 2 del
 * usuario): sobreescribir un valor lo cambia, pasar `null` lo deja vacío.
 *
 * RN-044 (regla del 2026-11-05): una corriente Y/A exige al menos una
 * característica de peligrosidad, así que la fila por defecto, que trae Y8,
 * también trae TOX.
 */
const WBI_DEFAULT_ROW = [
    'nombre' => 'Residuo', 'sede' => 'Planta Norte', 'categoria_residuo' => 'Industrial', 'cantidad' => '10',
    'unidad_medida' => 'Kilogramo', 'frecuencia_generacion' => 'Mensual', 'codigos_corrientes' => 'Y8',
    'codigos_caracteristicas_peligrosidad' => 'TOX',
];

function wbiRow(array $values = []): string
{
    $values += WBI_DEFAULT_ROW;

    // Entre comillas si trae una coma (`12,5`), como en un CSV.
    return implode(',', array_map(function ($column) use ($values) {
        $value = (string) ($values[$column] ?? '');

        return str_contains($value, ',') ? '"'.$value.'"' : $value;
    }, WBI_COLUMNS));
}

function wbiFile(array ...$rows): UploadedFile
{
    return wbiXlsxFile(implode("\n", [implode(',', WBI_COLUMNS), ...array_map(wbiRow(...), $rows)]));
}

function wbiColumn(string $header): int
{
    return array_search($header, WBI_COLUMNS, true) + 1;
}

function wbiImport($test, User $actor, UploadedFile $file, array $extra = [])
{
    return $test->actingAs($actor)->postJson('/api/admin/wastes/bulk-import', ['file' => $file] + $extra);
}

/*
 * Spec 018 (T007, FR-002): la subida responde 202 y el job hace el trabajo.
 * En los tests la cola es `sync` y el job corre dentro de la misma petición;
 * `wasteBulkImportResult()` comprueba el 202 y devuelve el resultado de la
 * carga (`GET .../wastes/bulk-imports/{uuid}`, sin el envoltorio `data`), con
 * los nombres del contrato: `created`, `errors` e `items` (antes `wastes`).
 * Nombre propio: los macros de `TestResponse` son globales y el de la spec
 * 001 (`bulkImportResult()`) consulta la carga de Generadores.
 */
TestResponse::macro('wasteBulkImportResult', function (): TestResponse {
    /** @var TestResponse $this */
    $uuid = $this->assertAccepted()->json('data.uuid');
    $show = test()->getJson("/api/admin/wastes/bulk-imports/{$uuid}")->assertOk();

    return TestResponse::fromBaseResponse(response()->json($show->json('data')));
});

beforeEach(function () {
    // Spec 018 (R6): la subida guarda el archivo en el disco `bulk_imports`;
    // nunca en el disco real durante los tests. Con la cola `sync` el job
    // corre aquí y su copia temporal va bajo storage_path(): se apunta a un
    // directorio propio (la suite corre como root y el worker como sail).
    $this->app->useStoragePath(sys_get_temp_dir().'/wbi-storage-'.getmypid());
    Storage::fake(config('filesystems.bulk_imports_disk'));
    WasteType::query()->firstOrCreate(['code' => 'OPERATIONAL'], ['name' => 'Operacional', 'is_system' => true, 'is_active' => true]);
    MeasurementUnit::query()->firstOrCreate(['code' => 'KG'], ['name' => 'Kilogramo', 'is_system' => true, 'is_active' => true]);
    WasteOperationalStatus::query()->firstOrCreate(['code' => 'ACTIVE'], ['name' => 'Activo', 'is_system' => true, 'is_active' => true]);
    WasteCategory::factory()->create(['code' => 'INDUSTRIAL', 'name' => 'Industrial']);
    GenerationFrequency::factory()->create(['code' => 'MONTHLY', 'name' => 'Mensual']);
    WasteStream::factory()->create(['code' => 'Y8']);
    HazardCharacteristic::factory()->create(['code' => 'TOX']);
});

// ---- Autoservicio ----

test('un Generador declara masivamente sus propios residuos', function () {
    $organization = wbiOrganization();
    $actor = wbiActor(['wastes.create'], $organization->id);

    $response = wbiImport($this, $actor, wbiFile(['nombre' => 'Chatarra Metálica'], ['nombre' => 'Aceite Usado']))->wasteBulkImportResult();

    $response->assertJsonPath('created', 2)->assertJsonPath('errors', []);
    expect(Waste::query()->where('organization_id', $organization->id)->count())->toBe(2);
});

test('un Subgestor SIN capacidad can_generate_waste declara residuos para sí mismo igual que cualquier otro rol', function () {
    $subgestor = wbiOrganization();
    $businessRole = BusinessRole::factory()->create(['can_transport_waste' => true, 'can_generate_waste' => false]);
    OrganizationBusinessRole::query()->create(['organization_id' => $subgestor->id, 'business_role_id' => $businessRole->id, 'assigned_at' => now(), 'is_active' => true]);
    $actor = wbiActor(['wastes.create'], $subgestor->id);

    wbiImport($this, $actor, wbiFile(['nombre' => 'Residuo Propio del Subgestor']))->wasteBulkImportResult()->assertJsonPath('created', 1);

    expect(Waste::query()->where('organization_id', $subgestor->id)->where('name', 'Residuo Propio del Subgestor')->exists())->toBeTrue();
});

test('sin el permiso wastes.create responde 403', function () {
    $actor = wbiActor([], wbiOrganization()->id);

    wbiImport($this, $actor, wbiFile(['nombre' => 'Residuo']))->assertForbidden();
});

// ---- A nombre de un Generador vinculado ----

test('un Subgestor con relación ACTIVA declara residuos a nombre del Generador vinculado', function () {
    $subgestor = Organization::factory()->create();
    $generator = wbiOrganization();
    GeneratorSubgestorRelationship::factory()->create([
        'generator_organization_id' => $generator->id, 'subgestor_organization_id' => $subgestor->id,
    ]);
    $actor = wbiActor(['wastes.create'], $subgestor->id);

    $response = wbiImport($this, $actor, wbiFile(['nombre' => 'Residuo del Generador']), ['on_behalf_of_organization_id' => $generator->id])->wasteBulkImportResult();

    $response->assertJsonPath('created', 1);
    expect(Waste::query()->where('organization_id', $generator->id)->where('name', 'Residuo del Generador')->exists())->toBeTrue();
});

test('un Gestor con relación ACTIVA declara residuos a nombre del Generador vinculado', function () {
    $gestor = Organization::factory()->create();
    $generator = wbiOrganization();
    GeneratorGestorRelationship::factory()->create([
        'generator_organization_id' => $generator->id, 'gestor_organization_id' => $gestor->id,
    ]);
    $actor = wbiActor(['wastes.create'], $gestor->id);

    wbiImport($this, $actor, wbiFile(['nombre' => 'Residuo del Generador (Gestor)']), ['on_behalf_of_organization_id' => $generator->id])
        ->wasteBulkImportResult()->assertJsonPath('created', 1);
});

test('un Subgestor SIN relación activa hacia el Generador indicado recibe 403', function () {
    $subgestor = Organization::factory()->create();
    $generator = wbiOrganization();
    $actor = wbiActor(['wastes.create'], $subgestor->id);

    wbiImport($this, $actor, wbiFile(['nombre' => 'Residuo No Autorizado']), ['on_behalf_of_organization_id' => $generator->id])->assertForbidden();

    expect(Waste::query()->where('organization_id', $generator->id)->exists())->toBeFalse();
});

test('una relación REVOCADA ya no habilita declarar a nombre del Generador', function () {
    $subgestor = Organization::factory()->create();
    $generator = wbiOrganization();
    GeneratorSubgestorRelationship::factory()->revoked()->create([
        'generator_organization_id' => $generator->id, 'subgestor_organization_id' => $subgestor->id,
    ]);
    $actor = wbiActor(['wastes.create'], $subgestor->id);

    wbiImport($this, $actor, wbiFile(['nombre' => 'Residuo']), ['on_behalf_of_organization_id' => $generator->id])->assertForbidden();
});

test('platform staff exige on_behalf_of_organization_id explícito (422 si falta)', function () {
    $actor = wbiPlatformStaffActor(['wastes.create']);

    wbiImport($this, $actor, wbiFile(['nombre' => 'Residuo']))
        ->assertUnprocessable()->assertJsonValidationErrors('on_behalf_of_organization_id');
});

// ---- Peligrosidad ----
// Antes, una fila con características de peligrosidad forzaba
// `requires_sds=true` en el residuo. Ese requisito pasó a ser del GESTOR
// (2026-08-13), que lo marca al evaluar -- el import ya no lo decide, pero sí
// sigue calculando `waste_danger` a partir de las características.

test('una fila con características de peligrosidad calcula waste_danger y NO toca requires_sds', function () {
    $organization = wbiOrganization();
    $actor = wbiActor(['wastes.create'], $organization->id);
    HazardCharacteristic::factory()->create(['code' => 'COR', 'risk_level' => 5]);
    HazardCharacteristic::factory()->create(['code' => 'EXP', 'risk_level' => 9]);

    wbiImport($this, $actor, wbiFile(['nombre' => 'Residuo Peligroso', 'codigos_caracteristicas_peligrosidad' => 'COR;EXP']))
        ->wasteBulkImportResult()->assertJsonPath('created', 1);

    $waste = Waste::query()->where('name', 'Residuo Peligroso')->firstOrFail();
    expect($waste->waste_danger)->toBe('EXP')
        ->and($waste->hazardCharacteristics()->count())->toBe(2)
        ->and($waste->requires_sds)->toBeFalse();
});

test('la carga no acepta las características especiales: son del Gestor, no del Generador', function () {
    $organization = wbiOrganization();
    $actor = wbiActor(['wastes.create'], $organization->id);

    // Aunque el archivo traiga las columnas retiradas, se ignoran por
    // completo: dejarlas activas sería una puerta trasera al dato que se quitó
    // del wizard de declaración. Además quedan fuera de las columnas que se
    // leen (hallazgo #3).
    $columns = [...WBI_COLUMNS, 'requiere_transporte_especial', 'requiere_epp_especial'];
    $file = wbiXlsxFile(implode(',', $columns)."\n".wbiRow(['nombre' => 'Residuo Sin Especiales']).',true,true');

    wbiImport($this, $actor, $file)->wasteBulkImportResult()->assertJsonPath('created', 1);

    $waste = Waste::query()->where('name', 'Residuo Sin Especiales')->firstOrFail();
    expect($waste->requires_special_transport)->toBeFalse()
        ->and($waste->requires_special_ppe)->toBeFalse();
});

// ---- Obligatorios (decisión 2 del usuario, 2026-11-03; FR-011) ----
// Antes (comportamiento cambiado por la spec 003): solo `nombre` era
// obligatorio y la unidad caía en KG por defecto.

test('una fila completa crea el residuo en Borrador con sede, categoría, cantidad, unidad, frecuencia y clasificaciones', function () {
    $organization = wbiOrganization();
    $branch = Branch::query()->where('organization_id', $organization->id)->firstOrFail();
    $category = WasteCategory::factory()->create(['name' => 'Peligroso Industrial']);
    $unit = MeasurementUnit::factory()->create(['name' => 'Tonelada']);
    $frequency = GenerationFrequency::factory()->create(['name' => 'Diaria']);
    $physicalState = PhysicalState::factory()->create(['name' => 'Sólido']);
    $stream = WasteStream::factory()->create(['code' => 'Y1']);
    $unCode = UnCode::factory()->create(['code' => 'UN1230']);
    $actor = wbiActor(['wastes.create'], $organization->id);

    $response = wbiImport($this, $actor, wbiFile([
        'nombre' => 'Residuo Completo', 'categoria_residuo' => 'Peligroso Industrial', 'cantidad' => '12.5',
        'unidad_medida' => 'Tonelada', 'frecuencia_generacion' => 'Diaria', 'estado_fisico' => 'Sólido',
        'codigos_corrientes' => 'Y1', 'codigos_un' => 'UN1230',
        'descripcion' => 'Lodos', 'referencia_interna' => 'REF-9', 'observaciones_operativas' => 'Tanque 2',
    ]))->wasteBulkImportResult();

    $response->assertJsonPath('created', 1)->assertJsonPath('errors', [])
        ->assertJsonPath('items.0.branch_name', 'Planta Norte');

    $waste = Waste::query()->where('name', 'Residuo Completo')->firstOrFail();
    expect($waste->status)->toBe(Waste::STATUS_DRAFT)
        // Spec 005 (FR-022): la sede ya no se guarda en `wastes.branch_id`;
        // con una sola sede activa no hay otras de las que excluirlo.
        ->and($waste->branch_id)->toBeNull()
        ->and(BranchWasteExclusion::query()->where('waste_id', $waste->id)->exists())->toBeFalse()
        ->and(Waste::query()->appliesToBranch($branch->id)->whereKey($waste->id)->exists())->toBeTrue()
        ->and($waste->waste_category_id)->toBe($category->id)
        ->and((float) $waste->quantity)->toBe(12.5)
        ->and($waste->measurement_unit_id)->toBe($unit->id)
        ->and($waste->generation_frequency_id)->toBe($frequency->id)
        ->and($waste->physical_state_id)->toBe($physicalState->id)
        ->and($waste->description)->toBe('Lodos')
        ->and($waste->internal_reference)->toBe('REF-9')
        ->and($waste->operational_notes)->toBe('Tanque 2')
        ->and($waste->wasteStreams()->pluck('waste_streams.id')->all())->toBe([$stream->id])
        ->and($waste->unCodes()->pluck('un_codes.id')->all())->toBe([$unCode->id])
        ->and($waste->wasteType->code)->toBe('OPERATIONAL')
        ->and($waste->operationalStatus->code)->toBe('ACTIVE');
});

test('una fila sin campos obligatorios se rechaza nombrando los que faltan, sin bloquear las demás', function () {
    $organization = wbiOrganization();
    $actor = wbiActor(['wastes.create'], $organization->id);

    $response = wbiImport($this, $actor, wbiFile(
        ['nombre' => 'Residuo Válido'],
        ['nombre' => 'Sin Categoría Ni Cantidad', 'categoria_residuo' => null, 'cantidad' => null],
        ['nombre' => null, 'sede' => null, 'unidad_medida' => null, 'frecuencia_generacion' => null],
    ))->wasteBulkImportResult();

    expect($response->json('created'))->toBe(1)
        ->and($response->json('errors'))->toBe([
            ['row' => 3, 'message' => 'Fila 3: faltan categoria_residuo, cantidad.'],
            // Spec 005 (FR-018): `sede` ya no es obligatoria.
            ['row' => 4, 'message' => 'Fila 4: faltan nombre, unidad_medida, frecuencia_generacion.'],
        ]);
});

test('la unidad de medida ya no cae en KG por defecto: es obligatoria', function () {
    $organization = wbiOrganization();
    $actor = wbiActor(['wastes.create'], $organization->id);

    $response = wbiImport($this, $actor, wbiFile(['nombre' => 'Sin Unidad', 'unidad_medida' => null]))->wasteBulkImportResult();

    expect($response->json('created'))->toBe(0)
        ->and($response->json('errors.0.message'))->toBe('Fila 2: faltan unidad_medida.');
});

// RN-041/D-R01 (corrección 2026-11-05): antes toda fila sin corriente ni
// código UN se rechazaba. Ahora solo se rechaza si es peligrosa (la fila por
// defecto trae la característica TOX).
test('RN-041/D-R01 R1: una fila peligrosa sin corrientes Y/A ni códigos UN se rechaza pidiendo al menos uno', function () {
    $organization = wbiOrganization();
    $actor = wbiActor(['wastes.create'], $organization->id);

    $response = wbiImport($this, $actor, wbiFile(['nombre' => 'Sin Clasificación', 'codigos_corrientes' => null]))->wasteBulkImportResult();

    expect($response->json('created'))->toBe(0)
        ->and($response->json('errors'))->toBe([
            ['row' => 2, 'message' => 'Fila 2: Un residuo con características de peligrosidad debe tener al menos una corriente Y/A o un código UN.'],
        ]);
});

test('basta con corrientes Y/A o con códigos UN', function () {
    $organization = wbiOrganization();
    $actor = wbiActor(['wastes.create'], $organization->id);
    UnCode::factory()->create(['code' => 'UN1993']);

    wbiImport($this, $actor, wbiFile(
        ['nombre' => 'Solo Corrientes'],
        ['nombre' => 'Solo UN', 'codigos_corrientes' => null, 'codigos_un' => 'UN1993'],
    ))->wasteBulkImportResult()->assertJsonPath('created', 2)->assertJsonPath('errors', []);
});

test('ignora las filas vacías entre filas con datos, sin contarlas como error', function () {
    $organization = wbiOrganization();
    $actor = wbiActor(['wastes.create'], $organization->id);
    $file = wbiXlsxFile(
        implode("\n", [implode(',', WBI_COLUMNS), wbiRow(['nombre' => 'Primero'])]),
        WasteBulkImportTemplate::CAPTURE_SHEET,
        [3 => [wbiColumn('descripcion') => ''], 4 => array_combine(range(1, count(WBI_COLUMNS)), explode(',', wbiRow(['nombre' => 'Tercero'])))],
    );

    $response = wbiImport($this, $actor, $file)->wasteBulkImportResult();

    expect($response->json('created'))->toBe(2)->and($response->json('errors'))->toBe([]);
});

test('un archivo con solo los encabezados informa que no hay filas para procesar', function () {
    $actor = wbiActor(['wastes.create'], wbiOrganization()->id);

    $response = wbiImport($this, $actor, wbiXlsxFile(implode(',', WBI_COLUMNS)))->wasteBulkImportResult();

    expect($response->json('created'))->toBe(0)
        ->and($response->json('errors'))->toBe([['row' => 1, 'message' => 'El archivo no tiene filas de residuos para procesar.']]);
});

test('reconoce los encabezados marcados como obligatorios con asterisco', function () {
    $actor = wbiActor(['wastes.create'], wbiOrganization()->id);
    $header = implode(',', array_map(fn ($column) => in_array($column, WasteBulkImportTemplate::REQUIRED_COLUMNS, true) ? "{$column} *" : $column, WBI_COLUMNS));

    wbiImport($this, $actor, wbiXlsxFile($header."\n".wbiRow(['nombre' => 'Con Asteriscos'])))
        ->wasteBulkImportResult()->assertJsonPath('created', 1);
});

test('la plantilla descargada, diligenciada, se carga tal cual', function () {
    $organization = wbiOrganization();
    $actor = wbiActor(['wastes.create'], $organization->id);

    $response = $this->actingAs($actor)->get('/api/admin/wastes/bulk-import/template')->assertOk();
    $path = tempnam(sys_get_temp_dir(), 'wbi').'.xlsx';
    file_put_contents($path, $response->streamedContent());
    $spreadsheet = IOFactory::createReader('Xlsx')->load($path);
    $sheet = $spreadsheet->getSheetByName(WasteBulkImportTemplate::CAPTURE_SHEET);
    foreach (WBI_DEFAULT_ROW + ['nombre' => 'Desde La Plantilla'] as $column => $value) {
        $sheet->setCellValueExplicit([wbiColumn($column), 2], $value, DataType::TYPE_STRING);
    }
    (new Xlsx($spreadsheet))->save($path);

    wbiImport($this, $actor, new UploadedFile($path, 'plantilla.xlsx', null, null, true))
        ->wasteBulkImportResult()->assertJsonPath('created', 1)->assertJsonPath('errors', []);
});

// ---- Resolución por nombre (decisión 3 del usuario, FR-012/FR-013, research R4) ----
// Antes (comportamiento cambiado por la spec 003): sede y catálogos se
// escribían por CÓDIGO (`codigo_sede`, `codigo_unidad_medida`…).

test('reconoce los nombres de catálogo sin importar mayúsculas ni tildes', function () {
    $organization = wbiOrganization();
    $actor = wbiActor(['wastes.create'], $organization->id);
    $cubicMeter = MeasurementUnit::factory()->create(['name' => 'Metro Cúbico']);
    $kilogram = MeasurementUnit::query()->where('code', 'KG')->firstOrFail();

    wbiImport($this, $actor, wbiFile(
        ['nombre' => 'En Kilos', 'unidad_medida' => 'kilogramo', 'sede' => 'PLANTA  norte'],
        ['nombre' => 'En Metros', 'unidad_medida' => 'Metro Cubico', 'categoria_residuo' => 'industrial'],
    ))->wasteBulkImportResult()->assertJsonPath('created', 2);

    expect(Waste::query()->where('name', 'En Kilos')->value('measurement_unit_id'))->toBe($kilogram->id)
        ->and(Waste::query()->where('name', 'En Metros')->value('measurement_unit_id'))->toBe($cubicMeter->id);
});

test('un valor de catálogo inexistente, inactivo o borrado rechaza la fila indicando el valor', function (string $column, string $state) {
    $organization = wbiOrganization();
    $actor = wbiActor(['wastes.create'], $organization->id);
    $model = [
        'categoria_residuo' => WasteCategory::class, 'unidad_medida' => MeasurementUnit::class,
        'frecuencia_generacion' => GenerationFrequency::class, 'estado_fisico' => PhysicalState::class,
    ][$column];

    match ($state) {
        'inactivo' => $model::factory()->create(['name' => 'Valor Raro', 'is_active' => false]),
        'borrado' => $model::factory()->create(['name' => 'Valor Raro'])->delete(),
        'inexistente' => null,
    };

    $response = wbiImport($this, $actor, wbiFile(['nombre' => 'Con Valor Raro', $column => 'Valor Raro']))->wasteBulkImportResult();

    expect($response->json('created'))->toBe(0)
        ->and($response->json('errors.0.row'))->toBe(2)
        ->and($response->json('errors.0.message'))->toBe("'Valor Raro' no es un valor activo de {$column}. Elígelo de la lista de la plantilla.");
})->with(['categoria_residuo', 'unidad_medida', 'frecuencia_generacion', 'estado_fisico'])
    ->with(['inexistente', 'inactivo', 'borrado']);

test('un nombre ambiguo (dos valores activos iguales sin mayúsculas ni tildes) rechaza la fila', function () {
    $organization = wbiOrganization();
    $actor = wbiActor(['wastes.create'], $organization->id);
    WasteCategory::factory()->create(['name' => 'Químico']);
    WasteCategory::factory()->create(['name' => 'QUIMICO']);

    $response = wbiImport($this, $actor, wbiFile(['nombre' => 'Ambiguo', 'categoria_residuo' => 'Químico']))->wasteBulkImportResult();

    expect($response->json('created'))->toBe(0)
        ->and($response->json('errors.0.message'))->toBe("'Químico' es ambiguo en categoria_residuo: hay más de un valor activo con ese nombre.");
});

test('una sede ambigua dentro de la organización rechaza la fila', function () {
    $organization = wbiOrganization();
    Branch::factory()->create(['organization_id' => $organization->id, 'name' => 'PLANTA NORTE']);
    $actor = wbiActor(['wastes.create'], $organization->id);

    $response = wbiImport($this, $actor, wbiFile(['nombre' => 'Sede Ambigua']))->wasteBulkImportResult();

    expect($response->json('created'))->toBe(0)
        ->and($response->json('errors.0.message'))->toBe("'Planta Norte' es ambiguo en sede: hay más de una sede activa con ese nombre en esta organización.");
});

test('una sede de otra organización, inactiva o borrada no se reconoce', function (string $state) {
    $organization = wbiOrganization();
    $actor = wbiActor(['wastes.create'], $organization->id);

    match ($state) {
        'otra organización' => Branch::factory()->create(['name' => 'Sede Ajena']),
        'inactiva' => Branch::factory()->create(['organization_id' => $organization->id, 'name' => 'Sede Ajena', 'is_active' => false, 'status' => 'INACTIVE']),
        'borrada' => Branch::factory()->create(['organization_id' => $organization->id, 'name' => 'Sede Ajena'])->delete(),
    };

    $response = wbiImport($this, $actor, wbiFile(['nombre' => 'En Sede Ajena', 'sede' => 'Sede Ajena']))->wasteBulkImportResult();

    expect($response->json('created'))->toBe(0)
        ->and($response->json('errors.0.message'))->toBe("No existe una sede activa 'Sede Ajena' en esta organización.");
})->with(['otra organización', 'inactiva', 'borrada']);

// ---- Spec 005 (US4): sede opcional (modifica FR-003 y FR-011 de la spec 003) ----

/**
 * Organización con las sedes activas A, B y C y una inactiva D.
 *
 * @return array{organization: Organization, a: Branch, b: Branch, c: Branch, inactive: Branch}
 */
function wbiOrganizationWithBranches(): array
{
    $organization = Organization::factory()->create();
    $branch = fn (string $name, bool $active = true) => Branch::factory()->create([
        'organization_id' => $organization->id, 'name' => $name,
        'is_active' => $active, 'status' => $active ? 'ACTIVE' : 'INACTIVE',
    ]);

    return [
        'organization' => $organization,
        'a' => $branch('Sede A'),
        'b' => $branch('Sede B'),
        'c' => $branch('Sede C'),
        'inactive' => $branch('Sede D', false),
    ];
}

test('spec 005 FR-018: una fila sin sede se acepta, aplica en todas las sedes y no crea exclusiones', function () {
    ['organization' => $organization, 'a' => $a, 'b' => $b, 'c' => $c] = wbiOrganizationWithBranches();
    $actor = wbiActor(['wastes.create'], $organization->id);

    $response = wbiImport($this, $actor, wbiFile(['nombre' => 'Sin Sede', 'sede' => null]))->wasteBulkImportResult();

    $response->assertJsonPath('created', 1)->assertJsonPath('errors', [])
        ->assertJsonPath('items.0.branch_name', null);

    $waste = Waste::query()->where('name', 'Sin Sede')->firstOrFail();
    expect($waste->branch_id)->toBeNull()
        ->and(BranchWasteExclusion::query()->count())->toBe(0);
    foreach ([$a, $b, $c] as $branch) {
        expect(Waste::query()->appliesToBranch($branch->id)->whereKey($waste->id)->exists())->toBeTrue();
    }
});

test('spec 005 FR-019: una fila con sede crea exclusiones para las demás sedes ACTIVAS y no para la inactiva', function () {
    ['organization' => $organization, 'a' => $a, 'b' => $b, 'c' => $c, 'inactive' => $inactive] = wbiOrganizationWithBranches();
    $actor = wbiActor(['wastes.create'], $organization->id);

    wbiImport($this, $actor, wbiFile(['nombre' => 'Solo En A', 'sede' => 'Sede A']))->wasteBulkImportResult()
        ->assertJsonPath('created', 1)
        ->assertJsonPath('items.0.branch_name', 'Sede A');

    $waste = Waste::query()->where('name', 'Solo En A')->firstOrFail();
    $exclusions = BranchWasteExclusion::query()->where('waste_id', $waste->id)->get();

    expect($waste->branch_id)->toBeNull()
        ->and($exclusions->pluck('branch_id')->sort()->values()->all())->toBe(collect([$b->id, $c->id])->sort()->values()->all())
        ->and($exclusions->pluck('created_by')->unique()->all())->toBe([$actor->id])
        ->and($exclusions->pluck('organization_id')->unique()->all())->toBe([$organization->id])
        ->and(Waste::query()->appliesToBranch($a->id)->whereKey($waste->id)->exists())->toBeTrue()
        // FR-003: la sede inactiva no recibe exclusión; si se reactiva, aplica.
        ->and(Waste::query()->appliesToBranch($inactive->id)->whereKey($waste->id)->exists())->toBeTrue();
});

test('spec 005 FR-020: una sede inexistente o inactiva sigue rechazando la fila sin dejar exclusiones', function (string $sede) {
    ['organization' => $organization] = wbiOrganizationWithBranches();
    $actor = wbiActor(['wastes.create'], $organization->id);

    $response = wbiImport($this, $actor, wbiFile(['nombre' => 'Rechazada', 'sede' => $sede]))->wasteBulkImportResult();

    expect($response->json('created'))->toBe(0)
        ->and($response->json('errors.0.message'))->toBe("No existe una sede activa '{$sede}' en esta organización.")
        ->and(BranchWasteExclusion::query()->count())->toBe(0);
})->with(['No Existe', 'Sede D']);

test('spec 005 FR-019: si la fila falla después de crear las exclusiones, no queda ninguna (misma transacción)', function () {
    ['organization' => $organization] = wbiOrganizationWithBranches();
    $actor = wbiActor(['wastes.create'], $organization->id);
    // La auditoría corre dentro de la transacción de la fila, después de
    // crear el residuo y sus exclusiones (hallazgo #4).
    SecurityLog::creating(function (SecurityLog $log) {
        if ($log->event_type === 'WASTE_CREATED' && str_contains($log->description ?? '', 'Falla En A')) {
            throw new RuntimeException('auditoría caída');
        }
    });

    $response = wbiImport($this, $actor, wbiFile(['nombre' => 'Falla En A', 'sede' => 'Sede A']))->wasteBulkImportResult();

    expect($response->json('created'))->toBe(0)
        ->and(Waste::query()->where('name', 'Falla En A')->exists())->toBeFalse()
        ->and(BranchWasteExclusion::query()->count())->toBe(0);
});

// T028 M1 (FR-010): las exclusiones que crea la carga quedan en la auditoría
// de cada sede excluida, igual que las de la pestaña Residuos.
test('T028 M1: una fila con sede A deja un BRANCH_WASTE_EXCLUDED por cada sede excluida, visible en su actividad', function () {
    ['organization' => $organization, 'a' => $a, 'b' => $b, 'c' => $c] = wbiOrganizationWithBranches();
    $actor = wbiActor(['wastes.create'], $organization->id);

    wbiImport($this, $actor, wbiFile(['nombre' => 'Solo En A', 'sede' => 'Sede A']))->wasteBulkImportResult()->assertJsonPath('created', 1);

    $waste = Waste::query()->where('name', 'Solo En A')->firstOrFail();
    $logs = SecurityLog::query()->where('event_type', 'BRANCH_WASTE_EXCLUDED')->get();

    expect($logs)->toHaveCount(2)
        ->and($logs->map(fn ($log) => $log->metadata['branch_id'])->sort()->values()->all())->toBe(collect([$b->id, $c->id])->sort()->values()->all())
        ->and($logs->map(fn ($log) => $log->metadata['waste_id'])->unique()->all())->toBe([$waste->id])
        ->and($logs->map(fn ($log) => $log->metadata['source'])->unique()->all())->toBe(['BULK_IMPORT'])
        ->and($logs->pluck('user_id')->unique()->all())->toBe([$actor->id]);

    $auditor = wbiActor(['audit.read'], $organization->id);
    foreach ([$b, $c] as $branch) {
        expect($this->actingAs($auditor)->getJson("/api/admin/branches/{$branch->id}/activity")->assertOk()->json('data.*.event_type'))
            ->toBe(['BRANCH_WASTE_EXCLUDED']);
    }
    expect($this->actingAs($auditor)->getJson("/api/admin/branches/{$a->id}/activity")->assertOk()->json('data'))->toBe([]);
});

test('T028 M1: una fila fallida no deja eventos BRANCH_WASTE_EXCLUDED', function () {
    ['organization' => $organization] = wbiOrganizationWithBranches();
    $actor = wbiActor(['wastes.create'], $organization->id);
    SecurityLog::creating(function (SecurityLog $log) {
        if ($log->event_type === 'WASTE_CREATED' && str_contains($log->description ?? '', 'Falla En A')) {
            throw new RuntimeException('auditoría caída');
        }
    });

    wbiImport($this, $actor, wbiFile(['nombre' => 'Falla En A', 'sede' => 'Sede A']))->wasteBulkImportResult()->assertJsonPath('created', 0);

    expect(SecurityLog::query()->where('event_type', 'BRANCH_WASTE_EXCLUDED')->count())->toBe(0)
        ->and(BranchWasteExclusion::query()->count())->toBe(0);
});

// Revisión de código: las columnas obligatorias que faltan se reportan antes
// que una sede mal escrita.
test('revisión de código: una fila sin nombre y con la sede mal escrita reporta primero los faltantes', function () {
    ['organization' => $organization] = wbiOrganizationWithBranches();
    $actor = wbiActor(['wastes.create'], $organization->id);

    $response = wbiImport($this, $actor, wbiFile(['nombre' => null, 'sede' => 'Sede Inexistente']))->wasteBulkImportResult();

    expect($response->json('created'))->toBe(0)
        ->and($response->json('errors'))->toBe([['row' => 2, 'message' => 'Fila 2: faltan nombre.']]);
});

// RN-041/D-R01 (corrección 2026-11-05) y RN-044 en la carga masiva. Modifica
// FR-003 y FR-011 de la spec 003: corrientes Y/A y códigos UN dejan de ser
// obligatorios por fila.
test('RN-041/D-R01 (corrección 2026-11-05): una fila no peligrosa sin corrientes, sin códigos UN y sin características se acepta', function () {
    $actor = wbiActor(['wastes.create'], wbiOrganization()->id);

    wbiImport($this, $actor, wbiFile(['nombre' => 'No Peligroso', 'codigos_corrientes' => null, 'codigos_un' => null, 'codigos_caracteristicas_peligrosidad' => null]))
        ->wasteBulkImportResult()
        ->assertJsonPath('created', 1)
        ->assertJsonPath('errors', []);
});

test('RN-041/D-R01 R1: una fila con característica de peligrosidad y sin corriente ni código UN se rechaza', function () {
    $actor = wbiActor(['wastes.create'], wbiOrganization()->id);

    $response = wbiImport($this, $actor, wbiFile(['nombre' => 'Peligroso Sin Corriente', 'codigos_corrientes' => null, 'codigos_un' => null, 'codigos_caracteristicas_peligrosidad' => 'TOX']))->wasteBulkImportResult();

    expect($response->json('created'))->toBe(0)
        ->and($response->json('errors'))->toBe([['row' => 2, 'message' => 'Fila 2: Un residuo con características de peligrosidad debe tener al menos una corriente Y/A o un código UN.']]);
});

test('RN-044 R2: una fila con corriente Y/A y sin características de peligrosidad se rechaza', function () {
    $actor = wbiActor(['wastes.create'], wbiOrganization()->id);

    $response = wbiImport($this, $actor, wbiFile(['nombre' => 'Corriente Sin Peligrosidad', 'codigos_corrientes' => 'Y8', 'codigos_caracteristicas_peligrosidad' => null]))->wasteBulkImportResult();

    expect($response->json('created'))->toBe(0)
        ->and($response->json('errors'))->toBe([['row' => 2, 'message' => 'Fila 2: Un residuo con corriente Y/A es peligroso: debe registrar al menos una característica de peligrosidad (RN-044).']]);
});

test('el estado físico es opcional', function () {
    $actor = wbiActor(['wastes.create'], wbiOrganization()->id);

    wbiImport($this, $actor, wbiFile(['nombre' => 'Sin Estado Físico']))->wasteBulkImportResult()->assertJsonPath('created', 1);

    expect(Waste::query()->where('name', 'Sin Estado Físico')->value('physical_state_id'))->toBeNull();
});

test('resuelve corrientes Y/A y códigos UN por código (separados por ;) y sincroniza los pivotes', function () {
    $organization = wbiOrganization();
    $streamA = WasteStream::factory()->create(['code' => 'Y1']);
    $streamB = WasteStream::factory()->create(['code' => 'Y2']);
    $unCode = UnCode::factory()->create(['code' => 'UN1230']);
    $actor = wbiActor(['wastes.create'], $organization->id);

    wbiImport($this, $actor, wbiFile(['nombre' => 'Residuo Clasificado', 'codigos_corrientes' => 'Y1;Y2', 'codigos_un' => 'UN1230']))
        ->wasteBulkImportResult()->assertJsonPath('created', 1);

    $waste = Waste::query()->where('name', 'Residuo Clasificado')->firstOrFail();
    expect($waste->wasteStreams()->pluck('waste_streams.id')->sort()->values()->all())->toBe([$streamA->id, $streamB->id])
        ->and($waste->unCodes()->pluck('un_codes.id')->all())->toBe([$unCode->id]);
});

// Hallazgo Medio (especialista-seguridad, 2026-08-12): la accesibilidad de
// codigos_corrientes/codigos_un se evalúa contra la organización DUEÑA del
// residuo (`$actingOrganizationId`, el Generador cuando se declara "a nombre
// de"), NUNCA contra el actor real -- sin esto, un Subgestor podría etiquetar
// el residuo de un Generador con una corriente PRIVADA del Subgestor, visible
// luego para el Generador aunque nunca tendría acceso a ese catálogo si lo
// consultara directamente.
test('un Subgestor NO puede usar sus propias corrientes/códigos UN PRIVADOS al declarar a nombre de un Generador vinculado', function () {
    $subgestor = Organization::factory()->create();
    $generator = wbiOrganization();
    GeneratorSubgestorRelationship::factory()->create([
        'generator_organization_id' => $generator->id, 'subgestor_organization_id' => $subgestor->id,
    ]);
    $actor = wbiActor(['wastes.create'], $subgestor->id);
    WasteStream::factory()->create(['code' => 'Y-PRIVADO-SUBGESTOR', 'tenant_organization_id' => $subgestor->id]);

    $response = wbiImport($this, $actor, wbiFile(['nombre' => 'Residuo Con Corriente Ajena', 'codigos_corrientes' => 'Y-PRIVADO-SUBGESTOR']), ['on_behalf_of_organization_id' => $generator->id])->wasteBulkImportResult();

    $response->assertJsonPath('created', 0);
    expect($response->json('errors.0.message'))->toContain('no son accesibles');
});

test('el mismo Subgestor SÍ puede usar esa corriente privada al declarar para SÍ MISMO', function () {
    $subgestor = wbiOrganization();
    $actor = wbiActor(['wastes.create'], $subgestor->id);
    $stream = WasteStream::factory()->create(['code' => 'Y-PRIVADO-SUBGESTOR', 'tenant_organization_id' => $subgestor->id]);

    wbiImport($this, $actor, wbiFile(['nombre' => 'Residuo Propio Con Corriente Privada', 'codigos_corrientes' => 'Y-PRIVADO-SUBGESTOR']))
        ->wasteBulkImportResult()->assertJsonPath('created', 1);

    $waste = Waste::query()->where('name', 'Residuo Propio Con Corriente Privada')->firstOrFail();
    expect($waste->wasteStreams()->pluck('waste_streams.id')->all())->toBe([$stream->id]);
});

// ---- Números (research R5) ----

test('una cantidad no numérica o negativa rechaza la fila', function (string $column, string $value) {
    $actor = wbiActor(['wastes.create'], wbiOrganization()->id);

    $response = wbiImport($this, $actor, wbiFile(['nombre' => 'Número Malo', $column => $value]))->wasteBulkImportResult();

    expect($response->json('created'))->toBe(0)
        ->and($response->json('errors.0.message'))->toBe("{$column} debe ser un número mayor o igual a 0; se recibió '{$value}'.");
})->with(['cantidad'])->with(['abc', '-1', '12,5']);

// Peso promedio y fecha de generación salieron de la carga (decisión del
// usuario, 2026-11-03: todavía no está claro para qué servirían). Aunque un
// archivo las traiga, quedan fuera de las columnas que se leen y no se guardan.
test('peso_promedio y fecha_generacion ya no se leen aunque el archivo las traiga', function () {
    $actor = wbiActor(['wastes.create'], wbiOrganization()->id);
    $columns = [...WBI_COLUMNS, 'peso_promedio', 'fecha_generacion'];
    $file = wbiXlsxFile(implode(',', $columns)."
".wbiRow(['nombre' => 'Sin Peso Ni Fecha']).',3.25,2026-11-03');

    wbiImport($this, $actor, $file)->wasteBulkImportResult()->assertJsonPath('created', 1)->assertJsonPath('errors', []);

    $waste = Waste::query()->where('name', 'Sin Peso Ni Fecha')->firstOrFail();
    expect($waste->average_weight)->toBeNull()
        ->and($waste->generation_date)->toBeNull();
});

// ---- Auditoría (especialista-seguridad, 2026-08-12) ----

test('un intento SIN relación activa hacia on_behalf_of_organization_id queda registrado como SecurityLog FAILURE', function () {
    $subgestor = Organization::factory()->create();
    $generator = wbiOrganization();
    $actor = wbiActor(['wastes.create'], $subgestor->id);

    wbiImport($this, $actor, wbiFile(['nombre' => 'Residuo No Autorizado']), ['on_behalf_of_organization_id' => $generator->id])->assertForbidden();

    $log = SecurityLog::query()->where('event_type', 'WASTE_BULK_IMPORT_EXECUTED')->where('result', 'FAILURE')->first();
    expect($log)->not->toBeNull()
        ->and($log->user_id)->toBe($actor->id)
        ->and($log->metadata['on_behalf_of_organization_id'])->toBe($generator->id);
});

// ---- Errores por fila (no abortan el archivo) ----

test('un valor de catálogo inválido genera un error de fila SIN abortar el resto del archivo', function () {
    $organization = wbiOrganization();
    $actor = wbiActor(['wastes.create'], $organization->id);

    $response = wbiImport($this, $actor, wbiFile(
        ['nombre' => 'Residuo Válido'],
        ['nombre' => 'Residuo Con Categoría Inválida', 'categoria_residuo' => 'NO_EXISTE'],
    ))->wasteBulkImportResult();

    $response->assertJsonPath('created', 1);
    expect($response->json('errors'))->toHaveCount(1)
        ->and($response->json('errors.0.row'))->toBe(3);
    expect(Waste::query()->where('organization_id', $organization->id)->count())->toBe(1);
});

test('un codigo_residuo duplicado en la misma organización genera un error de fila amigable', function () {
    $organization = wbiOrganization();
    Waste::factory()->create(['organization_id' => $organization->id, 'code' => 'RES-001']);
    $actor = wbiActor(['wastes.create'], $organization->id);

    $response = wbiImport($this, $actor, wbiFile(['nombre' => 'Residuo Duplicado', 'codigo_residuo' => 'RES-001']))->wasteBulkImportResult();

    $response->assertJsonPath('created', 0);
    expect($response->json('errors.0.message'))->toContain('código en la organización');
});

test('RN-047: sin codigo_residuo el sistema asigna uno', function () {
    $actor = wbiActor(['wastes.create'], wbiOrganization()->id);

    wbiImport($this, $actor, wbiFile(['nombre' => 'Sin Código']))->wasteBulkImportResult()->assertJsonPath('created', 1);

    expect(Waste::query()->where('name', 'Sin Código')->value('code'))->not->toBeNull();
});

// ---- Rate limiting ----

test('el rate limiter de carga masiva de residuos (5/hora por actor) responde 429 al superarse', function () {
    $organization = wbiOrganization();
    $actor = wbiActor(['wastes.create'], $organization->id);

    foreach (range(1, 5) as $attempt) {
        wbiImport($this, $actor, wbiFile(['nombre' => "Residuo {$attempt}"]))->wasteBulkImportResult();
    }

    wbiImport($this, $actor, wbiFile(['nombre' => 'Residuo 6']))->assertStatus(429);
});

// ---- Trazabilidad por registro ----
// Pedido del usuario (2026-08-14): la carga masiva registraba UN evento
// agregado con los totales, así que cada residuo importado quedaba sin
// historia propia -- su pestaña "Actividad" salía vacía y no había forma de
// saber quién lo creó ni cuándo.

test('cada residuo importado queda con su propio evento de creación, no solo el total del lote', function () {
    $organization = wbiOrganization();
    $actor = wbiActor(['wastes.create'], $organization->id);

    wbiImport($this, $actor, wbiFile(['nombre' => 'Residuo Trazable Uno'], ['nombre' => 'Residuo Trazable Dos']))
        ->wasteBulkImportResult()->assertJsonPath('created', 2);

    foreach (['Residuo Trazable Uno', 'Residuo Trazable Dos'] as $name) {
        $waste = Waste::query()->where('name', $name)->firstOrFail();

        $log = SecurityLog::query()
            ->where('event_type', 'WASTE_CREATED')
            ->where('metadata->waste_id', $waste->id)
            ->first();

        // La metadata debe llevar `waste_id`: es la clave por la que filtra
        // `WasteController::activity()`. Sin ella el evento existiría pero no
        // aparecería en la pestaña del residuo.
        expect($log)->not->toBeNull()
            ->and($log->user_id)->toBe($actor->id)
            ->and($log->metadata['source'])->toBe('BULK_IMPORT');
    }

    // El evento agregado del lote se conserva, no se reemplaza.
    expect(SecurityLog::query()->where('event_type', 'WASTE_BULK_IMPORT_EXECUTED')->exists())->toBeTrue();
});

test('el residuo importado guarda quién lo creó y cuándo en la propia fila', function () {
    $organization = wbiOrganization();
    $actor = wbiActor(['wastes.create'], $organization->id);

    wbiImport($this, $actor, wbiFile(['nombre' => 'Residuo Con Autoría']))->wasteBulkImportResult();

    $waste = Waste::query()->where('name', 'Residuo Con Autoría')->firstOrFail();

    expect($waste->created_by)->toBe($actor->id)
        ->and($waste->created_at)->not->toBeNull();
});

// ---- Archivos inválidos o maliciosos (US3, research R7; hallazgos de la
// revisión de seguridad de la carga de Generadores, 0ddcb8a) ----

test('rechaza un archivo CSV: solo se acepta la plantilla Excel', function () {
    $actor = wbiActor(['wastes.create'], wbiOrganization()->id);
    $csv = UploadedFile::fake()->createWithContent('residuos.csv', implode(',', WBI_COLUMNS)."\n".wbiRow());

    // FR-008: el mensaje dice que se use la plantilla, no el genérico de Laravel.
    wbiImport($this, $actor, $csv)->assertUnprocessable()
        ->assertJsonValidationErrors(['file' => 'El archivo no es un Excel (.xlsx) válido. Descarga la plantilla y vuelve a intentarlo.']);
    expect(Waste::query()->count())->toBe(0);
});

test('un archivo con extensión .xlsx que no es un Excel se rechaza como Excel inválido', function () {
    $actor = wbiActor(['wastes.create'], wbiOrganization()->id);
    $path = tempnam(sys_get_temp_dir(), 'wbi').'.xlsx';
    file_put_contents($path, implode(',', WBI_COLUMNS)."\n".wbiRow());

    wbiImport($this, $actor, new UploadedFile($path, 'residuos.xlsx', null, null, true))->assertUnprocessable()->assertJsonValidationErrors('file');
});

test('rechaza un Excel sin la hoja Residuos, nombrándola', function () {
    $actor = wbiActor(['wastes.create'], wbiOrganization()->id);
    $file = wbiXlsxFile(implode(',', WBI_COLUMNS)."\n".wbiRow(), 'Hoja1');

    wbiImport($this, $actor, $file)->assertUnprocessable()
        ->assertJsonPath('errors.file.0', 'El archivo no tiene la hoja "Residuos". Descarga la plantilla y llénala ahí.');
});

test('una fórmula se lee como su texto, nunca se calcula, y no se acepta como valor', function () {
    $actor = wbiActor(['wastes.create'], wbiOrganization()->id);
    $file = wbiXlsxFile(
        implode(',', WBI_COLUMNS)."\n".wbiRow(['nombre' => 'Con Fórmula', 'cantidad' => null]),
        WasteBulkImportTemplate::CAPTURE_SHEET,
        [2 => [wbiColumn('cantidad') => '=5+5']],
    );

    $response = wbiImport($this, $actor, $file)->wasteBulkImportResult();

    expect($response->json('created'))->toBe(0)
        ->and($response->json('errors.0.message'))->toContain("'=5+5'");
});

test('rechaza un archivo comprimido que se infla por encima del tope (zip bomb)', function () {
    $actor = wbiActor(['wastes.create'], wbiOrganization()->id);
    $file = wbiFile(['nombre' => 'Bomba']);
    $zip = new ZipArchive;
    $zip->open($file->getRealPath());
    $zip->addFromString('xl/media/relleno.bin', str_repeat("\0", 51 * 1024 * 1024));
    $zip->close();

    wbiImport($this, $actor, $file)->assertUnprocessable()
        ->assertJsonPath('errors.file.0', 'El archivo es demasiado grande para procesarse.');
    expect(Waste::query()->count())->toBe(0);
});

test('hallazgo #3: una celda en la última columna de Excel (XFD) se ignora', function () {
    $actor = wbiActor(['wastes.create'], wbiOrganization()->id);
    $file = wbiXlsxFile(implode(',', WBI_COLUMNS)."\n".wbiRow(['nombre' => 'Con XFD']), WasteBulkImportTemplate::CAPTURE_SHEET, [
        2 => [16384 => 'XFD'],
        3 => [16384 => 'Solo XFD'],
    ]);

    $response = wbiImport($this, $actor, $file)->wasteBulkImportResult();

    expect($response->json('created'))->toBe(1)->and($response->json('errors'))->toBe([]);
});

test('hallazgo #4: el archivo admite como máximo 1000 filas de datos', function () {
    $actor = wbiActor(['wastes.create'], wbiOrganization()->id);
    // Filas incompletas: cuentan para el tope sin crear nada (más rápido).
    $rows = array_fill(0, 1001, wbiRow(['categoria_residuo' => null]));

    $errors = wbiImport($this, $actor, wbiXlsxFile(implode(',', WBI_COLUMNS)."\n".implode("\n", $rows)))->wasteBulkImportResult()->json('errors');

    expect(WasteBulkImportService::MAX_ROWS)->toBe(1000)
        ->and($errors)->toHaveCount(1001)
        ->and(end($errors))->toBe(['row' => 1002, 'message' => 'Se alcanzó el máximo de 1000 filas por archivo; el resto no se procesó.']);
});

test('hallazgo #4: el evento WASTE_CREATED se registra dentro de la transacción de su fila', function () {
    $organization = wbiOrganization();
    $actor = wbiActor(['wastes.create'], $organization->id);
    SecurityLog::creating(function (SecurityLog $log) {
        if ($log->event_type === 'WASTE_CREATED' && str_contains($log->description ?? '', 'Falla La Auditoría')) {
            throw new RuntimeException('auditoría caída');
        }
    });

    $response = wbiImport($this, $actor, wbiFile(['nombre' => 'Falla La Auditoría'], ['nombre' => 'Se Audita Bien']))->wasteBulkImportResult();

    expect($response->json('created'))->toBe(1)
        ->and($response->json('errors'))->toHaveCount(1)
        ->and($response->json('errors.0.row'))->toBe(2)
        ->and(Waste::query()->where('name', 'Falla La Auditoría')->exists())->toBeFalse()
        ->and(Waste::query()->where('name', 'Se Audita Bien')->exists())->toBeTrue();
});

test('una fila rechazada no deja evento WASTE_CREATED', function () {
    $actor = wbiActor(['wastes.create'], wbiOrganization()->id);

    wbiImport($this, $actor, wbiFile(['nombre' => 'Rechazada', 'categoria_residuo' => 'NO_EXISTE']))->wasteBulkImportResult()->assertJsonPath('created', 0);

    expect(SecurityLog::query()->where('event_type', 'WASTE_CREATED')->count())->toBe(0);
});

test('hallazgo #5: el evento del lote registra la huella y el nombre del archivo', function () {
    $actor = wbiActor(['wastes.create'], wbiOrganization()->id);
    $file = wbiFile(['nombre' => 'Con Huella']);
    $sha256 = hash_file('sha256', $file->getRealPath());

    wbiImport($this, $actor, $file)->wasteBulkImportResult();

    $batchLog = SecurityLog::query()->where('event_type', 'WASTE_BULK_IMPORT_EXECUTED')->where('result', 'SUCCESS')->firstOrFail();
    expect($batchLog->metadata['file_sha256'])->toBe($sha256)
        ->and($batchLog->metadata['file_name'])->toBe('residuos.xlsx');
});

// Hallazgo B2 (especialista-seguridad, 2026-11-03): el nombre lo manda el
// cliente sin límite de largo y queda en la auditoría.
test('el nombre del archivo en el evento del lote se recorta a 255 caracteres', function () {
    $actor = wbiActor(['wastes.create'], wbiOrganization()->id);
    $file = wbiFile(['nombre' => 'Nombre Largo']);
    $longName = str_repeat('a', 400).'.xlsx';
    $file = new UploadedFile($file->getRealPath(), $longName, $file->getClientMimeType(), null, true);

    wbiImport($this, $actor, $file)->wasteBulkImportResult();

    $batchLog = SecurityLog::query()->where('event_type', 'WASTE_BULK_IMPORT_EXECUTED')->where('result', 'SUCCESS')->firstOrFail();
    expect(mb_strlen($batchLog->metadata['file_name']))->toBe(255);
});

test('hallazgo #9: el límite de cargas también cuenta por organización (10/hora), no solo por usuario', function () {
    $organization = wbiOrganization();
    $actors = [wbiActor(['wastes.create'], $organization->id), wbiActor(['wastes.create'], $organization->id)];
    $thirdActor = wbiActor(['wastes.create'], $organization->id);
    // Archivo sin filas: cuenta como carga sin crear nada.
    $emptyFile = fn () => wbiXlsxFile(implode(',', WBI_COLUMNS));

    foreach ($actors as $actor) {
        foreach (range(1, 5) as $attempt) {
            wbiImport($this, $actor, $emptyFile())->wasteBulkImportResult();
        }
    }

    wbiImport($this, $thirdActor, $emptyFile())->assertStatus(429);
});

// ---- Spec 018 (T007, FR-001, FR-002, FR-008, research R2): subida en segundo plano ----

test('spec 018 FR-002 un archivo válido responde 202 con la carga en cola, guarda el archivo, registra WASTE_BULK_IMPORT_QUEUED y despacha a bulk-import', function () {
    Queue::fake();
    $organization = wbiOrganization();
    $actor = wbiActor(['wastes.create'], $organization->id);
    $file = wbiFile(['nombre' => 'En Cola']);
    $sha256 = hash_file('sha256', $file->getRealPath());

    $response = $this->actingAs($actor)
        ->withHeaders(['User-Agent' => str_repeat('A', 600)])
        ->postJson('/api/admin/wastes/bulk-import', ['file' => $file], ['REMOTE_ADDR' => '198.51.100.20'])
        ->assertAccepted()
        ->assertJsonPath('data.status', 'QUEUED')
        ->assertJsonPath('data.acting_organization.id', $organization->id)
        ->assertJsonPath('data.original_filename', 'residuos.xlsx')
        ->assertJsonPath('data.file_available', true)
        ->assertJsonPath('data.total_rows', null)
        ->assertJsonPath('data.items', null);

    $import = WasteBulkImport::query()->where('uuid', $response->json('data.uuid'))->firstOrFail();
    expect($import->status)->toBe('QUEUED')
        ->and($import->created_by)->toBe($actor->id)
        ->and($import->uploader_organization_id)->toBe($organization->id)
        ->and($import->acting_organization_id)->toBe($organization->id)
        ->and($import->stored_path)->toBe("{$import->uuid}.xlsx")
        ->and($import->storage_disk)->toBe(config('filesystems.bulk_imports_disk'))
        ->and($import->file_sha256)->toBe($sha256)
        ->and($import->request_ip)->toBe('198.51.100.20')
        ->and(mb_strlen($import->request_user_agent))->toBe(500);
    Storage::disk(config('filesystems.bulk_imports_disk'))->assertExists("{$import->uuid}.xlsx");

    // FR-002: nada se procesa dentro de la petición.
    expect(Waste::query()->where('name', 'En Cola')->exists())->toBeFalse();
    Queue::assertPushedOn('bulk-import', ProcessWasteBulkImportJob::class, fn (ProcessWasteBulkImportJob $job) => $job->bulkImportUuid === $import->uuid);

    $log = SecurityLog::query()->where('event_type', 'WASTE_BULK_IMPORT_QUEUED')->sole();
    expect($log->user_id)->toBe($actor->id)
        ->and($log->result)->toBe('SUCCESS')
        ->and($log->ip_address)->toBe('198.51.100.20')
        ->and($log->metadata)->toMatchArray([
            'bulk_import_id' => $import->uuid,
            'on_behalf_of_organization_id' => $organization->id,
            'file_sha256' => $sha256,
            'file_name' => 'residuos.xlsx',
        ]);
});

test('spec 018 R4 una carga del staff queda con uploader_organization_id NULL; la de un Subgestor, con su organización', function (string $who) {
    Queue::fake();
    $generator = wbiOrganization();
    $actor = match ($who) {
        'staff' => wbiPlatformStaffActor(['wastes.create']),
        'subgestor' => (function () use ($generator) {
            $subgestor = Organization::factory()->create();
            GeneratorSubgestorRelationship::factory()->create(['generator_organization_id' => $generator->id, 'subgestor_organization_id' => $subgestor->id]);

            return wbiActor(['wastes.create'], $subgestor->id);
        })(),
    };

    $uuid = wbiImport($this, $actor, wbiFile(['nombre' => 'A Nombre De']), ['on_behalf_of_organization_id' => $generator->id])->assertAccepted()->json('data.uuid');

    $import = WasteBulkImport::query()->where('uuid', $uuid)->sole();
    expect($import->acting_organization_id)->toBe($generator->id)
        ->and($import->uploader_organization_id)->toBe($who === 'staff' ? null : $actor->tenant_organization_id);
})->with(['staff', 'subgestor']);

test('spec 018 FR-001 un archivo inválido responde 422 con el mensaje de hoy, sin carga ni archivo', function (string $case) {
    Queue::fake();
    $actor = wbiActor(['wastes.create'], wbiOrganization()->id);
    $file = match ($case) {
        'sin la hoja' => wbiXlsxFile(implode(',', WBI_COLUMNS)."\n".wbiRow(), 'Hoja1'),
        'no es xlsx' => UploadedFile::fake()->createWithContent('residuos.csv', implode(',', WBI_COLUMNS)."\n".wbiRow()),
    };

    wbiImport($this, $actor, $file)->assertUnprocessable()->assertJsonValidationErrors(['file' => match ($case) {
        'sin la hoja' => 'El archivo no tiene la hoja "Residuos". Descarga la plantilla y llénala ahí.',
        'no es xlsx' => 'El archivo no es un Excel (.xlsx) válido. Descarga la plantilla y vuelve a intentarlo.',
    }]);

    expect(WasteBulkImport::query()->count())->toBe(0)
        ->and(Storage::disk(config('filesystems.bulk_imports_disk'))->allFiles())->toBe([]);
    Queue::assertNothingPushed();
})->with(['sin la hoja', 'no es xlsx']);

test('spec 018 R2 FR-001 una organización destino inactiva responde 422 con el campo y el mensaje de la spec 001, sin carga ni archivo', function (string $who) {
    Queue::fake();
    $generator = wbiOrganization();
    [$actor, $extra, $field, $message] = match ($who) {
        'staff' => [wbiPlatformStaffActor(['wastes.create']), ['on_behalf_of_organization_id' => $generator->id], 'on_behalf_of_organization_id', 'La organización seleccionada está inactiva.'],
        'propia' => [wbiActor(['wastes.create'], $generator->id), [], 'organization', 'Tu organización está inactiva.'],
        'de un Generador' => (function () use ($generator) {
            $subgestor = Organization::factory()->create();
            GeneratorSubgestorRelationship::factory()->create(['generator_organization_id' => $generator->id, 'subgestor_organization_id' => $subgestor->id]);

            return [wbiActor(['wastes.create'], $subgestor->id), ['on_behalf_of_organization_id' => $generator->id], 'organization', 'La organización seleccionada está inactiva.'];
        })(),
    };
    $generator->forceFill(['is_active' => false])->save();

    wbiImport($this, $actor, wbiFile(['nombre' => 'Inactiva']), $extra)
        ->assertUnprocessable()
        ->assertJsonValidationErrors([$field => $message]);

    expect(WasteBulkImport::query()->count())->toBe(0)
        ->and(Storage::disk(config('filesystems.bulk_imports_disk'))->allFiles())->toBe([]);
    Queue::assertNothingPushed();
})->with(['staff', 'propia', 'de un Generador']);

test('spec 018 aclaración 2 FR-001 si la organización de quien sube está inactiva, la carga a nombre de un Generador activo responde 422, sin carga ni archivo', function () {
    Queue::fake();
    $generator = wbiOrganization();
    $subgestor = Organization::factory()->create();
    GeneratorSubgestorRelationship::factory()->create(['generator_organization_id' => $generator->id, 'subgestor_organization_id' => $subgestor->id]);
    $actor = wbiActor(['wastes.create'], $subgestor->id);
    $subgestor->forceFill(['is_active' => false])->save();

    wbiImport($this, $actor, wbiFile(['nombre' => 'Propia Inactiva']), ['on_behalf_of_organization_id' => $generator->id])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['organization' => 'Tu organización está inactiva.']);

    expect(WasteBulkImport::query()->count())->toBe(0)
        ->and(Storage::disk(config('filesystems.bulk_imports_disk'))->allFiles())->toBe([]);
    Queue::assertNothingPushed();
});

test('spec 018 FR-008 SC-004 si falla el despacho a la cola, la carga queda FAILED con motivo genérico, conserva el archivo, registra el evento y responde 503', function () {
    $actor = wbiActor(['wastes.create'], wbiOrganization()->id);
    config([
        'queue.default' => 'wbi-broken',
        'queue.connections.wbi-broken' => ['driver' => 'redis', 'connection' => 'wbi-no-existe', 'queue' => 'default'],
    ]);

    wbiImport($this, $actor, wbiFile(['nombre' => 'Sin Cola']))
        ->assertStatus(503)
        ->assertJsonPath('message', WasteBulkImportStarter::DISPATCH_FAILED_REASON);

    $import = WasteBulkImport::query()->sole();
    expect($import->status)->toBe(WasteBulkImport::STATUS_FAILED)
        ->and($import->failure_reason)->toBe('No se pudo poner la carga en cola. Vuelve a subir el archivo.')
        ->and($import->finished_at)->not->toBeNull()
        ->and(Waste::query()->where('name', 'Sin Cola')->exists())->toBeFalse();
    Storage::disk(config('filesystems.bulk_imports_disk'))->assertExists("{$import->uuid}.xlsx");

    expect(SecurityLog::query()->where('event_type', 'WASTE_BULK_IMPORT_QUEUED')->count())->toBe(1);
    $failed = SecurityLog::query()->where('event_type', 'WASTE_BULK_IMPORT_FAILED')->sole();
    expect($failed->result)->toBe('FAILURE')
        ->and($failed->metadata)->toMatchArray([
            'bulk_import_id' => $import->uuid,
            'failure_reason' => WasteBulkImportStarter::DISPATCH_FAILED_REASON,
            'file_sha256' => $import->file_sha256,
        ])
        ->and(json_encode($failed->metadata).$failed->description)->not->toContain('wbi-no-existe');
});

test('spec 018 R2 el 403 sin relación activa no deja carga ni archivo', function () {
    Queue::fake();
    $actor = wbiActor(['wastes.create'], Organization::factory()->create()->id);

    wbiImport($this, $actor, wbiFile(['nombre' => 'Sin Relación']), ['on_behalf_of_organization_id' => wbiOrganization()->id])->assertForbidden();

    expect(WasteBulkImport::query()->count())->toBe(0)
        ->and(Storage::disk(config('filesystems.bulk_imports_disk'))->allFiles())->toBe([]);
    Queue::assertNothingPushed();
});
