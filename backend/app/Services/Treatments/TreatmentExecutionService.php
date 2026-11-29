<?php

namespace App\Services\Treatments;

use App\Exceptions\CodedConflict;
use App\Exceptions\CodedUnprocessable;
use App\Models\BranchTreatment;
use App\Models\File;
use App\Models\ReceivedLot;
use App\Models\TreatmentExecutionStatus;
use App\Models\User;
use App\Models\WasteTreatmentBalanceClosure;
use App\Models\WasteTreatmentExecution;
use App\Models\WasteTreatmentExecutionInput;
use App\Models\WasteTreatmentOutput;
use App\Services\Certificates\CertificateDraftBuilder;
use App\Services\DocumentSequence;
use App\Services\PdfDocumentRenderer;
use App\Services\Quantities\WasteQuantityLedger;
use App\Services\ReceivedLots\GroupCap;
use App\Services\SecurityEventLogger;
use App\Services\Storage\StorageTreatmentSources;
use App\Services\StoredFileWriter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Spec 025 (T010; contracts §3 a §9; FR-003 a FR-010; research R1, R3 y R6):
 * crear, editar, evidencias, finalizar y anular tratamientos, y cerrar saldos.
 * Desde la spec 028 (T009; contracts §2; research R3; FR-004 a FR-006) las
 * entradas son lotes recibidos (agrupados o por residuo) de descargues
 * cerrados, sin esperar la distribución de pesos.
 *
 * Todo en una transacción. ORDEN DE BLOQUEO GLOBAL de la spec 028 (el mismo
 * en el manejo de grupos, la emisión y la revocación de certificados):
 *   1. distribuciones de pesos `FOR SHARE` (solo el cierre de saldo, que lee
 *      lo distribuido; la anulación de la spec 020 las toma `FOR UPDATE`);
 *   2. `reception_group_handlings` de los grupos de los lotes `FOR UPDATE`,
 *      en orden de id (`TreatmentBalance::lockForLots()`): serializa dos
 *      tratamientos sobre el mismo grupo, un cierre de saldo, una emisión y
 *      un cambio de modo (SC-002);
 *   3. el tratamiento `FOR UPDATE`.
 * Para editar y finalizar, los lotes del tratamiento se leen antes de
 * bloquearlo; si cambian entretanto, su versión también cambió y la
 * respuesta es 409 `EXECUTION_CHANGED`.
 *
 * Tope (FR-005): lo tratado y en curso de los lotes de un grupo no supera
 * su tope (el cierre de saldo no cuenta, Clarification 20) ({@see GroupCap}); el
 * trigger `received_lot_group_overflow()` es la defensa en profundidad.
 *
 * Orden de las respuestas: finalizado o anulado → 422 `NOT_EDITABLE`;
 * `expected_version` distinta → 409 `EXECUTION_CHANGED`; después las reglas
 * de cada acción. Quién puede actuar lo decide antes
 * `WasteTreatmentExecutionPolicy`; el motor valida el rol en cada transición.
 *
 * Fechas en America/Bogota. El inicio no es futuro ni anterior a la primera
 * recepción de sus residuos; el fin, no anterior al inicio ni a la última
 * recepción, ni futuro (FR-009).
 */
class TreatmentExecutionService
{
    public const MIXING_NOT_ALLOWED = 'MIXING_NOT_ALLOWED';

    public const TREATMENT_NOT_ENABLED = 'TREATMENT_NOT_ENABLED';

    public const LINE_NOT_PENDING = 'LINE_NOT_PENDING';

    public const DIFFERENT_TREATMENT_OR_BRANCH = 'DIFFERENT_TREATMENT_OR_BRANCH';

    public const EXECUTION_CHANGED = 'EXECUTION_CHANGED';

    public const QUANTITY_EXCEEDS_BALANCE = 'QUANTITY_EXCEEDS_BALANCE';

    public const NOT_EDITABLE = 'NOT_EDITABLE';

    public const EMPTY_EXECUTION = 'EMPTY_EXECUTION';

    public const UNKNOWN_LINE = 'UNKNOWN_LINE';

    public const EVIDENCE_REQUIRED = 'EVIDENCE_REQUIRED';

    public const EVIDENCE_LIMIT = 'EVIDENCE_LIMIT';

    public const INVALID_DATES = 'INVALID_DATES';

    public const ZERO_QUANTITY = 'ZERO_QUANTITY';

    public const NO_BALANCE = 'NO_BALANCE';

    public const LINE_IN_PROGRESS = 'LINE_IN_PROGRESS';

    /** Decisión 3 (2026-11-27, FR-010): cerrar saldo exige un tratamiento finalizado con cantidad. */
    public const NO_TREATMENT_YET = 'NO_TREATMENT_YET';

    /** Revisión de seguridad M1: cuentan también las quitadas (borrado lógico). */
    public const MAX_EVIDENCES = 20;

    /** M1: bytes totales de evidencias por tratamiento, también las quitadas. */
    public const MAX_EVIDENCE_BYTES = 100 * 1024 * 1024;

    /** M1: subidas de evidencias por organización y día (America/Bogota). */
    public const DAILY_EVIDENCE_QUOTA = 500;

    public const EVIDENCE_DAILY_QUOTA = 'EVIDENCE_DAILY_QUOTA';

    /** Clarification 14 (M2): la habilitación no está activa o vigente en el periodo del tratamiento. */
    public const TREATMENT_NOT_VALID_ON_DATES = 'TREATMENT_NOT_VALID_ON_DATES';

    /** Mensaje del 404 de un lote ajeno o inexistente al cerrar saldo. */
    public const LINE_NOT_FOUND_MESSAGE = 'El residuo no existe.';

    /**
     * Spec 028 (Clarification 22, revisión de seguridad M2): en un agrupado,
     * OPERACIONES y TÉCNICO cierran saldo hasta este porcentaje del tope del
     * agrupado, sumando todos sus cierres; por encima, solo el ADMINISTRADOR
     * del gestor y con evidencia adjunta. El trigger diferido
     * `waste_treatment_balance_closures_evidence` usa el mismo 5 %.
     */
    public const GROUPED_CLOSURE_FREE_PERCENT = '5';

