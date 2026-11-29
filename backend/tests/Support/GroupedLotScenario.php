<?php

namespace Tests\Support;

use App\Models\Branch;
use App\Models\Certificate;
use App\Models\Conciliation;
use App\Models\Organization;
use App\Models\ReceivedLot;
use App\Models\ReceptionGroupHandling;
use App\Models\TransportScheduleItem;
use App\Models\UnloadReception;
use App\Models\UnloadReceptionGroup;
use App\Models\Waste;
use App\Models\WasteServiceRequest;
use App\Models\WasteServiceRequestItem;
use App\Models\WasteTreatmentExecution;
use App\Models\WeightDistribution;
use App\Models\WeightDistributionGroup;
use App\Models\WeightDistributionLine;
use App\Services\Certificates\CertificateReadiness;
use Illuminate\Foundation\Testing\TestCase;

/**
 * Spec 028 (ejemplo de referencia de la spec, quickstart escenario 1): el
 * Subgestor S lleva en un solo descargue residuos de incineración
 * (tratamiento A del gestor B) de tres generadores: A = G1 (690 kg
 * cargados), B = G2 (310) y C = G3 (480). La planta pesa el grupo en
 * 1.500 kg (con `outOfTolerance`, fuera de tolerancia: se puede acordar la
 * conciliación en 1.545 con `conciliate()`). El grupo queda Agrupado
 * (`handling`, un solo `lot`).
 *
 *   - `distribute()`: distribución SUBGESTOR confirmada A 700, B 320, C 525
 *     (base acordada o de báscula);
 *   - `drafts()`: los borradores de certificado de cada solicitud (Readiness);
 *   - `treat()`: tratamiento finalizado del agrupado con fechas dadas.
 *
 * Sobre `TreatmentScenario` (catálogo y motor de tratamientos) y
 * `CertificateScenario` (organizaciones, usuarios, recepciones).
 */
final class GroupedLotScenario
{
    public TreatmentScenario $t;

    public CertificateScenario $c;

    public Organization $generator3;

    public Branch $branch3;

    /** @var array<string, WasteServiceRequest> A, B, C */
    public array $requests = [];

    /** @var array<string, WasteServiceRequestItem> */
    public array $items = [];

    /** @var array<string, Waste> */
    public array $wastes = [];

    /** @var array<string, TransportScheduleItem> */
    public array $scheduleItems = [];

    public UnloadReception $reception;

    public UnloadReceptionGroup $group;

    public ReceptionGroupHandling $handling;

    public ReceivedLot $lot;

    public ?Conciliation $conciliation = null;

    public ?WeightDistribution $distribution = null;

    private function __construct() {}

    public static function make(TestCase $test, bool $outOfTolerance = true, string $mode = ReceptionGroupHandling::MODE_GROUPED): self
    {
        $s = new self;
        $s->t = TreatmentScenario::make($test);
        $s->c = $s->t->c;
        $c = $s->c;

        $s->generator3 = CollectionRouteScenario::organization('GENERATOR');
        $s->generator3->forceFill(['legal_name' => 'Generador Tres'])->save();
        $s->branch3 = Branch::factory()->create(['organization_id' => $s->generator3->id, 'name' => 'Sede G3']);

        $generators = ['A' => [$c->generator, $c->branch], 'B' => [$c->generator2, $c->branch2], 'C' => [$s->generator3, $s->branch3]];
        $loaded = ['A' => '690.000', 'B' => '310.000', 'C' => '480.000'];
        $lines = [];

        foreach ($generators as $key => [$generator, $branch]) {
            $s->requests[$key] = $c->request($generator, $branch, $c->subgestor, WasteServiceRequest::FLOW_CHAIN);
            $item = $c->item($s->requests[$key], $c->branchTreatments['A'], via: WasteServiceRequest::FLOW_CHAIN);
            $s->items[$key] = $item['item'];
            $s->wastes[$key] = $item['waste'];
            $s->scheduleItems[$key] = $item['scheduleItem'];
            $lines[] = [$item['scheduleItem'], $loaded[$key], $loaded[$key]];
        }

        $s->reception = $c->reception($c->route($c->subgestor), $c->plant, 2, receivedAt: now()->subDays(7));
        $s->group = $c->group($s->reception, $c->branchTreatments['A'], $lines, declared: '1480.000', received: '1500.000',
            handlingMode: $mode, requiresConciliation: $outOfTolerance, generatorCount: 3);
        $s->handling = ReceptionGroupHandling::query()->where('unload_reception_group_id', $s->group->id)->sole();
        $s->lot = $s->handling->lots()->orderBy('id')->firstOrFail();

        return $s;
    }

