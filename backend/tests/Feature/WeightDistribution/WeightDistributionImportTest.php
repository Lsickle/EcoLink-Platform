<?php

use App\Models\SecurityLog;
use App\Models\WeightDistribution;
use App\Models\WeightDistributionImport;
use App\Services\WeightDistribution\WeightDistributionMatrix;
use App\Services\WeightDistribution\WeightDistributionReadiness;
use App\Services\WeightDistribution\WeightDistributionService;
use App\Services\WeightDistribution\WeightDistributionTemplate;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use Tests\Support\WeightDistributionScenario;
use Tests\Support\WeightDistributionTemplateFile as Tpl;

// Spec 020 (US2, T030; contracts §6, FR-014, FR-015, research R7): cargar la
// plantilla .xlsx. Se valida entera; si es válida reemplaza el borrador, si
// no, el borrador no cambia y se listan todos los errores ubicados.

beforeEach(function () {
    Storage::fake(config('filesystems.default'));
    $this->s = WeightDistributionScenario::make($this);
    $this->distribution = app(WeightDistributionReadiness::class)->evaluate($this->s->reception, $this->s->subgestorLogistics)['distribution'];
    [$this->groupA, $this->groupB] = array_column(WeightDistributionMatrix::for($this->distribution)->groups(), 'id');
    $this->book = Tpl::fetch($this, $this->s->subgestorLogistics, $this->distribution);
});

function wd20iKey($test, string $group, int $waste, int $branch): string
{
    return WeightDistributionMatrix::cellKey($test->{$group}, $test->s->wastes[$waste]->id, $test->s->branches[$branch]->id);
}

/** Escribe `$value` en la celda de la llave (texto explícito si es string que no es fórmula). */
function wd20iSet(Spreadsheet $book, string $cellKeyOrCoordinate, mixed $value): void
{
    $coordinate = str_contains($cellKeyOrCoordinate, ':') ? Tpl::coordinate($book, $cellKeyOrCoordinate) : $cellKeyOrCoordinate;
    $sheet = Tpl::sheet($book);

    if (is_string($value) && ! str_starts_with($value, '=')) {
        $sheet->setCellValueExplicit($coordinate, $value, DataType::TYPE_STRING);
    } else {
        $sheet->setCellValue($coordinate, $value);
    }
}

/** @return array<string, ?string> cantidades por celda */
function wd20iQuantities(WeightDistribution $distribution): array
{
    return array_map(fn (array $cell) => $cell['quantity_kg'], WeightDistributionMatrix::for($distribution->fresh())->cells());
}

function wd20iImport($test, ?UploadedFile $file = null, $actor = null, ?WeightDistribution $distribution = null)
{
    return Tpl::import($test, $actor ?? $test->s->subgestorLogistics, $distribution ?? $test->distribution, $file ?? Tpl::upload($test->book));
}

test('spec 020 FR-015: la plantilla sin cambios se acepta y el borrador queda igual a la sugerencia', function () {
    $before = wd20iQuantities($this->distribution);

    $response = wd20iImport($this)->assertOk()
        ->assertJsonPath('data.import.status', 'ACCEPTED')
        ->assertJsonPath('data.distribution.uuid', $this->distribution->uuid)
        ->assertJsonPath('data.distribution.version', 2);

    $fresh = $this->distribution->fresh();
    $import = WeightDistributionImport::query()->sole();

    expect(wd20iQuantities($fresh))->toBe($before)
        ->and($fresh->draft_saved_at)->not->toBeNull()
        ->and($fresh->draft_saved_by)->toBe($this->s->subgestorLogistics->id)
        ->and($response->json('data.import.uuid'))->toBe($import->uuid)
        ->and($import->status)->toBe('ACCEPTED')
        ->and($import->error_count)->toBe(0)
        ->and($import->file_sha256)->toMatch('/^[0-9a-f]{64}$/')
        ->and($import->uploaded_by)->toBe($this->s->subgestorLogistics->id)
        ->and(SecurityLog::query()->where('event_type', 'WEIGHT_DISTRIBUTION_IMPORT_ACCEPTED')->sole()->metadata)
        ->toMatchArray(['weight_distribution_id' => $this->distribution->id, 'error_count' => 0]);
});

test('spec 020 FR-015: con valores cambiados reemplaza el borrador entero; descuadrada se acepta como borrador', function () {
    wd20iSet($this->book, wd20iKey($this, 'groupA', 1, 1), 1);
    wd20iSet($this->book, wd20iKey($this, 'groupB', 2, 1), 20.5);
    wd20iSet($this->book, wd20iKey($this, 'groupB', 3, 3), '9.8');

    $response = wd20iImport($this)->assertOk();

    $quantities = wd20iQuantities($this->distribution);
    expect($quantities[wd20iKey($this, 'groupA', 1, 1)])->toBe('1.000')
        ->and($quantities[wd20iKey($this, 'groupA', 1, 2)])->toBe('60.600')
        ->and($quantities[wd20iKey($this, 'groupB', 2, 1)])->toBe('20.500')
        ->and($quantities[wd20iKey($this, 'groupB', 3, 3)])->toBe('9.800')
        ->and($response->json('data.distribution.groups.0.difference_kg'))->toBe('-39.400');
});

