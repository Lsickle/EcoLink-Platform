<?php

use App\Services\Spreadsheets\TemplateHeaderWriter;
use PhpOffice\PhpSpreadsheet\RichText\RichText;
use PhpOffice\PhpSpreadsheet\Spreadsheet;

// Encabezados guiados de las plantillas de carga masiva (decisión del
// usuario, 2026-11-03): obligatorios en negrita con un ` *` rojo y una nota de
// Excel por columna. Compartido por las plantillas de Generadores y de
// Residuos (spec 003-carga-masiva-residuos-excel, research R2).

test('un encabezado obligatorio va en RichText: el texto en negrita y un asterisco rojo', function () {
    $sheet = (new Spreadsheet)->getActiveSheet();

    TemplateHeaderWriter::write($sheet, 2, 'sede', true, 'Elige la sede.');

    $value = $sheet->getCell('B1')->getValue();
    expect($value)->toBeInstanceOf(RichText::class);
    $runs = $value->getRichTextElements();
    expect($runs)->toHaveCount(2)
        ->and($runs[0]->getText())->toBe('sede')
        ->and($runs[0]->getFont()->getBold())->toBeTrue()
        ->and($runs[1]->getText())->toBe(' *')
        ->and($runs[1]->getFont()->getBold())->toBeTrue()
        ->and($runs[1]->getFont()->getColor()->getRGB())->toBe('FF0000');
});

test('un encabezado opcional va como texto plano, sin asterisco', function () {
    $sheet = (new Spreadsheet)->getActiveSheet();

    TemplateHeaderWriter::write($sheet, 1, 'descripcion', false, 'Opcional.');

    expect($sheet->getCell('A1')->getValue())->toBe('descripcion');
});

test('cada encabezado lleva una nota con autor EcoLink y el texto dado', function () {
    $sheet = (new Spreadsheet)->getActiveSheet();

    TemplateHeaderWriter::write($sheet, 3, 'cantidad', true, "Cantidad generada.\n\nNúmero mayor o igual a 0.");

    $note = $sheet->getComment('C1');
    expect($note->getAuthor())->toBe('EcoLink')
        ->and($note->getText()->getPlainText())->toBe("Cantidad generada.\n\nNúmero mayor o igual a 0.");
});
