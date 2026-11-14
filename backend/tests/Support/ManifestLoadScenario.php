<?php

namespace Tests\Support;

use App\Models\ManifestLoad;
use App\Models\OrganizationContact;
use App\Models\Person;
use App\Models\TransportRoute;
use App\Models\TransportRouteCheckpoint;
use App\Models\TransportRouteStop;
use App\Models\TransportScheduleItem;
use App\Models\User;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Testing\TestResponse;

/**
 * Spec 013 (T008): escenario de los tests del manifiesto de cargue, sobre el
 * de la 012 (`CollectionRouteScenario`).
 *
 *   - `make()`: recorrido de G (directo) con A, B y un descargue en P1,
 *     Confirmado y En ruta (`withRouteInExecution()`).
 *   - `withChainFlow()`: recorrido de S con C (cadena) y descargue en P1 de G.
 *   - `withDelegatedFlow()`: recorrido de S con C (delegada) y descargue en la
 *     planta del Subgestor.
 *   - `collect()` marca "Recogido" por API y devuelve el manifiesto generado.
 *   - `signAsRepresentative()` / `signAsDriver()` firman por API.
 *   - `contactA` es un contacto activo de A (con correo).
 *   - Spec 014 (T011): `depart()`, `arrive()` y `voidCheckpoint()` llaman a
 *     los endpoints de marcas de paso (contracts §1).
 */
final class ManifestLoadScenario
{
    public CollectionRouteScenario $s;

    public TransportRoute $route;

    public TransportRouteStop $pickupA;

    public TransportRouteStop $pickupB;

    public TransportRouteStop $unload;

    public ?TransportRoute $chainRoute = null;

    public ?TransportRouteStop $pickupC = null;

    public ?TransportRouteStop $chainUnload = null;

    public Person $contactA;

    private function __construct(private readonly TestCase $test) {}

    public static function make(TestCase $test): self
    {
        $scenario = new self($test);
        $scenario->s = CollectionRouteScenario::make($test);
        $scenario->contactA = Person::factory()->create(['first_name' => 'Ana', 'last_name' => 'Ruiz', 'email' => 'ana.ruiz@clinica.test']);
        OrganizationContact::factory()->create(['contact_id' => $scenario->contactA->id, 'organization_id' => $scenario->s->generatorA->id]);

        return $scenario->withRouteInExecution();
    }

    public function withRouteInExecution(): self
    {
        $route = $this->s->createRoute($this->test, $this->s->gestorUser, $this->s->routePayload([
            $this->s->pickupPayload($this->s->requestA),
            $this->s->pickupPayload($this->s->requestB),
            $this->s->unloadPayload($this->s->plant1),
        ]));
        $this->route = $this->start($this->s->confirmRoute($this->test, $this->s->gestorUser, $route), $this->s->gestorUser);
        [$this->pickupA, $this->pickupB, $this->unload] = TransportRouteStop::query()->where('transport_route_id', $route->id)->orderBy('stop_sequence')->get()->all();

        return $this;
    }

    public function withChainFlow(): self
    {
        return $this->subgestorRoute($this->s->requestC, $this->s->plant1);
    }

    public function withDelegatedFlow(): self
    {
        return $this->subgestorRoute($this->s->requestCDelegated, $this->s->subgestorPlant);
    }

    /**
     * Spec 015 (T025a, aclaración 9): delegada del Subgestor con descargue en
     * `$plant` (p. ej. la sede del tratamiento del gestor de referencia).
     */
    public function withDelegatedFlowTo(\App\Models\Branch $plant): self
    {
        return $this->subgestorRoute($this->s->requestCDelegated, $plant);
    }

    /**
     * @param  list<float|int>|float  $quantities  una por ítem, o un factor sobre lo programado
     */
    public function collect(TransportRouteStop $stop, array|float $quantities = 1.0, ?User $actor = null): ManifestLoad
    {
        $this->collectResponse($stop, $quantities, $actor)->assertOk();

        return $this->manifestFor($stop);
    }

    /** @param  list<float|int>|float  $quantities */
    public function collectResponse(TransportRouteStop $stop, array|float $quantities = 1.0, ?User $actor = null): TestResponse
    {
        // Spec 014 (FR-006, T023): "Recogido" exige la llegada; se registra si falta.
        self::ensureArrived($this->test, $stop, $actor ?? $this->carrierUserFor($stop->transportRoute()->first()));
        $route = $stop->transportRoute()->first();

        return $this->test->actingAs($actor ?? $this->carrierUserFor($route))->postJson("/api/admin/collection-routes/{$route->id}/stops/{$stop->id}/collect", [
            'expected_version' => $route->version,
            'items' => $this->items($stop, $quantities),
        ]);
    }

    /**
     * @param  list<float|int>|float  $quantities
     * @return list<array{transport_schedule_item_id: int, actual_quantity: float}>
     */
    public function items(TransportRouteStop $stop, array|float $quantities = 1.0): array
    {
        $items = TransportScheduleItem::query()->where('transport_schedule_id', $stop->transport_schedule_id)->where('is_active', true)->orderBy('id')->get();

        return $items->values()->map(fn (TransportScheduleItem $item, int $index) => [
            'transport_schedule_item_id' => $item->id,
            'actual_quantity' => is_array($quantities) ? (float) $quantities[$index] : (float) $item->scheduled_quantity * $quantities,
        ])->all();
    }

