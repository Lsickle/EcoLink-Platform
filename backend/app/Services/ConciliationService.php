<?php

namespace App\Services;

use App\Exceptions\CodedConflict;
use App\Exceptions\CodedUnprocessable;
use App\Jobs\PrepareWeightDistribution;
use App\Models\Conciliation;
use App\Models\ConciliationProposal;
use App\Models\ConciliationStatus;
use App\Models\Organization;
use App\Models\UnloadReception;
use App\Models\UnloadReceptionGroup;
use App\Models\User;
use App\Notifications\ConciliationAgreedNotification;
use App\Notifications\ConciliationAwaitingResponseNotification;
use App\Policies\ConciliationPolicy;
use App\Services\Notifications\InboxNotifier;
use App\Services\Quantities\WasteQuantityLedger;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Spec 019 (US1, T013; research R3, R5 a R8 y R12; CU-073): abrir, aceptar y
 * contraproponer una conciliación de pesos.
 *
 * Todo ocurre en una transacción con la fila bloqueada (`lockForUpdate`):
 *   - abrir bloquea el grupo; el UNIQUE `unload_reception_group_id` es la
 *     última defensa y su violación sale como 409 `CONCILIATION_EXISTS`;
 *   - aceptar y contraproponer bloquean la conciliación y revisan, en este
 *     orden (decisión del lead sobre FR-019): (a) acordada o `proposal_uuid`
 *     que no es la PENDING actual → 409 `CONCILIATION_CHANGED`; (b) la
 *     organización del actor no es la del turno → 403. Quién puede intentar
 *     la acción lo decide antes `ConciliationPolicy::respond()`.
 *
 * Las evidencias se guardan con `StoredFileWriter` dentro de la misma
 * transacción. Como el binario no es transaccional, si la transacción se
 * revierte se borran los binarios ya escritos (R7: sin huérfanos).
 *
 * Los correos (R8) se encolan después del commit y un fallo al encolarlos se
 * reporta sin revertir la acción (FR-025). El motivo nunca va en la
 * auditoría ni en el correo (R12, FR-024).
 */
class ConciliationService
{
    public const WARNING_ABOVE_LOADED = 'ABOVE_LOADED';

    public const NOT_REQUIRING_CONCILIATION = 'NOT_REQUIRING_CONCILIATION';

    public const RECEPTION_NOT_CLOSED = 'RECEPTION_NOT_CLOSED';

    public const CONCILIATION_EXISTS = 'CONCILIATION_EXISTS';

    public const CONCILIATION_CHANGED = 'CONCILIATION_CHANGED';

    public const SAME_AS_REJECTED = 'SAME_AS_REJECTED';

    public const EVIDENCE_REQUIRED = 'EVIDENCE_REQUIRED';

    private const GROUP_UNIQUE_CONSTRAINT = 'conciliations_unload_reception_group_id_unique';

    private const NOT_IN_TURN_MESSAGE = 'Le toca responder a la otra organización.';

