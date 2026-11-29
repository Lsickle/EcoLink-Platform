<?php

namespace App\Services;

use App\Exceptions\CodedUnprocessable;
use App\Jobs\PrepareWeightDistribution;
use App\Models\ManifestUnload;
use App\Models\Organization;
use App\Models\TransportRoute;
use App\Models\TransportRouteStop;
use App\Models\UnloadReception;
use App\Models\UnloadReceptionGroup;
use App\Models\UnloadReceptionGroupItem;
use App\Models\User;
use App\Services\Quantities\WasteQuantityLedger;
use App\Services\ReceivedLots\ReceivedLotProvisioner;
use App\Services\WeightDistribution\LargestRemainder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Spec 015 (US1, T011, FR-016, research R1, R4 y R8): recepción del punto de
 * descargue del recorrido, que reemplaza al "Descargado" de la 012/014.
 *
 *   - `open()`: `GET …/stops/{stop}/reception`. La primera llamada crea la
 *     recepción OPEN y fija el modo; las siguientes devuelven la misma. Con
 *     el recorrido bloqueado (`lockForUpdate`), dos aperturas simultáneas
 *     dejan una sola recepción (además del UNIQUE de la parada). Mientras
 *     está OPEN valida las exigencias de siempre (llegada vigente,
 *     recolecciones resueltas, manifiestos de cargue firmados -- RN-193) y
 *     recalcula los grupos conservando su id; después de OPEN solo la muestra.
 *   - `declare()` (US2, T020, FR-002, decisión 2): la tripulación confirma
 *     lo que descarga de cada grupo, OPEN -> DECLARED. Antes vuelve a validar
 *     las exigencias de la apertura y recalcula los grupos (conservan su id),
 *     para no declarar sobre lo que cambió desde la consulta.
 *   - `weigh()` (US2, T020, R4, R5, FR-010 a FR-012): OPERACIONES de la
 *     planta registra el recibido de cada grupo; diferencia contra lo
 *     declarado, tolerancia copiada, `requires_conciliation`, y el MDE
 *     (`ManifestUnloadIssuer`). DECLARED -> WEIGHED.
 *   - `externalClose()` (US3, T025): en EXTERNAL, la tripulación registra
 *     el recibido con el comprobante del gestor y cierra. DECLARED -> CLOSED.
 *   - `completeStop()`: el último paso común del cierre (US2 tras las firmas
 *     del MDE, US3 tras `external-close`): la recepción queda CLOSED, la UR
 *     toma lo recogido (`applyActualsForUnload`, como hacía "Descargado") y
 *     la parada pasa a UNLOADED. Spec 020 (FR-024): despacha, después del
 *     commit, el job `PrepareWeightDistribution` (la distribución de pesos).
 */
final class UnloadReceptionService
{
    public static function open(TransportRoute $route, TransportRouteStop $stop, User $actor): UnloadReception
    {
        return DB::transaction(function () use ($route, $stop, $actor) {
            $locked = TransportRoute::query()->whereKey($route->id)->lockForUpdate()->firstOrFail();
            $stop = TransportRouteStop::query()->whereKey($stop->id)->where('transport_route_id', $locked->id)->first();

            abort_if($stop === null, 404);

            if ($stop->stop_type !== TransportRouteStop::TYPE_UNLOAD) {
                throw ValidationException::withMessages(['stop' => ['Esta parada no es un descargue.']]);
            }

            $reception = UnloadReception::query()->where('transport_route_stop_id', $stop->id)->first();

            if ($reception !== null && $reception->status !== UnloadReception::STATUS_OPEN) {
                return $reception;
            }

            if ($reception === null) {
                if ($locked->statusCode() !== 'EJEC') {
                    throw ValidationException::withMessages(['status' => ['El recorrido debe estar En ruta para descargar.']]);
                }

                if ($stop->execution_status !== TransportRouteStop::STATUS_PENDING) {
                    throw ValidationException::withMessages(['stop' => ['Este descargue no está pendiente.']]);
                }
            }

            self::assertReadyToUnload($stop);

            if ($reception === null) {
                $reception = self::create($locked, $stop, $actor);
            }

            self::syncGroups($reception, $stop);

            return $reception->fresh();
        });
    }

