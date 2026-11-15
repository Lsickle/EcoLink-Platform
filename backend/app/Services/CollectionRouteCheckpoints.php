<?php

namespace App\Services;

use App\Models\ManifestLoad;
use App\Models\TransportRoute;
use App\Models\TransportRouteCheckpoint;
use App\Models\TransportRouteStop;
use App\Models\UnloadReception;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Spec 014 (US1, T018, research R3/R4, CU-035.5, CU-037.3): marcas de paso
 * del recorrido -- salida del punto de inicio, llegada y salida de cada
 * punto. La hora es SIEMPRE la del servidor (RN-186) y la marca no se edita
 * ni se borra (RN-187, trigger de la tabla).
 *
 * Orden estricto EN cada punto (aclaración 4): llegada -> resultado
 * (Recogido / No recogido / Descargado) -> salida; en un PICKUP Recogido la
 * salida exige el manifiesto firmado (FR-008). No hay orden ENTRE puntos.
 * La salida del último punto que cuenta finaliza el recorrido (FR-010).
 *
 * Cada acción: transacción, `lockForUpdate()` del recorrido (versión, 409)
 * y de la parada. T061a (I1): la llegada y la salida de un punto no miran
 * `expected_version` -- se validan contra el estado real bajo el lock, y una
 * marca ya existente responde 422 `ALREADY_RECORDED` con su hora, también
 * desde una pestaña desactualizada. La anulación sí conserva el 409.
 */
class CollectionRouteCheckpoints
{
    /** R3: puntos que no llevan marcas ni cuentan para finalizar, salvo con llegada vigente (aclaraciones 21 y 23). */
    private const STATUSES_WITHOUT_CHECKPOINTS = [TransportRouteStop::STATUS_SKIPPED, TransportRouteStop::STATUS_CANCELLED];

    /** Resultados que habilitan la salida (FR-007). */
    private const OUTCOME_STATUSES = [TransportRouteStop::STATUS_COLLECTED, TransportRouteStop::STATUS_NOT_COLLECTED, TransportRouteStop::STATUS_UNLOADED];

    /**
     * FR-001 / CU-035.5: salida del punto de inicio. Se llama desde
     * `CollectionRouteExecution::start` dentro de su transacción, con el
     * recorrido ya bloqueado.
     */
    public static function recordStartDeparture(TransportRoute $lockedRoute, User $actor): TransportRouteCheckpoint
    {
        $existing = self::activeCheckpoint($lockedRoute, null, TransportRouteCheckpoint::TYPE_DEPARTURE);

        if ($existing !== null) {
            throw self::alreadyRecorded($existing, 'route', 'La salida del punto de inicio');
        }

        return self::record($lockedRoute, null, TransportRouteCheckpoint::TYPE_DEPARTURE, $actor);
    }

    /** FR-002, FR-005, FR-009 / CU-037.3: "Registrar llegada". */
    public static function arrive(TransportRoute $route, TransportRouteStop $stop, int $expectedVersion, User $actor): TransportRoute
    {
        return DB::transaction(function () use ($route, $stop, $actor) {
            $locked = self::lockIgnoringVersion($route);
            self::assertExecuting($locked);
            $stop = self::lockStop($locked, $stop);

            $existing = self::activeCheckpoint($locked, $stop, TransportRouteCheckpoint::TYPE_ARRIVAL);

            if ($existing !== null) {
                throw self::alreadyRecorded($existing, 'stop', 'La llegada');
            }

            if ($stop->execution_status !== TransportRouteStop::STATUS_PENDING) {
                throw CollectionRouteCheckpointRejected::because(CollectionRouteCheckpointRejected::STOP_NOT_PENDING, 'stop', 'Este punto ya tiene resultado o se omitió; no admite llegada.');
            }

            self::record($locked, $stop, TransportRouteCheckpoint::TYPE_ARRIVAL, $actor);
            self::bumpVersion($locked, $actor);

            return $locked->fresh();
        });
    }

