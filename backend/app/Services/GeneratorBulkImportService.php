<?php

namespace App\Services;

use App\Http\Controllers\Api\Admin\GeneratorGestorRelationshipController;
use App\Http\Controllers\Api\Admin\GeneratorSubgestorRelationshipController;
use App\Models\Branch;
use App\Models\BranchType;
use App\Models\BusinessRole;
use App\Models\Country;
use App\Models\Department;
use App\Models\Locality;
use App\Models\Municipality;
use App\Models\Organization;
use App\Models\OrganizationBusinessRole;
use App\Models\OrganizationStatus;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;
use Throwable;
use ZipArchive;

/**
 * Carga Masiva de Generadores (Excel .xlsx desde 2026-11-02, antes CSV) por Subgestor/Gestor -- autoservicio
 * confirmado por el usuario, 2026-08-11. Un archivo, una fila = una sede;
 * varias filas con el mismo `(tax_id, tax_id_type)` = varias sedes del mismo
 * Generador. Mismo patrón de parseo `fgetcsv` que
 * `WasteStreamController::import()`/`UnCodeController::import()`, pero
 * agrupado por Generador (no por fila) porque aquí un Generador abarca N
 * filas -- una `DB::transaction()` por GRUPO, no por fila: si un Generador
 * falla, los demás del archivo se siguen procesando.
 *
 * Deduplicación (confirmado explícitamente por el usuario): si el
 * `(tax_id, tax_id_type)` de un grupo YA existe como organización con
 * business_role GENERATOR, NO se tocan sus datos ni sus sedes -- solo se
 * crea/reactiva el vínculo con la organización que ejecuta la carga. Así un
 * Generador nunca queda duplicado y conserva una única cuenta desde la que
 * consulta todo, sin importar cuántos Gestores/Subgestores lo hayan
 * vinculado. Si esa organización ya existente no tiene ningún usuario, SÍ se
 * le crea uno (acceso inmediato); si ya tiene uno, no se duplica.
 */
class GeneratorBulkImportService
{
    /**
     * Hallazgo #4 (especialista-seguridad, 2026-11-03): la carga es síncrona;
     * con 10.000 filas podía cortarse por tiempo y dejar Generadores creados
     * sin terminar el lote. 1000 lo fijó el usuario (2026-11-03).
     */
    public const MAX_ROWS = 1000;

    /**
     * Tope del contenido DESCOMPRIMIDO del .xlsx (es un zip): defensa contra
     * zip bombs antes de abrirlo -- recomendación de stack-advisor
     * (2026-11-02). Con el límite de 5 MB de subida y 10.000 filas, un archivo
     * legítimo queda muy por debajo.
     */
    private const MAX_UNCOMPRESSED_BYTES = 50 * 1024 * 1024;

    // Encabezados en español (decisión del usuario, 2026-08-13, corte
    // limpio -- los nombres en inglés usados antes ya NO se reconocen). Desde
    // 2026-11-02 viven en `GeneratorBulkImportTemplate::COLUMNS`.
    private const REQUIRED_COLUMNS = ['identificacion', 'tipo_identificacion', 'razon_social', 'nombre_sede'];

    /**
     * Catálogo geográfico resuelto UNA vez por carga (ver `geography()`).
     *
     * @var array{country_id: int|null, departments: array<string, Department>, municipalities: array<int, array<string, Municipality>>, localities: array<int, array<string, int>>}|null
     */
    private ?array $geography = null;

