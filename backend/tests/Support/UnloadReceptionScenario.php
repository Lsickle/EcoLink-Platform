<?php

namespace Tests\Support;

use App\Models\Branch;
use App\Models\BranchTreatment;
use App\Models\BusinessRole;
use App\Models\Organization;
use App\Models\OrganizationBusinessRole;
use App\Models\Person;
use App\Models\TransportRoute;
use App\Models\TransportRouteStop;
use App\Models\UnloadReception;
use App\Models\User;
use App\Policies\CollectionRoutePolicy;
use App\Services\UnloadReceptionService;
use App\Services\UnloadTolerance;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;
use LogicException;

/**
 * Spec 015 (T007): ayudantes de la recepción por punto de descargue, escritos
 * contra `contracts/api.md` (los endpoints llegan en T009–T025), sobre el
 * escenario de la 013/014 (`ManifestLoadScenario`).
 *
 *   - Planta de EcoLink: el Gestor G del escenario opera en la plataforma
 *     (`operates_in_platform` por defecto); `plantUser()` da un usuario
 *     OPERACIONES de la organización receptora, con su persona, para pesar y
 *     firmar como receptor (FR-005, aclaración 6).
 *   - Gestor de referencia: `referenceGestor()` crea uno externo con su planta
 *     y su tratamiento; `markAsReference()` vuelve de referencia a una
 *     organización existente (p. ej. G, para la cadena de S hacia P1).
 *   - Transportador: `openReception()`, `declare()`, `uploadReceipt()` y
 *     `externalClose()` (contracts §1). Planta: `listReceptions()`, `show()`,
 *     `weigh()` (contracts §2). Firmas: `signAsReceiver()`, `signAsCarrier()`.
 *   - `unloadStop()`: cierra el descargue completo de un punto con lo
 *     propuesto por defecto (todo lo cargado, recibido = declarado). En
 *     PLATFORM pesa y firma; en EXTERNAL sube un comprobante y cierra.
 *     Reemplazará las llamadas a `POST …/stops/{stop}/unload` (T012).
 *
 * Los tests que la usan deben falsear los discos: `Storage::fake('manifests')`
 * (PDF y firmas del MDE) y `Storage::fake(config('filesystems.default'))`
 * (comprobantes, por `FileController`).
 */
final class UnloadReceptionScenario
{
    /** @var array<int, User> usuario OPERACIONES por organización receptora */
    private array $plantUsers = [];

    private function __construct(private readonly TestCase $test, public readonly ManifestLoadScenario $m) {}

    public static function make(TestCase $test, ?ManifestLoadScenario $scenario = null): self
    {
        return new self($test, $scenario ?? ManifestLoadScenario::make($test));
    }

    /**
     * Usuario OPERACIONES (con `unload_receptions.weigh`) de la organización
     * dueña de la planta, con su persona: firma el MDE como RECEIVER "a su
     * nombre". Uno por organización, reutilizado.
     */
    public function plantUser(Organization|int|null $organization = null): User
    {
        $organizationId = $organization instanceof Organization ? $organization->id : ($organization ?? $this->m->s->gestor->id);

        if (isset($this->plantUsers[$organizationId])) {
            return $this->plantUsers[$organizationId];
        }

        $user = actorWithSeededRoles(['OPERACIONES'], $organizationId);
        $person = Person::factory()->create(['first_name' => 'Rocío', 'last_name' => 'Báscula', 'organization_id' => $organizationId]);
        $user->forceFill(['person_id' => $person->id])->save();

        return $this->plantUsers[$organizationId] = $user->fresh();
    }

