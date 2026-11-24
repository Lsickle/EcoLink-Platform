<?php

namespace App\Services\WeightDistribution;

use App\Exceptions\CodedUnprocessable;
use App\Models\User;
use App\Models\WeightDistribution;
use App\Models\WeightDistributionImport;
use App\Services\SecurityEventLogger;
use App\Services\Spreadsheets\SafeXlsxReader;
use App\Services\Spreadsheets\UncachedFormula;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;

/**
 * Spec 020 (US2, T033; contracts §6, FR-014, FR-015, research R7 y R11):
 * carga de la plantilla .xlsx de una distribución.
 *
 * Se valida ENTERA antes de aplicar nada; si todo es válido, reemplaza el
 * borrador por completo con `WeightDistributionService::saveDraft()` (sin
 * `expected_version`: la plantilla gana sobre otro guardado mientras la
 * estructura sea la misma, R6). Si no, el borrador no cambia.
 *
 * Orden de los rechazos (422 con código):
 *   1. `INVALID_FILE`: más de 2 MB, no es un .xlsx, zip bomb, sin las hojas
 *      de la plantilla, o más de 500 filas / 300 columnas de datos;
 *   2. `TEMPLATE_OTHER_DISTRIBUTION` (uuid de `_meta`) y `TEMPLATE_OUTDATED`
 *      (huella de estructura o versión de la plantilla distintas);
 *   3. `IMPORT_REJECTED`, con TODOS los errores ubicados (fila, columna,
 *      encabezado, código): primero los de estructura (`STRUCTURE_CHANGED`);
 *      si la estructura está bien, los de cada celda (`NOT_NUMERIC`,
 *      `NEGATIVE`, `TOO_MANY_DECIMALS`, `EMPTY_REQUIRED`,
 *      `LOCKED_CELL_FILLED`, `FORMULA_WITHOUT_VALUE`).
 *
 * Las celdas bloqueadas se validan aquí aunque la hoja esté protegida (la
 * protección es solo una ayuda). Las fórmulas nunca se calculan: se toma el
 * valor que guardó la hoja de cálculo (`SafeXlsxReader` con
 * `cachedFormulaValues`, Clarification 18).
 *
 * Cada carga que llega a leerse queda en `weight_distribution_imports` (sha256,
 * resultado, número de errores y los primeros 200) con su evento de auditoría
 * `WEIGHT_DISTRIBUTION_IMPORT_ACCEPTED` / `_REJECTED`. El archivo no se guarda.
 */
final class WeightDistributionImporter
{
    public const MAX_FILE_BYTES = 2 * 1024 * 1024;

    /** Filas de datos (generador / sede) y columnas de datos (residuo de un grupo). */
    public const MAX_ROWS = 500;

    public const MAX_COLUMNS = 300;

    /** Errores guardados en el registro y devueltos en la respuesta; `error_count` lleva el total. */
    public const MAX_REPORTED_ERRORS = 200;

    public const INVALID_FILE = 'INVALID_FILE';

    public const TEMPLATE_OTHER_DISTRIBUTION = 'TEMPLATE_OTHER_DISTRIBUTION';

    public const TEMPLATE_OUTDATED = 'TEMPLATE_OUTDATED';

    public const IMPORT_REJECTED = 'IMPORT_REJECTED';

    public const STRUCTURE_CHANGED = 'STRUCTURE_CHANGED';

    public const EMPTY_REQUIRED = 'EMPTY_REQUIRED';

    public const LOCKED_CELL_FILLED = 'LOCKED_CELL_FILLED';

    public const FORMULA_WITHOUT_VALUE = 'FORMULA_WITHOUT_VALUE';

    /** Filas del pie (en blanco y suma por grupo). */
    private const FOOTER_ROWS = 2;

    /** T048 (FR-007): dígitos enteros admitidos en una celda numérica (cabe en NUMERIC(18,3) con margen). */
    private const MAX_INTEGER_DIGITS = 12;