    /** Clarification 22: el cierre supera el 5 % del tope del agrupado y el actor no es ADMINISTRADOR. */
    public const CLOSURE_REQUIRES_ADMIN = 'CLOSURE_REQUIRES_ADMIN';

    /** Clarification 22: evidencias de un cierre de saldo (`files`). */
    public const CLOSURE_FILE_ENTITY_TYPE = 'TREATMENT_BALANCE_CLOSURE';

    public const CLOSURE_EVIDENCE_CATEGORY = 'CLOSURE_EVIDENCE';

    /** Spec 028 (Clarification 17): en Por residuo, cerrar saldo exige la distribución confirmada. */
    public const DISTRIBUTION_REQUIRED = 'DISTRIBUTION_REQUIRED';

    /**
     * Contracts §3 (FR-003; RN-TRT-016, RN-TRT-017; spec 028 contracts §2).
     * Cada lote nace con lo que le queda por tratar, sin pasar de lo que su
     * grupo todavía admite (se ajusta después).
     *
     * @param  array{branch_id: int, treatment_id: int, lot_uuids: list<string>, started_on?: ?string}  $data
     * @param  array{ip?: string|null, user_agent?: string|null}  $context
     */
    public static function create(User $actor, array $data, array $context = []): WasteTreatmentExecution
    {
        abort_unless(
            TreatmentWorkflowService::actorMayTransition($actor, TreatmentExecutionStatus::PENDING, TreatmentExecutionStatus::IN_PROGRESS),
            403, 'El actor no tiene el rol requerido por el workflow configurado para registrar tratamientos.',
        );

        return DB::transaction(function () use ($actor, $data, $context) {
            StorageTreatmentSources::resetReturns();
            $organizationId = (int) $actor->tenant_organization_id;
            $branchTreatment = self::enabledBranchTreatment($organizationId, (int) $data['branch_id'], (int) $data['treatment_id']);
            $lotIds = self::ownedLotIds($organizationId, $data['lot_uuids']);

            // B1: solo se bloquean los lotes propios; después del bloqueo se revalida.
            TreatmentBalance::lockForLots($lotIds);
            // Spec 027 (R3): las áreas de almacenamiento de esos lotes, después de los manejos.
            StorageTreatmentSources::lockFor($lotIds, null);
            $lots = self::assertAddable($organizationId, $lotIds, $branchTreatment, null);
            self::assertMixing($branchTreatment, $lots);

            $startedOn = $data['started_on'] ?? null;

            if ($startedOn !== null) {
                self::assertStartDate($startedOn, $lots);
            }

            $year = Carbon::now(PdfDocumentRenderer::DISPLAY_TIMEZONE)->year;
            $execution = new WasteTreatmentExecution;
            $execution->forceFill([
                'code' => sprintf('TRT-%d-%06d', $year, DocumentSequence::next($organizationId, DocumentSequence::TREATMENT_EXECUTION, $year)),
                'organization_id' => $organizationId,
                'branch_id' => $branchTreatment->branch_id,
                'treatment_id' => $branchTreatment->treatment_id,
                'branch_treatment_id' => $branchTreatment->id,
                'treatment_execution_status_id' => TreatmentExecutionStatus::idFor(TreatmentExecutionStatus::PENDING),
                'responsible_user_id' => $actor->id,
                'created_by' => $actor->id,
                'version' => 1,
            ])->save();

            // Spec 027 (tratar desde el mapa): `quantities` (uuid => kg) fija la cantidad inicial de un lote.
            $overrides = collect(TreatmentPendingQuery::idsByUuid($organizationId, array_keys($data['quantities'] ?? [])))
                ->mapWithKeys(fn (int $lotId, string $uuid) => [$lotId => TreatmentBalance::kg($data['quantities'][$uuid])])->all();
            $quantities = array_replace(self::defaultQuantities($lotIds, null), array_intersect_key($overrides, array_flip($lotIds)));

            foreach ($quantities as $lotId => $quantity) {
                WasteTreatmentExecutionInput::query()->create([
                    'waste_treatment_execution_id' => $execution->id,
                    'received_lot_id' => $lotId,
                    'quantity_kg' => $quantity,
                ]);
            }

            if ($overrides !== []) {
                self::assertWithinGroupCaps($execution);
            }

            // Spec 027 (FR-011): lo que sale del almacenamiento (`storage_sources`).
            StorageTreatmentSources::apply($actor, $execution, [], $quantities, array_key_exists('storage_sources', $data) ? (array) $data['storage_sources'] : null, $context);

            TreatmentWorkflowService::recordCreation($execution, $actor);

            if ($startedOn !== null) {
                TreatmentWorkflowService::transition($execution, $actor, TreatmentExecutionStatus::IN_PROGRESS, ['started_on' => $startedOn]);
            }

            SecurityEventLogger::log($context, 'TREATMENT_EXECUTION_CREATED', 'SUCCESS', 'Tratamiento registrado.', $actor, [
                'treatment_execution_id' => $execution->id,
                'code' => $execution->code,
                'received_lot_ids' => $lotIds,
                'acting_organization_id' => $organizationId,
            ]);

            return $execution->fresh();
        });
    }

