<?php

namespace Tests\Support;

use App\Models\Branch;
use App\Models\Conciliation;
use App\Models\Organization;
use App\Models\TransportRoute;
use App\Models\TransportSchedule;
use App\Models\TransportScheduleItem;
use App\Models\Treatment;
use App\Models\UnloadReception;
use App\Models\UnloadReceptionGroup;
use App\Models\UnloadReceptionGroupItem;
use App\Models\UnloadRequest;
use App\Models\User;
use App\Models\Waste;
use App\Models\WasteServiceRequest;
use App\Models\WasteServiceRequestItem;
use App\Models\WeightDistribution;
use App\Models\WeightDistributionGroup;
use App\Models\WeightDistributionLine;
use Database\Seeders\WeightDistributionStatusSeeder;
use Database\Seeders\WeightDistributionWorkflowSeeder;
use Illuminate\Foundation\Testing\TestCase;

/**
 * Spec 020 (T007): escenario de los tests de distribución de pesos, sobre
 * `ConciliationScenario` (spec 019), que aporta las organizaciones, los
 * usuarios por rol, el staff y los catálogos.
 *
 *   - Transportadora Subgestor S (`subgestor` = `c->carrier`, rol de negocio
 *     SUBGESTOR activo), receptora PLATFORM B (`receiver`, planta `plant`) y
 *     generadores G1–G3 (`generators`, cada uno con su sede en `branches`).
 *   - `reception`: recepción CLOSED de S en B con dos grupos dentro de
 *     tolerancia (`groupA`, `groupB`):
 *       - groupA (tratamiento "A Incineración"): G1/W1 40 kg y G2/W1 60 kg;
 *         100 cargados, 101 recibidos (+1 %).
 *       - groupB (tratamiento "B Celda"): G1/W2 10 kg y G1/W2 20 kg (dos
 *         líneas del mismo residuo y sede, Clarification 14) y G3/W3 sin
 *         `loaded_weight_kg`; 30 cargados, 30.300 recibidos (+1 %).
 *     Las líneas quedan en `items` (claves A1, A2, B1, B2, B3).
 *   - Variantes (cada una, una recepción nueva con sus líneas):
 *     `outOfToleranceReception()` (un grupo fuera de tolerancia y otro
 *     dentro; `conciliation()` la abre OPEN o AGREED), `externalReception()`
 *     (EXTERNAL), `selfTransportReception()` (el generador G4 en
 *     autotransporte), `gestorPickupReception()` (transportadora = receptora),
 *     `plainCarrierReception()` (transportador T sin rol SUBGESTOR) y
 *     `openReception()` (DECLARED, sin cerrar).
 *   - Organización ajena C (`stranger`), staff y usuarios por rol de S y de B
 *     (ADMINISTRADOR, LOGÍSTICA, OPERACIONES, CONDUCTOR_AUXILIAR).
 *   - `distribution()`: una distribución armada por factories, para los
 *     tests que no pasan por Readiness (matriz, motor, policy).
 */
final class WeightDistributionScenario
{
    public ConciliationScenario $c;

    public Organization $subgestor;

    public Organization $receiver;

    public Organization $stranger;

    public Branch $plant;

    /** @var array<int, Organization> G1–G3 por número */
    public array $generators = [];

    /** @var array<int, Branch> sede de G1–G3 por número */
    public array $branches = [];

    /** @var array<int, Waste> W1–W3 por número */
    public array $wastes = [];

    public Treatment $treatmentA;

    public Treatment $treatmentB;

    public UnloadReception $reception;

    public UnloadReceptionGroup $groupA;

    public UnloadReceptionGroup $groupB;

    /** @var array<string, UnloadReceptionGroupItem> */
    public array $items = [];

    /** @var array<int, array{generator: Organization, branch: Branch, waste: Waste}> origen de cada línea, por id de group item */
    public array $lineOrigins = [];

    public User $subgestorAdmin;

    public User $subgestorLogistics;

    public User $subgestorOperations;

    public User $subgestorDriver;

    public User $receiverAdmin;

    public User $receiverLogistics;

    public User $receiverOperations;

    public User $strangerLogistics;

    public User $staff;

    private ?TransportSchedule $schedule = null;

    private function __construct(private readonly TestCase $test) {}

