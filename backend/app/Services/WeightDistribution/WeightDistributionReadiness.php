<?php

namespace App\Services\WeightDistribution;

use App\Events\WeightDistributionPending;
use App\Jobs\PrepareCertificates;
use App\Models\UnloadReception;
use App\Models\UnloadReceptionGroup;
use App\Models\User;
use App\Models\WasteQuantityEvent;
use App\Models\WeightDistribution;
use App\Models\WeightDistributionGroup;
use App\Models\WeightDistributionLine;
use App\Models\WeightDistributionStatus;
use App\Policies\WeightDistributionPolicy;
use App\Services\Quantities\WasteQuantityLedger;
use App\Services\ReceivedLots\SubgestorIntermediation;
use App\Services\SecurityEventLogger;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use LogicException;
use Throwable;

/**
 * Spec 020 (US1, T014; research R3, R4 y R5; FR-001 a FR-004, FR-006,
 * FR-016, FR-024): prepara la distribución de pesos de un descargue cuando
 * está listo.
 *
 * `evaluate()` es idempotente: bloquea la recepción (`lockForUpdate`), y el
 * UNIQUE parcial de la vigente es la última defensa (su violación se trata
 * como "ya existe"). Crea la distribución si:
 *   - la recepción está CLOSED;
 *   - todos sus grupos tienen base (FR-001: lo acordado si el grupo requería
 *     conciliación y está AGREED; si no, el peso de báscula), vía
 *     `UnloadReceptionGroup::conciliatedWeightKg()` (spec 019, R10);
 *   - no existe ya una vigente (las anuladas no cuentan, FR-025: al crear la
 *     nueva, la anulada más reciente queda enlazada con
 *     `replaced_by_distribution_id`).
 *
 * Al crearla congela las bases, llena las líneas con la sugerencia
 * proporcional (R5) y calcula la huella de estructura (R6). El modo (R3):
 * SUBGESTOR si la transportadora (`unload_receptions.tenant_organization_id`)
 * tiene el rol de negocio SUBGESTOR activo, no es la receptora y alguna línea
 * es de otro generador; si no, AUTOMATIC, que se confirma por el sistema en
 * esta misma transacción (T024).
 *
 * Nunca corre dentro de la transacción del cierre ni del acuerdo
 * (Clarification 20): la despacha el job `PrepareWeightDistribution`, o la
 * llama "Solicitar distribución" (contracts §1b) y el comando de backfill.
 * No modifica la recepción, sus grupos, el MDE ni la conciliación (FR-021).
 */
class WeightDistributionReadiness
{
    public const NOT_READY = 'NOT_READY';

    /** FR-004 (data-model §6): UNIQUE parcial sobre la distribución vigente (no anulada). */
    private const RECEPTION_UNIQUE_CONSTRAINT = 'weight_distributions_current_reception_unique';

    /** Placeholder mientras se insertan grupos y líneas: la huella usa sus ids. */
    private const PENDING_HASH = '0000000000000000000000000000000000000000000000000000000000000000';

    /**
     * @param  array{ip?: string|null, user_agent?: string|null}  $context
     * @return array{distribution: ?WeightDistribution, created: bool}
     */
    public function evaluate(UnloadReception $reception, ?User $trigger = null, array $context = []): array
    {
        try {
            $result = DB::transaction(fn () => $this->prepare($reception, $trigger, $context));
        } catch (UniqueConstraintViolationException $exception) {
            if (! str_contains($exception->getMessage(), self::RECEPTION_UNIQUE_CONSTRAINT)) {
                throw $exception;
            }

            return ['distribution' => WeightDistribution::query()->current()->where('unload_reception_id', $reception->id)->first(), 'created' => false];
        }

        if ($result['created'] && $result['distribution']->mode === WeightDistribution::MODE_SUBGESTOR) {
            $this->announcePending($result['distribution']);
        }

        return $result;
    }

