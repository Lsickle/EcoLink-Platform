<?php

namespace Tests\Support;

use App\Models\Branch;
use App\Models\BranchTreatment;
use App\Models\Certificate;
use App\Models\Organization;
use App\Models\ReceptionGroupHandling;
use App\Models\ServiceItemStatus;
use App\Models\ServiceStatus;
use App\Models\TransportRoute;
use App\Models\TransportRouteStop;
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
use App\Models\WasteTreatmentApproval;
use App\Models\WeightDistribution;
use App\Models\WeightDistributionGroup;
use App\Models\WeightDistributionLine;
use App\Services\ReceivedLots\ReceivedLotProvisioner;
use Database\Seeders\CertificateStatusSeeder;
use Database\Seeders\CertificateWorkflowSeeder;
use Database\Seeders\RespelStatusSeeder;
use Database\Seeders\ServiceItemStatusSeeder;
use Database\Seeders\ServiceStatusSeeder;
use Illuminate\Foundation\Testing\TestCase;

/**
 * Spec 021 (T007): escenario de los tests de certificados, sobre
 * `WeightDistributionScenario` (spec 020), que aporta las organizaciones,
 * los catálogos, el staff y el motor de la distribución. A diferencia de la
 * 020 (una solicitud por línea), aquí cada caso arma **solicitudes reales con
 * varios ítems** y la cadena completa que usa Readiness (R2):
 * `waste_service_request_items.waste_treatment_approval_id ->
 * waste_treatment_approvals.branch_treatment_id ->
 * branch_treatments.organization_id` (el gestor), programación activa,
 * recepción CLOSED, grupo, línea de grupo y distribución.
 *
 * Organizaciones:
 *   - `gestor` B (= receptora de la 020, planta `plant`, tratamientos A y B en
 *     `branchTreatments`), `gestor2` (planta `plant2`, tratamiento A);
 *   - `subgestor` S (rol de negocio SUBGESTOR activo), `plainCarrier` T (solo
 *     TRANSPORTER: transportador sin rol Subgestor);
 *   - `generator` G1 (con sede `branch` y organización **matriz** `parent`,
 *     RN-188) y `generator2` G2 (sede `branch2`, sin matriz);
 *   - `externalGestor` E (gestor externo de una recepción EXTERNAL),
 *     `stranger` (ajena) y la plataforma (`staff`).
 *
 * Casos (arreglos con la solicitud, sus ítems, residuos, recepciones y
 * distribuciones):
 *   - `direct` (`directCase()`): G1, flujo DIRECT (sin Subgestor),
 *     transporta T. W1 (tratamiento A, 100 kg cargados) se descarga parcial
 *     (60) en la parada 2 y el remanente (40) en la parada 3 del mismo
 *     recorrido; W2 (tratamiento B, 30) completo en la parada 2. Además un
 *     ítem ACEPTADO **retirado en sitio** (`withdrawn`) y otro con la
 *     **programación cancelada** (`cancelled`). Distribuciones AUTOMATIC
 *     confirmadas (`withRemainder: false` deja el remanente pendiente;
 *     `confirm: false`, las distribuciones en borrador).
 *   - `chain` (`chainCase()`): G2, contraparte S con flujo CHAIN (o
 *     DELEGATED), gestor B; transporta S; distribución SUBGESTOR confirmada.
 *   - `legacySubgestorCase()`: como chain pero sin contraparte (filas
 *     anteriores al 2026-08-18): R4 cae a la transportadora en modo
 *     SUBGESTOR.
 *   - `twoGestors`: G1 con W1 para B (25 kg) y W2 para `gestor2` (15 kg),
 *     dos descargues de T.
 *   - `zeroKgCase()`: W1 50 kg y W2 0 kg distribuidos (`allZero: true`: solo
 *     el residuo en 0 kg).
 *   - `externalCase()`: G1, recepción EXTERNAL de S en la planta de E.
 *
 * Usuarios: del gestor por rol (`gestorAdmin`, `gestorOperations`,
 * `gestorTechnician`, `gestorLogistics`, `gestorDriver`), `gestor2Admin`, del
 * Subgestor (`subgestorAdmin`, `subgestorLogistics`, `subgestorOperations`,
 * `subgestorDriver`), del generador (`generatorAdmin`,
 * `generatorOperations`, `generator2Admin`), de la matriz (`parentAdmin`),
 * del transportador T (`carrierAdmin`), `strangerAdmin` y `staff`.
 *
 * `certificate()`: certificado por factory para un caso (sin pasar por
 * Readiness), para policy, bandeja y motor.
 */
