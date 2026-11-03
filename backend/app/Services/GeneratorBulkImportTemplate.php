<?php

namespace App\Services;

use App\Models\Country;
use App\Models\Department;
use App\Models\Locality;
use App\Models\Municipality;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataValidation;
use PhpOffice\PhpSpreadsheet\NamedRange;
use PhpOffice\PhpSpreadsheet\RichText\RichText;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Plantilla .xlsx de la Carga Masiva de Generadores (decisión del usuario,
 * 2026-11-02): reemplaza la plantilla CSV para que la ubicación de cada sede
 * -- obligatoria desde ese mismo día -- se elija de listas desplegables en
 * vez de escribirse a mano.
 *
 * - Hoja de captura `Generadores`: una fila = una sede (mismo criterio que la
 *   carga CSV), encabezados = `COLUMNS`.
 * - Hojas de catálogo `Departamentos`/`Municipios`/`Localidades`, generadas
 *   desde la base (solo geografía ACTIVA de Colombia, el único país activo)
 *   y marcadas VERY HIDDEN: el usuario no las puede mostrar desde el menú.
 * - Municipio DEPENDIENTE del departamento de la misma fila (decisión del
 *   usuario: listas dependientes). Se usa `OFFSET`/`MATCH`/`COUNTIF` sobre la
 *   hoja `Municipios` ordenada por departamento, en vez de `INDIRECT` con un
 *   rango con nombre por departamento: los nombres de departamento (tildes,
 *   espacios, puntos) no sirven como nombres de rango, y según la
 *   verificación de stack-advisor (2026-11-02) es la variante más portable a
 *   LibreOffice. Google Sheets no está confirmado para ninguna de las dos.
 *
 * Las listas son una AYUDA, no una garantía (pegar valores se salta la
 * validación de Excel): la carga vuelve a validar cada fila contra el
 * catálogo real.
 */
class GeneratorBulkImportTemplate
{
    public const CAPTURE_SHEET = 'Generadores';

    // Sin `licencia_ambiental`/`fecha_vencimiento_licencia` (decisión del
    // usuario, 2026-11-02): no son datos que diligencie un Generador, y el
    // formulario de organizaciones tampoco los pide.
    public const COLUMNS = [
        'identificacion', 'tipo_identificacion', 'razon_social', 'nombre_comercial', 'correo_organizacion',
        'telefono_organizacion', 'nombre_usuario', 'nombre_sede', 'codigo_sede', 'departamento', 'municipio',
        'localidad', 'direccion_sede',
    ];

    // Solo NIT, CC y CE (hallazgo C, especialista-seguridad, 2026-11-03;
    // decisión del usuario): con Pasaporte o Tax ID el mismo número creaba
    // otro Generador. Los extranjeros los da de alta el staff.
    public const TAX_ID_TYPES = ['NIT', 'CC', 'CE'];

    /**
     * Columnas marcadas con `*` rojo en el encabezado (decisión del usuario,
     * 2026-11-03). Son las que la carga rechaza vacías: las de
     * `GeneratorBulkImportService::REQUIRED_COLUMNS`, el correo
     * (`assertOrganizationEmailProvided()`, que también se exige a un
     * Generador ya existente, hallazgo #2) y la ubicación (`resolveLocation()`).
     * `localidad` es condicional y lo explica su nota.
     */
    public const REQUIRED_COLUMNS = [
        'identificacion', 'tipo_identificacion', 'razon_social', 'correo_organizacion',
        'nombre_sede', 'departamento', 'municipio', 'direccion_sede',
    ];

