<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\GenerationFrequency;
use App\Models\MeasurementUnit;
use App\Models\Organization;
use App\Models\PhysicalState;
use App\Models\WasteCategory;
use App\Services\Spreadsheets\TemplateHeaderWriter;
use Illuminate\Database\Eloquent\Model;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DataValidation;
use PhpOffice\PhpSpreadsheet\NamedRange;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Plantilla .xlsx de la Carga Masiva de Residuos (spec
 * 003-carga-masiva-residuos-excel, decisiones del usuario 2026-11-03), mismo
 * modelo que `GeneratorBulkImportTemplate`:
 *
 * - Hoja de captura `Residuos`: una fila = un residuo, encabezados = `COLUMNS`
 *   (data-model.md). Obligatorios con `*` rojo y una nota por columna.
 * - Armada para UNA organización (decisión 4): la lista de sedes trae solo
 *   las sedes activas de la organización resuelta por el controller, con la
 *   misma autorización que la carga (research R3).
 * - Catálogos de un solo valor por NOMBRE (decisión 3): categoría, estado
 *   físico, unidad y frecuencia, solo activos y no borrados, en hojas VERY
 *   HIDDEN con un rango con nombre por lista (research R4). Peligrosidad,
 *   corrientes Y/A y códigos UN se siguen escribiendo por código, separados
 *   por `;`, porque admiten varios valores por celda.
 *
 * Las listas son una AYUDA, no una garantía (pegar valores se salta la
 * validación de Excel): la carga vuelve a resolver cada valor contra el
 * catálogo activo (`WasteBulkImportService`).
 */
class WasteBulkImportTemplate
{
    public const CAPTURE_SHEET = 'Residuos';

    // Sin `peso_promedio` ni `fecha_generacion` (decisión del usuario,
    // 2026-11-03: todavía no está claro para qué servirían).
    public const COLUMNS = [
        'nombre', 'sede', 'categoria_residuo', 'cantidad', 'unidad_medida', 'frecuencia_generacion',
        'codigos_corrientes', 'codigos_un', 'estado_fisico', 'codigos_caracteristicas_peligrosidad',
        'codigo_residuo', 'descripcion', 'referencia_interna', 'observaciones_operativas',
    ];

    /**
     * Columnas con `*` rojo (decisión 2 del usuario, 2026-11-03): los datos
     * que exige la declaración (`WasteController::submit()`).
     *
     * RN-041 / D-R01 (corrección del usuario, 2026-11-05) y RN-044 (modifica
     * FR-003 de la spec 003): corrientes Y/A y códigos UN dejaron de llevar
     * `*`. Solo son obligatorios según la peligrosidad; su nota lo explica.
     *
     * Spec 005 (FR-017, modifica FR-003 de la spec 003): `sede` dejó de ser
     * obligatoria. Vacía = el residuo aplica en todas las sedes; con sede =
     * solo en esa (exclusiones para las demás, `WasteBulkImportService`).
     */
    public const REQUIRED_COLUMNS = [
        'nombre', 'categoria_residuo', 'cantidad', 'unidad_medida', 'frecuencia_generacion',
    ];

    /** Mismo tope que la carga (`WasteBulkImportService::MAX_ROWS`) + encabezado. */
    public const LAST_ROW = WasteBulkImportService::MAX_ROWS + 1;

    /** Columnas que Excel no debe convertir a número (ceros a la izquierda, guiones). */
    private const TEXT_COLUMNS = [
        'codigo_residuo', 'codigos_corrientes', 'codigos_un', 'codigos_caracteristicas_peligrosidad',
        'referencia_interna',
    ];

    private const NOTES = [
        'nombre' => "Nombre del residuo, máximo 255 caracteres.\n\nCada fila crea un residuo en Borrador.",
        // Spec 005 (FR-017): explica el efecto de dejarla vacía o diligenciarla.
        'sede' => "Opcional. Déjala vacía para que el residuo aplique en todas las sedes de la organización.\n\nSi eliges una sede de la lista, el residuo aplica solo en esa sede: queda excluido de las demás sedes activas.\n\nSolo aparecen las sedes activas de la organización para la que se descargó esta plantilla.",
        'categoria_residuo' => 'Elige de la lista la categoría del residuo.',
        'cantidad' => "Cantidad generada, en la unidad de medida de la fila.\n\nNúmero mayor o igual a 0; usa punto para los decimales (12.5).",
        'unidad_medida' => 'Elige de la lista la unidad en la que se expresa la cantidad.',
        'frecuencia_generacion' => 'Elige de la lista cada cuánto se genera el residuo.',
        // RN-041 / D-R01 (corrección 2026-11-05) y RN-044.
        'codigos_corrientes' => "Opcional para residuos no peligrosos. Códigos de las corrientes Y/A del residuo (por ejemplo Y1 o A1010).\n\nVarios códigos se separan con punto y coma: Y1;Y2.\n\nSi diligencias una corriente Y/A, el residuo es peligroso y la fila necesita al menos una característica de peligrosidad (RN-044). Si la fila tiene una característica de peligrosidad, necesita esta columna o la de códigos UN.",
        'codigos_un' => "Opcional. Códigos UN del residuo (por ejemplo UN1230).\n\nVarios códigos se separan con punto y coma: UN1230;UN1993.\n\nSi la fila tiene una característica de peligrosidad, necesita esta columna o la de corrientes Y/A.",
        'estado_fisico' => 'Opcional. Elige de la lista el estado físico del residuo.',
        'codigos_caracteristicas_peligrosidad' => "Opcional. Códigos de las características de peligrosidad del residuo.\n\nVarios códigos se separan con punto y coma: COR;TOX.",
        'codigo_residuo' => "Opcional. Código del residuo; no puede repetirse dentro de la organización.\n\nSi lo dejas vacío, el sistema asigna uno.",
        'descripcion' => 'Opcional. Descripción libre del residuo.',
        'referencia_interna' => 'Opcional. Referencia interna de tu organización, máximo 100 caracteres.',
        'observaciones_operativas' => 'Opcional. Observaciones operativas libres.',
    ];

