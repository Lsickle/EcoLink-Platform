<?php

namespace App\Services;

use App\Http\Controllers\Api\Admin\GeneratorGestorRelationshipController;
use App\Http\Controllers\Api\Admin\GeneratorSubgestorRelationshipController;
use App\Exceptions\BulkImportNoLongerProcessing;
use App\Exceptions\GroupAlreadyRecorded;
use App\Models\Branch;
use App\Models\BranchType;
use App\Models\BusinessRole;
use App\Models\Country;
use App\Models\Department;
use App\Models\GeneratorBulkImport;
use App\Models\GeneratorBulkImportItem;
use App\Models\Locality;
use App\Models\Municipality;
use App\Models\Organization;
use App\Models\OrganizationBusinessRole;
use App\Models\OrganizationStatus;
use App\Models\User;
use App\Services\Concerns\DetectsRetryableDatabaseErrors;
use App\Services\Spreadsheets\SafeXlsxReader;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;
use Throwable;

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
 * vinculado. A una organización que ya existía nunca se le crea usuario
 * (hallazgo Crítico, 2026-08-11, ver `processGenerator()`). Un Generador
 * nuevo recibe su administrador pendiente e invitado por correo (spec 001,
 * FR-010).
 */
class GeneratorBulkImportService
{
    use DetectsRetryableDatabaseErrors;

    /**
     * Hallazgo #4 (especialista-seguridad, 2026-11-03): la carga era síncrona;
     * con 10.000 filas podía cortarse por tiempo y dejar Generadores creados
     * sin terminar el lote. 1000 lo fijó el usuario (2026-11-03). Desde la
     * spec 001 se procesa en la cola por bloques (`ProcessGeneratorBulkImportJob`).
     */
    public const MAX_ROWS = 1000;

    /**
     * Spec 001 (FR-011): las invitaciones de la carga masiva vencen a los 30
     * días; las demás del sistema siguen en 7.
     */
    public const INVITATION_TTL_DAYS = 30;

    /**
     * Spec 001 (aclaración 2, FR-013, FR-014, research R10.2): un solo mensaje
     * para el correo en uso y el NIT no vinculable, para que ninguna fila
     * revele si un correo o un NIT existen en EcoLink.
     */
    public const ROW_REJECTED_MESSAGE = 'No fue posible crear o vincular esta fila. Revisa el NIT y el correo de la organización.';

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
     * Spec 001 (FR-013, research R4): correos (normalizados) ya usados por un
     * Generador nuevo de este archivo. Las UNIQUE de la base ya cubren los
     * confirmados; este conjunto se reconstruye desde
     * `generator_bulk_import_items.invited_email` al empezar cada bloque.
     *
     * @var array<string, true>
     */
    private array $usedEmails = [];

