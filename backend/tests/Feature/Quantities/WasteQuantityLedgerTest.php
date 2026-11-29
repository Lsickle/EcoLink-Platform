<?php

use App\Models\Certificate;
use App\Models\ReceivedLot;
use App\Models\ReceptionGroupHandling;
use App\Models\TransportScheduleItem;
use App\Models\WasteQuantityEvent;
use App\Models\WasteServiceRequest;
use App\Models\WasteServiceRequestItem;
use App\Models\WasteTreatmentExecution;
use App\Services\Certificates\CertificateService;
use App\Services\Quantities\WasteQuantityLedger;
use App\Services\Treatments\TreatmentExecutionService;
use App\Services\WeightDistribution\WeightDistributionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\CertificateScenario;
use Tests\Support\GroupedLotScenario as G;
use Tests\Support\ManifestLoadScenario;
use Tests\Support\UnloadReceptionScenario;

// Spec 028 (T012; FR-019 a FR-023; research R5; Clarifications 10 a 13, 15 y
// 18; quickstart escenario 2): cada residuo de solicitud lleva su resumen de
// cantidades por etapa y cada lote recibido el suyo; `WasteQuantityLedger` lo
// recalcula dentro de la transacción del proceso que lo causa y registra cada
// cambio en el historial con su origen.

/** @return array<string, ?string> */
function s28Quantities(WasteServiceRequestItem|ReceivedLot $subject): array
{
    $columns = $subject instanceof ReceivedLot
        ? ['unloaded_kg', 'conciliated_kg', 'treated_kg', 'certified_kg', 'delivered_kg']
        : ['initial_kg', 'loaded_kg', 'unloaded_kg', 'conciliated_kg', 'distributed_kg', 'treated_kg', 'certified_kg'];
    $fresh = $subject->fresh();

    return collect($columns)->mapWithKeys(fn (string $column) => [$column => $fresh->getRawOriginal($column) === null ? null : bcadd((string) $fresh->getRawOriginal($column), '0', 3)])->all();
}

/** @return list<array{0: string, 1: ?string, 2: ?string, 3: string}> etapa, anterior, nuevo, origen */
function s28Events(WasteServiceRequestItem|ReceivedLot $subject): array
{
    return WasteQuantityEvent::query()
        ->where('subject_type', $subject instanceof ReceivedLot ? 'RECEIVED_LOT' : 'REQUEST_ITEM')
        ->where('subject_id', $subject->id)
        ->orderBy('id')->get()
        ->map(fn (WasteQuantityEvent $event) => [$event->stage, $event->old_kg, $event->new_kg, $event->source])
        ->all();
}

test('spec 028 FR-019 Clarification 18 US7-1: al crear la solicitud solo existe la inicial (el peso estimado en kg)', function () {
    scrSeedCatalogs();
    $scenario = scrScenario();
    $request = scrDraft($scenario, ['items' => [[...scrStorePayload($scenario)['items'][0], 'estimated_weight' => 50]]]);
    $item = $request->items()->sole();

    expect(s28Quantities($item))->toBe(['initial_kg' => '50.000', 'loaded_kg' => null, 'unloaded_kg' => null, 'conciliated_kg' => null, 'distributed_kg' => null, 'treated_kg' => null, 'certified_kg' => null])
        ->and(s28Events($item))->toBe([['INITIAL', null, '50.000', 'SERVICE_REQUEST']])
        ->and(WasteQuantityEvent::query()->sole()->user_id)->toBe($scenario['creator']->id);
});

describe('cargue y descargue con el flujo real', function () {
    beforeEach(function () {
        Storage::fake('manifests');
        Storage::fake(config('filesystems.default'));
        $this->r = UnloadReceptionScenario::make($this);
        $this->m = $this->r->m;
    });

    test('spec 028 FR-021 US7-2 US7-5: recoger llena la cargada; cerrar el descargue llena descargada y conciliada, y la del lote', function () {
        $this->r->loadAll();
        $scheduleItem = TransportScheduleItem::query()->where('transport_schedule_id', $this->m->pickupA->transport_schedule_id)->orderBy('id')->firstOrFail();
        $item = WasteServiceRequestItem::query()->findOrFail($scheduleItem->waste_service_request_item_id);
        $loaded = bcadd((string) $scheduleItem->fresh()->actual_weight_kg, '0', 3);

        expect(s28Quantities($item)['loaded_kg'])->toBe($loaded)
            ->and(s28Events($item))->toBe([['LOADED', null, $loaded, 'COLLECTION']]);

        $reception = $this->r->unloadStop($this->m->unload);
        $lot = ReceivedLot::query()->where('unload_reception_group_item_id', $reception->groups()->firstOrFail()->items()->where('transport_schedule_item_id', $scheduleItem->id)->value('id'))->sole();

        expect(s28Quantities($item))->toMatchArray(['loaded_kg' => $loaded, 'unloaded_kg' => $loaded, 'conciliated_kg' => $loaded])
            ->and(array_slice(s28Events($item), 1))->toBe([['UNLOADED', null, $loaded, 'RECEPTION_CLOSE'], ['CONCILIATED', null, $loaded, 'RECEPTION_CLOSE']])
            ->and(s28Quantities($lot))->toMatchArray(['unloaded_kg' => $loaded, 'conciliated_kg' => $loaded, 'treated_kg' => null]);
    });
});

