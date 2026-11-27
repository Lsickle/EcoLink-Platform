<?php

namespace App\Services\WeightDistribution;

use App\Exceptions\CodedConflict;
use App\Exceptions\CodedUnprocessable;
use App\Jobs\PrepareCertificates;
use App\Jobs\PrepareWeightDistribution;
use App\Models\Certificate;
use App\Models\User;
use App\Models\WeightDistribution;
use App\Models\WeightDistributionStatus;
use App\Services\SecurityEventLogger;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Spec 020 (US1, T015; contracts §3 y §4; FR-007 a FR-010, FR-012; research
 * R5, R6 y R11): guardar el borrador y confirmar la distribución del
 * Subgestor.
 *
 * Todo en una transacción con la distribución bloqueada (`lockForUpdate`).
 * Orden de las verificaciones: confirmada → 422 `CONFIRMED_IMMUTABLE`;
 * `expected_version` distinta → 409 `DISTRIBUTION_CHANGED` (FR-012, gana la
 * primera); después las reglas de cada acción. Quién puede actuar lo decide
 * antes `WeightDistributionPolicy::manage()`; el motor vuelve a validar el
 * rol al confirmar (R2).
 *
 * Nunca toca la recepción, sus grupos, el MDE ni la conciliación (FR-021).
 */
class WeightDistributionService
{
    public const CONFIRMED_IMMUTABLE = 'CONFIRMED_IMMUTABLE';

    public const DISTRIBUTION_CHANGED = 'DISTRIBUTION_CHANGED';

    public const UNKNOWN_CELL = 'UNKNOWN_CELL';

    public const MISSING_CELL = 'MISSING_CELL';

    public const GROUPS_UNBALANCED = 'GROUPS_UNBALANCED';

    /** Contracts §4b (FR-025): solo se anula una confirmada. */
    public const NOT_CONFIRMED = 'NOT_CONFIRMED';

    public const ALREADY_ANNULLED = 'ALREADY_ANNULLED';

    /** Spec 021 (FR-022, ECO-441): respalda un certificado emitido vigente. */
    public const CERTIFIED = 'CERTIFIED';

    /** Spec 025 (FR-013, contracts §11): alguna línea tiene tratamientos. */
    public const TREATMENT_EXISTS = 'TREATMENT_EXISTS';

    /** FR-007: kg no negativos con hasta 3 decimales (15 enteros: NUMERIC(18,3)). */
    private const CELL_PATTERN = '/^\d{1,15}(\.\d{1,3})?$/';

    /** Spec 020 (R7): códigos de error de una celda, compartidos con el importador de la plantilla. */
    public const CELL_NOT_NUMERIC = 'NOT_NUMERIC';

    public const CELL_NEGATIVE = 'NEGATIVE';

    public const CELL_TOO_MANY_DECIMALS = 'TOO_MANY_DECIMALS';

    /** R11 / FR-019: origen del guardado del borrador, en la auditoría (la línea de tiempo muestra el import aparte). */
    public const SOURCE_SCREEN = 'SCREEN';

    public const SOURCE_IMPORT = 'IMPORT';

    /**
     * FR-007: mensaje del error de una celda, o null si es válida. `null` es
     * una celda vacía, válida en el borrador (FR-008). Lo usa la petición.
     */
    public static function cellError(mixed $value): ?string
    {
        return self::cellErrorDetail($value)['message'] ?? null;
    }

    /**
     * FR-007 (y R7 para la plantilla): código y mensaje del error de una
     * celda, o null si es válida (`null` = celda vacía). Un valor de más de
     * 15 enteros no cabe en NUMERIC(18,3) y se reporta como `NOT_NUMERIC`.
     *
     * @return array{code: string, message: string}|null
     */
    public static function cellErrorDetail(mixed $value): ?array
    {
        if ($value === null) {
            return null;
        }

        $text = is_int($value) || is_float($value) ? (string) $value : $value;

        if (! is_string($text) || preg_match('/^-?\d+(\.\d+)?$/', trim($text)) !== 1) {
            return ['code' => self::CELL_NOT_NUMERIC, 'message' => 'Debe ser un número en kg, con punto decimal.'];
        }

        $text = trim($text);

        return match (true) {
            str_starts_with($text, '-') => ['code' => self::CELL_NEGATIVE, 'message' => 'No puede ser negativo.'],
            preg_match('/\.\d{4,}$/', $text) === 1 => ['code' => self::CELL_TOO_MANY_DECIMALS, 'message' => 'Admite hasta 3 decimales.'],
            preg_match(self::CELL_PATTERN, $text) !== 1 => ['code' => self::CELL_NOT_NUMERIC, 'message' => 'El valor es demasiado grande.'],
            default => null,
        };
    }