    /** FR-002, FR-005, FR-007, FR-008, FR-010 / CU-035.5: "Registrar salida" de un punto. */
    public static function depart(TransportRoute $route, TransportRouteStop $stop, int $expectedVersion, User $actor): TransportRoute
    {
        return DB::transaction(function () use ($route, $stop, $actor) {
            $locked = self::lockIgnoringVersion($route);
            self::assertExecuting($locked);
            $stop = self::lockStop($locked, $stop);

            $existing = self::activeCheckpoint($locked, $stop, TransportRouteCheckpoint::TYPE_DEPARTURE);

            if ($existing !== null) {
                throw self::alreadyRecorded($existing, 'stop', 'La salida');
            }

            // Aclaraciones 21 y 23 (T023a, T023b): un punto SKIPPED o CANCELLED
            // con llegada vigente sí acepta la salida, sin exigir resultado;
            // sin llegada, ninguno de los dos lleva marcas.
            $closedAfterArrival = in_array($stop->execution_status, self::STATUSES_WITHOUT_CHECKPOINTS, true) && self::hasActiveArrival($stop);

            if (in_array($stop->execution_status, self::STATUSES_WITHOUT_CHECKPOINTS, true) && ! $closedAfterArrival) {
                throw CollectionRouteCheckpointRejected::because(CollectionRouteCheckpointRejected::STOP_NOT_PENDING, 'stop', 'Este punto se omitió o se canceló; no lleva marcas.');
            }

            self::assertArrived($stop);

            // Spec 015 (aclaración 8, FR-014a): un descargue sale solo con la recepción CLOSED.
            if (! $closedAfterArrival && $stop->stop_type === TransportRouteStop::TYPE_UNLOAD && $stop->execution_status === TransportRouteStop::STATUS_PENDING) {
                self::assertReceptionClosed($stop);
            }

            if (! $closedAfterArrival && ! in_array($stop->execution_status, self::OUTCOME_STATUSES, true)) {
                // Revisión spec 015 (hallazgo 9): en un descargue ya no hay
                // "Descargado"; se registra la recepción (FR-016).
                throw CollectionRouteCheckpointRejected::because(CollectionRouteCheckpointRejected::OUTCOME_REQUIRED, 'stop', $stop->stop_type === TransportRouteStop::TYPE_UNLOAD
                    ? 'Registre el descargue (recepción) de este punto antes de registrar la salida.'
                    : 'Marque Recogido o No recogido antes de registrar la salida.');
            }

            if ($stop->isPickup() && $stop->execution_status === TransportRouteStop::STATUS_COLLECTED) {
                self::assertManifestSigned($stop);
            }

            $departure = self::record($locked, $stop, TransportRouteCheckpoint::TYPE_DEPARTURE, $actor);

            if (self::allStopsDeparted($locked)) {
                // FR-010 (aclaración 8): la salida del último punto finaliza, con su hora.
                CollectionRouteExecution::completeRoute($locked, $actor, $departure->recorded_at);
            } else {
                self::bumpVersion($locked, $actor);
            }

            return $locked->fresh();
        });
    }

    /**
     * FR-014 a FR-018 / research R5 (US4): anula una marca vigente con motivo.
     * La marca no se borra ni se edita (RN-187): solo se llenan `voided_*`
     * una vez (trigger). Anular la salida del inicio NO revierte el estado
     * (FR-018); después el botón correspondiente vuelve a aceptar la marca.
     */
    public static function void(TransportRoute $route, TransportRouteCheckpoint $checkpoint, User $actor, string $reason, int $expectedVersion): TransportRoute
    {
        return DB::transaction(function () use ($route, $checkpoint, $actor, $reason, $expectedVersion) {
            $locked = CollectionRouteEditor::lockAndCheckVersion($route, $expectedVersion);

            if (in_array($locked->statusCode(), ['FIN', 'CANC'], true)) {
                throw CollectionRouteCheckpointRejected::because(CollectionRouteCheckpointRejected::ROUTE_CLOSED, 'checkpoint', 'El recorrido está Finalizado o Cancelado; sus marcas ya no se anulan.');
            }

            $checkpoint = TransportRouteCheckpoint::query()->whereKey($checkpoint->id)->where('transport_route_id', $locked->id)->lockForUpdate()->first();
            abort_if($checkpoint === null, 404);

            if ($checkpoint->isVoided()) {
                throw CollectionRouteCheckpointRejected::because(CollectionRouteCheckpointRejected::ALREADY_VOIDED, 'checkpoint', 'Esta marca ya está anulada.');
            }

            $later = self::laterActiveCheckpoint($checkpoint);

            if ($later !== null) {
                throw CollectionRouteCheckpointRejected::because(
                    CollectionRouteCheckpointRejected::LATER_CHECKPOINT_EXISTS,
                    'checkpoint',
                    'Hay una marca posterior en el recorrido; anúlela primero.',
                    ['later_checkpoint' => [
                        'id' => $later->id,
                        'checkpoint_type' => $later->checkpoint_type,
                        'transport_route_stop_id' => $later->transport_route_stop_id,
                        'recorded_at' => $later->recorded_at->toJSON(),
                    ]],
                );
            }

            if ($checkpoint->checkpoint_type === TransportRouteCheckpoint::TYPE_ARRIVAL && $checkpoint->transport_route_stop_id !== null) {
                $stop = TransportRouteStop::query()->whereKey($checkpoint->transport_route_stop_id)->where('transport_route_id', $locked->id)->lockForUpdate()->firstOrFail();
                self::assertArrivalVoidable($stop);
            }

            $checkpoint->forceFill(['voided_at' => now(), 'voided_by' => $actor->id, 'void_reason' => $reason])->save();
            self::bumpVersion($locked, $actor);

            return $locked->fresh();
        });
    }