    /**
     * Lee la hoja de captura del .xlsx y agrupa las filas por
     * `(tax_id, tax_id_type)`. Filas inválidas (columnas requeridas faltantes)
     * se reportan como error individual sin formar parte de ningún grupo --
     * una fila mal formada dentro de un Generador válido no bloquea las demás
     * sedes de ese mismo Generador.
     *
     * Spec 001 (research R1): determinista. Los grupos van en el orden del
     * archivo (primera fila de cada grupo), así que el índice de un grupo es
     * el mismo en cada bloque y sirve de cursor (`next_group_index`).
     * `total_rows` son las filas de datos leídas (sin vacías, hasta el tope) y
     * `rejected_rows` las que ya quedaron como error de parseo.
     *
     * @return array{groups: list<array{tax_id: string, tax_id_type: string, first_row: int, rows: list<array{row: int, data: array<string, mixed>}>}>, parse_errors: list<array{row: int, message: string}>, total_rows: int, rejected_rows: int}
     */
    public function parse(string $path): array
    {
        $rows = $this->readCaptureSheet($path);
        // No `array_shift()`: renumeraría las claves y se perdería el número
        // de fila de Excel que se reporta en los errores.
        // El `*` rojo que marca los obligatorios en la plantilla
        // (2026-11-03) no forma parte del nombre de la columna.
        $header = array_map(SafeXlsxReader::headerName(...), $rows[1] ?? []);
        unset($rows[1]);

        $groups = [];
        $errors = [];
        $dataRows = 0;
        $rejectedRows = 0;

        foreach ($rows as $rowNumber => $row) {
            // Excel deja filas "vacías" (formato, contenido borrado): no son
            // datos ni cuentan para el tope.
            if (collect($row)->every(fn ($value) => $value === null || trim((string) $value) === '')) {
                continue;
            }

            if (++$dataRows > self::MAX_ROWS) {
                $dataRows = self::MAX_ROWS;
                $errors[] = ['row' => $rowNumber, 'message' => 'Se alcanzó el máximo de '.self::MAX_ROWS.' filas por archivo; el resto no se procesó.'];

                break;
            }

            $data = [];
            foreach ($header as $index => $column) {
                if ($column !== '') {
                    $data[$column] = SafeXlsxReader::cellToString($row[$index] ?? null);
                }
            }

            $missing = array_filter(self::REQUIRED_COLUMNS, fn ($column) => trim((string) ($data[$column] ?? '')) === '');

            if ($missing !== []) {
                $errors[] = ['row' => $rowNumber, 'message' => 'Las columnas '.implode(', ', self::REQUIRED_COLUMNS).' son requeridas.'];
                $rejectedRows++;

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
                $rejectedRows++;

                continue;
            }
            // Normalizada ANTES de agrupar (spec 002-normalizacion-nit, RN-002):
            // `900.111.222` y `900111222` son el mismo Generador y se
            // deduplican contra el mismo valor guardado. Misma regla y mismo
            // mensaje que el formulario de organizaciones.
            $taxId = TaxIdNormalizer::normalize($taxIdType, (string) $data['identificacion']);

            if ($taxId === null) {
                $errors[] = ['row' => $rowNumber, 'message' => TaxIdNormalizer::errorFor($taxIdType, (string) $data['identificacion'])];
                $rejectedRows++;

                continue;
            }

            $key = $taxId.'|'.$taxIdType;

            $groups[$key]['tax_id'] ??= $taxId;
            $groups[$key]['tax_id_type'] ??= $taxIdType;
            $groups[$key]['first_row'] ??= $rowNumber;
            $groups[$key]['rows'][] = ['row' => $rowNumber, 'data' => $data];
        }

        return ['groups' => array_values($groups), 'parse_errors' => $errors, 'total_rows' => $dataRows, 'rejected_rows' => $rejectedRows];
    }

    /**
     * Spec 001 (research R1, data-model): el primer bloque fija los totales y
     * guarda los errores de parseo UNA sola vez (UPDATE condicional sobre
     * `total_groups IS NULL`), en su propia transacción.
     *
     * @param  array{groups: list<array<string, mixed>>, parse_errors: list<array{row: int, message: string}>, total_rows: int, rejected_rows: int}  $parsed
     */
    public function initialize(GeneratorBulkImport $import, array $parsed): void
    {
        GeneratorBulkImport::query()
            ->whereKey($import->id)
            ->whereNull('total_groups')
            ->update([
                'total_rows' => $parsed['total_rows'],
                'total_groups' => count($parsed['groups']),
                'parse_errors' => json_encode($parsed['parse_errors']),
                'error_count' => count($parsed['parse_errors']),
                'processed_rows' => $parsed['rejected_rows'],
                'updated_at' => now(),
            ]);
    }