    /**
     * Contracts §5 (FR-004 a FR-006; spec 028 contracts §2: `inputs[].lot_uuid`,
     * `add_lot_uuids`, `remove_lot_uuids`).
     *
     * @param  array<string, mixed>  $data  validado por el controlador
     * @param  array{ip?: string|null, user_agent?: string|null}  $context
     */
    public static function update(WasteTreatmentExecution $execution, User $actor, array $data, array $context = []): WasteTreatmentExecution
    {
        return DB::transaction(function () use ($execution, $actor, $data, $context) {
            StorageTreatmentSources::resetReturns();
            $organizationId = (int) $execution->organization_id;
            $addIds = array_values(self::lotIdsByUuid($organizationId, $data['add_lot_uuids'] ?? [], strict: true));
            $removeIds = array_values(self::lotIdsByUuid($organizationId, $data['remove_lot_uuids'] ?? []));

            // Orden global: manejos de los grupos (actuales y nuevos) → áreas de almacenamiento (spec 027) → tratamiento.
            $preread = WasteTreatmentExecutionInput::query()->where('waste_treatment_execution_id', $execution->id)->pluck('received_lot_id')->map(fn ($id) => (int) $id)->all();
            $lockedLotIds = array_values(array_unique([...$preread, ...$addIds]));
            TreatmentBalance::lockForLots($lockedLotIds);
            StorageTreatmentSources::lockFor($lockedLotIds, $execution->id);
            $locked = self::lock($execution, (int) $data['expected_version']);
            $before = self::inputQuantities($locked);
            $branchTreatment = BranchTreatment::query()->withTrashed()->findOrFail($locked->branch_treatment_id);

            $currentLotIds = $locked->inputs()->pluck('received_lot_id')->map(fn ($id) => (int) $id)->all();
            $addIds = array_values(array_diff($addIds, $currentLotIds));
            $removeIds = array_values(array_intersect($removeIds, $currentLotIds));
            $finalIds = array_values(array_merge(array_diff($currentLotIds, $removeIds), $addIds));

            if ($finalIds === []) {
                throw CodedUnprocessable::because(self::EMPTY_EXECUTION, 'remove_lot_uuids', 'El tratamiento debe conservar al menos un residuo.');
            }

            if ($addIds !== []) {
                self::assertAddable($locked->organization_id, $addIds, $branchTreatment, $locked->id);
            }

            $lots = TreatmentPendingQuery::context($locked->organization_id, $finalIds);
            self::assertMixing($branchTreatment, $lots);

            $transitionToInProgress = false;

            if (array_key_exists('started_on', $data)) {
                if ($data['started_on'] === null) {
                    if ($locked->started_on !== null) {
                        throw CodedUnprocessable::because(self::INVALID_DATES, 'started_on', 'La fecha de inicio no se puede quitar.');
                    }
                } else {
                    self::assertStartDate((string) $data['started_on'], $lots);
                    $locked->started_on = $data['started_on'];
                    $transitionToInProgress = $locked->statusCode() === TreatmentExecutionStatus::PENDING;
                }
            }

            foreach (['method_applied', 'observations'] as $field) {
                if (array_key_exists($field, $data)) {
                    $value = $data[$field] === null ? null : trim((string) $data[$field]);
                    $locked->{$field} = $value === '' ? null : $value;
                }
            }

            if ($removeIds !== []) {
                $locked->inputs()->whereIn('received_lot_id', $removeIds)->delete();
            }

            foreach (self::defaultQuantities($addIds, $locked->id) as $lotId => $quantity) {
                WasteTreatmentExecutionInput::query()->create([
                    'waste_treatment_execution_id' => $locked->id,
                    'received_lot_id' => $lotId,
                    'quantity_kg' => $quantity,
                ]);
            }

            $uuids = collect($lots)->mapWithKeys(fn (object $lot) => [(string) $lot->lot_uuid => (int) $lot->lot_id])->all();

            foreach (array_values($data['inputs'] ?? []) as $index => $input) {
                $lotId = $uuids[(string) $input['lot_uuid']] ?? null;

                if ($lotId === null) {
                    throw CodedUnprocessable::because(self::UNKNOWN_LINE, "inputs.{$index}.lot_uuid", 'Ese residuo no está en el tratamiento.', ['lot_uuid' => (string) $input['lot_uuid']]);
                }

                $locked->inputs()->where('received_lot_id', $lotId)->update(['quantity_kg' => TreatmentBalance::kg($input['quantity_kg']), 'updated_at' => now()]);
            }

            if (array_key_exists('inputs', $data)) {
                self::assertWithinGroupCaps($locked);
            }

            if (array_key_exists('outputs', $data)) {
                $locked->outputs()->delete();

                foreach ($data['outputs'] ?? [] as $output) {
                    WasteTreatmentOutput::query()->create([
                        'waste_treatment_execution_id' => $locked->id,
                        'kind' => $output['kind'],
                        'description' => trim((string) $output['description']),
                        'quantity' => $output['quantity'],
                        'measurement_unit_id' => (int) $output['measurement_unit_id'],
                        'destination' => isset($output['destination']) && trim((string) $output['destination']) !== '' ? trim((string) $output['destination']) : null,
                    ]);
                }
            }

            // Spec 027 (FR-011, FR-012a): fuentes de almacenamiento de lo que crece y regresos de lo que baja o se quita.
            StorageTreatmentSources::apply($actor, $locked, $before, self::inputQuantities($locked), array_key_exists('storage_sources', $data) ? (array) $data['storage_sources'] : null, $context);

            $locked->version = $locked->version + 1;

            if ($transitionToInProgress) {
                TreatmentWorkflowService::transition($locked, $actor, TreatmentExecutionStatus::IN_PROGRESS);
            } else {
                $locked->save();
            }

            SecurityEventLogger::log($context, 'TREATMENT_EXECUTION_UPDATED', 'SUCCESS', 'Tratamiento actualizado.', $actor, [
                'treatment_execution_id' => $locked->id,
                'version' => $locked->version,
                'added_received_lot_ids' => $addIds,
                'removed_received_lot_ids' => $removeIds,
                'acting_organization_id' => $actor->tenant_organization_id,
            ]);

            return $locked->fresh();
        });
    }

    /**
     * Contracts §6 (FR-007): evidencia PDF/JPG/PNG (tipo y tamaño los valida
     * el request). No sube la versión: la finalización bloquea el tratamiento
     * y ve las evidencias del momento.
     *
     * @param  array{ip?: string|null, user_agent?: string|null}  $context
     */
    public static function addEvidence(WasteTreatmentExecution $execution, User $actor, UploadedFile $upload, array $context = []): WasteTreatmentExecution
    {
        $stored = null;

        try {
            return DB::transaction(function () use ($execution, $actor, $upload, $context, &$stored) {
                $locked = self::lockEditable($execution);

                self::assertEvidenceLimits($locked, (int) $upload->getSize());

                $file = StoredFileWriter::store($upload, WasteTreatmentExecution::FILE_ENTITY_TYPE, $locked->id, WasteTreatmentExecution::EVIDENCE_CATEGORY, $locked->organization_id, $actor);
                $stored = $file;
                $locked->evidences()->attach($file->id, ['uploaded_by' => $actor->id, 'created_at' => now()]);

                SecurityEventLogger::log($context, 'TREATMENT_EVIDENCE_UPLOADED', 'SUCCESS', 'Evidencia de tratamiento subida.', $actor, [
                    'treatment_execution_id' => $locked->id,
                    'file_id' => $file->id,
                    'acting_organization_id' => $actor->tenant_organization_id,
                ]);

                return $locked->fresh();
            });
        } catch (Throwable $exception) {
            if ($stored !== null) {
                Storage::disk($stored->storage_provider)->delete($stored->storage_path);
            }

            throw $exception;
        }
    }