    /**
     * FR-005 (R3, R5, R6): abre una conciliación BILATERAL con la propuesta
     * #1 PENDING y el turno en la otra parte. El modo lo calcula el servicio
     * (R3).
     *
     * FR-011 (US3, T027; R2, R7): en SINGLE_PARTY registra en un paso. En la
     * misma transacción inserta OPEN con el turno en la organización del actor
     * (la transportadora), la propuesta #1 PENDING y sus evidencias (de 1 a
     * 5; sin archivo, 422 `EVIDENCE_REQUIRED` antes de escribir nada), marca
     * la propuesta ACCEPTED por el mismo actor y transiciona OPEN → AGREED por
     * el motor. El trigger de inmutabilidad solo congela con
     * `OLD.agreed_at IS NOT NULL`, así que esa última escritura pasa. Sin
     * correo (R8): no hay otra parte.
     *
     * @param  list<UploadedFile>  $evidence
     * @param  array{ip?: string|null, user_agent?: string|null}  $context
     * @return array{conciliation: Conciliation, warnings: list<string>}
     */
    public static function open(UnloadReceptionGroup $group, User $actor, string $quantityKg, string $reason, array $evidence, array $context): array
    {
        $storedFiles = [];

        try {
            [$conciliation, $proposal, $lockedGroup] = DB::transaction(function () use ($group, $actor, $quantityKg, $reason, $evidence, $context, &$storedFiles) {
                $lockedGroup = UnloadReceptionGroup::query()->whereKey($group->id)->lockForUpdate()->firstOrFail();
                $reception = UnloadReception::query()->findOrFail($lockedGroup->unload_reception_id);

                self::assertOpenable($lockedGroup, $reception);

                $mode = ConciliationPolicy::modeFor($reception);

                if ($mode === Conciliation::MODE_SINGLE_PARTY) {
                    return [...self::registerSingleParty($lockedGroup, $reception, $actor, $quantityKg, $reason, $evidence, $context, $storedFiles), $lockedGroup];
                }

                $conciliation = self::insertOpen($lockedGroup, $reception, $actor, $mode, self::otherParty($reception, $actor));
                $proposal = self::insertProposal($conciliation, $actor, 1, $quantityKg, $reason);
                $fileIds = self::storeEvidence($proposal, $actor, $evidence, $storedFiles);

                self::audit($context, 'CONCILIATION_OPENED', "Conciliación {$conciliation->reference_number} abierta con una propuesta.", $actor, $conciliation, $proposal, $fileIds);

                return [$conciliation, $proposal, $lockedGroup];
            });
        } catch (UniqueConstraintViolationException $exception) {
            self::deleteStoredFiles($storedFiles);

            if (! str_contains($exception->getMessage(), self::GROUP_UNIQUE_CONSTRAINT)) {
                throw $exception;
            }

            throw self::exists((string) Conciliation::query()->where('unload_reception_group_id', $group->id)->value('uuid'));
        } catch (Throwable $exception) {
            self::deleteStoredFiles($storedFiles);

            throw $exception;
        }

        if (! $conciliation->isSingleParty()) {
            self::notifyAwaiting($conciliation, $proposal);
        }

        return ['conciliation' => $conciliation, 'warnings' => self::warnings($lockedGroup, $conciliation, $proposal->quantity_kg)];
    }

    /**
     * FR-011 (T027; R2, R7, R12): la vía de una sola parte, dentro de la
     * transacción de `open()` y con el grupo ya bloqueado. Quién registra
     * (solo la transportadora) lo decide antes
     * `ConciliationPolicy::registerSingleParty()`.
     *
     * @param  list<UploadedFile>  $evidence
     * @param  array{ip?: string|null, user_agent?: string|null}  $context
     * @param  list<array{disk: string, path: string}>  $storedFiles
     * @return array{0: Conciliation, 1: ConciliationProposal}
     */
    private static function registerSingleParty(UnloadReceptionGroup $group, UnloadReception $reception, User $actor, string $quantityKg, string $reason, array $evidence, array $context, array &$storedFiles): array
    {
        if ($evidence === []) {
            throw CodedUnprocessable::because(self::EVIDENCE_REQUIRED, 'evidence', 'En la conciliación de una sola parte la evidencia es obligatoria: adjunte al menos un archivo.');
        }

        $conciliation = self::insertOpen($group, $reception, $actor, Conciliation::MODE_SINGLE_PARTY, $actor->tenant_organization_id);
        $proposal = self::insertProposal($conciliation, $actor, 1, $quantityKg, $reason);
        $fileIds = self::storeEvidence($proposal, $actor, $evidence, $storedFiles);
        $now = now();

        $proposal->forceFill([
            'status' => ConciliationProposal::STATUS_ACCEPTED,
            'responded_by_user_id' => $actor->id,
            'responded_by_organization_id' => $actor->tenant_organization_id,
            'responded_at' => $now,
        ])->save();

        $agreed = ConciliationWorkflowService::transition($conciliation, $actor, ConciliationStatus::AGREED, [
            'agreed_quantity_kg' => $proposal->quantity_kg,
            'agreed_at' => $now,
            'agreed_by_user_id' => $actor->id,
            'agreed_by_organization_id' => $actor->tenant_organization_id,
            'awaiting_organization_id' => null,
            'version' => $conciliation->version + 1,
        ]);

        // Spec 028 (FR-021, Clarification 15): la conciliada del agrupado.
        WasteQuantityLedger::onConciliationAgreed($group, $actor);
        self::audit($context, 'CONCILIATION_SINGLE_PARTY_AGREED', "Conciliación {$agreed->reference_number} registrada por una sola parte.", $actor, $agreed, $proposal, $fileIds);
        // Spec 020 (T025, FR-024): la distribución se prepara después del commit.
        PrepareWeightDistribution::dispatchAfterCommit($agreed->unload_reception_id, $actor->id);

        return [$agreed, $proposal];
    }

