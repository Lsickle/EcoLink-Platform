<?php

use App\Models\BusinessRole;
use App\Models\Country;
use App\Models\Department;
use App\Models\Locality;
use App\Models\Municipality;
use App\Models\Organization;
use App\Models\OrganizationBusinessRole;
use App\Models\Permission;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use App\Models\UserRole;
use App\Services\GeneratorBulkImportTemplate;
use PhpOffice\PhpSpreadsheet\Cell\DataValidation;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

// Plantilla .xlsx de la Carga Masiva de Generadores (decisión del usuario,
// 2026-11-02): reemplaza la plantilla CSV para que la ubicación de cada sede
// (obligatoria desde ese mismo día) se elija de listas desplegables --
// Departamento, Municipio dependiente del departamento, y Localidad -- con
// los catálogos en hojas ocultas.

function gbtActor(string $flag, array $codes): User
{
    $organization = Organization::factory()->create();
    $businessRole = BusinessRole::factory()->create([$flag => true]);
    OrganizationBusinessRole::query()->create([
        'organization_id' => $organization->id, 'business_role_id' => $businessRole->id,
        'assigned_at' => now(), 'is_active' => true,
    ]);

    $actor = User::factory()->create(['tenant_organization_id' => $organization->id]);
    $role = Role::factory()->create();
    foreach ($codes as $code) {
        $permission = Permission::query()->firstOrCreate(['code' => $code], [
            'name' => $code, 'module' => explode('.', $code)[0], 'action' => explode('.', $code)[1],
            'scope' => 'tenant', 'is_system' => true, 'is_active' => true,
        ]);
        RolePermission::query()->create(['role_id' => $role->id, 'permission_id' => $permission->id, 'is_active' => true]);
    }
    UserRole::query()->create(['user_id' => $actor->id, 'role_id' => $role->id, 'is_active' => true]);

    return $actor;
}

/**
 * Colombia con 2 departamentos (uno con Bogotá y sus localidades), más un
 * país y un municipio inactivos que NO deben aparecer en la plantilla.
 *
 * @return array{colombia: Country, bogotaDepartment: Department, antioquia: Department}
 */
function gbtGeography(): array
{
    $colombia = Country::factory()->create(['iso_code' => 'CO', 'name' => 'Colombia', 'is_active' => true]);
    $antioquia = Department::factory()->create(['country_id' => $colombia->id, 'name' => 'ANTIOQUIA']);
    $bogotaDepartment = Department::factory()->create(['country_id' => $colombia->id, 'name' => 'BOGOTÁ D.C.']);
    Municipality::factory()->create(['department_id' => $antioquia->id, 'name' => 'MEDELLÍN']);
    Municipality::factory()->create(['department_id' => $antioquia->id, 'name' => 'ENVIGADO']);
    Municipality::factory()->create(['department_id' => $antioquia->id, 'name' => 'INACTIVO', 'is_active' => false]);
    $bogota = Municipality::factory()->create(['department_id' => $bogotaDepartment->id, 'name' => 'BOGOTA D.C.']);
    Locality::factory()->create(['municipality_id' => $bogota->id, 'name' => 'CHAPINERO']);
    Locality::factory()->create(['municipality_id' => $bogota->id, 'name' => 'USAQUÉN']);

    $other = Country::factory()->create(['iso_code' => 'EC', 'is_active' => false]);
    Department::factory()->create(['country_id' => $other->id, 'name' => 'PICHINCHA']);

    return compact('colombia', 'bogotaDepartment', 'antioquia');
}

function gbtDownload($test, User $actor): Spreadsheet
{
    $response = $test->actingAs($actor)->get('/api/admin/generators/bulk-import/template')->assertOk();
    expect($response->headers->get('content-type'))->toContain('spreadsheetml');

    $path = tempnam(sys_get_temp_dir(), 'gbt').'.xlsx';
    file_put_contents($path, $response->streamedContent());

    return IOFactory::createReader('Xlsx')->load($path);
}

function gbtColumnLetter(Worksheet $sheet, string $header): string
{
    foreach ($sheet->getRowIterator(1, 1)->current()->getCellIterator() as $cell) {
        if ($cell->getValue() === $header) {
            return $cell->getColumn();
        }
    }

    throw new RuntimeException("Columna {$header} no encontrada");
}