    /**
     * FR-018: con el recorrido ya En ruta (EJEC) y la salida del inicio
     * anulada, "Registrar salida" del inicio vuelve a registrar SOLO la marca:
     * sin transición ni cambio de `started_at`. Con la salida vigente, 422
     * `ALREADY_RECORDED`. Se llama desde `CollectionRouteExecution::start`
     * con el recorrido bloqueado.
     */
    public static function reRecordStartDeparture(TransportRoute $lockedRoute, User $actor): TransportRoute
    {
        self::recordStartDeparture($lockedRoute, $actor);
        self::bumpVersion($lockedRoute, $actor);

        return $lockedRoute->fresh();
    }

    /**
     * Contracts §2 (`can_void`): la marca vigente que va de última en el
     * recorrido (por `recorded_at`, desempate por `id`, research R5) es la
     * única que puede anularse; el resto de reglas las mira el llamador.
     */
    public static function laterActiveCheckpoint(TransportRouteCheckpoint $checkpoint): ?TransportRouteCheckpoint
    {
        return TransportRouteCheckpoint::query()
            ->where('transport_route_id', $checkpoint->transport_route_id)
            ->whereKeyNot($checkpoint->id)
            ->active()
            ->where(fn ($query) => $query
                ->where('recorded_at', '>', $checkpoint->recorded_at)
                ->orWhere(fn ($tie) => $tie->where('recorded_at', $checkpoint->recorded_at)->where('id', '>', $checkpoint->id)))
            ->orderByDesc('recorded_at')->orderByDesc('id')
            ->first();
    }

    /**
     * FR-016 (aclaración 10): la llegada a un PICKUP con manifiesto no anulado
     * se corrige con "Corregir" (RN-195); la de un punto con resultado
     * (Recogido, No recogido, Descargado) no se anula.
     */
    private static function assertArrivalVoidable(TransportRouteStop $stop): void
    {
        if ($stop->isPickup()) {
            $manifest = ManifestLoad::query()
                ->where('transport_schedule_id', $stop->transport_schedule_id)
                ->where('is_active', true)
                ->with('manifestStatus:id,code,name')
                ->first();

            if ($manifest !== null) {
                throw CollectionRouteCheckpointRejected::because(
                    CollectionRouteCheckpointRejected::MANIFEST_EXISTS,
                    'checkpoint',
                    "La llegada ya está en el manifiesto {$manifest->manifest_number}; use Corregir.",
                    ['manifest_load' => ['id' => $manifest->id, 'manifest_number' => $manifest->manifest_number, 'status' => $manifest->manifestStatus?->only(['code', 'name'])]],
                );
            }
        }

        if (in_array($stop->execution_status, self::OUTCOME_STATUSES, true)) {
            throw CollectionRouteCheckpointRejected::because(CollectionRouteCheckpointRejected::OUTCOME_EXISTS, 'checkpoint', 'Este punto ya tiene resultado; su llegada no se anula.');
        }

        // Spec 015 (ajuste): en un descargue con la recepción ya declarada, la
        // llegada entra en lo declarado y en el snapshot del MDE; no se anula.
        if ($stop->stop_type === TransportRouteStop::TYPE_UNLOAD) {
            $status = UnloadReception::query()->where('transport_route_stop_id', $stop->id)->value('status');

            if ($status !== null && $status !== UnloadReception::STATUS_OPEN) {
                throw CollectionRouteCheckpointRejected::because(
                    CollectionRouteCheckpointRejected::RECEPTION_EXISTS,
                    'checkpoint',
                    'El descargue de este punto ya se declaró; su llegada no se anula.',
                    ['reception_status' => $status],
                );
            }
        }
    }