test('spec 020 R7 Clarification 18: una fórmula con valor guardado se toma por ese valor', function () {
    wd20iSet($this->book, wd20iKey($this, 'groupB', 2, 1), '=10+20.3');

    wd20iImport($this)->assertOk();

    expect(wd20iQuantities($this->distribution)[wd20iKey($this, 'groupB', 2, 1)])->toBe('30.300');
});

test('spec 020 FR-014: todos los errores en una sola respuesta, ubicados, y el borrador no cambia', function () {
    $before = wd20iQuantities($this->distribution);
    $text = Tpl::coordinate($this->book, wd20iKey($this, 'groupA', 1, 1));
    $locked = Tpl::coordinate($this->book, wd20iKey($this, 'groupA', 1, 3));

    wd20iSet($this->book, $text, 'cuarenta');
    wd20iSet($this->book, wd20iKey($this, 'groupA', 1, 2), -5);
    wd20iSet($this->book, wd20iKey($this, 'groupB', 2, 1), 1.2345);
    wd20iSet($this->book, wd20iKey($this, 'groupB', 3, 3), null);
    wd20iSet($this->book, $locked, 3);

    $response = wd20iImport($this)->assertUnprocessable()
        ->assertJsonPath('code', 'IMPORT_REJECTED')
        ->assertJsonPath('import.status', 'REJECTED')
        ->assertJsonPath('import.error_count', 5);

    $errors = collect($response->json('errors'));
    expect($errors->pluck('code')->sort()->values()->all())->toBe(['EMPTY_REQUIRED', 'LOCKED_CELL_FILLED', 'NEGATIVE', 'NOT_NUMERIC', 'TOO_MANY_DECIMALS']);

    $notNumeric = $errors->firstWhere('code', 'NOT_NUMERIC');
    preg_match('/^([A-Z]+)(\d+)$/', $text, $parts);
    expect($notNumeric['column'])->toBe($parts[1])
        ->and($notNumeric['row'])->toBe((int) $parts[2])
        ->and($notNumeric['header'])->toBe('A Incineración · '.$this->s->receiver->legal_name.' / Residuo W1')
        ->and($notNumeric['message'])->toBeString()->not->toBeEmpty()
        ->and($errors->firstWhere('code', 'LOCKED_CELL_FILLED')['column'].$errors->firstWhere('code', 'LOCKED_CELL_FILLED')['row'])->toBe($locked);

    $import = WeightDistributionImport::query()->sole();
    expect(wd20iQuantities($this->distribution))->toBe($before)
        ->and($this->distribution->fresh()->version)->toBe(1)
        ->and($this->distribution->fresh()->draft_saved_at)->toBeNull()
        ->and($import->status)->toBe('REJECTED')
        ->and($import->error_count)->toBe(5)
        ->and($import->errors)->toEqual($response->json('errors'))
        ->and(SecurityLog::query()->where('event_type', 'WEIGHT_DISTRIBUTION_IMPORT_REJECTED')->sole()->metadata)
        ->toMatchArray(['weight_distribution_id' => $this->distribution->id, 'error_count' => 5]);
});

test('spec 020 R7 Clarification 18: una fórmula sin valor guardado es FORMULA_WITHOUT_VALUE', function () {
    wd20iSet($this->book, wd20iKey($this, 'groupB', 2, 1), '=10+20.3');

    $response = wd20iImport($this, Tpl::upload($this->book, preCalculateFormulas: false))->assertUnprocessable()
        ->assertJsonPath('code', 'IMPORT_REJECTED');

    expect(collect($response->json('errors'))->pluck('code')->all())->toBe(['FORMULA_WITHOUT_VALUE']);
});