    /**
     * `$onGeneratorProcessed` corre DENTRO de la transacción de cada Generador
     * (hallazgo #4, especialista-seguridad, 2026-11-03): el controller registra
     * ahí la auditoría, así que si la petición se corta a mitad del lote, lo ya
     * confirmado tiene su evento, y si la auditoría falla, el Generador no se
     * crea.
     *
     * @param  (callable(array<string, mixed>): void)|null  $onGeneratorProcessed
     * @return array{created: int, linked_existing: int, errors: list<array{row: int, message: string}>, generators: list<array<string, mixed>>}
     */
    public function import(UploadedFile $file, Organization $actingOrganization, User $actor, ?string $linkAs = null, ?callable $onGeneratorProcessed = null): array
    {
        [$groups, $errors] = $this->parseAndGroup($file);

        $created = 0;
        $linkedExisting = 0;
        $generators = [];

        foreach ($groups as $group) {
            try {
                $result = DB::transaction(function () use ($group, $actingOrganization, $actor, $linkAs, $onGeneratorProcessed) {
                    $result = $this->processGenerator($group, $actingOrganization, $actor, $linkAs);

                    if ($onGeneratorProcessed !== null) {
                        $onGeneratorProcessed($result);
                    }

                    return $result;
                });
                // Los ids internos del vínculo solo sirven para la auditoría,
                // no viajan en la respuesta.
                unset($result['relationship']);
                $generators[] = $result;
                $result['was_existing'] ? $linkedExisting++ : $created++;
            } catch (ValidationException $e) {
                $errors[] = ['row' => $group['first_row'], 'message' => collect($e->errors())->flatten()->first() ?? 'Error de validación.'];
            } catch (Throwable $e) {
                report($e);
                $errors[] = ['row' => $group['first_row'], 'message' => 'No se pudo procesar este Generador por un error interno.'];
            }
        }

        return ['created' => $created, 'linked_existing' => $linkedExisting, 'errors' => $errors, 'generators' => $generators];
    }

    /**
     * Lee la hoja de captura del .xlsx y agrupa las filas por
     * `(tax_id, tax_id_type)`. Filas inválidas (columnas requeridas faltantes)
     * se reportan como error individual sin formar parte de ningún grupo --
     * una fila mal formada dentro de un Generador válido no bloquea las demás
     * sedes de ese mismo Generador.
     *
     * @return array{0: array<string, array{tax_id: string, tax_id_type: string, first_row: int, rows: list<array{row: int, data: array<string, mixed>}>}>, 1: list<array{row: int, message: string}>}
     */
    private function parseAndGroup(UploadedFile $file): array
    {
        $rows = $this->readCaptureSheet($file->getRealPath());
        // No `array_shift()`: renumeraría las claves y se perdería el número
        // de fila de Excel que se reporta en los errores.
        // El `*` rojo que marca los obligatorios en la plantilla
        // (2026-11-03) no forma parte del nombre de la columna.
        $header = array_map(fn ($column) => preg_replace('/\s*\*$/', '', trim((string) $column)), $rows[1] ?? []);
        unset($rows[1]);

        $groups = [];
        $errors = [];
        $dataRows = 0;

        foreach ($rows as $rowNumber => $row) {
            // Excel deja filas "vacías" (formato, contenido borrado): no son
            // datos ni cuentan para el tope.
            if (collect($row)->every(fn ($value) => $value === null || trim((string) $value) === '')) {
                continue;
            }

            if (++$dataRows > self::MAX_ROWS) {
                $errors[] = ['row' => $rowNumber, 'message' => 'Se alcanzó el máximo de '.self::MAX_ROWS.' filas por archivo; el resto no se procesó.'];

                break;
            }

            $data = [];
            foreach ($header as $index => $column) {
                if ($column !== '') {
                    $data[$column] = $this->cellToString($row[$index] ?? null);
                }
            }

            $missing = array_filter(self::REQUIRED_COLUMNS, fn ($column) => trim((string) ($data[$column] ?? '')) === '');

            if ($missing !== []) {
                $errors[] = ['row' => $rowNumber, 'message' => 'Las columnas '.implode(', ', self::REQUIRED_COLUMNS).' son requeridas.'];

                continue;
            }

            $taxIdType = trim((string) $data['tipo_identificacion']);

            // Solo NIT, CC y CE (hallazgo C, especialista-seguridad,
            // 2026-11-03; decisión del usuario): con Pasaporte o Tax ID el
            // mismo número creaba otro Generador. Los extranjeros los da de
            // alta el staff desde el formulario. Se rechaza aquí, sin
            // consultar la base, así no revela nada sobre el NIT.
            if (! in_array($taxIdType, GeneratorBulkImportTemplate::TAX_ID_TYPES, true)) {
                $errors[] = ['row' => $rowNumber, 'message' => self::taxIdTypeError()];

                continue;
            }
            // Normalizada ANTES de agrupar (spec 002-normalizacion-nit, RN-002):
            // `900.111.222` y `900111222` son el mismo Generador y se
            // deduplican contra el mismo valor guardado. Misma regla y mismo
            // mensaje que el formulario de organizaciones.
            $taxId = TaxIdNormalizer::normalize($taxIdType, (string) $data['identificacion']);

            if ($taxId === null) {
                $errors[] = ['row' => $rowNumber, 'message' => TaxIdNormalizer::errorFor($taxIdType, (string) $data['identificacion'])];

                continue;
            }

            $key = $taxId.'|'.$taxIdType;

            $groups[$key]['tax_id'] ??= $taxId;
            $groups[$key]['tax_id_type'] ??= $taxIdType;
            $groups[$key]['first_row'] ??= $rowNumber;
            $groups[$key]['rows'][] = ['row' => $rowNumber, 'data' => $data];
        }

        return [$groups, $errors];
    }