    /**
     * Contracts §6: quita una evidencia (en proceso). La fila de `files` queda
     * inactiva y borrada de forma lógica (RN-158).
     *
     * @param  array{ip?: string|null, user_agent?: string|null}  $context
     */
    public static function removeEvidence(WasteTreatmentExecution $execution, User $actor, File $file, array $context = []): WasteTreatmentExecution
    {
        return DB::transaction(function () use ($execution, $actor, $file, $context) {
            $locked = self::lockEditable($execution);
            $locked->evidences()->detach($file->id);
            $file->forceFill(['is_active' => false])->save();
            $file->delete();

            SecurityEventLogger::log($context, 'TREATMENT_EVIDENCE_DELETED', 'SUCCESS', 'Evidencia de tratamiento eliminada.', $actor, [
                'treatment_execution_id' => $locked->id,
                'file_id' => $file->id,
                'acting_organization_id' => $actor->tenant_organization_id,
            ]);

            return $locked->fresh();
        });
    }

    /**
     * Contracts §7 (FR-007 a FR-009; RN-TRT-026, RN-TRT-032, RN-TRT-037).
     * Sin método aplicado, se toma el del catálogo (supuesto de la spec: "se
     * elige del método del tratamiento del catálogo o se escribe").
     *
     * @param  array{ip?: string|null, user_agent?: string|null}  $context
     */
    public static function finalize(WasteTreatmentExecution $execution, User $actor, int $expectedVersion, string $finishedOn, array $context = []): WasteTreatmentExecution
    {
        return DB::transaction(function () use ($execution, $actor, $expectedVersion, $finishedOn, $context) {
            // Orden global: manejos de los grupos → tratamiento.
            TreatmentBalance::lockForLots(WasteTreatmentExecutionInput::query()->where('waste_treatment_execution_id', $execution->id)->pluck('received_lot_id')->map(fn ($id) => (int) $id)->all());
            $locked = self::lock($execution, $expectedVersion);

            if ($locked->started_on === null || $locked->statusCode() !== TreatmentExecutionStatus::IN_PROGRESS) {
                throw CodedUnprocessable::because(self::INVALID_DATES, 'started_on', 'Registre la fecha de inicio antes de finalizar.');
            }

            $inputs = $locked->inputs()->orderBy('id')->get();
            $lots = TreatmentPendingQuery::contextForPresentation($inputs->pluck('received_lot_id')->map(fn ($id) => (int) $id)->all());

            self::assertFinishDate($finishedOn, $locked->started_on->toDateString(), $lots);
            self::assertValidOnDates($locked, $locked->started_on->toDateString(), $finishedOn);

            $zero = $inputs->filter(fn (WasteTreatmentExecutionInput $input) => bccomp((string) $input->quantity_kg, '0', 3) !== 1)
                ->map(fn (WasteTreatmentExecutionInput $input) => $lots[(int) $input->received_lot_id]->lot_uuid ?? null)->values()->all();

            if ($zero !== []) {
                throw CodedUnprocessable::because(self::ZERO_QUANTITY, 'inputs', 'Registre una cantidad mayor que 0 en cada residuo o quítelo del tratamiento.', ['lot_uuids' => $zero]);
            }

            $treatment = $locked->treatment()->first();

            if ($treatment?->requires_evidence === true && ! $locked->evidences()->exists()) {
                throw CodedUnprocessable::because(self::EVIDENCE_REQUIRED, 'evidences', 'Este tratamiento exige al menos una evidencia para finalizar.');
            }

            self::assertWithinGroupCaps($locked);

            $method = trim((string) $locked->method_applied);

            $finalized = TreatmentWorkflowService::transition($locked, $actor, TreatmentExecutionStatus::FINALIZED, [
                'finished_on' => $finishedOn,
                'finalized_at' => now(),
                'finalized_by' => $actor->id,
                'method_applied' => $method !== '' ? $method : ($treatment === null ? null : mb_substr(CertificateDraftBuilder::disposalMethodFor($treatment), 0, 200)),
                'version' => $locked->version + 1,
            ]);

            // Spec 028 (FR-021): la tratada de sus lotes y residuos.
            WasteQuantityLedger::onTreatmentFinalized($finalized, $actor);

            SecurityEventLogger::log($context, 'TREATMENT_EXECUTION_FINALIZED', 'SUCCESS', 'Tratamiento finalizado.', $actor, [
                'treatment_execution_id' => $finalized->id,
                'code' => $finalized->code,
                'acting_organization_id' => $actor->tenant_organization_id,
            ]);

            return $finalized->fresh();
        });
    }

