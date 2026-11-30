<?php

use App\Models\ReceptionGroupHandling;
use App\Models\SecurityLog;
use App\Models\TransportScheduleItem;
use App\Models\User;
use App\Models\WasteQuantityEvent;
use App\Models\WasteServiceRequest;
use App\Models\WasteServiceRequestItem;
use App\Services\Quantities\WasteQuantityLedger;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Support\CertificateScenario;
use Tests\Support\GroupedLotScenario as G;
use Tests\Support\ManifestLoadScenario;

// Spec 028, /code-review (2026-11-28): método vacío al emitir (1),
// corrección sin cambio (2), historial con usuarios borrados (3), la cargada
// visible para el transportador que también es gestor (4), consultas del
// detalle de la solicitud (5) y límite libre de cierre en Pendientes (7).

const S28_QUERY_SLACK = 5;

beforeEach(function () {
    Notification::fake();
    Storage::fake('manifests');
    Storage::fake(config('filesystems.default'));
});

test('spec 028 code-review 1: sin método en los tratamientos ni en el ítem, la emisión responde 422 TREATMENT_PENDING', function () {
    $this->g = G::make($this);
    $this->g->treat('500.000', G::daysAgo(3), G::daysAgo(2), method: '');
    $this->g->distribute();
    $draft = $this->g->drafts()['B'];
    DB::table('certificate_items')->where('certificate_id', $draft->id)->update(['disposal_method' => '']);

    // Spec 029 (FR-003): tres casillas; el ADMINISTRADOR firma las tres (antes, una firma del Técnico).
    certificateSignAllHttp($this, $this->g->c->gestorAdmin, $draft, [
        'signature' => ManifestLoadScenario::signaturePng(),
        'signer_name' => 'Laura Técnica', 'signer_document_type' => 'CC', 'signer_document_number' => '1020304050',
    ])->assertUnprocessable()
        ->assertJsonPath('code', 'TREATMENT_PENDING')
        ->assertJsonPath('pending.0.item_id', $draft->items()->value('id'));

    expect($draft->fresh()->isDraft())->toBeTrue()
        ->and(DB::table('certificate_lot_commitments')->where('certificate_id', $draft->id)->count())->toBe(0);
});

test('spec 028 code-review 2: corregir al mismo valor no registra evento ni auditoría', function () {
    $this->g = G::make($this);
    WasteQuantityLedger::onReceptionClosed($this->g->reception->fresh());
    $url = "/api/admin/service-request-items/{$this->g->items['A']->id}/quantity-corrections";

    $this->actingAs($this->g->c->subgestorAdmin)->postJson($url, ['stage' => 'LOADED', 'value_kg' => '688.5', 'reason' => 'Báscula.'])->assertOk();
    $this->actingAs($this->g->c->subgestorAdmin)->postJson($url, ['stage' => 'LOADED', 'value_kg' => '688.500', 'reason' => 'Otra vez.'])->assertOk()
        ->assertJsonPath('data.quantities.loaded_kg', '688.500');

    expect(WasteQuantityEvent::query()->where('source', 'MANUAL')->count())->toBe(1)
        ->and(SecurityLog::query()->where('event_type', 'WASTE_QUANTITY_CORRECTED')->count())->toBe(1);
});

test('spec 028 code-review 3: un usuario con cambios en el historial no se borra (RESTRICT: el historial es legal)', function () {
    $user = User::factory()->create();
    DB::table('waste_quantity_events')->insert([
        'subject_type' => 'REQUEST_ITEM', 'subject_id' => 1, 'stage' => 'LOADED', 'new_kg' => '1.000',
        'source' => 'MANUAL', 'reason' => 'x', 'user_id' => $user->id, 'created_at' => now(),
    ]);

    expect(fn () => DB::transaction(fn () => DB::table('users')->where('id', $user->id)->delete()))
        ->toThrow(QueryException::class, 'waste_quantity_events_user_id_foreign');
});

test('spec 028 code-review 4: el gestor que además transporta ve la cargada y su historial, que puede corregir', function () {
    $m = ManifestLoadScenario::make($this); // G recoge con su propio recorrido (relación directa)
    $m->collect($m->pickupA);
    $scheduleItem = TransportScheduleItem::query()->where('transport_schedule_id', $m->pickupA->transport_schedule_id)->orderBy('id')->firstOrFail();
    $item = WasteServiceRequestItem::query()->findOrFail($scheduleItem->waste_service_request_item_id);
    $admin = actorWithSeededRoles(['ADMINISTRADOR'], $m->s->gestor->id);

    $row = collect($this->actingAs($admin)->getJson("/api/admin/service-requests/{$item->service_request_id}")->assertOk()->json('service_request.items'))->firstWhere('id', $item->id);
    $history = collect($this->actingAs($admin)->getJson("/api/admin/service-request-items/{$item->id}/quantity-history")->assertOk()->json('data'));

    expect($row['can_correct'])->toContain('LOADED')
        ->and($row['quantities'])->toHaveKey('loaded_kg')
        ->and(array_diff($row['can_correct'], array_map(fn (string $key) => strtoupper(str_replace('_kg', '', $key)), array_keys($row['quantities']))))->toBe([])
        ->and($history->pluck('stage')->all())->toContain('LOADED');
});

test('spec 028 code-review 5: el resumen de cantidades del detalle no hace consultas por ítem (20 ítems)', function () {
    $c = CertificateScenario::make($this);
    $count = function (int $items) use ($c): int {
        $request = $c->request($c->generator, $c->branch, $c->gestor, WasteServiceRequest::FLOW_DIRECT);

        for ($i = 0; $i < $items; $i++) {
            $c->item($request, $c->branchTreatments['A']);
        }

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($c->generatorAdmin)->getJson("/api/admin/service-requests/{$request->id}")->assertOk();
        // El N+1 de `respel_statuses` (estado RESPEL del residuo, previo a la 028) queda fuera de esta cuenta.
        $queries = collect(DB::getQueryLog())->reject(fn (array $query) => str_contains($query['query'], 'respel_statuses'))->count();
        DB::disableQueryLog();

        return $queries;
    };

    $two = $count(2);
    $twenty = $count(20);
    expect($twenty - $two)->toBeLessThanOrEqual(S28_QUERY_SLACK);
});

test('spec 028 code-review 7: Pendientes de un agrupado trae el límite libre de cierre (5 % del tope) y lo cerrado', function () {
    $this->g = G::make($this);
    $rows = collect($this->actingAs($this->g->c->gestorOperations)->getJson('/api/admin/treatment-executions/pending?per_page=100')->assertOk()->json('data'));

    expect($rows->firstWhere('lot_uuid', $this->g->lot->uuid))->toMatchArray(['free_closure_limit_kg' => '75.000', 'closed_kg' => '0.000'])
        ->and($rows->firstWhere('kind', 'PER_WASTE')['free_closure_limit_kg'])->toBeNull();

    expect(ReceptionGroupHandling::MODE_GROUPED)->toBe('GROUPED');
});
