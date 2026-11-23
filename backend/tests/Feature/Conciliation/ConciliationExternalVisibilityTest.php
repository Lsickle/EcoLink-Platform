<?php

use App\Models\ConciliationProposal;
use App\Models\File;
use App\Models\Organization;
use App\Models\User;
use App\Services\StoredFileWriter;
use Database\Seeders\SidebarModuleSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ConciliationScenario;

// Spec 019 (T034b, hallazgo H2 de seguridad, research R4 "Gestor de
// referencia", decisión del usuario 2026-11-22): en un descargue EXTERNAL el
// lado receptor (el gestor de referencia) no ve la conciliación. Solo la ven
// la transportadora y el staff, como en `UnloadReception::scopeVisibleToPlant`.

beforeEach(function () {
    Storage::fake(config('filesystems.default'));
    $this->seed(SidebarModuleSeeder::class);

    $this->c = ConciliationScenario::make($this);

    // Un grupo EXTERNAL por conciliar y otro ya registrado (una sola parte) con evidencia.
    $this->pendingExternal = $this->c->externalGroup();
    $this->registeredExternal = $this->c->externalGroup();
    $this->conciliation = $this->c->conciliation($this->registeredExternal, agreed: '90.000', singleParty: true);
    $proposal = ConciliationProposal::factory()->create(['conciliation_id' => $this->conciliation->id]);
    $this->file = StoredFileWriter::store(
        UploadedFile::fake()->create('acta.pdf', 20, 'application/pdf'),
        'CONCILIATION_PROPOSAL',
        $proposal->id,
        ConciliationProposal::EVIDENCE_CATEGORY,
        $this->conciliation->tenant_organization_id,
        $this->c->carrierLogistics,
    );

    // El gestor de referencia de cada recepción, con un usuario con conciliations.read.
    $this->reference = Organization::query()->findOrFail($this->registeredExternal->reception->receiving_organization_id);
    $this->pendingReference = Organization::query()->findOrFail($this->pendingExternal->reception->receiving_organization_id);
    foreach ([$this->c->carrier, $this->reference, $this->pendingReference] as $organization) {
        $organization->enableAllSidebarModulesByDefault();
    }
    $this->referenceUser = actorWithSeededRoles(['LOGÍSTICA'], $this->reference->id);
    $this->pendingReferenceUser = actorWithSeededRoles(['LOGÍSTICA'], $this->pendingReference->id);
});

/** @return list<string> */
function cevTab($test, User $user, string $tab, string $key): array
{
    return collect($test->actingAs($user)->getJson('/api/admin/conciliations?tab='.$tab)->assertOk()->json('data'))->pluck($key)->all();
}

test('spec 019 H2 R4: el gestor de referencia con conciliations.read recibe 404 en el detalle, igual que un uuid inexistente', function () {
    expect($this->referenceUser->hasPermission('conciliations.read'))->toBeTrue();

    $hidden = $this->actingAs($this->referenceUser)->getJson('/api/admin/conciliations/'.$this->conciliation->uuid)->assertNotFound();
    $missing = $this->actingAs($this->referenceUser)->getJson('/api/admin/conciliations/'.fake()->uuid())->assertNotFound();

    expect($hidden->json('message'))->toBe($missing->json('message'));

    // La transportadora y el staff sí la ven.
    $this->actingAs($this->c->carrierLogistics)->getJson('/api/admin/conciliations/'.$this->conciliation->uuid)->assertOk();
    $this->actingAs($this->c->staff)->getJson('/api/admin/conciliations/'.$this->conciliation->uuid)->assertOk();
});

