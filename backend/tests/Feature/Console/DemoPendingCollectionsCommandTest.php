<?php

use App\Models\Branch;
use App\Models\User;
use App\Models\WasteServiceRequest;
use App\Models\WasteServiceRequestItem;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\Storage;

// Demo de programación desde el mapa (pedido del usuario, 2026-11-30):
// `demo:pending-collections` deja 10 solicitudes de recolección aprobadas y
// pendientes de programar, de 10 sedes distintas con ubicación confirmada en
// Bogotá y la Sabana, sobre la base de `demo:full-cycle`. Idempotente.

beforeEach(function () {
    Storage::fake('manifests');
    Storage::fake('local');
    $this->seed(DatabaseSeeder::class);
});

test('demo pendientes: 10 solicitudes aprobadas de 10 sedes confirmadas, en el planificador y en el mapa del Subgestor; idempotente', function () {
    $this->artisan('demo:full-cycle', ['--prefix' => 'T029', '--wastes-per-generator' => 3])->assertSuccessful();
    $this->artisan('demo:pending-collections', ['--from' => 'T029', '--prefix' => 'T030', '--count' => 10])->assertSuccessful();

    $requests = WasteServiceRequest::query()->where('observations', 'like', 'T030-%')->with(['serviceStatus', 'branch', 'items.wasteTreatmentApproval'])->get();
    $branches = $requests->pluck('branch')->unique('id');

    expect($requests)->toHaveCount(10)
        ->and($requests->every(fn ($request) => $request->serviceStatus->code === 'APPROVED'))->toBeTrue()
        ->and($branches)->toHaveCount(10)
        ->and($branches->every(fn (Branch $branch) => $branch->hasConfirmedLocation()))->toBeTrue()
        ->and($branches->pluck('municipality_id')->unique()->count())->toBeGreaterThanOrEqual(4)
        ->and($requests->every(fn ($request) => $request->items->count() >= 2 && $request->items->count() <= 6))->toBeTrue()
        // Una solicitud no mezcla gestores (spec 011); entre todas, los tres.
        ->and($requests->every(fn ($request) => $request->items->pluck('wasteTreatmentApproval.organization_id')->unique()->count() === 1))->toBeTrue()
        ->and($requests->flatMap(fn ($request) => $request->items->pluck('wasteTreatmentApproval.organization_id'))->unique()->count())->toBe(3)
        ->and($requests->pluck('requested_collection_date')->every(fn ($date) => $date !== null && ! $date->isWeekend() && $date->toDateString() > now('America/Bogota')->toDateString()))->toBeTrue();

    // En el planificador y en el mapa de Logística del Subgestor (cadena).
    $logistics = User::query()->where('username', 't029.s.logistica')->sole();
    $this->actingAs($logistics);
    $pending = $this->getJson('/api/admin/collection-routes/pending-items?per_page=50')->assertOk()->json('data');
    $map = $this->getJson('/api/admin/collection-routes/pending-items/map')->assertOk()->json('data');

    expect(collect($pending)->pluck('id')->intersect($requests->pluck('id'))->count())->toBe(10)
        ->and(collect($map['points'])->pluck('service_request_id')->intersect($requests->pluck('id'))->count())->toBe(10)
        ->and(collect($map['points'])->whereIn('service_request_id', $requests->pluck('id'))->every(fn ($point) => $point['location_status'] === 'CONFIRMED'))->toBeTrue()
        // Base del Subgestor y plantas confirmadas (Sugerir orden las necesita).
        ->and(Branch::query()->whereIn('code', ['T029_S', 'T029_G1', 'T029_G2', 'T029_G3'])->get()->every(fn (Branch $branch) => $branch->hasConfirmedLocation()))->toBeTrue();

    // Idempotente.
    $this->artisan('demo:pending-collections', ['--from' => 'T029', '--prefix' => 'T030', '--count' => 10])->assertSuccessful();
    expect(WasteServiceRequest::query()->where('observations', 'like', 'T030-%')->count())->toBe(10)
        ->and(WasteServiceRequestItem::query()->whereIn('service_request_id', $requests->pluck('id'))->count())->toBe($requests->sum(fn ($request) => $request->items->count()));
});

test('demo pendientes: se niega fuera de local o sin la base de demo:full-cycle', function () {
    $this->artisan('demo:pending-collections', ['--from' => 'NOPE'])->assertFailed();

    app()->detectEnvironment(fn () => 'staging');
    $this->artisan('demo:pending-collections')->assertFailed();
});