    /**
     * Nota de Excel de cada encabezado. Las reglas de `identificacion` son
     * las de `TaxIdNormalizer` (spec 002-normalizacion-nit, RN-002): si
     * cambian allá, se actualizan aquí.
     */
    private const NOTES = [
        'identificacion' => "Número de identificación del Generador.\n\n"
            ."NIT: entre 2 y 15 dígitos; puedes usar puntos o espacios. El dígito de verificación es opcional; "
            ."si lo incluyes, sepáralo con un guion (900.123.456-8) y debe coincidir con el cálculo de la DIAN. "
            ."Sin guion, todos los dígitos se toman como el NIT: no pegues el dígito de verificación al número.\n\n"
            ."CC y CE: solo dígitos, hasta 10 dígitos; puntos o espacios opcionales.\n\n"
            ."Los ceros a la izquierda se ignoran. Repite la misma identificación en varias filas para registrar varias sedes del mismo Generador.",
        'tipo_identificacion' => "Elige de la lista: NIT, CC o CE.\n\nPasaporte y Tax ID no se admiten en la carga masiva; esos Generadores los registra el equipo de EcoLink.",
        'razon_social' => "Nombre legal de la organización.\n\nSi el Generador tiene varias sedes, se toma el de su primera fila.",
        'nombre_comercial' => "Opcional. Nombre con el que se conoce la organización, si es distinto de la razón social.",
        'correo_organizacion' => "Correo de contacto de la organización. Debe ser un correo válido.\n\nSe usa para avisarle del vínculo comercial. Si el Generador tiene varias sedes, se toma el de su primera fila.",
        'telefono_organizacion' => "Opcional. Teléfono de la organización. Se guarda como texto, así que se conservan los ceros a la izquierda.",
        'nombre_usuario' => "Opcional. Nombre de usuario del administrador que se crea para un Generador nuevo.\n\nSi lo dejas vacío, el sistema lo genera. Si ya está en uso, la fila da error.",
        'nombre_sede' => "Nombre de la sede. Cada fila es una sede.",
        'codigo_sede' => "Opcional. Código interno de la sede.",
        'departamento' => "Elige el departamento de la sede de la lista.",
        'municipio' => "Elige primero el departamento: la lista solo muestra sus municipios.",
        'localidad' => "Obligatoria solo para sedes en Bogotá D.C. (o en otro municipio con localidades). En los demás casos déjala vacía.",
        'direccion_sede' => "Dirección de la sede.",
    ];

    /** Mismo tope que la carga (`GeneratorBulkImportService::MAX_ROWS`) + encabezado. */
    public const LAST_ROW = GeneratorBulkImportService::MAX_ROWS + 1;

    /** Columnas que Excel no debe convertir a número (ceros a la izquierda, guiones). */
    private const TEXT_COLUMNS = ['identificacion', 'telefono_organizacion', 'codigo_sede'];

    public static function build(): Spreadsheet
    {
        $spreadsheet = new Spreadsheet;
        $capture = $spreadsheet->getActiveSheet()->setTitle(self::CAPTURE_SHEET);

        [$departmentCount, $municipalityCount, $localityCount] = self::addCatalogSheets($spreadsheet);

        $capture->getStyle('A1:'.self::column(self::COLUMNS[count(self::COLUMNS) - 1]).'1')->getFont()->setBold(true);
        foreach (self::COLUMNS as $index => $header) {
            self::writeHeader($capture, $index + 1, $header);
        }
        $capture->freezePane('A2');

        foreach (self::TEXT_COLUMNS as $header) {
            $capture->getStyle(self::range($header))->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_TEXT);
        }

        self::addListValidation($capture, 'tipo_identificacion', '"'.implode(',', self::TAX_ID_TYPES).'"', 'Elige el tipo de identificación.');
        self::addListValidation($capture, 'departamento', 'LISTA_DEPARTAMENTOS', 'Elige el departamento de la sede.');

        $department = '$'.self::column('departamento').'2';
        $municipalities = 'Municipios!$A$1:$A$'.max($municipalityCount, 1);
        self::addListValidation(
            $capture,
            'municipio',
            "OFFSET(Municipios!\$B\$1,MATCH({$department},{$municipalities},0)-1,0,COUNTIF({$municipalities},{$department}),1)",
            'Elige primero el departamento: aquí solo aparecen sus municipios.',
        );
        self::addListValidation($capture, 'localidad', 'LISTA_LOCALIDADES', 'Solo para sedes en Bogotá D.C.; obligatoria en ese caso.');

