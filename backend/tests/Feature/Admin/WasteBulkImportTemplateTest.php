<?php

use App\Models\Branch;
use App\Models\GenerationFrequency;
use App\Models\GeneratorGestorRelationship;
use App\Models\GeneratorSubgestorRelationship;
use App\Models\MeasurementUnit;
use App\Models\Organization;
use App\Models\Permission;
use App\Models\PhysicalState;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\SecurityLog;
use App\Models\User;
use App\Models\UserRole;
use App\Models\WasteCategory;
use App\Services\WasteBulkImportTemplate;
use PhpOffice\PhpSpreadsheet\Cell\DataValidation;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\RichText\RichText;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

// Plantilla .xlsx de la Carga Masiva de Residuos (spec
// 003-carga-masiva-residuos-excel, decisiones del usuario 2026-11-03): armada
// para UNA organización, con sus sedes activas y los catálogos de un solo
// valor en listas desplegables por nombre, encabezados obligatorios con `*`
// rojo y una nota por columna. Prefijo `wbt` en los helpers para no colisionar
// con los de otros archivos de test.

const WBT_URL = '/api/admin/wastes/bulk-import/template';

function wbtActor(array $codes = ['wastes.create'], ?int $tenantOrganizationId = null): User
{
    $actor = User::factory()->create(['tenant_organization_id' => $tenantOrganizationId ?? Organization::factory()->create()->id]);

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

function wbtPlatformStaffActor(): User
{
    $platform = Organization::query()->where('is_platform_tenant', true)->first()
        ?? Organization::factory()->create(['is_platform_tenant' => true]);

    return wbtActor(['wastes.create'], $platform->id);
}

function wbtDownload($test, User $actor, array $query = []): Spreadsheet
{
    $response = $test->actingAs($actor)->get(WBT_URL.($query === [] ? '' : '?'.http_build_query($query)))->assertOk();
    expect($response->headers->get('content-type'))->toContain('spreadsheetml')
        ->and($response->headers->get('content-disposition'))->toContain('plantilla-carga-masiva-residuos.xlsx');

    $path = tempnam(sys_get_temp_dir(), 'wbt').'.xlsx';
    file_put_contents($path, $response->streamedContent());

    return IOFactory::createReader('Xlsx')->load($path);
}

/** @return list<string> */
function wbtCatalog(Spreadsheet $spreadsheet, string $sheet): array
{
    return array_values(array_filter(array_column($spreadsheet->getSheetByName($sheet)->toArray(), 0), fn ($value) => $value !== null));
}

function wbtHeaderName(mixed $value): string
{
    return preg_replace('/\s*\*$/', '', (string) $value);
}

function wbtColumnLetter(Worksheet $sheet, string $header): string
{
    foreach ($sheet->getRowIterator(1, 1)->current()->getCellIterator() as $cell) {
        if (wbtHeaderName($cell->getValue()) === $header) {
            return $cell->getColumn();
        }
    }

    throw new RuntimeException("Columna {$header} no encontrada");
}

// ---- Autorización y organización (FR-001, research R3) ----

test('un Generador descarga la plantilla de su propia organización', function () {
    $organization = Organization::factory()->create();
    Branch::factory()->create(['organization_id' => $organization->id, 'name' => 'Planta Propia']);

    $spreadsheet = wbtDownload($this, wbtActor(['wastes.create'], $organization->id));

    expect(wbtCatalog($spreadsheet, 'Sedes'))->toBe(['Planta Propia']);
});

test('un Subgestor o Gestor con relación activa descarga la plantilla del Generador, con las sedes de ese Generador', function (string $relationship) {
    $actingOrganization = Organization::factory()->create();
    $generator = Organization::factory()->create();
    Branch::factory()->create(['organization_id' => $actingOrganization->id, 'name' => 'Sede Del Subgestor']);
    Branch::factory()->create(['organization_id' => $generator->id, 'name' => 'Sede Del Generador']);

    if ($relationship === 'subgestor') {
        GeneratorSubgestorRelationship::factory()->create(['generator_organization_id' => $generator->id, 'subgestor_organization_id' => $actingOrganization->id]);
    } else {
        GeneratorGestorRelationship::factory()->create(['generator_organization_id' => $generator->id, 'gestor_organization_id' => $actingOrganization->id]);
    }

    $spreadsheet = wbtDownload($this, wbtActor(['wastes.create'], $actingOrganization->id), ['on_behalf_of_organization_id' => $generator->id]);

    expect(wbtCatalog($spreadsheet, 'Sedes'))->toBe(['Sede Del Generador']);
})->with(['subgestor', 'gestor']);

test('sin relación activa con el Generador indicado responde 403 y deja un evento de seguridad FAILURE', function () {
    $subgestor = Organization::factory()->create();
    $generator = Organization::factory()->create();
    GeneratorSubgestorRelationship::factory()->revoked()->create(['generator_organization_id' => $generator->id, 'subgestor_organization_id' => $subgestor->id]);
    $actor = wbtActor(['wastes.create'], $subgestor->id);

    $this->actingAs($actor)->get(WBT_URL.'?on_behalf_of_organization_id='.$generator->id)->assertForbidden();

    $log = SecurityLog::query()->where('event_type', 'WASTE_BULK_IMPORT_EXECUTED')->where('result', 'FAILURE')->first();
    expect($log)->not->toBeNull()
        ->and($log->user_id)->toBe($actor->id)
        ->and($log->metadata['on_behalf_of_organization_id'])->toBe($generator->id);
});

test('platform staff exige on_behalf_of_organization_id (422 si falta o no existe) y descarga la de esa organización', function () {
    $staff = wbtPlatformStaffActor();
    $generator = Organization::factory()->create();
    Branch::factory()->create(['organization_id' => $generator->id, 'name' => 'Sede Elegida Por Staff']);

    // El nombre del campo sale en español ("organización"), no el técnico.
    $this->actingAs($staff)->getJson(WBT_URL)->assertUnprocessable()
        ->assertJsonValidationErrors(['on_behalf_of_organization_id' => 'El campo organización es obligatorio.']);
    $this->actingAs($staff)->getJson(WBT_URL.'?on_behalf_of_organization_id=999999')->assertUnprocessable();

    expect(wbtCatalog(wbtDownload($this, $staff, ['on_behalf_of_organization_id' => $generator->id]), 'Sedes'))->toBe(['Sede Elegida Por Staff']);
});

test('sin permiso para crear residuos responde 403', function () {
    $this->actingAs(wbtActor([]))->get(WBT_URL)->assertForbidden();
});

test('hallazgo #9: la descarga de la plantilla tiene límite de 10 por minuto por usuario', function () {
    $actor = wbtActor();

    foreach (range(1, 10) as $attempt) {
        $this->actingAs($actor)->get(WBT_URL)->assertOk();
    }

    $this->actingAs($actor)->get(WBT_URL)->assertStatus(429);
});

// ---- Contenido (FR-002 a FR-007, data-model.md) ----

test('la hoja activa es Residuos, con las 14 columnas en el orden de data-model', function () {
    $spreadsheet = wbtDownload($this, wbtActor());
    $capture = $spreadsheet->getSheetByName(WasteBulkImportTemplate::CAPTURE_SHEET);

    $expected = [
        'nombre', 'sede', 'categoria_residuo', 'cantidad', 'unidad_medida', 'frecuencia_generacion',
        'codigos_corrientes', 'codigos_un', 'estado_fisico', 'codigos_caracteristicas_peligrosidad',
        'codigo_residuo', 'descripcion', 'referencia_interna',
        'observaciones_operativas',
    ];

    expect(WasteBulkImportTemplate::CAPTURE_SHEET)->toBe('Residuos')
        ->and(WasteBulkImportTemplate::COLUMNS)->toBe($expected)
        ->and(array_map(wbtHeaderName(...), $capture->rangeToArray('A1:'.$capture->getHighestColumn().'1')[0]))->toBe($expected)
        ->and($spreadsheet->getActiveSheet()->getTitle())->toBe('Residuos');
});

// Spec 005 (FR-017, modifica FR-003 de la spec 003): `sede` deja de ser
// obligatoria, así que ya no lleva `*` rojo (antes eran 8 obligatorios).
// RN-041/D-R01 (corrección 2026-11-05): corrientes Y/A y códigos UN también
// pierden el `*` rojo (modifica FR-003 de la spec 003).
test('spec 005 FR-017 y RN-041/D-R01: los 5 encabezados obligatorios llevan un asterisco rojo y los opcionales, incluidos sede, corrientes y códigos UN, no', function () {
    $capture = wbtDownload($this, wbtActor())->getSheetByName(WasteBulkImportTemplate::CAPTURE_SHEET);
    $required = ['nombre', 'categoria_residuo', 'cantidad', 'unidad_medida', 'frecuencia_generacion'];

    expect(WasteBulkImportTemplate::REQUIRED_COLUMNS)->toBe($required);

    foreach (WasteBulkImportTemplate::COLUMNS as $header) {
        $value = $capture->getCell(wbtColumnLetter($capture, $header).'1')->getValue();

        if (in_array($header, $required, true)) {
            expect($value)->toBeInstanceOf(RichText::class);
            $runs = $value->getRichTextElements();
            expect(end($runs)->getText())->toBe(' *')
                ->and(end($runs)->getFont()->getColor()->getRGB())->toBe('FF0000');
        } else {
            expect($value)->toBe($header);
        }
    }
});

test('RN-041/RN-044: cada encabezado trae su nota; corrientes y códigos UN explican la regla de peligrosidad y que se separan con punto y coma', function () {
    $capture = wbtDownload($this, wbtActor())->getSheetByName(WasteBulkImportTemplate::CAPTURE_SHEET);
    $note = fn (string $header) => $capture->getComment(wbtColumnLetter($capture, $header).'1')->getText()->getPlainText();

    foreach (WasteBulkImportTemplate::COLUMNS as $header) {
        expect(trim($note($header)))->not->toBeEmpty("La columna {$header} no tiene nota");
    }

    foreach (['codigos_corrientes', 'codigos_un'] as $header) {
        expect($note($header))->toContain('Opcional', 'característica de peligrosidad', ';');
    }
    expect($note('codigos_corrientes'))->toContain('RN-044');

    // Spec 005 (FR-017): la nota de sede explica el efecto de dejarla vacía
    // o diligenciarla. Reemplaza la aserción anterior ("crea una sede"): con
    // la sede opcional, una organización sin sedes activas ya no queda
    // bloqueada.
    expect($note('sede'))->toContain('Opcional', 'vacía', 'todas las sedes', 'solo en esa sede');
});

test('las hojas de catálogo van VERY HIDDEN, con solo los valores activos y no borrados, ordenados', function () {
    $organization = Organization::factory()->create();
    Branch::factory()->create(['organization_id' => $organization->id, 'name' => 'Planta Norte']);
    Branch::factory()->create(['organization_id' => $organization->id, 'name' => 'Bodega Sur']);
    Branch::factory()->create(['organization_id' => $organization->id, 'name' => 'Sede Inactiva', 'is_active' => false, 'status' => 'INACTIVE']);
    Branch::factory()->create(['organization_id' => $organization->id, 'name' => 'Sede Borrada'])->delete();
    Branch::factory()->create(['name' => 'Sede De Otra Organización']);

    foreach ([
        WasteCategory::class => ['Peligroso', 'Aprovechable'],
        PhysicalState::class => ['Sólido', 'Líquido'],
        MeasurementUnit::class => ['Kilogramo', 'Metro Cúbico'],
        GenerationFrequency::class => ['Mensual', 'Diaria'],
    ] as $model => $names) {
        foreach ($names as $name) {
            $model::factory()->create(['name' => $name]);
        }
        $model::factory()->create(['name' => 'Inactivo '.class_basename($model), 'is_active' => false]);
        $model::factory()->create(['name' => 'Borrado '.class_basename($model)])->delete();
    }

    $spreadsheet = wbtDownload($this, wbtActor(['wastes.create'], $organization->id));

    foreach (['Sedes', 'Categorias', 'EstadosFisicos', 'Unidades', 'Frecuencias'] as $sheet) {
        expect($spreadsheet->getSheetByName($sheet)->getSheetState())->toBe(Worksheet::SHEETSTATE_VERYHIDDEN);
    }

    expect(wbtCatalog($spreadsheet, 'Sedes'))->toBe(['Bodega Sur', 'Planta Norte'])
        ->and(wbtCatalog($spreadsheet, 'Categorias'))->toBe(['Aprovechable', 'Peligroso'])
        ->and(wbtCatalog($spreadsheet, 'EstadosFisicos'))->toBe(['Líquido', 'Sólido'])
        ->and(wbtCatalog($spreadsheet, 'Unidades'))->toBe(['Kilogramo', 'Metro Cúbico'])
        ->and(wbtCatalog($spreadsheet, 'Frecuencias'))->toBe(['Diaria', 'Mensual']);
});

test('sede, categoría, estado físico, unidad y frecuencia tienen lista desplegable hasta la fila 1001 y no en la 1002', function () {
    $capture = wbtDownload($this, wbtActor())->getSheetByName(WasteBulkImportTemplate::CAPTURE_SHEET);

    expect(WasteBulkImportTemplate::LAST_ROW)->toBe(1001);

    foreach (['sede', 'categoria_residuo', 'estado_fisico', 'unidad_medida', 'frecuencia_generacion'] as $header) {
        $column = wbtColumnLetter($capture, $header);

        foreach ([2, 1001] as $row) {
            $validation = $capture->getCell($column.$row)->getDataValidation();
            expect($validation->getType())->toBe(DataValidation::TYPE_LIST, "{$header} fila {$row}")
                ->and($validation->getShowDropDown())->toBeTrue();
        }

        expect($capture->getCell($column.'1002')->getDataValidation()->getType())->toBe(DataValidation::TYPE_NONE);
    }

    // Las demás columnas no tienen lista.
    expect($capture->getCell(wbtColumnLetter($capture, 'nombre').'2')->getDataValidation()->getType())->toBe(DataValidation::TYPE_NONE);
});

test('las columnas de códigos, fecha y referencia van en formato texto', function () {
    $capture = wbtDownload($this, wbtActor())->getSheetByName(WasteBulkImportTemplate::CAPTURE_SHEET);
    $textColumns = ['codigo_residuo', 'codigos_corrientes', 'codigos_un', 'codigos_caracteristicas_peligrosidad', 'referencia_interna'];

    foreach (WasteBulkImportTemplate::COLUMNS as $header) {
        $format = $capture->getStyle(wbtColumnLetter($capture, $header).'2')->getNumberFormat()->getFormatCode();

        if (in_array($header, $textColumns, true)) {
            expect($format)->toBe(NumberFormat::FORMAT_TEXT, $header);
        } else {
            expect($format)->not->toBe(NumberFormat::FORMAT_TEXT, $header);
        }
    }
});

// Hallazgo B4 (especialista-seguridad, 2026-11-03): el nombre de una sede lo
// escribe el tenant y llega al Excel que descarga otro usuario (p. ej. el
// Gestor vinculado). Debe quedar como texto, nunca como fórmula.
test('un nombre de sede que empieza por = queda como texto en la plantilla, no como fórmula', function () {
    $organization = Organization::factory()->create();
    $malicious = '=HYPERLINK("http://example.com","clic")';
    Branch::factory()->create(['organization_id' => $organization->id, 'name' => $malicious]);

    $spreadsheet = wbtDownload($this, wbtActor(['wastes.create'], $organization->id));
    $cell = $spreadsheet->getSheetByName('Sedes')->getCell('A1');

    expect($cell->getDataType())->toBe(\PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING)
        ->and($cell->getValue())->toBe($malicious);
});
