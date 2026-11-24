<?php

namespace App\Services\WeightDistribution;

use App\Models\Organization;
use App\Models\User;
use App\Models\WeightDistribution;
use App\Notifications\ConciliationMail;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\Protection;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Spec 020 (US2, T032; contracts §5, FR-013, research R6 y R7): plantilla
 * .xlsx pre-llenada de la matriz de una distribución (Clarification 3).
 *
 * Hoja "Distribucion":
 *   - fila 1: identificación del descargue (recorrido, planta, fecha);
 *   - filas 2 a 4: tratamiento · gestor, residuo y base del grupo, en cada
 *     columna de datos;
 *   - fila 5 (oculta): la llave de cada columna (`{group_id}:{waste_id}`);
 *   - desde la fila 6, una fila por generador / sede: A generador, B sede,
 *     C (oculta) la llave de la fila (`{generator_id}:{branch_id}`), y desde
 *     D las celdas;
 *   - las celdas sin carga van bloqueadas y en gris; la hoja va protegida
 *     SIN contraseña: es una ayuda, no un control (el importador valida igual
 *     las bloqueadas);
 *   - al pie, una fila con la suma de cada grupo (fórmula, solo visual).
 *
 * Hoja "_meta" (muy oculta): uuid, versión, huella de estructura (R6),
 * versión de la plantilla y las llaves de columnas y filas.
 *
 * Inyección de fórmulas (R7): todo texto se escribe como texto explícito, y
 * el que empieza por `=`, `+`, `-`, `@` (o tabulador / retorno) lleva además
 * el prefijo de comilla de Excel, para que al editar la celda no se convierta
 * en fórmula. Los nombres de organizaciones, sedes y residuos los escriben
 * otros tenants.
 */
final class WeightDistributionTemplate
{
    public const SHEET = 'Distribucion';

    public const META_SHEET = '_meta';

    /** Cambia si cambia la forma de la plantilla: una vieja se rechaza (`TEMPLATE_OUTDATED`). */
    public const TEMPLATE_VERSION = '1';

    public const IDENT_ROW = 1;

    public const GROUP_ROW = 2;

    public const WASTE_ROW = 3;

    public const BASE_ROW = 4;

    public const KEY_ROW = 5;

    public const FIRST_DATA_ROW = 6;

    public const GENERATOR_COLUMN = 1;

    public const BRANCH_COLUMN = 2;

    public const KEY_COLUMN = 3;

    public const FIRST_DATA_COLUMN = 4;

    /** Etiqueta de la fila de suma del pie; el importador la salta. */
    public const FOOTER_LABEL = 'Suma del grupo';

    public const LOCKED_FILL = 'D9D9D9';

    private const HEADER_FILL = 'E2EFDA';

    private const KG_FORMAT = '0.000';

