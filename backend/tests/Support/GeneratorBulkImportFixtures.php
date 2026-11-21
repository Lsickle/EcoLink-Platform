<?php

namespace Tests\Support;

use App\Models\BusinessRole;
use App\Models\Country;
use App\Models\Department;
use App\Models\GeneratorBulkImport;
use App\Models\Locality;
use App\Models\Municipality;
use App\Models\Organization;
use App\Models\OrganizationBusinessRole;
use App\Models\Permission;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use App\Models\UserRole;
use App\Models\UserStatus;
use App\Services\GeneratorBulkImportTemplate;
use Database\Seeders\BranchTypeSeeder;
use Database\Seeders\BusinessRoleSeeder;
use Database\Seeders\OrganizationStatusSeeder;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Spec 001 (T026, T027): ayudantes de los tests del job y de la consulta de
 * la carga masiva de Generadores. Mismo catálogo mínimo y mismo formato de
 * filas que `GeneratorBulkImportControllerTest`.
 */
final class GeneratorBulkImportFixtures
{
    public static function seedCatalogs(TestCase $test): void
    {
        $test->seed(OrganizationStatusSeeder::class);
        $test->seed(BusinessRoleSeeder::class);
        $test->seed(BranchTypeSeeder::class);
        UserStatus::query()->firstOrCreate(['code' => 'ACTIVE'], ['name' => 'Activo', 'is_system' => true, 'is_active' => true]);
        UserStatus::query()->firstOrCreate(['code' => 'PENDING_ACTIVATION'], ['name' => 'Pendiente de activación', 'is_system' => true, 'is_active' => true]);
        UserStatus::query()->firstOrCreate(['code' => 'INACTIVE'], ['name' => 'Inactivo', 'is_system' => true, 'is_active' => true]);
        Role::query()->firstOrCreate(['code' => 'ADMINISTRADOR'], ['name' => 'Administrador', 'is_system' => true, 'is_active' => true]);

        $colombia = Country::query()->firstOrCreate(['iso_code' => 'CO'], ['name' => 'Colombia', 'is_active' => true]);
        $antioquia = Department::factory()->create(['country_id' => $colombia->id, 'name' => 'ANTIOQUIA']);
        Municipality::factory()->create(['department_id' => $antioquia->id, 'name' => 'MEDELLÍN']);
        $bogotaDepartment = Department::factory()->create(['country_id' => $colombia->id, 'name' => 'BOGOTÁ D.C.']);
        $bogota = Municipality::factory()->create(['department_id' => $bogotaDepartment->id, 'name' => 'BOGOTA D.C.']);
        Locality::factory()->create(['municipality_id' => $bogota->id, 'name' => 'CHAPINERO']);
    }

    /**
     * @param  list<string>  $codes
     */
    public static function actor(array $codes, ?int $tenantOrganizationId): User
    {
        $actor = User::factory()->create([
            'tenant_organization_id' => $tenantOrganizationId,
            'organization_id' => $tenantOrganizationId,
            'user_status_id' => UserStatus::query()->where('code', 'ACTIVE')->value('id'),
        ]);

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

    public static function organizationWithCapability(string $flag): Organization
    {
        $organization = Organization::factory()->create();

        OrganizationBusinessRole::query()->create([
            'organization_id' => $organization->id,
            'business_role_id' => BusinessRole::factory()->create([$flag => true])->id,
            'assigned_at' => now(),
            'is_active' => true,
        ]);

        return $organization->fresh();
    }

    public static function generatorOrganization(string $taxId): Organization
    {
        $organization = Organization::factory()->create(['tax_id' => $taxId, 'tax_id_type' => 'NIT']);

        OrganizationBusinessRole::query()->create([
            'organization_id' => $organization->id,
            'business_role_id' => BusinessRole::factory()->create(['can_generate_waste' => true])->id,
            'assigned_at' => now(),
            'is_active' => true,
        ]);

        return $organization->fresh();
    }

    public static function platformOrganization(): Organization
    {
        return Organization::query()->where('is_platform_tenant', true)->first()
            ?? Organization::factory()->create(['is_platform_tenant' => true]);
    }

    public static function header(): string
    {
        return implode(',', GeneratorBulkImportTemplate::COLUMNS);
    }

    /**
     * Fila a partir de columna => valor; la ubicación por defecto es Medellín.
     *
     * @param  array<string, string|null>  $values
     */
    public static function row(array $values): string
    {
        $values += ['departamento' => 'ANTIOQUIA', 'municipio' => 'MEDELLÍN', 'direccion_sede' => 'Calle 1 #2-3'];

        return implode(',', array_map(fn ($column) => (string) ($values[$column] ?? ''), GeneratorBulkImportTemplate::COLUMNS));
    }

    /**
     * Fila válida de un Generador nuevo con NIT y correo derivados de `$n`.
     *
     * @param  array<string, string|null>  $values
     */
    public static function newGeneratorRow(int $n, array $values = []): string
    {
        return self::row($values + [
            'identificacion' => (string) (900100000 + $n),
            'tipo_identificacion' => 'NIT',
            'razon_social' => "Generador {$n} S.A.S.",
            'correo_organizacion' => "contacto{$n}@generador.example.com",
            'nombre_sede' => "Sede {$n}",
        ]);
    }

    /**
     * @param  list<string>  $rows
     */
    public static function xlsx(array $rows, string $sheetTitle = GeneratorBulkImportTemplate::CAPTURE_SHEET): UploadedFile
    {
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet()->setTitle($sheetTitle);

        foreach ([self::header(), ...$rows] as $index => $line) {
            foreach (str_getcsv($line, ',', '"', '') as $column => $value) {
                if ($value !== '') {
                    $sheet->setCellValueExplicit([$column + 1, $index + 1], $value, DataType::TYPE_STRING);
                }
            }
        }

        $path = tempnam(sys_get_temp_dir(), 'gbif').'.xlsx';
        (new Xlsx($spreadsheet))->save($path);

        return new UploadedFile($path, 'generadores.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
    }

    /**
     * Carga en cola con su archivo ya guardado en el disco `bulk_imports`
     * (como la deja `GeneratorBulkImportStarter`).
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function storedImport(User $actor, Organization $acting, UploadedFile $file, array $attributes = []): GeneratorBulkImport
    {
        $uuid = (string) Str::uuid();
        $diskName = config('filesystems.bulk_imports_disk');
        Storage::disk($diskName)->putFileAs('', $file, "{$uuid}.xlsx");

        $import = new GeneratorBulkImport([
            'tenant_organization_id' => $actor->tenant_organization_id,
            'acting_organization_id' => $acting->id,
            'created_by' => $actor->id,
            'link_as' => $attributes['link_as'] ?? 'subgestor',
            'original_filename' => 'generadores.xlsx',
            'file_sha256' => hash_file('sha256', $file->getRealPath()),
            'file_size_bytes' => filesize($file->getRealPath()),
            'storage_disk' => $diskName,
            'stored_path' => "{$uuid}.xlsx",
            'request_ip' => '203.0.113.7',
            'request_user_agent' => 'Navegador de prueba/1.0',
        ]);
        $import->uuid = $uuid;
        $import->forceFill(array_diff_key($attributes, ['link_as' => true]))->save();

        return $import->fresh();
    }
}