    /**
     * Spec 014 (T011): marcas de paso sobre el recorrido de la parada, con el
     * usuario del transportador por defecto. `depart(null, $route)` es la
     * salida del punto de inicio. Ver `CollectionRouteScenario::depart()`.
     */
    public function depart(?TransportRouteStop $stop, ?TransportRoute $route = null, ?User $actor = null): TestResponse
    {
        $route ??= $stop?->transportRoute()->first() ?? $this->route;

        return $this->s->depart($this->test, $actor ?? $this->carrierUserFor($route), $route, $stop);
    }

    public function arrive(TransportRouteStop $stop, ?User $actor = null): TestResponse
    {
        $route = $stop->transportRoute()->first();

        return $this->s->arrive($this->test, $actor ?? $this->carrierUserFor($route), $route, $stop);
    }

    public function voidCheckpoint(int $checkpointId, ?TransportRoute $route = null, string $reason = 'Marca registrada por error.', ?User $actor = null): TestResponse
    {
        $route ??= $this->route;

        return $this->s->voidCheckpoint($this->test, $actor ?? $this->carrierUserFor($route), $route, $checkpointId, $reason);
    }

    public function manifestFor(TransportRouteStop $stop): ManifestLoad
    {
        return ManifestLoad::query()->where('transport_schedule_id', $stop->transport_schedule_id)->where('is_active', true)->sole();
    }

    public static function signaturePng(string $fixture = 'valid.png'): string
    {
        return 'data:image/png;base64,'.base64_encode(file_get_contents(base_path("tests/Fixtures/signatures/{$fixture}")));
    }

    /** @param  array<string, mixed>  $overrides */
    public function signAsRepresentative(ManifestLoad $manifest, ?User $actor = null, array $overrides = []): TestResponse
    {
        $manifest = $manifest->fresh();
        // Cuarta ronda (B2): la huella vista viaja por defecto (obligatoria en la remota).
        $payload = ['expected_version' => $manifest->version, 'role' => 'GENERATOR_REPRESENTATIVE', 'signature_png' => self::signaturePng(), 'content_hash' => $manifest->content_hash];

        if (array_intersect(['person_id', 'signer_name', 'signer_document_type', 'signer_document_number'], array_keys($overrides)) === []) {
            $payload['person_id'] = $this->defaultContactFor($manifest)->id;
        }

        return $this->test->actingAs($actor ?? self::onSiteSignerFor($manifest))
            ->withHeader('User-Agent', 'PestBrowser/1.0')
            ->postJson("/api/admin/manifest-loads/{$manifest->id}/signatures", array_replace($payload, $overrides));
    }

    /** @param  array<string, mixed>  $overrides */
    public function signAsDriver(ManifestLoad $manifest, ?User $actor = null, array $overrides = []): TestResponse
    {
        $manifest = $manifest->fresh();

        return $this->test->actingAs($actor ?? self::onSiteSignerFor($manifest))
            ->postJson("/api/admin/manifest-loads/{$manifest->id}/signatures", array_replace([
                'expected_version' => $manifest->version, 'role' => 'DRIVER', 'signature_png' => self::signaturePng(),
            ], $overrides));
    }

    /** Las dos firmas en sitio; devuelve el manifiesto Firmado. */
    public function signBoth(ManifestLoad $manifest, ?Person $representative = null): ManifestLoad
    {
        $this->signAsRepresentative($manifest, null, $representative === null ? [] : ['person_id' => $representative->id])->assertOk();
        $this->signAsDriver($manifest)->assertOk();

        return $manifest->fresh();
    }

    /** @var array<int, Person> */
    private array $defaultContacts = [];

    /** Contacto del Generador del manifiesto: `contactA` para A; uno nuevo para los demás. */
    public function defaultContactFor(ManifestLoad $manifest): Person
    {
        $organizationId = (int) $manifest->generatorOrganizationId();

        if ($organizationId === $this->s->generatorA->id) {
            return $this->contactA;
        }

        return $this->defaultContacts[$organizationId] ??= $this->contactOf($organizationId);
    }

    /**
     * Spec 013 (RN-193): firma en sitio (encargado no registrado y conductor)
     * el manifiesto vigente de una recolección Recogida, para los tests de la
     * 012 que después marcan "Descargado". Requiere `Storage::fake('manifests')`.
     */
    public static function signCollected(TestCase $test, TransportRouteStop $stop, User $actor): ManifestLoad
    {
        $manifest = ManifestLoad::query()->where('transport_schedule_id', $stop->transport_schedule_id)->where('is_active', true)->sole();
        // Spec 014 (T067, aclaración 31): en sitio firma el conductor del recorrido, no Logística.
        $actor = self::onSiteSignerFor($manifest, $actor);

        $test->actingAs($actor)->postJson("/api/admin/manifest-loads/{$manifest->id}/signatures", [
            'expected_version' => $manifest->version, 'role' => 'GENERATOR_REPRESENTATIVE', 'signature_png' => self::signaturePng(),
            'signer_name' => 'Encargado de prueba', 'signer_document_type' => 'CC', 'signer_document_number' => '1000000',
        ])->assertOk();
        $test->actingAs($actor)->postJson("/api/admin/manifest-loads/{$manifest->id}/signatures", [
            'expected_version' => $manifest->fresh()->version, 'role' => 'DRIVER', 'signature_png' => self::signaturePng(),
        ])->assertOk();

        return $manifest->fresh();
    }