    private const TOO_LARGE_MESSAGE = 'El valor es demasiado grande.';

    /**
     * @param  array{ip?: string|null, user_agent?: string|null}  $context
     * @return array{import: WeightDistributionImport, distribution: WeightDistribution}
     */
    public function import(WeightDistribution $distribution, User $actor, UploadedFile $file, array $context = []): array
    {
        $path = (string) $file->getRealPath();
        $record = fn (array $errors, int $errorCount, string $code) => $this->reject($distribution, $actor, $file, $errors, $errorCount, $code, $context);

        if ($path === '' || (int) $file->getSize() > self::MAX_FILE_BYTES) {
            $record([], 1, self::INVALID_FILE);

            throw self::invalidFile('El archivo pesa más de 2 MB.');
        }

        $this->assertFileShape($path, $record);
        $this->assertSameTemplate($path, $distribution, $record);

        $matrix = WeightDistributionMatrix::for($distribution);
        $columns = $matrix->columns();
        $groups = array_column($matrix->groups(), null, 'id');
        $headers = array_map(fn (array $column) => WeightDistributionTemplate::groupLabel($groups[$column['group_id']]).' / '.$column['waste']['name'], $columns);

        // T048 (FR-014): el área completa hasta los topes ya validados por
        // `assertFileShape()`, para ver cualquier valor fuera de la matriz y del pie.
        $sheet = SafeXlsxReader::read($path, WeightDistributionTemplate::SHEET, self::maxColumns(), self::maxRows(), cachedFormulaValues: true);

        $structure = $this->structureErrors($sheet, $columns, $headers, $matrix->rows());
        $errors = $structure['errors'] !== [] ? $structure['errors'] : null;
        $values = [];

        if ($errors === null) {
            ['errors' => $errors, 'values' => $values] = $this->cellErrors($sheet, $columns, $headers, $structure['rows'], $matrix->linesByCell());
        }

        if ($errors !== []) {
            $import = $record($errors, count($errors), self::IMPORT_REJECTED);

            throw CodedUnprocessable::because(
                self::IMPORT_REJECTED, 'file',
                'La plantilla tiene '.count($errors).' '.(count($errors) === 1 ? 'error' : 'errores').'. Corríjalos y vuelva a cargarla; el borrador no cambió.',
                [
                    'import' => ['uuid' => $import->uuid, 'status' => $import->status, 'error_count' => $import->error_count],
                    'errors' => array_slice($errors, 0, self::MAX_REPORTED_ERRORS),
                ],
            );
        }

        return DB::transaction(function () use ($distribution, $actor, $file, $values, $context) {
            $saved = WeightDistributionService::saveDraft($distribution, $actor, null, $values, $context, WeightDistributionService::SOURCE_IMPORT);
            $import = $this->record($distribution, $actor, $file, WeightDistributionImport::STATUS_ACCEPTED, [], 0);
            $this->log($context, $actor, $distribution, $import, WeightDistributionImport::STATUS_ACCEPTED, 'ACCEPTED');

            return ['import' => $import, 'distribution' => $saved];
        });
    }

    /**
     * INVALID_FILE: que sea un .xlsx sano con las dos hojas, y dentro de los
     * topes (sin cargar celdas).
     */
    private function assertFileShape(string $path, callable $record): void
    {
        try {
            $data = SafeXlsxReader::dimensions($path, WeightDistributionTemplate::SHEET);
            SafeXlsxReader::dimensions($path, WeightDistributionTemplate::META_SHEET);
        } catch (ValidationException $exception) {
            $record([], 1, self::INVALID_FILE);

            throw self::invalidFile((string) collect($exception->errors())->flatten()->first());
        }

        if ($data['rows'] > self::maxRows() || $data['columns'] > self::maxColumns()) {
            $record([], 1, self::INVALID_FILE);

            throw self::invalidFile('La plantilla admite hasta '.self::MAX_ROWS.' filas de generadores y '.self::MAX_COLUMNS.' columnas de residuos.');
        }
    }

