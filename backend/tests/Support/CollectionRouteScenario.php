<?php

namespace Tests\Support;

use App\Models\Branch;
use App\Models\BranchTreatment;
use App\Models\BusinessRole;
use App\Models\GeneratorGestorRelationship;
use App\Models\GeneratorSubgestorRelationship;
use App\Models\MeasurementUnit;
use App\Models\Organization;
use App\Models\OrganizationBusinessRole;
use App\Models\ServiceItemStatus;
use App\Models\ServiceStatus;
use App\Models\SubgestorGestorRelationship;
use App\Models\TransportPersonnel;
use App\Models\TransportRoute;
use App\Models\TransportRouteStop;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\Waste;
use App\Models\WasteServiceRequest;
use App\Models\WasteServiceRequestItem;
use App\Models\WasteTreatmentApproval;
use Database\Seeders\BusinessRoleSeeder;
use Database\Seeders\CancellationReasonSeeder;
use Database\Seeders\CarteraStatusSeeder;
use Database\Seeders\ManifestLoadWorkflowSeeder;
use Database\Seeders\ManifestStatusSeeder;
use Database\Seeders\ManifestUnloadWorkflowSeeder;
use Database\Seeders\MeasurementUnitSeeder;
use Database\Seeders\OrganizationStatusSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\PlatformOrganizationSeeder;
use Database\Seeders\RespelStatusSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\ServiceItemStatusSeeder;
use Database\Seeders\ServiceRequestWorkflowSeeder;
use Database\Seeders\ServiceStatusSeeder;
use Database\Seeders\TransportRouteWorkflowSeeder;
use Database\Seeders\TransportScheduleWorkflowSeeder;
use Database\Seeders\TransportStatusSeeder;
use Database\Seeders\UnloadRequestStatusSeeder;
use Database\Seeders\UnloadRequestWorkflowSeeder;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Testing\TestResponse;

/**
 * Spec 012 (quickstart "Preparación", T003): escenario compartido de los
 * tests del planificador de recorridos.
 *
 *   - Gestor G con dos plantas (P1, P2) y una base; vehículos de 1000 kg /
 *     10 m3 (`vehicle`), sin m3 (`vehicleWithoutM3`) y fuera de servicio
 *     (`vehicleOutOfService`); conductor, otro conductor y auxiliar.
 *   - Subgestor S en cadena con G, con planta propia, base, vehículo y
 *     personal propios.
 *   - Generadores A y B (directo con G) y C (cadena y delegada vía S).
 *   - Solicitudes APROBADAS con su `flow_type`: `requestA`, `requestB`
 *     (directas), `requestC` (cadena), `requestCDelegated` (delegada).
 *   - La evaluación de cada residuo es del tratamiento del Gestor en P1
 *     (`plant1Treatment`): en la cadena solo P1 es planta del Gestor
 *     admisible (MEDIO 3).
 *   - Usuarios LOGÍSTICA de G (`gestorUser`) y de S (`subgestorUser`), y
 *     ADMINISTRADOR de cada Generador.
 */
final class CollectionRouteScenario
{
    public Organization $gestor;

    public Organization $subgestor;

    public Organization $generatorA;

    public Organization $generatorB;

    public Organization $generatorC;

    public Branch $plant1;

    public Branch $plant2;

    public Branch $base;

    public Branch $subgestorPlant;

    public Branch $subgestorBase;

    public Branch $branchA;

    public Branch $branchB;

    public Branch $branchC;

    /** Tratamiento del Gestor en P1: la evaluación de todos los residuos apunta ahí (MEDIO 3). */
    public BranchTreatment $plant1Treatment;

    public Vehicle $vehicle;

    public Vehicle $vehicleWithoutM3;

    public Vehicle $vehicleOutOfService;

    public Vehicle $subgestorVehicle;

    public TransportPersonnel $driver;

    public TransportPersonnel $otherDriver;