    /**
     * Gestor de referencia (no opera en EcoLink, R4) con su planta y un
     * tratamiento habilitado en ella. Su tolerancia se fija con `$tolerance`
     * (NULL = sin configurar, se aplica 0 %).
     *
     * @return array{organization: Organization, plant: Branch, treatment: BranchTreatment}
     */
    public function referenceGestor(?string $tolerance = null): array
    {
        $organization = CollectionRouteScenario::organization('GESTOR');
        $this->markAsReference($organization, $tolerance);
        $plant = Branch::factory()->create(['organization_id' => $organization->id, 'name' => 'Planta externa']);
        $treatment = BranchTreatment::factory()->create(['organization_id' => $organization->id, 'branch_id' => $plant->id]);

        return ['organization' => $organization->fresh(), 'plant' => $plant, 'treatment' => $treatment];
    }

    /** Marca el rol que trata residuos de la organización como de referencia (R4). */
    public function markAsReference(Organization $organization, ?string $tolerance = null): Organization
    {
        $this->treatingRole($organization)->forceFill(['operates_in_platform' => false, 'unload_tolerance_percent' => $tolerance])->save();

        return $organization->fresh();
    }

    /** Fija la tolerancia del gestor (FR-009) directo en la base, sin pasar por el endpoint de US5. */
    public function setTolerance(Organization $organization, ?string $percent): void
    {
        $this->treatingRole($organization)->forceFill(['unload_tolerance_percent' => $percent])->save();
    }

    /**
     * T015+: recoge, firma (RN-193) y sale de A y B en el recorrido de G, y
     * registra la llegada al descargue P1. Deja todo listo para abrir.
     */
    public function loadAll(): self
    {
        foreach ([$this->m->pickupA, $this->m->pickupB] as $stop) {
            $this->m->signBoth($this->m->collect($stop));
            ManifestLoadScenario::departAll($this->test, $this->m->s->gestorUser, $stop);
        }

        ManifestLoadScenario::ensureArrived($this->test, $this->m->unload, $this->m->s->driverUser);

        return $this;
    }

    /**
     * T016+: solo A con `$kg` kg (un grupo de ese peso); B queda No recogido.
     * Registra la llegada al descargue P1.
     */
    public function loadOnlyA(float $kg = 100): self
    {
        $this->m->signBoth($this->m->collect($this->m->pickupA, [$kg]));
        ManifestLoadScenario::departAll($this->test, $this->m->s->gestorUser, $this->m->pickupA);

        $stop = $this->m->pickupB;
        ManifestLoadScenario::ensureArrived($this->test, $stop, $this->m->s->gestorUser);
        $route = $this->m->route->fresh();
        $this->test->actingAs($this->m->s->gestorUser)->postJson("/api/admin/collection-routes/{$route->id}/stops/{$stop->id}/not-collected", [
            'expected_version' => $route->version, 'reason' => 'Sede cerrada.',
        ])->assertOk();
        ManifestLoadScenario::departAll($this->test, $this->m->s->gestorUser, $stop);
        ManifestLoadScenario::ensureArrived($this->test, $this->m->unload, $this->m->s->driverUser);

        return $this;
    }

    /**
     * Contracts §1: `GET …/stops/{stop}/reception`. Registra antes la llegada
     * si falta (la recepción la exige, FR-016). Por defecto, la cuenta del
     * conductor del recorrido.
     */
    public function openReception(TransportRouteStop $stop, ?User $actor = null): TestResponse
    {
        $route = $this->routeOf($stop);
        $actor ??= $this->crewUser($route);
        ManifestLoadScenario::ensureArrived($this->test, $stop, $actor);

        return $this->test->actingAs($actor)->getJson("/api/admin/collection-routes/{$route->id}/stops/{$stop->id}/reception");
    }