test('spec 019 H2 H3: el gestor de referencia recibe el mismo 404 en el grupo, con o sin conciliación', function () {
    config(['app.debug' => false]);
    $missing = $this->actingAs($this->referenceUser)->getJson('/api/admin/conciliations/groups/999999999')->assertNotFound();

    foreach ([[$this->referenceUser, $this->registeredExternal], [$this->pendingReferenceUser, $this->pendingExternal]] as [$user, $group]) {
        $hidden = $this->actingAs($user)->getJson('/api/admin/conciliations/groups/'.$group->id)->assertNotFound();

        expect($hidden->json())->toBe($missing->json());
    }

    $this->actingAs($this->c->carrierLogistics)->getJson('/api/admin/conciliations/groups/'.$this->registeredExternal->id)
        ->assertOk()->assertExactJson(['data' => ['conciliation_uuid' => $this->conciliation->uuid]]);
    $this->actingAs($this->c->carrierLogistics)->getJson('/api/admin/conciliations/groups/'.$this->pendingExternal->id)->assertOk();
});

test('spec 019 H2 H6: el gestor de referencia recibe en la evidencia el mismo 404 que un archivo inexistente', function () {
    config(['app.debug' => false]);
    $missingId = File::query()->max('id') + 1000;

    $missing = $this->actingAs($this->referenceUser)->getJson("/api/admin/files/{$missingId}/download")->assertNotFound();
    $hidden = $this->actingAs($this->referenceUser)->getJson("/api/admin/files/{$this->file->id}/download")->assertNotFound();

    // El cuerpo completo es el de un inexistente; solo cambia el id que el propio cliente pidió.
    expect($hidden->json())->toBe(json_decode(str_replace((string) $missingId, (string) $this->file->id, $missing->getContent()), true));

    // Sin conciliations.read tampoco se confirma que exista.
    $referenceDriver = actorWithSeededRoles(['CONDUCTOR_AUXILIAR'], $this->reference->id);
    $this->actingAs($referenceDriver)->getJson("/api/admin/files/{$this->file->id}/download")->assertNotFound();

    $this->actingAs($this->c->carrierLogistics)->get("/api/admin/files/{$this->file->id}/download")->assertOk();
});

test('spec 019 H2 FR-020: el gestor de referencia queda fuera de la bandeja y de los filtros; la transportadora no', function () {
    foreach ([$this->referenceUser, $this->pendingReferenceUser] as $user) {
        expect(cevTab($this, $user, 'to_conciliate', 'group_id'))->toBe([])
            ->and(cevTab($this, $user, 'agreed', 'uuid'))->toBe([]);

        $this->actingAs($user)->getJson('/api/admin/conciliations/filters')->assertOk()
            ->assertExactJson(['data' => ['counterpart_organizations' => [], 'receiving_branches' => []]]);
    }

    expect(cevTab($this, $this->c->carrierLogistics, 'to_conciliate', 'group_id'))->toContain($this->pendingExternal->id)
        ->and(cevTab($this, $this->c->carrierLogistics, 'agreed', 'uuid'))->toContain($this->conciliation->uuid);
});

test('spec 019 H2 R9: el gestor de referencia no cuenta el descargue EXTERNAL en la tarjeta de Inicio', function () {
    foreach ([$this->referenceUser, $this->pendingReferenceUser] as $user) {
        $card = collect($this->actingAs($user)->getJson('/api/admin/home-summary?refresh=1')->assertOk()->json('cards'))->firstWhere('key', 'conciliations_pending');

        expect($card['count'] ?? 0)->toBe(0);
    }

    $carrierCard = collect($this->actingAs($this->c->carrierLogistics)->getJson('/api/admin/home-summary?refresh=1')->assertOk()->json('cards'))->firstWhere('key', 'conciliations_pending');

    expect($carrierCard['count'])->toBeGreaterThanOrEqual(1);
});

test('spec 019 H2: un grupo de la propia planta (receptora = transportadora) no cambia', function () {
    $group = $this->c->sameOrganizationGroup();

    $this->actingAs($this->c->carrierLogistics)->getJson('/api/admin/conciliations/groups/'.$group->id)->assertOk();
    expect(cevTab($this, $this->c->carrierLogistics, 'to_conciliate', 'group_id'))->toContain($group->id);
});