    public TransportPersonnel $assistant;

    public TransportPersonnel $subgestorDriver;

    public WasteServiceRequest $requestA;

    public WasteServiceRequest $requestB;

    public WasteServiceRequest $requestC;

    public WasteServiceRequest $requestCDelegated;

    public User $gestorUser;

    /** Spec 014 (T066): cuentas Conductor/Auxiliar ligadas a cada ficha (ver `make()`). */
    public ?User $driverUser = null;

    public ?User $otherDriverUser = null;

    public ?User $assistantUser = null;

    public ?User $subgestorDriverUser = null;

    public User $subgestorUser;

    public User $generatorAUser;

    public User $generatorBUser;

    public User $generatorCUser;

    /** @var array<string, int> */
    public array $units = [];

    public static function seedCatalogs(TestCase $test): void
    {
        foreach ([
            OrganizationStatusSeeder::class, PlatformOrganizationSeeder::class, RoleSeeder::class,
            PermissionSeeder::class, RolePermissionSeeder::class, BusinessRoleSeeder::class,
            RespelStatusSeeder::class, ServiceStatusSeeder::class, ServiceItemStatusSeeder::class,
            CancellationReasonSeeder::class, CarteraStatusSeeder::class, ServiceRequestWorkflowSeeder::class,
            MeasurementUnitSeeder::class, TransportStatusSeeder::class, TransportScheduleWorkflowSeeder::class,
            TransportRouteWorkflowSeeder::class, UnloadRequestStatusSeeder::class, UnloadRequestWorkflowSeeder::class,
            // Spec 013: "Recogido" genera el manifiesto de cargue.
            ManifestStatusSeeder::class, ManifestLoadWorkflowSeeder::class,
            // Spec 015 (US2): pesar genera el manifiesto de descargue y las firmas lo avanzan.
            ManifestUnloadWorkflowSeeder::class,
        ] as $seeder) {
            $test->seed($seeder);
        }
    }

