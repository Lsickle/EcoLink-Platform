<?php

namespace App\Services\Spreadsheets;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\RichText\RichText;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Encabezados guiados de las plantillas de carga masiva (decisión del
 * usuario, 2026-11-03): el obligatorio en negrita con un ` *` rojo, el
 * opcional en texto plano, y cada uno con una nota de Excel que explica cómo
 * diligenciar la columna. Movido desde `GeneratorBulkImportTemplate` para que
 * las plantillas de Generadores y de Residuos se vean igual (spec
 * 003-carga-masiva-residuos-excel, research R2). La carga quita el `*` al leer
 * el encabezado (`SafeXlsxReader::headerName()`).
 */
final class TemplateHeaderWriter
{
    public static function write(Worksheet $sheet, int $column, string $header, bool $required, string $note): void
    {
        $cell = Coordinate::stringFromColumnIndex($column).'1';

        if ($required) {
            $text = new RichText;
            $text->createTextRun($header)->getFont()->setBold(true);
            $asterisk = $text->createTextRun(' *')->getFont();
            $asterisk->setBold(true);
            $asterisk->getColor()->setRGB('FF0000');
            $sheet->setCellValue($cell, $text);
        } else {
            $sheet->setCellValue($cell, $header);
        }

        $comment = $sheet->getComment($cell);
        $comment->setAuthor('EcoLink');
        $comment->getText()->createText($note);
        $comment->setWidth('320pt');
        $comment->setHeight('150pt');

        $sheet->getColumnDimensionByColumn($column)->setAutoSize(true);
    }
}