final class CertificateScenario
{
    public WeightDistributionScenario $w;

    public Organization $gestor;

    public Organization $gestor2;

    public Organization $subgestor;

    public Organization $plainCarrier;

    public Organization $generator;

    public Organization $generator2;

    public Organization $parent;

    public Organization $externalGestor;

    public Organization $stranger;

    public Organization $platform;

    public Branch $plant;

    public Branch $plant2;

    public Branch $externalPlant;

    public Branch $branch;

    public Branch $branch2;

    public Treatment $treatmentA;

    public Treatment $treatmentB;

    /** @var array{A: BranchTreatment, B: BranchTreatment, gestor2A: BranchTreatment, externalA: BranchTreatment} */
    public array $branchTreatments;

    /** @var array<string, mixed> */
    public array $direct;

    /** @var array<string, mixed> */
    public array $chain;

    /** @var array<string, mixed> */
    public array $twoGestors;

    public User $gestorAdmin;

    public User $gestorOperations;

    public User $gestorTechnician;

    public User $gestorLogistics;

    public User $gestorDriver;

    public User $gestor2Admin;

    public User $subgestorAdmin;

    public User $subgestorLogistics;

    public User $subgestorOperations;

    public User $subgestorDriver;

    public User $generatorAdmin;

    public User $generatorOperations;

    public User $generator2Admin;

    public User $parentAdmin;

    public User $carrierAdmin;

    public User $strangerAdmin;

    public User $staff;

    private ?TransportSchedule $schedule = null;

    private int $wasteCounter = 0;

    private function __construct(private readonly TestCase $test) {}