test('spec 028 FR-022 Clarifications 11 y 12 US7-4: sin Subgestor, la descargada es proporcional a lo cargado (60/40 en 110 → 66/44) y la cargada = inicial si no hubo cargue', function () {
    $c = CertificateScenario::make($this);
    $request = $c->request($c->generator, $c->branch, $c->gestor, WasteServiceRequest::FLOW_DIRECT);
    $first = $c->item($request, $c->branchTreatments['A']);
    $second = $c->item($request, $c->branchTreatments['A']);
    WasteServiceRequestItem::query()->whereKey($first['item']->id)->update(['estimated_weight' => 58]);
    WasteQuantityLedger::onServiceRequestSaved([$first['item']->id, $second['item']->id]);

    $reception = $c->reception($c->route($c->plainCarrier), $c->plant, 2);
    $c->group($reception, $c->branchTreatments['A'], [[$first['scheduleItem'], '60.000', '60.000'], [$second['scheduleItem'], '40.000', '40.000']], declared: '100.000', received: '110.000');
    WasteQuantityLedger::onReceptionClosed($reception->fresh());

    expect(s28Quantities($first['item']))->toMatchArray(['initial_kg' => '58.000', 'loaded_kg' => '58.000', 'unloaded_kg' => '66.000', 'conciliated_kg' => '66.000'])
        ->and(s28Quantities($second['item']))->toMatchArray(['initial_kg' => null, 'loaded_kg' => null, 'unloaded_kg' => '44.000', 'conciliated_kg' => '44.000'])
        ->and(s28Events($first['item'])[1])->toBe(['LOADED', null, '58.000', 'RECEPTION_CLOSE']);

    // Idempotente: otro recálculo sin cambios no escribe historial.
    $count = WasteQuantityEvent::query()->count();
    WasteQuantityLedger::onReceptionClosed($reception->fresh());

    expect(WasteQuantityEvent::query()->count())->toBe($count);
});

