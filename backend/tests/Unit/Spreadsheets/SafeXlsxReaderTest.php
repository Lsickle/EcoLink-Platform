<?php

use App\Services\Spreadsheets\SafeXlsxReader;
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