    public static function make(TestCase $test): self
    {
        $s = new self($test);
        $s->w = WeightDistributionScenario::make($test);

        foreach ([RespelStatusSeeder::class, ServiceStatusSeeder::class, ServiceItemStatusSeeder::class, CertificateStatusSeeder::class, CertificateWorkflowSeeder::class] as $seeder) {
            $test->seed($seeder);
        }

        $s->platform = $s->w->c->platform;
        $s->gestor = $s->w->receiver;
        $s->plant = $s->w->plant;
        $s->subgestor = $s->w->subgestor;
        $s->stranger = $s->w->stranger;
        $s->staff = $s->w->staff;
        $s->treatmentA = $s->w->treatmentA;
        $s->treatmentB = $s->w->treatmentB;

        $s->gestor2 = CollectionRouteScenario::organization('GESTOR');
        $s->gestor2->forceFill(['legal_name' => 'Gestor Dos'])->save();
        $s->plant2 = Branch::factory()->create(['organization_id' => $s->gestor2->id, 'name' => 'Planta Gestor Dos']);
        $s->externalGestor = CollectionRouteScenario::organization('GESTOR');
        $s->externalGestor->forceFill(['legal_name' => 'Gestor Externo'])->save();
        $s->externalPlant = Branch::factory()->create(['organization_id' => $s->externalGestor->id, 'name' => 'Planta externa']);
        $s->plainCarrier = CollectionRouteScenario::organization('TRANSPORTER');

        $s->parent = CollectionRouteScenario::organization('GENERATOR');
        $s->parent->forceFill(['legal_name' => 'Matriz de G1'])->save();
        $s->generator = $s->w->generators[1];
        $s->generator->forceFill(['parent_organization_id' => $s->parent->id])->save();
        $s->generator = $s->generator->fresh();
        $s->branch = $s->w->branches[1];
        $s->generator2 = $s->w->generators[2];
        $s->branch2 = $s->w->branches[2];

        $s->branchTreatments = [
            'A' => BranchTreatment::factory()->create(['organization_id' => $s->gestor->id, 'branch_id' => $s->plant->id, 'treatment_id' => $s->treatmentA->id]),
            'B' => BranchTreatment::factory()->create(['organization_id' => $s->gestor->id, 'branch_id' => $s->plant->id, 'treatment_id' => $s->treatmentB->id]),
            'gestor2A' => BranchTreatment::factory()->create(['organization_id' => $s->gestor2->id, 'branch_id' => $s->plant2->id, 'treatment_id' => $s->treatmentA->id]),
            'externalA' => BranchTreatment::factory()->create(['organization_id' => $s->externalGestor->id, 'branch_id' => $s->externalPlant->id, 'treatment_id' => $s->treatmentA->id]),
        ];

        $s->gestorAdmin = $s->w->receiverAdmin;
        $s->gestorOperations = $s->w->receiverOperations;
        $s->gestorLogistics = $s->w->receiverLogistics;
        $s->gestorDriver = $s->w->c->receiverDriver;
        $s->gestorTechnician = actorWithSeededRoles(['TECNICO_AMBIENTAL'], $s->gestor->id);
        $s->gestor2Admin = actorWithSeededRoles(['ADMINISTRADOR'], $s->gestor2->id);
        $s->subgestorAdmin = $s->w->subgestorAdmin;
        $s->subgestorLogistics = $s->w->subgestorLogistics;
        $s->subgestorOperations = $s->w->subgestorOperations;
        $s->subgestorDriver = $s->w->subgestorDriver;
        $s->generatorAdmin = actorWithSeededRoles(['ADMINISTRADOR'], $s->generator->id);
        $s->generatorOperations = actorWithSeededRoles(['OPERACIONES'], $s->generator->id);
        $s->generator2Admin = actorWithSeededRoles(['ADMINISTRADOR'], $s->generator2->id);
        $s->parentAdmin = actorWithSeededRoles(['ADMINISTRADOR'], $s->parent->id);
        $s->carrierAdmin = actorWithSeededRoles(['ADMINISTRADOR'], $s->plainCarrier->id);
        $s->strangerAdmin = actorWithSeededRoles(['ADMINISTRADOR'], $s->stranger->id);

        $s->direct = $s->directCase();
        $s->chain = $s->chainCase();
        $s->twoGestors = $s->twoGestorsCase();

        return $s;
    }

    /**
     * R2, R5: G1 sin Subgestor (DIRECT), transporta T. W1 parcial (60 de 100)
     * en la parada 2 y su remanente (40) en la parada 3; W2 completo (30) en
     * la parada 2; un ítem retirado en sitio y otro con la programación
     * cancelada.
     *
     * @return array{request: WasteServiceRequest, items: array<int, WasteServiceRequestItem>, wastes: array<int, Waste>, withdrawn: WasteServiceRequestItem, cancelled: WasteServiceRequestItem, route: TransportRoute, partial: UnloadReception, remainder: ?UnloadReception, distributions: list<WeightDistribution>}
     */
    public function directCase(bool $withRemainder = true, bool $confirm = true): array
    {
        $request = $this->request($this->generator, $this->branch, $this->gestor, WasteServiceRequest::FLOW_DIRECT);
        $w1 = $this->item($request, $this->branchTreatments['A']);
        $w2 = $this->item($request, $this->branchTreatments['B']);
        $route = $this->route($this->plainCarrier);

        $partial = $this->reception($route, $this->plant, 2, receivedAt: now()->subDays(3));
        $this->group($partial, $this->branchTreatments['A'], [[$w1['scheduleItem'], '100.000', '60.000']], declared: '60.000', received: '60.000');
        $this->group($partial, $this->branchTreatments['B'], [[$w2['scheduleItem'], '30.000', '30.000']], declared: '30.000', received: '30.000');
        $distributions = [$this->distribute($partial, $confirm)];

        $remainder = null;

        if ($withRemainder) {
            $remainder = $this->reception($route, $this->plant, 3, receivedAt: now()->subDays(2));
            $this->group($remainder, $this->branchTreatments['A'], [[$w1['scheduleItem'], '40.000', '40.000']], declared: '40.000', received: '40.000');
            $distributions[] = $this->distribute($remainder, $confirm);
        }

        $withdrawnStop = TransportRouteStop::factory()->create(['transport_route_id' => $route->id, 'stop_sequence' => 1]);
        $withdrawn = $this->item($request, $this->branchTreatments['A'], scheduled: false)['item'];
        $withdrawn->forceFill([
            'added_on_site_at' => now()->subDays(4),
            'added_on_site_by' => $this->carrierAdmin->id,
            'added_on_site_stop_id' => $withdrawnStop->id,
            'withdrawn_at' => now()->subDays(4),
            'withdrawn_by' => $this->carrierAdmin->id,
            'withdrawal_reason' => 'No estaba listo en el punto.',
        ])->save();

        $cancelled = $this->item($request, $this->branchTreatments['B'], scheduled: false)['item'];
        TransportScheduleItem::factory()->create([
            'transport_schedule_id' => $this->schedule()->id,
            'waste_service_request_item_id' => $cancelled->id,
            'waste_id' => $cancelled->waste_id,
            'is_active' => false,
        ]);

        return [
            'request' => $request->fresh(),
            'items' => [1 => $w1['item'], 2 => $w2['item']],
            'wastes' => [1 => $w1['waste'], 2 => $w2['waste']],
            'withdrawn' => $withdrawn->fresh(),
            'cancelled' => $cancelled->fresh(),
            'route' => $route,
            'partial' => $partial->fresh(),
            'remainder' => $remainder?->fresh(),
            'distributions' => $distributions,
        ];
    }