    /** R6: la plantilla es de esta distribución y de su estructura vigente. */
    private function assertSameTemplate(string $path, WeightDistribution $distribution, callable $record): void
    {
        $meta = [];
        foreach (SafeXlsxReader::read($path, WeightDistributionTemplate::META_SHEET, 2, 10) as $row) {
            $name = SafeXlsxReader::cellToString($row[0] ?? null);

            if ($name !== null) {
                $meta[$name] = SafeXlsxReader::cellToString($row[1] ?? null);
            }
        }

        if (($meta['uuid'] ?? null) !== $distribution->uuid) {
            $record([], 1, self::TEMPLATE_OTHER_DISTRIBUTION);

            throw CodedUnprocessable::because(self::TEMPLATE_OTHER_DISTRIBUTION, 'file', 'La plantilla es de otro descargue. Descargue la plantilla de esta distribución.');
        }

        if (($meta['structure_hash'] ?? null) !== $distribution->structure_hash || ($meta['template_version'] ?? null) !== WeightDistributionTemplate::TEMPLATE_VERSION) {
            $record([], 1, self::TEMPLATE_OUTDATED);

            throw CodedUnprocessable::because(self::TEMPLATE_OUTDATED, 'file', 'La plantilla ya no corresponde a la estructura o a las bases del descargue. Descargue una plantilla nueva.');
        }
    }

    /**
     * FR-014: columnas por la fila oculta de llaves y filas por la columna
     * oculta de llaves. El orden de las filas puede cambiar; agregar, quitar
     * o repetir filas o columnas, no. T048: cualquier celda CON VALOR a la
     * derecha de la matriz (en cualquier fila, también encabezados y pie) o
     * en una fila sin llave que no sea el pie es `STRUCTURE_CHANGED`; las
     * celdas vacías o solo con formato no cuentan (no llegan del lector).
     *
     * @param  array<int, array<int, mixed>>  $sheet
     * @param  list<array{key: string}>  $columns
     * @param  list<string>  $headers
     * @param  list<array{key: string, generator: array{name: ?string}, branch: array{name: ?string}}>  $rows
     * @return array{errors: list<array<string, mixed>>, rows: array<int, string>}
     */
    private function structureErrors(array $sheet, array $columns, array $headers, array $rows): array
    {
        $errors = [];
        $keyRow = $sheet[WeightDistributionTemplate::KEY_ROW] ?? [];
        $firstColumn = WeightDistributionTemplate::FIRST_DATA_COLUMN;

        foreach ($columns as $index => $column) {
            if (SafeXlsxReader::cellToString($keyRow[$firstColumn - 1 + $index] ?? null) !== $column['key']) {
                $errors[] = self::error(null, $firstColumn + $index, $headers[$index], self::STRUCTURE_CHANGED, 'Se agregó, quitó o movió una columna de la plantilla.');
            }
        }

        $extraColumn = $firstColumn - 1 + count($columns);
        $expected = array_column($rows, null, 'key');
        $found = [];

        foreach ($sheet as $excelRow => $cells) {
            foreach (array_slice($cells, $extraColumn, null, true) as $index => $value) {
                if (! self::isBlank($value)) {
                    $errors[] = self::error($excelRow, $index + 1, null, self::STRUCTURE_CHANGED, 'Se agregó una columna a la plantilla.');

                    break;
                }
            }

            if ($excelRow < WeightDistributionTemplate::FIRST_DATA_ROW) {
                continue;
            }

            $key = SafeXlsxReader::cellToString($cells[WeightDistributionTemplate::KEY_COLUMN - 1] ?? null);
            $label = SafeXlsxReader::cellToString($cells[WeightDistributionTemplate::GENERATOR_COLUMN - 1] ?? null);

            if ($key === null || trim($key) === '') {
                $isFooter = $label === WeightDistributionTemplate::FOOTER_LABEL;

                if (! $isFooter && array_any($cells, fn (mixed $value) => ! self::isBlank($value))) {
                    $errors[] = self::error($excelRow, null, null, self::STRUCTURE_CHANGED, 'Se agregó una fila a la plantilla.');
                }

                continue;
            }

            if (! isset($expected[$key]) || in_array($key, $found, true)) {
                $errors[] = self::error($excelRow, null, null, self::STRUCTURE_CHANGED, 'La fila no corresponde a un generador y sede de este descargue.');

                continue;
            }

            $found[$excelRow] = $key;
        }

        foreach (array_diff(array_keys($expected), $found) as $missing) {
            $row = $expected[$missing];
            $errors[] = self::error(null, null, null, self::STRUCTURE_CHANGED, "Falta la fila de {$row['generator']['name']} / {$row['branch']['name']}.");
        }

        return ['errors' => $errors, 'rows' => $found];
    }