    /**
     * Listas desplegables: columna => [hoja de catálogo, rango con nombre, ayuda].
     */
    private const LISTS = [
        'sede' => ['Sedes', 'LISTA_SEDES', 'Opcional: vacía = todas las sedes; con una sede = solo esa sede.'],
        'categoria_residuo' => ['Categorias', 'LISTA_CATEGORIAS', 'Elige la categoría del residuo.'],
        'estado_fisico' => ['EstadosFisicos', 'LISTA_ESTADOS_FISICOS', 'Opcional: elige el estado físico.'],
        'unidad_medida' => ['Unidades', 'LISTA_UNIDADES', 'Elige la unidad de medida.'],
        'frecuencia_generacion' => ['Frecuencias', 'LISTA_FRECUENCIAS', 'Elige la frecuencia de generación.'],
    ];

    public static function build(Organization $organization): Spreadsheet
    {
        $spreadsheet = new Spreadsheet;
        $capture = $spreadsheet->getActiveSheet()->setTitle(self::CAPTURE_SHEET);

        foreach (self::COLUMNS as $index => $header) {
            TemplateHeaderWriter::write($capture, $index + 1, $header, in_array($header, self::REQUIRED_COLUMNS, true), self::NOTES[$header]);
        }
        $capture->freezePane('A2');

        foreach (self::TEXT_COLUMNS as $header) {
            $capture->getStyle(self::range($header))->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_TEXT);
        }

        $catalogs = [
            'sede' => Branch::query()->where('organization_id', $organization->id)->where('is_active', true)->orderBy('name')->pluck('name')->all(),
            'categoria_residuo' => self::activeNames(WasteCategory::class),
            'estado_fisico' => self::activeNames(PhysicalState::class),
            'unidad_medida' => self::activeNames(MeasurementUnit::class),
            'frecuencia_generacion' => self::activeNames(GenerationFrequency::class),
        ];

        foreach (self::LISTS as $header => [$sheetTitle, $rangeName, $prompt]) {
            $sheet = self::catalogSheet($spreadsheet, $sheetTitle, $catalogs[$header]);
            $spreadsheet->addNamedRange(new NamedRange($rangeName, $sheet, '$A$1:$A$'.max(count($catalogs[$header]), 1)));
            self::addListValidation($capture, $header, $rangeName, $prompt);
        }

        $spreadsheet->setActiveSheetIndex(0);

        return $spreadsheet;
    }

    /**
     * Valores activos (los borrados los excluye `SoftDeletes`), por nombre.
     *
     * @param  class-string<Model>  $modelClass
     * @return list<string>
     */
    private static function activeNames(string $modelClass): array
    {
        return $modelClass::query()->where('is_active', true)->orderBy('name')->pluck('name')->all();
    }

    /**
     * Los nombres se escriben como TEXTO explícito: un nombre que empiece por
     * `=` (una sede la nombra el propio tenant) no debe llegar al Excel como
     * fórmula.
     *
     * @param  list<string>  $names
     */
    private static function catalogSheet(Spreadsheet $spreadsheet, string $title, array $names): Worksheet
    {
        $sheet = $spreadsheet->createSheet()->setTitle($title);
        foreach ($names as $index => $name) {
            $sheet->setCellValueExplicit([1, $index + 1], $name, DataType::TYPE_STRING);
        }
        $sheet->setSheetState(Worksheet::SHEETSTATE_VERYHIDDEN);

        return $sheet;
    }

    private static function addListValidation(Worksheet $sheet, string $header, string $formula, string $prompt): void
    {
        $validation = new DataValidation;
        $validation->setType(DataValidation::TYPE_LIST)
            ->setErrorStyle(DataValidation::STYLE_STOP)
            ->setAllowBlank(true)
            ->setShowDropDown(true)
            ->setShowInputMessage(true)
            ->setShowErrorMessage(true)
            ->setPromptTitle($header)
            ->setPrompt($prompt)
            ->setErrorTitle('Valor no válido')
            ->setError('Elige un valor de la lista.')
            ->setFormula1($formula);

        $sheet->setDataValidation(self::range($header), $validation);
    }

    private static function range(string $header): string
    {
        $column = Coordinate::stringFromColumnIndex(array_search($header, self::COLUMNS, true) + 1);

        return "{$column}2:{$column}".self::LAST_ROW;
    }
}
