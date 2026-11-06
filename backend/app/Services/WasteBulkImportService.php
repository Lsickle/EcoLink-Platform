<?php

namespace App\Services;

use App\Http\Controllers\Concerns\LogsSecurityEvents;
use App\Models\Branch;
use App\Models\BranchWasteExclusion;
use App\Models\GenerationFrequency;
use App\Models\HazardCharacteristic;
use App\Models\MeasurementUnit;
use App\Models\Organization;
use App\Models\PhysicalState;
use App\Models\UnCode;
use App\Models\User;
use App\Models\Waste;
use App\Models\WasteCategory;
use App\Models\WasteOperationalStatus;
use App\Models\WasteStream;
use App\Models\WasteType;
use App\Services\Spreadsheets\SafeXlsxReader;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Carga Masiva de Residuos -- autoservicio (Generador/Subgestor/Gestor
 * declarando sus propios residuos) o a nombre de un Generador con relación
 * ACTIVA (Subgestor/Gestor, vía `User::hasActiveGeneratorRelationshipWith()`)
 * -- confirmado por el usuario, 2026-08-11. A diferencia de
 * `GeneratorBulkImportService` (que agrupa filas por NIT porque un Generador
 * abarca N sedes), aquí **cada fila = un residuo**, una `DB::transaction()`
 * por fila.
 *
 * Desde la spec 003-carga-masiva-residuos-excel (decisiones del usuario,
 * 2026-11-03):
 * - lee SOLO la plantilla .xlsx (`WasteBulkImportTemplate`) con el lector
 *   seguro compartido con la carga de Generadores (`SafeXlsxReader`,
 *   research R1); el CSV anterior deja de aceptarse;
 * - cada fila exige los datos de la declaración (`WasteController::submit()`):
 *   nombre, categoría, cantidad, unidad y frecuencia (decisión 2, research
 *   R6). La unidad ya NO cae en KG por defecto. Corrientes Y/A, códigos UN y
 *   características siguen RN-041/D-R01 (corrección 2026-11-05) y RN-044:
 *   ver `classificationErrors()`;
 * - sede, categoría, estado físico, unidad y frecuencia se resuelven por
 *   NOMBRE, sin mayúsculas ni tildes, solo entre valores activos (decisión 3,
 *   research R4); peligrosidad, corrientes Y/A y códigos UN siguen por código.
 *
 * Spec 005 (FR-017 a FR-020; modifica FR-003 y FR-011 de la spec 003): la
 * sede es OPCIONAL. Sin sede, el residuo aplica en todas las sedes de la
 * organización. Con sede, aplica solo en esa: dentro de la misma transacción
 * de la fila se crean exclusiones (`branch_waste_exclusions`) para las demás
 * sedes ACTIVAS en ese momento. `wastes.branch_id` ya no se escribe (FR-022,
 * research R4).
 *
 * La ficha de seguridad ya NO se deriva aquí (2026-08-13): antes, si la fila
 * traía alguna característica de peligrosidad se forzaba `requires_sds=true`
 * en el residuo. Ese requisito pasó a ser del GESTOR, que lo marca al evaluar
 * (`waste_treatment_approvals.requires_sds`), así que el import ya no lo
 * decide. El PDF se sigue subiendo aparte desde Evidencias (`FileController`,
 * categoría `SDS`) -- un Excel no transporta archivos.
 */
class WasteBulkImportService
{
    use LogsSecurityEvents;

    /**
     * Mismo tope que la carga de Generadores (hallazgo #4,
     * especialista-seguridad, 2026-11-03: la carga es síncrona y con 10.000
     * filas podía cortarse por tiempo a mitad del lote). 1000 lo fijó el
     * usuario para esa carga (2026-11-03) y la spec
     * 003-carga-masiva-residuos-excel lo extiende aquí (supuesto de la spec,
     * ajustable). Público: la plantilla lo usa para el alcance de sus listas.
     */
    public const MAX_ROWS = 1000;

    /**
     * Obligatorias simples, en el orden en que se nombran en el error
     * (data-model.md, regla 2). Corrientes Y/A y códigos UN se validan aparte:
     * basta con una de las dos (regla 3). `sede` salió de aquí con la spec 005
     * (FR-018).
     */
    private const REQUIRED_COLUMNS = ['nombre', 'categoria_residuo', 'cantidad', 'unidad_medida', 'frecuencia_generacion'];

