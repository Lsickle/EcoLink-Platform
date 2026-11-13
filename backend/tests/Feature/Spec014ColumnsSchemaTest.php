<?php

use App\Models\TransportPersonnel;
use App\Models\TransportRouteStop;
use App\Models\User;
use App\Models\WasteServiceRequestItem;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Spec 014 (data-model §2 y §3, research R6/R10, T005): cuenta ligada a la
// ficha de personal y residuo adicional en el punto (FR-022a, FR-030, FR-035).

function s14Fails(callable $statement): void
{
    expect(fn () => DB::transaction($statement))->toThrow(QueryException::class);
}

test('data-model §2, FR-022a: transport_personnel.user_id es única, NULL-able y se desliga al borrar el usuario', function () {
    expect(Schema::hasColumn('transport_personnel', 'user_id'))->toBeTrue();

    $user = User::factory()->create();
    $personnel = TransportPersonnel::factory()->create();
    $other = TransportPersonnel::factory()->create();

    DB::table('transport_personnel')->where('id', $personnel->id)->update(['user_id' => $user->id]);

    s14Fails(fn () => DB::table('transport_personnel')->where('id', $other->id)->update(['user_id' => $user->id]));

    expect($personnel->fresh()->user->is($user))->toBeTrue()
        ->and($other->fresh()->user)->toBeNull();

    DB::table('users')->where('id', $user->id)->delete();

    expect($personnel->fresh()->user_id)->toBeNull();
});

test('data-model §3, FR-030: columnas added_on_site_* todas o ninguna', function () {
    expect(Schema::hasColumns('waste_service_request_items', [
        'added_on_site_at', 'added_on_site_by', 'added_on_site_stop_id', 'on_site_plant_warning',
        'withdrawn_at', 'withdrawn_by', 'withdrawal_reason',
    ]))->toBeTrue();

    $item = WasteServiceRequestItem::factory()->create();
    $user = User::factory()->create();
    $stop = TransportRouteStop::factory()->create();

    expect($item->fresh()->on_site_plant_warning)->toBeFalse();

    s14Fails(fn () => DB::table('waste_service_request_items')->where('id', $item->id)->update(['added_on_site_at' => now()]));
    s14Fails(fn () => DB::table('waste_service_request_items')->where('id', $item->id)->update(['added_on_site_at' => now(), 'added_on_site_by' => $user->id]));

    DB::table('waste_service_request_items')->where('id', $item->id)->update([
        'added_on_site_at' => now(), 'added_on_site_by' => $user->id, 'added_on_site_stop_id' => $stop->id, 'on_site_plant_warning' => true,
    ]);

    $fresh = $item->fresh();
    expect($fresh->added_on_site_at)->not->toBeNull()
        ->and($fresh->on_site_plant_warning)->toBeTrue()
        ->and($fresh->addedOnSiteBy->is($user))->toBeTrue()
        ->and($fresh->addedOnSiteStop->is($stop))->toBeTrue()
        ->and($fresh->isAddedOnSite())->toBeTrue();
});

test('data-model §3, FR-035: withdrawn_* todas o ninguna, y solo en un ítem agregado en sitio', function () {
    $user = User::factory()->create();
    $stop = TransportRouteStop::factory()->create();
    $regular = WasteServiceRequestItem::factory()->create();
    $added = WasteServiceRequestItem::factory()->create();
    DB::table('waste_service_request_items')->where('id', $added->id)->update([
        'added_on_site_at' => now(), 'added_on_site_by' => $user->id, 'added_on_site_stop_id' => $stop->id,
    ]);

    // Ítem normal: no se retira.
    s14Fails(fn () => DB::table('waste_service_request_items')->where('id', $regular->id)->update([
        'withdrawn_at' => now(), 'withdrawn_by' => $user->id, 'withdrawal_reason' => 'El Generador desistió',
    ]));

    // Incompleto.
    s14Fails(fn () => DB::table('waste_service_request_items')->where('id', $added->id)->update(['withdrawn_at' => now()]));

    DB::table('waste_service_request_items')->where('id', $added->id)->update([
        'withdrawn_at' => now(), 'withdrawn_by' => $user->id, 'withdrawal_reason' => 'El Generador desistió',
    ]);

    $fresh = $added->fresh();
    expect($fresh->withdrawn_at)->not->toBeNull()
        ->and($fresh->withdrawnBy->is($user))->toBeTrue()
        ->and($fresh->withdrawal_reason)->toBe('El Generador desistió');
});