    public static function make(TestCase $test): self
    {
        $scenario = new self($test);
        $scenario->c = ConciliationScenario::make($test);
        $test->seed(WeightDistributionStatusSeeder::class);
        $test->seed(WeightDistributionWorkflowSeeder::class);

        $scenario->subgestor = $scenario->c->carrier;
        $scenario->receiver = $scenario->c->receiver;
        $scenario->stranger = $scenario->c->stranger;
        $scenario->plant = $scenario->c->plant;

        $scenario->subgestorAdmin = $scenario->c->carrierAdmin;
        $scenario->subgestorLogistics = $scenario->c->carrierLogistics;
        $scenario->subgestorOperations = $scenario->c->carrierOperations;
        $scenario->subgestorDriver = $scenario->c->carrierDriver;
        $scenario->receiverAdmin = $scenario->c->receiverAdmin;
        $scenario->receiverLogistics = $scenario->c->receiverLogistics;
        $scenario->receiverOperations = $scenario->c->receiverOperations;
        $scenario->strangerLogistics = $scenario->c->strangerLogistics;
        $scenario->staff = $scenario->c->staff;

        foreach ([1, 2, 3] as $number) {
            $generator = CollectionRouteScenario::organization('GENERATOR');
            $generator->forceFill(['legal_name' => "Generador {$number}"])->save();
            $scenario->generators[$number] = $generator->fresh();
            $scenario->branches[$number] = Branch::factory()->create(['organization_id' => $generator->id, 'name' => "Sede G{$number}"]);
            $scenario->wastes[$number] = Waste::factory()->create(['name' => "Residuo W{$number}"]);
        }

        $scenario->treatmentA = Treatment::factory()->create(['name' => 'A Incineración']);
        $scenario->treatmentB = Treatment::factory()->create(['name' => 'B Celda']);

        $scenario->reception = $scenario->closedReception($scenario->subgestor, $scenario->plant);
        $scenario->groupA = $scenario->group($scenario->reception, $scenario->treatmentA, $scenario->receiver, '101.000', [
            'A1' => [1, 1, '40.000'],
            'A2' => [2, 1, '60.000'],
        ]);
        $scenario->groupB = $scenario->group($scenario->reception, $scenario->treatmentB, $scenario->receiver, '30.300', [
            'B1' => [1, 2, '10.000'],
            'B2' => [1, 2, '20.000'],
            'B3' => [3, 3, null],
        ]);

        return $scenario;
    }

    /**
     * Recepción CLOSED de S en B con un grupo fuera de tolerancia (100
     * declarados, 90 recibidos; G1/W1 50 y G2/W1 50) y otro dentro (G3/W3 10).
     *
     * @return array{reception: UnloadReception, outOfTolerance: UnloadReceptionGroup, within: UnloadReceptionGroup}
     */
    public function outOfToleranceReception(): array
    {
        $reception = $this->closedReception($this->subgestor, $this->plant, ['requires_conciliation' => true]);

        return [
            'reception' => $reception,
            'outOfTolerance' => $this->group($reception, $this->treatmentA, $this->receiver, '90.000', [
                'X1' => [1, 1, '50.000'],
                'X2' => [2, 1, '50.000'],
            ]),
            'within' => $this->group($reception, $this->treatmentB, $this->receiver, '10.000', [
                'X3' => [3, 3, '10.000'],
            ]),
        ];
    }

    /** Conciliación del grupo (spec 019): abierta, o acordada en `$agreed`. */
    public function conciliation(UnloadReceptionGroup $group, ?string $agreed = null): Conciliation
    {
        return $this->c->conciliation($group, $agreed);
    }

    /** R3: recepción EXTERNAL de S con un gestor de referencia; un grupo dentro de tolerancia. */
    public function externalReception(): UnloadReception
    {
        $reference = CollectionRouteScenario::organization('GESTOR');
        $plant = Branch::factory()->create(['organization_id' => $reference->id, 'name' => 'Planta externa']);
        $reception = $this->closedReception($this->subgestor, $plant, ['mode' => UnloadReception::MODE_EXTERNAL]);
        $this->group($reception, $this->treatmentA, $reference, '50.000', ['E1' => [1, 1, '50.000']]);

        return $reception;
    }

    /** R3: el generador G4 lleva sus propios residuos a la planta de B (autotransporte). */
    public function selfTransportReception(): UnloadReception
    {
        $generator = CollectionRouteScenario::organization('GENERATOR');
        $branch = Branch::factory()->create(['organization_id' => $generator->id, 'name' => 'Sede G4']);
        $reception = $this->closedReception($generator, $this->plant);
        $this->groupWithLines($reception, $this->treatmentA, $this->receiver, '30.000', [
            [$generator, $branch, $this->wastes[1], '30.000'],
        ]);

        return $reception;
    }