test('la plantilla exige el mismo permiso que la carga masiva', function () {
    gbtGeography();
    $actor = gbtActor('can_transport_waste', ['generator_subgestor_relationships.read']);

    $this->actingAs($actor)->get('/api/admin/generators/bulk-import/template')->assertForbidden();
});

test('la hoja de captura trae los encabezados en orden y los catálogos van ocultos', function () {
    gbtGeography();
    $spreadsheet = gbtDownload($this, gbtActor('can_transport_waste', ['generator_subgestor_relationships.create']));

    $capture = $spreadsheet->getSheetByName(GeneratorBulkImportTemplate::CAPTURE_SHEET);
    $headers = $capture->rangeToArray('A1:'.$capture->getHighestColumn().'1')[0];
    expect($headers)->toBe(GeneratorBulkImportTemplate::COLUMNS)
        ->and($headers)->toContain('departamento', 'municipio', 'localidad', 'direccion_sede')
        // Licencia ambiental fuera (decisión del usuario, 2026-11-02): no es
        // un dato que diligencie un Generador.
        ->and($headers)->not->toContain('licencia_ambiental', 'fecha_vencimiento_licencia')
        ->and($spreadsheet->getActiveSheet()->getTitle())->toBe(GeneratorBulkImportTemplate::CAPTURE_SHEET);

    foreach (['Departamentos', 'Municipios', 'Localidades'] as $catalog) {
        expect($spreadsheet->getSheetByName($catalog)->getSheetState())->toBe(Worksheet::SHEETSTATE_VERYHIDDEN);
    }
});

test('los catálogos traen solo la geografía activa de Colombia, municipios agrupados por departamento', function () {
    gbtGeography();
    $spreadsheet = gbtDownload($this, gbtActor('can_treat_waste', ['generator_gestor_relationships.create']));

    $departments = array_column($spreadsheet->getSheetByName('Departamentos')->toArray(), 0);
    expect($departments)->toBe(['ANTIOQUIA', 'BOGOTÁ D.C.']);

    $municipalities = $spreadsheet->getSheetByName('Municipios')->toArray();
    expect($municipalities)->toBe([
        ['ANTIOQUIA', 'ENVIGADO'],
        ['ANTIOQUIA', 'MEDELLÍN'],
        ['BOGOTÁ D.C.', 'BOGOTA D.C.'],
    ]);

    expect(array_column($spreadsheet->getSheetByName('Localidades')->toArray(), 0))->toBe(['CHAPINERO', 'USAQUÉN']);
});

test('departamento, municipio, localidad y tipo de identificación tienen listas desplegables', function () {
    gbtGeography();
    $spreadsheet = gbtDownload($this, gbtActor('can_transport_waste', ['generator_subgestor_relationships.create']));
    $capture = $spreadsheet->getSheetByName(GeneratorBulkImportTemplate::CAPTURE_SHEET);

    $department = gbtColumnLetter($capture, 'departamento');
    foreach (['tipo_identificacion', 'departamento', 'municipio', 'localidad'] as $header) {
        $validation = $capture->getCell(gbtColumnLetter($capture, $header).'2')->getDataValidation();
        expect($validation->getType())->toBe(DataValidation::TYPE_LIST)
            ->and($validation->getShowDropDown())->toBeTrue();
    }

    // Solo NIT, CC y CE (hallazgo C, decisión del usuario 2026-11-03).
    expect($capture->getCell(gbtColumnLetter($capture, 'tipo_identificacion').'2')->getDataValidation()->getFormula1())->toBe('"NIT,CC,CE"');

    // Municipio dependiente: solo el bloque del departamento de la MISMA fila.
    $municipality = $capture->getCell(gbtColumnLetter($capture, 'municipio').'2')->getDataValidation()->getFormula1();
    expect($municipality)->toContain('OFFSET', 'MATCH', 'COUNTIF', '$'.$department.'2');

    // La validación cubre el máximo de filas de la carga, no solo la primera.
    expect($capture->getCell(gbtColumnLetter($capture, 'municipio').'10001')->getDataValidation()->getType())
        ->toBe(DataValidation::TYPE_LIST);
});