    public static function build(WeightDistribution $distribution, User $actor): Spreadsheet
    {
        $distribution->loadMissing(['reception.route:id,route_code', 'reception.receivingBranch:id,name']);
        $matrix = WeightDistributionMatrix::for($distribution);
        $groups = array_column($matrix->groups(), null, 'id');
        $columns = $matrix->columns();
        $rows = $matrix->rows();
        $cells = $matrix->cells();

        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet()->setTitle(self::SHEET);

        self::text($sheet, [1, self::IDENT_ROW], self::identification($distribution, $actor));
        $sheet->getStyle('A1')->getFont()->setBold(true);

        self::text($sheet, [self::GENERATOR_COLUMN, self::WASTE_ROW], 'Generador');
        self::text($sheet, [self::BRANCH_COLUMN, self::WASTE_ROW], 'Sede');
        self::text($sheet, [self::GENERATOR_COLUMN, self::BASE_ROW], 'Base del grupo');

        foreach ($columns as $index => $column) {
            $columnIndex = self::FIRST_DATA_COLUMN + $index;
            $group = $groups[$column['group_id']];
            self::text($sheet, [$columnIndex, self::GROUP_ROW], self::groupLabel($group));
            self::text($sheet, [$columnIndex, self::WASTE_ROW], (string) $column['waste']['name']);
            self::text($sheet, [$columnIndex, self::BASE_ROW], 'Base: '.ConciliationMail::formatKg($group['base_kg']));
            self::text($sheet, [$columnIndex, self::KEY_ROW], $column['key']);
            $sheet->getColumnDimensionByColumn($columnIndex)->setWidth(22);
        }

        $lastColumn = self::FIRST_DATA_COLUMN + max(count($columns), 1) - 1;
        $lastRow = self::FIRST_DATA_ROW + max(count($rows), 1) - 1;
        $headerRange = 'A'.self::GROUP_ROW.':'.Coordinate::stringFromColumnIndex($lastColumn).self::BASE_ROW;
        $sheet->getStyle($headerRange)->getFont()->setBold(true);
        $sheet->getStyle($headerRange)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB(self::HEADER_FILL);
        $sheet->getStyle($headerRange)->getAlignment()->setWrapText(true);

        $dataRange = Coordinate::stringFromColumnIndex(self::FIRST_DATA_COLUMN).self::FIRST_DATA_ROW.':'.Coordinate::stringFromColumnIndex($lastColumn).$lastRow;
        $sheet->getStyle($dataRange)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB(self::LOCKED_FILL);
        $sheet->getStyle($dataRange)->getNumberFormat()->setFormatCode(self::KG_FORMAT);

        foreach ($rows as $rowIndex => $row) {
            $excelRow = self::FIRST_DATA_ROW + $rowIndex;
            self::text($sheet, [self::GENERATOR_COLUMN, $excelRow], (string) $row['generator']['name']);
            self::text($sheet, [self::BRANCH_COLUMN, $excelRow], (string) $row['branch']['name']);
            self::text($sheet, [self::KEY_COLUMN, $excelRow], $row['key']);
            $branchId = $row['branch']['id'];

            foreach ($columns as $columnIndex => $column) {
                $cellKey = WeightDistributionMatrix::cellKey($column['group_id'], $column['waste']['id'], $branchId);

                // La sede ya identifica al generador: la llave de celda no lo lleva (R6).
                if (! isset($cells[$cellKey])) {
                    continue;
                }

                $coordinate = [self::FIRST_DATA_COLUMN + $columnIndex, $excelRow];
                $quantity = $cells[$cellKey]['quantity_kg'];

                if ($quantity !== null) {
                    $sheet->setCellValueExplicit($coordinate, (float) $quantity, DataType::TYPE_NUMERIC);
                }

                $style = $sheet->getStyle($coordinate);
                $style->getProtection()->setLocked(Protection::PROTECTION_UNPROTECTED);
                $style->getFill()->setFillType(Fill::FILL_NONE);
            }
        }

        self::footer($sheet, $columns, $lastRow);

        $sheet->getColumnDimensionByColumn(self::GENERATOR_COLUMN)->setWidth(32);
        $sheet->getColumnDimensionByColumn(self::BRANCH_COLUMN)->setWidth(24);
        $sheet->getColumnDimensionByColumn(self::KEY_COLUMN)->setVisible(false);
        $sheet->getRowDimension(self::KEY_ROW)->setVisible(false);
        $sheet->freezePane(Coordinate::stringFromColumnIndex(self::FIRST_DATA_COLUMN).self::FIRST_DATA_ROW);
        $sheet->getProtection()->setSheet(true);

        self::meta($spreadsheet, $distribution, $columns, $rows);
        $spreadsheet->setActiveSheetIndex(0);

        return $spreadsheet;
    }

    /** Contracts §5: `distribucion-{route_code}-{fecha}.xlsx`, fecha del pesaje en la zona de la organización. */
    public static function filename(WeightDistribution $distribution, User $actor): string
    {
        $distribution->loadMissing('reception.route:id,route_code');
        $route = preg_replace('/[^A-Za-z0-9_-]+/', '-', (string) ($distribution->reception?->route?->route_code ?? 'descargue'));
        $date = ($distribution->reception?->weighed_at ?? now())->copy()->setTimezone(self::timezone($actor))->format('Y-m-d');

        return "distribucion-{$route}-{$date}.xlsx";
    }