    /**
     * Contracts §8 (FR-008, RN-199). El motivo queda en la fila y en el
     * historial del gestor; no va a la auditoría (puede traer datos
     * personales, como la spec 021).
     *
     * @param  array{ip?: string|null, user_agent?: string|null}  $context
     */
    public static function cancel(WasteTreatmentExecution $execution, User $actor, int $expectedVersion, string $reason, array $context = []): WasteTreatmentExecution
    {
        return DB::transaction(function () use ($execution, $actor, $expectedVersion, $reason, $context) {
            StorageTreatmentSources::resetReturns();
            // Spec 027 (R3, FR-012a): manejos → áreas de almacenamiento → tratamiento, para los regresos.
            $lotIds = WasteTreatmentExecutionInput::query()->where('waste_treatment_execution_id', $execution->id)->pluck('received_lot_id')->map(fn ($id) => (int) $id)->all();
            TreatmentBalance::lockForLots($lotIds);
            StorageTreatmentSources::lockFor($lotIds, $execution->id);
            $locked = self::lock($execution, $expectedVersion);
            $before = self::inputQuantities($locked);
            $reason = trim($reason);

            $cancelled = TreatmentWorkflowService::transition($locked, $actor, TreatmentExecutionStatus::CANCELLED, [
                'cancelled_at' => now(),
                'cancelled_by' => $actor->id,
                'cancellation_reason' => $reason,
                'version' => $locked->version + 1,
            ], $reason);

            // Spec 027 (FR-012a, Clarification 15): lo que salió del almacenamiento regresa.
            StorageTreatmentSources::apply($actor, $cancelled, $before, [], [], $context);

            SecurityEventLogger::log($context, 'TREATMENT_EXECUTION_CANCELLED', 'SUCCESS', 'Tratamiento anulado.', $actor, [
                'treatment_execution_id' => $cancelled->id,
                'code' => $cancelled->code,
                'acting_organization_id' => $actor->tenant_organization_id,
            ]);

            return $cancelled->fresh();
        });
    }

    /**
     * Contracts §9 (FR-010, Clarification 6) y spec 028 (contracts §2,
     * Clarifications 16 y 17): cierra el saldo de un lote del gestor, todo o
     * `$quantityKg`. Ajeno o inexistente → 404; Por residuo sin distribución
     * confirmada → 422 `DISTRIBUTION_REQUIRED`; sin saldo → 422 `NO_BALANCE`;
     * con cantidad en un tratamiento sin finalizar → 422 `LINE_IN_PROGRESS`;
     * sin ningún tratamiento finalizado con cantidad → 422 `NO_TREATMENT_YET`
     * (decisión 3: todo residuo certificado tiene fechas y método reales);
     * más que el saldo del lote → 422 `QUANTITY_EXCEEDS_BALANCE` (el cierre no
     * cuenta contra el tope del grupo, Clarification 20). Un lote admite varios cierres. No se
     * revierte. La justificación queda en la fila; la auditoría lleva el lote
     * y los kg.
     *
     * Agrupado (Clarification 22): si lo cerrado del lote con este cierre
     * supera el 5 % del tope, solo el ADMINISTRADOR (422
     * `CLOSURE_REQUIRES_ADMIN`) y con al menos una evidencia (422
     * `EVIDENCE_REQUIRED`), que se guarda en `files` y
     * `waste_treatment_balance_closure_files`.
     *
     * Bloqueo (orden global): distribuciones del grupo `FOR SHARE` → manejo
     * del grupo `FOR UPDATE`.
     *
     * @param  list<UploadedFile>  $evidences
     * @param  array{ip?: string|null, user_agent?: string|null}  $context
     * @return array<string, mixed>
     */
    public static function closeBalance(User $actor, string $lotUuid, ?string $quantityKg, string $justification, array $context = [], array $evidences = []): array
    {
        $stored = [];

        try {
            return DB::transaction(fn () => self::closeBalanceLocked($actor, $lotUuid, $quantityKg, $justification, $context, $evidences, $stored));
        } catch (Throwable $exception) {
            foreach ($stored as $file) {
                Storage::disk($file->storage_provider)->delete($file->storage_path);
            }

            throw $exception;
        }
    }

    /**
     * @param  list<UploadedFile>  $evidences
     * @param  array{ip?: string|null, user_agent?: string|null}  $context
     * @param  list<File>  $stored
     * @return array<string, mixed>
     */
    private static function closeBalanceLocked(User $actor, string $lotUuid, ?string $quantityKg, string $justification, array $context, array $evidences, array &$stored): array
    {
        $organizationId = (int) $actor->tenant_organization_id;
        $lotId = TreatmentPendingQuery::idsByUuid($organizationId, [$lotUuid])[$lotUuid] ?? null;
        abort_if($lotId === null, 404, self::LINE_NOT_FOUND_MESSAGE);

        TreatmentBalance::lockForLots([$lotId], shareDistributions: true);
        // B1: revalida la pertenencia después del bloqueo.
        abort_if(TreatmentPendingQuery::context($organizationId, [$lotId]) === [], 404, self::LINE_NOT_FOUND_MESSAGE);
        $balance = TreatmentBalance::forLots([$lotId])[$lotId];

        if ($balance['kind'] === ReceivedLot::KIND_PER_WASTE && $balance['distributed_kg'] === null) {
            throw CodedUnprocessable::because(self::DISTRIBUTION_REQUIRED, 'lot_uuid', 'Para cerrar el saldo de un residuo por residuo, su distribución de pesos debe estar confirmada.');
        }

        if (bccomp($balance['balance_kg'], '0', 3) !== 1) {
            throw CodedUnprocessable::because(self::NO_BALANCE, 'lot_uuid', 'El residuo ya no tiene saldo por tratar.');
        }

        if (bccomp($balance['in_progress_kg'], '0', 3) === 1) {
            throw CodedUnprocessable::because(self::LINE_IN_PROGRESS, 'lot_uuid', 'El residuo tiene cantidad en un tratamiento sin finalizar. Finalícelo o anúlelo antes de cerrar el saldo.');
        }

        if (bccomp($balance['treated_kg'], '0', 3) !== 1) {
            throw CodedUnprocessable::because(self::NO_TREATMENT_YET, 'lot_uuid', 'Para cerrar el saldo, el residuo debe tener al menos un tratamiento finalizado.');
        }

        $quantity = $quantityKg === null ? $balance['balance_kg'] : TreatmentBalance::kg($quantityKg);
        // Clarification 20: el cierre no cuenta contra el tope del grupo; solo el saldo del lote.
        $limit = $balance['balance_kg'];

        if (bccomp($quantity, '0', 3) !== 1 || bccomp($quantity, $limit, 3) === 1) {
            throw CodedUnprocessable::because(
                self::QUANTITY_EXCEEDS_BALANCE, 'quantity_kg',
                'La cantidad a cerrar debe ser mayor que 0 y no superar el saldo disponible del residuo ('.$limit.' kg).',
                ['lot_uuid' => $lotUuid, 'available_kg' => $limit],
            );
        }

        $exceedsFreeLimit = $balance['kind'] === ReceivedLot::KIND_GROUPED
            && bccomp(bcadd($balance['closed_kg'], $quantity, 3), bcdiv(bcmul($balance['cap_kg'], self::GROUPED_CLOSURE_FREE_PERCENT, 6), '100', 3), 3) === 1;

        if ($exceedsFreeLimit && ! $actor->hasRole('ADMINISTRADOR')) {
            throw CodedUnprocessable::because(self::CLOSURE_REQUIRES_ADMIN, 'quantity_kg', 'Cerrar más del '.self::GROUPED_CLOSURE_FREE_PERCENT.' % del tope de un residuo agrupado lo hace solo el Administrador del gestor, con evidencia.', [
                'free_limit_kg' => bcdiv(bcmul($balance['cap_kg'], self::GROUPED_CLOSURE_FREE_PERCENT, 6), '100', 3),
                'closed_kg' => $balance['closed_kg'],
            ]);
        }

        if ($exceedsFreeLimit && $evidences === []) {
            throw CodedUnprocessable::because(self::EVIDENCE_REQUIRED, 'evidences', 'Cerrar más del '.self::GROUPED_CLOSURE_FREE_PERCENT.' % del tope de un residuo agrupado exige al menos una evidencia adjunta.');
        }

        $closure = WasteTreatmentBalanceClosure::query()->create([
            'received_lot_id' => $lotId,
            'organization_id' => $organizationId,
            'quantity_kg' => $quantity,
            'justification' => trim($justification),
            'closed_by' => $actor->id,
        ]);

        $fileIds = [];

        foreach ($evidences as $upload) {
            $file = StoredFileWriter::store($upload, self::CLOSURE_FILE_ENTITY_TYPE, $closure->id, self::CLOSURE_EVIDENCE_CATEGORY, $organizationId, $actor);
            $stored[] = $file;
            $fileIds[] = $file->id;
            DB::table('waste_treatment_balance_closure_files')->insert([
                'waste_treatment_balance_closure_id' => $closure->id, 'file_id' => $file->id, 'uploaded_by' => $actor->id, 'created_at' => now(),
            ]);
        }

        SecurityEventLogger::log($context, 'TREATMENT_BALANCE_CLOSED', 'SUCCESS', 'Saldo de residuo cerrado con justificación.', $actor, [
            'received_lot_id' => $lotId,
            'quantity_kg' => $quantity,
            'exceeds_free_limit' => $exceedsFreeLimit,
            'evidence_file_ids' => $fileIds,
            'acting_organization_id' => $organizationId,
        ]);

        return TreatmentBalance::forLots([$lotId])[$lotId];
    }