    /**
     * R4: G2 con contraparte S (rol SUBGESTOR) en CHAIN (reenvío) o
     * DELEGATED (delegación); gestor B; transporta S (modo SUBGESTOR).
     *
     * @return array{request: WasteServiceRequest, items: array<int, WasteServiceRequestItem>, wastes: array<int, Waste>, reception: UnloadReception, distribution: WeightDistribution}
     */
    public function chainCase(string $flowType = WasteServiceRequest::FLOW_CHAIN, bool $confirm = true): array
    {
        $request = $this->request($this->generator2, $this->branch2, $this->subgestor, $flowType);
        $item = $this->item($request, $this->branchTreatments['A'], via: $flowType);
        $reception = $this->reception($this->route($this->subgestor), $this->plant, 2);
        $this->group($reception, $this->branchTreatments['A'], [[$item['scheduleItem'], '50.000', '50.000']], declared: '50.000', received: '50.000');

        return [
            'request' => $request->fresh(),
            'items' => [1 => $item['item']],
            'wastes' => [1 => $item['waste']],
            'reception' => $reception->fresh(),
            'distribution' => $this->distribute($reception, $confirm),
        ];
    }

    /**
     * R4 (fallback): solicitud anterior al destinatario (sin contraparte), G2,
     * transportada por S en modo SUBGESTOR.
     *
     * @return array{request: WasteServiceRequest, items: array<int, WasteServiceRequestItem>, wastes: array<int, Waste>, reception: UnloadReception, distribution: WeightDistribution}
     */
    public function legacySubgestorCase(): array
    {
        $request = $this->request($this->generator2, $this->branch2, null, null);
        $item = $this->item($request, $this->branchTreatments['A']);
        $reception = $this->reception($this->route($this->subgestor), $this->plant, 2);
        $this->group($reception, $this->branchTreatments['A'], [[$item['scheduleItem'], '20.000', '20.000']], declared: '20.000', received: '20.000');

        return [
            'request' => $request->fresh(),
            'items' => [1 => $item['item']],
            'wastes' => [1 => $item['waste']],
            'reception' => $reception->fresh(),
            'distribution' => $this->distribute($reception),
        ];
    }