    /**
     * Contracts §1: `POST …/reception/declare`. Sin `$declared` declara el
     * total de cada grupo (decisión 2). `$declared` = `[group_id => kg]` o
     * `[group_id => ['declared_unload_kg' => kg, 'partial_reason' => '…']]`;
     * los grupos que no aparezcan van por el total.
     *
     * @param  array<int, float|int|string|array<string, mixed>>  $declared
     */
    public function declare(TransportRouteStop $stop, array $declared = [], ?User $actor = null, ?int $expectedVersion = null): TestResponse
    {
        $route = $this->routeOf($stop);
        $actor ??= $this->crewUser($route);
        $reception = $this->openReception($stop, $actor)->assertOk()->json('reception');

        $groups = array_map(function (array $group) use ($declared) {
            $value = $declared[$group['id']] ?? $group['loaded_weight_kg'];

            return is_array($value) ? ['id' => $group['id'], ...$value] : ['id' => $group['id'], 'declared_unload_kg' => (float) $value];
        }, $reception['groups']);

        return $this->test->actingAs($actor)->postJson("/api/admin/collection-routes/{$route->id}/stops/{$stop->id}/reception/declare", [
            'expected_version' => $expectedVersion ?? $reception['version'],
            'groups' => $groups,
        ]);
    }

    /** Contracts §2: `GET /unload-receptions` con filtros (`status`, `requires_conciliation`). */
    public function listReceptions(?User $actor = null, array $query = []): TestResponse
    {
        $uri = '/api/admin/unload-receptions'.($query === [] ? '' : '?'.http_build_query($query));

        return $this->test->actingAs($actor ?? $this->plantUser())->getJson($uri);
    }

    /** Contracts §2: `GET /unload-receptions/{reception}`. */
    public function show(UnloadReception|int $reception, ?User $actor = null): TestResponse
    {
        $reception = $this->reception($reception);

        return $this->test->actingAs($actor ?? $this->plantUser($reception->receiving_organization_id))->getJson("/api/admin/unload-receptions/{$reception->id}");
    }

    /**
     * Contracts §2: `POST /unload-receptions/{reception}/weigh` (PLATFORM).
     * Sin `$received`, recibido = declarado. `$received` = `[group_id => kg]`
     * o un factor sobre lo declarado (p. ej. 1.02).
     *
     * @param  array<int, float|int|string>|float  $received
     */
    public function weigh(UnloadReception|int $reception, array|float $received = 1.0, ?User $actor = null, ?int $expectedVersion = null): TestResponse
    {
        $reception = $this->reception($reception);

        return $this->test->actingAs($actor ?? $this->plantUser($reception->receiving_organization_id))
            ->postJson("/api/admin/unload-receptions/{$reception->id}/weigh", [
                'expected_version' => $expectedVersion ?? $reception->version,
                'groups' => $this->receivedGroups($reception, $received),
            ]);
    }

    /**
     * Contracts §1 "Comprobante": `POST /files` con `UNLOAD_RECEPTION` /
     * `UNLOAD_RECEIPT`. Por defecto un PDF pequeño.
     */
    public function uploadReceipt(UnloadReception|int $reception, ?User $actor = null, ?UploadedFile $file = null): TestResponse
    {
        $reception = $this->reception($reception);

        return $this->test->actingAs($actor ?? $this->crewUser($reception->route))->post('/api/admin/files', [
            'entity_type' => 'UNLOAD_RECEPTION',
            'entity_id' => $reception->id,
            'file_category' => 'UNLOAD_RECEIPT',
            'file' => $file ?? self::receiptPdf(),
        ], ['Accept' => 'application/json']);
    }

    public static function receiptPdf(string $name = 'manifiesto-gestor.pdf', int $kilobytes = 120): UploadedFile
    {
        return UploadedFile::fake()->create($name, $kilobytes, 'application/pdf');
    }

    /**
     * Contracts §1: `POST …/reception/external-close` (EXTERNAL, DECLARED).
     * Sin `$received`, recibido = declarado.
     *
     * @param  array<int, float|int|string>|float  $received
     */
    public function externalClose(TransportRouteStop $stop, array|float $received = 1.0, ?User $actor = null, ?int $expectedVersion = null): TestResponse
    {
        $route = $this->routeOf($stop);
        $reception = $this->receptionFor($stop);

        return $this->test->actingAs($actor ?? $this->crewUser($route))
            ->postJson("/api/admin/collection-routes/{$route->id}/stops/{$stop->id}/reception/external-close", [
                'expected_version' => $expectedVersion ?? $reception->version,
                'groups' => $this->receivedGroups($reception, $received),
            ]);
    }

