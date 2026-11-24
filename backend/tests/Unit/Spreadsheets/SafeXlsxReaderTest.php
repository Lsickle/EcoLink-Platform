<?php

use App\Services\Spreadsheets\SafeXlsxReader;
use App\Services\Spreadsheets\UncachedFormula;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\RichText\RichText;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

// Lector seguro compartido por las cargas masivas de Generadores y de
// Residuos (spec 003-carga-masiva-residuos-excel, research R1). Son los
// controles de seguridad que `GeneratorBulkImportService` tenía en privado
// (stack-advisor 2026-11-02; hallazgo #3 y zip bomb de especialista-seguridad,
// 2026-11-03), movidos para que las dos cargas usen la misma copia.

/**
 * @param  array<string, array<int, array<int, mixed>>>  $sheets  [título => [fila => [columna => valor]]]
 */
function sxrFile(array $sheets): string
{
    $spreadsheet = new Spreadsheet;
    $spreadsheet->removeSheetByIndex(0);

    foreach ($sheets as $title => $rows) {
        $sheet = $spreadsheet->createSheet()->setTitle($title);
        foreach ($rows as $row => $cells) {
            foreach ($cells as $column => $value) {
                if (is_string($value) && str_starts_with($value, '=')) {
                    $sheet->setCellValue([$column, $row], $value);
                } elseif (is_string($value)) {
                    $sheet->setCellValueExplicit([$column, $row], $value, DataType::TYPE_STRING);
                } else {
                    $sheet->setCellValue([$column, $row], $value);
                }
            }
        }
    }

    $path = tempnam(sys_get_temp_dir(), 'sxr').'.xlsx';
    (new Xlsx($spreadsheet))->save($path);

    return $path;
}

function sxrValidationMessage(callable $callback): string
{
    try {
        $callback();
    } catch (ValidationException $e) {
        return collect($e->errors())->flatten()->first();
    }

    throw new RuntimeException('Se esperaba una ValidationException.');
}

test('lee solo la hoja pedida, con las filas indexadas por su número de fila de Excel', function () {
    $path = sxrFile([
        'Otra' => [1 => [1 => 'no'], 2 => [1 => 'debe leerse']],
        'Captura' => [1 => [1 => 'nombre', 2 => 'sede'], 2 => [1 => 'Aceite', 2 => 'Norte'], 4 => [1 => 'Chatarra']],
    ]);

    $rows = SafeXlsxReader::read($path, 'Captura', 2, 10);

    expect($rows[1])->toBe(['nombre', 'sede'])
        ->and($rows[2])->toBe(['Aceite', 'Norte'])
        ->and($rows[4])->toBe(['Chatarra', null])
        ->and(array_keys($rows))->toBe([1, 2, 3, 4]);
});

test('hallazgo #3: lee solo las columnas pedidas, aunque haya una celda en XFD', function () {
    $path = sxrFile(['Captura' => [1 => [1 => 'a', 2 => 'b', 3 => 'c'], 2 => [1 => 'x', 5 => 'fuera', 16384 => 'XFD']]]);

    $rows = SafeXlsxReader::read($path, 'Captura', 3, 10);

    foreach ($rows as $row) {
        expect(count($row))->toBe(3);
    }
    expect($rows[2])->toBe(['x', null, null]);
});

test('lee como máximo el tope de filas + 2 (encabezado y una fila para detectar que se pasó)', function () {
    $data = [1 => [1 => 'nombre']];
    foreach (range(2, 20) as $row) {
        $data[$row] = [1 => "fila {$row}"];
    }

    $rows = SafeXlsxReader::read(sxrFile(['Captura' => $data]), 'Captura', 1, 3);

    expect(array_key_last($rows))->toBe(5);
});

test('una fórmula llega como su texto, nunca se calcula', function () {
    $path = sxrFile(['Captura' => [1 => [1 => 'cantidad'], 2 => [1 => '=900555000+666']]]);

    expect(SafeXlsxReader::read($path, 'Captura', 1, 10)[2][0])->toBe('=900555000+666');
});