    /**
     * Spec 014 (T066, aclaración 30): con `$crewAccounts` (por defecto) cada
     * ficha de personal tiene su cuenta Conductor/Auxiliar activa, de la
     * misma persona (aclaración 29) y ligada (`driverUser`, `otherDriverUser`,
     * `assistantUser`, `subgestorDriverUser`), para que confirmar y poner en
     * ruta sigan funcionando. Los tests del vínculo la desactivan.
     */
    public static function make(TestCase $test, bool $crewAccounts = true): self
    {
        self::seedCatalogs($test);

        $scenario = new self;
        $scenario->units = MeasurementUnit::query()->pluck('id', 'code')->all();

        $scenario->gestor = self::organization('GESTOR');
        $scenario->subgestor = self::organization('SUBGESTOR');
        $scenario->generatorA = self::organization('GENERATOR');
        $scenario->generatorB = self::organization('GENERATOR');
        $scenario->generatorC = self::organization('GENERATOR');

        $scenario->plant1 = Branch::factory()->create(['organization_id' => $scenario->gestor->id, 'name' => 'Planta Mosquera']);
        $scenario->plant2 = Branch::factory()->create(['organization_id' => $scenario->gestor->id, 'name' => 'Planta Funza']);
        $scenario->base = Branch::factory()->create(['organization_id' => $scenario->gestor->id, 'name' => 'Base Fontibón']);
        $scenario->subgestorPlant = Branch::factory()->create(['organization_id' => $scenario->subgestor->id, 'name' => 'Acopio Subgestor']);
        $scenario->subgestorBase = Branch::factory()->create(['organization_id' => $scenario->subgestor->id, 'name' => 'Base Subgestor']);
        $scenario->branchA = Branch::factory()->create(['organization_id' => $scenario->generatorA->id, 'name' => 'Sede A']);
        $scenario->branchB = Branch::factory()->create(['organization_id' => $scenario->generatorB->id, 'name' => 'Sede B']);
        $scenario->branchC = Branch::factory()->create(['organization_id' => $scenario->generatorC->id, 'name' => 'Sede C']);
        $scenario->plant1Treatment = BranchTreatment::factory()->create(['organization_id' => $scenario->gestor->id, 'branch_id' => $scenario->plant1->id]);

        $scenario->vehicle = Vehicle::factory()->create([
            'organization_id' => $scenario->gestor->id, 'branch_id' => $scenario->base->id,
            'max_load_capacity' => 1000, 'capacity_unit' => 'KG', 'max_volume_m3' => 10,
        ]);
        $scenario->vehicleWithoutM3 = Vehicle::factory()->create([
            'organization_id' => $scenario->gestor->id, 'max_load_capacity' => 0, 'capacity_unit' => 'KG', 'max_volume_m3' => null,
        ]);
        $scenario->vehicleOutOfService = Vehicle::factory()->create([
            'organization_id' => $scenario->gestor->id, 'operational_status' => 'OUT_OF_SERVICE',
        ]);
        $scenario->subgestorVehicle = Vehicle::factory()->create([
            'organization_id' => $scenario->subgestor->id, 'branch_id' => $scenario->subgestorBase->id,
            'max_load_capacity' => 2, 'capacity_unit' => 'TON', 'max_volume_m3' => 8,
        ]);

        $scenario->driver = TransportPersonnel::factory()->create(['organization_id' => $scenario->gestor->id]);
        $scenario->otherDriver = TransportPersonnel::factory()->create(['organization_id' => $scenario->gestor->id]);
        $scenario->assistant = TransportPersonnel::factory()->create(['organization_id' => $scenario->gestor->id]);
        $scenario->subgestorDriver = TransportPersonnel::factory()->create(['organization_id' => $scenario->subgestor->id]);

        GeneratorGestorRelationship::query()->create(['generator_organization_id' => $scenario->generatorA->id, 'gestor_organization_id' => $scenario->gestor->id]);
        GeneratorGestorRelationship::query()->create(['generator_organization_id' => $scenario->generatorB->id, 'gestor_organization_id' => $scenario->gestor->id]);
        GeneratorSubgestorRelationship::query()->create(['generator_organization_id' => $scenario->generatorC->id, 'subgestor_organization_id' => $scenario->subgestor->id]);
        SubgestorGestorRelationship::factory()->create(['subgestor_organization_id' => $scenario->subgestor->id, 'gestor_organization_id' => $scenario->gestor->id]);

        $scenario->requestA = $scenario->approvedRequest($scenario->generatorA, $scenario->branchA, 'DIRECT', [['KG', 120]]);
        $scenario->requestB = $scenario->approvedRequest($scenario->generatorB, $scenario->branchB, 'DIRECT', [['KG', 300], ['M3', 2]]);
        $scenario->requestC = $scenario->approvedRequest($scenario->generatorC, $scenario->branchC, 'CHAIN', [['TON', 0.5]]);
        $scenario->requestCDelegated = $scenario->approvedRequest($scenario->generatorC, $scenario->branchC, 'DELEGATED', [['LT', 400]]);

        if ($crewAccounts) {
            $scenario->driverUser = self::crewAccount($scenario->driver);
            $scenario->otherDriverUser = self::crewAccount($scenario->otherDriver);
            $scenario->assistantUser = self::crewAccount($scenario->assistant);
            $scenario->subgestorDriverUser = self::crewAccount($scenario->subgestorDriver);
        }

        $scenario->gestorUser = actorWithSeededRoles(['LOGÍSTICA'], $scenario->gestor->id);
        $scenario->subgestorUser = actorWithSeededRoles(['LOGÍSTICA'], $scenario->subgestor->id);
        $scenario->generatorAUser = actorWithSeededRoles(['ADMINISTRADOR'], $scenario->generatorA->id);
        $scenario->generatorBUser = actorWithSeededRoles(['ADMINISTRADOR'], $scenario->generatorB->id);
        $scenario->generatorCUser = actorWithSeededRoles(['ADMINISTRADOR'], $scenario->generatorC->id);

        return $scenario;
    }