    /** Contracts §1 "declare" y §2 "weigh": códigos de los 422. */
    public const RECEPTION_NOT_OPEN = 'RECEPTION_NOT_OPEN';

    public const RECEPTION_NOT_DECLARED = 'RECEPTION_NOT_DECLARED';

    public const DECLARED_EXCEEDS_LOADED = 'DECLARED_EXCEEDS_LOADED';

    public const PARTIAL_REASON_REQUIRED = 'PARTIAL_REASON_REQUIRED';

    public const GROUP_NOT_IN_RECEPTION = 'GROUP_NOT_IN_RECEPTION';

    public const GROUPS_MISSING = 'GROUPS_MISSING';

    /** Contracts §1 "external-close" (US3, R7). */
    public const RECEIPT_REQUIRED = 'RECEIPT_REQUIRED';

    /** Contracts §2 "reweigh" (T029, aclaración 15). */
    public const RECEPTION_NOT_WEIGHED = 'RECEPTION_NOT_WEIGHED';

    public const MANIFEST_SIGNED = 'MANIFEST_SIGNED';

    /** Aclaración 15: el MDE se corrige solo antes de las dos firmas. */
    private const CORRECTABLE_MANIFEST_STATUSES = ['GENERATED', 'PARTIALLY_SIGNED'];

    /** Límite de `discrepancy_percentage` NUMERIC(8,2). */
    private const PERCENTAGE_LIMIT = '999999.99';

    /**
     * T020 (FR-002, decisión 2; US4 lo completa con el remanente): por cada
     * grupo, `declared_unload_kg` entre 0 y lo cargado; si es menor, motivo
     * obligatorio y `remaining_kg` = cargado - declarado. Con residuos sin peso
     * (`missing_weight_count` > 0) no hay tope y, si se declara más, el
     * remanente es 0 (hallazgo 3).
     *
     * @param  list<array{id: int, declared_unload_kg: float|int|string, partial_reason?: string|null}>  $groups
     */
    public static function declare(TransportRoute $route, TransportRouteStop $stop, int $expectedVersion, array $groups, User $actor): UnloadReception
    {
        return DB::transaction(function () use ($route, $stop, $expectedVersion, $groups, $actor) {
            TransportRoute::query()->whereKey($route->id)->lockForUpdate()->firstOrFail();
            $stop = TransportRouteStop::query()->whereKey($stop->id)->where('transport_route_id', $route->id)->lockForUpdate()->firstOrFail();
            $reception = UnloadReception::query()->where('transport_route_stop_id', $stop->id)->lockForUpdate()->first();

            if ($reception === null || $reception->status !== UnloadReception::STATUS_OPEN) {
                throw CodedUnprocessable::because(self::RECEPTION_NOT_OPEN, 'reception', $reception === null
                    ? 'Abra primero el descargue de este punto.'
                    : 'Lo que se descarga en este punto ya se declaró.');
            }

            if ($expectedVersion !== (int) $reception->version) {
                throw new UnloadReceptionVersionConflict($reception);
            }

            // Revisión spec 015 (hallazgo 2): como `weigh()`, recorrido En ruta y parada pendiente.
            self::assertRouteStillUnloading($reception, 'declarar lo que se descarga');
            self::assertReadyToUnload($stop);
            self::syncGroups($reception, $stop);

            $byId = self::matchGroups($reception, $groups);

            foreach ($byId as $id => [$group, $input]) {
                $declared = self::kg($input['declared_unload_kg']);
                $loaded = (string) $group->loaded_weight_kg;

                // Revisión spec 015 (hallazgo 3): con residuos sin peso en el
                // grupo (`missing_weight_count` > 0) lo cargado es solo lo que
                // tiene peso; se puede declarar más, y el tope solo aplica al
                // grupo completo.
                if ((int) $group->missing_weight_count === 0 && bccomp($declared, $loaded, 3) === 1) {
                    throw CodedUnprocessable::because(self::DECLARED_EXCEEDS_LOADED, 'groups', "No puede declarar más de lo cargado en el grupo ({$loaded} kg).", ['group_id' => $id]);
                }

                $isPartial = bccomp($declared, $loaded, 3) === -1;
                $reason = trim((string) ($input['partial_reason'] ?? ''));

                if ($isPartial && $reason === '') {
                    throw CodedUnprocessable::because(self::PARTIAL_REASON_REQUIRED, 'groups', 'Escriba el motivo para descargar solo una parte del grupo.', ['group_id' => $id]);
                }

                $group->forceFill([
                    'declared_unload_kg' => $declared,
                    'partial_reason' => $isPartial ? $reason : null,
                    'remaining_kg' => $isPartial ? bcsub($loaded, $declared, 3) : '0.000',
                ])->save();

                self::splitDeclared($group, $declared);
            }

            $reception->forceFill([
                'status' => UnloadReception::STATUS_DECLARED,
                'declared_by' => $actor->id,
                'declared_at' => now(),
                'version' => $reception->version + 1,
            ])->save();

            return $reception->fresh();
        });
    }