        $spreadsheet->setActiveSheetIndex(0);

        return $spreadsheet;
    }

    /**
     * Encabezado en negrita, con `*` rojo si es obligatorio, y su nota.
     * La carga quita el `*` al leer el encabezado
     * (`GeneratorBulkImportService::parseAndGroup()`).
     */
    private static function writeHeader(Worksheet $sheet, int $column, string $header): void
    {
        $cell = Coordinate::stringFromColumnIndex($column).'1';

        if (in_array($header, self::REQUIRED_COLUMNS, true)) {
            $text = new RichText;
            $text->createTextRun($header)->getFont()->setBold(true);
            $asterisk = $text->createTextRun(' *')->getFont();
            $asterisk->setBold(true);
            $asterisk->getColor()->setRGB('FF0000');
            $sheet->setCellValue($cell, $text);
        } else {
            $sheet->setCellValue($cell, $header);
        }

        $note = $sheet->getComment($cell);
        $note->setAuthor('EcoLink');
        $note->getText()->createText(self::NOTES[$header]);
        $note->setWidth('320pt');
        $note->setHeight('150pt');

        $sheet->getColumnDimensionByColumn($column)->setAutoSize(true);
    }

    /**
     * @return array{int, int, int} filas de departamentos, municipios y localidades
     */
    private static function addCatalogSheets(Spreadsheet $spreadsheet): array
    {
        $colombiaId = Country::query()->where('iso_code', 'CO')->where('is_active', true)->value('id');

        $departments = Department::query()
            ->where('country_id', $colombiaId)
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name']);

        // Agrupados por departamento EN EL MISMO ORDEN que la hoja
        // Departamentos: OFFSET/MATCH asume bloques contiguos.
        $municipalityRows = [];
        foreach ($departments as $department) {
            Municipality::query()
                ->where('department_id', $department->id)
                ->where('is_active', true)
                ->orderBy('name')
                ->pluck('name')
                ->each(function (string $name) use ($department, &$municipalityRows) {
                    $municipalityRows[] = [$department->name, $name];
                });
        }

        $localities = Locality::query()
            ->where('is_active', true)
            ->whereHas('municipality', fn ($query) => $query->where('is_active', true)
                ->whereIn('department_id', $departments->pluck('id')))
            ->orderBy('name')
            ->pluck('name');

        $departmentSheet = self::catalogSheet($spreadsheet, 'Departamentos', $departments->pluck('name')->map(fn ($name) => [$name])->all());
        self::catalogSheet($spreadsheet, 'Municipios', $municipalityRows);
        $localitySheet = self::catalogSheet($spreadsheet, 'Localidades', $localities->map(fn ($name) => [$name])->all());

        $spreadsheet->addNamedRange(new NamedRange('LISTA_DEPARTAMENTOS', $departmentSheet, '$A$1:$A$'.max($departments->count(), 1)));
        $spreadsheet->addNamedRange(new NamedRange('LISTA_LOCALIDADES', $localitySheet, '$A$1:$A$'.max($localities->count(), 1)));

        return [$departments->count(), count($municipalityRows), $localities->count()];
    }

    /**
     * @param  list<list<string>>  $rows
     */
    private static function catalogSheet(Spreadsheet $spreadsheet, string $title, array $rows): Worksheet
    {
        $sheet = $spreadsheet->createSheet()->setTitle($title);
        if ($rows !== []) {
            $sheet->fromArray($rows, null, 'A1', true);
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

    private static function column(string $header): string
    {
        return Coordinate::stringFromColumnIndex(array_search($header, self::COLUMNS, true) + 1);
    }

    private static function range(string $header): string
    {
        $column = self::column($header);

        return "{$column}2:{$column}".self::LAST_ROW;
    }
}