    /**
     * Spec 014 (T066, aclaraciones 29 y 30): cuenta activa con el rol
     * CONDUCTOR_AUXILIAR de la MISMA persona de la ficha, ligada a ella.
     */
    public static function crewAccount(TransportPersonnel $personnel): User
    {
        $user = actorWithSeededRoles(['CONDUCTOR_AUXILIAR'], $personnel->organization_id);
        $user->forceFill(['person_id' => $personnel->person_id])->save();
        $personnel->forceFill(['user_id' => $user->id])->save();

        return $user->fresh();
    }

    public static function organization(string $businessRoleCode): Organization
    {
        $organization = Organization::factory()->create();

        OrganizationBusinessRole::query()->create([
            'organization_id' => $organization->id,
            'business_role_id' => BusinessRole::query()->where('code', $businessRoleCode)->firstOrFail()->id,
            'assigned_at' => now(),
            'is_active' => true,
        ]);

        return $organization->fresh();
    }

    /**
     * Solicitud APROBADA (spec 011) con ítems ACEPTADOS evaluados por el
     * Gestor; en la cadena reenviados por el Subgestor y en la delegada
     * registrados por él a nombre del Gestor.
     *
     * @param  list<array{0: string, 1: float}>  $items  [unidad, cantidad]
     */
    public function approvedRequest(Organization $generator, Branch $branch, string $flowType, array $items, bool $exclusive = false, ?WasteTreatmentApproval $reuseApproval = null): WasteServiceRequest
    {
        $isDirect = $flowType === WasteServiceRequest::FLOW_DIRECT;
        $counterparty = $isDirect ? $this->gestor : $this->subgestor;

        $serviceRequest = WasteServiceRequest::factory()->create([
            'organization_id' => $generator->id,
            'tenant_organization_id' => $generator->id,
            'branch_id' => $branch->id,
            'counterparty_organization_id' => $counterparty->id,
            'gestor_organization_id' => $this->gestor->id,
            'is_exclusive_service' => $exclusive,
            'requested_collection_date' => now()->addDay()->toDateString(),
        ]);
        $serviceRequest->forceFill([
            'service_status_id' => ServiceStatus::query()->whereNull('organization_id')->where('code', 'APPROVED')->value('id'),
            'flow_type' => $flowType,
            'intermediary_decided_at' => $flowType === WasteServiceRequest::FLOW_CHAIN ? now() : null,
            'decided_at' => now(),
        ])->save();

        foreach ($items as $index => [$unit, $quantity]) {
            // Spec 012b: `$reuseApproval` reutiliza residuo y evaluación (recorridos
            // de 50 paradas sin agotar los generadores únicos de las factories).
            $approval = $reuseApproval ?? WasteTreatmentApproval::factory()->viable()->create([
                'organization_id' => $this->gestor->id,
                'waste_id' => Waste::factory()->create(['organization_id' => $generator->id, 'status' => Waste::STATUS_APPROVED])->id,
                'branch_treatment_id' => $this->plant1Treatment->id,
                'forwarded_by_organization_id' => $flowType === WasteServiceRequest::FLOW_CHAIN ? $this->subgestor->id : null,
                'delegated_by_organization_id' => $flowType === WasteServiceRequest::FLOW_DELEGATED ? $this->subgestor->id : null,
            ]);
            $waste = $approval->waste;

            // Spec 008 (R3): una solicitud de cadena APROBADA ya tiene también
            // la técnica del Subgestor aprobada (evaluación técnicamente completa).
            if ($flowType === WasteServiceRequest::FLOW_CHAIN) {
                $approval->forceFill(['intermediary_technical_status' => 'APPROVED'])->save();
            }

            WasteServiceRequestItem::factory()->create([
                'service_request_id' => $serviceRequest->id,
                'item_sequence' => $index + 1,
                'waste_id' => $waste->id,
                'waste_treatment_approval_id' => $approval->id,
                'estimated_quantity' => $quantity,
                'measurement_unit_id' => $this->units[$unit],
                'item_status_id' => ServiceItemStatus::query()->where('code', 'ACCEPTED')->value('id'),
            ]);
        }

        return $serviceRequest->fresh();
    }

