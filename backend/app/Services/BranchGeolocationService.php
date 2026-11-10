<?php

namespace App\Services;

use App\Jobs\SuggestBranchLocationJob;
use App\Models\Branch;
use App\Models\Municipality;
use App\Models\TransportRoute;
use App\Models\User;
use App\Policies\BranchGeolocationPolicy;
use App\Services\Geo\CachedGeocoder;
use App\Services\Geo\Contracts\Geocoder;
use App\Services\Geo\Data\GeocodeCandidate;
use App\Services\Geo\Data\GeocodeQuery;
use App\Services\Geo\Data\GeoPoint;
use App\Services\Geo\Exceptions\GeoException;
use App\Services\Geo\Exceptions\GeoServiceBusy;
use App\Services\Geo\GeoMath;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Spec 012b (US1, FR-001 a FR-007, research R6): ubicación de la sede.
 *
 *   - `suggest()`: pide la sugerencia para la dirección GUARDADA; nunca
 *     confirma (SC-006). NONE -> PENDING; una CONFIRMED sigue vigente;
 *   - `confirm()`: ÚNICA vía hacia CONFIRMED, con una persona; escribe solo
 *     la lista blanca de columnas de ubicación (`forceFill`). Revisión
 *     2026-11-10: si el centro del municipio no está en caché lo busca ANTES
 *     del candado (throttle y caché); si el buscador falla o está ocupado,
 *     la advertencia queda UNVERIFIED y la confirmación sigue (SC-004);
 *   - `resetForAddressChange()` (FR-004): CONFIRMED -> PENDING, conserva el
 *     punto como "anterior, no vigente" (P1) y limpia la sugerencia;
 *   - advertencias de FR-007 con `GeoMath`; centro del municipio (P5)
 *     geocodificado al vuelo y en caché un año.
 *
 * Toda escritura sube `location_version` (409 con `expected_location_version`).
 */
class BranchGeolocationService
{
    public const FAR_FROM_MUNICIPALITY_KM = 50;

    private const MUNICIPALITY_CACHE_DAYS = 365;

    public function __construct(
        private readonly Geocoder $geocoder,
        private readonly BranchGeolocationPolicy $policy,
    ) {}

    public static function municipalityCacheKey(int $municipalityId): string
    {
        return 'geo:'.app(Geocoder::class)->providerKey().':municipality:'.$municipalityId;
    }

    /**
     * Sugerencia individual sincrónica (US1-1, US1-3). Pasa por el throttle
     * global (R3) y la caché.
     *
     * @return array<string, mixed>
     */
    public function suggest(Branch $branch, User $actor, int $expectedVersion): array
    {
        $this->assertVersion($branch, $expectedVersion);
        $this->assertNotBlockedByOwner($branch, $actor);
        $query = $this->queryFor($branch);

        if ($query === null) {
            throw ValidationException::withMessages(['address' => ['La sede no tiene dirección o municipio: complétela o marque el punto a mano.']]);
        }

        $candidates = $this->geocoder->search($query);
        $this->logCacheHit($branch);

        $branch = DB::transaction(function () use ($branch, $actor, $expectedVersion, $candidates) {
            $locked = Branch::query()->whereKey($branch->id)->lockForUpdate()->firstOrFail();
            $this->assertVersion($locked, $expectedVersion);
            $this->assertNotBlockedByOwner($locked, $actor);
            $this->writeSuggestion($locked, $candidates[0] ?? null);

            return $locked;
        });

        $first = $candidates[0] ?? null;

        return [
            'candidates' => array_map(fn (GeocodeCandidate $candidate) => [
                'latitude' => $candidate->latitude, 'longitude' => $candidate->longitude, 'label' => $candidate->label,
                'precision' => $candidate->precision, 'approximate' => $candidate->isApproximate(),
            ], $candidates),
            'location' => $branch->locationPayload(),
            'suggested' => self::suggestedPayload($branch),
            'warnings' => $first === null ? [] : $this->warningsFor($branch, new GeoPoint($first->latitude, $first->longitude), allowLookup: false),
            'location_version' => $branch->location_version,
        ];
    }

