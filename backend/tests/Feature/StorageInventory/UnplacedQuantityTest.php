<?php

use App\Models\ReceptionGroupHandling;
use App\Models\StorageMovement;
use App\Services\Storage\UnplacedQuantity;
use App\Services\Treatments\TreatmentExecutionService;
use Tests\Support\GroupedLotScenario;
use Tests\Support\StorageInventoryScenario;

// Spec 027 (T005; research R2; FR-003, Clarifications 16 y 18): Por ubicar
// de un grupo = tope − Σ PLACE + Σ RETURN a Por ubicar − tratado directo
// (entradas de tratamientos no anulados − lo que salió del almacenamiento a
// ellos). Nunca negativo. Movimientos escritos directo en el libro.

test('spec 027 FR-003 R2: agrupado, tope menos ingresado, más regresos a Por ubicar, menos tratado directo', function () {
    $s = StorageInventoryScenario::make($this);
    $lot = $s->lot;
    $groupId = $lot->unload_reception_group_id;
    $unplaced = fn () => UnplacedQuantity::forGroups([$groupId])[$groupId];
    $from = ['from_location_id' => $s->spaceA->id];

    expect($unplaced())->toBe('1500.000');

    $s->movement($lot, StorageMovement::PLACE, '300.000', ['to_location_id' => $s->spaceA->id]);
    expect($unplaced())->toBe('1200.000');

    // Clarification 18: lo tratado sin pasar por el almacenamiento se descuenta.
    $s->g->treat('200.000', GroupedLotScenario::daysAgo(2), GroupedLotScenario::daysAgo(1));
    expect($unplaced())->toBe('1000.000');

    // Lo que un tratamiento sacó de un espacio no es tratado directo.
    $fromStorage = $s->g->treat('100.000', GroupedLotScenario::daysAgo(2), GroupedLotScenario::daysAgo(1));
    $s->movement($lot, StorageMovement::TREATMENT, '100.000', [...$from, 'waste_treatment_execution_id' => $fromStorage->id]);
    expect($unplaced())->toBe('1000.000');

    // Traslados, entregas y mermas no cuentan (Clarification 16).
    $s->movement($lot, StorageMovement::TRANSFER, '50.000', [...$from, 'to_location_id' => $s->spaceB->id]);
    $s->movement($lot, StorageMovement::DELIVERY, '20.000', [...$from, 'destination' => 'Otro gestor', 'reference' => 'REM-1']);
    $s->movement($lot, StorageMovement::SHRINKAGE, '5.000', [...$from, 'reason' => 'Humedad']);
    expect($unplaced())->toBe('1000.000');

    // Un tratamiento anulado no cuenta; lo que regresó de él a Por ubicar, sí.
    $pending = TreatmentExecutionService::create($s->c->gestorOperations, [
        'branch_id' => $s->c->branchTreatments['A']->branch_id, 'treatment_id' => $s->c->branchTreatments['A']->treatment_id, 'lot_uuids' => [$lot->uuid],
        'quantities' => [$lot->uuid => '50.000'], 'storage_sources' => [],
    ]);
    expect($unplaced())->toBe('950.000');
    $s->movement($lot, StorageMovement::TREATMENT, '50.000', [...$from, 'waste_treatment_execution_id' => $pending->id]);
    $s->movement($lot, StorageMovement::RETURN, '50.000', [...$from, 'waste_treatment_execution_id' => $pending->id]);
    TreatmentExecutionService::cancel($pending, $s->c->gestorOperations, $pending->version, 'Error de registro');
    expect($unplaced())->toBe('1050.000')
        ->and(UnplacedQuantity::forLots([$lot->id]))->toBe([$lot->id => '1050.000']);

    // Nunca negativo.
    $s->movement($lot, StorageMovement::PLACE, '1100.000', ['to_location_id' => $s->spaceB->id]);
    expect($unplaced())->toBe('0.000')
        ->and(UnplacedQuantity::rawForGroups([$groupId])[$groupId])->toBe('-50.000');
});

test('spec 027 FR-003 R2 Clarification 26: Por residuo, cada residuo muestra su propio remanente (sin pasar del grupo)', function () {
    $s = StorageInventoryScenario::make($this, ReceptionGroupHandling::MODE_PER_WASTE);
    $lots = $s->g->handling->lots()->orderBy('id')->get();
    $unloaded = $lots->mapWithKeys(fn ($lot) => [$lot->id => bcadd((string) $lot->unloaded_kg, '0', 3)]);

    expect($lots)->toHaveCount(3);

    $s->movement($lots[0], StorageMovement::PLACE, '400.000', ['to_location_id' => $s->spaceA->id]);
    $s->g->treat('100.000', GroupedLotScenario::daysAgo(2), GroupedLotScenario::daysAgo(1), lot: $lots[1]);

    expect(UnplacedQuantity::forLots($lots->pluck('id')->all()))->toBe([
        $lots[0]->id => bcsub($unloaded[$lots[0]->id], '400', 3),
        $lots[1]->id => bcsub($unloaded[$lots[1]->id], '100', 3),
        $lots[2]->id => $unloaded[$lots[2]->id],
    ]);

    // Con la distribución confirmada, el tope del residuo es lo distribuido (A 700).
    $s->g->distribute();
    expect(UnplacedQuantity::forLots([$lots[0]->id])[$lots[0]->id])->toBe('300.000');
});