    /**
     * Contracts §3 (FR-008, Clarification 14): reemplaza el borrador entero.
     * Exige todas las celdas habilitadas, ni una más (`UNKNOWN_CELL`,
     * `MISSING_CELL`). Una celda con varias líneas se reparte entre ellas al
     * gramo (`splitCellAcrossLines`); `null` deja la celda vacía. Se acepta
     * aunque algún grupo no cuadre. `$expectedVersion` null (importador de la
     * plantilla, US2) no verifica la versión. `$source` (`SCREEN` o
     * `IMPORT`) queda en la auditoría.
     *
     * @param  array<string, mixed>  $cells
     * @param  array{ip?: string|null, user_agent?: string|null}  $context
     */
    public static function saveDraft(WeightDistribution $distribution, User $actor, ?int $expectedVersion, array $cells, array $context = [], string $source = self::SOURCE_SCREEN): WeightDistribution
    {
        return DB::transaction(function () use ($distribution, $actor, $expectedVersion, $cells, $context, $source) {
            $locked = self::lock($distribution, $expectedVersion);
            $matrix = WeightDistributionMatrix::for($locked);
            $enabled = array_keys($matrix->linesByCell());
            $sent = array_map('strval', array_keys($cells));

            $unknown = array_values(array_diff($sent, $enabled));

            if ($unknown !== []) {
                throw CodedUnprocessable::because(self::UNKNOWN_CELL, 'cells', 'La distribución no tiene celdas habilitadas con esas llaves.', ['cells' => $unknown]);
            }

            $missing = array_values(array_diff($enabled, $sent));

            if ($missing !== []) {
                throw CodedUnprocessable::because(self::MISSING_CELL, 'cells', 'Envíe todas las celdas habilitadas de la distribución.', ['cells' => $missing]);
            }

            $quantities = [];
            $errors = [];
            $emptyCount = 0;

            foreach ($cells as $key => $value) {
                $error = self::cellError($value);

                if ($error !== null) {
                    $errors["cells.{$key}"] = [$error];

                    continue;
                }

                if ($value === null) {
                    $emptyCount++;

                    foreach ($matrix->linesByCell()[$key] as $line) {
                        $quantities[$line['id']] = null;
                    }

                    continue;
                }

                $quantities += $matrix->splitCellAcrossLines((string) $key, bcadd(trim((string) $value), '0', 3));
            }

            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }

            self::writeQuantities($quantities);

            $locked->forceFill([
                'version' => $locked->version + 1,
                'draft_saved_at' => now(),
                'draft_saved_by' => $actor->id,
            ])->save();

            SecurityEventLogger::log($context, 'WEIGHT_DISTRIBUTION_DRAFT_SAVED', 'SUCCESS', 'Borrador de la distribución de pesos guardado.', $actor, [
                'weight_distribution_id' => $locked->id,
                'version' => $locked->version,
                'cell_count' => count($cells),
                'empty_count' => $emptyCount,
                'source' => $source,
                'acting_organization_id' => $actor->tenant_organization_id,
            ]);

            return $locked->fresh();
        });
    }

    /**
     * Contracts §4 (FR-009): confirma si cada grupo suma exactamente su base
     * al gramo y no tiene celdas vacías; si no, rechaza todo con 422
     * `GROUPS_UNBALANCED` y los grupos que fallan
     * (`{id, base_kg, sum_kg, difference_kg, empty_count}`, diferencia =
     * suma − base). DRAFT → CONFIRMED por el motor (R2), con `confirmed_*` y
     * la versión + 1 en la misma escritura.
     *
     * @param  array{ip?: string|null, user_agent?: string|null}  $context
     */
    public static function confirm(WeightDistribution $distribution, User $actor, int $expectedVersion, array $context = []): WeightDistribution
    {
        return DB::transaction(function () use ($distribution, $actor, $expectedVersion, $context) {
            $locked = self::lock($distribution, $expectedVersion);
            $unbalanced = self::unbalancedGroups(WeightDistributionMatrix::for($locked));

            if ($unbalanced !== []) {
                throw CodedUnprocessable::because(
                    self::GROUPS_UNBALANCED, 'cells',
                    'Cada grupo debe sumar exactamente su base, sin celdas vacías.',
                    ['groups' => $unbalanced],
                );
            }

            $confirmed = WeightDistributionWorkflowService::transition($locked, $actor, WeightDistributionStatus::CONFIRMED, [
                'confirmed_at' => now(),
                'confirmed_by_user_id' => $actor->id,
                'version' => $locked->version + 1,
            ]);

            SecurityEventLogger::log($context, 'WEIGHT_DISTRIBUTION_CONFIRMED', 'SUCCESS', 'Distribución de pesos confirmada.', $actor, [
                'weight_distribution_id' => $confirmed->id,
                'unload_reception_id' => $confirmed->unload_reception_id,
                'version' => $confirmed->version,
                'acting_organization_id' => $actor->tenant_organization_id,
            ]);

            // Spec 021 (R2): los borradores de certificado se preparan en cola, después del commit.
            PrepareCertificates::dispatchAfterCommit($confirmed->id, $actor->id);

            return $confirmed;
        });
    }

    /**
     * Contracts §4b (FR-025, R13, Clarification 21): anula una distribución
     * confirmada (SUBGESTOR o AUTOMATIC), con la fila bloqueada. Orden:
     * anulada → 422 `ALREADY_ANNULLED`; sin confirmar → 422 `NOT_CONFIRMED`;
     * `expected_version` distinta → 409 `DISTRIBUTION_CHANGED`; certificada →
     * 422 `CERTIFIED` ({@see self::assertNotCertified()}, spec 021). La
     * transición CONFIRMED → ANNULLED va por el motor con revisión de rol; la
     * fila conserva sus valores (el trigger solo deja cambiar estado,
     * `annulled_*`, `annulment_reason`, `version` y `updated_at`).
     *
     * La auditoría `WEIGHT_DISTRIBUTION_ANNULLED` NO lleva el motivo (puede
     * tener datos personales; como la 019): queda en la fila y en la línea de
     * tiempo. Después del commit se despacha `PrepareWeightDistribution`, que
     * prepara la nueva con el modo vigente y la enlaza
     * (`replaced_by_distribution_id`).
     *
     * Spec 021 (FR-022, research R6/R13): los borradores de certificado que
     * usan sus líneas se BORRAN en la misma transacción (no tienen número ni
     * PDF), con auditoría `CERTIFICATE_DRAFT_DISCARDED`; `PrepareCertificates`
     * los regenera cuando se confirme la nueva distribución.
     *
     * @param  array{ip?: string|null, user_agent?: string|null}  $context
     */
    public static function annul(WeightDistribution $distribution, User $actor, int $expectedVersion, string $reason, array $context = []): WeightDistribution
    {
        return DB::transaction(function () use ($distribution, $actor, $expectedVersion, $reason, $context) {
            $locked = WeightDistribution::query()->whereKey($distribution->id)->lockForUpdate()->firstOrFail();

            if ($locked->isAnnulled()) {
                throw CodedUnprocessable::because(self::ALREADY_ANNULLED, 'weight_distribution', 'La distribución ya está anulada.');
            }

            if (! $locked->isConfirmed()) {
                throw CodedUnprocessable::because(self::NOT_CONFIRMED, 'weight_distribution', 'Solo se puede anular una distribución confirmada.');
            }

            if ($expectedVersion !== $locked->version) {
                throw CodedConflict::because(
                    self::DISTRIBUTION_CHANGED, 'expected_version',
                    'La distribución cambió mientras la consultaba. Recárguela e intente de nuevo.',
                );
            }

            // T042 H1 (ECO-441): distribución → certificados, como la emisión
            // (que toma esta distribución FOR SHARE antes del certificado).
            // Bloquea TODOS los que la usan y revalida después del bloqueo:
            // una emisión que confirmó mientras se esperaba se ve aquí.
            self::lockCertificatesUsing($locked);
            self::assertNotCertified($locked);
            self::assertWithoutTreatments($locked);

            $annulled = WeightDistributionWorkflowService::transition($locked, $actor, WeightDistributionStatus::ANNULLED, [
                'annulled_at' => now(),
                'annulled_by_user_id' => $actor->id,
                'annulment_reason' => $reason,
                'version' => $locked->version + 1,
            ]);

            SecurityEventLogger::log($context, 'WEIGHT_DISTRIBUTION_ANNULLED', 'SUCCESS', 'Distribución de pesos anulada.', $actor, [
                'weight_distribution_id' => $annulled->id,
                'unload_reception_id' => $annulled->unload_reception_id,
                'mode' => $annulled->mode,
                'version' => $annulled->version,
                'acting_organization_id' => $actor->tenant_organization_id,
            ]);

            self::discardCertificateDrafts($annulled, $actor, $context);

            PrepareWeightDistribution::dispatchAfterCommit($annulled->unload_reception_id, $actor->id);

            return $annulled;
        });
    }

    /**
     * Clarification 21 de la 020 (FR-025, contracts §4b) y spec 021 (FR-022,
     * ECO-441, R13, Clarification 13): no se anula mientras alguna línea
     * esté en las fuentes de un certificado emitido no revocado; primero se
     * revoca. El trigger `weight_distributions_not_certified` es la defensa
     * en profundidad con el mismo criterio.
     */
    private static function assertNotCertified(WeightDistribution $distribution): void
    {
        if (self::isCertified($distribution)) {
            throw CodedUnprocessable::because(
                self::CERTIFIED, 'weight_distribution',
                'La distribución respalda un certificado emitido vigente. Primero revoque el certificado.',
            );
        }
    }

    /**
     * Spec 025 (FR-013, contracts §11, research R4): no se anula mientras
     * alguna línea tenga un tratamiento no anulado (pendiente, en proceso o
     * finalizado) o un cierre de saldo. El trigger
     * `weight_distributions_with_treatments` es la defensa en profundidad. Un
     * tratamiento que se crea a la vez toma la distribución `FOR SHARE`
     * (`TreatmentBalance::lockLines()`) y espera a esta anulación, que la
     * tiene `FOR UPDATE`; después ve la línea anulada y responde
     * `LINE_NOT_PENDING`.
     */
    private static function assertWithoutTreatments(WeightDistribution $distribution): void
    {
        if (self::hasTreatments($distribution)) {
            throw CodedUnprocessable::because(
                self::TREATMENT_EXISTS, 'weight_distribution',
                'La distribución tiene tratamientos registrados (en proceso, finalizados o con saldo cerrado) sobre sus residuos y no se puede anular.',
            );
        }
    }

    /** Spec 025 (FR-013): si alguna línea tiene tratamientos o saldo cerrado (`permissions.annul`). */
    public static function hasTreatments(WeightDistribution $distribution): bool
    {
        $lineIds = DB::table('weight_distribution_lines')->where('weight_distribution_id', $distribution->id)->select('id');

        return DB::table('waste_treatment_execution_inputs as i')
            ->join('waste_treatment_executions as e', 'e.id', '=', 'i.waste_treatment_execution_id')
            ->whereIn('i.weight_distribution_line_id', $lineIds)
            ->whereNull('e.cancelled_at')
            ->exists()
            || DB::table('waste_treatment_balance_closures')->whereIn('weight_distribution_line_id', $lineIds)->exists();
    }

    /** Spec 021 (FR-022): si respalda un certificado emitido vigente (`permissions.annul`). */
    public static function isCertified(WeightDistribution $distribution): bool
    {
        return self::certificatesUsing($distribution)
            ->whereNotNull('c.issued_at')
            ->whereNull('c.revoked_at')
            ->exists();
    }

    /**
     * Spec 021 (FR-022, R6): borra los borradores de certificado que usan
     * líneas de la distribución anulada (ítems y fuentes caen en cascada).
     *
     * @param  array{ip?: string|null, user_agent?: string|null}  $context
     */
    private static function discardCertificateDrafts(WeightDistribution $distribution, User $actor, array $context): void
    {
        // Ya bloqueados por `lockCertificatesUsing()` (T042 H1).
        $drafts = Certificate::query()
            ->whereNull('issued_at')
            ->whereIn('id', self::certificatesUsing($distribution)->whereNull('c.issued_at')->select('c.id'))
            ->orderBy('id')
            ->get(['id', 'service_request_id', 'gestor_organization_id', 'replaces_certificate_id']);

        foreach ($drafts as $draft) {
            $draft->delete();

            SecurityEventLogger::log($context, 'CERTIFICATE_DRAFT_DISCARDED', 'SUCCESS', 'Borrador de certificado descartado por la anulación de su distribución.', $actor, [
                'certificate_id' => $draft->id,
                'weight_distribution_id' => $distribution->id,
                'service_request_id' => $draft->service_request_id,
                'gestor_organization_id' => $draft->gestor_organization_id,
                'replaces_certificate_id' => $draft->replaces_certificate_id,
                'acting_organization_id' => $actor->tenant_organization_id,
            ]);
        }
    }

    /**
     * T042 H1 (ECO-441): `FOR UPDATE`, en orden de id, de TODOS los
     * certificados que usan la distribución (borradores, emitidos y
     * revocados; sin filtrar por `issued_at`, para que una emisión en curso
     * no se cuele entre la verificación y la anulación).
     */
    private static function lockCertificatesUsing(WeightDistribution $distribution): void
    {
        Certificate::query()
            ->whereIn('id', self::certificatesUsing($distribution)->select('c.id'))
            ->orderBy('id')
            ->lockForUpdate()
            ->pluck('id');
    }

    /** Certificados (alias `c`) que usan alguna línea de la distribución. */
    private static function certificatesUsing(WeightDistribution $distribution): QueryBuilder
    {
        return DB::table('certificates as c')
            ->whereExists(fn (QueryBuilder $sources) => $sources
                ->select(DB::raw(1))
                ->from('certificate_items as i')
                ->join('certificate_item_sources as s', 's.certificate_item_id', '=', 'i.id')
                ->join('weight_distribution_lines as l', 'l.id', '=', 's.weight_distribution_line_id')
                ->whereColumn('i.certificate_id', 'c.id')
                ->where('l.weight_distribution_id', $distribution->id));
    }

    /**
     * FR-009: grupos descuadrados o con celdas vacías.
     *
     * @return list<array{id: int, base_kg: string, sum_kg: string, difference_kg: string, empty_count: int}>
     */
    public static function unbalancedGroups(WeightDistributionMatrix $matrix): array
    {
        $emptyByGroup = [];

        foreach ($matrix->cells() as $key => $cell) {
            if ($cell['quantity_kg'] === null) {
                $groupId = (int) strtok($key, ':');
                $emptyByGroup[$groupId] = ($emptyByGroup[$groupId] ?? 0) + 1;
            }
        }

        $unbalanced = [];

        foreach ($matrix->groups() as $group) {
            $empty = $emptyByGroup[$group['id']] ?? 0;

            if ($empty > 0 || bccomp($group['difference_kg'], '0', 3) !== 0) {
                $unbalanced[] = [
                    'id' => $group['id'],
                    'base_kg' => $group['base_kg'],
                    'sum_kg' => $group['sum_kg'],
                    'difference_kg' => $group['difference_kg'],
                    'empty_count' => $empty,
                ];
            }
        }

        return $unbalanced;
    }

    private static function lock(WeightDistribution $distribution, ?int $expectedVersion): WeightDistribution
    {
        $locked = WeightDistribution::query()->whereKey($distribution->id)->lockForUpdate()->firstOrFail();

        if ($locked->isConfirmed()) {
            throw self::immutable();
        }

        if ($expectedVersion !== null && $expectedVersion !== $locked->version) {
            throw CodedConflict::because(
                self::DISTRIBUTION_CHANGED, 'expected_version',
                'La distribución cambió mientras la editaba. Recárguela e intente de nuevo.',
            );
        }

        return $locked;
    }

    public static function immutable(): CodedUnprocessable
    {
        return CodedUnprocessable::because(self::CONFIRMED_IMMUTABLE, 'weight_distribution', 'La distribución ya está confirmada y no admite cambios.');
    }

    /**
     * Un UPDATE por bloque (`UPDATE … FROM (VALUES …)`), sin N+1.
     *
     * @param  array<int, string|null>  $quantities  id de línea => kg o null
     */
    private static function writeQuantities(array $quantities): void
    {
        foreach (array_chunk($quantities, 500, preserve_keys: true) as $chunk) {
            $values = [];
            $bindings = [];

            foreach ($chunk as $lineId => $kg) {
                $values[] = '(?::bigint, ?::numeric)';
                $bindings[] = $lineId;
                $bindings[] = $kg;
            }

            DB::update(
                'UPDATE weight_distribution_lines AS l SET quantity_kg = v.quantity_kg, updated_at = now() '
                .'FROM (VALUES '.implode(', ', $values).') AS v(id, quantity_kg) WHERE l.id = v.id',
                $bindings,
            );
        }
    }
}