    /**
     * Spec 014 (FR-006, T023): registra la llegada vigente de la parada si
     * todavía no la tiene, para los tests anteriores a la 014 que marcan
     * Recogido, No recogido o Descargado.
     */
    public static function ensureArrived(TestCase $test, TransportRouteStop $stop, User $actor): void
    {
        $hasArrival = TransportRouteCheckpoint::query()->where('transport_route_stop_id', $stop->id)
            ->where('checkpoint_type', TransportRouteCheckpoint::TYPE_ARRIVAL)->active()->exists();

        if ($hasArrival) {
            return;
        }

        $route = $stop->transportRoute()->firstOrFail();
        $test->actingAs($actor)->postJson("/api/admin/collection-routes/{$route->id}/stops/{$stop->id}/arrive", ['expected_version' => $route->version])->assertOk();
    }

    /**
     * Spec 014 (FR-006, T023): para los ayudantes `…RouteAction($path)` de los
     * tests anteriores a la 014: si `$path` es `stops/{id}/collect`,
     * `not-collected` o `unload` sobre una parada pendiente de un recorrido En
     * ruta, registra antes su llegada. Los demás caminos no cambian.
     */
    public static function arriveBeforeOutcome(TestCase $test, TransportRoute $route, string $path, User $actor): void
    {
        if (preg_match('#^stops/(\d+)/(collect|not-collected|unload)$#', $path, $match) !== 1) {
            return;
        }

        $stop = TransportRouteStop::query()->whereKey((int) $match[1])->where('transport_route_id', $route->id)->first();

        if ($stop !== null && $stop->execution_status === TransportRouteStop::STATUS_PENDING && $route->fresh()->statusCode() === 'EJEC') {
            self::ensureArrived($test, $stop, $actor);
        }
    }

    /**
     * Spec 014 (FR-010, T023): registra la salida de las paradas indicadas
     * (llegada incluida si falta), en orden; la del último punto finaliza.
     */
    public static function departAll(TestCase $test, User $actor, TransportRouteStop ...$stops): ?TestResponse
    {
        $response = null;

        foreach ($stops as $stop) {
            self::ensureArrived($test, $stop, $actor);
            $route = $stop->transportRoute()->firstOrFail();
            $response = $test->actingAs($actor)->postJson("/api/admin/collection-routes/{$route->id}/stops/{$stop->id}/depart", ['expected_version' => $route->version])->assertOk();
        }

        return $response;
    }

    /** Contacto activo registrado de la organización Generadora del manifiesto. */
    public function contactOf(int $organizationId, array $attributes = []): Person
    {
        $person = Person::factory()->create($attributes);
        OrganizationContact::factory()->create(['contact_id' => $person->id, 'organization_id' => $organizationId]);

        return $person;
    }

    private function carrierUserFor(TransportRoute $route): User
    {
        return $route->organization_id === $this->s->subgestor->id ? $this->s->subgestorUser : $this->s->gestorUser;
    }

    /**
     * Spec 014 (T067, aclaración 31): quien firma en sitio un manifiesto de
     * recorrido es la cuenta ligada al conductor del recorrido. Sin recorrido
     * (flujo de la 013) o sin cuenta ligada, `$fallback`.
     */
    public static function onSiteSignerFor(ManifestLoad $manifest, ?User $fallback = null): User
    {
        $driverAccount = $manifest->collectionRoute()?->driver()->first()?->user()->first();

        return $driverAccount ?? $fallback ?? throw new \LogicException('El manifiesto no tiene recorrido con conductor ligado: indique quién firma.');
    }

    private function start(TransportRoute $route, User $actor): TransportRoute
    {
        $this->test->actingAs($actor)->postJson("/api/admin/collection-routes/{$route->id}/start", ['expected_version' => $route->fresh()->version])->assertOk();

        return $route->fresh();
    }

    private function subgestorRoute($serviceRequest, $plant): self
    {
        $route = $this->s->createRoute($this->test, $this->s->subgestorUser, $this->s->subgestorRoutePayload([
            $this->s->pickupPayload($serviceRequest),
            $this->s->unloadPayload($plant),
        ]));
        $this->chainRoute = $this->start($this->s->confirmRoute($this->test, $this->s->subgestorUser, $route), $this->s->subgestorUser);
        [$this->pickupC, $this->chainUnload] = TransportRouteStop::query()->where('transport_route_id', $route->id)->orderBy('stop_sequence')->get()->all();

        return $this;
    }
}