    /**
     * Clarification 5: G1 con W1 para B (25 kg) y W2 para `gestor2` (15 kg),
     * dos descargues de T en el mismo recorrido.
     *
     * @return array{request: WasteServiceRequest, items: list<WasteServiceRequestItem>, wastes: list<Waste>, receptions: list<UnloadReception>, distributions: list<WeightDistribution>}
     */
    public function twoGestorsCase(): array
    {
        $request = $this->request($this->generator, $this->branch, $this->gestor, WasteServiceRequest::FLOW_DIRECT);
        $toGestor = $this->item($request, $this->branchTreatments['A']);
        $toGestor2 = $this->item($request, $this->branchTreatments['gestor2A']);
        $route = $this->route($this->plainCarrier);

        $first = $this->reception($route, $this->plant, 2);
        $this->group($first, $this->branchTreatments['A'], [[$toGestor['scheduleItem'], '25.000', '25.000']], declared: '25.000', received: '25.000');
        $second = $this->reception($route, $this->plant2, 3);
        $this->group($second, $this->branchTreatments['gestor2A'], [[$toGestor2['scheduleItem'], '15.000', '15.000']], declared: '15.000', received: '15.000');

        return [
            'request' => $request->fresh(),
            'items' => [$toGestor['item'], $toGestor2['item']],
            'wastes' => [$toGestor['waste'], $toGestor2['waste']],
            'receptions' => [$first->fresh(), $second->fresh()],
            'distributions' => [$this->distribute($first), $this->distribute($second)],
        ];
    }

    /**
     * Clarification 25: W1 50 kg y W2 0 kg distribuidos para B (o, con
     * `allZero`, solo W2 en 0 kg). Transporta T.
     *
     * @return array{request: WasteServiceRequest, items: list<WasteServiceRequestItem>, wastes: list<Waste>, reception: UnloadReception, distribution: WeightDistribution}
     */
    public function zeroKgCase(bool $allZero = false): array
    {
        $request = $this->request($this->generator, $this->branch, $this->gestor, WasteServiceRequest::FLOW_DIRECT);
        $reception = $this->reception($this->route($this->plainCarrier), $this->plant, 2);
        $items = [];
        $wastes = [];

        if (! $allZero) {
            $kept = $this->item($request, $this->branchTreatments['A']);
            $this->group($reception, $this->branchTreatments['A'], [[$kept['scheduleItem'], '50.000', '50.000']], declared: '50.000', received: '50.000');
            $items[] = $kept['item'];
            $wastes[] = $kept['waste'];
        }

        // Sin peso cargado y 0 kg recibidos: la línea queda en 0.
        $zero = $this->item($request, $this->branchTreatments['B']);
        $this->group($reception, $this->branchTreatments['B'], [[$zero['scheduleItem'], null, null]], declared: null, received: '0.000');
        $items[] = $zero['item'];
        $wastes[] = $zero['waste'];

        return [
            'request' => $request->fresh(),
            'items' => $items,
            'wastes' => $wastes,
            'reception' => $reception->fresh(),
            'distribution' => $this->distribute($reception),
        ];
    }

    /**
     * R3: G1 con W1 para el gestor externo E; recepción EXTERNAL de S en la
     * planta de E, distribución confirmada (no genera certificado EcoLink).
     *
     * @return array{request: WasteServiceRequest, items: list<WasteServiceRequestItem>, wastes: list<Waste>, reception: UnloadReception, distribution: WeightDistribution}
     */
    public function externalCase(): array
    {
        $request = $this->request($this->generator, $this->branch, $this->subgestor, WasteServiceRequest::FLOW_CHAIN, $this->externalGestor);
        $item = $this->item($request, $this->branchTreatments['externalA'], via: WasteServiceRequest::FLOW_CHAIN);
        $reception = $this->reception($this->route($this->subgestor), $this->externalPlant, 2, UnloadReception::MODE_EXTERNAL);
        $this->group($reception, $this->branchTreatments['externalA'], [[$item['scheduleItem'], '35.000', '35.000']], declared: '35.000', received: '35.000');

        return [
            'request' => $request->fresh(),
            'items' => [$item['item']],
            'wastes' => [$item['waste']],
            'reception' => $reception->fresh(),
            'distribution' => $this->distribute($reception),
        ];
    }