    /**
     * FR-006, FR-008: acepta la PENDING; el motor transiciona OPEN → AGREED
     * con `agreed_*` y el turno en NULL en una sola escritura (R2).
     *
     * @param  array{ip?: string|null, user_agent?: string|null}  $context
     */
    public static function accept(Conciliation $conciliation, User $actor, string $proposalUuid, array $context): Conciliation
    {
        [$agreed, $accepted] = DB::transaction(function () use ($conciliation, $actor, $proposalUuid, $context) {
            [$locked, $pending] = self::lockForResponse($conciliation, $actor, $proposalUuid);
            $now = now();

            $pending->forceFill([
                'status' => ConciliationProposal::STATUS_ACCEPTED,
                'responded_by_user_id' => $actor->id,
                'responded_by_organization_id' => $actor->tenant_organization_id,
                'responded_at' => $now,
            ])->save();

            $agreed = ConciliationWorkflowService::transition($locked, $actor, ConciliationStatus::AGREED, [
                'agreed_quantity_kg' => $pending->quantity_kg,
                'agreed_at' => $now,
                'agreed_by_user_id' => $actor->id,
                'agreed_by_organization_id' => $actor->tenant_organization_id,
                'awaiting_organization_id' => null,
                'version' => $locked->version + 1,
            ]);

            // Spec 028 (FR-021, Clarification 15): la conciliada del agrupado.
            WasteQuantityLedger::onConciliationAgreed(UnloadReceptionGroup::query()->findOrFail($agreed->unload_reception_group_id), $actor);
            self::audit($context, 'CONCILIATION_AGREED', "Conciliación {$agreed->reference_number} acordada.", $actor, $agreed, $pending, []);
            // Spec 020 (T025, FR-024): la distribución se prepara después del commit.
            PrepareWeightDistribution::dispatchAfterCommit($agreed->unload_reception_id, $actor->id);

            return [$agreed, $pending];
        });

        self::notifyAgreed($agreed, $accepted);

        return $agreed;
    }

    /**
     * FR-007: rechaza la PENDING y crea la contrapropuesta (cantidad distinta
     * de la rechazada); el turno pasa a la otra parte. No es una transición
     * del motor: el estado sigue OPEN (R2).
     *
     * @param  list<UploadedFile>  $evidence
     * @param  array{ip?: string|null, user_agent?: string|null}  $context
     * @return array{conciliation: Conciliation, warnings: list<string>}
     */
    public static function counter(Conciliation $conciliation, User $actor, string $proposalUuid, string $quantityKg, string $reason, array $evidence, array $context): array
    {
        $storedFiles = [];

        try {
            [$updated, $proposal] = DB::transaction(function () use ($conciliation, $actor, $proposalUuid, $quantityKg, $reason, $evidence, $context, &$storedFiles) {
                [$locked, $pending] = self::lockForResponse($conciliation, $actor, $proposalUuid);

                if (self::kg($quantityKg) === self::kg($pending->quantity_kg)) {
                    throw CodedUnprocessable::because(self::SAME_AS_REJECTED, 'quantity_kg', 'La contrapropuesta debe tener una cantidad distinta de la que rechaza.');
                }

                $pending->forceFill([
                    'status' => ConciliationProposal::STATUS_REJECTED,
                    'responded_by_user_id' => $actor->id,
                    'responded_by_organization_id' => $actor->tenant_organization_id,
                    'responded_at' => now(),
                ])->save();

                $proposal = self::insertProposal($locked, $actor, $pending->sequence + 1, $quantityKg, $reason);

                $locked->forceFill([
                    'awaiting_organization_id' => $actor->tenant_organization_id === $locked->carrier_organization_id
                        ? $locked->receiving_organization_id
                        : $locked->carrier_organization_id,
                    'version' => $locked->version + 1,
                ])->save();

                $fileIds = self::storeEvidence($proposal, $actor, $evidence, $storedFiles);

                self::audit($context, 'CONCILIATION_COUNTERED', "Contrapropuesta en la conciliación {$locked->reference_number}.", $actor, $locked, $proposal, $fileIds);

                return [$locked, $proposal];
            });
        } catch (Throwable $exception) {
            self::deleteStoredFiles($storedFiles);

            throw $exception;
        }

        self::notifyAwaiting($updated, $proposal);
        $group = UnloadReceptionGroup::query()->findOrFail($updated->unload_reception_group_id);

        return ['conciliation' => $updated, 'warnings' => self::warnings($group, $updated, $proposal->quantity_kg)];
    }

