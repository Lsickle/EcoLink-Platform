<?php

namespace Tests\Support;

use App\Models\Branch;
use App\Models\Conciliation;
use App\Models\Organization;
use App\Models\TransportRoute;
use App\Models\UnloadReception;
use App\Models\UnloadReceptionGroup;
use App\Models\UnloadRequest;
use App\Models\User;
use Database\Seeders\BusinessRoleSeeder;
use Database\Seeders\ConciliationStatusSeeder;
use Database\Seeders\ConciliationWorkflowSeeder;
use Database\Seeders\OrganizationStatusSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\PlatformOrganizationSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TransportStatusSeeder;
use Database\Seeders\UnloadRequestStatusSeeder;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\Storage;

/**
 * Spec 019 (T007): escenario de los tests de conciliación, sobre la recepción
 * por punto de descargue de la spec 015.
 *
 *   - `make()` arma con factories (rápido) una recepción CLOSED en modo
 *     PLATFORM de un recorrido de la transportadora A (`carrier`) en una
 *     planta de la receptora B (`receiver`), con un grupo fuera de tolerancia
 *     (`outOfToleranceGroup`: 100 kg declarados, 90 recibidos, tolerancia 2 %)
 *     y otro dentro (`withinToleranceGroup`). Siembra roles, permisos y el
 *     motor de la conciliación (`ConciliationStatusSeeder`,
 *     `ConciliationWorkflowSeeder`).
 *   - `externalGroup()`: recepción EXTERNAL (gestor de referencia, R3).
 *   - `sameOrganizationGroup()`: transportadora = receptora (R3).
 *   - `openReceptionGroup()`: grupo fuera de tolerancia de una recepción sin
 *     cerrar (DECLARED).
 *   - Organización ajena C (`stranger`), usuario staff (`staff`) y usuarios
 *     por rol de A y de B (ADMINISTRADOR, LOGÍSTICA, OPERACIONES y
 *     CONDUCTOR_AUXILIAR).
 *   - `conciliation()`: conciliación del grupo por factory (abierta,
 *     acordada o de una sola parte).
 *   - `fromUnloadFlow()`: el flujo real de la spec 015
 *     (`UnloadReceptionScenario`): recoge A, declara, la planta pesa un 10 %
 *     más con tolerancia 0 y las dos firmas cierran la recepción. Más lento;
 *     para los tests de integración que necesitan el recorrido real.
 */
final class ConciliationScenario
{
    public Organization $carrier;

    public Organization $receiver;

    public Organization $stranger;

    public Organization $platform;

    public Branch $plant;

    public UnloadReception $reception;

    public UnloadReceptionGroup $outOfToleranceGroup;

    public UnloadReceptionGroup $withinToleranceGroup;

    public User $carrierAdmin;

    public User $carrierLogistics;

    public User $carrierOperations;

    public User $carrierDriver;

    public User $receiverAdmin;

    public User $receiverLogistics;

    public User $receiverOperations;

    public User $receiverDriver;

    public User $strangerLogistics;

    public User $staff;

    private ?UnloadReceptionGroup $openReceptionGroup = null;

    private function __construct(private readonly TestCase $test) {}