test('spec 020 FR-014: agregar o quitar filas o columnas es STRUCTURE_CHANGED', function (string $change) {
    $sheet = Tpl::sheet($this->book);

    match ($change) {
        'fila agregada' => (function () use ($sheet) {
            $sheet->insertNewRowBefore(WeightDistributionTemplate::FIRST_DATA_ROW + 1);
            $sheet->setCellValue([WeightDistributionTemplate::GENERATOR_COLUMN, WeightDistributionTemplate::FIRST_DATA_ROW + 1], 'Generador nuevo');
            $sheet->setCellValue([WeightDistributionTemplate::FIRST_DATA_COLUMN, WeightDistributionTemplate::FIRST_DATA_ROW + 1], 5);
        })(),
        'fila quitada' => $sheet->removeRow(WeightDistributionTemplate::FIRST_DATA_ROW + 1),
        'columna quitada' => $sheet->removeColumnByIndex(WeightDistributionTemplate::FIRST_DATA_COLUMN),
        'columna agregada' => (function () use ($sheet) {
            $sheet->insertNewColumnBeforeByIndex(WeightDistributionTemplate::FIRST_DATA_COLUMN);
            $sheet->setCellValue([WeightDistributionTemplate::FIRST_DATA_COLUMN, WeightDistributionTemplate::FIRST_DATA_ROW], 5);
        })(),
    };

    $response = wd20iImport($this)->assertUnprocessable()->assertJsonPath('code', 'IMPORT_REJECTED');

    expect(collect($response->json('errors'))->pluck('code')->unique()->values()->all())->toBe(['STRUCTURE_CHANGED'])
        ->and($this->distribution->fresh()->version)->toBe(1);
})->with(['fila agregada', 'fila quitada', 'columna quitada', 'columna agregada']);

test('spec 020 FR-014: plantilla de otro descargue → TEMPLATE_OTHER_DISTRIBUTION', function () {
    $other = app(WeightDistributionReadiness::class)->evaluate($this->s->externalReception(), $this->s->subgestorLogistics)['distribution'];
    $otherBook = Tpl::fetch($this, $this->s->subgestorLogistics, $other);

    wd20iImport($this, Tpl::upload($otherBook))->assertUnprocessable()->assertJsonPath('code', 'TEMPLATE_OTHER_DISTRIBUTION');

    expect($this->distribution->fresh()->version)->toBe(1)
        ->and(WeightDistributionImport::query()->sole()->status)->toBe('REJECTED');
});

test('spec 020 FR-014 R6: huella distinta → TEMPLATE_OUTDATED; versión distinta con la misma huella se acepta', function () {
    $meta = $this->book->getSheetByName(WeightDistributionTemplate::META_SHEET);
    $original = $meta->getCell('B3')->getValue();
    $meta->setCellValueExplicit('B3', str_repeat('a', 64), DataType::TYPE_STRING);

    wd20iImport($this)->assertUnprocessable()->assertJsonPath('code', 'TEMPLATE_OUTDATED');

    $meta->setCellValueExplicit('B3', $original, DataType::TYPE_STRING);
    WeightDistributionService::saveDraft($this->distribution, $this->s->subgestorLogistics, 1, wd20iQuantities($this->distribution));
    expect($this->distribution->fresh()->version)->toBe(2);

    wd20iImport($this)->assertOk()->assertJsonPath('data.distribution.version', 3);
});