    /**
     * Sugerencia en segundo plano (job individual o lote). Nunca confirma.
     *
     * B2 (revisión de seguridad 2026-11-10): el buscador se consulta FUERA del
     * candado; dentro, si la sede ya quedó CONFIRMED o su dirección cambió
     * desde que se armó la consulta, no se escribe nada (ni la sugerencia ni
     * el FAILED de una caída).
     *
     * @return array{status: string, from_cache: bool}|null null si la sede no tiene dirección o se saltó
     */
    public function suggestInBackground(Branch $branch): ?array
    {
        $query = $this->queryFor($branch);

        if ($query === null) {
            return null;
        }

        $signature = $branch->addressSignature();

        try {
            $candidates = $this->geocoder->search($query);
        } catch (GeoServiceBusy $busy) {
            throw $busy;
        } catch (GeoException $exception) {
            DB::transaction(function () use ($branch, $signature) {
                $locked = $this->lockForBackgroundWrite($branch->id, $signature);
                $locked?->forceFill([
                    'location_suggestion_status' => Branch::SUGGESTION_FAILED,
                    'location_suggested_at' => now(),
                ])->save();
            });

            throw $exception;
        }

        $fromCache = $this->logCacheHit($branch);

        $written = DB::transaction(function () use ($branch, $candidates, $signature) {
            $locked = $this->lockForBackgroundWrite($branch->id, $signature);

            if ($locked === null) {
                return false;
            }

            $this->writeSuggestion($locked, $candidates[0] ?? null);

            return true;
        });

        if (! $written) {
            return null;
        }

        return ['status' => $candidates === [] ? Branch::SUGGESTION_NOT_FOUND : Branch::SUGGESTION_FOUND, 'from_cache' => $fromCache];
    }

    /**
     * B2: la sede bajo `lockForUpdate()`, o null si ya no corresponde escribir
     * una sugerencia en segundo plano (no existe, quedó CONFIRMED o cambió la
     * dirección desde que se armó la consulta).
     */
    private function lockForBackgroundWrite(int $branchId, string $signature): ?Branch
    {
        $locked = Branch::query()->whereKey($branchId)->lockForUpdate()->first();

        if ($locked === null || $locked->location_status === Branch::LOCATION_CONFIRMED || $locked->addressSignature() !== $signature) {
            return null;
        }

        return $locked;
    }

    /**
     * B4 (revisión de seguridad 2026-11-10): si la respuesta salió de la caché
     * ya no se expone al cliente; queda solo en el log.
     */
    private function logCacheHit(Branch $branch): bool
    {
        $fromCache = $this->geocoder instanceof CachedGeocoder && $this->geocoder->lastResultFromCache();
        Log::debug('Sugerencia de ubicación de sede.', ['branch_id' => $branch->id, 'from_cache' => $fromCache]);

        return $fromCache;
    }

    /**
     * US1-2, FR-002, FR-006, FR-007. Única vía hacia CONFIRMED (SC-006).
     *
     * @return array{branch: Branch, previous: array{latitude: float|null, longitude: float|null, status: string}}
     */
    public function confirm(Branch $branch, User $actor, float $latitude, float $longitude, int $expectedVersion, bool $acknowledgeWarnings): array
    {
        $this->assertVersion($branch, $expectedVersion);
        $this->assertNotBlockedByOwner($branch, $actor);
        $this->assertWarningsAcknowledged($branch, new GeoPoint($latitude, $longitude), $acknowledgeWarnings);

        $result = DB::transaction(function () use ($branch, $actor, $latitude, $longitude, $expectedVersion) {
            $locked = Branch::query()->whereKey($branch->id)->lockForUpdate()->firstOrFail();
            $this->assertVersion($locked, $expectedVersion);
            $this->assertNotBlockedByOwner($locked, $actor);

            $previous = ['latitude' => $locked->latitude, 'longitude' => $locked->longitude, 'status' => $locked->location_status];
            $this->writeConfirmation($locked, $actor, $latitude, $longitude);

            return ['branch' => $locked, 'previous' => $previous];
        });

        $this->recalculateRoutesUsing($result['branch'], $actor);

        return $result;
    }

    /**
     * `POST /branches` con `location` (contracts): la sede nace CONFIRMED con
     * el creador como confirmador. Las advertencias se validan ANTES de crear.
     */
    public function confirmOnCreate(Branch $branch, User $actor, float $latitude, float $longitude): void
    {
        $this->writeConfirmation($branch, $actor, $latitude, $longitude);
    }

    /**
     * FR-004 / US1-4 (P1): cambió la dirección. Una CONFIRMED pasa a PENDING
     * y conserva su punto como "anterior, no vigente"; se limpia la sugerencia
     * vieja. Lo llama `BranchController::update()` dentro de su transacción.
     */
    public function resetForAddressChange(Branch $branch): void
    {
        $branch->forceFill([
            'location_status' => $branch->location_status === Branch::LOCATION_CONFIRMED ? Branch::LOCATION_PENDING : $branch->location_status,
            'suggested_latitude' => null,
            'suggested_longitude' => null,
            'location_suggestion_status' => null,
            'location_suggestion_precision' => null,
            'location_suggested_at' => null,
            'location_version' => $branch->location_version + 1,
        ])->save();
    }