    /**
     * T020 (R4, R5, FR-010 a FR-012): pesos de la planta. Diferencia en kg y
     * en % sobre lo declarado; la tolerancia aplicable se copia en el grupo
     * (FR-012); requiere conciliación si |%| > tolerancia (igual se acepta,
     * FR-011). Un grupo declarado en 0 no tiene % (división por cero):
     * concilia si se recibió algo. Genera el MDE en la misma transacción.
     *
     * @param  list<array{id: int, received_weight_kg: float|int|string}>  $groups
     */
    public static function weigh(UnloadReception $reception, int $expectedVersion, array $groups, User $actor): UnloadReception
    {
        return DB::transaction(function () use ($reception, $expectedVersion, $groups, $actor) {
            $reception = UnloadReception::query()->whereKey($reception->id)->lockForUpdate()->firstOrFail();

            if ($reception->status !== UnloadReception::STATUS_DECLARED) {
                throw CodedUnprocessable::because(self::RECEPTION_NOT_DECLARED, 'reception', $reception->status === UnloadReception::STATUS_OPEN
                    ? 'El transportador todavía no declaró lo que descarga.'
                    : 'El peso recibido de este descargue ya se registró.');
            }

            if ($expectedVersion !== (int) $reception->version) {
                throw new UnloadReceptionVersionConflict($reception);
            }

            self::assertRouteStillUnloading($reception);

            $requiresConciliation = self::evaluateReceived($reception, $groups);

            $reception->forceFill([
                'status' => UnloadReception::STATUS_WEIGHED,
                'weighed_by' => $actor->id,
                'weighed_at' => now(),
                'requires_conciliation' => $requiresConciliation,
                'version' => $reception->version + 1,
            ])->save();

            $manifest = ManifestUnloadIssuer::issueForReception($reception->fresh(), $actor);
            $reception->forceFill(['manifest_unload_id' => $manifest->id])->save();

            return $reception->fresh();
        });
    }