    /** RN-TRT-017: habilitaciones activas y vigentes hoy (tratamiento activo). */
    public static function enabledBranchTreatments(): Builder
    {
        $today = Carbon::now(PdfDocumentRenderer::DISPLAY_TIMEZONE)->toDateString();

        return BranchTreatment::query()
            ->where('branch_treatments.is_active', true)
            ->where('branch_treatments.operational_status', 'ACTIVE')
            ->where(fn ($query) => $query->whereNull('branch_treatments.valid_from')->orWhereDate('branch_treatments.valid_from', '<=', $today))
            ->where(fn ($query) => $query->whereNull('branch_treatments.valid_until')->orWhereDate('branch_treatments.valid_until', '>=', $today))
            ->whereHas('treatment', fn ($query) => $query->where('is_active', true))
            // B2: la sede, activa y sin borrar.
            ->whereHas('branch', fn ($query) => $query->where('is_active', true));
    }

    /**
     * RN-TRT-017, decisión 2 (2026-11-27): la sede elegida es del gestor y
     * tiene el tratamiento habilitado y vigente; no tiene que ser la sede de
     * la recepción.
     */
    private static function enabledBranchTreatment(int $organizationId, int $branchId, int $treatmentId): BranchTreatment
    {
        $branchTreatment = self::enabledBranchTreatments()
            ->where('branch_treatments.organization_id', $organizationId)
            ->where('branch_treatments.branch_id', $branchId)
            ->where('branch_treatments.treatment_id', $treatmentId)
            ->orderBy('branch_treatments.id')
            ->first();

        if ($branchTreatment === null) {
            throw CodedUnprocessable::because(self::TREATMENT_NOT_ENABLED, 'treatment_id', 'La sede no tiene ese tratamiento habilitado y vigente.');
        }

        return $branchTreatment;
    }

    /**
     * Los lotes son del gestor, de un descargue cerrado, su grupo admite más
     * y son del mismo tratamiento (FR-003, FR-004, decisión 2).
     *
     * @param  list<int>  $lotIds
     * @return array<int, object>
     */
    private static function assertAddable(int $organizationId, array $lotIds, BranchTreatment $branchTreatment, ?int $excludeExecutionId): array
    {
        $lots = TreatmentPendingQuery::context($organizationId, $lotIds);
        $balances = TreatmentBalance::forLots(array_keys($lots), $excludeExecutionId);
        $notPending = array_values(array_filter($lotIds, fn (int $id) => ! isset($lots[$id])
            || bccomp($balances[$id]['available_kg'], '0', 3) !== 1
            || bccomp($balances[$id]['balance_kg'], '0', 3) !== 1));

        if ($notPending !== []) {
            throw CodedUnprocessable::because(self::LINE_NOT_PENDING, 'lot_uuids', 'Algún residuo ya no está pendiente de tratar.', [
                'lot_uuids' => array_values(array_filter(array_map(fn (int $id) => $lots[$id]->lot_uuid ?? null, $notPending))),
            ]);
        }

        // Decisión 2 (2026-11-27): basta el mismo tratamiento; la sede es la
        // del tratamiento (elegida), no la de la recepción de cada residuo.
        $different = array_values(array_filter($lotIds, fn (int $id) => (int) $lots[$id]->treatment_id !== $branchTreatment->treatment_id));

        if ($different !== []) {
            throw CodedUnprocessable::because(self::DIFFERENT_TREATMENT_OR_BRANCH, 'lot_uuids', 'Todos los residuos deben ser del mismo tratamiento.', [
                'lot_uuids' => array_map(fn (int $id) => $lots[$id]->lot_uuid, $different),
            ]);
        }

        return $lots;
    }