    /**
     * FR-014 y R7: valida cada celda de la matriz. Las habilitadas deben traer
     * un número válido; las bloqueadas, nada.
     *
     * @param  array<int, array<int, mixed>>  $sheet
     * @param  list<array{key: string}>  $columns
     * @param  list<string>  $headers
     * @param  array<int, string>  $rows  fila de Excel => llave `{generator_id}:{branch_id}`
     * @param  array<string, mixed>  $enabled
     * @return array{errors: list<array<string, mixed>>, values: array<string, string>}
     */
    private function cellErrors(array $sheet, array $columns, array $headers, array $rows, array $enabled): array
    {
        $errors = [];
        $values = [];

        foreach ($rows as $excelRow => $rowKey) {
            $branchId = substr($rowKey, strpos($rowKey, ':') + 1);

            foreach ($columns as $index => $column) {
                $columnIndex = WeightDistributionTemplate::FIRST_DATA_COLUMN + $index;
                $value = $sheet[$excelRow][$columnIndex - 1] ?? null;
                $cellKey = "{$column['key']}:{$branchId}";
                $at = fn (string $code, string $message) => self::error($excelRow, $columnIndex, $headers[$index], $code, $message);

                if (! isset($enabled[$cellKey])) {
                    if (! self::isBlank($value)) {
                        $errors[] = $at(self::LOCKED_CELL_FILLED, 'Esta celda no corresponde a ninguna carga y debe quedar vacía.');
                    }

                    continue;
                }

                if ($value instanceof UncachedFormula) {
                    $errors[] = $at(self::FORMULA_WITHOUT_VALUE, 'La fórmula no tiene un valor guardado. Ábrala y guárdela en su hoja de cálculo, o escriba el número.');

                    continue;
                }

                if (self::isBlank($value)) {
                    $errors[] = $at(self::EMPTY_REQUIRED, 'La celda tiene carga y no puede quedar vacía.');

                    continue;
                }

                $text = self::cellText($value);

                if ($text === null) {
                    $errors[] = $at(WeightDistributionService::CELL_NOT_NUMERIC, self::TOO_LARGE_MESSAGE);

                    continue;
                }

                $error = WeightDistributionService::cellErrorDetail($text);

                if ($error !== null) {
                    $errors[] = $at($error['code'], $error['message']);

                    continue;
                }

                $values[$cellKey] = $text;
            }
        }

        return ['errors' => $errors, 'values' => $values];
    }

    /**
     * @param  list<array<string, mixed>>  $errors
     * @param  array{ip?: string|null, user_agent?: string|null}  $context
     */
    private function reject(WeightDistribution $distribution, User $actor, UploadedFile $file, array $errors, int $errorCount, string $code, array $context): WeightDistributionImport
    {
        $import = $this->record($distribution, $actor, $file, WeightDistributionImport::STATUS_REJECTED, $errors, $errorCount);
        $this->log($context, $actor, $distribution, $import, WeightDistributionImport::STATUS_REJECTED, $code);

        return $import;
    }