describe('agrupado del ejemplo de referencia', function () {
    beforeEach(function () {
        Notification::fake();
        Queue::fake();
        Storage::fake('manifests');
        $this->g = G::make($this);
        WasteQuantityLedger::onReceptionClosed($this->g->reception->fresh());
    });

    test('spec 028 FR-022 Clarifications 11 y 15 US7-3 US7-5: con Subgestor, descargada = cargada; la conciliación acordada solo cambia el agrupado', function () {
        expect(s28Quantities($this->g->items['A']))->toMatchArray(['unloaded_kg' => '690.000', 'conciliated_kg' => '690.000'])
            ->and(s28Quantities($this->g->lot))->toMatchArray(['unloaded_kg' => '1500.000', 'conciliated_kg' => '1500.000']);

        $this->g->conciliate('1545.000');
        WasteQuantityLedger::onConciliationAgreed($this->g->group->fresh());

        expect(s28Quantities($this->g->lot))->toMatchArray(['unloaded_kg' => '1500.000', 'conciliated_kg' => '1545.000'])
            ->and(s28Quantities($this->g->items['A'])['conciliated_kg'])->toBe('690.000')
            ->and(collect(s28Events($this->g->lot))->last())->toBe(['CONCILIATED', '1500.000', '1545.000', 'CONCILIATION']);
    });

    test('spec 028 FR-021 FR-022 Clarification 13 US7-6 US7-9: distribuida al confirmar y anular; en el agrupado, tratada y certificada al emitir y vuelven al revocar', function () {
        $distribution = $this->g->distribute(['A' => '700.000', 'B' => '300.000', 'C' => '500.000'], confirm: false);
        $distribution = WeightDistributionService::confirm($distribution, $this->g->c->subgestorAdmin, $distribution->version);

        expect(s28Quantities($this->g->items['A'])['distributed_kg'])->toBe('700.000')
            ->and(collect(s28Events($this->g->items['A']))->last())->toBe(['DISTRIBUTED', null, '700.000', 'DISTRIBUTION_CONFIRM']);

        // El tratamiento del escenario se finaliza por fuera del servicio: se aplica su paso del resumen.
        WasteQuantityLedger::onTreatmentFinalized($this->g->treat('800.000', G::daysAgo(3), G::daysAgo(2)));
        $draft = $this->g->drafts()['A'];

        expect(s28Quantities($this->g->items['A'])['treated_kg'])->toBeNull();

        $issued = CertificateService::issue($draft, $this->g->c->gestorTechnician, [
            'expected_version' => $draft->version, 'signature' => ManifestLoadScenario::signaturePng(),
            'signer_name' => 'Laura Técnica', 'signer_document_type' => 'CC', 'signer_document_number' => '1020304050',
        ]);

        expect(s28Quantities($this->g->items['A']))->toMatchArray(['treated_kg' => '700.000', 'certified_kg' => '700.000'])
            ->and(s28Quantities($this->g->lot))->toMatchArray(['treated_kg' => '800.000', 'certified_kg' => '700.000'])
            ->and(s28Quantities($this->g->items['B'])['treated_kg'])->toBeNull();

        CertificateService::revoke($issued, $this->g->c->gestorAdmin, $issued->fresh()->version, 'Error en el NIT.');

        expect(s28Quantities($this->g->items['A']))->toMatchArray(['treated_kg' => null, 'certified_kg' => null])
            ->and(s28Quantities($this->g->lot)['certified_kg'])->toBeNull()
            ->and(collect(s28Events($this->g->items['A']))->last())->toBe(['CERTIFIED', '700.000', null, 'CERTIFICATE_REVOKE']);

        // Sin emitidos vigentes, la distribución se anula y la distribuida queda vacía.
        WeightDistributionService::annul($distribution, $this->g->c->subgestorAdmin, $distribution->fresh()->version, 'Se pesó mal.');

        expect(s28Quantities($this->g->items['A'])['distributed_kg'])->toBeNull()
            ->and(collect(s28Events($this->g->items['A']))->last())->toBe(['DISTRIBUTED', '700.000', null, 'DISTRIBUTION_ANNUL']);
    });
});

function s28FinalizeVia($test, ReceivedLot $lot, string $kg): WasteTreatmentExecution
{
    $c = $test->g->c;
    $execution = TreatmentExecutionService::create($c->gestorOperations, [
        'branch_id' => $c->plant->id, 'treatment_id' => $c->treatmentA->id, 'lot_uuids' => [$lot->uuid], 'started_on' => G::daysAgo(2),
    ]);
    $execution = TreatmentExecutionService::update($execution, $c->gestorOperations, [
        'expected_version' => $execution->version, 'inputs' => [['lot_uuid' => $lot->uuid, 'quantity_kg' => $kg]],
    ]);

    return TreatmentExecutionService::finalize($execution, $c->gestorOperations, $execution->version, G::daysAgo(1));
}

describe('por residuo', function () {
    beforeEach(function () {
        $this->g = G::make($this, mode: ReceptionGroupHandling::MODE_PER_WASTE);
        WasteQuantityLedger::onReceptionClosed($this->g->reception->fresh());
        $this->lot = ReceivedLot::query()->where('unload_reception_group_item_id', $this->g->group->items()->where('transport_schedule_item_id', $this->g->scheduleItems['A']->id)->value('id'))->sole();
    });

    test('spec 028 FR-021 US7: en Por residuo, la tratada sale de los tratamientos finalizados', function () {
        s28FinalizeVia($this, $this->lot, '250.000');

        expect(s28Quantities($this->g->items['A'])['treated_kg'])->toBe('250.000')
            ->and(s28Quantities($this->lot)['treated_kg'])->toBe('250.000')
            ->and(collect(s28Events($this->g->items['A']))->last())->toBe(['TREATED', null, '250.000', 'TREATMENT']);
    });

    test('spec 028 R5: el resumen se escribe en la transacción del proceso (si el proceso se revierte, no queda nada)', function () {
        $before = WasteQuantityEvent::query()->count();

        expect(fn () => DB::transaction(function () {
            s28FinalizeVia($this, $this->lot, '250.000');

            throw new RuntimeException('Falla después del tratamiento.');
        }))->toThrow(RuntimeException::class);

        expect(s28Quantities($this->g->items['A'])['treated_kg'])->toBeNull()
            ->and(WasteQuantityEvent::query()->count())->toBe($before)
            ->and(Certificate::query()->count())->toBe(0);
    });
});
