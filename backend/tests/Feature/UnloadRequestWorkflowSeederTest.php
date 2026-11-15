<?php

use App\Models\Role;
use App\Models\UnloadRequestStatus;
use App\Models\Workflow;
use App\Models\WorkflowEntityBinding;
use App\Models\WorkflowTransition;
use App\Models\WorkflowTransitionRole;
use Database\Seeders\OrganizationStatusSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\PlatformOrganizationSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TransportScheduleWorkflowSeeder;
use Database\Seeders\TransportStatusSeeder;
use Database\Seeders\UnloadRequestStatusSeeder;
use Database\Seeders\UnloadRequestWorkflowSeeder;

// Workflow BASE "Solicitud de Descargue" (Fase 4, D-PRG-02) --
// entity_type=TRANSPORT, mismo patrón que TransportScheduleWorkflowSeederTest.

beforeEach(function () {
    $this->seed(OrganizationStatusSeeder::class);
    $this->seed(PlatformOrganizationSeeder::class);
    $this->seed(RoleSeeder::class);
    $this->seed(PermissionSeeder::class);
    $this->seed(UnloadRequestWorkflowSeeder::class);
});

test('crea exactamente un workflow BASE de sistema para TRANSPORT', function () {
    $workflow = Workflow::query()->where('code', 'UNLOAD_REQUEST')->firstOrFail();

    expect($workflow->tenant_organization_id)->toBeNull()
        ->and($workflow->entity_type)->toBe('TRANSPORT')
        ->and($workflow->is_system)->toBeTrue()
        ->and($workflow->is_active)->toBeTrue();
});

test('la versión actual del workflow está PUBLISHED y es la current_version_id', function () {
    $workflow = Workflow::query()->where('code', 'UNLOAD_REQUEST')->firstOrFail();

    expect($workflow->current_version_id)->not->toBeNull();

    $version = $workflow->currentVersion;

    expect($version->status)->toBe('PUBLISHED')
        ->and($version->published_at)->not->toBeNull()
        ->and($version->version_number)->toBe(1);
});

test('el seeder es idempotente (correr dos veces no duplica transiciones ni roles)', function () {
    $transitionsBefore = WorkflowTransition::query()->count();

    $this->seed(UnloadRequestWorkflowSeeder::class);

    expect(Workflow::query()->where('code', 'UNLOAD_REQUEST')->count())->toBe(1)
        ->and(WorkflowTransition::query()->count())->toBe($transitionsBefore);
});

// Spec 009 (R3): 3 transiciones nuevas para la aprobación en dos pasos
// (Subgestor y luego Gestor), además de las 3 originales.
// Spec 012 (R5/R17, D5): +2 de vuelta a Enviada y +3 de cancelación.
// Spec 015 (T028a, aclaración 11): + SUBMITTED<->EXTERNAL, EXTERNAL->CANCELLED
// y EXTERNAL->EXTERNAL_CLOSED (automática).
// Spec 015 (T038a, aclaración 17): + 3 automáticas a RECEIVED.
test('siembra exactamente 18 transiciones (3 originales + 3 de INTERMEDIARY_APPROVED, spec 009 R3, + 5 del recorrido, spec 012, + 4 del gestor externo y 3 a RECEIVED, spec 015)', function () {
    $version = Workflow::query()->where('code', 'UNLOAD_REQUEST')->firstOrFail()->currentVersion;

    expect($version->transitions()->count())->toBe(18);
});

test('spec 015 (T028a): EXTERNAL se mueve con LOGÍSTICA y ADMINISTRADOR; su cierre es automático y sin rol', function () {
    $version = Workflow::query()->where('code', 'UNLOAD_REQUEST')->firstOrFail()->currentVersion;
    $logistica = Role::query()->where('code', 'LOGÍSTICA')->firstOrFail();
    $administrador = Role::query()->where('code', 'ADMINISTRADOR')->firstOrFail();

    foreach ([['SUBMITTED', 'EXTERNAL'], ['EXTERNAL', 'SUBMITTED'], ['EXTERNAL', 'CANCELLED']] as [$from, $to]) {
        $transition = $version->transitions()->where('from_status_code', $from)->where('to_status_code', $to)->firstOrFail();
        expect($transition->roles->pluck('role_id')->sort()->values()->all())->toBe(collect([$logistica->id, $administrador->id])->sort()->values()->all());
    }

    $closing = $version->transitions()->where('from_status_code', 'EXTERNAL')->where('to_status_code', 'EXTERNAL_CLOSED')->firstOrFail();
    expect($closing->is_automatic)->toBeTrue()
        ->and($closing->roles)->toHaveCount(0);
});