    /**
     * Spec 015 (aclaración 8, FR-014a, contracts §1 "Salida del punto"): 422
     * RECEPTION_NOT_CLOSED con el estado de la recepción y lo que falta:
     *   - DECLARATION: falta declarar lo que se descarga (sin recepción u OPEN);
     *   - PLANT_WEIGHT: en PLATFORM, falta el peso de la planta;
     *   - SIGNATURES: en PLATFORM, faltan las firmas del manifiesto;
     *   - RECEIPT: en EXTERNAL, falta registrar lo descargado y el comprobante.
     */
    private static function assertReceptionClosed(TransportRouteStop $stop): void
    {
        $reception = UnloadReception::query()->where('transport_route_stop_id', $stop->id)->first();

        if ($reception !== null && $reception->isClosed()) {
            return;
        }

        [$missing, $message] = match (true) {
            $reception === null || $reception->status === UnloadReception::STATUS_OPEN => ['DECLARATION', 'falta declarar lo que se descarga en este punto'],
            ! $reception->isPlatform() => ['RECEIPT', 'falta el comprobante y registrar lo descargado'],
            $reception->status === UnloadReception::STATUS_DECLARED => ['PLANT_WEIGHT', 'falta el peso de la planta'],
            default => ['SIGNATURES', 'faltan las firmas del manifiesto de descargue'],
        };

        throw CollectionRouteCheckpointRejected::because(
            CollectionRouteCheckpointRejected::RECEPTION_NOT_CLOSED,
            'stop',
            "No puede salir de este punto todavía: {$message}.",
            ['reception_status' => $reception?->status, 'missing' => [$missing]],
        );
    }

    /**
     * FR-006: Recogido, No recogido y Descargado exigen la llegada vigente
     * (spec 015: en un descargue, la recepción).
     */
    public static function assertArrived(TransportRouteStop $stop): void
    {
        if (! self::hasActiveArrival($stop)) {
            throw CollectionRouteCheckpointRejected::because(CollectionRouteCheckpointRejected::ARRIVAL_REQUIRED, 'stop', 'Registre primero la llegada a este punto.');
        }
    }

    private static function hasActiveArrival(TransportRouteStop $stop): bool
    {
        return TransportRouteCheckpoint::query()
            ->where('transport_route_stop_id', $stop->id)
            ->where('checkpoint_type', TransportRouteCheckpoint::TYPE_ARRIVAL)
            ->active()
            ->exists();
    }

    /**
     * FR-009: En ruta = estado EJEC con la salida del inicio vigente. Spec 014
     * (US5): también la usa `CollectionStopAdditionalWaste`.
     */
    public static function assertExecuting(TransportRoute $route): void
    {
        if ($route->statusCode() !== 'EJEC' || self::activeCheckpoint($route, null, TransportRouteCheckpoint::TYPE_DEPARTURE) === null) {
            throw CollectionRouteCheckpointRejected::because(CollectionRouteCheckpointRejected::ROUTE_NOT_EXECUTING, 'status', 'El recorrido debe estar En ruta (con la salida del punto de inicio registrada).');
        }
    }

    /** La parada es de ESTE recorrido (404 si no). */
    private static function lockStop(TransportRoute $route, TransportRouteStop $stop): TransportRouteStop
    {
        $locked = TransportRouteStop::query()->whereKey($stop->id)->where('transport_route_id', $route->id)->lockForUpdate()->first();

        abort_if($locked === null, 404);

        return $locked;
    }