    /**
     * Spec 015 (T029, aclaración 15, contracts §2 "reweigh"): la planta vuelve
     * a pesar con motivo mientras el MDE no tenga las dos firmas (GENERATED o
     * PARTIALLY_SIGNED). Recalcula diferencias, tolerancia y conciliación con
     * el mismo cálculo de `weigh()`, anula el MDE vigente (VOIDED, motivo,
     * usuario, `replaced_by_manifest_unload_id`; sus firmas se conservan) y
     * genera uno nuevo con el siguiente número. La recepción sigue WEIGHED y
     * las firmas empiezan de nuevo. Firmado (recepción CLOSED) -> 422
     * MANIFEST_SIGNED: cualquier diferencia va a conciliación.
     *
     * Bloquea primero el manifiesto y luego la recepción, el mismo orden que
     * la firma (`ManifestUnloadSignatureService::record()`).
     *
     * @param  list<array{id: int, received_weight_kg: float|int|string}>  $groups
     */
    public static function reweigh(UnloadReception $reception, int $expectedVersion, string $reason, array $groups, User $actor): UnloadReception
    {
        return DB::transaction(function () use ($reception, $expectedVersion, $reason, $groups, $actor) {
            $manifestId = UnloadReception::query()->whereKey($reception->id)->value('manifest_unload_id');
            $manifest = $manifestId === null ? null : ManifestUnload::query()->whereKey($manifestId)->lockForUpdate()->first();
            $reception = UnloadReception::query()->whereKey($reception->id)->lockForUpdate()->firstOrFail();

            if ($reception->isClosed()) {
                throw CodedUnprocessable::because(self::MANIFEST_SIGNED, 'reception', 'El manifiesto de descargue ya está firmado por las dos partes: no se corrige. La diferencia va a conciliación.');
            }

            if ($reception->status !== UnloadReception::STATUS_WEIGHED || $manifest === null || (int) $manifest->id !== (int) $reception->manifest_unload_id) {
                throw CodedUnprocessable::because(self::RECEPTION_NOT_WEIGHED, 'reception', 'Todavía no se registró el peso de este descargue: regístrelo primero.');
            }

            if ($expectedVersion !== (int) $reception->version) {
                throw new UnloadReceptionVersionConflict($reception);
            }

            $manifest->loadMissing('manifestStatus');

            if (! in_array($manifest->manifestStatus?->code, self::CORRECTABLE_MANIFEST_STATUSES, true)) {
                throw CodedUnprocessable::because(self::MANIFEST_SIGNED, 'reception', 'El manifiesto de descargue ya está firmado por las dos partes: no se corrige. La diferencia va a conciliación.');
            }

            self::assertRouteStillUnloading($reception);

            $requiresConciliation = self::evaluateReceived($reception, $groups);

            $reception->forceFill([
                'weighed_by' => $actor->id,
                'weighed_at' => now(),
                'requires_conciliation' => $requiresConciliation,
                'version' => $reception->version + 1,
            ])->save();

            $voided = ManifestUnloadIssuer::void($manifest, $reason, $actor);
            $replacement = ManifestUnloadIssuer::issueForReception($reception->fresh(), $actor);
            $voided->forceFill(['replaced_by_manifest_unload_id' => $replacement->id])->save();
            $reception->forceFill(['manifest_unload_id' => $replacement->id])->save();

            return $reception->fresh();
        });
    }