    /**
     * Lectura del archivo SUBIDO POR EL USUARIO, con las salvaguardas de
     * stack-advisor (2026-11-02) para PhpSpreadsheet:
     * - lector XLSX explícito, nunca autodetección: no se activan los lectores
     *   XML/ODS/XLS/HTML, donde se concentran los avisos de seguridad;
     * - tope de contenido descomprimido antes de abrirlo (zip bomb);
     * - solo la hoja de captura, solo valores, sin celdas vacías y sin pasar
     *   del tope de filas (`IReadFilter`);
     * - NUNCA se calculan fórmulas (`toArray(..., calculateFormulas: false)`):
     *   una fórmula llega como su texto y no pasa la validación.
     * PhpSpreadsheet solo recibe la ruta temporal local de la subida.
     *
     * @return array<int, array<int, mixed>> filas indexadas por número de fila de Excel
     */
    private function readCaptureSheet(string $path): array
    {
        $this->assertSafeArchive($path);

        $reader = new Xlsx;

        try {
            $sheetNames = array_column($reader->listWorksheetInfo($path), 'worksheetName');
        } catch (Throwable) {
            throw ValidationException::withMessages(['file' => ['El archivo no es un Excel (.xlsx) válido. Descarga la plantilla y vuelve a intentarlo.']]);
        }

        if (! in_array(GeneratorBulkImportTemplate::CAPTURE_SHEET, $sheetNames, true)) {
            throw ValidationException::withMessages(['file' => ['El archivo no tiene la hoja "'.GeneratorBulkImportTemplate::CAPTURE_SHEET.'". Descarga la plantilla y llénala ahí.']]);
        }

        $reader->setReadDataOnly(true);
        $reader->setReadEmptyCells(false);
        $reader->setLoadSheetsOnly([GeneratorBulkImportTemplate::CAPTURE_SHEET]);
        // +2: encabezado y una fila de más para detectar que se pasó del tope.
        // Hallazgo #3 (especialista-seguridad, 2026-11-03): también se limitan
        // las COLUMNAS a las de la plantilla. Una sola celda en XFD hacía que
        // `toArray()` armara 16.384 columnas por fila y agotara la memoria.
        $lastRow = self::MAX_ROWS + 2;
        $lastColumn = count(GeneratorBulkImportTemplate::COLUMNS);
        $reader->setReadFilter(new class($lastRow, $lastColumn) implements IReadFilter
        {
            public function __construct(private int $lastRow, private int $lastColumn) {}

            public function readCell(string $columnAddress, int $row, string $worksheetName = ''): bool
            {
                return $row <= $this->lastRow && Coordinate::columnIndexFromString($columnAddress) <= $this->lastColumn;
            }
        });

        $sheet = $reader->load($path)->getSheetByName(GeneratorBulkImportTemplate::CAPTURE_SHEET);
        $range = 'A1:'.Coordinate::stringFromColumnIndex($lastColumn).min(max($sheet->getHighestDataRow(), 1), $lastRow);

        $rows = [];
        foreach ($sheet->rangeToArray($range, null, false, false, false) as $index => $row) {
            $rows[$index + 1] = $row;
        }

        return $rows;
    }