    private static function assertOpenable(UnloadReceptionGroup $group, UnloadReception $reception): void
    {
        if ($reception->status !== UnloadReception::STATUS_CLOSED) {
            throw CodedUnprocessable::because(self::RECEPTION_NOT_CLOSED, 'unload_reception_group_id', 'El descargue todavía no está cerrado.');
        }

        if (! $group->requires_conciliation) {
            throw CodedUnprocessable::because(self::NOT_REQUIRING_CONCILIATION, 'unload_reception_group_id', 'El grupo está dentro de la tolerancia y no requiere conciliación.');
        }

        $existing = Conciliation::query()->where('unload_reception_group_id', $group->id)->value('uuid');

        if ($existing !== null) {
            throw self::exists($existing);
        }
    }

    private static function exists(string $uuid): CodedConflict
    {
        return CodedConflict::because(self::CONCILIATION_EXISTS, 'unload_reception_group_id', 'Este grupo ya tiene una conciliación.', ['conciliation_uuid' => $uuid]);
    }

    /**
     * R5 (FR-019): bloquea la conciliación y su PENDING. Primero el 409
     * (estado o propuesta cambiados), después el 403 del turno.
     *
     * @return array{0: Conciliation, 1: ConciliationProposal}
     */
    private static function lockForResponse(Conciliation $conciliation, User $actor, string $proposalUuid): array
    {
        $locked = Conciliation::query()->whereKey($conciliation->id)->lockForUpdate()->firstOrFail();
        $pending = ConciliationProposal::query()
            ->where('conciliation_id', $locked->id)
            ->where('status', ConciliationProposal::STATUS_PENDING)
            ->lockForUpdate()
            ->first();

        if ($locked->isAgreed() || $pending === null || $pending->uuid !== $proposalUuid) {
            throw CodedConflict::because(
                self::CONCILIATION_CHANGED, 'proposal_uuid',
                'La conciliación cambió mientras la revisaba. Recárguela e intente de nuevo.',
            );
        }

        abort_unless($actor->tenant_organization_id === $locked->awaiting_organization_id, 403, self::NOT_IN_TURN_MESSAGE);

        return [$locked, $pending];
    }

    private static function insertOpen(UnloadReceptionGroup $group, UnloadReception $reception, User $actor, string $mode, int $awaitingOrganizationId): Conciliation
    {
        $carrierId = $reception->tenant_organization_id;
        $conciliation = new Conciliation([
            'tenant_organization_id' => $carrierId,
            'reference_number' => self::referenceNumber($carrierId),
            'unload_reception_group_id' => $group->id,
            'unload_reception_id' => $reception->id,
            'transport_route_id' => $reception->transport_route_id,
            'manifest_unload_id' => $reception->manifest_unload_id,
            'carrier_organization_id' => $carrierId,
            'receiving_organization_id' => $reception->receiving_organization_id,
            'mode' => $mode,
            'opened_by_user_id' => $actor->id,
            'opened_by_organization_id' => $actor->tenant_organization_id,
            // FR-013: copia fija del comparativo.
            'loaded_weight_kg' => $group->loaded_weight_kg,
            'declared_unload_kg' => $group->declared_unload_kg,
            'received_weight_kg' => $group->received_weight_kg,
            'discrepancy_kg' => $group->discrepancy_kg,
            'discrepancy_percentage' => $group->discrepancy_percentage,
            'tolerance_percent' => $group->tolerance_percent,
        ]);
        $conciliation->forceFill([
            'conciliation_status_id' => ConciliationStatus::idFor(ConciliationStatus::OPEN),
            'awaiting_organization_id' => $awaitingOrganizationId,
            'version' => 1,
        ])->save();

        return $conciliation;
    }