    /**
     * Spec 001 (research R1, R4, R10.6): procesa hasta `$limit` grupos desde
     * el cursor guardado. Cada grupo, en SU transacción, escribe sus
     * registros, su auditoría, su ítem, el cursor y los contadores: si el
     * proceso muere después del commit el reintento salta ese grupo, y si
     * muere antes nada del grupo quedó escrito. Devuelve el cursor final.
     *
     * Un error de fila (validación o interno) se registra como ítem ERROR y
     * avanza el cursor, igual que la carga síncrona. Un error transitorio de
     * la base (conexión perdida, deadlock, serialización, lock timeout) no es
     * un error de la fila: se relanza para que el job reintente.
     *
     * B1: si la carga deja de estar en PROCESSING a mitad del bloque, el
     * grupo en curso se revierte y se lanza `BulkImportNoLongerProcessing`.
     *
     * @param  list<array{tax_id: string, tax_id_type: string, first_row: int, rows: list<array{row: int, data: array<string, mixed>}>}>  $groups
     * @param  array{ip: string|null, user_agent: string|null, metadata: array<string, mixed>}  $context
     */
    public function processRange(GeneratorBulkImport $import, array $groups, int $limit, array $context): int
    {
        // Revisión de seguridad H6: `link_as` se resuelve SIEMPRE al subir
        // (`GeneratorBulkImportController::store()`). Sin él no se infiere
        // nada por capacidad: es un error de programación y falla antes de
        // tocar un solo grupo (fuera del try/catch por grupo, que lo
        // convertiría en un error de fila).
        $linkAs = $import->link_as ?? throw new LogicException("La carga {$import->uuid} no tiene link_as; se resuelve al subir.");

        $actor = $import->creator()->firstOrFail();
        $actingOrganization = $import->actingOrganization()->firstOrFail();

        // R4: el conjunto "correo repetido en el archivo" se reconstruye
        // desde los ítems ya confirmados al reanudar.
        $this->usedEmails = GeneratorBulkImportItem::query()
            ->where('generator_bulk_import_id', $import->id)
            ->whereNotNull('invited_email')
            ->pluck('invited_email')
            ->mapWithKeys(fn (string $email) => [$email => true])
            ->all();

        $cursor = $this->cursorOf($import);
        $end = min(count($groups), $cursor + $limit);

        for ($index = $cursor; $index < $end; $index++) {
            $this->processGroup($import, $index, $groups[$index], $actingOrganization, $actor, $linkAs, $context);
        }

        return $this->cursorOf($import);
    }

    private function cursorOf(GeneratorBulkImport $import): int
    {
        return (int) GeneratorBulkImport::query()->whereKey($import->id)->value('next_group_index');
    }

    /**
     * @param  array{tax_id: string, tax_id_type: string, first_row: int, rows: list<array{row: int, data: array<string, mixed>}>}  $group
     * @param  array{ip: string|null, user_agent: string|null, metadata: array<string, mixed>}  $context
     */
    private function processGroup(GeneratorBulkImport $import, int $index, array $group, Organization $actingOrganization, User $actor, string $linkAs, array $context): void
    {
        // R10.6: ya procesado (p. ej. el cursor quedó desfasado) -> saltar.
        if ($this->itemExists($import, $index)) {
            $this->advanceCursor($import, $index);

            return;
        }

        try {
            $result = DB::transaction(function () use ($import, $index, $group, $actingOrganization, $actor, $linkAs, $context) {
                $result = $this->processGenerator($group, $actingOrganization, $actor, $linkAs);
                $this->auditGenerator($result, $actor, $context);

                $recorded = $this->recordItem($import, $index, $group, [
                    'outcome' => $result['was_existing'] ? GeneratorBulkImportItem::OUTCOME_LINKED_EXISTING : GeneratorBulkImportItem::OUTCOME_CREATED,
                    'tax_id' => $result['tax_id'],
                    'legal_name' => mb_substr($result['legal_name'], 0, 255),
                    'organization_id' => $result['organization_id'],
                    'branches_created' => $result['branches_created'],
                    'invited_user_id' => $result['user_id'],
                    'invited_username' => $result['invited_username'],
                    'invited_email' => $result['invited_email'],
                ], $result['was_existing'] ? 'linked_existing_count' : 'created_count');

                // Otro proceso ya registró este grupo: se revierte todo lo
                // del grupo (la invitación se encola solo tras el commit).
                if (! $recorded) {
                    throw new GroupAlreadyRecorded;
                }

                return $result;
            });

            if ($result['invited_email'] !== null) {
                $this->usedEmails[$result['invited_email']] = true;
            }
        } catch (GroupAlreadyRecorded) {
            $this->advanceCursor($import, $index);
        } catch (BulkImportNoLongerProcessing $e) {
            throw $e;
        } catch (ValidationException $e) {
            $this->recordError($import, $index, $group, collect($e->errors())->flatten()->first() ?? 'Error de validación.');
        } catch (Throwable $e) {
            if ($this->isRetryableDatabaseError($e)) {
                throw $e;
            }

            report($e);
            $this->recordError($import, $index, $group, 'No se pudo procesar este Generador por un error interno.');
        }
    }

    private function itemExists(GeneratorBulkImport $import, int $index): bool
    {
        return GeneratorBulkImportItem::query()
            ->where('generator_bulk_import_id', $import->id)
            ->where('group_index', $index)
            ->exists();
    }