// Reparto por lado (decisión del usuario, 2026-10-12): LOGÍSTICA = lado
// transportador (crea y ENVÍA la solicitud, `UnloadRequestPolicy::manage()`),
// OPERACIONES = lado planta receptora (APRUEBA/RECHAZA,
// `UnloadRequestPolicy::decide()`).
// Spec 009 (R4, decisión 10 del usuario, 2026-11-06): ADMINISTRADOR se suma a
// TODAS las transiciones, también en las solicitudes automáticas.
dataset('transiciones del grafo y su rol de sistema de lado', [
    'enviar (transportador)' => ['DRAFT', 'SUBMITTED', 'LOGÍSTICA'],
    'aprobar (planta receptora)' => ['SUBMITTED', 'APPROVED', 'OPERACIONES'],
    'rechazar (planta receptora)' => ['SUBMITTED', 'REJECTED', 'OPERACIONES'],
    'aprobar el primer paso (Subgestor, spec 009)' => ['SUBMITTED', 'INTERMEDIARY_APPROVED', 'OPERACIONES'],
    'confirmar el segundo paso (Gestor, spec 009)' => ['INTERMEDIARY_APPROVED', 'APPROVED', 'OPERACIONES'],
    'rechazar el segundo paso (Gestor, spec 009)' => ['INTERMEDIARY_APPROVED', 'REJECTED', 'OPERACIONES'],
]);

test('spec 009 R4: cada transición admite SOLO su rol de lado y ADMINISTRADOR', function (string $from, string $to, string $roleCode) {
    $sideRole = Role::query()->where('code', $roleCode)->firstOrFail();
    $administrador = Role::query()->where('code', 'ADMINISTRADOR')->firstOrFail();
    $version = Workflow::query()->where('code', 'UNLOAD_REQUEST')->firstOrFail()->currentVersion;

    $transition = $version->transitions()->where('from_status_code', $from)->where('to_status_code', $to)->firstOrFail();

    expect($transition->roles)->toHaveCount(2)
        ->and($transition->roles->pluck('role_id')->sort()->values()->all())
        ->toBe(collect([$sideRole->id, $administrador->id])->sort()->values()->all())
        ->and($transition->roles->pluck('business_role_id')->filter()->all())->toBe([]);
})->with('transiciones del grafo y su rol de sistema de lado');

/**
 * dev local y staging corren `migrate --seed` SIN `:fresh`: una base ya
 * sembrada tiene LOGÍSTICA en las 3 transiciones. Re-ejecutar el seeder debe
 * dejarla en el estado objetivo, no solo AGREGAR OPERACIONES.
 */
test('re-ejecutar el seeder sobre una base con el reparto VIEJO retira LOGÍSTICA de aprobar/rechazar y deja OPERACIONES + ADMINISTRADOR (spec 009 R4)', function () {
    $logistica = Role::query()->where('code', 'LOGÍSTICA')->firstOrFail();
    $operaciones = Role::query()->where('code', 'OPERACIONES')->firstOrFail();
    $version = Workflow::query()->where('code', 'UNLOAD_REQUEST')->firstOrFail()->currentVersion;

    // Estado viejo: LOGÍSTICA como único rol de las 3 transiciones humanas.
    foreach ($version->transitions as $transition) {
        WorkflowTransitionRole::query()->where('workflow_transition_id', $transition->id)->delete();
        WorkflowTransitionRole::query()->create(['workflow_transition_id' => $transition->id, 'role_id' => $logistica->id]);
    }

    $this->seed(UnloadRequestWorkflowSeeder::class);
    $this->seed(UnloadRequestWorkflowSeeder::class);

    $roleIdsFor = fn (string $from, string $to) => $version->transitions()
        ->where('from_status_code', $from)->where('to_status_code', $to)->firstOrFail()
        ->roles()->pluck('role_id')->all();

    // Spec 009 (R4): ADMINISTRADOR se agrega además del rol de lado.
    $administrador = Role::query()->where('code', 'ADMINISTRADOR')->firstOrFail();
    $sorted = fn (array $ids) => collect($ids)->sort()->values()->all();

    expect($sorted($roleIdsFor('DRAFT', 'SUBMITTED')))->toBe($sorted([$logistica->id, $administrador->id]))
        ->and($sorted($roleIdsFor('SUBMITTED', 'APPROVED')))->toBe($sorted([$operaciones->id, $administrador->id]))
        ->and($sorted($roleIdsFor('SUBMITTED', 'REJECTED')))->toBe($sorted([$operaciones->id, $administrador->id]));
});