    /**
     * FR-008 (US1-5): el manifiesto vigente de la recolección está Firmado
     * (o En tránsito, mismo criterio que RN-193 en el descargue).
     */
    private static function assertManifestSigned(TransportRouteStop $stop): void
    {
        $manifest = ManifestLoad::query()
            ->where('transport_schedule_id', $stop->transport_schedule_id)
            ->where('is_active', true)
            ->with('manifestStatus:id,code,name')
            ->first();

        if ($manifest?->isSignedForTransport()) {
            return;
        }

        if ($manifest === null) {
            throw CollectionRouteCheckpointRejected::because(CollectionRouteCheckpointRejected::MANIFEST_NOT_SIGNED, 'manifest', 'Esta recolección no tiene manifiesto de cargue; genérelo y fírmelo antes de registrar la salida.', ['manifest_load' => null]);
        }

        $status = $manifest->manifestStatus?->only(['code', 'name']);
        // T049 (revisión de seguridad T048, H7): sin estado (p. ej. catálogo
        // borrado) sigue siendo un 422, no un 500.
        $statusLabel = $status['name'] ?? $status['code'] ?? 'sin estado';

        throw CollectionRouteCheckpointRejected::because(
            CollectionRouteCheckpointRejected::MANIFEST_NOT_SIGNED,
            'manifest',
            "El manifiesto {$manifest->manifest_number} está {$statusLabel}; fírmelo antes de registrar la salida.",
            ['manifest_load' => ['id' => $manifest->id, 'manifest_number' => $manifest->manifest_number, 'status' => $status]],
        );
    }

    /**
     * FR-010 / R3: todos los puntos, salvo SKIPPED y CANCELLED, tienen su
     * salida vigente. Aclaraciones 21 y 23 (T023a, T023b): un SKIPPED o
     * CANCELLED con llegada vigente sí cuenta y exige su salida.
     */
    private static function allStopsDeparted(TransportRoute $route): bool
    {
        return ! TransportRouteStop::query()
            ->where('transport_route_id', $route->id)
            ->where(fn ($query) => $query
                ->whereNotIn('execution_status', self::STATUSES_WITHOUT_CHECKPOINTS)
                ->orWhere(fn ($skipped) => $skipped
                    ->whereIn('execution_status', self::STATUSES_WITHOUT_CHECKPOINTS)
                    ->whereHas('checkpoints', fn ($checkpoints) => $checkpoints->active()->where('checkpoint_type', TransportRouteCheckpoint::TYPE_ARRIVAL))))
            ->whereDoesntHave('checkpoints', fn ($query) => $query->active()->where('checkpoint_type', TransportRouteCheckpoint::TYPE_DEPARTURE))
            ->exists();
    }

    private static function activeCheckpoint(TransportRoute $route, ?TransportRouteStop $stop, string $type): ?TransportRouteCheckpoint
    {
        return TransportRouteCheckpoint::query()
            ->where('transport_route_id', $route->id)
            ->when($stop === null, fn ($query) => $query->whereNull('transport_route_stop_id'), fn ($query) => $query->where('transport_route_stop_id', $stop->id))
            ->where('checkpoint_type', $type)
            ->active()
            ->first();
    }

    /** RN-186: hora del servidor; FR-003: quién y dónde. */
    private static function record(TransportRoute $route, ?TransportRouteStop $stop, string $type, User $actor): TransportRouteCheckpoint
    {
        return TransportRouteCheckpoint::query()->create([
            'tenant_organization_id' => $route->organization_id,
            'transport_route_id' => $route->id,
            'transport_route_stop_id' => $stop?->id,
            'checkpoint_type' => $type,
            'recorded_at' => now(),
            'recorded_by' => $actor->id,
            'source' => TransportRouteCheckpoint::SOURCE_USER,
        ]);
    }

    /** FR-005: "ya registrada a las HH:MM", en hora de Bogotá (FR-027). */
    private static function alreadyRecorded(TransportRouteCheckpoint $existing, string $field, string $what): CollectionRouteCheckpointRejected
    {
        $time = $existing->recorded_at->copy()->timezone('America/Bogota')->format('H:i');

        return CollectionRouteCheckpointRejected::because(
            CollectionRouteCheckpointRejected::ALREADY_RECORDED,
            $field,
            "{$what} ya se registró a las {$time}.",
            ['recorded_at' => $existing->recorded_at->toJSON()],
        );
    }

    /**
     * T061a (I1, contracts §1): bloquea el recorrido sin comparar la versión.
     * Solo para marcas de paso, cuya validez depende del estado bajo el lock
     * y no de lo que vio la pestaña.
     */
    public static function lockIgnoringVersion(TransportRoute $route): TransportRoute
    {
        return TransportRoute::query()->whereKey($route->id)->lockForUpdate()->firstOrFail();
    }

    private static function bumpVersion(TransportRoute $route, User $actor): void
    {
        $route->forceFill(['version' => $route->version + 1, 'updated_by' => $actor->id])->save();
    }
}
