<?php

namespace App\Services\Spreadsheets;

use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;
use PhpOffice\PhpSpreadsheet\RichText\RichText;
use Throwable;
use ZipArchive;

/**
 * Lectura de un .xlsx SUBIDO POR EL USUARIO, compartida por las cargas
 * masivas de Generadores y de Residuos (spec 003-carga-masiva-residuos-excel,
 * research R1). Movida desde `GeneratorBulkImportService` para que las dos
 * cargas usen la MISMA copia de estos controles de seguridad, con las
 * salvaguardas de stack-advisor (2026-11-02) para PhpSpreadsheet:
 * - lector XLSX explícito, nunca autodetección: no se activan los lectores
 *   XML/ODS/XLS/HTML, donde se concentran los avisos de seguridad;
 * - tope de contenido descomprimido antes de abrirlo (zip bomb);
 * - solo la hoja de captura, solo valores, sin celdas vacías y sin pasar
 *   del tope de filas (`IReadFilter`);
 * - hallazgo #3 (especialista-seguridad, 2026-11-03): solo las COLUMNAS de la
 *   plantilla. Una sola celda en XFD hacía que `toArray()` armara 16.384
 *   columnas por fila y agotara la memoria;
 * - NUNCA se calculan fórmulas: una fórmula llega como su texto y no pasa
 *   la validación.
 * PhpSpreadsheet solo recibe la ruta temporal local de la subida.
 */
final class SafeXlsxReader
{
    /**
     * Tope del contenido DESCOMPRIMIDO del .xlsx (es un zip): defensa contra
     * zip bombs antes de abrirlo -- recomendación de stack-advisor
     * (2026-11-02). Con el límite de 5 MB de subida y 1000 filas, un archivo
     * legítimo queda muy por debajo.
     */
    public const MAX_UNCOMPRESSED_BYTES = 50 * 1024 * 1024;

    /**
     * Lee `$columnCount` columnas de la hoja `$sheetName`, hasta `$maxRows + 2`
     * filas (encabezado y una fila de más para que el llamador detecte que se
     * pasó del tope). Los valores llegan crudos (número, texto, booleano):
     * convertirlos es del llamador (`cellToString()`).
     *
     * @return array<int, array<int, mixed>> filas indexadas por número de fila de Excel
     */
    public static function read(string $path, string $sheetName, int $columnCount, int $maxRows): array
    {
        $reader = self::readableReader($path, $sheetName);

        $reader->setReadDataOnly(true);
        $reader->setReadEmptyCells(false);
        $reader->setLoadSheetsOnly([$sheetName]);
        $lastRow = $maxRows + 2;
        $reader->setReadFilter(new class($lastRow, $columnCount) implements IReadFilter
        {
            public function __construct(private int $lastRow, private int $lastColumn) {}

            public function readCell(string $columnAddress, int $row, string $worksheetName = ''): bool
            {
                return $row <= $this->lastRow && Coordinate::columnIndexFromString($columnAddress) <= $this->lastColumn;
            }
        });

        $sheet = $reader->load($path)->getSheetByName($sheetName);
        $range = 'A1:'.Coordinate::stringFromColumnIndex($columnCount).min(max($sheet->getHighestDataRow(), 1), $lastRow);

        $rows = [];
        foreach ($sheet->rangeToArray($range, null, false, false, false) as $index => $row) {
            $rows[$index + 1] = $row;
        }

        return $rows;
    }

    /**
     * Spec 001 (FR-001, research R2): lo que `read()` comprueba antes de
     * cargar celdas -- zip bomb, que sea un .xlsx y que tenga la hoja --, con
     * los mismos mensajes. Es barato (no lee celdas), así que la subida lo
     * valida en la petición y rechaza el archivo sin dejar una carga en cola.
     *
     * @throws ValidationException
     */
    public static function assertReadable(string $path, string $sheetName): void
    {
        self::readableReader($path, $sheetName);
    }

    /**
     * Nombre de columna de un encabezado: el `*` rojo que marca los
     * obligatorios en las plantillas (decisión del usuario, 2026-11-03) no
     * forma parte del nombre.
     */
    public static function headerName(mixed $value): string
    {
        $text = $value instanceof RichText ? $value->getPlainText() : (string) ($value ?? '');

        return preg_replace('/\s*\*$/', '', trim($text));
    }

    /**
     * Excel guarda como NÚMERO lo que el usuario tecleó sin formato de texto
     * (un NIT, un teléfono): se devuelve como el texto que el usuario ve.
     */
    public static function cellToString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if (is_bool($value)) {
            return $value ? 'TRUE' : 'FALSE';
        }

        if (is_int($value) || is_float($value)) {
            return is_float($value) && floor($value) === $value ? (string) (int) $value : (string) $value;
        }

        if ($value instanceof RichText) {
            return $value->getPlainText();
        }

        return (string) $value;
    }

    private static function readableReader(string $path, string $sheetName): Xlsx
    {
        self::assertSafeArchive($path);

        $reader = new Xlsx;

        try {
            $sheetNames = array_column($reader->listWorksheetInfo($path), 'worksheetName');
        } catch (Throwable) {
            throw self::invalidFile();
        }

        if (! in_array($sheetName, $sheetNames, true)) {
            throw ValidationException::withMessages(['file' => ['El archivo no tiene la hoja "'.$sheetName.'". Descarga la plantilla y llénala ahí.']]);
        }

        return $reader;
    }

    private static function assertSafeArchive(string $path): void
    {
        $zip = new ZipArchive;

        if ($zip->open($path) !== true) {
            throw self::invalidFile();
        }

        $uncompressed = 0;
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $uncompressed += $zip->statIndex($index)['size'] ?? 0;
        }
        $zip->close();

        if ($uncompressed > self::MAX_UNCOMPRESSED_BYTES) {
            throw ValidationException::withMessages(['file' => ['El archivo es demasiado grande para procesarse.']]);
        }
    }

    private static function invalidFile(): ValidationException
    {
        return ValidationException::withMessages(['file' => ['El archivo no es un Excel (.xlsx) válido. Descarga la plantilla y vuelve a intentarlo.']]);
    }
}