    /**
     * Contracts §2: firma RECEIVER del MDE (OPERACIONES de la receptora, a su
     * nombre). La versión del manifiesto va por defecto.
     *
     * @param  array<string, mixed>  $overrides
     */
    public function signAsReceiver(UnloadReception|int $reception, ?User $actor = null, array $overrides = []): TestResponse
    {
        $reception = $this->reception($reception);

        return $this->sign($reception, 'RECEIVER', $actor ?? $this->plantUser($reception->receiving_organization_id), $overrides);
    }

    /**
     * Contracts §2: firma CARRIER del MDE (conductor o auxiliar asignado). Por
     * defecto, la cuenta del conductor del recorrido.
     *
     * @param  array<string, mixed>  $overrides
     */
    public function signAsCarrier(UnloadReception|int $reception, ?User $actor = null, array $overrides = []): TestResponse
    {
        $reception = $this->reception($reception);

        return $this->sign($reception, 'CARRIER', $actor ?? $this->crewUser($reception->route), $overrides);
    }

    /**
     * Cierra el descargue del punto con lo propuesto por defecto: declara el
     * total de cada grupo y, según el modo, pesa en la planta (recibido =
     * declarado) y firma RECEIVER y CARRIER, o sube un comprobante y cierra en
     * externo. Supone las recolecciones del punto resueltas y sus manifiestos
     * de cargue firmados (RN-193). Devuelve la recepción CLOSED.
     *
     * Reemplaza a `POST …/stops/{stop}/unload` (FR-016, T012).
     */
    public function unloadStop(TransportRouteStop $stop, ?User $crew = null, ?User $plant = null): UnloadReception
    {
        $route = $this->routeOf($stop);
        $crew ??= $this->crewUser($route);

        $this->declare($stop, [], $crew)->assertOk();
        $reception = $this->receptionFor($stop);

        if ($reception->isPlatform()) {
            $plant ??= $this->plantUser($reception->receiving_organization_id);
            $this->weigh($reception, 1.0, $plant)->assertOk();
            $this->signAsReceiver($reception, $plant)->assertOk();
            $this->signAsCarrier($reception, $crew)->assertOk();
        } else {
            $this->uploadReceipt($reception, $crew)->assertCreated();
            $this->externalClose($stop, 1.0, $crew)->assertOk();
        }

        $reception = $reception->fresh();

        if (! $reception->isClosed()) {
            throw new LogicException("La recepción {$reception->id} no quedó cerrada ({$reception->status}).");
        }

        return $reception;
    }

    /**
     * Spec 015 (T012), PUENTE (tras US3 solo lo usa `AdditionalWasteFlowTest`
     * para probar el 422 del cierre común con la recepción OPEN): abre la recepción por API
     * (`GET …/reception`, con sus exigencias reales) y la cierra con lo
     * propuesto por defecto -- declarado = recibido = cargado, diferencia 0 y
     * la tolerancia aplicable copiada -- escribiendo los grupos directo y
     * llamando al cierre común del servicio (`UnloadReceptionService::
     * completeStop()`: UR con lo recogido y parada UNLOADED). Reemplaza a
     * `POST …/stops/{stop}/unload` en los tests anteriores a la 015 mientras
     * no existan `declare`/`weigh`/firmas/`external-close`; cuando existan,
     * esos tests deben pasar a `unloadStop()`.
     */
    public function closeReceptionViaService(TransportRouteStop $stop, ?User $crew = null): UnloadReception
    {
        return self::closeViaService($this->test, $stop, $crew ?? $this->crewUser($this->routeOf($stop)));
    }