    private function assertSafeArchive(string $path): void
    {
        $zip = new ZipArchive;

        if ($zip->open($path) !== true) {
            throw ValidationException::withMessages(['file' => ['El archivo no es un Excel (.xlsx) válido. Descarga la plantilla y vuelve a intentarlo.']]);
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

    /**
     * Excel guarda como NÚMERO lo que el usuario tecleó sin formato de texto
     * (un NIT, un teléfono): se devuelve como el texto que el usuario ve.
     */
    private function cellToString(mixed $value): ?string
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

        return (string) $value;
    }

    /**
     * @param  array{tax_id: string, tax_id_type: string, first_row: int, rows: list<array{row: int, data: array<string, mixed>}>}  $group
     * @return array<string, mixed>
     */
    private function processGenerator(array $group, Organization $actingOrganization, User $actor, ?string $linkAs): array
    {
        $firstRowData = $group['rows'][0]['data'];
        $legalName = trim((string) ($firstRowData['razon_social'] ?? ''));

        $existing = Organization::query()
            ->where('tax_id', $group['tax_id'])
            ->where('tax_id_type', $group['tax_id_type'])
            ->first();

        // Hallazgo B (especialista-seguridad, 2026-11-03; decisión del
        // usuario): `9001112227` es `900111222` con el dígito pegado si ese
        // NIT ya existe. No se crea un Generador "sombra" y se responde igual
        // que para un NIT de una organización que no es Generadora, sin
        // confirmar que el número existe ni de qué tipo es.
        $attachedBase = $existing === null ? TaxIdNormalizer::attachedCheckDigitBase($group['tax_id_type'], $group['tax_id']) : null;

        if ($attachedBase !== null && Organization::query()->where('tax_id', $attachedBase)->where('tax_id_type', 'NIT')->exists()) {
            $this->rejectWithoutRevealingExistence($group);
        }

        $wasExisting = $existing !== null;
        $branchIds = [];

        if ($existing !== null) {
            if (! $existing->hasCapability('can_generate_waste')) {
                // Hallazgo Crítico (especialista-seguridad, 2026-08-11):
                // mensaje deliberadamente genérico -- confirmar que el NIT
                // pertenece a una organización de OTRO tipo permitiría a
                // cualquier actor enumerar NITs y aprender qué empresas ya
                // están en EcoLink y bajo qué perfil, sin relación alguna
                // con ellas.
                //
                // Hallazgo #2 (2026-11-03): el mensaje genérico solo no
                // bastaba. Una fila inválida (sin correo, mal ubicada) daba
                // ESE mensaje aquí y otro distinto para un NIT nuevo, así que
                // con filas inválidas se enumeraba sin crear nada. Se validan
                // primero las mismas cosas, y en el mismo orden, que para un
                // Generador nuevo. Queda una diferencia que no se puede
                // cerrar: con una fila válida, un NIT nuevo SÍ crea el
                // Generador, y eso queda auditado.
                $this->rejectWithoutRevealingExistence($group);
            }

            // Hallazgo #8 (2026-11-03): mismo bloqueo que el alta individual
            // (`GeneratorGestorRelationshipController::store()`).
            if ($existing->id === $actingOrganization->id) {
                throw ValidationException::withMessages([
                    'identificacion' => ['Una organización no puede registrarse a sí misma como su propio Generador cliente.'],
                ]);
            }

            // Deduplicación (confirmado por el usuario): NO se tocan los
            // datos ni las sedes de una organización que YA existe -- solo
            // se reutiliza para vincularla, más abajo.
            $organization = $existing;
        } else {
            $this->assertValidTaxIdType($group['tax_id_type']);
            $this->assertOrganizationEmailProvided($firstRowData);
            $organization = $this->createOrganization($group['tax_id'], $group['tax_id_type'], $legalName, $firstRowData, $actor);
            $branchIds = $this->createBranches($organization, $group['rows'], $actor);
        }

        // Hallazgo Crítico (especialista-seguridad, 2026-08-11): el
        // aprovisionamiento de admin SOLO ocurre para una organización
        // RECIÉN CREADA por esta misma llamada -- nunca para una
        // deduplicada/preexistente. Sin este límite, cualquier Subgestor/
        // Gestor que conociera o adivinara el NIT de un Generador YA
        // registrado (por cualquier vía) pero todavía sin ningún usuario
        // provisto podía convertirse en su primer administrador y quedarse
        // con credenciales de acceso a un tenant ajeno, sin su
        // consentimiento. La provisión del primer admin de una organización
        // preexistente queda fuera de este flujo (platform staff / un
        // futuro flujo de invitación verificado).
        $userResult = $wasExisting ? null : $this->provisionAdminIfMissing($organization, $legalName, $firstRowData, $actor);

        $relationship = $this->linkToActingOrganization($organization, $actingOrganization, $actor, $linkAs);

        return [
            // Hallazgo #1 (especialista-seguridad, 2026-11-03): para un
            // Generador que YA existía no se devuelve nada de la base (ni su
            // id ni su razón social registrada), solo lo que vino en el
            // archivo. Si no, el NIT de una empresa bastaba para conocer su
            // nombre oficial en EcoLink.
            'organization_id' => $wasExisting ? null : $organization->id,
            'legal_name' => $legalName,
            'tax_id' => $group['tax_id'],
            'was_existing' => $wasExisting,
            'branches_created' => count($branchIds),
            // IDs para que el controller registre la trazabilidad de creación
            // de CADA registro (2026-08-14), no solo el total del lote.
            'branch_ids' => $branchIds,
            'user_id' => $userResult['user']->id ?? null,
            'user_created' => $userResult !== null,
            'username' => $userResult['user']->username ?? null,
            'temporary_password' => $userResult['temporary_password'] ?? null,
            // Solo para la auditoría del controller; `import()` lo quita antes
            // de responder.
            'relationship' => $relationship + ['generator_organization_id' => $organization->id, 'acting_organization_id' => $actingOrganization->id],
        ];
    }

    /**
     * Rechazo de una fila cuyo NIT ya existe sin poder vincularse, que no
     * revela que existe (hallazgo #2, ver `processGenerator()`): primero las
     * mismas validaciones que un Generador nuevo y en el mismo orden, luego
     * el mensaje genérico.
     *
     * @param  array{tax_id: string, tax_id_type: string, first_row: int, rows: list<array{row: int, data: array<string, mixed>}>}  $group
     */
    private function rejectWithoutRevealingExistence(array $group): never
    {
        $this->assertRowsValidForNewGenerator($group);
        UserProvisioningService::assertRequestedUsernameAvailable($this->nullableTrim($group['rows'][0]['data']['nombre_usuario'] ?? null));

        throw ValidationException::withMessages([
            'identificacion' => ['No fue posible vincular esta fila.'],
        ]);
    }

    /**
     * Las validaciones de un Generador nuevo, sin crear nada (hallazgo #2,
     * ver `processGenerator()`).
     *
     * @param  array{tax_id: string, tax_id_type: string, first_row: int, rows: list<array{row: int, data: array<string, mixed>}>}  $group
     */
    private function assertRowsValidForNewGenerator(array $group): void
    {
        $this->assertValidTaxIdType($group['tax_id_type']);
        $this->assertOrganizationEmailProvided($group['rows'][0]['data']);

        foreach ($group['rows'] as $rowEntry) {
            $this->resolveLocation($rowEntry['row'], $rowEntry['data']);
        }
    }

    /**
     * @param  array<string, mixed>  $rowData
     */
    private function createOrganization(string $taxId, string $taxIdType, string $legalName, array $rowData, User $actor): Organization
    {
        $activeStatus = OrganizationStatus::query()->where('code', 'ACT')->firstOrFail();

        $organization = Organization::query()->create([
            'legal_name' => $legalName,
            'trade_name' => $this->nullableTrim($rowData['nombre_comercial'] ?? null),
            'tax_id' => $taxId,
            'tax_id_type' => $taxIdType,
            'organization_status_id' => $activeStatus->id,
            'timezone' => 'America/Bogota',
            'country_code' => 'CO',
            'currency_code' => 'COP',
            'email' => $this->nullableTrim($rowData['correo_organizacion'] ?? null),
            'phone' => $this->nullableTrim($rowData['telefono_organizacion'] ?? null),
            // Opcional y sin regla de negocio (2026-11-02): el CSV no lo trae,
            // así que no se le inventa un valor.
            'risk_level' => null,
            'is_active' => true,
            'custom_fields_enabled' => true,
            'created_by' => $actor->id,
            'updated_by' => $actor->id,
        ]);

        // Business_role SIEMPRE forzado a GENERATOR -- este flujo nunca crea
        // organizaciones de otro tipo (Gestor/Subgestor siguen siendo
        // exclusivas de platform staff, sin cambios).
        $generatorRole = BusinessRole::query()->where('code', 'GENERATOR')->firstOrFail();
        OrganizationBusinessRole::query()->updateOrCreate(
            ['organization_id' => $organization->id, 'business_role_id' => $generatorRole->id],
            ['assigned_by' => $actor->id, 'assigned_at' => now(), 'is_active' => true],
        );

        return $organization;
    }

    /**
     * Devuelve los IDs de las sedes creadas (no un conteo): el controller los
     * necesita para registrar la trazabilidad de creación de CADA sede.
     *
     * @param  list<array{row: int, data: array<string, mixed>}>  $rows
     * @return list<int>
     */
    private function createBranches(Organization $organization, array $rows, User $actor): array
    {
        // Sede administrativa por defecto -- el CSV no incluye
        // `branch_type_id` en este primer corte (ver plan), se reclasifica
        // manualmente después desde Sedes si hace falta.
        $branchType = BranchType::query()->where('code', 'ADM')->firstOrFail();
        $createdIds = [];

        foreach ($rows as $rowEntry) {
            $rowData = $rowEntry['data'];
            $location = $this->resolveLocation($rowEntry['row'], $rowData);

            $branch = Branch::query()->create([
                'organization_id' => $organization->id,
                'branch_type_id' => $branchType->id,
                'name' => trim((string) $rowData['nombre_sede']),
                'code' => $this->nullableTrim($rowData['codigo_sede'] ?? null),
                ...$location,
                'status' => 'ACTIVE',
                'is_active' => true,
                'created_by' => $actor->id,
                'updated_by' => $actor->id,
            ]);
            // La primera sede de la organización importada queda principal,
            // igual que por BranchController::store().
            BranchPrimaryService::assignIfMissing($branch);
            $createdIds[] = $branch->id;
        }

        return $createdIds;
    }

    /**
     * Ubicación OBLIGATORIA por sede (decisión del usuario, 2026-11-02, misma
     * regla que `BranchController`): departamento, municipio, dirección y
     * localidad si el municipio tiene. La plantilla las ofrece en listas
     * desplegables, pero pegar valores se salta esa validación de Excel, así
     * que se vuelven a resolver contra el catálogo ACTIVO de Colombia,
     * comparando sin mayúsculas ni tildes. Un error lanza ValidationException:
     * falla el Generador completo (transacción por grupo), sin sedes a medias.
     *
     * @param  array<string, mixed>  $rowData
     * @return array{country_id: int, department_id: int, municipality_id: int, locality_id: int|null, address: string}
     */
    private function resolveLocation(int $row, array $rowData): array
    {
        $fail = fn (string $message) => throw ValidationException::withMessages(['ubicacion' => ["Fila {$row}: {$message}"]]);
        $geography = $this->geography();

        $departmentName = $this->nullableTrim($rowData['departamento'] ?? null);
        $municipalityName = $this->nullableTrim($rowData['municipio'] ?? null);
        $localityName = $this->nullableTrim($rowData['localidad'] ?? null);
        $address = $this->nullableTrim($rowData['direccion_sede'] ?? null);

        foreach (['departamento' => $departmentName, 'municipio' => $municipalityName, 'direccion_sede' => $address] as $column => $value) {
            if ($value === null) {
                $fail("{$column} es obligatorio.");
            }
        }

        $department = $geography['departments'][$this->normalizePlace($departmentName)]
            ?? $fail("el departamento '{$departmentName}' no existe.");
        $municipality = $geography['municipalities'][$department->id][$this->normalizePlace($municipalityName)]
            ?? $fail("el municipio '{$municipalityName}' no existe en {$department->name}.");

        $localities = $geography['localities'][$municipality->id] ?? [];
        $localityId = null;
        if ($localities !== []) {
            if ($localityName === null) {
                $fail("localidad es obligatoria para {$municipality->name}.");
            }
            $localityId = $localities[$this->normalizePlace($localityName)]
                ?? $fail("la localidad '{$localityName}' no existe en {$municipality->name}.");
        }

        return [
            'country_id' => $geography['country_id'],
            'department_id' => $department->id,
            'municipality_id' => $municipality->id,
            'locality_id' => $localityId,
            'address' => $address,
        ];
    }

    /**
     * @return array{country_id: int|null, departments: array<string, Department>, municipalities: array<int, array<string, Municipality>>, localities: array<int, array<string, int>>}
     */
    private function geography(): array
    {
        if ($this->geography !== null) {
            return $this->geography;
        }

        $countryId = Country::query()->where('iso_code', 'CO')->where('is_active', true)->value('id');
        $departments = Department::query()->where('country_id', $countryId)->where('is_active', true)->get(['id', 'name']);
        $municipalities = Municipality::query()
            ->whereIn('department_id', $departments->pluck('id'))
            ->where('is_active', true)
            ->get(['id', 'department_id', 'name']);
        $localities = Locality::query()
            ->whereIn('municipality_id', $municipalities->pluck('id'))
            ->where('is_active', true)
            ->get(['id', 'municipality_id', 'name']);

        return $this->geography = [
            'country_id' => $countryId,
            'departments' => $departments->keyBy(fn (Department $department) => $this->normalizePlace($department->name))->all(),
            'municipalities' => $municipalities->groupBy('department_id')
                ->map(fn ($group) => $group->keyBy(fn (Municipality $municipality) => $this->normalizePlace($municipality->name))->all())
                ->all(),
            'localities' => $localities->groupBy('municipality_id')
                ->map(fn ($group) => $group->mapWithKeys(fn (Locality $locality) => [$this->normalizePlace($locality->name) => $locality->id])->all())
                ->all(),
        ];
    }

    private function normalizePlace(string $name): string
    {
        return Str::of(Str::ascii($name))->upper()->squish()->toString();
    }

    /**
     * Hallazgo Bajo (especialista-seguridad, 2026-08-11): `tax_id_type`
     * llegaba sin validar contra el mismo catálogo que ya exige
     * `OrganizationController::validationRules()` para el CRUD normal de
     * organizaciones -- permitía crear un Generador con un `tax_id_type`
     * arbitrario.
     */
    private function assertValidTaxIdType(string $taxIdType): void
    {
        if (! in_array($taxIdType, GeneratorBulkImportTemplate::TAX_ID_TYPES, true)) {
            throw ValidationException::withMessages([
                'tipo_identificacion' => [self::taxIdTypeError()],
            ]);
        }
    }

    private static function taxIdTypeError(): string
    {
        return 'tipo_identificacion debe ser uno de: '.implode(', ', GeneratorBulkImportTemplate::TAX_ID_TYPES).'.';
    }

    /**
     * Decisión del usuario, 2026-08-13: `correo_organizacion` se vuelve
     * obligatorio SOLO para un Generador NUEVO (mismo criterio que
     * `assertValidTaxIdType()` de arriba -- ambos se invocan únicamente en el
     * branch `else` de `processGenerator()`, nunca para una organización
     * deduplicada, cuyos datos no se tocan). Sin este correo, el admin
     * autoprovisionado (`UserProvisioningService::createActiveAdminForOrganization()`)
     * queda con un correo placeholder no funcional y el aviso de vínculo
     * comercial (`GeneratorRelationshipCreatedNotification`) no tiene a dónde
     * llegar -- ver el respaldo en `GeneratorGestorRelationshipController`/
     * `GeneratorSubgestorRelationshipController::createOrReactivate()`.
     *
     * @param  array<string, mixed>  $rowData
     */
    private function assertOrganizationEmailProvided(array $rowData): void
    {
        $email = $this->nullableTrim($rowData['correo_organizacion'] ?? null);

        if ($email === null || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw ValidationException::withMessages([
                'correo_organizacion' => ['correo_organizacion es obligatorio y debe ser un correo válido para un Generador nuevo.'],
            ]);
        }
    }

    /**
     * Crea el usuario ADMINISTRADOR de acceso inmediato. El llamador
     * (`processGenerator()`) SOLO invoca este método para una organización
     * recién creada por esta misma llamada -- nunca para una deduplicada
     * (ver hallazgo Crítico ahí). `$organization->users()->exists()` queda
     * como guarda defensiva adicional (en la práctica siempre `false` aquí,
     * dado que la organización acaba de crearse en la misma transacción).
     *
     * @param  array<string, mixed>  $rowData
     * @return array{user: User, temporary_password: string}|null
     */
    private function provisionAdminIfMissing(Organization $organization, string $legalName, array $rowData, User $actor): ?array
    {
        if ($organization->users()->exists()) {
            return null;
        }

        $requestedUsername = $this->nullableTrim($rowData['nombre_usuario'] ?? null);

        return UserProvisioningService::createActiveAdminForOrganization($organization->id, $legalName, $requestedUsername, $actor);
    }

    /**
     * Crea/reactiva el vínculo con la organización que ejecuta la carga --
     * `generator_gestor_relationships` si actúa como Gestor,
     * `generator_subgestor_relationships` si actúa como Subgestor. Ambas
     * rutas son idempotentes (recargar el mismo CSV no falla ni duplica el
     * vínculo).
     *
     * `created` dice si esta carga creó o reactivó el vínculo (no si ya
     * estaba activo): solo entonces se registra su evento (hallazgo #5).
     *
     * @return array{link_as: string, id: int, created: bool}
     */
    private function linkToActingOrganization(Organization $generatorOrganization, Organization $actingOrganization, User $actor, ?string $linkAs): array
    {
        $effectiveLinkAs = $linkAs ?? ($actingOrganization->hasCapability('can_treat_waste') ? 'gestor' : 'subgestor');

        $relationship = $effectiveLinkAs === 'gestor'
            ? GeneratorGestorRelationshipController::createOrReactivate($generatorOrganization->id, $actingOrganization->id, $actor)
            : GeneratorSubgestorRelationshipController::createOrReactivate($generatorOrganization->id, $actingOrganization->id, $actor);

        return [
            'link_as' => $effectiveLinkAs,
            'id' => $relationship->id,
            'created' => $relationship->wasRecentlyCreated || $relationship->wasChanged('is_active'),
        ];
    }

    private function nullableTrim(mixed $value): ?string
    {
        $trimmed = trim((string) ($value ?? ''));

        return $trimmed === '' ? null : $trimmed;
    }
}