// Spec 012 (D5, R17): desde APPROVED solo existen la vuelta a Enviada
// (reprogramación del recorrido) y la cancelación; REJECTED sigue sin salida.
test('no existe DRAFT->APPROVED; APPROVED solo sale a SUBMITTED o CANCELLED (spec 012 D5) o RECEIVED (spec 015 T038a, aclaración 17) y REJECTED no tiene salida', function () {
    $version = Workflow::query()->where('code', 'UNLOAD_REQUEST')->firstOrFail()->currentVersion;

    expect($version->transitions()->where('from_status_code', 'DRAFT')->where('to_status_code', 'APPROVED')->exists())->toBeFalse()
        ->and($version->transitions()->where('from_status_code', 'APPROVED')->pluck('to_status_code')->sort()->values()->all())->toBe(['CANCELLED', 'RECEIVED', 'SUBMITTED'])
        ->and($version->transitions()->where('from_status_code', 'REJECTED')->exists())->toBeFalse();
});

test('registra el workflow_entity_binding de unload_requests.unload_request_status_id', function () {
    $workflow = Workflow::query()->where('code', 'UNLOAD_REQUEST')->firstOrFail();

    $binding = WorkflowEntityBinding::query()
        ->where('entity_table', 'unload_requests')
        ->where('status_column', 'unload_request_status_id')
        ->firstOrFail();

    expect($binding->workflow_id)->toBe($workflow->id)
        ->and($binding->status_catalog_table)->toBe('unload_request_statuses');
});

test('no colisiona con el workflow TRANSPORT_SCHEDULE (entity_type=SCHEDULING, distinto)', function () {
    $this->seed(TransportStatusSeeder::class);
    $this->seed(TransportScheduleWorkflowSeeder::class);

    $scheduling = Workflow::query()->where('code', 'TRANSPORT_SCHEDULE')->firstOrFail();
    $transport = Workflow::query()->where('code', 'UNLOAD_REQUEST')->firstOrFail();

    expect($scheduling->entity_type)->toBe('SCHEDULING')
        ->and($transport->entity_type)->toBe('TRANSPORT')
        ->and($scheduling->entity_type)->not->toBe($transport->entity_type);

    expect(Workflow::resolveFor('TRANSPORT', null)->code)->toBe('UNLOAD_REQUEST')
        ->and(Workflow::resolveFor('SCHEDULING', null)->code)->toBe('TRANSPORT_SCHEDULE');
});

// Spec 009 (R3, data-model.md): estado intermedio "Pendiente del Gestor".
test('spec 009 R3: UnloadRequestStatusSeeder siembra INTERMEDIARY_APPROVED (Pendiente del Gestor, no inicial, no final)', function () {
    $this->seed(UnloadRequestStatusSeeder::class);

    $status = UnloadRequestStatus::query()->where('code', 'INTERMEDIARY_APPROVED')->firstOrFail();

    expect($status->name)->toBe('Pendiente del Gestor')
        ->and($status->is_initial)->toBeFalse()
        ->and($status->is_final)->toBeFalse()
        ->and($status->is_active)->toBeTrue();
});

test('spec 009 R3: UnloadRequestStatusSeeder es idempotente y conserva los 4 estados originales', function () {
    $this->seed(UnloadRequestStatusSeeder::class);
    $this->seed(UnloadRequestStatusSeeder::class);

    // Spec 012 (R5): + CANCELLED. Spec 015 (T028a): + EXTERNAL y EXTERNAL_CLOSED. T038a (aclaración 17): + RECEIVED.
    expect(UnloadRequestStatus::query()->count())->toBe(9)
        ->and(UnloadRequestStatus::query()->pluck('code')->sort()->values()->all())
        ->toBe(['APPROVED', 'CANCELLED', 'DRAFT', 'EXTERNAL', 'EXTERNAL_CLOSED', 'INTERMEDIARY_APPROVED', 'RECEIVED', 'REJECTED', 'SUBMITTED']);
});

test('spec 009 R4: re-ejecutar el seeder no duplica las filas de ADMINISTRADOR', function () {
    $rolesBefore = WorkflowTransitionRole::query()->count();

    $this->seed(UnloadRequestWorkflowSeeder::class);

    expect(WorkflowTransitionRole::query()->count())->toBe($rolesBefore)
        // Spec 012: + 5 aristas con LOGÍSTICA y ADMINISTRADOR. Spec 015 (T028a): + 3 más.
        ->and($rolesBefore)->toBe(28);
});