    /**
     * @param  array{ip?: string|null, user_agent?: string|null}  $context
     * @return array{distribution: ?WeightDistribution, created: bool}
     */
    private function prepare(UnloadReception $reception, ?User $trigger, array $context): array
    {
        $locked = UnloadReception::query()->whereKey($reception->id)->lockForUpdate()->first();
        $existing = WeightDistribution::query()->current()->where('unload_reception_id', $reception->id)->first();

        if ($existing !== null) {
            return ['distribution' => $existing, 'created' => false];
        }

        if ($locked === null || ! $locked->isClosed()) {
            return ['distribution' => null, 'created' => false];
        }

        $groups = UnloadReceptionGroup::query()->where('unload_reception_id', $locked->id)->with('conciliation')->orderBy('id')->get();
        $bases = $this->bases($groups);

        if ($bases === null) {
            return ['distribution' => null, 'created' => false];
        }

        $lines = WeightDistributionMatrix::deriveLines($locked)->groupBy('unload_reception_group_id');
        $mode = $this->modeFor($locked, $lines->flatten(1));

        $distribution = new WeightDistribution([
            'tenant_organization_id' => $locked->tenant_organization_id,
            'unload_reception_id' => $locked->id,
            'carrier_organization_id' => $locked->tenant_organization_id,
            'receiving_organization_id' => $locked->receiving_organization_id,
            'created_by_trigger_user_id' => $trigger?->id,
        ]);
        $distribution->forceFill([
            'mode' => $mode,
            'weight_distribution_status_id' => WeightDistributionStatus::idFor(WeightDistributionStatus::DRAFT),
            'structure_hash' => self::PENDING_HASH,
            'version' => 1,
        ])->save();

        $this->insertGroupsAndLines($distribution, $groups, $bases, $lines);

        $distribution->forceFill(['structure_hash' => WeightDistributionMatrix::for($distribution)->structureHash()])->save();

        $replacedId = $this->linkAnnulledPredecessor($distribution);

        SecurityEventLogger::log($context, 'WEIGHT_DISTRIBUTION_CREATED', 'SUCCESS', "Distribución de pesos preparada ({$mode}).", $trigger, [
            'weight_distribution_id' => $distribution->id,
            'replaces_distribution_id' => $replacedId,
            'unload_reception_id' => $locked->id,
            'carrier_organization_id' => $distribution->carrier_organization_id,
            'mode' => $mode,
            'group_count' => $groups->count(),
            'line_count' => $lines->flatten(1)->count(),
        ]);

        if ($mode === WeightDistribution::MODE_AUTOMATIC) {
            $distribution = $this->confirmAutomatically($distribution, $trigger, $context);
        }

        return ['distribution' => $distribution->fresh(), 'created' => true];
    }

    /**
     * FR-025 (data-model §6, R13): si el descargue tenía una distribución
     * anulada sin reemplazo, la más reciente queda enlazada a la nueva
     * (`replaced_by_distribution_id`, que el trigger deja fijar una sola vez).
     * Devuelve su id, o null si no había.
     */
    private function linkAnnulledPredecessor(WeightDistribution $distribution): ?int
    {
        $predecessorId = WeightDistribution::query()
            ->where('unload_reception_id', $distribution->unload_reception_id)
            ->whereNotNull('annulled_at')
            ->whereNull('replaced_by_distribution_id')
            ->orderByDesc('annulled_at')->orderByDesc('id')
            ->value('id');

        if ($predecessorId !== null) {
            WeightDistribution::query()->whereKey($predecessorId)->update([
                'replaced_by_distribution_id' => $distribution->id,
                'updated_at' => now(),
            ]);
        }

        return $predecessorId;
    }

    /**
     * FR-001/FR-002: base de cada grupo con su origen, o null si alguno
     * todavía no la tiene (conciliación sin acordar, o sin peso de báscula).
     *
     * @param  Collection<int, UnloadReceptionGroup>  $groups
     * @return array<int, array{base_kg: string, base_source: string, conciliation_id: ?int}>|null
     */
    private function bases(Collection $groups): ?array
    {
        if ($groups->isEmpty()) {
            return null;
        }

        $bases = [];

        foreach ($groups as $group) {
            $base = $group->conciliatedWeightKg();

            if ($base === null) {
                return null;
            }

            $bases[$group->id] = [
                'base_kg' => bcadd((string) $base, '0', 3),
                'base_source' => $group->requires_conciliation ? WeightDistributionGroup::BASE_AGREED : WeightDistributionGroup::BASE_SCALE,
                'conciliation_id' => $group->requires_conciliation ? $group->conciliation?->id : null,
            ];
        }

        return $bases;
    }

    /**
     * R3 (Clarification 19): solo distribuye a mano una transportadora con el
     * rol de negocio SUBGESTOR activo, distinta de la receptora, que llevó
     * residuos de al menos otro generador.
     *
     * @param  Collection<int, array<string, mixed>>  $lines
     */
    private function modeFor(UnloadReception $reception, Collection $lines): string
    {
        // Spec 028 (research R1): el criterio vive en `SubgestorIntermediation`,
        // que también sugiere el modo Agrupado del grupo recibido.
        return SubgestorIntermediation::applies($reception, $lines) ? WeightDistribution::MODE_SUBGESTOR : WeightDistribution::MODE_AUTOMATIC;
    }