    /**
     * Spec 012b (T006): coordenadas reales (Bogotá, Mosquera, Funza, Chía)
     * confirmadas por la organización dueña. Los defaults de la 012 (sin
     * ubicación) no cambian: solo se aplica si el test lo pide.
     */
    public function withConfirmedLocations(): self
    {
        $points = [
            'base' => [4.6782, -74.1469],           // Fontibón
            'plant1' => [4.7059, -74.2302],         // Mosquera
            'plant2' => [4.7164, -74.2110],         // Funza
            'subgestorPlant' => [4.6200, -74.1300],
            'subgestorBase' => [4.6500, -74.1000],
            'branchA' => [4.7417, -74.0836],        // Suba
            'branchB' => [4.7069, -74.1146],        // Engativá
            'branchC' => [4.8617, -74.0322],        // Chía
        ];

        foreach ($points as $property => [$latitude, $longitude]) {
            $this->confirmLocation($this->{$property}, $latitude, $longitude);
        }

        return $this;
    }

    /** Ubicación confirmada por la organización dueña de la sede. */
    public function confirmLocation(Branch $branch, float $latitude, float $longitude, ?int $byOrganizationId = null): Branch
    {
        $branch->forceFill([
            'latitude' => $latitude,
            'longitude' => $longitude,
            'location_status' => Branch::LOCATION_CONFIRMED,
            'location_source' => Branch::SOURCE_MANUAL,
            'location_confirmed_at' => now(),
            'location_confirmed_by_organization_id' => $byOrganizationId ?? $branch->organization_id,
            'location_version' => $branch->location_version + 1,
        ])->save();

        return $branch;
    }

    /** "Por confirmar", con su punto sugerido (y la anterior, si la tenía, como no vigente). */
    public function withPendingLocation(Branch $branch, float $latitude = 4.7000, float $longitude = -74.1000): Branch
    {
        $branch->forceFill([
            'location_status' => Branch::LOCATION_PENDING,
            'suggested_latitude' => $latitude,
            'suggested_longitude' => $longitude,
            'location_suggested_at' => now(),
            'location_suggestion_status' => Branch::SUGGESTION_FOUND,
            'location_suggestion_provider' => 'fake',
            'location_version' => $branch->location_version + 1,
        ])->save();

        return $branch;
    }

    /** Spec 012b: ADMINISTRADOR del personal de EcoLink. */
    public function staffUser(): User
    {
        return actorWithSeededRoles(['ADMINISTRADOR'], Organization::query()->where('is_platform_tenant', true)->value('id'));
    }

    /** Sin ubicación. */
    public function withoutLocation(Branch $branch): Branch
    {
        $branch->forceFill([
            'latitude' => null, 'longitude' => null, 'location_status' => Branch::LOCATION_NONE,
            'location_source' => null, 'location_confirmed_at' => null, 'location_confirmed_by' => null,
            'location_confirmed_by_organization_id' => null, 'suggested_latitude' => null, 'suggested_longitude' => null,
        ])->save();

        return $branch;
    }

    /** Payload de una recolección con TODOS los residuos de la solicitud. */
    public function pickupPayload(WasteServiceRequest $serviceRequest, array $overrides = []): array
    {
        return array_replace([
            'stop_type' => 'PICKUP',
            'service_request_id' => $serviceRequest->id,
            'items' => $serviceRequest->items()->orderBy('item_sequence')->get()->map(fn (WasteServiceRequestItem $item) => [
                'waste_service_request_item_id' => $item->id,
                'scheduled_quantity' => (float) $item->estimated_quantity,
            ])->all(),
        ], $overrides);
    }

