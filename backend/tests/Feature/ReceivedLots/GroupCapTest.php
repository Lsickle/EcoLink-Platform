<?php

use App\Services\ReceivedLots\GroupCap;
use Illuminate\Support\Facades\DB;
use Tests\Support\WeightDistributionScenario;

// Spec 028 (T004; research R2, Clarification 8, FR-005): el tope de un grupo
// recibido es lo pesado mientras no haya conciliación acordada; después, lo
// acordado. Igual en PHP y en SQL (`unload_reception_group_cap()`).

beforeEach(function () {
    $this->w = WeightDistributionScenario::make($this);
    $this->case = $this->w->outOfToleranceReception();
});

function s28SqlCap(int $groupId): string
{
    return (string) DB::selectOne('SELECT unload_reception_group_cap(?) AS cap', [$groupId])->cap;
}

test('spec 028 FR-005 Clarification 8: dentro de tolerancia, el tope es lo pesado', function () {
    $group = $this->case['within'];

    expect(GroupCap::of($group))->toBe('10.000')
        ->and(GroupCap::forGroups([$group->id]))->toBe([$group->id => '10.000'])
        ->and(s28SqlCap($group->id))->toBe('10.000');
});

test('spec 028 FR-005 Clarification 8: con la conciliación pendiente, lo pesado; acordada, lo acordado', function () {
    $group = $this->case['outOfTolerance'];

    expect(GroupCap::of($group))->toBe('90.000')
        ->and(s28SqlCap($group->id))->toBe('90.000');

    $this->w->conciliation($group->fresh(), '95.500');

    expect(GroupCap::of($group->fresh()))->toBe('95.500')
        ->and(GroupCap::forGroups([$group->id]))->toBe([$group->id => '95.500'])
        ->and(s28SqlCap($group->id))->toBe('95.500');
});

test('spec 028 FR-005: un 0 acordado vale como tope', function () {
    $group = $this->case['outOfTolerance'];
    $this->w->conciliation($group->fresh(), '0.000');

    expect(GroupCap::of($group->fresh()))->toBe('0.000')
        ->and(s28SqlCap($group->id))->toBe('0.000');
});