    /**
     * Certificado por factory (sin Readiness) de un caso, para el gestor B.
     * Con el caso `chain`, el Subgestor es S. `$states`: estados de la
     * factory (`issued`, `pendingEnablement`, `available`, `revoked`).
     *
     * @param  array<string, mixed>  $case
     * @param  list<string>  $states
     * @param  array<string, mixed>  $attributes
     */
    public function certificate(array $case, array $states = [], array $attributes = []): Certificate
    {
        $request = $case['request'];
        $factory = Certificate::factory();

        foreach ($states as $state) {
            $factory = $factory->{$state}();
        }

        $subgestor = in_array($request->effectiveFlowType(), [WasteServiceRequest::FLOW_CHAIN, WasteServiceRequest::FLOW_DELEGATED], true)
            ? $request->counterparty_organization_id
            : null;

        return $factory->create([
            'service_request_id' => $request->id,
            'gestor_organization_id' => $this->gestor->id,
            'tenant_organization_id' => $this->gestor->id,
            'generator_organization_id' => $request->organization_id,
            'generator_branch_id' => $request->branch_id,
            'subgestor_organization_id' => $subgestor,
            ...$attributes,
        ])->fresh();
    }

    /** Σ de las líneas de distribución confirmadas vigentes de un residuo de la solicitud. */
    public function distributedKg(WasteServiceRequest $request, Waste $waste): string
    {
        $sum = WeightDistributionLine::query()
            ->join('weight_distributions as d', 'd.id', '=', 'weight_distribution_lines.weight_distribution_id')
            ->join('unload_reception_group_items as gi', 'gi.id', '=', 'weight_distribution_lines.unload_reception_group_item_id')
            ->join('transport_schedule_items as tsi', 'tsi.id', '=', 'gi.transport_schedule_item_id')
            ->join('waste_service_request_items as wsri', 'wsri.id', '=', 'tsi.waste_service_request_item_id')
            ->whereNotNull('d.confirmed_at')
            ->whereNull('d.annulled_at')
            ->where('wsri.service_request_id', $request->id)
            ->where('weight_distribution_lines.waste_id', $waste->id)
            ->sum('weight_distribution_lines.quantity_kg');

        return number_format((float) $sum, 3, '.', '');
    }

    /** R2: gestor de un ítem por la cadena evaluación -> tratamiento por sede. */
    public function gestorOf(WasteServiceRequestItem $item): int
    {
        return (int) $item->wasteTreatmentApproval->branchTreatment->organization_id;
    }

    /**
     * Distribución de una recepción: un grupo por grupo (base SCALE = lo
     * recibido) y una línea por línea, con la cantidad = lo descargado del
     * ítem (0 sin peso). SUBGESTOR si la transportadora es S; AUTOMATIC si no.
     * `$quantities`: id de group item => cantidad.
     *
     * @param  array<int, string>  $quantities
     */
    public function distribute(UnloadReception $reception, bool $confirm = true, array $quantities = []): WeightDistribution
    {
        $factory = WeightDistribution::factory();
        $factory = $reception->tenant_organization_id === $this->subgestor->id ? $factory->subgestor() : $factory->automatic();
        $distribution = ($confirm ? $factory->confirmed() : $factory)->create(['unload_reception_id' => $reception->id]);

        foreach ($reception->groups()->with('items.scheduleItem.wasteServiceRequestItem.serviceRequest')->orderBy('id')->get() as $receptionGroup) {
            $group = WeightDistributionGroup::factory()->create([
                'weight_distribution_id' => $distribution->id,
                'unload_reception_group_id' => $receptionGroup->id,
                'base_kg' => $receptionGroup->received_weight_kg ?? '0.000',
                'base_source' => WeightDistributionGroup::BASE_SCALE,
                'conciliation_id' => null,
            ]);

            foreach ($receptionGroup->items->sortBy('id') as $groupItem) {
                $requestItem = $groupItem->scheduleItem->wasteServiceRequestItem;
                $quantity = $quantities[$groupItem->id] ?? ($groupItem->unloaded_weight_kg ?? '0.000');

                WeightDistributionLine::factory()->create([
                    'weight_distribution_id' => $distribution->id,
                    'weight_distribution_group_id' => $group->id,
                    'unload_reception_group_item_id' => $groupItem->id,
                    'generator_organization_id' => $requestItem->serviceRequest->organization_id,
                    'generator_branch_id' => $requestItem->serviceRequest->branch_id,
                    'waste_id' => $requestItem->waste_id,
                    'suggested_kg' => $quantity,
                    'quantity_kg' => $quantity,
                ]);
            }
        }

        return $distribution->fresh();
    }