test('spec 020 contracts §6: INVALID_FILE si no es xlsx, pesa más de 2 MB, es un zip bomb o pasa de 500 filas o 300 columnas', function (string $case) {
    $file = match ($case) {
        'no es xlsx' => UploadedFile::fake()->createWithContent('distribucion.xlsx', "a,b\n1,2\n"),
        'más de 2 MB' => UploadedFile::fake()->create('distribucion.xlsx', 2049, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'),
        'zip bomb' => (function () {
            $file = Tpl::upload($this->book);
            $zip = new ZipArchive;
            $zip->open($file->getRealPath());
            $zip->addFromString('xl/media/relleno.bin', str_repeat("\0", 51 * 1024 * 1024));
            $zip->close();

            return new UploadedFile($file->getRealPath(), 'distribucion.xlsx', null, null, true);
        })(),
        'más de 500 filas' => (function () {
            Tpl::sheet($this->book)->setCellValue('A600', 'x');

            return Tpl::upload($this->book);
        })(),
        'más de 300 columnas' => (function () {
            Tpl::sheet($this->book)->setCellValue([400, 1], 'x');

            return Tpl::upload($this->book);
        })(),
    };

    wd20iImport($this, $file)->assertUnprocessable()->assertJsonPath('code', 'INVALID_FILE');

    expect($this->distribution->fresh()->version)->toBe(1);
})->with(['no es xlsx', 'más de 2 MB', 'zip bomb', 'más de 500 filas', 'más de 300 columnas']);

test('spec 020 FR-010: 422 CONFIRMED_IMMUTABLE sobre una confirmada', function () {
    $confirmed = WeightDistributionService::confirm($this->distribution, $this->s->subgestorLogistics, 1);

    wd20iImport($this, distribution: $confirmed)->assertUnprocessable()->assertJsonPath('code', 'CONFIRMED_IMMUTABLE');
    expect(WeightDistributionImport::query()->count())->toBe(0);
});

test('spec 020 FR-018: 403 para el conductor, la receptora y el staff; 404 idéntico para la ajena', function () {
    foreach ([$this->s->subgestorDriver, $this->s->receiverLogistics, $this->s->staff] as $actor) {
        wd20iImport($this, actor: $actor)->assertForbidden();
    }

    wd20iImport($this, actor: $this->s->strangerLogistics)->assertNotFound()->assertJsonPath('message', WeightDistribution::NOT_FOUND_MESSAGE);
    expect(WeightDistributionImport::query()->count())->toBe(0);
});

test('spec 020 R7: el archivo no se guarda', function () {
    wd20iImport($this)->assertOk();

    expect(Storage::disk(config('filesystems.default'))->allFiles())->toBe([]);
});

// ---- T048 (code review): celdas fuera de la matriz y precisión numérica ----

/** Última columna y fila del pie de la plantilla descargada. */
function wd20iBounds($test): array
{
    $matrix = WeightDistributionMatrix::for($test->distribution);
    $lastColumn = WeightDistributionTemplate::FIRST_DATA_COLUMN - 1 + count($matrix->columns());
    $footerRow = WeightDistributionTemplate::FIRST_DATA_ROW + count($matrix->rows()) + 1;

    return [$lastColumn, $footerRow];
}

test('spec 020 FR-014 T048: un valor fuera de la matriz (columnas a la derecha o filas debajo del pie) es STRUCTURE_CHANGED', function (string $where) {
    [$lastColumn, $footerRow] = wd20iBounds($this);
    $coordinate = match ($where) {
        'dos columnas a la derecha' => [$lastColumn + 2, WeightDistributionTemplate::FIRST_DATA_ROW],
        'varias filas debajo del pie' => [WeightDistributionTemplate::FIRST_DATA_COLUMN, $footerRow + 5],
        'a la derecha del pie' => [$lastColumn + 3, $footerRow],
        'a la derecha del encabezado' => [$lastColumn + 2, WeightDistributionTemplate::GROUP_ROW],
    };
    Tpl::sheet($this->book)->setCellValue($coordinate, 7);

    $response = wd20iImport($this)->assertUnprocessable()->assertJsonPath('code', 'IMPORT_REJECTED');

    expect(collect($response->json('errors'))->pluck('code')->unique()->values()->all())->toBe(['STRUCTURE_CHANGED'])
        ->and(collect($response->json('errors'))->contains(fn (array $error) => $error['row'] === $coordinate[1]))->toBeTrue()
        ->and($this->distribution->fresh()->version)->toBe(1);
})->with(['dos columnas a la derecha', 'varias filas debajo del pie', 'a la derecha del pie', 'a la derecha del encabezado']);

test('spec 020 FR-014 T048: una celda solo con formato fuera de la matriz no cuenta y la plantilla se acepta', function () {
    [$lastColumn, $footerRow] = wd20iBounds($this);
    $sheet = Tpl::sheet($this->book);
    $sheet->getStyle([$lastColumn + 3, $footerRow + 4])->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('FF0000');
    $sheet->getStyle([$lastColumn + 1, WeightDistributionTemplate::FIRST_DATA_ROW])->getFont()->setBold(true);

    wd20iImport($this)->assertOk();
});

test('spec 020 FR-007 T048: los números se toman con 15 cifras significativas, sin notación científica ni redondeo a 14', function () {
    wd20iSet($this->book, wd20iKey($this, 'groupA', 1, 1), 123456789.123);
    wd20iSet($this->book, wd20iKey($this, 'groupA', 1, 2), 123456789012.345);
    wd20iSet($this->book, wd20iKey($this, 'groupB', 2, 1), '=0.1+0.2');

    wd20iImport($this)->assertOk();

    $quantities = wd20iQuantities($this->distribution);
    expect($quantities[wd20iKey($this, 'groupA', 1, 1)])->toBe('123456789.123')
        ->and($quantities[wd20iKey($this, 'groupA', 1, 2)])->toBe('123456789012.345')
        ->and($quantities[wd20iKey($this, 'groupB', 2, 1)])->toBe('0.300');
});

test('spec 020 FR-007 T048: más de 12 dígitos enteros es NOT_NUMERIC "demasiado grande"; más de 3 decimales, TOO_MANY_DECIMALS', function () {
    wd20iSet($this->book, wd20iKey($this, 'groupA', 1, 1), 1e15);
    wd20iSet($this->book, wd20iKey($this, 'groupA', 1, 2), 1234567890123.0);
    wd20iSet($this->book, wd20iKey($this, 'groupB', 2, 1), 12.3456);

    $errors = collect(wd20iImport($this)->assertUnprocessable()->assertJsonPath('code', 'IMPORT_REJECTED')->json('errors'));

    expect($errors->pluck('code')->sort()->values()->all())->toBe(['NOT_NUMERIC', 'NOT_NUMERIC', 'TOO_MANY_DECIMALS'])
        ->and($errors->where('code', 'NOT_NUMERIC')->pluck('message')->unique()->values()->all())->toBe(['El valor es demasiado grande.']);
});