    /**
     * Spec 015 (US3, T025, FR-006, FR-008, contracts §1 "external-close"): en
     * un gestor de referencia (EXTERNAL) la tripulación o Logística registra
     * el recibido de cada grupo según el comprobante del gestor y cierra. Con
     * el mismo cálculo de `weigh()` (diferencia, tolerancia copiada,
     * `requires_conciliation`); exige al menos un comprobante (422
     * RECEIPT_REQUIRED) y no genera MDE (decisión 3). Termina con
     * `completeStop()`: CLOSED y parada UNLOADED.
     *
     * @param  list<array{id: int, received_weight_kg: float|int|string}>  $groups
     */
    public static function externalClose(TransportRoute $route, TransportRouteStop $stop, int $expectedVersion, array $groups, User $actor): UnloadReception
    {
        return DB::transaction(function () use ($route, $stop, $expectedVersion, $groups, $actor) {
            TransportRoute::query()->whereKey($route->id)->lockForUpdate()->firstOrFail();
            $stop = TransportRouteStop::query()->whereKey($stop->id)->where('transport_route_id', $route->id)->lockForUpdate()->firstOrFail();
            $reception = UnloadReception::query()->where('transport_route_stop_id', $stop->id)->lockForUpdate()->first();

            // T029 (hallazgo T4): el modo se verifica aquí también, no solo en
            // el controlador (FR-005: en PLATFORM pesa la planta).
            abort_if($reception !== null && $reception->isPlatform(), 403, 'En una planta que opera en EcoLink el peso lo registra la planta.');

            if ($reception === null || $reception->status !== UnloadReception::STATUS_DECLARED) {
                throw CodedUnprocessable::because(self::RECEPTION_NOT_DECLARED, 'reception', $reception === null || $reception->status === UnloadReception::STATUS_OPEN
                    ? 'Declare primero lo que se descarga en este punto.'
                    : 'Este descargue ya se cerró.');
            }

            if ($expectedVersion !== (int) $reception->version) {
                throw new UnloadReceptionVersionConflict($reception);
            }

            // Revisión spec 015 (hallazgo 2): como `weigh()`, recorrido En ruta y parada pendiente.
            self::assertRouteStillUnloading($reception, 'cerrar el descargue');

            if (! $reception->receipts()->exists()) {
                throw CodedUnprocessable::because(self::RECEIPT_REQUIRED, 'receipts', 'Suba el comprobante del gestor (PDF o foto) antes de cerrar el descargue.');
            }

            $requiresConciliation = self::evaluateReceived($reception, $groups);

            $reception->forceFill([
                'weighed_by' => $actor->id,
                'weighed_at' => now(),
                'requires_conciliation' => $requiresConciliation,
            ])->save();

            return self::completeStop($reception, $actor);
        });
    }

    /**
     * T020 / T025 (R5, FR-010 a FR-012): recibido de cada grupo, diferencia
     * contra lo declarado, tolerancia aplicable copiada y marca de
     * conciliación. Un grupo declarado en 0 no tiene % (división por cero):
     * concilia si se recibió algo. Devuelve si alguno requiere conciliación.
     *
     * @param  list<array<string, mixed>>  $groups
     */
    private static function evaluateReceived(UnloadReception $reception, array $groups): bool
    {
        $requiresConciliation = false;
        $toleranceMemo = [];

        foreach (self::matchGroups($reception, $groups) as [$group, $input]) {
            $received = self::kg($input['received_weight_kg']);
            $declared = (string) $group->declared_unload_kg;
            $discrepancy = bcsub($received, $declared, 3);
            $tolerance = UnloadTolerance::forGroup($group, (int) $reception->receiving_organization_id, $toleranceMemo);
            $percentage = bccomp($declared, '0', 3) === 0 ? null : self::percentage($discrepancy, $declared);
            $exceeds = $percentage === null ? bccomp($received, '0', 3) !== 0 : UnloadTolerance::exceeds($percentage, $tolerance['tolerance_percent']);

            $group->forceFill([
                'received_weight_kg' => $received,
                'discrepancy_kg' => $discrepancy,
                'discrepancy_percentage' => $percentage,
                ...$tolerance,
                'requires_conciliation' => $exceeds,
            ])->save();

            $requiresConciliation = $requiresConciliation || $exceeds;
        }

        return $requiresConciliation;
    }