    /** Solicitud APROBADA del generador con su contraparte y flujo (spec 011/012). */
    public function request(Organization $generator, Branch $branch, ?Organization $counterparty, ?string $flowType, ?Organization $gestor = null): WasteServiceRequest
    {
        $request = WasteServiceRequest::factory()->create([
            'organization_id' => $generator->id,
            'tenant_organization_id' => $generator->id,
            'branch_id' => $branch->id,
            'counterparty_organization_id' => $counterparty?->id,
            'gestor_organization_id' => ($gestor ?? $this->gestor)->id,
        ]);

        $request->forceFill([
            'service_status_id' => ServiceStatus::query()->whereNull('organization_id')->where('code', 'APPROVED')->value('id'),
            'flow_type' => $flowType,
            'intermediary_decided_at' => $flowType === WasteServiceRequest::FLOW_CHAIN ? now()->subWeek() : null,
            'decided_at' => now()->subWeek(),
        ])->save();

        return $request->fresh();
    }

    /**
     * Ítem ACEPTADO con su evaluación viable en el tratamiento por sede del
     * gestor (reenviada por S en CHAIN, delegada en DELEGATED) y, si
     * `$scheduled`, su programación activa.
     *
     * @return array{item: WasteServiceRequestItem, waste: Waste, scheduleItem: ?TransportScheduleItem}
     */
    public function item(WasteServiceRequest $request, BranchTreatment $branchTreatment, ?string $via = null, bool $scheduled = true): array
    {
        $this->wasteCounter++;
        $waste = Waste::factory()->create([
            'organization_id' => $request->organization_id,
            'status' => Waste::STATUS_APPROVED,
            'name' => "Residuo C{$this->wasteCounter}",
        ]);
        $approval = WasteTreatmentApproval::factory()->viable()->create([
            'organization_id' => $branchTreatment->organization_id,
            'waste_id' => $waste->id,
            'branch_treatment_id' => $branchTreatment->id,
            'forwarded_by_organization_id' => $via === WasteServiceRequest::FLOW_CHAIN ? $this->subgestor->id : null,
            'delegated_by_organization_id' => $via === WasteServiceRequest::FLOW_DELEGATED ? $this->subgestor->id : null,
        ]);

        if ($via === WasteServiceRequest::FLOW_CHAIN) {
            $approval->forceFill(['intermediary_technical_status' => 'APPROVED'])->save();
        }

        $item = WasteServiceRequestItem::factory()->create([
            'service_request_id' => $request->id,
            'item_sequence' => $request->items()->count() + 1,
            'waste_id' => $waste->id,
            'waste_treatment_approval_id' => $approval->id,
            'waste_name_snapshot' => $waste->name,
            'item_status_id' => ServiceItemStatus::query()->where('code', 'ACCEPTED')->value('id'),
        ]);

        $scheduleItem = $scheduled ? TransportScheduleItem::factory()->create([
            'transport_schedule_id' => $this->schedule()->id,
            'waste_service_request_item_id' => $item->id,
            'waste_id' => $waste->id,
        ]) : null;

        return ['item' => $item, 'waste' => $waste, 'scheduleItem' => $scheduleItem];
    }

    public function route(Organization $carrier): TransportRoute
    {
        return TransportRoute::factory()->trip('FIN')->create(['organization_id' => $carrier->id]);
    }