    public function unloadPayload(Branch $plant, array $overrides = []): array
    {
        return array_replace(['stop_type' => 'UNLOAD', 'unload_branch_id' => $plant->id], $overrides);
    }

    /** Cabecera de un recorrido del Gestor. */
    public function routePayload(array $stops = [], array $overrides = []): array
    {
        return array_replace([
            'vehicle_id' => $this->vehicle->id,
            'transport_personnel_id' => $this->driver->id,
            'assistant_personnel_id' => $this->assistant->id,
            'start_branch_id' => $this->base->id,
            'departure_at' => now()->addDay()->setTime(12, 0)->toIso8601ZuluString(),
            'stops' => $stops,
        ], $overrides);
    }

    /** Cabecera de un recorrido del Subgestor (cadena/delegada). */
    public function subgestorRoutePayload(array $stops = [], array $overrides = []): array
    {
        return array_replace([
            'vehicle_id' => $this->subgestorVehicle->id,
            'transport_personnel_id' => $this->subgestorDriver->id,
            'start_branch_id' => $this->subgestorBase->id,
            'departure_at' => now()->addDay()->setTime(12, 0)->toIso8601ZuluString(),
            'stops' => $stops,
        ], $overrides);
    }

    /** Crea el recorrido por API y devuelve el modelo. */
    public function createRoute(TestCase $test, User $actor, array $payload): TransportRoute
    {
        $id = $test->actingAs($actor)->postJson('/api/admin/collection-routes', $payload)
            ->assertCreated()
            ->json('collection_route.id');

        return TransportRoute::query()->findOrFail($id);
    }

    /** Confirma el recorrido por API. */
    public function confirmRoute(TestCase $test, User $actor, TransportRoute $route): TransportRoute
    {
        $test->actingAs($actor)->postJson("/api/admin/collection-routes/{$route->id}/confirm", ['expected_version' => $route->fresh()->version])
            ->assertOk();

        return $route->fresh();
    }

    /**
     * Spec 014 (T011, contracts §1): "Registrar salida". Sin parada es la
     * salida del punto de inicio (`POST …/start`, FR-001); con parada,
     * `POST …/stops/{stop}/depart` (FR-002, FR-010). Usa la versión vigente.
     */
    public function depart(TestCase $test, User $actor, TransportRoute $route, ?TransportRouteStop $stop = null): TestResponse
    {
        $uri = $stop === null
            ? "/api/admin/collection-routes/{$route->id}/start"
            : "/api/admin/collection-routes/{$route->id}/stops/{$stop->id}/depart";

        return $test->actingAs($actor)->postJson($uri, ['expected_version' => $route->fresh()->version]);
    }

    /** Spec 014 (T011, contracts §1): "Registrar llegada" (FR-002, FR-009). */
    public function arrive(TestCase $test, User $actor, TransportRoute $route, TransportRouteStop $stop): TestResponse
    {
        return $test->actingAs($actor)->postJson("/api/admin/collection-routes/{$route->id}/stops/{$stop->id}/arrive", [
            'expected_version' => $route->fresh()->version,
        ]);
    }

    /** Spec 014 (T011, contracts §1): anular una marca (FR-014 a FR-018). */
    public function voidCheckpoint(TestCase $test, User $actor, TransportRoute $route, int $checkpointId, string $reason = 'Marca registrada por error.'): TestResponse
    {
        return $test->actingAs($actor)->postJson("/api/admin/collection-routes/{$route->id}/checkpoints/{$checkpointId}/void", [
            'expected_version' => $route->fresh()->version,
            'reason' => $reason,
        ]);
    }
}