    /**
     * US4 (T027, research R3, data-model §3): reparto ESTIMADO de lo declarado
     * entre los ítems con peso del grupo, en proporción a su peso a bordo, solo
     * para llevar la cuenta de lo que queda a bordo de cada recolección (no es
     * "la macro", decisión 5; no alimenta certificados). En gramos, con el
     * método del mayor resto: la suma da exactamente lo declarado y ningún
     * ítem pasa de lo suyo. Los ítems sin peso quedan en NULL. En un total,
     * cada ítem descarga lo suyo.
     */
    private static function splitDeclared(UnloadReceptionGroup $group, string $declared): void
    {
        $items = $group->items()->orderBy('id')->get();
        // Revisión spec 015 (hallazgo 3): lo declarado de más (residuos sin
        // peso) no se reparte entre los ítems con peso: bajan completos.
        $target = bccomp($declared, (string) $group->loaded_weight_kg, 3) === 1 ? (string) $group->loaded_weight_kg : $declared;
        // Spec 020 (research R5, T006): el mayor resto en gramos vive en
        // `LargestRemainder`; los ítems sin peso no entran al reparto.
        $shares = LargestRemainder::split($target, $items->whereNotNull('loaded_weight_kg')
            ->mapWithKeys(fn (UnloadReceptionGroupItem $item) => [$item->id => (string) $item->loaded_weight_kg])
            ->all());

        foreach ($items as $item) {
            $item->forceFill([
                'unloaded_weight_kg' => $shares[$item->id] ?? null,
            ])->save();
        }
    }

    /**
     * US4 (T027, aclaración 7, FR-014b): al finalizar el recorrido, los grupos
     * cuyo remanente no se descargó en ningún punto posterior quedan
     * `pending_unload` ("Pendientes de descargue" para Logística). Lo llama
     * `CollectionRouteExecution::completeRoute()` (auto-finalizar de la 014).
     */
    public static function markPendingUnload(TransportRoute $route): void
    {
        $groupIds = array_values(array_unique(array_column(UnloadReceptionBuilder::remainders((int) $route->id), 'unload_reception_group_id')));

        if ($groupIds !== []) {
            UnloadReceptionGroup::query()->whereKey($groupIds)->update(['pending_unload' => true]);
        }
    }

    /**
     * Cada grupo de la recepción, una sola vez; un id ajeno -> 422
     * GROUP_NOT_IN_RECEPTION; si falta alguno -> 422 GROUPS_MISSING.
     *
     * @param  list<array<string, mixed>>  $groups
     * @return array<int, array{0: UnloadReceptionGroup, 1: array<string, mixed>}>
     */
    private static function matchGroups(UnloadReception $reception, array $groups): array
    {
        $existing = $reception->groups()->lockForUpdate()->get()->keyBy('id');
        $matched = [];

        foreach ($groups as $input) {
            $id = (int) $input['id'];
            $group = $existing->get($id);

            if ($group === null) {
                throw CodedUnprocessable::because(self::GROUP_NOT_IN_RECEPTION, 'groups', 'Uno de los grupos no pertenece a este descargue. Recárguelo.', ['group_id' => $id]);
            }

            if (isset($matched[$id])) {
                throw ValidationException::withMessages(['groups' => ['Cada grupo va una sola vez.']]);
            }

            $matched[$id] = [$group, $input];
        }

        $missing = $existing->keys()->diff(array_keys($matched))->values()->all();

        if ($missing !== []) {
            throw CodedUnprocessable::because(self::GROUPS_MISSING, 'groups', 'Indique la cantidad de todos los grupos del descargue.', ['missing_group_ids' => $missing]);
        }

        return $matched;
    }

    /** Kg con 3 decimales, sin notación científica. */
    private static function kg(float|int|string $value): string
    {
        return number_format((float) $value, 3, '.', '');
    }

    /** Diferencia % sobre lo declarado, redondeada a 2 decimales y acotada a NUMERIC(8,2). */
    private static function percentage(string $discrepancy, string $declared): string
    {
        $value = number_format(round((float) bcdiv(bcmul($discrepancy, '100', 6), $declared, 6), 2), 2, '.', '');
        $absolute = ltrim($value, '-');

        if (bccomp($absolute, self::PERCENTAGE_LIMIT, 2) === 1) {
            return (str_starts_with($value, '-') ? '-' : '').self::PERCENTAGE_LIMIT;
        }

        return $value === '-0.00' ? '0.00' : $value;
    }