    /**
     * RN-TRT-016: residuos distintos solo se mezclan si la sede lo permite.
     * Spec 028 (FR-006): un agrupado cuenta como un solo residuo (su propia
     * clave); Por residuo, el residuo del catálogo.
     *
     * @param  array<int, object>  $lots
     */
    private static function assertMixing(BranchTreatment $branchTreatment, array $lots): void
    {
        $keys = array_map(fn (object $lot) => $lot->kind === ReceivedLot::KIND_GROUPED ? 'G:'.$lot->lot_id : 'W:'.$lot->waste_id, $lots);

        if (count(array_unique($keys)) > 1 && ! $branchTreatment->allows_mixed_waste) {
            throw CodedUnprocessable::because(self::MIXING_NOT_ALLOWED, 'lot_uuids', 'La sede no permite mezclar residuos distintos en este tratamiento.');
        }
    }

    /**
     * FR-005 (control duro por grupo): las cantidades de este tratamiento en
     * los lotes de cada grupo, más lo tratado, cerrado y en curso en otros,
     * no superan el tope del grupo. 422 `QUANTITY_EXCEEDS_BALANCE` con el
     * primer lote del grupo que se pasa y lo disponible.
     */
    private static function assertWithinGroupCaps(WasteTreatmentExecution $execution): void
    {
        $inputs = $execution->inputs()->orderBy('id')->get();
        $balances = TreatmentBalance::forLots($inputs->pluck('received_lot_id')->map(fn ($id) => (int) $id)->all(), $execution->id);
        $used = [];

        foreach ($inputs->values() as $index => $input) {
            $balance = $balances[(int) $input->received_lot_id];
            $groupId = $balance['group_id'];
            $used[$groupId] = bcadd($used[$groupId] ?? '0', TreatmentBalance::kg($input->quantity_kg), 3);

            if (bccomp($used[$groupId], $balance['available_kg'], 3) === 1) {
                $lotUuid = (string) ReceivedLot::query()->whereKey($input->received_lot_id)->value('uuid');
                $available = bcsub($balance['available_kg'], bcsub($used[$groupId], TreatmentBalance::kg($input->quantity_kg), 3), 3);

                throw CodedUnprocessable::because(
                    self::QUANTITY_EXCEEDS_BALANCE, "inputs.{$index}.quantity_kg",
                    'La cantidad supera el saldo disponible del residuo ('.$available.' kg).',
                    ['lot_uuid' => $lotUuid, 'available_kg' => $available, 'balance_kg' => $available],
                );
            }
        }
    }

    /**
     * Cantidades iniciales de lotes que entran a un tratamiento, repartiendo
     * lo que admite cada grupo en orden.
     *
     * @param  list<int>  $lotIds
     * @return array<int, string>
     */
    private static function defaultQuantities(array $lotIds, ?int $executionId): array
    {
        $balances = TreatmentBalance::forLots($lotIds, $executionId);
        // Lo que el propio tratamiento ya tiene en esos grupos (otros lotes).
        $used = $executionId === null ? [] : DB::table('waste_treatment_execution_inputs as i')
            ->join('received_lots as l', 'l.id', '=', 'i.received_lot_id')
            ->where('i.waste_treatment_execution_id', $executionId)
            ->whereNotIn('i.received_lot_id', $lotIds)
            ->groupBy('l.unload_reception_group_id')
            ->selectRaw('l.unload_reception_group_id as group_id, SUM(i.quantity_kg) as kg')
            ->get()
            ->mapWithKeys(fn (object $row) => [(int) $row->group_id => TreatmentBalance::kg($row->kg)])
            ->all();
        $quantities = [];

        foreach ($lotIds as $lotId) {
            $balance = $balances[$lotId];
            $groupId = $balance['group_id'];
            $left = bcsub($balance['available_kg'], $used[$groupId] ?? '0', 3);
            $quantity = TreatmentBalance::defaultQuantity($balance, bccomp($left, '0', 3) === -1 ? '0.000' : $left);
            $used[$groupId] = bcadd($used[$groupId] ?? '0', $quantity, 3);
            $quantities[$lotId] = $quantity;
        }

        return $quantities;
    }

    /** @param  array<int, object>  $lines  lotes con `weighed_at` */
    private static function assertStartDate(string $startedOn, array $lines): void
    {
        $today = Carbon::now(PdfDocumentRenderer::DISPLAY_TIMEZONE)->toDateString();
        $firstReceived = collect($lines)->map(fn (object $line) => self::receivedOn($line))->filter()->min();

        if ($startedOn > $today) {
            throw CodedUnprocessable::because(self::INVALID_DATES, 'started_on', 'La fecha de inicio no puede ser futura.');
        }

        if ($firstReceived !== null && $startedOn < $firstReceived) {
            throw CodedUnprocessable::because(self::INVALID_DATES, 'started_on', 'La fecha de inicio no puede ser anterior a la recepción en planta ('.Carbon::createFromFormat('Y-m-d', $firstReceived)->format('d/m/Y').').');
        }
    }

    /** @param  array<int, object>  $lines */
    private static function assertFinishDate(string $finishedOn, string $startedOn, array $lines): void
    {
        $today = Carbon::now(PdfDocumentRenderer::DISPLAY_TIMEZONE)->toDateString();
        $lastReceived = collect($lines)->map(fn (object $line) => self::receivedOn($line))->filter()->max();

        $message = match (true) {
            $finishedOn > $today => 'La fecha de fin no puede ser futura.',
            $finishedOn < $startedOn => 'La fecha de fin no puede ser anterior a la de inicio.',
            $lastReceived !== null && $finishedOn < $lastReceived => 'La fecha de fin no puede ser anterior a la recepción en planta de sus residuos ('.Carbon::createFromFormat('Y-m-d', $lastReceived)->format('d/m/Y').').',
            default => null,
        };

        if ($message !== null) {
            throw CodedUnprocessable::because(self::INVALID_DATES, 'finished_on', $message);
        }
    }

