<?php

namespace Tests\Support;

use App\Models\User;
use App\Models\WeightDistribution;
use App\Services\WeightDistribution\WeightDistributionTemplate;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Spec 020 (US2, T029 y T030): descargar la plantilla de una distribución,
 * ubicar sus celdas por llave, modificarla y volver a subirla.
 */
final class WeightDistributionTemplateFile
{
    public static function download(TestCase $test, User $actor, WeightDistribution $distribution): TestResponse
    {
        return $test->actingAs($actor)->get("/api/admin/weight-distributions/{$distribution->uuid}/template", ['Accept' => 'application/json']);
    }

    public static function load(TestResponse $response): Spreadsheet
    {
        $path = tempnam(sys_get_temp_dir(), 'wdt').'.xlsx';
        file_put_contents($path, $response->streamedContent());

        return IOFactory::createReader('Xlsx')->load($path);
    }

    public static function fetch(TestCase $test, User $actor, WeightDistribution $distribution): Spreadsheet
    {
        return self::load(self::download($test, $actor, $distribution)->assertOk());
    }

    public static function sheet(Spreadsheet $spreadsheet): Worksheet
    {
        return $spreadsheet->getSheetByName(WeightDistributionTemplate::SHEET);
    }

    /** Coordenada (`E7`) de la celda `{group_id}:{waste_id}:{branch_id}`, por la fila y la columna ocultas de llaves. */
    public static function coordinate(Spreadsheet $spreadsheet, string $cellKey): string
    {
        [$groupId, $wasteId, $branchId] = explode(':', $cellKey);
        $sheet = self::sheet($spreadsheet);

        return Coordinate::stringFromColumnIndex(self::columnOf($sheet, "{$groupId}:{$wasteId}")).self::rowOf($sheet, $branchId);
    }

    public static function columnOf(Worksheet $sheet, string $columnKey): int
    {
        $last = Coordinate::columnIndexFromString($sheet->getHighestColumn());

        for ($column = WeightDistributionTemplate::FIRST_DATA_COLUMN; $column <= $last; $column++) {
            if ((string) $sheet->getCell([$column, WeightDistributionTemplate::KEY_ROW])->getValue() === $columnKey) {
                return $column;
            }
        }

        throw new \RuntimeException("Columna {$columnKey} no encontrada.");
    }

    /** Fila del generador/sede de la sede `$branchId`. */
    public static function rowOf(Worksheet $sheet, string $branchId): int
    {
        for ($row = WeightDistributionTemplate::FIRST_DATA_ROW; $row <= $sheet->getHighestRow(); $row++) {
            $key = (string) $sheet->getCell([WeightDistributionTemplate::KEY_COLUMN, $row])->getValue();

            if ($key !== '' && str_ends_with($key, ":{$branchId}")) {
                return $row;
            }
        }

        throw new \RuntimeException("Fila de la sede {$branchId} no encontrada.");
    }

    public static function upload(Spreadsheet $spreadsheet, bool $preCalculateFormulas = true): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'wdu').'.xlsx';
        $writer = new Xlsx($spreadsheet);
        $writer->setPreCalculateFormulas($preCalculateFormulas);
        $writer->save($path);

        return new UploadedFile($path, 'distribucion.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
    }

    public static function import(TestCase $test, User $actor, WeightDistribution $distribution, UploadedFile $file): TestResponse
    {
        return $test->actingAs($actor)->post("/api/admin/weight-distributions/{$distribution->uuid}/import", ['file' => $file], ['Accept' => 'application/json']);
    }
}