    /**
     * Contracts §1 sin instancia: `GET …/stops/{stop}/reception` tal cual
     * (no registra la llegada), para los tests de exigencias y permisos.
     */
    public static function receptionResponse(TestCase $test, TransportRouteStop $stop, User $actor): TestResponse
    {
        $route = $stop->transportRoute()->firstOrFail();

        return $test->actingAs($actor)->getJson("/api/admin/collection-routes/{$route->id}/stops/{$stop->id}/reception");
    }

    /**
     * T012 (puente, ver `closeReceptionViaService()`) sin instancia, para los
     * tests anteriores a la 015 que marcaban "Descargado" con
     * `POST …/unload`: registra la llegada si falta, abre la recepción por
     * API (sus exigencias reales: recolecciones resueltas, manifiestos
     * firmados) y la cierra por el servicio. `$actor` ejecuta el recorrido.
     */
    public static function closeViaService(TestCase $test, TransportRouteStop $stop, User $actor): UnloadReception
    {
        ManifestLoadScenario::ensureArrived($test, $stop, $actor);
        self::receptionResponse($test, $stop, $actor)->assertOk();
        $reception = UnloadReception::query()->where('transport_route_stop_id', $stop->id)->sole();

        foreach ($reception->groups()->get() as $group) {
            $group->forceFill([
                'declared_unload_kg' => $group->loaded_weight_kg,
                'remaining_kg' => '0.000',
                'received_weight_kg' => $group->loaded_weight_kg,
                'discrepancy_kg' => '0.000',
                'discrepancy_percentage' => '0.00',
                ...UnloadTolerance::forGroup($group, (int) $reception->receiving_organization_id),
            ])->save();
        }

        $reception->forceFill(['declared_by' => $actor->id, 'declared_at' => now(), 'weighed_by' => $actor->id, 'weighed_at' => now()])->save();

        return UnloadReceptionService::completeStop($reception, $actor);
    }

    /**
     * Spec 015 (T023, reemplaza al puente de T012 en modo PLATFORM): el flujo
     * real sin instancia, para los tests anteriores a la 015 que marcaban
     * "Descargado". `$actor` ejecuta el recorrido (tripulación o Logística):
     * registra la llegada si falta, abre y declara el total; un usuario
     * OPERACIONES nuevo de la receptora pesa (recibido = declarado) y firma
     * como RECEIVER; firma como CARRIER el propio `$actor` si es tripulación
     * asignada, si no la cuenta del conductor del recorrido. En EXTERNAL
     * (US3, T025) sube un comprobante y cierra con `external-close`.
     */
    public static function unload(TestCase $test, TransportRouteStop $stop, User $actor): UnloadReception
    {
        ManifestLoadScenario::ensureArrived($test, $stop, $actor);
        $route = $stop->transportRoute()->firstOrFail();
        $opened = self::receptionResponse($test, $stop, $actor)->assertOk()->json('reception');

        $test->actingAs($actor)->postJson("/api/admin/collection-routes/{$route->id}/stops/{$stop->id}/reception/declare", [
            'expected_version' => $opened['version'],
            'groups' => array_map(fn (array $group) => ['id' => $group['id'], 'declared_unload_kg' => (float) $group['loaded_weight_kg']], $opened['groups']),
        ])->assertOk();

        $reception = UnloadReception::query()->where('transport_route_stop_id', $stop->id)->sole();

        // US3 (T025): en EXTERNAL, comprobante y `external-close` con recibido = declarado.
        if (! $reception->isPlatform()) {
            $test->actingAs($actor)->post('/api/admin/files', [
                'entity_type' => 'UNLOAD_RECEPTION', 'entity_id' => $reception->id, 'file_category' => 'UNLOAD_RECEIPT', 'file' => self::receiptPdf(),
            ], ['Accept' => 'application/json'])->assertCreated();
            $test->actingAs($actor)->postJson("/api/admin/collection-routes/{$route->id}/stops/{$stop->id}/reception/external-close", [
                'expected_version' => $reception->version,
                'groups' => $reception->groups()->orderBy('id')->get()->map(fn ($group) => ['id' => $group->id, 'received_weight_kg' => (float) $group->declared_unload_kg])->all(),
            ])->assertOk();

            return $reception->fresh();
        }
        $plant = actorWithSeededRoles(['OPERACIONES'], $reception->receiving_organization_id);
        $plant->forceFill(['person_id' => Person::factory()->create(['organization_id' => $reception->receiving_organization_id])->id])->save();
        $plant = $plant->fresh();

        $test->actingAs($plant)->postJson("/api/admin/unload-receptions/{$reception->id}/weigh", [
            'expected_version' => $reception->version,
            'groups' => $reception->groups()->orderBy('id')->get()->map(fn ($group) => ['id' => $group->id, 'received_weight_kg' => (float) $group->declared_unload_kg])->all(),
        ])->assertOk();

        $manifest = $reception->fresh()->manifestUnload()->firstOrFail();
        $sign = fn (User $signer, string $role) => $test->actingAs($signer)->postJson("/api/admin/manifest-unloads/{$manifest->id}/signatures", [
            'role' => $role, 'signature_png' => ManifestLoadScenario::signaturePng(), 'expected_version' => $manifest->fresh()->version,
        ])->assertOk();

        $sign($plant, 'RECEIVER');
        $carrier = CollectionRoutePolicy::isAssignedTo($actor, $route) ? $actor : ($route->driver()->first()?->user()->first() ?? $actor);
        $sign($carrier, 'CARRIER');

        $reception = $reception->fresh();

        if (! $reception->isClosed()) {
            throw new LogicException("La recepción {$reception->id} no quedó cerrada ({$reception->status}).");
        }

        return $reception;
    }