    /**
     * Ítem + cursor + contadores. `insertOrIgnore` (ON CONFLICT DO NOTHING)
     * en vez de capturar la violación del UNIQUE: en Postgres una violación
     * aborta la transacción en curso (R10.6). Devuelve si se insertó.
     *
     * B1 (revisión de seguridad de la spec 018, 2026-11-21): el cursor solo
     * avanza si la carga sigue en PROCESSING; si no,
     * `BulkImportNoLongerProcessing` revierte el grupo (está dentro de su
     * transacción) y corta el bloque.
     *
     * @param  array{tax_id: string, tax_id_type: string, first_row: int, rows: list<array{row: int, data: array<string, mixed>}>}  $group
     * @param  array<string, mixed>  $attributes
     */
    private function recordItem(GeneratorBulkImport $import, int $index, array $group, array $attributes, string $counter): bool
    {
        $inserted = GeneratorBulkImportItem::query()->insertOrIgnore([
            'generator_bulk_import_id' => $import->id,
            'group_index' => $index,
            'first_row' => $group['first_row'],
            'branches_created' => 0,
            'created_at' => now(),
            ...$attributes,
        ]);

        if ($inserted === 0) {
            return false;
        }

        $next = $index + 1;
        $rows = count($group['rows']);

        $updated = GeneratorBulkImport::query()
            ->whereKey($import->id)
            ->where('status', GeneratorBulkImport::STATUS_PROCESSING)
            ->update([
                'next_group_index' => DB::raw("GREATEST(next_group_index, {$next})"),
                'processed_rows' => DB::raw("processed_rows + {$rows}"),
                $counter => DB::raw("{$counter} + 1"),
                'updated_at' => now(),
            ]);

        if ($updated === 0) {
            throw new BulkImportNoLongerProcessing("La carga {$import->uuid} ya no está en proceso.");
        }

        return true;
    }

    /**
     * @param  array{tax_id: string, tax_id_type: string, first_row: int, rows: list<array{row: int, data: array<string, mixed>}>}  $group
     */
    private function recordError(GeneratorBulkImport $import, int $index, array $group, string $message): void
    {
        DB::transaction(function () use ($import, $index, $group, $message) {
            $recorded = $this->recordItem($import, $index, $group, [
                'outcome' => GeneratorBulkImportItem::OUTCOME_ERROR,
                'tax_id' => $group['tax_id'],
                'legal_name' => mb_substr(trim((string) ($group['rows'][0]['data']['razon_social'] ?? '')), 0, 255),
                'error_message' => mb_substr($message, 0, 500),
            ], 'error_count');

            if (! $recorded) {
                $this->advanceCursor($import, $index);
            }
        });
    }

    private function advanceCursor(GeneratorBulkImport $import, int $index): void
    {
        $next = $index + 1;

        GeneratorBulkImport::query()->whereKey($import->id)->update([
            'next_group_index' => DB::raw("GREATEST(next_group_index, {$next})"),
            'updated_at' => now(),
        ]);
    }