    /**
     * B1: lotes por uuid del gestor; alguno ajeno, inexistente o mal formado
     * → `LINE_NOT_PENDING` antes de bloquear nada.
     *
     * @param  list<string>  $uuids
     * @return list<int>
     */
    private static function ownedLotIds(int $organizationId, array $uuids): array
    {
        return array_values(self::lotIdsByUuid($organizationId, $uuids, strict: true));
    }

    /**
     * @param  list<string>  $uuids
     * @return array<string, int>
     */
    private static function lotIdsByUuid(int $organizationId, array $uuids, bool $strict = false): array
    {
        $uuids = array_values(array_unique(array_map('strval', $uuids)));
        $owned = TreatmentPendingQuery::idsByUuid($organizationId, $uuids);
        $foreign = array_values(array_diff($uuids, array_keys($owned)));

        if ($strict && $foreign !== []) {
            throw CodedUnprocessable::because(self::LINE_NOT_PENDING, 'lot_uuids', 'Algún residuo ya no está pendiente de tratar.', ['lot_uuids' => $foreign]);
        }

        return array_intersect_key($owned, array_flip($uuids));
    }

    /**
     * M1: hasta 20 evidencias y 100 MB por tratamiento, contando las quitadas,
     * y 500 subidas por organización y día.
     */
    private static function assertEvidenceLimits(WasteTreatmentExecution $execution, int $incomingBytes): void
    {
        $files = File::query()->withTrashed()
            ->where('entity_type', WasteTreatmentExecution::FILE_ENTITY_TYPE)
            ->where('entity_id', $execution->id);

        if ((clone $files)->count() >= self::MAX_EVIDENCES || (int) (clone $files)->sum('file_size_bytes') + $incomingBytes > self::MAX_EVIDENCE_BYTES) {
            throw CodedUnprocessable::because(self::EVIDENCE_LIMIT, 'file', 'El tratamiento alcanzó el máximo de '.self::MAX_EVIDENCES.' evidencias o 100 MB (cuentan también las quitadas).');
        }

        $todayStart = Carbon::now(PdfDocumentRenderer::DISPLAY_TIMEZONE)->startOfDay()->utc();
        $today = File::query()->withTrashed()
            ->where('entity_type', WasteTreatmentExecution::FILE_ENTITY_TYPE)
            ->where('tenant_organization_id', $execution->organization_id)
            ->where('created_at', '>=', $todayStart)
            ->count();

        if ($today >= self::DAILY_EVIDENCE_QUOTA) {
            throw CodedUnprocessable::because(self::EVIDENCE_DAILY_QUOTA, 'file', 'Su organización alcanzó el máximo de '.self::DAILY_EVIDENCE_QUOTA.' evidencias por día. Intente mañana.');
        }
    }

    /**
     * Clarification 14 (M2): al finalizar, la habilitación sigue activa (sin
     * borrar, activa, operativa, con la sede activa) y su vigencia cubre todo
     * el periodo `[started_on, finished_on]`.
     */
    private static function assertValidOnDates(WasteTreatmentExecution $execution, string $startedOn, string $finishedOn): void
    {
        $branchTreatment = BranchTreatment::query()->withTrashed()->with(['branch' => fn ($query) => $query->withTrashed()])->find($execution->branch_treatment_id);
        $format = fn (?Carbon $date) => $date?->format('d/m/Y');

        $active = $branchTreatment !== null && ! $branchTreatment->trashed() && $branchTreatment->is_active
            && $branchTreatment->operational_status === 'ACTIVE'
            && $branchTreatment->branch !== null && ! $branchTreatment->branch->trashed() && $branchTreatment->branch->is_active;

        if (! $active) {
            throw CodedUnprocessable::because(self::TREATMENT_NOT_VALID_ON_DATES, 'finished_on', 'La habilitación del tratamiento en la sede ya no está activa; no se puede finalizar.');
        }

        $from = $branchTreatment->valid_from?->toDateString();
        $until = $branchTreatment->valid_until?->toDateString();

        if (($from !== null && $startedOn < $from) || ($until !== null && $finishedOn > $until)) {
            $range = match (true) {
                $from !== null && $until !== null => "del {$format($branchTreatment->valid_from)} al {$format($branchTreatment->valid_until)}",
                $from !== null => "desde el {$format($branchTreatment->valid_from)}",
                default => "hasta el {$format($branchTreatment->valid_until)}",
            };

            throw CodedUnprocessable::because(
                self::TREATMENT_NOT_VALID_ON_DATES, 'finished_on',
                "El periodo del tratamiento debe estar dentro de la vigencia de la habilitación en la sede ({$range}).",
            );
        }
    }

    public static function receivedOn(object $line): ?string
    {
        return $line->weighed_at === null ? null : Carbon::parse($line->weighed_at)->setTimezone(PdfDocumentRenderer::DISPLAY_TIMEZONE)->toDateString();
    }

    /**
     * Spec 027: lote => kg de las entradas del tratamiento.
     *
     * @return array<int, string>
     */
    private static function inputQuantities(WasteTreatmentExecution $execution): array
    {
        return WasteTreatmentExecutionInput::query()->where('waste_treatment_execution_id', $execution->id)->pluck('quantity_kg', 'received_lot_id')
            ->mapWithKeys(fn ($kg, $lotId) => [(int) $lotId => TreatmentBalance::kg($kg)])->all();
    }

    /** Bloquea y verifica estado y versión. */
    private static function lock(WasteTreatmentExecution $execution, int $expectedVersion): WasteTreatmentExecution
    {
        $locked = self::lockEditable($execution);

        if ($expectedVersion !== $locked->version) {
            throw CodedConflict::because(self::EXECUTION_CHANGED, 'expected_version', 'El tratamiento cambió mientras lo editaba. Recárguelo e intente de nuevo.');
        }

        return $locked;
    }

    private static function lockEditable(WasteTreatmentExecution $execution): WasteTreatmentExecution
    {
        $locked = WasteTreatmentExecution::query()->whereKey($execution->id)->lockForUpdate()->firstOrFail();

        if (! $locked->isEditable()) {
            throw self::notEditable();
        }

        return $locked;
    }

    public static function notEditable(): CodedUnprocessable
    {
        return CodedUnprocessable::because(self::NOT_EDITABLE, 'treatment_execution', 'El tratamiento está finalizado o anulado y no admite cambios.');
    }
}