    public static function make(TestCase $test): self
    {
        self::seedCatalogs($test);

        $scenario = new self($test);
        $scenario->platform = Organization::query()->where('is_platform_tenant', true)->firstOrFail();
        $scenario->carrier = CollectionRouteScenario::organization('SUBGESTOR');
        $scenario->receiver = CollectionRouteScenario::organization('GESTOR');
        $scenario->stranger = CollectionRouteScenario::organization('SUBGESTOR');
        $scenario->plant = Branch::factory()->create(['organization_id' => $scenario->receiver->id, 'name' => 'Planta B']);

        $scenario->reception = $scenario->closedReception($scenario->carrier, $scenario->plant);
        $scenario->outOfToleranceGroup = self::group($scenario->reception, $scenario->receiver, outOfTolerance: true);
        $scenario->withinToleranceGroup = self::group($scenario->reception, $scenario->receiver, outOfTolerance: false);

        $scenario->carrierAdmin = actorWithSeededRoles(['ADMINISTRADOR'], $scenario->carrier->id);
        $scenario->carrierLogistics = actorWithSeededRoles(['LOGÍSTICA'], $scenario->carrier->id);
        $scenario->carrierOperations = actorWithSeededRoles(['OPERACIONES'], $scenario->carrier->id);
        $scenario->carrierDriver = actorWithSeededRoles(['CONDUCTOR_AUXILIAR'], $scenario->carrier->id);
        $scenario->receiverAdmin = actorWithSeededRoles(['ADMINISTRADOR'], $scenario->receiver->id);
        $scenario->receiverLogistics = actorWithSeededRoles(['LOGÍSTICA'], $scenario->receiver->id);
        $scenario->receiverOperations = actorWithSeededRoles(['OPERACIONES'], $scenario->receiver->id);
        $scenario->receiverDriver = actorWithSeededRoles(['CONDUCTOR_AUXILIAR'], $scenario->receiver->id);
        $scenario->strangerLogistics = actorWithSeededRoles(['LOGÍSTICA'], $scenario->stranger->id);
        $scenario->staff = actorWithSeededRoles(['ADMINISTRADOR'], $scenario->platform->id);

        return $scenario;
    }

    public static function seedCatalogs(TestCase $test): void
    {
        foreach ([
            OrganizationStatusSeeder::class, PlatformOrganizationSeeder::class, RoleSeeder::class, PermissionSeeder::class,
            RolePermissionSeeder::class, BusinessRoleSeeder::class, TransportStatusSeeder::class, UnloadRequestStatusSeeder::class,
            ConciliationStatusSeeder::class, ConciliationWorkflowSeeder::class,
        ] as $seeder) {
            $test->seed($seeder);
        }
    }

    /** R3: recepción EXTERNAL de A con un gestor de referencia; un grupo fuera de tolerancia. */
    public function externalGroup(): UnloadReceptionGroup
    {
        $reference = CollectionRouteScenario::organization('GESTOR');
        $plant = Branch::factory()->create(['organization_id' => $reference->id, 'name' => 'Planta externa']);
        $reception = $this->closedReception($this->carrier, $plant, ['mode' => UnloadReception::MODE_EXTERNAL]);

        return self::group($reception, $reference, outOfTolerance: true);
    }

    /** R3: A descarga en su propia planta (transportadora = receptora); un grupo fuera de tolerancia. */
    public function sameOrganizationGroup(): UnloadReceptionGroup
    {
        $plant = Branch::factory()->create(['organization_id' => $this->carrier->id, 'name' => 'Planta propia de A']);
        $reception = $this->closedReception($this->carrier, $plant);

        return self::group($reception, $this->carrier, outOfTolerance: true);
    }

    /** Grupo fuera de tolerancia de una recepción A -> B todavía DECLARED (sin cerrar). */
    public function openReceptionGroup(): UnloadReceptionGroup
    {
        if ($this->openReceptionGroup !== null) {
            return $this->openReceptionGroup;
        }

        $reception = $this->reception($this->carrier, $this->plant, ['status' => UnloadReception::STATUS_DECLARED, 'declared_at' => now()]);

        return $this->openReceptionGroup = self::group($reception, $this->receiver, outOfTolerance: true);
    }

    /**
     * Conciliación del grupo por factory, abierta por la transportadora con el
     * turno en la receptora. Con `$agreed`, acordada en esa cantidad (por la
     * receptora, o por la transportadora si `$singleParty`).
     */
    public function conciliation(UnloadReceptionGroup $group, ?string $agreed = null, bool $singleParty = false, ?User $openedBy = null): Conciliation
    {
        $factory = Conciliation::factory();

        if ($singleParty) {
            $factory = $factory->singleParty($agreed);
        } elseif ($agreed !== null) {
            $factory = $factory->agreed($agreed);
        }

        return $factory->create([
            'unload_reception_group_id' => $group->id,
            'opened_by_user_id' => ($openedBy ?? $this->carrierLogistics)->id,
            'opened_by_organization_id' => ($openedBy ?? $this->carrierLogistics)->tenant_organization_id,
        ])->fresh();
    }

