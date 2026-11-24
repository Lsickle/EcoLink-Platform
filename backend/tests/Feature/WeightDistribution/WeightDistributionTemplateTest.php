<?php

use App\Models\WeightDistribution;
use App\Services\WeightDistribution\WeightDistributionMatrix;
use App\Services\WeightDistribution\WeightDistributionReadiness;
use App\Services\WeightDistribution\WeightDistributionService;
use App\Services\WeightDistribution\WeightDistributionTemplate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Style\Protection;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Tests\Support\WeightDistributionScenario;
use Tests\Support\WeightDistributionTemplateFile as Tpl;

// Spec 020 (US2, T029; contracts §5, FR-013, research R7): plantilla .xlsx
// pre-llenada de la distribución de un descargue.

beforeEach(function () {
    $this->s = WeightDistributionScenario::make($this);
    $this->distribution = app(WeightDistributionReadiness::class)->evaluate($this->s->reception, $this->s->subgestorLogistics)['distribution'];
    $this->matrix = WeightDistributionMatrix::for($this->distribution);
    [$this->groupA, $this->groupB] = array_column($this->matrix->groups(), 'id');
});

function wd20tKey($test, string $group, int $waste, int $branch): string
{
    return WeightDistributionMatrix::cellKey($test->{$group}, $test->s->wastes[$waste]->id, $test->s->branches[$branch]->id);
}

test('spec 020 FR-013: hojas "Distribucion" visible y "_meta" oculta, con uuid, versión y huella', function () {
    $book = Tpl::fetch($this, $this->s->subgestorLogistics, $this->distribution);
    $meta = $book->getSheetByName(WeightDistributionTemplate::META_SHEET);

    expect($book->getSheetByName(WeightDistributionTemplate::SHEET)->getSheetState())->toBe(Worksheet::SHEETSTATE_VISIBLE)
        ->and($meta->getSheetState())->not->toBe(Worksheet::SHEETSTATE_VISIBLE)
        ->and($meta->getCell('A1')->getValue())->toBe('uuid')
        ->and($meta->getCell('B1')->getValue())->toBe($this->distribution->uuid)
        ->and((int) $meta->getCell('B2')->getValue())->toBe($this->distribution->version)
        ->and($meta->getCell('B3')->getValue())->toBe($this->distribution->structure_hash)
        ->and((string) $meta->getCell('B4')->getValue())->toBe(WeightDistributionTemplate::TEMPLATE_VERSION)
        ->and(json_decode($meta->getCell('B5')->getValue(), true))->toBe(array_column($this->matrix->columns(), 'key'))
        ->and(json_decode($meta->getCell('B6')->getValue(), true))->toBe(array_column($this->matrix->rows(), 'key'));
});

test('spec 020 FR-013: encabezados de tratamiento · gestor y residuo, base por grupo y filas generador / sede', function () {
    $sheet = Tpl::sheet(Tpl::fetch($this, $this->s->subgestorLogistics, $this->distribution));
    $columnA = Tpl::columnOf($sheet, "{$this->groupA}:{$this->s->wastes[1]->id}");
    $columnB = Tpl::columnOf($sheet, "{$this->groupB}:{$this->s->wastes[2]->id}");
    $row = Tpl::rowOf($sheet, (string) $this->s->branches[1]->id);

    expect((string) $sheet->getCell('A1')->getValue())->toContain($this->s->reception->route->route_code)
        ->and($sheet->getCell([$columnA, WeightDistributionTemplate::GROUP_ROW])->getValue())->toBe('A Incineración · '.$this->s->receiver->legal_name)
        ->and($sheet->getCell([$columnA, WeightDistributionTemplate::WASTE_ROW])->getValue())->toBe('Residuo W1')
        ->and((string) $sheet->getCell([$columnA, WeightDistributionTemplate::BASE_ROW])->getValue())->toContain('101')
        ->and((string) $sheet->getCell([$columnB, WeightDistributionTemplate::BASE_ROW])->getValue())->toContain('30,3')
        ->and($sheet->getCell([1, $row])->getValue())->toBe('Generador 1')
        ->and($sheet->getCell([2, $row])->getValue())->toBe('Sede G1')
        ->and($sheet->getColumnDimensionByColumn(WeightDistributionTemplate::KEY_COLUMN)->getVisible())->toBeFalse()
        ->and($sheet->getRowDimension(WeightDistributionTemplate::KEY_ROW)->getVisible())->toBeFalse();
});