    /**
     * Cierre común de la recepción (ver docblock de la clase). Lo llamarán
     * los flujos de US2 y US3 con sus propias validaciones previas.
     */
    public static function completeStop(UnloadReception $reception, User $actor): UnloadReception
    {
        return DB::transaction(function () use ($reception, $actor) {
            $route = TransportRoute::query()->whereKey($reception->transport_route_id)->lockForUpdate()->firstOrFail();
            $reception = UnloadReception::query()->whereKey($reception->id)->lockForUpdate()->firstOrFail();
            $stop = TransportRouteStop::query()->whereKey($reception->transport_route_stop_id)->lockForUpdate()->firstOrFail();

            if ($reception->isClosed() || $stop->execution_status !== TransportRouteStop::STATUS_PENDING) {
                throw ValidationException::withMessages(['reception' => ['Este descargue ya se cerró.']]);
            }

            UnloadRequestAutomationService::applyActualsForUnload($stop);
            CollectionRouteExecution::markStop($stop, TransportRouteStop::STATUS_UNLOADED, $actor);

            // T028a (aclaración 11): la UR de la planta externa se cierra con la recepción.
            // T038a (aclaración 17): la de una planta de EcoLink queda Recibida.
            if (! $reception->isPlatform()) {
                UnloadRequestAutomationService::closeExternalForStop($stop, $actor);
            } else {
                UnloadRequestAutomationService::closeReceivedForStop($stop, $actor);
            }

            $reception->forceFill([
                'status' => UnloadReception::STATUS_CLOSED,
                'closed_at' => now(),
                'version' => $reception->version + 1,
            ])->save();
            CollectionRouteEditor::refreshTotals($route, $actor, bumpVersion: true);

            // Spec 028 (T007, research R1, FR-001): manejo y lotes recibidos de
            // cada grupo (solo PLATFORM), en este mismo commit del cierre.
            ReceivedLotProvisioner::provision($reception->fresh(), $actor);
            // Spec 028 (FR-021, FR-022): cargada, descargada y conciliada de sus residuos y lotes.
            WasteQuantityLedger::onReceptionClosed($reception->fresh(), $actor);

            // Spec 020 (T025, FR-024, Clarification 20): solo se despacha la
            // preparación de la distribución, después del commit; nunca corre
            // dentro del cierre ni lo revierte.
            PrepareWeightDistribution::dispatchAfterCommit($reception->id, $actor->id);

            return $reception->fresh();
        });
    }

    /**
     * R4: PLATFORM si la organización receptora opera en EcoLink; EXTERNAL si
     * es un gestor de referencia (trata residuos y ninguno de sus roles que
     * tratan residuos opera en la plataforma). Una organización sin rol que
     * trate residuos (p. ej. el Subgestor en la delegada) usa EcoLink: PLATFORM.
     */
    public static function modeFor(Organization $receiving): string
    {
        return $receiving->isReferenceGestor() && ! $receiving->isOperationalGestor()
            ? UnloadReception::MODE_EXTERNAL
            : UnloadReception::MODE_PLATFORM;
    }