    private static function insertProposal(Conciliation $conciliation, User $actor, int $sequence, string $quantityKg, string $reason): ConciliationProposal
    {
        return ConciliationProposal::query()->create([
            'conciliation_id' => $conciliation->id,
            'sequence' => $sequence,
            'proposed_by_user_id' => $actor->id,
            'proposed_by_organization_id' => $actor->tenant_organization_id,
            'quantity_kg' => self::kg($quantityKg),
            'reason' => trim($reason),
        ]);
    }

    /**
     * R7: evidencias de la propuesta, con la organización de quien sube.
     * `$storedFiles` acumula disco y ruta para limpiarlos si la transacción
     * se revierte.
     *
     * @param  list<UploadedFile>  $evidence
     * @param  list<array{disk: string, path: string}>  $storedFiles
     * @return list<int>
     */
    private static function storeEvidence(ConciliationProposal $proposal, User $actor, array $evidence, array &$storedFiles): array
    {
        $ids = [];

        foreach ($evidence as $uploadedFile) {
            $file = StoredFileWriter::store(
                $uploadedFile,
                ConciliationProposal::FILE_ENTITY_TYPE,
                $proposal->id,
                ConciliationProposal::EVIDENCE_CATEGORY,
                $actor->tenant_organization_id,
                $actor,
            );
            $storedFiles[] = ['disk' => $file->storage_provider, 'path' => $file->storage_path];
            $ids[] = $file->id;
        }

        return $ids;
    }

    /** @param  list<array{disk: string, path: string}>  $storedFiles */
    private static function deleteStoredFiles(array $storedFiles): void
    {
        foreach ($storedFiles as $stored) {
            try {
                Storage::disk($stored['disk'])->delete($stored['path']);
            } catch (Throwable $exception) {
                report($exception);
            }
        }
    }

    /** R6: `CNC-{año}-{000001}` por transportadora y año (en su zona horaria). */
    private static function referenceNumber(int $carrierOrganizationId): string
    {
        $timezone = Organization::query()->whereKey($carrierOrganizationId)->value('timezone') ?: Organization::DEFAULT_TIMEZONE;
        $year = (int) Carbon::now()->setTimezone($timezone)->format('Y');

        return sprintf('CNC-%d-%06d', $year, DocumentSequence::next($carrierOrganizationId, DocumentSequence::CONCILIATION, $year));
    }

    private static function otherParty(UnloadReception $reception, User $actor): int
    {
        return $actor->tenant_organization_id === $reception->tenant_organization_id
            ? $reception->receiving_organization_id
            : $reception->tenant_organization_id;
    }

    /**
     * R5 (Edge Case): más que lo cargado se acepta con aviso, salvo que al
     * grupo le falten pesos (lo cargado no es confiable).
     *
     * @return list<string>
     */
    private static function warnings(UnloadReceptionGroup $group, Conciliation $conciliation, string $quantityKg): array
    {
        $aboveLoaded = (float) $quantityKg > (float) $conciliation->loaded_weight_kg && $group->missing_weight_count === 0;

        return $aboveLoaded ? [self::WARNING_ABOVE_LOADED] : [];
    }

    private static function kg(string $value): string
    {
        return number_format((float) $value, 3, '.', '');
    }