    /** R3: la receptora B recoge en G1 y descarga en su planta (transportadora = receptora). */
    public function gestorPickupReception(): UnloadReception
    {
        $reception = $this->closedReception($this->receiver, $this->plant);
        $this->group($reception, $this->treatmentA, $this->receiver, '20.000', ['P1' => [1, 1, '20.000']]);

        return $reception;
    }

    /** R3: transportador T sin rol SUBGESTOR (solo TRANSPORTER) recoge en G1 y G2. */
    public function plainCarrierReception(): UnloadReception
    {
        $carrier = CollectionRouteScenario::organization('TRANSPORTER');
        $reception = $this->closedReception($carrier, $this->plant);
        $this->group($reception, $this->treatmentA, $this->receiver, '40.000', [
            'T1' => [1, 1, '15.000'],
            'T2' => [2, 1, '25.000'],
        ]);

        return $reception;
    }

    /** Recepción de S en B todavía DECLARED (sin cerrar), con un grupo y sus líneas. */
    public function openReception(): UnloadReception
    {
        $reception = $this->reception($this->subgestor, $this->plant, ['status' => UnloadReception::STATUS_DECLARED, 'declared_at' => now()]);
        $this->group($reception, $this->treatmentA, $this->receiver, null, ['O1' => [1, 1, '10.000']]);

        return $reception;
    }

    /**
     * Distribución armada por factories (sin Readiness): un grupo por grupo
     * de la recepción, con base SCALE = lo recibido (o AGREED = lo acordado,
     * si el grupo requería conciliación), y una línea por línea del grupo
     * con sugerencia = lo cargado (0 sin peso). `$quantities`: clave de
     * `items` => cantidad del borrador (por defecto, la sugerencia).
     *
     * @param  array<string, ?string>  $quantities
     * @param  list<string>  $states  estados de la factory (automatic, draftSaved, ...)
     */
    public function distribution(?UnloadReception $reception = null, array $quantities = [], array $states = []): WeightDistribution
    {
        $reception ??= $this->reception;
        $factory = WeightDistribution::factory();

        foreach ($states as $state) {
            $factory = $factory->{$state}();
        }

        $distribution = $factory->create(['unload_reception_id' => $reception->id]);
        $keysById = array_flip(array_map(fn (UnloadReceptionGroupItem $item) => $item->id, $this->items));

        foreach ($reception->groups()->with(['items', 'conciliation'])->orderBy('id')->get() as $receptionGroup) {
            $group = WeightDistributionGroup::factory()->create([
                'weight_distribution_id' => $distribution->id,
                'unload_reception_group_id' => $receptionGroup->id,
                'base_kg' => $receptionGroup->conciliatedWeightKg() ?? '0.000',
                'base_source' => $receptionGroup->requires_conciliation ? WeightDistributionGroup::BASE_AGREED : WeightDistributionGroup::BASE_SCALE,
                'conciliation_id' => $receptionGroup->conciliation?->id,
            ]);

            foreach ($receptionGroup->items->sortBy('id') as $item) {
                $origin = $this->lineOrigins[$item->id];
                $suggested = $item->loaded_weight_kg ?? '0.000';
                $key = $keysById[$item->id] ?? null;

                WeightDistributionLine::factory()->create([
                    'weight_distribution_group_id' => $group->id,
                    'unload_reception_group_item_id' => $item->id,
                    'generator_organization_id' => $origin['generator']->id,
                    'generator_branch_id' => $origin['branch']->id,
                    'waste_id' => $origin['waste']->id,
                    'suggested_kg' => $suggested,
                    'quantity_kg' => $key !== null && array_key_exists($key, $quantities) ? $quantities[$key] : $suggested,
                ]);
            }
        }

        return $distribution->fresh();
    }