    /**
     * Varios códigos en una celda (`codigos_caracteristicas_peligrosidad`/
     * `codigos_corrientes`/`codigos_un`) van separados por `;`.
     */
    private const MULTI_VALUE_SEPARATOR = ';';

    /**
     * Catálogos de un solo valor que se resuelven por nombre: columna => modelo.
     *
     * @var array<string, class-string<Model>>
     */
    private const NAMED_CATALOGS = [
        'categoria_residuo' => WasteCategory::class,
        'estado_fisico' => PhysicalState::class,
        'unidad_medida' => MeasurementUnit::class,
        'frecuencia_generacion' => GenerationFrequency::class,
    ];

    /**
     * Catálogos por nombre normalizado, cargados UNA vez por carga.
     *
     * @var array<string, array<string, list<int>>>
     */
    private array $catalogIndex = [];

    /**
     * Sedes activas de la organización para la que se carga, por id, leídas
     * UNA vez por carga (igual que `catalogIndex`): `resolveBranch()` y las
     * exclusiones de cada fila las reutilizan sin volver a consultar.
     *
     * @var Collection<int, Branch>|null
     */
    private ?Collection $activeBranches = null;

    /**
     * `$onWasteCreated` corre DENTRO de la transacción de cada fila (hallazgo
     * #4 de la carga de Generadores, 2026-11-03, aplicado aquí por la spec
     * 003, research R7): el controller registra ahí `WASTE_CREATED`, así que
     * si la auditoría falla el residuo no se crea, y si la petición se corta a
     * mitad del lote lo ya confirmado tiene su evento.
     *
     * @param  (callable(array<string, mixed>): void)|null  $onWasteCreated
     * @return array{created: int, errors: list<array{row: int, message: string}>, wastes: list<array<string, mixed>>}
     */
    public function import(UploadedFile $file, Organization $actingOrganization, User $actor, ?callable $onWasteCreated = null): array
    {
        [$rows, $errors] = $this->parse($file);

        $created = 0;
        $wastes = [];

        foreach ($rows as $rowEntry) {
            try {
                $wastes[] = DB::transaction(function () use ($rowEntry, $actingOrganization, $actor, $onWasteCreated) {
                    [$waste, $branchName] = $this->processRow($rowEntry['data'], $actingOrganization, $actor);
                    $summary = [
                        'id' => $waste->id,
                        'name' => $waste->name,
                        'code' => $waste->code,
                        // Spec 005: la sede indicada en la fila, o `null` si
                        // aplica en todas (el frontend muestra "Todas las sedes").
                        'branch_name' => $branchName,
                        'waste_danger' => $waste->waste_danger,
                        'waste_danger_name' => $waste->wasteDangerCharacteristic?->name,
                    ];

                    if ($onWasteCreated !== null) {
                        $onWasteCreated($summary);
                    }

                    return $summary;
                });
                $created++;
            } catch (ValidationException $e) {
                $errors[] = ['row' => $rowEntry['row'], 'message' => collect($e->errors())->flatten()->first() ?? 'Error de validación.'];
            } catch (Throwable $e) {
                report($e);
                $errors[] = ['row' => $rowEntry['row'], 'message' => 'No se pudo procesar esta fila por un error interno.'];
            }
        }

        return ['created' => $created, 'errors' => $errors, 'wastes' => $wastes];
    }

    /**
     * Lee la hoja de captura y aplica las validaciones que no consultan la
     * base (data-model.md, reglas 1 a 3). Los errores se reportan con el
     * número de fila de Excel.
     *
     * @return array{0: list<array{row: int, data: array<string, string|null>}>, 1: list<array{row: int, message: string}>}
     */
    private function parse(UploadedFile $file): array
    {
        $sheetRows = SafeXlsxReader::read(
            $file->getRealPath(),
            WasteBulkImportTemplate::CAPTURE_SHEET,
            count(WasteBulkImportTemplate::COLUMNS),
            self::MAX_ROWS,
        );
        // No `array_shift()`: renumeraría las claves y se perdería el número
        // de fila de Excel que se reporta en los errores.
        $header = array_map(SafeXlsxReader::headerName(...), $sheetRows[1] ?? []);
        unset($sheetRows[1]);

        $rows = [];
        $errors = [];
        $dataRows = 0;

        foreach ($sheetRows as $rowNumber => $row) {
            // Excel deja filas "vacías" (formato, contenido borrado): no son
            // datos ni cuentan para el tope (regla 1).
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
                    $data[$column] = SafeXlsxReader::cellToString($row[$index] ?? null);
                }
            }

