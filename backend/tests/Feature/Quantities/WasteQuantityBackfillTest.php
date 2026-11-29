<?php

use App\Models\WasteQuantityEvent;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\WasteQuantityBackfillSeeder;
use Tests\Support\TreatmentScenario;

// Spec 028 (T015; research R5; FR-018, SC-006): `quantities:backfill` llena
// el resumen de cantidades de los residuos y lotes existentes con lo que ya
// hay (evento BACKFILL, "carga inicial"); es idempotente y lo corre un seeder
// para que el despliegue lo haga con `migrate --seed`.

beforeEach(function () {
    $this->t = TreatmentScenario::make($this);
    $this->c = $this->t->c;
});

test('spec 028 FR-018 SC-006: llena las etapas de los residuos existentes con eventos BACKFILL', function () {
    $item = $this->c->direct['items'][1]; // W1: 60 + 40 kg descargados y distribuidos
    $this->t->treat('A', [$this->t->lots['w1Partial']->id => '25.000'], now('America/Bogota')->subDay()->toDateString(), now('America/Bogota')->toDateString());

    $this->artisan('quantities:backfill')->assertSuccessful();

    $fresh = $item->fresh();

    expect([$fresh->getRawOriginal('unloaded_kg'), $fresh->getRawOriginal('conciliated_kg'), $fresh->getRawOriginal('distributed_kg'), $fresh->getRawOriginal('treated_kg'), $fresh->getRawOriginal('certified_kg')])
        ->toBe(['100.000', '100.000', '100.000', '25.000', null])
        ->and(WasteQuantityEvent::query()->where('subject_type', 'REQUEST_ITEM')->where('subject_id', $item->id)->pluck('source')->unique()->values()->all())->toBe(['BACKFILL'])
        ->and(WasteQuantityEvent::query()->where('subject_type', 'RECEIVED_LOT')->where('subject_id', $this->t->lots['w1Partial']->id)->where('stage', 'TREATED')->value('new_kg'))->toBe('25.000');
});

test('spec 028 R5: es idempotente y el seeder lo corre; DatabaseSeeder lo incluye', function () {
    $this->artisan('quantities:backfill')->assertSuccessful();
    $count = WasteQuantityEvent::query()->count();

    $this->seed(WasteQuantityBackfillSeeder::class);

    expect(WasteQuantityEvent::query()->count())->toBe($count)
        ->and($count)->toBeGreaterThan(0)
        ->and(file_get_contents((new ReflectionClass(DatabaseSeeder::class))->getFileName()))->toContain('WasteQuantityBackfillSeeder::class');
});