test('spec 020 FR-013: las celdas con carga traen la sugerencia y van desbloqueadas; las sin carga, bloqueadas y en gris', function () {
    $book = Tpl::fetch($this, $this->s->subgestorLogistics, $this->distribution);
    $sheet = Tpl::sheet($book);
    // Por coordenada: PhpSpreadsheet desliga un `Cell` anterior al pedir otro.
    $enabled = Tpl::coordinate($book, wd20tKey($this, 'groupB', 2, 1));
    $locked = Tpl::coordinate($book, wd20tKey($this, 'groupA', 1, 3));

    expect((float) $sheet->getCell($enabled)->getValue())->toBe(30.3)
        ->and($sheet->getStyle($enabled)->getProtection()->getLocked())->toBe(Protection::PROTECTION_UNPROTECTED)
        ->and($sheet->getCell($locked)->getValue())->toBeNull()
        ->and($sheet->getStyle($locked)->getProtection()->getLocked())->not->toBe(Protection::PROTECTION_UNPROTECTED)
        ->and($sheet->getStyle($locked)->getFill()->getStartColor()->getRGB())->toBe(WeightDistributionTemplate::LOCKED_FILL)
        ->and($sheet->getProtection()->getSheet())->toBeTrue();
});

test('spec 020 FR-013: con un borrador guardado, la plantilla trae los valores del borrador', function () {
    $cells = array_map(fn (array $cell) => $cell['quantity_kg'], $this->matrix->cells());
    $cells[wd20tKey($this, 'groupA', 1, 1)] = '12.345';
    $cells[wd20tKey($this, 'groupB', 3, 3)] = null;
    WeightDistributionService::saveDraft($this->distribution, $this->s->subgestorLogistics, 1, $cells);

    $book = Tpl::fetch($this, $this->s->subgestorLogistics, $this->distribution->fresh());
    $sheet = Tpl::sheet($book);

    expect((float) $sheet->getCell(Tpl::coordinate($book, wd20tKey($this, 'groupA', 1, 1)))->getValue())->toBe(12.345)
        ->and($sheet->getCell(Tpl::coordinate($book, wd20tKey($this, 'groupB', 3, 3)))->getValue())->toBeNull()
        ->and((int) $book->getSheetByName(WeightDistributionTemplate::META_SHEET)->getCell('B2')->getValue())->toBe(2);
});

test('spec 020 R7: los nombres que empiezan por = + - @ se escriben como texto con prefijo de comilla (inyección de fórmulas)', function () {
    $this->s->generators[1]->forceFill(['legal_name' => '=HYPERLINK("http://x.test","clic")'])->save();
    $this->s->branches[1]->forceFill(['name' => '@SUM(1+1)'])->save();

    $sheet = Tpl::sheet(Tpl::fetch($this, $this->s->subgestorLogistics, $this->distribution));
    $row = Tpl::rowOf($sheet, (string) $this->s->branches[1]->id);

    foreach ([1, 2] as $column) {
        expect($sheet->getCell([$column, $row])->getDataType())->toBe(DataType::TYPE_STRING)
            ->and($sheet->getStyle([$column, $row])->getQuotePrefix())->toBeTrue();
    }
    expect($sheet->getCell([1, $row])->getValue())->toBe('=HYPERLINK("http://x.test","clic")');
});

test('spec 020 contracts §5: nombre del archivo distribucion-{recorrido}-{fecha}.xlsx', function () {
    $response = Tpl::download($this, $this->s->subgestorLogistics, $this->distribution)->assertOk();
    $date = $this->s->reception->weighed_at->setTimezone('America/Bogota')->format('Y-m-d');
    $route = preg_replace('/[^A-Za-z0-9_-]+/', '-', $this->s->reception->route->route_code);

    expect($response->headers->get('Content-Disposition'))->toContain("distribucion-{$route}-{$date}.xlsx")
        ->and($response->headers->get('Content-Type'))->toContain('spreadsheetml');
});

test('spec 020 contracts §5 FR-018: 403 sin manage o sin poder gestionarla; 404 para la ajena', function () {
    Tpl::download($this, $this->s->subgestorDriver, $this->distribution)->assertForbidden();
    Tpl::download($this, $this->s->receiverLogistics, $this->distribution)->assertForbidden();
    Tpl::download($this, $this->s->staff, $this->distribution)->assertForbidden();
    Tpl::download($this, $this->s->strangerLogistics, $this->distribution)->assertNotFound()
        ->assertJsonPath('message', WeightDistribution::NOT_FOUND_MESSAGE);
});

test('spec 020 contracts §5 FR-010: 422 CONFIRMED_IMMUTABLE si está confirmada', function () {
    $confirmed = WeightDistributionService::confirm($this->distribution, $this->s->subgestorLogistics, 1);

    Tpl::download($this, $this->s->subgestorLogistics, $confirmed)->assertUnprocessable()->assertJsonPath('code', 'CONFIRMED_IMMUTABLE');
});