    /**
     * Flujo real de la spec 015: recorrido de G con A recogido (100 kg), B no
     * recogido, descargue en P1 de G declarado por el total y pesado un 10 %
     * más con tolerancia 0, firmado por la planta y el conductor: recepción
     * CLOSED con su grupo fuera de tolerancia. Falsea los discos que usa.
     *
     * @return array{u: UnloadReceptionScenario, reception: UnloadReception, group: UnloadReceptionGroup}
     */
    public static function fromUnloadFlow(TestCase $test): array
    {
        Storage::fake('manifests');
        Storage::fake(config('filesystems.default'));

        $u = UnloadReceptionScenario::make($test);
        $test->seed(ConciliationStatusSeeder::class);
        $test->seed(ConciliationWorkflowSeeder::class);

        $u->setTolerance($u->m->s->gestor, '0.00');
        $u->loadOnlyA(100);
        $stop = $u->m->unload;

        $u->declare($stop)->assertOk();
        $reception = $u->receptionFor($stop);
        $u->weigh($reception, 1.10)->assertOk();
        $u->signAsReceiver($reception)->assertOk();
        $u->signAsCarrier($reception)->assertOk();

        $reception = $reception->fresh();
        $group = $reception->groups()->where('requires_conciliation', true)->firstOrFail();

        return ['u' => $u, 'reception' => $reception, 'group' => $group];
    }

    /** @param  array<string, mixed>  $overrides */
    private function closedReception(Organization $carrier, Branch $plant, array $overrides = []): UnloadReception
    {
        return $this->reception($carrier, $plant, [
            'status' => UnloadReception::STATUS_CLOSED,
            'declared_at' => now(),
            'weighed_at' => now(),
            'closed_at' => now(),
            'requires_conciliation' => true,
            ...$overrides,
        ]);
    }

    /** @param  array<string, mixed>  $attributes */
    private function reception(Organization $carrier, Branch $plant, array $attributes): UnloadReception
    {
        $route = TransportRoute::factory()->trip('FIN')->create(['organization_id' => $carrier->id]);
        $unloadRequest = UnloadRequest::factory()->create([
            'tenant_organization_id' => $carrier->id,
            'carrier_organization_id' => $carrier->id,
            'receiving_branch_id' => $plant->id,
            'transport_route_id' => $route->id,
        ]);

        return UnloadReception::factory()->create([
            'transport_route_id' => $route->id,
            'tenant_organization_id' => $carrier->id,
            'receiving_branch_id' => $plant->id,
            'receiving_organization_id' => $plant->organization_id,
            'unload_request_id' => $unloadRequest->id,
            ...$attributes,
        ]);
    }

    /**
     * Todo en el INSERT: con la recepción CLOSED el trigger de la spec 015
     * congela el grupo. Fuera de tolerancia: 100 declarados, 90 recibidos
     * (-10 %, tolerancia 2 %); dentro: 100 y 101 (+1 %).
     */
    private static function group(UnloadReception $reception, Organization $gestor, bool $outOfTolerance): UnloadReceptionGroup
    {
        return UnloadReceptionGroup::factory()->create([
            'unload_reception_id' => $reception->id,
            'gestor_organization_id' => $gestor->id,
            ...($outOfTolerance ? self::weights('90.000', '-10.000', '-10.00', true) : self::weights('101.000', '1.000', '1.00', false)),
        ]);
    }

    /** @return array<string, mixed> */
    private static function weights(string $received, string $discrepancy, string $percentage, bool $requiresConciliation): array
    {
        return [
            'loaded_weight_kg' => '100.000',
            'declared_unload_kg' => '100.000',
            'remaining_kg' => '0.000',
            'received_weight_kg' => $received,
            'discrepancy_kg' => $discrepancy,
            'discrepancy_percentage' => $percentage,
            'tolerance_percent' => '2.00',
            'requires_conciliation' => $requiresConciliation,
        ];
    }
}