    public static function dispatchSuggestion(Branch $branch): void
    {
        SuggestBranchLocationJob::dispatch($branch->id)->afterCommit();
    }

    /**
     * Advertencias de FR-007 (R6.3/R6.4). `allowLookup`: puede geocodificar
     * el centro del municipio (abrir el panel, confirmar, crear con ubicación);
     * `suggest` solo lee la caché.
     *
     * @return list<array{code: string, message: string, distance_km?: float}>
     */
    public function warningsFor(Branch|array $context, GeoPoint $point, bool $allowLookup): array
    {
        $municipalityId = $context instanceof Branch ? $context->municipality_id : ($context['municipality_id'] ?? null);
        $warnings = [];

        if (! GeoMath::isInsideColombia($point)) {
            $warnings[] = ['code' => 'OUTSIDE_COLOMBIA', 'message' => 'El punto está fuera de Colombia.'];
        }

        if ($municipalityId === null) {
            return $warnings;
        }

        $municipality = Municipality::query()->with('department:id,name')->find($municipalityId);
        $center = $municipality === null ? null : $this->municipalityCenter($municipality, $allowLookup);

        if ($center === null) {
            $warnings[] = ['code' => 'MUNICIPALITY_DISTANCE_UNVERIFIED', 'message' => 'No se pudo verificar la distancia al municipio de la sede.'];

            return $warnings;
        }

        $distance = round(GeoMath::haversineKm($center, $point), 1);

        if ($distance > self::FAR_FROM_MUNICIPALITY_KM) {
            $warnings[] = ['code' => 'FAR_FROM_MUNICIPALITY', 'distance_km' => $distance, 'message' => sprintf('El punto está a %s km de %s.', number_format($distance, 0, ',', '.'), $municipality->name)];
        }

        return $warnings;
    }

    /**
     * P5: punto de referencia del municipio, "municipio, departamento,
     * Colombia" geocodificado al vuelo, con el mismo throttle, en caché un año.
     * Si no se puede obtener, null (el mapa centra en el valor por defecto).
     */
    public function municipalityCenter(Municipality $municipality, bool $allowLookup): ?GeoPoint
    {
        $key = self::municipalityCacheKey($municipality->id);
        $cached = Cache::get($key);

        if (is_array($cached)) {
            return new GeoPoint((float) $cached['latitude'], (float) $cached['longitude']);
        }

        if (! $allowLookup) {
            return null;
        }

        try {
            $municipality->loadMissing('department:id,name');
            $candidates = $this->geocoder->search(new GeocodeQuery(null, $municipality->name, $municipality->department?->name));
        } catch (GeoException) {
            return null;
        }

        if ($candidates === []) {
            return null;
        }

        $center = new GeoPoint($candidates[0]->latitude, $candidates[0]->longitude);
        Cache::put($key, $center->toArray(), now()->addDays(self::MUNICIPALITY_CACHE_DAYS));

        return $center;
    }

