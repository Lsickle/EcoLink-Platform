<?php

use App\Models\TransportSchedule;
use App\Models\User;
use App\Services\UnloadRequestAutomationService;
use Database\Seeders\OrganizationStatusSeeder;
use Database\Seeders\PlatformOrganizationSeeder;
use Database\Seeders\UnloadRequestStatusSeeder;

// Spec 012 (research R5, hallazgo de la línea base, T027): la Solicitud de
// Descargue automática leía `planned_arrival_at`, columna que no existe en
// `transport_schedules` -> `estimated_arrival_at` quedaba siempre NULL.

beforeEach(function () {
    $this->seed(OrganizationStatusSeeder::class);
    $this->seed(PlatformOrganizationSeeder::class);
    $this->seed(UnloadRequestStatusSeeder::class);
});

test('T027: la ETA de la Solicitud de Descargue automática es el fin de la franja de recolección', function () {
    $schedule = TransportSchedule::factory()->create([
        'scheduled_pickup_at' => '2026-11-12 13:00:00+00',
        'pickup_window_end' => '2026-11-12 15:00:00+00',
    ]);

    $unloadRequest = UnloadRequestAutomationService::createFromConfirmedSchedule($schedule, User::factory()->create());

    expect($unloadRequest->fresh()->estimated_arrival_at?->toIso8601ZuluString())->toBe('2026-11-12T15:00:00Z');
});

test('T027: sin franja, la ETA es la hora de recolección programada', function () {
    $schedule = TransportSchedule::factory()->create([
        'scheduled_pickup_at' => '2026-11-12 13:00:00+00',
        'pickup_window_end' => null,
    ]);

    $unloadRequest = UnloadRequestAutomationService::createFromConfirmedSchedule($schedule, User::factory()->create());

    expect($unloadRequest->fresh()->estimated_arrival_at?->toIso8601ZuluString())->toBe('2026-11-12T13:00:00Z');
});
