<?php

use App\Models\GenerationFrequency;
use App\Models\MeasurementUnit;
use App\Models\ServiceStatus;
use App\Models\Waste;
use App\Models\WasteCategory;
use App\Models\WasteOperationalStatus;
use App\Models\WasteServiceRequest;
use App\Models\WasteType;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoTransportSchedulesSeeder;

// Corrección pedida por el usuario (2026-11-27): el catálogo de categorías de
// residuos (y los demás catálogos que usa el residuo) se llenaba de entradas
// de prueba con nombre en minúscula, porque DemoTransportSchedulesSeeder creaba
// sus residuos con `Waste::factory()`, que crea un catálogo aleatorio por cada
// residuo. Los datos demo deben usar los catálogos reales sembrados.

beforeEach(function () {
    config(['app.platform_admin_password' => 'Clave-De-Prueba-2026!', 'app.platform_partners_password' => 'password']);
    $this->seed(DatabaseSeeder::class);
});

function factoryCatalogCounts(): array
{
    return [
        'categorias' => WasteCategory::query()->where('code', '~', '^CAT[A-Z]{4}$')->count(),
        'tipos' => WasteType::query()->where('code', '~', '^WTY[A-Z]{4}$')->count(),
        'unidades' => MeasurementUnit::query()->where('code', '~', '^MSU[A-Z]{4}$')->count(),
        'frecuencias' => GenerationFrequency::query()->where('code', '~', '^GFR[A-Z]{4}$')->count(),
        'estados operativos' => WasteOperationalStatus::query()->where('code', '~', '^WOS[A-Z]{4}$')->count(),
        'estados de solicitud' => ServiceStatus::query()->where('code', '~', '^STATUS_[A-Z]{6}$')->count(),
    ];
}

test('los datos demo no crean entradas de prueba en los catálogos', function () {
    expect(factoryCatalogCounts())->each->toBe(0)
        ->and(WasteCategory::query()->whereRaw('name <> upper(name)')->where('is_system', false)->count())->toBe(0);

    $demoWastes = Waste::query()->where('code', 'like', 'RES-DEMO-%')->get();

    expect($demoWastes)->not->toBeEmpty();

    foreach ($demoWastes as $waste) {
        expect($waste->wasteCategory->code)->toBe('INDUSTRIAL')
            ->and(WasteType::query()->find($waste->waste_type_id)->code)->toBe('OPERATIONAL')
            ->and(MeasurementUnit::query()->find($waste->measurement_unit_id)->code)->toBe('KG')
            ->and(GenerationFrequency::query()->find($waste->generation_frequency_id)->code)->toBe('MONTHLY')
            ->and(WasteOperationalStatus::query()->find($waste->operational_status_id)->code)->toBe('ACTIVE');
    }
});

test('reparar una base que ya tiene entradas de prueba: los residuos demo pasan a los catálogos reales y la basura se borra', function () {
    $junkCategory = WasteCategory::factory()->create();
    $junkStatus = ServiceStatus::factory()->create();
    $waste = Waste::query()->where('code', 'like', 'RES-DEMO-%')->firstOrFail();
    $waste->forceFill(['waste_category_id' => $junkCategory->id])->save();
    $request = WasteServiceRequest::query()->where('request_code', 'like', 'SOL-DEMO-%')->firstOrFail();
    $request->forceFill(['service_status_id' => $junkStatus->id])->save();

    $this->seed(DemoTransportSchedulesSeeder::class);

    expect($waste->fresh()->wasteCategory->code)->toBe('INDUSTRIAL')
        ->and(ServiceStatus::query()->find($request->fresh()->service_status_id)->code)->toBe('APPROVED')
        ->and(WasteCategory::query()->find($junkCategory->id))->toBeNull()
        ->and(ServiceStatus::query()->find($junkStatus->id))->toBeNull()
        ->and(factoryCatalogCounts())->each->toBe(0);
});
