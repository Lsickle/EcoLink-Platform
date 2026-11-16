<?php

use App\Models\Role;
use App\Models\Workflow;
use App\Models\WorkflowEntityBinding;
use App\Models\WorkflowTransition;
use Database\Seeders\OrganizationStatusSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\PlatformOrganizationSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TransportScheduleWorkflowSeeder;

// Workflow BASE "Programación de Transporte" (D-PRG-01 a D-PRG-14) --
// entity_type=SCHEDULING, mismo patrón que WorkflowSeederTest (RESPEL) y
// ServiceRequestWorkflowSeederTest (SERVICE_REQUEST).

beforeEach(function () {
    $this->seed(OrganizationStatusSeeder::class);
    $this->seed(PlatformOrganizationSeeder::class);
    $this->seed(RoleSeeder::class);
    $this->seed(PermissionSeeder::class);
    $this->seed(TransportScheduleWorkflowSeeder::class);
});

test('crea exactamente un workflow BASE de sistema para SCHEDULING', function () {
    $workflow = Workflow::query()->where('code', 'TRANSPORT_SCHEDULE')->firstOrFail();

    expect($workflow->tenant_organization_id)->toBeNull()
        ->and($workflow->entity_type)->toBe('SCHEDULING')
        ->and($workflow->is_system)->toBeTrue()
        ->and($workflow->is_active)->toBeTrue();
});

test('la versión actual del workflow está PUBLISHED y es la current_version_id', function () {
    $workflow = Workflow::query()->where('code', 'TRANSPORT_SCHEDULE')->firstOrFail();

    expect($workflow->current_version_id)->not->toBeNull();

    $version = $workflow->currentVersion;

    expect($version->status)->toBe('PUBLISHED')
        ->and($version->published_at)->not->toBeNull()
        ->and($version->version_number)->toBe(1);
});

test('el seeder es idempotente (correr dos veces no duplica transiciones ni roles)', function () {
    $transitionsBefore = WorkflowTransition::query()->count();

    $this->seed(TransportScheduleWorkflowSeeder::class);

    expect(Workflow::query()->where('code', 'TRANSPORT_SCHEDULE')->count())->toBe(1)
        ->and(WorkflowTransition::query()->count())->toBe($transitionsBefore);
});

// Spec 012 (research R1/R6): +2 aristas del recorrido de recolección
// (BOR->CONF al confirmarlo, EJEC->CANC al marcar No recogido).
// Spec 016 (aclaración 11; T020, B1): +3 aristas automáticas del traspaso
// (CONF->BOR, EJEC->BOR, EJEC->CONF), las únicas `is_automatic`.
test('siembra exactamente 14 transiciones (3 del grafo principal + 2 de ejecución + 4 de cancelación + 2 del recorrido, spec 012, + 3 automáticas del traspaso, spec 016)', function () {
    $version = Workflow::query()->where('code', 'TRANSPORT_SCHEDULE')->firstOrFail()->currentVersion;

    expect($version->transitions()->count())->toBe(14)
        ->and($version->transitions()->where('is_automatic', true)->orderBy('from_status_code')->orderBy('to_status_code')->get()
            ->map(fn (WorkflowTransition $transition) => "{$transition->from_status_code}->{$transition->to_status_code}")->all())
        ->toBe(['CONF->BOR', 'EJEC->BOR', 'EJEC->CONF']);
});

dataset('transiciones del grafo principal autorizadas para LOGÍSTICA', [
    ['BOR', 'PEND'],
    ['PEND', 'PROG'],
    ['PROG', 'CONF'],
]);

test('las transiciones del grafo principal están autorizadas para el rol de sistema LOGÍSTICA (D-PRG-14)', function (string $from, string $to) {
    $logistica = Role::query()->where('code', 'LOGÍSTICA')->firstOrFail();
    $version = Workflow::query()->where('code', 'TRANSPORT_SCHEDULE')->firstOrFail()->currentVersion;

    $transition = $version->transitions()->where('from_status_code', $from)->where('to_status_code', $to)->firstOrFail();

    expect($transition->roles)->toHaveCount(1)
        ->and($transition->roles->first()->role_id)->toBe($logistica->id)
        ->and($transition->roles->first()->business_role_id)->toBeNull();
})->with('transiciones del grafo principal autorizadas para LOGÍSTICA');

dataset('transiciones placeholder de ejecución de transporte', [
    ['CONF', 'EJEC'],
    ['EJEC', 'FIN'],
]);

