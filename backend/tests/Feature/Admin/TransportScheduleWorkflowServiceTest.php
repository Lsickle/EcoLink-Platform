<?php

use App\Models\TransportSchedule;
use App\Models\TransportScheduleItem;
use App\Models\TransportStatus;
use App\Models\Workflow;
use App\Services\TransportScheduleWorkflowService;
use Database\Seeders\OrganizationStatusSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\PlatformOrganizationSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TransportRouteWorkflowSeeder;
use Database\Seeders\TransportScheduleWorkflowSeeder;
use Database\Seeders\TransportStatusSeeder;

// Spec 012 (research R6, data-model.md "Regla de liberación del índice", T025).

beforeEach(function () {
    $this->seed(OrganizationStatusSeeder::class);
    $this->seed(PlatformOrganizationSeeder::class);
    $this->seed(RoleSeeder::class);
    $this->seed(PermissionSeeder::class);
    $this->seed(RolePermissionSeeder::class);
    $this->seed(TransportStatusSeeder::class);
    $this->seed(TransportScheduleWorkflowSeeder::class);
    $this->seed(TransportRouteWorkflowSeeder::class);
});

function tswsSchedule(string $statusCode): TransportSchedule
{
    $schedule = TransportSchedule::factory()->create();
    $schedule->forceFill(['transport_status_id' => TransportStatus::query()->where('code', $statusCode)->value('id')])->save();
    TransportScheduleItem::factory()->create(['transport_schedule_id' => $schedule->id, 'is_active' => true]);

    return $schedule->fresh();
}

test('R6: al pasar a FIN (Recogido) los ítems siguen activos y el residuo no vuelve a pendientes', function () {
    $schedule = tswsSchedule('EJEC');
    $actor = actorWithSeededRoles(['LOGÍSTICA'], $schedule->organization_id);

    TransportScheduleWorkflowService::transition($schedule, $actor, 'FIN');

    expect($schedule->items()->first()->is_active)->toBeTrue();
});

test('R6: al pasar a CANC (No recogido o cancelada) los ítems se apagan y liberan el índice', function (string $from) {
    $schedule = tswsSchedule($from);
    $actor = actorWithSeededRoles(['LOGÍSTICA'], $schedule->organization_id);

    TransportScheduleWorkflowService::transition($schedule, $actor, 'CANC');

    expect($schedule->items()->first()->is_active)->toBeFalse();
})->with(['BOR', 'EJEC']);

test('con el workflow del recorrido sembrado, la programación sigue resolviendo TRANSPORT_SCHEDULE (mismo entity_type)', function () {
    $schedule = tswsSchedule('BOR');
    $actor = actorWithSeededRoles(['LOGÍSTICA'], $schedule->organization_id);

    // BOR->PEND existe solo en TRANSPORT_SCHEDULE: si resolviera el del recorrido, sería 422.
    TransportScheduleWorkflowService::transition($schedule, $actor, 'PEND');

    expect($schedule->fresh()->transportStatus->code)->toBe('PEND')
        ->and(Workflow::query()->where('entity_type', 'SCHEDULING')->whereNull('tenant_organization_id')->count())->toBe(2);
});