    /**
     * Panel de ubicación (GET /branches/{branch}/location, contracts).
     *
     * @return array<string, mixed>
     */
    public function present(Branch $branch, User $actor, bool $allowLookup = true): array
    {
        $branch->loadMissing(['municipality.department:id,name', 'department:id,name', 'locationConfirmedBy:id,person_id', 'locationConfirmedBy.person:id,full_name', 'locationConfirmedByOrganization:id,legal_name']);

        $canManage = $this->policy->manage($actor, $branch);
        $blockedReason = $this->policy->blockedReason($actor, $branch);
        $canConfirm = $canManage && $blockedReason === null;
        $isOwnerViewer = $actor->isPlatformStaff() || (int) $actor->tenant_organization_id === (int) $branch->organization_id;
        $isPrevious = $branch->location_status === Branch::LOCATION_PENDING && $branch->latitude !== null && $canConfirm;

        $location = $branch->locationPayload();

        if ($isPrevious) {
            $location = ['status' => Branch::LOCATION_PENDING, 'latitude' => (float) $branch->latitude, 'longitude' => (float) $branch->longitude];
        }

        $confirmed = null;

        if ($branch->location_confirmed_at !== null) {
            // M1 (revisión de seguridad 2026-11-10): la razón social de quien
            // confirmó revelaría qué otra organización atiende al mismo
            // Generador. Solo la ven la dueña, el staff o la propia
            // organización que confirmó; a las demás, solo `by_owner`.
            $isConfirmerViewer = $branch->location_confirmed_by_organization_id !== null
                && (int) $actor->tenant_organization_id === (int) $branch->location_confirmed_by_organization_id;

            $confirmed = [
                'at' => $branch->location_confirmed_at->toJSON(),
                ...($isOwnerViewer || $isConfirmerViewer ? ['organization' => $branch->locationConfirmedByOrganization?->only(['id', 'legal_name'])] : []),
                'by_owner' => $branch->location_confirmed_by_organization_id !== null && (int) $branch->location_confirmed_by_organization_id === (int) $branch->organization_id,
            ];

            if ($isOwnerViewer) {
                $confirmed = ['at' => $confirmed['at'], 'by' => $branch->locationConfirmedBy === null ? null : [
                    'id' => $branch->locationConfirmedBy->id,
                    'name' => $branch->locationConfirmedBy->person?->full_name,
                ], ...array_slice($confirmed, 1)];
            }
        }

        $municipality = $branch->municipality;
        $center = $municipality === null ? null : $this->municipalityCenter($municipality, $allowLookup);

        return [
            'branch_id' => $branch->id,
            'address' => $branch->address,
            'municipality' => $municipality?->only(['id', 'name']),
            'department' => ($branch->department ?? $municipality?->department)?->only(['id', 'name']),
            'location' => $location,
            'is_previous_location' => $isPrevious,
            'suggested' => self::suggestedPayload($branch),
            'source' => $branch->location_source,
            'confirmed' => $confirmed,
            'municipality_center' => $center?->toArray(),
            'location_version' => $branch->location_version,
            'can_confirm' => $canConfirm,
            'can_suggest' => $canConfirm,
            'blocked_reason' => $blockedReason,
            'attribution' => $this->geocoder->attribution(),
        ];
    }

    /**
     * `precision`/`approximate` (hallazgo web 2026-11-10): una sugerencia
     * `MUNICIPALITY` es solo el centro del municipio o de la ciudad; se
     * muestra como referencia y la UI pide mover el punto.
     *
     * @return array{latitude: float, longitude: float, suggested_at: string|null, status: string|null, precision: string|null, approximate: bool}|null
     */
    public static function suggestedPayload(Branch $branch): ?array
    {
        if ($branch->location_suggestion_status === null && $branch->suggested_latitude === null) {
            return null;
        }

        return [
            'latitude' => $branch->suggested_latitude,
            'longitude' => $branch->suggested_longitude,
            'suggested_at' => $branch->location_suggested_at?->toJSON(),
            'status' => $branch->location_suggestion_status,
            'precision' => $branch->location_suggestion_precision,
            'approximate' => GeocodeCandidate::isApproximatePrecision($branch->location_suggestion_precision),
        ];
    }

    /**
     * FR-007 en el alta (contracts "POST /branches"): mismas advertencias de
     * `confirm`, 422 si no se aceptan.
     *
     * @param  array<string, mixed>  $context  `municipality_id`
     */
    public function assertWarningsAcknowledged(Branch|array $context, GeoPoint $point, bool $acknowledged): void
    {
        // Revisión 2026-11-10: con `allowLookup: false` nunca se detectaba
        // FAR_FROM_MUNICIPALITY sin el centro en caché. Se busca (mismo
        // throttle y caché); una caída u ocupado deja UNVERIFIED, sin 503.
        $warnings = $this->warningsFor($context, $point, allowLookup: true);

        if ($warnings === [] || $acknowledged) {
            return;
        }

        throw new HttpResponseException(response()->json([
            'message' => 'Revise las advertencias de la ubicación antes de confirmarla.',
            'errors' => ['location' => array_column($warnings, 'message')],
            'location' => ['warnings' => $warnings],
        ], 422));
    }

    private function writeSuggestion(Branch $branch, ?GeocodeCandidate $first): void
    {
        $attributes = [
            'location_suggested_at' => now(),
            'location_suggestion_status' => $first === null ? Branch::SUGGESTION_NOT_FOUND : Branch::SUGGESTION_FOUND,
            'location_suggestion_provider' => $this->geocoder->providerKey(),
            'location_suggestion_precision' => $first?->precision,
            'location_version' => $branch->location_version + 1,
        ];

        if ($first !== null) {
            $attributes['suggested_latitude'] = round($first->latitude, 7);
            $attributes['suggested_longitude'] = round($first->longitude, 7);

            // SC-006: NONE -> PENDING; nunca CONFIRMED.
            if ($branch->location_status === Branch::LOCATION_NONE) {
                $attributes['location_status'] = Branch::LOCATION_PENDING;
            }
        }

        $branch->forceFill($attributes)->save();
    }