test('rechaza un archivo que no es .xlsx', function () {
    $path = tempnam(sys_get_temp_dir(), 'sxr').'.csv';
    file_put_contents($path, "nombre,sede\nAceite,Norte\n");

    expect(sxrValidationMessage(fn () => SafeXlsxReader::read($path, 'Captura', 2, 10)))
        ->toBe('El archivo no es un Excel (.xlsx) válido. Descarga la plantilla y vuelve a intentarlo.');
});

test('rechaza un Excel sin la hoja pedida, nombrándola en el mensaje', function () {
    $path = sxrFile(['Hoja1' => [1 => [1 => 'nombre']]]);

    expect(sxrValidationMessage(fn () => SafeXlsxReader::read($path, 'Residuos', 1, 10)))
        ->toBe('El archivo no tiene la hoja "Residuos". Descarga la plantilla y llénala ahí.');
});

test('rechaza un zip cuyo contenido descomprimido supera los 50 MB (zip bomb)', function () {
    $path = sxrFile(['Captura' => [1 => [1 => 'nombre']]]);
    $zip = new ZipArchive;
    $zip->open($path);
    $zip->addFromString('xl/media/relleno.bin', str_repeat("\0", 51 * 1024 * 1024));
    $zip->close();

    expect(SafeXlsxReader::MAX_UNCOMPRESSED_BYTES)->toBe(50 * 1024 * 1024)
        ->and(sxrValidationMessage(fn () => SafeXlsxReader::read($path, 'Captura', 1, 10)))
        ->toBe('El archivo es demasiado grande para procesarse.');
});

test('el nombre de un encabezado ignora el asterisco final de los obligatorios, también en RichText', function () {
    $richText = new RichText;
    $richText->createTextRun('sede');
    $richText->createTextRun(' *');

    expect(SafeXlsxReader::headerName(' nombre * '))->toBe('nombre')
        ->and(SafeXlsxReader::headerName('nombre*'))->toBe('nombre')
        ->and(SafeXlsxReader::headerName('descripcion'))->toBe('descripcion')
        ->and(SafeXlsxReader::headerName($richText))->toBe('sede')
        ->and(SafeXlsxReader::headerName(null))->toBe('');
});

test('convierte a texto lo que Excel guardó como número, sin decimales sobrantes', function () {
    expect(SafeXlsxReader::cellToString(900777888.0))->toBe('900777888')
        ->and(SafeXlsxReader::cellToString(12.5))->toBe('12.5')
        ->and(SafeXlsxReader::cellToString(7))->toBe('7')
        ->and(SafeXlsxReader::cellToString(true))->toBe('TRUE')
        ->and(SafeXlsxReader::cellToString(null))->toBeNull()
        ->and(SafeXlsxReader::cellToString('Y1;Y2'))->toBe('Y1;Y2');
});

// ---- Spec 001 (T024, FR-001, research R2): validación barata al subir ----

test('spec 001 FR-001 assertReadable acepta un .xlsx con la hoja pedida sin cargar celdas', function () {
    $path = sxrFile(['Captura' => [1 => [1 => 'nombre'], 2 => [1 => 'Aceite']]]);

    SafeXlsxReader::assertReadable($path, 'Captura');

    expect(true)->toBeTrue();
});

test('spec 001 FR-001 assertReadable rechaza lo mismo que read() y con el mismo mensaje', function (string $case) {
    $path = match ($case) {
        'no es xlsx' => (function () {
            $path = tempnam(sys_get_temp_dir(), 'sxr').'.csv';
            file_put_contents($path, "nombre,sede\nAceite,Norte\n");

            return $path;
        })(),
        'sin la hoja' => sxrFile(['Hoja1' => [1 => [1 => 'nombre']]]),
        'zip bomb' => (function () {
            $path = sxrFile(['Captura' => [1 => [1 => 'nombre']]]);
            $zip = new ZipArchive;
            $zip->open($path);
            $zip->addFromString('xl/media/relleno.bin', str_repeat("\0", 51 * 1024 * 1024));
            $zip->close();

            return $path;
        })(),
    };

    expect(sxrValidationMessage(fn () => SafeXlsxReader::assertReadable($path, 'Captura')))
        ->toBe(sxrValidationMessage(fn () => SafeXlsxReader::read($path, 'Captura', 1, 10)));
})->with(['no es xlsx', 'sin la hoja', 'zip bomb']);