    /**
     * R12: sin el motivo (puede tener datos personales).
     *
     * @param  array{ip?: string|null, user_agent?: string|null}  $context
     * @param  list<int>  $fileIds
     */
    private static function audit(array $context, string $event, string $description, User $actor, Conciliation $conciliation, ConciliationProposal $proposal, array $fileIds): void
    {
        SecurityEventLogger::log($context, $event, 'SUCCESS', $description, $actor, [
            'conciliation_id' => $conciliation->id,
            'reference_number' => $conciliation->reference_number,
            'unload_reception_group_id' => $conciliation->unload_reception_group_id,
            'proposal_id' => $proposal->id,
            'quantity_kg' => $proposal->quantity_kg,
            'acting_organization_id' => $actor->tenant_organization_id,
            'evidence_file_ids' => $fileIds,
        ]);
    }

    /** R8 (FR-024): a la organización a la que le toca responder. */
    private static function notifyAwaiting(Conciliation $conciliation, ConciliationProposal $proposal): void
    {
        self::safely(function () use ($conciliation, $proposal) {
            if ($conciliation->awaiting_organization_id === null) {
                return;
            }

            // Spec 022 (data-model §3): `proposal_id` es la clave de la bandeja; el correo no lo usa.
            $notification = new ConciliationAwaitingResponseNotification([
                ...self::mailDetails($conciliation, $proposal->quantity_kg, $proposal->proposed_by_organization_id),
                'proposal_id' => $proposal->id,
            ]);
            OrganizationNotifier::notify($conciliation->awaiting_organization_id, ConciliationPolicy::MANAGE_PERMISSION, $notification);
        });
    }

    /** R8 (FR-024): a quien hizo la propuesta aceptada; si ya no está activo o cambió de organización, a la organización que propuso. */
    private static function notifyAgreed(Conciliation $conciliation, ConciliationProposal $accepted): void
    {
        self::safely(function () use ($conciliation, $accepted) {
            $notification = new ConciliationAgreedNotification(self::mailDetails($conciliation, $conciliation->agreed_quantity_kg, $conciliation->agreed_by_organization_id));
            $proposer = User::query()->whereKey($accepted->proposed_by_user_id)->where('is_active', true)->first();

            // Spec 022 (FR-007; T022 H1 y H2a, decisión del usuario 2026-11-26):
            // bandeja y correo siguen la misma regla. Al proponente solo si
            // sigue activo Y en la organización que propuso (la bandeja aunque
            // su correo sea placeholder, con `conciliations.manage`); si no, a
            // esa organización por permiso.
            if ($proposer !== null && (int) $proposer->tenant_organization_id === (int) $accepted->proposed_by_organization_id) {
                InboxNotifier::deliver($notification, [$proposer], ConciliationPolicy::MANAGE_PERMISSION, expectedOrganizationIds: [(int) $accepted->proposed_by_organization_id]);

                if (! UserProvisioningService::hasPlaceholderEmail($proposer)) {
                    $proposer->notify($notification);

                    return;
                }

                OrganizationNotifier::notify($accepted->proposed_by_organization_id, ConciliationPolicy::MANAGE_PERMISSION, $notification, inbox: false);

                return;
            }

            OrganizationNotifier::notify($accepted->proposed_by_organization_id, ConciliationPolicy::MANAGE_PERMISSION, $notification);
        });
    }

    /**
     * Datos ya resueltos para el correo: nunca el motivo ni los archivos.
     *
     * @return array{uuid: string, reference_number: string, route_code: string|null, treatment: string|null, gestor: string|null, quantity_kg: string, organization: string|null}
     */
    private static function mailDetails(Conciliation $conciliation, string $quantityKg, ?int $organizationId): array
    {
        $conciliation->loadMissing(['route:id,route_code', 'group.treatment:id,name', 'group.gestorOrganization:id,legal_name']);

        return [
            'uuid' => $conciliation->uuid,
            'reference_number' => $conciliation->reference_number,
            'route_code' => $conciliation->route?->route_code,
            'treatment' => $conciliation->group?->treatment?->name,
            'gestor' => $conciliation->group?->gestorOrganization?->legal_name,
            'quantity_kg' => $quantityKg,
            'organization' => $organizationId === null ? null : Organization::query()->whereKey($organizationId)->value('legal_name'),
        ];
    }

    /** FR-025: el aviso no revierte ni rompe la acción ya confirmada. */
    private static function safely(callable $send): void
    {
        try {
            $send();
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