            $missing = array_values(array_filter(self::REQUIRED_COLUMNS, fn ($column) => $this->nullableTrim($data[$column] ?? null) === null));

            if ($missing !== []) {
                $errors[] = ['row' => $rowNumber, 'message' => "Fila {$rowNumber}: faltan ".implode(', ', $missing).'.'];

                continue;
            }

            // RN-041 / D-R01 (corrección del usuario, 2026-11-05) y RN-044,
            // misma regla que `WasteController::submit()`. Modifica FR-003 y
            // FR-011 de la spec 003, que exigían siempre una corriente Y/A o
            // un código UN: las corrientes Y/A son todas RESPEL y un residuo
            // no peligroso no tenía ninguna aplicable.
            $classificationErrors = $this->classificationErrors($data);

            if ($classificationErrors !== []) {
                $errors[] = ['row' => $rowNumber, 'message' => "Fila {$rowNumber}: ".implode(' ', $classificationErrors)];

                continue;
            }

            $rows[] = ['row' => $rowNumber, 'data' => $data];
        }

        // Edge case de la spec: archivo con solo la fila de encabezados.
        if ($dataRows === 0) {
            $errors[] = ['row' => 1, 'message' => 'El archivo no tiene filas de residuos para procesar.'];
        }

        return [$rows, $errors];
    }

    /**
     * R1: con característica de peligrosidad, al menos una corriente Y/A o un
     * código UN. R2 (RN-044): con corriente Y/A, al menos una característica.
     * Se evalúa sobre las celdas, antes de resolver los códigos contra los
     * catálogos (eso sigue en `processRow()`).
     *
     * @param  array<string, string|null>  $data
     * @return list<string>
     */
    private function classificationErrors(array $data): array
    {
        $hasWasteStreams = $this->nullableTrim($data['codigos_corrientes'] ?? null) !== null;
        $hasUnCodes = $this->nullableTrim($data['codigos_un'] ?? null) !== null;
        $hasHazardCharacteristics = $this->nullableTrim($data['codigos_caracteristicas_peligrosidad'] ?? null) !== null;
        $errors = [];

        if ($hasHazardCharacteristics && ! $hasWasteStreams && ! $hasUnCodes) {
            $errors[] = 'Un residuo con características de peligrosidad debe tener al menos una corriente Y/A o un código UN.';
        }

        if ($hasWasteStreams && ! $hasHazardCharacteristics) {
            $errors[] = 'Un residuo con corriente Y/A es peligroso: debe registrar al menos una característica de peligrosidad (RN-044).';
        }

        return $errors;
    }

    /**
     * @param  array<string, string|null>  $rowData
     * @return array{0: Waste, 1: string|null} el residuo y el nombre de la sede de la fila
     */
    private function processRow(array $rowData, Organization $actingOrganization, User $actor): array
    {
        $branch = $this->resolveBranch($rowData['sede'] ?? null, $actingOrganization);
        $data = $this->resolveAttributes($rowData, $actingOrganization, $actor);
        $hazardCharacteristicIds = $this->resolveCodes($rowData['codigos_caracteristicas_peligrosidad'] ?? null, HazardCharacteristic::class, 'codigos_caracteristicas_peligrosidad');
        $wasteStreamIds = $this->resolveWasteStreamIds($rowData['codigos_corrientes'] ?? null, $actingOrganization->id);
        $unCodeIds = $this->resolveUnCodeIds($rowData['codigos_un'] ?? null, $actingOrganization->id);

        try {
            $waste = Waste::query()->create($data);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages([
                'codigo_residuo' => ['Ya existe un residuo con este código en la organización.'],
            ]);
        }

        if ($wasteStreamIds !== []) {
            $waste->wasteStreams()->sync(collect($wasteStreamIds)->mapWithKeys(fn ($id) => [$id => [
                'tenant_organization_id' => $waste->tenant_organization_id,
                'organization_id' => $waste->organization_id,
                'classification_source' => 'MANUAL',
                'classified_by' => $actor->id,
                'classified_at' => now(),
                'created_by' => $actor->id,
            ]])->all());
        }

        if ($unCodeIds !== []) {
            $waste->unCodes()->sync(collect($unCodeIds)->mapWithKeys(fn ($id) => [$id => [
                'classification_source' => 'MANUAL',
                'classified_by' => $actor->id,
                'classified_at' => now(),
                'created_by' => $actor->id,
            ]])->all());
        }

        if ($hazardCharacteristicIds !== []) {
            $waste->hazardCharacteristics()->sync(collect($hazardCharacteristicIds)->mapWithKeys(fn ($id) => [$id => ['created_by' => $actor->id]])->all());
            $waste->recalculateWasteDanger();
        }

        if ($branch !== null) {
            $this->excludeFromOtherActiveBranches($waste, $branch, $actingOrganization, $actor);
        }

        return [$waste->fresh(['wasteDangerCharacteristic:code,name']), $branch?->name];
    }

    /**
     * Spec 005 (FR-019): la fila con sede deja el residuo aplicando solo en
     * ella, excluyéndolo de las demás sedes ACTIVAS de la organización en este
     * momento. Corre dentro de la transacción de la fila: si la fila falla
     * después, no quedan exclusiones. Las sedes inactivas o creadas después no
     * reciben exclusión (FR-003).
     *
     * T028 M1 (FR-010): cada exclusión deja su `BRANCH_WASTE_EXCLUDED` con
     * `metadata.branch_id` escalar, así aparece en la auditoría de la sede
     * excluida (`BranchController::activity()`) igual que las de la pestaña
     * Residuos, con `source = BULK_IMPORT` para distinguir el origen. Mismo
     * patrón que `PreapprovedTreatmentInheritanceService`: el servicio usa
     * `LogsSecurityEvents` con la petición en curso.
     *
     * Revisión de código: las sedes salen de la caché de la carga y tanto las
     * exclusiones como sus eventos se escriben con un INSERT de varias filas
     * cada uno, dentro de la transacción de la fila (1000 filas ya rondan los
     * 4-5 minutos).
     */
    private function excludeFromOtherActiveBranches(Waste $waste, Branch $branch, Organization $actingOrganization, User $actor): void
    {
        $otherBranches = $this->activeBranches($actingOrganization)->except($branch->id);

        if ($otherBranches->isEmpty()) {
            return;
        }

        $now = now();

        BranchWasteExclusion::query()->insert($otherBranches->map(fn (Branch $other) => [
            'uuid' => (string) Str::uuid(),
            'tenant_organization_id' => $waste->organization_id,
            'organization_id' => $waste->organization_id,
            'branch_id' => $other->id,
            'waste_id' => $waste->id,
            'created_by' => $actor->id,
            'created_at' => $now,
            'updated_at' => $now,
        ])->values()->all());

        $this->logSecurityEventsInBatch(request(), 'BRANCH_WASTE_EXCLUDED', 'SUCCESS', $actor, $otherBranches->map(fn (Branch $other) => [
            'description' => "Residuo '{$waste->name}' excluido de la sucursal '{$other->name}' por carga masiva (solo aplica en '{$branch->name}').",
            'metadata' => ['branch_id' => $other->id, 'waste_id' => $waste->id, 'organization_id' => $waste->organization_id, 'source' => 'BULK_IMPORT'],
        ])->values()->all());
    }

    /**
     * @return Collection<int, Branch>
     */
    private function activeBranches(Organization $actingOrganization): Collection
    {
        return $this->activeBranches ??= Branch::query()
            ->where('organization_id', $actingOrganization->id)
            ->where('is_active', true)
            ->get(['id', 'name'])
            ->keyBy('id');
    }

    /**
     * Mismo set de campos que `WasteController::store()`, resolviendo sede y
     * catálogos por nombre (la plantilla los ofrece en listas). Tipo
     * `OPERATIONAL` y estado operativo `ACTIVE` por defecto, como hoy (R8).
     *
     * @param  array<string, string|null>  $rowData
     * @return array<string, mixed>
     */
    private function resolveAttributes(array $rowData, Organization $actingOrganization, User $actor): array
    {
        $data = [
            'organization_id' => $actingOrganization->id,
            'name' => trim((string) $rowData['nombre']),
            // RN-047: si se omite, el modelo propone el código al crear.
            'code' => $this->nullableTrim($rowData['codigo_residuo'] ?? null),
            'description' => $this->nullableTrim($rowData['descripcion'] ?? null),
            'internal_reference' => $this->nullableTrim($rowData['referencia_interna'] ?? null),
            'operational_notes' => $this->nullableTrim($rowData['observaciones_operativas'] ?? null),
            'waste_category_id' => $this->resolveNamedCatalogId($rowData, 'categoria_residuo'),
            'physical_state_id' => $this->resolveNamedCatalogId($rowData, 'estado_fisico'),
            'measurement_unit_id' => $this->resolveNamedCatalogId($rowData, 'unidad_medida'),
            'generation_frequency_id' => $this->resolveNamedCatalogId($rowData, 'frecuencia_generacion'),
            'quantity' => $this->nullableFloat($rowData['cantidad'] ?? null, 'cantidad'),
            // `requiere_transporte_especial` / `requiere_epp_especial` se
            // retiraron de la carga el 2026-08-13: son características
            // especiales que ahora marca el GESTOR al evaluar, no el Generador
            // al declarar (ver WasteController::validationRules()).
            'waste_type_id' => $this->defaultCatalogId(WasteType::class, 'OPERATIONAL'),
            'operational_status_id' => $this->defaultCatalogId(WasteOperationalStatus::class, 'ACTIVE'),
            'is_active' => true,
            'created_by' => $actor->id,
            'updated_by' => $actor->id,
        ];

        // Mismo comportamiento que `WasteController::store()`: los campos
        // opcionales vacíos no se pasan como `null` explícito a `create()`
        // (violaría columnas booleanas NOT NULL con default de esquema), se
        // omiten para que aplique el default de la BD.
        return array_filter($data, fn ($value) => $value !== null);
    }

    /**
     * Sede por nombre, SOLO entre las sedes activas (no borradas) de la
     * organización para la que se carga (FR-013 de la spec 003): una sede de
     * otra organización no se reconoce, aunque la plantilla se haya
     * descargado para ella (edge case de la spec). Spec 005 (FR-018/FR-020):
     * vacía = `null` (aplica en todas las sedes); una sede indicada que no
     * existe, está inactiva o es ambigua sigue rechazando la fila.
     */
    private function resolveBranch(?string $rawName, Organization $actingOrganization): ?Branch
    {
        $name = $this->nullableTrim($rawName);

        if ($name === null) {
            return null;
        }

        $index = $this->catalogIndex['sede'] ??= $this->indexByName($this->activeBranches($actingOrganization));
        $ids = $index[$this->normalizeName($name)] ?? [];

        if ($ids === []) {
            throw ValidationException::withMessages(['sede' => ["No existe una sede activa '{$name}' en esta organización."]]);
        }

        if (count($ids) > 1) {
            throw ValidationException::withMessages(['sede' => ["'{$name}' es ambiguo en sede: hay más de una sede activa con ese nombre en esta organización."]]);
        }

        return $this->activeBranches($actingOrganization)->get($ids[0]);
    }

    /**
     * Valor de catálogo por nombre normalizado, solo entre los activos (los
     * borrados los excluye `SoftDeletes`). Dos activos con el mismo nombre
     * normalizado rechazan la fila: no se elige uno al azar (research R4).
     *
     * @param  array<string, string|null>  $rowData
     */
    private function resolveNamedCatalogId(array $rowData, string $column): ?int
    {
        $name = $this->nullableTrim($rowData[$column] ?? null);

        if ($name === null) {
            return null;
        }

        $modelClass = self::NAMED_CATALOGS[$column];
        $index = $this->catalogIndex[$column] ??= $this->indexByName($modelClass::query()->where('is_active', true)->get(['id', 'name']));
        $ids = $index[$this->normalizeName($name)] ?? [];

        if ($ids === []) {
            throw ValidationException::withMessages([$column => ["'{$name}' no es un valor activo de {$column}. Elígelo de la lista de la plantilla."]]);
        }

        if (count($ids) > 1) {
            throw ValidationException::withMessages([$column => ["'{$name}' es ambiguo en {$column}: hay más de un valor activo con ese nombre."]]);
        }

        return $ids[0];
    }

    /**
     * @param  iterable<Model>  $records
     * @return array<string, list<int>>
     */
    private function indexByName(iterable $records): array
    {
        $index = [];
        foreach ($records as $record) {
            $index[$this->normalizeName((string) $record->name)][] = $record->id;
        }

        return $index;
    }

    /**
     * Mismo criterio que `GeneratorBulkImportService::normalizePlace()`: sin
     * tildes, en mayúsculas y con los espacios colapsados.
     */
    private function normalizeName(string $name): string
    {
        return Str::of(Str::ascii($name))->upper()->squish()->toString();
    }

    /**
     * @param  class-string<Model>  $modelClass
     * @return list<int>
     */
    private function resolveCodes(mixed $rawValue, string $modelClass, string $field): array
    {
        $codes = $this->splitMultiValue($rawValue);

        if ($codes === []) {
            return [];
        }

        $found = $modelClass::query()->whereIn('code', $codes)->pluck('id', 'code');
        $missing = array_diff($codes, $found->keys()->all());

        if ($missing !== []) {
            throw ValidationException::withMessages([
                $field => ['Códigos no reconocidos: '.implode(', ', $missing).'.'],
            ]);
        }

        return $found->values()->all();
    }

    /**
     * Mismo hallazgo de seguridad ya corregido en `WasteController`
     * (`assertWasteStreamsAccessibleBy()`): `exists` en un `Rule` NO verifica
     * accesibilidad, solo existencia -- las corrientes Y/A admiten registros
     * privados por tenant.
     *
     * Hallazgo Medio (especialista-seguridad, 2026-08-12): la accesibilidad
     * se evalúa contra `$actingOrganizationId` (la organización DUEÑA del
     * residuo -- el Generador cuando se declara "a nombre de"), NUNCA contra
     * el actor real. `WasteStream::isAccessibleBy(User $actor)` no sirve
     * aquí -- ese método asume actor y dueño del residuo son la MISMA
     * organización (cierto en todo el resto del sistema, donde nunca se
     * declara a nombre de un tercero), así que se evalúa inline en vez de
     * reutilizarlo. Sin este cambio, un Subgestor podría etiquetar el
     * residuo de un Generador con una corriente PRIVADA del Subgestor -- el
     * Generador vería esa clasificación (es dueño del residuo) aunque nunca
     * tendría acceso al catálogo si lo consultara directamente, una fuga de
     * metadata de catálogo privado hacia una organización sin visibilidad
     * sobre él.
     *
     * @return list<int>
     */
    private function resolveWasteStreamIds(mixed $rawValue, int $actingOrganizationId): array
    {
        $ids = $this->resolveCodes($rawValue, WasteStream::class, 'codigos_corrientes');

        if ($ids === []) {
            return [];
        }

        $accessibleCount = WasteStream::query()->whereKey($ids)
            ->where(fn ($query) => $query->whereNull('tenant_organization_id')->orWhere('tenant_organization_id', $actingOrganizationId))
            ->count();

        if ($accessibleCount !== count($ids)) {
            throw ValidationException::withMessages([
                'codigos_corrientes' => ['Una o más corrientes indicadas no son accesibles para esta organización.'],
            ]);
        }

        return $ids;
    }

    /**
     * Mismo criterio que `resolveWasteStreamIds()` de arriba -- accesibilidad
     * evaluada contra `$actingOrganizationId`, no contra el actor real.
     *
     * @return list<int>
     */
    private function resolveUnCodeIds(mixed $rawValue, int $actingOrganizationId): array
    {
        $ids = $this->resolveCodes($rawValue, UnCode::class, 'codigos_un');

        if ($ids === []) {
            return [];
        }

        $accessibleCount = UnCode::query()->whereKey($ids)
            ->where(fn ($query) => $query->whereNull('tenant_organization_id')->orWhere('tenant_organization_id', $actingOrganizationId))
            ->count();

        if ($accessibleCount !== count($ids)) {
            throw ValidationException::withMessages([
                'codigos_un' => ['Uno o más códigos UN indicados no son accesibles para esta organización.'],
            ]);
        }

        return $ids;
    }

    /**
     * @return list<string>
     */
    private function splitMultiValue(mixed $rawValue): array
    {
        $trimmed = trim((string) ($rawValue ?? ''));

        if ($trimmed === '') {
            return [];
        }

        return collect(explode(self::MULTI_VALUE_SEPARATOR, $trimmed))
            ->map(fn ($value) => trim($value))
            ->filter(fn ($value) => $value !== '')
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @param  class-string<Model>  $modelClass
     */
    private function defaultCatalogId(string $modelClass, string $code): int
    {
        $id = $modelClass::query()->where('code', $code)->value('id');

        if ($id === null) {
            throw new \LogicException("Catálogo {$modelClass} sin el valor por defecto '{$code}' sembrado.");
        }

        return $id;
    }

    private function nullableTrim(mixed $value): ?string
    {
        $trimmed = trim((string) ($value ?? ''));

        return $trimmed === '' ? null : $trimmed;
    }

    private function nullableFloat(mixed $value, string $field): ?float
    {
        $trimmed = $this->nullableTrim($value);

        if ($trimmed === null) {
            return null;
        }

        if (! is_numeric($trimmed) || (float) $trimmed < 0) {
            throw ValidationException::withMessages([
                $field => ["{$field} debe ser un número mayor o igual a 0; se recibió '{$trimmed}'."],
            ]);
        }

        return (float) $trimmed;
    }

}
