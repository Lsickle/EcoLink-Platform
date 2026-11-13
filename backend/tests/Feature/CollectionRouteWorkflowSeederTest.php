<?php

use App\Models\UnloadRequestStatus;
use App\Models\Workflow;
use App\Models\WorkflowEntityBinding;
use App\Models\WorkflowTransition;
use Database\Seeders\OrganizationStatusSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\PlatformOrganizationSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TransportRouteWorkflowSeeder;
use Database\Seeders\TransportScheduleWorkflowSeeder;
use Database\Seeders\UnloadRequestStatusSeeder;
use Database\Seeders\UnloadRequestWorkflowSeeder;

// Spec 012 (data-model.md "Estados y transiciones", research R5/R6/R17, D5, T021).

beforeEach(function () {
    $this->seed(OrganizationStatusSeeder::class);
    $this->seed(PlatformOrganizationSeeder::class);
    $this->seed(RoleSeeder::class);
    $this->seed(PermissionSeeder::class);
    $this->seed(TransportScheduleWorkflowSeeder::class);
    $this->seed(TransportRouteWorkflowSeeder::class);
    $this->seed(UnloadRequestStatusSeeder::class);
    $this->seed(UnloadRequestWorkflowSeeder::class);
});

/** @return array<string, list<string>> "FROM->TO" => códigos de rol */
function crwTransitions(string $workflowCode): array
{
    $workflow = Workflow::query()->where('code', $workflowCode)->firstOrFail();

    return $workflow->currentVersion->transitions()->with('roles.role')->get()
        ->mapWithKeys(fn (WorkflowTransition $transition) => [
            "{$transition->from_status_code}->{$transition->to_status_code}" => $transition->roles->pluck('role.code')->sort()->values()->all(),
        ])->all();
}

test('workflow TRANSPORT_ROUTE: BOR->CONF->EJEC->FIN y BOR|CONF->CANC, con ADMINISTRADOR y LOGÍSTICA (FR-013, FR-019)', function () {
    $transitions = crwTransitions('TRANSPORT_ROUTE');

    expect(array_keys($transitions))->toEqualCanonicalizing(['BOR->CONF', 'CONF->EJEC', 'EJEC->FIN', 'BOR->CANC', 'CONF->CANC']);

    // Spec 014 (research R7): CONDUCTOR_AUXILIAR solo en las de ejecución.
    foreach ($transitions as $edge => $roles) {
        expect($roles)->toEqualCanonicalizing(in_array($edge, ['CONF->EJEC', 'EJEC->FIN'], true)
            ? ['ADMINISTRADOR', 'LOGÍSTICA', 'CONDUCTOR_AUXILIAR']
            : ['ADMINISTRADOR', 'LOGÍSTICA']);
    }

    $binding = WorkflowEntityBinding::query()->where('entity_table', 'transport_routes')->firstOrFail();
    expect($binding->status_column)->toBe('transport_status_id')
        ->and($binding->workflow->code)->toBe('TRANSPORT_ROUTE');
});

test('workflow TRANSPORT_SCHEDULE: BOR->CONF y EJEC->CANC nuevas; CONF->EJEC y EJEC->FIN suman LOGÍSTICA (R6)', function () {
    $transitions = crwTransitions('TRANSPORT_SCHEDULE');

    expect($transitions)->toHaveKeys(['BOR->CONF', 'EJEC->CANC', 'CONF->EJEC', 'EJEC->FIN'])
        ->and($transitions['BOR->CONF'])->toEqualCanonicalizing(['ADMINISTRADOR', 'LOGÍSTICA'])
        // Spec 014 (research R7): + CONDUCTOR_AUXILIAR en las de ejecución.
        ->and($transitions['EJEC->CANC'])->toEqualCanonicalizing(['ADMINISTRADOR', 'LOGÍSTICA', 'CONDUCTOR_AUXILIAR'])
        ->and($transitions['CONF->EJEC'])->toEqualCanonicalizing(['ADMINISTRADOR', 'LOGÍSTICA', 'CONDUCTOR_AUXILIAR'])
        ->and($transitions['EJEC->FIN'])->toEqualCanonicalizing(['ADMINISTRADOR', 'LOGÍSTICA', 'CONDUCTOR_AUXILIAR']);
});

test('Solicitud de Descargue: estado CANCELLED final y aristas de vuelta a Enviada y de cancelación (D5, R17)', function () {
    $cancelled = UnloadRequestStatus::query()->where('code', 'CANCELLED')->firstOrFail();
    expect($cancelled->name)->toBe('Cancelada')
        ->and($cancelled->is_final)->toBeTrue();

    $transitions = crwTransitions('UNLOAD_REQUEST');

    foreach (['APPROVED->SUBMITTED', 'INTERMEDIARY_APPROVED->SUBMITTED', 'SUBMITTED->CANCELLED', 'INTERMEDIARY_APPROVED->CANCELLED', 'APPROVED->CANCELLED'] as $edge) {
        expect($transitions)->toHaveKey($edge);
        expect($transitions[$edge])->toEqualCanonicalizing(['ADMINISTRADOR', 'LOGÍSTICA']);
    }
});

test('los seeders son idempotentes', function () {
    $before = WorkflowTransition::query()->count();

    $this->seed(TransportScheduleWorkflowSeeder::class);
    $this->seed(TransportRouteWorkflowSeeder::class);
    $this->seed(UnloadRequestStatusSeeder::class);
    $this->seed(UnloadRequestWorkflowSeeder::class);

    expect(WorkflowTransition::query()->count())->toBe($before)
        ->and(Workflow::query()->where('code', 'TRANSPORT_ROUTE')->count())->toBe(1)
        ->and(UnloadRequestStatus::query()->where('code', 'CANCELLED')->count())->toBe(1);
});