    /** @param  list<array<string, mixed>>  $errors */
    private function record(WeightDistribution $distribution, User $actor, UploadedFile $file, string $status, array $errors, int $errorCount): WeightDistributionImport
    {
        $path = (string) $file->getRealPath();

        return WeightDistributionImport::query()->create([
            'weight_distribution_id' => $distribution->id,
            'uploaded_by' => $actor->id,
            'original_filename' => Str::limit((string) $file->getClientOriginalName(), 250, ''),
            'file_sha256' => $path !== '' && is_readable($path) ? hash_file('sha256', $path) : hash('sha256', ''),
            'status' => $status,
            'error_count' => $errorCount,
            'errors' => $errors === [] ? null : array_slice($errors, 0, self::MAX_REPORTED_ERRORS),
        ]);
    }

    /** @param  array{ip?: string|null, user_agent?: string|null}  $context */
    private function log(array $context, User $actor, WeightDistribution $distribution, WeightDistributionImport $import, string $status, string $outcome): void
    {
        $accepted = $status === WeightDistributionImport::STATUS_ACCEPTED;

        SecurityEventLogger::log(
            $context,
            $accepted ? 'WEIGHT_DISTRIBUTION_IMPORT_ACCEPTED' : 'WEIGHT_DISTRIBUTION_IMPORT_REJECTED',
            $accepted ? 'SUCCESS' : 'FAILURE',
            $accepted ? 'Plantilla de la distribución de pesos cargada.' : 'Plantilla de la distribución de pesos rechazada.',
            $actor,
            [
                'weight_distribution_id' => $distribution->id,
                'weight_distribution_import_id' => $import->id,
                'error_count' => $import->error_count,
                'outcome' => $outcome,
                'acting_organization_id' => $actor->tenant_organization_id,
            ],
        );
    }

    /** @return array{row: ?int, column: ?string, header: ?string, code: string, message: string} */
    private static function error(?int $row, ?int $column, ?string $header, string $code, string $message): array
    {
        return [
            'row' => $row,
            'column' => $column === null ? null : Coordinate::stringFromColumnIndex($column),
            'header' => $header,
            'code' => $code,
            'message' => $message,
        ];
    }

    /**
     * T048 (FR-007): texto de una celda. Un número va a 15 cifras
     * significativas y sin notación científica (`numberToDecimal()`); null si
     * no es finito o pasa de {@see self::MAX_INTEGER_DIGITS} dígitos enteros.
     * Lo demás (negativo, decimales, texto) lo valida `cellErrorDetail()`.
     */
    private static function cellText(mixed $value): ?string
    {
        if (! is_int($value) && ! is_float($value)) {
            return trim((string) SafeXlsxReader::cellToString($value));
        }

        $text = SafeXlsxReader::numberToDecimal($value);

        if ($text === null || strlen(explode('.', ltrim($text, '-'))[0]) > self::MAX_INTEGER_DIGITS) {
            return null;
        }

        return $text;
    }

    /** Última fila admitida: encabezados, {@see self::MAX_ROWS} filas de datos y el pie. */
    private static function maxRows(): int
    {
        return WeightDistributionTemplate::FIRST_DATA_ROW - 1 + self::MAX_ROWS + self::FOOTER_ROWS;
    }

    /** Última columna admitida: generador, sede, llave y {@see self::MAX_COLUMNS} columnas de datos. */
    private static function maxColumns(): int
    {
        return WeightDistributionTemplate::FIRST_DATA_COLUMN - 1 + self::MAX_COLUMNS;
    }

    private static function isBlank(mixed $value): bool
    {
        if ($value instanceof UncachedFormula) {
            return false;
        }

        return $value === null || (is_string($value) && trim($value) === '');
    }

    private static function invalidFile(string $message): CodedUnprocessable
    {
        return CodedUnprocessable::because(self::INVALID_FILE, 'file', $message);
    }
}