    /** Spec 019: conciliación del grupo acordada en `$agreed` (sube o baja el tope). */
    public function conciliate(string $agreed = '1545.000'): Conciliation
    {
        return $this->conciliation = $this->c->w->conciliation($this->group->fresh(), $agreed);
    }

    /**
     * Distribución SUBGESTOR (confirmada salvo `$confirm = false`) del
     * descargue: base acordada si hay conciliación, de báscula si no.
     *
     * @param  array<string, string>  $kg  A/B/C => kg
     */
    public function distribute(array $kg = ['A' => '700.000', 'B' => '320.000', 'C' => '525.000'], bool $confirm = true): WeightDistribution
    {
        $factory = WeightDistribution::factory()->subgestor();
        $distribution = ($confirm ? $factory->confirmed() : $factory)->create(['unload_reception_id' => $this->reception->id]);
        $base = array_reduce($kg, fn (string $carry, string $value) => bcadd($carry, $value, 3), '0.000');

        $group = WeightDistributionGroup::factory()->create([
            'weight_distribution_id' => $distribution->id,
            'unload_reception_group_id' => $this->group->id,
            'base_kg' => $base,
            'base_source' => $this->conciliation === null ? WeightDistributionGroup::BASE_SCALE : WeightDistributionGroup::BASE_AGREED,
            'conciliation_id' => $this->conciliation?->id,
        ]);

        foreach ($kg as $key => $quantity) {
            $groupItem = $this->group->items()->where('transport_schedule_item_id', $this->scheduleItems[$key]->id)->sole();

            WeightDistributionLine::factory()->create([
                'weight_distribution_id' => $distribution->id,
                'weight_distribution_group_id' => $group->id,
                'unload_reception_group_item_id' => $groupItem->id,
                'generator_organization_id' => $this->requests[$key]->organization_id,
                'generator_branch_id' => $this->requests[$key]->branch_id,
                'waste_id' => $this->wastes[$key]->id,
                'suggested_kg' => $quantity,
                'quantity_kg' => $quantity,
            ]);
        }

        return $this->distribution = $distribution->fresh();
    }

    /**
     * Borradores de certificado de las tres solicitudes (spec 021, R2).
     *
     * @return array<string, Certificate>
     */
    public function drafts(): array
    {
        $drafts = [];

        foreach ($this->requests as $key => $request) {
            app(CertificateReadiness::class)->evaluate($request->id, $this->c->gestor->id);
            $drafts[$key] = Certificate::query()->where('service_request_id', $request->id)->whereNull('issued_at')->sole();
        }

        return $drafts;
    }

    /** Tratamiento finalizado del agrupado (o del lote dado). */
    public function treat(string $kg, string $startedOn, string $finishedOn, string $method = 'Incineración controlada', ?ReceivedLot $lot = null): WasteTreatmentExecution
    {
        return TreatmentScenario::finalize($this->c->branchTreatments['A'], $this->c->gestorOperations, [($lot ?? $this->lot)->id => $kg], $startedOn, $finishedOn, $method);
    }

    /** Fecha de hace `$days` días en Colombia. */
    public static function daysAgo(int $days): string
    {
        return now('America/Bogota')->subDays($days)->toDateString();
    }
}