test('las transiciones placeholder de ejecución de transporte quedan autorizadas para ADMINISTRADOR', function (string $from, string $to) {
    $administrador = Role::query()->where('code', 'ADMINISTRADOR')->firstOrFail();
    $version = Workflow::query()->where('code', 'TRANSPORT_SCHEDULE')->firstOrFail()->currentVersion;

    $transition = $version->transitions()->where('from_status_code', $from)->where('to_status_code', $to)->firstOrFail();

    expect($transition->roles->first()->role_id)->toBe($administrador->id)
        ->and($transition->roles->first()->business_role_id)->toBeNull();
})->with('transiciones placeholder de ejecución de transporte');

dataset('estados no-operativos desde los que se puede cancelar', [
    ['BOR'], ['PEND'], ['PROG'], ['CONF'],
]);

test('CANC es alcanzable desde cada estado no-operativo, autorizado para LOGÍSTICA (CU-028)', function (string $from) {
    $logistica = Role::query()->where('code', 'LOGÍSTICA')->firstOrFail();
    $version = Workflow::query()->where('code', 'TRANSPORT_SCHEDULE')->firstOrFail()->currentVersion;

    $transition = $version->transitions()->where('from_status_code', $from)->where('to_status_code', 'CANC')->firstOrFail();

    expect($transition->roles->pluck('role_id'))->toContain($logistica->id);
})->with('estados no-operativos desde los que se puede cancelar');

// Spec 012 (decisión del usuario: programan "Logística o Administrador",
// FR-013): las aristas que usa el planificador de recorridos quedan para
// AMBOS roles -- confirmar (BOR->CONF), quitar recolección y cancelar
// (BOR->CANC, CONF->CANC), En ruta (CONF->EJEC), Recogido (EJEC->FIN) y
// No recogido (EJEC->CANC).
dataset('aristas del planificador de recorridos (spec 012)', [
    ['BOR', 'CONF'], ['CONF', 'EJEC'], ['EJEC', 'FIN'], ['EJEC', 'CANC'], ['BOR', 'CANC'], ['CONF', 'CANC'],
]);

// Spec 014 (research R7): CONDUCTOR_AUXILIAR además en las de ejecución
// (CONF->EJEC, EJEC->FIN, EJEC->CANC), nunca en BOR->CONF ni en las cancelaciones de planificación.
test('las aristas del planificador quedan autorizadas para LOGÍSTICA y ADMINISTRADOR (spec 012, FR-013; spec 014 R7)', function (string $from, string $to) {
    $codes = in_array("{$from}->{$to}", ['CONF->EJEC', 'EJEC->FIN', 'EJEC->CANC'], true)
        ? ['LOGÍSTICA', 'ADMINISTRADOR', 'CONDUCTOR_AUXILIAR']
        : ['LOGÍSTICA', 'ADMINISTRADOR'];
    $roleIds = Role::query()->whereIn('code', $codes)->pluck('id')->sort()->values()->all();
    $version = Workflow::query()->where('code', 'TRANSPORT_SCHEDULE')->firstOrFail()->currentVersion;

    $transition = $version->transitions()->where('from_status_code', $from)->where('to_status_code', $to)->firstOrFail();

    expect($transition->roles->pluck('role_id')->sort()->values()->all())->toBe($roleIds);
})->with('aristas del planificador de recorridos (spec 012)');

// Spec 012 (R6): EJEC->CANC existe desde esta spec, SOLO para el "No
// recogido" del recorrido (lo usa `CollectionRouteExecution`); las pantallas
// viejas no llegan a EJEC. FIN sigue sin cancelación.
test('FIN no tiene transición de cancelación; EJEC->CANC existe solo para No recogido (spec 012 R6)', function () {
    $version = Workflow::query()->where('code', 'TRANSPORT_SCHEDULE')->firstOrFail()->currentVersion;

    expect($version->transitions()->where('from_status_code', 'EJEC')->where('to_status_code', 'CANC')->exists())->toBeTrue()
        ->and($version->transitions()->where('from_status_code', 'FIN')->where('to_status_code', 'CANC')->exists())->toBeFalse();
});

test('registra el workflow_entity_binding de transport_schedules.transport_status_id', function () {
    $workflow = Workflow::query()->where('code', 'TRANSPORT_SCHEDULE')->firstOrFail();

    $binding = WorkflowEntityBinding::query()
        ->where('entity_table', 'transport_schedules')
        ->where('status_column', 'transport_status_id')
        ->firstOrFail();

    expect($binding->workflow_id)->toBe($workflow->id)
        ->and($binding->status_catalog_table)->toBe('transport_statuses');
});