    /**
     * Trazabilidad POR REGISTRO (pedido del usuario, 2026-08-14): los MISMOS
     * eventos que la creación individual (`ORGANIZATION_CREATED`,
     * `BRANCH_CREATED`, `USER_CREATED_BY_ADMIN`) con la MISMA clave de
     * metadata por la que filtra cada `activity()`, dentro de la transacción
     * del Generador (hallazgo #4, 2026-11-03). Spec 001 (R6, R10.9): desde la
     * cola, con la IP y el user agent guardados al subir, más `bulk_import_id`,
     * `origin = QUEUE` y `requested_at` (`$context['metadata']`).
     *
     * @param  array<string, mixed>  $generator
     * @param  array{ip: string|null, user_agent: string|null, metadata: array<string, mixed>}  $context
     */
    private function auditGenerator(array $generator, User $actor, array $context): void
    {
        $log = fn (string $event, string $description, array $metadata) => SecurityEventLogger::log(
            $context, $event, 'SUCCESS', $description, $actor, [...$metadata, 'source' => 'BULK_IMPORT', ...$context['metadata']],
        );

        if (! $generator['was_existing']) {
            $log('ORGANIZATION_CREATED', "Organización '{$generator['legal_name']}' creada por carga masiva de Generadores.", ['organization_id' => $generator['organization_id']]);
        }

        foreach ($generator['branch_ids'] as $branchId) {
            $log('BRANCH_CREATED', "Sucursal creada por carga masiva de Generadores para '{$generator['legal_name']}'.", ['branch_id' => $branchId, 'organization_id' => $generator['organization_id']]);
        }

        // Spec 001 (research R6, FR-010): el administrador se invita; el
        // correo va enmascarado (M2 de la spec 014).
        if ($generator['user_id'] !== null) {
            $log('USER_CREATED_BY_ADMIN', "Usuario administrador '{$generator['invited_username']}' invitado por carga masiva de Generadores.", [
                'user_id' => $generator['user_id'],
                'organization_id' => $generator['organization_id'],
                'invited_email' => TransportPersonnelUserLink::maskEmail($generator['invited_email']),
            ]);
        }

        // Hallazgo #5 (2026-11-03): el vínculo da acceso a los residuos del
        // Generador, así que deja el MISMO evento que el alta individual. Si
        // ya estaba activo, no se registra nada.
        $relationship = $generator['relationship'];
        if ($relationship['created']) {
            $role = $relationship['link_as'] === 'gestor' ? 'Gestor' : 'Subgestor';
            $prefix = $relationship['link_as'] === 'gestor' ? 'gestor' : 'subgestor';
            $log(
                'GENERATOR_'.strtoupper($prefix).'_RELATIONSHIP_CREATED',
                "Generador (organización #{$relationship['generator_organization_id']}) registrado como cliente del {$role} #{$relationship['acting_organization_id']} por carga masiva.",
                [
                    "generator_{$prefix}_relationship_id" => $relationship['id'],
                    'generator_organization_id' => $relationship['generator_organization_id'],
                    "{$prefix}_organization_id" => $relationship['acting_organization_id'],
                ],
            );
        }
    }

    /**
     * Lectura segura del archivo SUBIDO POR EL USUARIO. Desde la spec
     * 003-carga-masiva-residuos-excel (research R1) los controles viven en
     * `SafeXlsxReader`, compartido con la carga de Residuos: lector XLSX
     * explícito, tope de contenido descomprimido (zip bomb), solo la hoja de
     * captura, solo las columnas de la plantilla (hallazgo #3,
     * especialista-seguridad, 2026-11-03), hasta el tope de filas y sin
     * calcular fórmulas.
     *
     * @return array<int, array<int, mixed>> filas indexadas por número de fila de Excel
     */
    private function readCaptureSheet(string $path): array
    {
        return SafeXlsxReader::read($path, GeneratorBulkImportTemplate::CAPTURE_SHEET, count(GeneratorBulkImportTemplate::COLUMNS), self::MAX_ROWS);
    }

