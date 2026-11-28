<?php

use App\Models\Branch;
use App\Models\Organization;
use App\Models\User;
use App\Policies\StorageLayoutPolicy;
use Illuminate\Auth\Access\Response;

// Spec 026 (T005; research R5, FR-012, FR-013, Clarification 8): diseñan el
// ADMINISTRADOR de la organización dueña de la sede (gestor o subgestor) y el
// staff de EcoLink; OPERACIONES y TECNICO_AMBIENTAL solo leen; para otras
// organizaciones (y sedes que no son de gestor o subgestor) el 404 idéntico.

beforeEach(function () {
    scrSeedCatalogs();

    $this->gestor = scrOrganization('GESTOR');
    $this->branch = Branch::factory()->create(['organization_id' => $this->gestor->id]);
});

function s26Decision(Response $response): string
{
    return $response->allowed() ? 'allow' : (string) ($response->status() ?? 403);
}

function s26Staff(): User
{
    return actorWithSeededRoles(['ADMINISTRADOR'], Organization::query()->where('is_platform_tenant', true)->firstOrFail()->id);
}

test('spec 026 FR-012: el ADMINISTRADOR del gestor dueño ve y diseña', function () {
    $admin = scrUser($this->gestor->id);

    expect(s26Decision(StorageLayoutPolicy::view($admin, $this->branch)))->toBe('allow')
        ->and(s26Decision(StorageLayoutPolicy::manage($admin, $this->branch)))->toBe('allow');
});

test('spec 026 FR-012: el ADMINISTRADOR de un subgestor diseña las sedes de su organización', function () {
    $subgestor = scrOrganization('SUBGESTOR');
    $branch = Branch::factory()->create(['organization_id' => $subgestor->id]);
    $admin = scrUser($subgestor->id);

    expect(s26Decision(StorageLayoutPolicy::manage($admin, $branch)))->toBe('allow');
});

test('spec 026 FR-012: OPERACIONES y TECNICO_AMBIENTAL de la organización solo leen (403 al diseñar)', function (string $role) {
    $user = scrUser($this->gestor->id, $role);

    expect(s26Decision(StorageLayoutPolicy::view($user, $this->branch)))->toBe('allow')
        ->and(s26Decision(StorageLayoutPolicy::manage($user, $this->branch)))->toBe('403');
})->with(['OPERACIONES', 'TECNICO_AMBIENTAL']);

test('spec 026 FR-012: un usuario de otra organización recibe 404 aunque tenga los permisos', function () {
    $other = scrUser(scrOrganization('GESTOR')->id);

    expect(s26Decision(StorageLayoutPolicy::view($other, $this->branch)))->toBe('404')
        ->and(s26Decision(StorageLayoutPolicy::manage($other, $this->branch)))->toBe('404');
});

test('spec 026 FR-013: una sede de una organización que no es gestor ni subgestor responde 404, también al staff', function () {
    $generator = scrOrganization('GENERATOR');
    $branch = Branch::factory()->create(['organization_id' => $generator->id]);

    expect(s26Decision(StorageLayoutPolicy::view(scrUser($generator->id), $branch)))->toBe('404')
        ->and(s26Decision(StorageLayoutPolicy::view(s26Staff(), $branch)))->toBe('404');
});

test('spec 026 FR-012: el staff de EcoLink con storage_areas.manage diseña cualquier sede de gestor', function () {
    $staff = s26Staff();

    expect(s26Decision(StorageLayoutPolicy::view($staff, $this->branch)))->toBe('allow')
        ->and(s26Decision(StorageLayoutPolicy::manage($staff, $this->branch)))->toBe('allow');
});

test('spec 026 FR-012: sin storage_areas.read, el dueño recibe 403', function () {
    $user = actorWithSeededRoles(['CONDUCTOR_AUXILIAR'], $this->gestor->id);

    expect(s26Decision(StorageLayoutPolicy::view($user, $this->branch)))->toBe('403');
});

test('spec 026 (edge case "Sede inactiva"): el diseño de una sede inactiva queda en solo lectura', function () {
    $this->branch->forceFill(['is_active' => false])->save();
    $admin = scrUser($this->gestor->id);

    expect(s26Decision(StorageLayoutPolicy::view($admin, $this->branch)))->toBe('allow')
        ->and(s26Decision(StorageLayoutPolicy::manage($admin, $this->branch)))->toBe('403');
});