    public function receptionFor(TransportRouteStop $stop): UnloadReception
    {
        return UnloadReception::query()->where('transport_route_stop_id', $stop->id)->sole();
    }

    /**
     * Cuenta del conductor del recorrido (spec 014, T066): quien ejecuta en
     * sitio. Sin cuenta ligada, Logística del transportador.
     */
    public function crewUser(TransportRoute $route): User
    {
        $driverAccount = $route->driver()->first()?->user()->first();

        if ($driverAccount !== null) {
            return $driverAccount;
        }

        return $route->organization_id === $this->m->s->subgestor->id ? $this->m->s->subgestorUser : $this->m->s->gestorUser;
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function sign(UnloadReception $reception, string $role, User $actor, array $overrides): TestResponse
    {
        $manifest = $reception->manifestUnload()->first() ?? throw new LogicException("La recepción {$reception->id} no tiene manifiesto de descargue.");

        return $this->test->actingAs($actor)->postJson("/api/admin/manifest-unloads/{$manifest->id}/signatures", array_replace([
            'role' => $role,
            'signature_png' => ManifestLoadScenario::signaturePng(),
            'expected_version' => $manifest->version,
        ], $overrides));
    }

    /**
     * @param  array<int, float|int|string>|float  $received
     * @return list<array{id: int, received_weight_kg: float}>
     */
    private function receivedGroups(UnloadReception $reception, array|float $received): array
    {
        return $reception->groups()->orderBy('id')->get()->map(fn ($group) => [
            'id' => $group->id,
            'received_weight_kg' => is_array($received)
                ? (float) ($received[$group->id] ?? $group->declared_unload_kg)
                : round((float) $group->declared_unload_kg * $received, 3),
        ])->all();
    }

    private function reception(UnloadReception|int $reception): UnloadReception
    {
        return $reception instanceof UnloadReception ? $reception->fresh() : UnloadReception::query()->findOrFail($reception);
    }

    private function routeOf(TransportRouteStop $stop): TransportRoute
    {
        return $stop->transportRoute()->firstOrFail();
    }

    private function treatingRole(Organization $organization): OrganizationBusinessRole
    {
        return OrganizationBusinessRole::query()
            ->where('organization_id', $organization->id)
            ->whereIn('business_role_id', BusinessRole::query()->where('can_treat_waste', true)->select('id'))
            ->firstOrFail();
    }
}