    /**
     * T029 (hallazgo T7): la planta solo pesa (o corrige) mientras el
     * recorrido está En ruta y la parada sigue pendiente; si no, el MDE
     * quedaría sobre un descargue que ya no existe en el recorrido.
     */
    /**
     * El recorrido sigue En ruta y la parada pendiente. Revisión spec 015
     * (hallazgo 2): la usan también `declare()` y `externalClose()`; el 422
     * lleva `code` ROUTE_NOT_EXECUTING o STOP_NOT_PENDING (mismos campos
     * `status`/`stop` de antes).
     */
    private static function assertRouteStillUnloading(UnloadReception $reception, string $action = 'registrar el peso'): void
    {
        $route = TransportRoute::query()->whereKey($reception->transport_route_id)->first();
        $stop = TransportRouteStop::query()->whereKey($reception->transport_route_stop_id)->first();

        if ($route === null || $route->statusCode() !== 'EJEC') {
            throw CodedUnprocessable::because(CollectionRouteCheckpointRejected::ROUTE_NOT_EXECUTING, 'status', "El recorrido ya no está En ruta: no se puede {$action}.");
        }

        if ($stop === null || $stop->execution_status !== TransportRouteStop::STATUS_PENDING) {
            throw CodedUnprocessable::because(CollectionRouteCheckpointRejected::STOP_NOT_PENDING, 'stop', "Este descargue ya no está pendiente en el recorrido: no se puede {$action}.");
        }
    }

    /** FR-016 / R8: las exigencias del "Descargado", en el mismo orden (llegada primero, FR-006 de la 014). */
    private static function assertReadyToUnload(TransportRouteStop $stop): void
    {
        CollectionRouteCheckpoints::assertArrived($stop);
        CollectionRouteExecution::assertCollectionsResolved($stop);
        CollectionRouteExecution::assertManifestsSigned($stop);
    }

    private static function create(TransportRoute $route, TransportRouteStop $stop, User $actor): UnloadReception
    {
        // T038a (B1, aclaración 18): el descargue que solo recibe un remanente
        // tiene su UR desde aquí (y una UR existente recibe las líneas del
        // remanente que le falten).
        UnloadRequestAutomationService::ensureForRemainder($route, $stop, $actor);

        if ($stop->unload_request_id === null) {
            throw ValidationException::withMessages(['stop' => ['Este descargue no tiene Solicitud de Descargue. Recargue el recorrido; si persiste, comuníquese con soporte.']]);
        }

        $stop->loadMissing('unloadBranch.organization');
        $receiving = $stop->unloadBranch->organization;

        $reception = new UnloadReception([
            'tenant_organization_id' => $route->organization_id,
            'transport_route_id' => $route->id,
            'transport_route_stop_id' => $stop->id,
            'unload_request_id' => $stop->unload_request_id,
            'receiving_branch_id' => $stop->unload_branch_id,
            'receiving_organization_id' => $receiving->id,
        ]);
        $reception->forceFill(['mode' => self::modeFor($receiving), 'status' => UnloadReception::STATUS_OPEN])->save();

        return $reception;
    }

    /**
     * Mientras está OPEN: grupos y su trazabilidad (FR-017) según lo que va a
     * bordo ahora (`UnloadReceptionBuilder`). El grupo conserva su id por su
     * clave (tratamiento, gestor), para que la declaración (US2) lo use.
     */
    private static function syncGroups(UnloadReception $reception, TransportRouteStop $stop): void
    {
        $built = UnloadReceptionBuilder::forStop($stop)['groups'];
        $existing = $reception->groups()->get()->keyBy(fn (UnloadReceptionGroup $group) => $group->treatment_id.'|'.$group->gestor_organization_id);
        $kept = [];

        foreach ($built as $data) {
            $key = $data['treatment_id'].'|'.$data['gestor_organization_id'];
            $group = $existing->get($key) ?? new UnloadReceptionGroup(['unload_reception_id' => $reception->id]);
            $group->fill([
                'treatment_id' => $data['treatment_id'],
                'gestor_organization_id' => $data['gestor_organization_id'],
                'waste_count' => $data['waste_count'],
                'generator_count' => $data['generator_count'],
                'loaded_weight_kg' => $data['loaded_weight_kg'],
                'missing_weight_count' => $data['missing_weight_count'],
            ])->save();

            $group->items()->delete();
            $group->items()->createMany($data['items']);
            $kept[] = $group->id;
        }

        $reception->groups()->whereKeyNot($kept)->delete();
    }
}