    private function writeConfirmation(Branch $branch, User $actor, float $latitude, float $longitude): void
    {
        $matchesSuggestion = $branch->suggested_latitude !== null && $branch->suggested_longitude !== null
            && abs((float) $branch->suggested_latitude - $latitude) <= 1e-6
            && abs((float) $branch->suggested_longitude - $longitude) <= 1e-6;

        $branch->forceFill([
            'latitude' => round($latitude, 7),
            'longitude' => round($longitude, 7),
            'location_status' => Branch::LOCATION_CONFIRMED,
            'location_source' => $matchesSuggestion ? Branch::SOURCE_SUGGESTED : Branch::SOURCE_MANUAL,
            'location_confirmed_by' => $actor->id,
            'location_confirmed_by_organization_id' => $actor->tenant_organization_id,
            'location_confirmed_at' => now(),
            'location_version' => $branch->location_version + 1,
        ])->save();
    }

    private function queryFor(Branch $branch): ?GeocodeQuery
    {
        if (trim((string) $branch->address) === '' || $branch->municipality_id === null) {
            return null;
        }

        $branch->loadMissing(['municipality:id,name,department_id', 'municipality.department:id,name', 'department:id,name']);

        return new GeocodeQuery(
            $branch->address,
            $branch->municipality?->name,
            ($branch->department ?? $branch->municipality?->department)?->name,
        );
    }

    private function assertVersion(Branch $branch, int $expectedVersion): void
    {
        if ($expectedVersion !== (int) $branch->location_version) {
            throw new HttpResponseException(response()->json([
                'message' => 'La ubicación de la sede cambió mientras la revisaba. Recárguela e intente de nuevo.',
                'location_version' => (int) $branch->location_version,
            ], 409));
        }
    }

    /** FR-006 "prevalece": la confirmación de la dueña bloquea a la programadora. */
    private function assertNotBlockedByOwner(Branch $branch, User $actor): void
    {
        if ($this->policy->blockedReason($actor, $branch) !== null) {
            throw new HttpResponseException(response()->json([
                'message' => 'La ubicación la confirmó la organización dueña de la sede; solo ella puede cambiarla.',
                'code' => 'LOCATION_CONFIRMED_BY_OWNER',
                'location_version' => (int) $branch->location_version,
            ], 409));
        }
    }

    /**
     * T072 (contracts "Efecto en recorridos"): los recorridos BOR/CONF/EJEC
     * que usan la sede como base, recolección o planta recalculan sus km, sin
     * subir su versión (R4).
     *
     * M3 (revisión de seguridad 2026-11-10): el recálculo ya no es silencioso
     * para las demás organizaciones. Sus recorridos afectados quedan con
     * `branch_location_changed_at` (aviso `BRANCH_LOCATION_CHANGED` en el
     * detalle); los de la organización que confirmó, no.
     *
     * Revisión 2026-11-10: también lo llama `BranchController::update()` cuando
     * una sede CONFIRMED vuelve a PENDING por un cambio de dirección; sin punto
     * confirmado, `RouteKmService::invalidate()` vacía sus tramos CALCULATED.
     */
    public function recalculateRoutesUsing(Branch $branch, User $actor): void
    {
        $routeIds = TransportRoute::query()
            ->trips()
            ->whereHas('transportStatus', fn ($query) => $query->whereIn('code', ['BOR', 'CONF', 'EJEC']))
            ->where(fn ($query) => $query
                ->where('start_branch_id', $branch->id)
                ->orWhereHas('stops', fn ($query) => $query->where('unload_branch_id', $branch->id))
                ->orWhereHas('stops.transportSchedule', fn ($query) => $query->where('source_branch_id', $branch->id)))
            ->pluck('id');

        if ($routeIds->isNotEmpty()) {
            TransportRoute::query()
                ->whereIn('id', $routeIds)
                ->when($actor->tenant_organization_id !== null, fn ($query) => $query->where('organization_id', '!=', $actor->tenant_organization_id))
                ->toBase()
                ->update(['branch_location_changed_at' => now()]);
        }

        // Revisión 2026-11-10 [Media]: se cobra a la organización que confirma
        // (staff sin organización: a la dueña del recorrido) y se agrupa por sede.
        foreach ($routeIds as $routeId) {
            app(RouteKmService::class)->recalculateWithoutBump((int) $routeId, $actor->tenant_organization_id === null ? null : (int) $actor->tenant_organization_id, (int) $branch->id);
        }
    }
}