// ---- Spec 020 (T028, research R7, Clarification 18): valores guardados de las fórmulas ----

/** Un .xlsx con una fórmula; `$withCachedValues` = el escritor guarda el valor calculado (como Excel). */
function sxrFormulaFile(bool $withCachedValues): string
{
    $spreadsheet = new Spreadsheet;
    $sheet = $spreadsheet->getActiveSheet()->setTitle('Captura');
    $sheet->setCellValue('A1', 'cantidad');
    $sheet->setCellValue('A2', 12.5);
    $sheet->setCellValue('A3', '=A2*2');
    $sheet->setCellValueExplicit('A4', 'texto', DataType::TYPE_STRING);

    $path = tempnam(sys_get_temp_dir(), 'sxr').'.xlsx';
    $writer = new Xlsx($spreadsheet);
    $writer->setPreCalculateFormulas($withCachedValues);
    $writer->save($path);

    return $path;
}

test('spec 020 R7: con cachedFormulaValues, una fórmula llega con el valor que guardó la hoja de cálculo', function () {
    $rows = SafeXlsxReader::read(sxrFormulaFile(true), 'Captura', 1, 10, cachedFormulaValues: true);

    expect($rows[3][0])->toEqual(25)
        ->and($rows[2][0])->toEqual(12.5)
        ->and($rows[4][0])->toBe('texto');
});

test('spec 020 R7: con cachedFormulaValues nunca se calcula; sin valor guardado llega el marcador', function () {
    $rows = SafeXlsxReader::read(sxrFormulaFile(false), 'Captura', 1, 10, cachedFormulaValues: true);

    expect($rows[3][0])->toBeInstanceOf(UncachedFormula::class);
});

test('spec 020 R7: sin la opción, la fórmula sigue llegando como su texto (specs 001/018)', function () {
    expect(SafeXlsxReader::read(sxrFormulaFile(true), 'Captura', 1, 10)[3][0])->toBe('=A2*2');
});

test('spec 020 R7: dimensions() da las filas y columnas de la hoja sin cargar celdas, con los mismos controles', function () {
    $path = sxrFile(['Captura' => [1 => [1 => 'a'], 7 => [4 => 'x']]]);

    expect(SafeXlsxReader::dimensions($path, 'Captura'))->toBe(['rows' => 7, 'columns' => 4])
        ->and(sxrValidationMessage(fn () => SafeXlsxReader::dimensions($path, 'Otra')))
        ->toBe('El archivo no tiene la hoja "Otra". Descarga la plantilla y llénala ahí.');
});

// ---- Spec 020 (T048, FR-007): número de celda como decimal de 15 cifras ----

test('spec 020 T048: numberToDecimal da 15 cifras significativas sin notación científica', function () {
    expect(SafeXlsxReader::numberToDecimal(123456789012.345))->toBe('123456789012.345')
        ->and(SafeXlsxReader::numberToDecimal(123456789.123))->toBe('123456789.123')
        ->and(SafeXlsxReader::numberToDecimal(0.1 + 0.2))->toBe('0.3')
        ->and(SafeXlsxReader::numberToDecimal(1e15))->toBe('1000000000000000')
        ->and(SafeXlsxReader::numberToDecimal(1.5e-5))->toBe('0.000015')
        ->and(SafeXlsxReader::numberToDecimal(-12.3456))->toBe('-12.3456')
        ->and(SafeXlsxReader::numberToDecimal(25.0))->toBe('25')
        ->and(SafeXlsxReader::numberToDecimal(0.0))->toBe('0')
        ->and(SafeXlsxReader::numberToDecimal(42))->toBe('42')
        ->and(SafeXlsxReader::numberToDecimal(INF))->toBeNull()
        ->and(SafeXlsxReader::numberToDecimal(NAN))->toBeNull();
});