    /** Recepción CLOSED en la parada UNLOAD `$sequence` del recorrido, pesada en `$receivedAt`. */
    public function reception(TransportRoute $route, Branch $plant, int $sequence, string $mode = UnloadReception::MODE_PLATFORM, mixed $receivedAt = null): UnloadReception
    {
        $receivedAt ??= now()->subDay();
        $stop = TransportRouteStop::factory()->unload($plant)->create(['transport_route_id' => $route->id, 'stop_sequence' => $sequence]);
        // Spec 016 (aclaración 22): una solicitud de descargue abierta por planta y recorrido; el remanente la reutiliza.
        $unloadRequest = UnloadRequest::query()->where('transport_route_id', $route->id)->where('receiving_branch_id', $plant->id)->first()
            ?? UnloadRequest::factory()->create([
                'tenant_organization_id' => $route->organization_id,
                'carrier_organization_id' => $route->organization_id,
                'receiving_branch_id' => $plant->id,
                'transport_route_id' => $route->id,
            ]);

        return UnloadReception::factory()->create([
            'transport_route_id' => $route->id,
            'transport_route_stop_id' => $stop->id,
            'tenant_organization_id' => $route->organization_id,
            'receiving_branch_id' => $plant->id,
            'receiving_organization_id' => $plant->organization_id,
            'unload_request_id' => $unloadRequest->id,
            'mode' => $mode,
            'status' => UnloadReception::STATUS_CLOSED,
            'declared_at' => $receivedAt,
            'weighed_at' => $receivedAt,
            'closed_at' => $receivedAt,
            'requires_conciliation' => false,
        ]);
    }

    /**
     * Grupo del tratamiento por sede, todo en el INSERT (la recepción CLOSED
     * congela grupo y líneas). `$lines`: [programación, kg cargados, kg
     * descargados]; lo cargado del grupo es la suma de lo que tiene peso.
     *
     * @param  list<array{0: TransportScheduleItem, 1: ?string, 2: ?string}>  $lines
     */
    public function group(UnloadReception $reception, BranchTreatment $branchTreatment, array $lines, ?string $declared, ?string $received, string $handlingMode = ReceptionGroupHandling::MODE_PER_WASTE, bool $requiresConciliation = false, int $generatorCount = 1): UnloadReceptionGroup
    {
        $loaded = '0.000';
        $missing = 0;

        foreach ($lines as [, $kg]) {
            $kg === null ? $missing++ : $loaded = bcadd($loaded, $kg, 3);
        }

        $remaining = $declared === null ? '0.000' : (bccomp($loaded, $declared, 3) === 1 ? bcsub($loaded, $declared, 3) : '0.000');

        $group = UnloadReceptionGroup::factory()->create([
            'unload_reception_id' => $reception->id,
            'treatment_id' => $branchTreatment->treatment_id,
            'gestor_organization_id' => $branchTreatment->organization_id,
            'waste_count' => count($lines),
            'generator_count' => $generatorCount,
            'loaded_weight_kg' => $loaded,
            'missing_weight_count' => $missing,
            'declared_unload_kg' => $declared,
            'partial_reason' => bccomp($remaining, '0', 3) === 1 ? 'La planta recibió solo una parte.' : null,
            'remaining_kg' => $remaining,
            'received_weight_kg' => $received,
            'discrepancy_kg' => $received === null || $declared === null ? null : bcsub($received, $declared, 3),
            'discrepancy_percentage' => $received === null || $declared === null || bccomp($declared, '0', 3) === 0 ? null : '0.00',
            'tolerance_percent' => '2.00',
            'requires_conciliation' => $requiresConciliation,
        ]);

        foreach ($lines as [$scheduleItem, $kg, $unloaded]) {
            UnloadReceptionGroupItem::factory()->create([
                'unload_reception_group_id' => $group->id,
                'transport_schedule_item_id' => $scheduleItem->id,
                'loaded_weight_kg' => $kg,
                'unloaded_weight_kg' => $unloaded,
            ]);
        }

        // Spec 028 (FR-018): como los grupos ya cerrados al migrar, Por residuo
        // (o el modo pedido).
        if ($reception->mode === UnloadReception::MODE_PLATFORM && $reception->status === UnloadReception::STATUS_CLOSED) {
            ReceivedLotProvisioner::provisionGroup($group, $handlingMode, $handlingMode);
        }

        return $group;
    }

    private function schedule(): TransportSchedule
    {
        return $this->schedule ??= TransportSchedule::factory()->create();
    }
}