    /**
     * Grupo con líneas de G1–G3: `$lines` = clave => [generador, residuo, kg cargados o null].
     * Los cargados del grupo son la suma de sus líneas con peso (spec 015).
     *
     * @param  array<string, array{0: int, 1: int, 2: ?string}>  $lines
     */
    public function group(UnloadReception $reception, Treatment $treatment, Organization $gestor, ?string $receivedKg, array $lines): UnloadReceptionGroup
    {
        $resolved = [];

        foreach ($lines as $key => [$generatorNumber, $wasteNumber, $kg]) {
            $resolved[$key] = [$this->generators[$generatorNumber], $this->branches[$generatorNumber], $this->wastes[$wasteNumber], $kg];
        }

        return $this->groupWithLines($reception, $treatment, $gestor, $receivedKg, $resolved);
    }

    /**
     * Todo en el INSERT: con la recepción CLOSED el trigger de la spec 015
     * congela el grupo y sus líneas.
     *
     * @param  array<int|string, array{0: Organization, 1: Branch, 2: Waste, 3: ?string}>  $lines
     */
    private function groupWithLines(UnloadReception $reception, Treatment $treatment, Organization $gestor, ?string $receivedKg, array $lines): UnloadReceptionGroup
    {
        $loaded = '0.000';
        $missing = 0;

        foreach ($lines as [, , , $kg]) {
            $kg === null ? $missing++ : $loaded = bcadd($loaded, $kg, 3);
        }

        $declared = $receivedKg === null ? null : $loaded;
        $discrepancy = $receivedKg === null ? null : bcsub($receivedKg, $loaded, 3);
        $percentage = $discrepancy === null || bccomp($loaded, '0', 3) === 0 ? null : number_format((float) bcdiv(bcmul($discrepancy, '100', 6), $loaded, 6), 2, '.', '');
        $requiresConciliation = $percentage !== null && abs((float) $percentage) > 2.0;

        $group = UnloadReceptionGroup::factory()->create([
            'unload_reception_id' => $reception->id,
            'treatment_id' => $treatment->id,
            'gestor_organization_id' => $gestor->id,
            'waste_count' => count(array_unique(array_map(fn (array $line) => $line[2]->id, $lines))),
            'generator_count' => count(array_unique(array_map(fn (array $line) => $line[0]->id, $lines))),
            'loaded_weight_kg' => $loaded,
            'missing_weight_count' => $missing,
            'declared_unload_kg' => $declared,
            'remaining_kg' => '0.000',
            'received_weight_kg' => $receivedKg,
            'discrepancy_kg' => $discrepancy,
            'discrepancy_percentage' => $percentage,
            'tolerance_percent' => $receivedKg === null ? null : '2.00',
            'requires_conciliation' => $requiresConciliation,
        ]);

        foreach ($lines as $key => [$generator, $branch, $waste, $kg]) {
            $item = $this->line($group, $generator, $branch, $waste, $kg);

            if (is_string($key)) {
                $this->items[$key] = $item;
            }
        }

        return $group;
    }

    /** Línea del grupo por la cadena del data-model: group_item -> TSI -> WSRI -> WSR (generador y sede). */
    private function line(UnloadReceptionGroup $group, Organization $generator, Branch $branch, Waste $waste, ?string $kg): UnloadReceptionGroupItem
    {
        $request = WasteServiceRequest::factory()->create(['organization_id' => $generator->id, 'branch_id' => $branch->id]);
        $requestItem = WasteServiceRequestItem::factory()->create(['service_request_id' => $request->id, 'waste_id' => $waste->id]);
        $scheduleItem = TransportScheduleItem::factory()->create([
            'transport_schedule_id' => $this->schedule()->id,
            'waste_service_request_item_id' => $requestItem->id,
            'waste_id' => $waste->id,
        ]);

        $item = UnloadReceptionGroupItem::factory()->create([
            'unload_reception_group_id' => $group->id,
            'transport_schedule_item_id' => $scheduleItem->id,
            'loaded_weight_kg' => $kg,
        ]);
        $this->lineOrigins[$item->id] = ['generator' => $generator, 'branch' => $branch, 'waste' => $waste];

        return $item;
    }

    /** Una programación compartida: la cadena de la línea no pasa por ella. */
    private function schedule(): TransportSchedule
    {
        return $this->schedule ??= TransportSchedule::factory()->create();
    }

    /** @param  array<string, mixed>  $overrides */
    private function closedReception(Organization $carrier, Branch $plant, array $overrides = []): UnloadReception
    {
        return $this->reception($carrier, $plant, [
            'status' => UnloadReception::STATUS_CLOSED,
            'declared_at' => now(),
            'weighed_at' => now(),
            'closed_at' => now(),
            'requires_conciliation' => false,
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
}