    /**
     * @param  array{tax_id: string, tax_id_type: string, first_row: int, rows: list<array{row: int, data: array<string, mixed>}>}  $group
     * @return array<string, mixed>
     */
    private function processGenerator(array $group, Organization $actingOrganization, User $actor, string $linkAs): array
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
            // Spec 001 (FR-013, FR-014): todo se valida ANTES de crear nada y
            // en el mismo orden que `rejectWithoutRevealingExistence()`; el
            // correo en uso va al final, con el mismo mensaje que el NIT no
            // vinculable. Así una fila con el correo en uso y otra falla da
            // el mismo error para un NIT nuevo que para uno registrado.
            $this->assertRowsValidForNewGenerator($group);
            UserProvisioningService::assertRequestedUsernameAvailable($this->nullableTrim($firstRowData['nombre_usuario'] ?? null));
            $this->assertOrganizationEmailAvailable($firstRowData);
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
        $invitedAdmin = $wasExisting ? null : $this->provisionAdminIfMissing($organization, $legalName, $group['tax_id'], $firstRowData, $actingOrganization, $actor);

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
            // IDs para registrar la trazabilidad de creación de CADA registro
            // (2026-08-14), no solo el total del lote.
            'branch_ids' => $branchIds,
            // Spec 001 (FR-012): sin contraseña. `invited_email` va normalizado
            // (lo guarda el ítem de la carga); quien responde lo enmascara.
            'user_id' => $invitedAdmin?->id,
            'invited_username' => $invitedAdmin?->username,
            'invited_email' => $invitedAdmin?->email,
            // Solo para la auditoría (`auditGenerator()`); no se guarda en el
            // ítem.
            'relationship' => $relationship + ['generator_organization_id' => $organization->id, 'acting_organization_id' => $actingOrganization->id],
        ];
    }

    /**
     * Rechazo de una fila cuyo NIT ya existe sin poder vincularse, que no
     * revela que existe (hallazgo #2, ver `processGenerator()`): primero las
     * mismas validaciones que un Generador nuevo y en el mismo orden, luego
     * el mensaje genérico. Spec 001 (FR-014): el mensaje es el mismo del
     * correo en uso (`ROW_REJECTED_MESSAGE`), que para un NIT nuevo es la
     * última validación; aquí no hace falta comprobarlo porque daría el mismo
     * mensaje.
     *
     * @param  array{tax_id: string, tax_id_type: string, first_row: int, rows: list<array{row: int, data: array<string, mixed>}>}  $group
     */
    private function rejectWithoutRevealingExistence(array $group): never
    {
        $this->assertRowsValidForNewGenerator($group);
        UserProvisioningService::assertRequestedUsernameAvailable($this->nullableTrim($group['rows'][0]['data']['nombre_usuario'] ?? null));

        throw ValidationException::withMessages([
            'identificacion' => [self::ROW_REJECTED_MESSAGE],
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
     * Devuelve los IDs de las sedes creadas (no un conteo): la auditoría los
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
     * deduplicada, cuyos datos no se tocan). Desde la spec 001 (FR-010) es
     * además el correo de acceso del administrador invitado, y el respaldo del
     * aviso de vínculo comercial mientras ese administrador siga pendiente.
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
     * Spec 001 (FR-013, FR-014, research R4, R10.2): el correo de la
     * organización no puede ser de ningún usuario ni persona de EcoLink, ni de
     * otro Generador nuevo de este archivo, comparado en minúsculas y sin
     * espacios. Mismo mensaje que el NIT no vinculable.
     *
     * @param  array<string, mixed>  $rowData
     */
    private function assertOrganizationEmailAvailable(array $rowData): void
    {
        $email = UserProvisioningService::normalizeEmail((string) ($rowData['correo_organizacion'] ?? ''));

        if (isset($this->usedEmails[$email]) || UserProvisioningService::isEmailInUse($email)) {
            throw ValidationException::withMessages([
                'correo_organizacion' => [self::ROW_REJECTED_MESSAGE],
            ]);
        }
    }

    /**
     * Spec 001 (research R4, FR-010, FR-011, FR-022, FR-024): administrador
     * PENDIENTE del Generador recién creado, en su propio tenant, invitado al
     * correo de la organización por 30 días y con el contexto del correo. El
     * llamador (`processGenerator()`) SOLO invoca este método para una
     * organización recién creada por esta misma llamada -- nunca para una
     * deduplicada (ver hallazgo Crítico ahí). `$organization->users()->exists()`
     * queda como guarda defensiva adicional.
     *
     * @param  array<string, mixed>  $rowData
     */
    private function provisionAdminIfMissing(Organization $organization, string $legalName, string $taxId, array $rowData, Organization $actingOrganization, User $actor): ?User
    {
        if ($organization->users()->exists()) {
            return null;
        }

        return UserProvisioningService::createInvitedAdminForOrganization(
            $organization->id,
            $legalName,
            (string) $rowData['correo_organizacion'],
            $this->nullableTrim($rowData['nombre_usuario'] ?? null),
            $actor,
            self::INVITATION_TTL_DAYS,
            [
                'generator_legal_name' => $legalName,
                'generator_tax_id' => $taxId,
                'registered_by' => $actingOrganization->legal_name,
            ],
        );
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
    private function linkToActingOrganization(Organization $generatorOrganization, Organization $actingOrganization, User $actor, string $linkAs): array
    {
        // Revisión de seguridad H6: sin respaldo por capacidad; un valor
        // fuera de lo admitido es un error de programación.
        $effectiveLinkAs = in_array($linkAs, ['gestor', 'subgestor'], true)
            ? $linkAs
            : throw new LogicException("link_as no válido: {$linkAs}.");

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