    /**
     * R5 (FR-006): base congelada por grupo y una línea por línea del grupo,
     * con la sugerencia proporcional a lo cargado (0 sin peso; partes iguales
     * si ninguna tiene), desempate estable por id de línea. El borrador
     * arranca con la sugerencia.
     *
     * @param  Collection<int, UnloadReceptionGroup>  $groups
     * @param  array<int, array{base_kg: string, base_source: string, conciliation_id: ?int}>  $bases
     * @param  Collection<int, Collection<int, array<string, mixed>>>  $linesByGroup
     */
    private function insertGroupsAndLines(WeightDistribution $distribution, Collection $groups, array $bases, Collection $linesByGroup): void
    {
        $now = now();
        $rows = [];

        foreach ($groups as $group) {
            $distributionGroup = WeightDistributionGroup::query()->create([
                'weight_distribution_id' => $distribution->id,
                'unload_reception_group_id' => $group->id,
                ...$bases[$group->id],
            ]);

            $lines = $linesByGroup->get($group->id, collect())->keyBy('unload_reception_group_item_id');
            $suggestions = LargestRemainder::split($bases[$group->id]['base_kg'], $lines->map(fn (array $line) => $line['loaded_weight_kg'])->all());

            foreach ($lines as $itemId => $line) {
                $rows[] = [
                    'weight_distribution_id' => $distribution->id,
                    'weight_distribution_group_id' => $distributionGroup->id,
                    'unload_reception_group_item_id' => $itemId,
                    'generator_organization_id' => $line['generator_organization_id'],
                    'generator_branch_id' => $line['generator_branch_id'],
                    'waste_id' => $line['waste_id'],
                    'suggested_kg' => $suggestions[$itemId],
                    'quantity_kg' => $suggestions[$itemId],
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            WeightDistributionLine::query()->insert($chunk);
        }
    }

    /**
     * T024 (US3, FR-016, R2): la distribución automática queda confirmada por
     * el sistema con la sugerencia, en esta misma transacción:
     * `transitionAsSystem()` (sin revisión de rol, `WorkflowLog` con
     * `source = system` y el disparador), sin `confirmed_by_user_id`. Antes
     * verifica el invariante de SC-001 (cada grupo suma su base); si no se
     * cumple (un grupo sin líneas), falla y no queda nada a medias.
     *
     * @param  array{ip?: string|null, user_agent?: string|null}  $context
     */
    private function confirmAutomatically(WeightDistribution $distribution, ?User $trigger, array $context): WeightDistribution
    {
        $unbalanced = WeightDistributionService::unbalancedGroups(WeightDistributionMatrix::for($distribution));

        if ($unbalanced !== []) {
            throw new LogicException("La distribución automática {$distribution->id} no cuadra: grupos ".implode(', ', array_column($unbalanced, 'id')).'.');
        }

        $confirmed = WeightDistributionWorkflowService::transitionAsSystem($distribution, $trigger, WeightDistributionStatus::CONFIRMED, [
            'confirmed_at' => now(),
            'confirmed_by_user_id' => null,
            'version' => $distribution->version + 1,
        ]);

        SecurityEventLogger::log($context, 'WEIGHT_DISTRIBUTION_AUTO_CONFIRMED', 'SUCCESS', 'Distribución de pesos confirmada automáticamente.', $trigger, [
            'weight_distribution_id' => $confirmed->id,
            'unload_reception_id' => $confirmed->unload_reception_id,
            'carrier_organization_id' => $confirmed->carrier_organization_id,
        ]);

        // Spec 028 (FR-021, FR-022): la distribuida = el reparto automático.
        WasteQuantityLedger::onDistributionChanged($confirmed, WasteQuantityEvent::SOURCE_DISTRIBUTION_CONFIRM, $trigger);

        // Spec 021 (R2): los borradores de certificado se preparan en cola, después del commit.
        PrepareCertificates::dispatchAfterCommit($confirmed->id, $trigger?->id);

        return $confirmed;
    }

    /**
     * FR-020b (T041, US4; research R9): la distribución SUBGESTOR recién
     * creada queda "Por distribuir": se despacha `WeightDistributionPending`
     * (después del commit) para quienes tienen `weight_distributions.manage`
     * en la transportadora. Un fallo del aviso se reporta y no afecta la
     * distribución, que ya está guardada.
     */
    protected function announcePending(WeightDistribution $distribution): void
    {
        try {
            WeightDistributionPending::dispatch($distribution->id, $distribution->carrier_organization_id, WeightDistributionPolicy::MANAGE_PERMISSION);
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