    /**
     * Celda de texto: siempre texto explícito; si empieza por un carácter que
     * Excel interpreta como fórmula, con el prefijo de comilla (R7).
     *
     * @param  array{0: int, 1: int}  $coordinate
     */
    private static function text(Worksheet $sheet, array $coordinate, string $value): void
    {
        $sheet->setCellValueExplicit($coordinate, $value, DataType::TYPE_STRING);

        if (preg_match('/^[=+\-@\t\r]/', $value) === 1) {
            $sheet->getStyle($coordinate)->setQuotePrefix(true);
        }
    }

    private static function identification(WeightDistribution $distribution, User $actor): string
    {
        $reception = $distribution->reception;
        $date = $reception?->weighed_at?->copy()->setTimezone(self::timezone($actor))->format('Y-m-d');

        return implode(' · ', array_filter([
            'Distribución de pesos',
            $reception?->route?->route_code === null ? null : 'Recorrido '.$reception->route->route_code,
            $reception?->receivingBranch?->name === null ? null : 'Planta '.$reception->receivingBranch->name,
            $date === null ? null : 'Pesaje '.$date,
        ]));
    }

    /** @param  array{treatment: array{name: ?string}, gestor: array{name: ?string}}  $group */
    public static function groupLabel(array $group): string
    {
        return implode(' · ', array_filter([$group['treatment']['name'], $group['gestor']['name']], fn (?string $name) => filled($name)));
    }

    /**
     * Fila de suma por grupo, en la primera columna de cada grupo (solo
     * visual; el importador la salta por su etiqueta).
     *
     * @param  list<array{key: string, group_id: int}>  $columns
     */
    private static function footer(Worksheet $sheet, array $columns, int $lastRow): void
    {
        $footerRow = $lastRow + 2;
        self::text($sheet, [self::GENERATOR_COLUMN, $footerRow], self::FOOTER_LABEL);
        $sheet->getStyle([self::GENERATOR_COLUMN, $footerRow])->getFont()->setBold(true);

        $spans = [];
        foreach ($columns as $index => $column) {
            $spans[$column['group_id']] ??= [self::FIRST_DATA_COLUMN + $index, self::FIRST_DATA_COLUMN + $index];
            $spans[$column['group_id']][1] = self::FIRST_DATA_COLUMN + $index;
        }

        foreach ($spans as [$first, $last]) {
            $range = Coordinate::stringFromColumnIndex($first).self::FIRST_DATA_ROW.':'.Coordinate::stringFromColumnIndex($last).$lastRow;
            $sheet->setCellValue([$first, $footerRow], "=SUM({$range})");
            $sheet->getStyle([$first, $footerRow])->getNumberFormat()->setFormatCode(self::KG_FORMAT);
            $sheet->getStyle([$first, $footerRow])->getFont()->setBold(true);
        }
    }

    /**
     * @param  list<array{key: string}>  $columns
     * @param  list<array{key: string}>  $rows
     */
    private static function meta(Spreadsheet $spreadsheet, WeightDistribution $distribution, array $columns, array $rows): void
    {
        $meta = $spreadsheet->createSheet()->setTitle(self::META_SHEET);
        $values = [
            'uuid' => $distribution->uuid,
            'version' => (string) $distribution->version,
            'structure_hash' => $distribution->structure_hash,
            'template_version' => self::TEMPLATE_VERSION,
            'column_keys' => json_encode(array_column($columns, 'key'), JSON_THROW_ON_ERROR),
            'row_keys' => json_encode(array_column($rows, 'key'), JSON_THROW_ON_ERROR),
        ];

        $row = 1;
        foreach ($values as $name => $value) {
            $meta->setCellValueExplicit([1, $row], $name, DataType::TYPE_STRING);
            $meta->setCellValueExplicit([2, $row], $value, DataType::TYPE_STRING);
            $row++;
        }

        $meta->setSheetState(Worksheet::SHEETSTATE_VERYHIDDEN);
    }

    private static function timezone(User $actor): string
    {
        return $actor->tenantOrganization?->timezone ?: Organization::DEFAULT_TIMEZONE;
    }
}
