<?php

namespace Tests\Support;

use App\Models\Branch;
use App\Models\GenerationFrequency;
use App\Models\HazardCharacteristic;
use App\Models\MeasurementUnit;
use App\Models\Organization;
use App\Models\UserStatus;
use App\Models\User;
use App\Models\WasteBulkImport;
use App\Models\WasteCategory;
use App\Models\WasteOperationalStatus;
use App\Models\WasteStream;
use App\Models\WasteType;
use App\Services\WasteBulkImportTemplate;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Spec 018 (T005, T006, T008, T014): ayudantes de los tests del job y de la
 * consulta de la carga masiva de Residuos. Mismo catálogo mínimo y mismo
 * formato de filas que `WasteBulkImportControllerTest`.
 */
final class WasteBulkImportFixtures
{
    /**
     * Fila COMPLETA por defecto, igual que `WBI_DEFAULT_ROW`: Y8 exige TOX
     * (RN-044).
     *
     * @var array<string, string>
     */
    public const DEFAULT_ROW = [
        'nombre' => 'Residuo', 'sede' => 'Planta Norte', 'categoria_residuo' => 'Industrial', 'cantidad' => '10',
        'unidad_medida' => 'Kilogramo', 'frecuencia_generacion' => 'Mensual', 'codigos_corrientes' => 'Y8',
        'codigos_caracteristicas_peligrosidad' => 'TOX',
    ];

    public static function seedCatalogs(): void
    {
        UserStatus::query()->firstOrCreate(['code' => 'ACTIVE'], ['name' => 'Activo', 'is_system' => true, 'is_active' => true]);
        UserStatus::query()->firstOrCreate(['code' => 'INACTIVE'], ['name' => 'Inactivo', 'is_system' => true, 'is_active' => true]);
        WasteType::query()->firstOrCreate(['code' => 'OPERATIONAL'], ['name' => 'Operacional', 'is_system' => true, 'is_active' => true]);
        MeasurementUnit::query()->firstOrCreate(['code' => 'KG'], ['name' => 'Kilogramo', 'is_system' => true, 'is_active' => true]);
        WasteOperationalStatus::query()->firstOrCreate(['code' => 'ACTIVE'], ['name' => 'Activo', 'is_system' => true, 'is_active' => true]);
        WasteCategory::factory()->create(['code' => 'INDUSTRIAL', 'name' => 'Industrial']);
        GenerationFrequency::factory()->create(['code' => 'MONTHLY', 'name' => 'Mensual']);
        WasteStream::factory()->create(['code' => 'Y8']);
        HazardCharacteristic::factory()->create(['code' => 'TOX']);
    }

    /**
     * Organización con las sedes activas indicadas (por defecto, la sede de
     * la fila por defecto).
     *
     * @param  list<string>  $branches
     */
    public static function organization(array $branches = ['Planta Norte'], array $attributes = []): Organization
    {
        $organization = Organization::factory()->create($attributes);

        foreach ($branches as $name) {
            Branch::factory()->create(['organization_id' => $organization->id, 'name' => $name]);
        }

        return $organization;
    }

    /**
     * @param  list<string>  $codes
     */
    public static function actor(array $codes, ?int $tenantOrganizationId): User
    {
        return GeneratorBulkImportFixtures::actor($codes, $tenantOrganizationId);
    }

    public static function staff(array $codes = ['wastes.create']): User
    {
        return self::actor($codes, GeneratorBulkImportFixtures::platformOrganization()->id);
    }

    /**
     * Hoja de captura con las filas dadas en orden; `null` es una fila
     * "vacía" de Excel (una celda en blanco, como la deja el formato).
     *
     * @param  list<array<string, string|null>|null>  $rows  columna => valor, sobre la fila por defecto
     */
    public static function xlsx(array $rows, string $filename = 'residuos.xlsx'): UploadedFile
    {
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet()->setTitle(WasteBulkImportTemplate::CAPTURE_SHEET);
        $columns = WasteBulkImportTemplate::COLUMNS;

        foreach ($columns as $index => $column) {
            $sheet->setCellValueExplicit([$index + 1, 1], $column, DataType::TYPE_STRING);
        }

        foreach ($rows as $offset => $values) {
            $excelRow = $offset + 2;

            if ($values === null) {
                $sheet->setCellValue([array_search('descripcion', $columns, true) + 1, $excelRow], '');

                continue;
            }

            foreach ($values + self::DEFAULT_ROW as $column => $value) {
                if ($value !== null && $value !== '') {
                    $sheet->setCellValueExplicit([array_search($column, $columns, true) + 1, $excelRow], $value, DataType::TYPE_STRING);
                }
            }
        }

        $path = tempnam(sys_get_temp_dir(), 'wbif').'.xlsx';
        (new Xlsx($spreadsheet))->save($path);

        return new UploadedFile($path, $filename, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
    }

    /**
     * Filas válidas "Residuo 1".."Residuo N" (con la sede por defecto).
     *
     * @return list<array<string, string>>
     */
    public static function validRows(int $count, array $values = []): array
    {
        return array_map(fn (int $n) => ['nombre' => "Residuo {$n}", ...$values], range(1, $count));
    }

    /**
     * Carga en cola con su archivo ya guardado en el disco `bulk_imports`
     * (como la deja `WasteBulkImportStarter`).
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function storedImport(User $actor, Organization $acting, UploadedFile $file, array $attributes = []): WasteBulkImport
    {
        $uuid = (string) Str::uuid();
        $diskName = config('filesystems.bulk_imports_disk');
        Storage::disk($diskName)->putFileAs('', $file, "{$uuid}.xlsx");

        $import = new WasteBulkImport([
            'uploader_organization_id' => $actor->isPlatformStaff() ? null : $actor->tenant_organization_id,
            'acting_organization_id' => $acting->id,
            'created_by' => $actor->id,
            'original_filename' => $file->getClientOriginalName(),
            'file_sha256' => hash_file('sha256', $file->getRealPath()),
            'file_size_bytes' => filesize($file->getRealPath()),
            'storage_disk' => $diskName,
            'stored_path' => "{$uuid}.xlsx",
            'request_ip' => '203.0.113.7',
            'request_user_agent' => 'Navegador de prueba/1.0',
        ]);
        $import->uuid = $uuid;
        $import->forceFill($attributes)->save();

        return $import->fresh();
    }
}
