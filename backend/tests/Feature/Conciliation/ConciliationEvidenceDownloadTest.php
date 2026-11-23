<?php

use App\Models\ConciliationProposal;
use App\Models\File;
use App\Services\StoredFileWriter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ConciliationScenario;

// Spec 019 (US4, T029, research R7, contracts §4 y §7): las evidencias de una
// propuesta se descargan con el `GET files/{id}/download` existente, autorizado
// por `ConciliationProposalPolicy`, con los encabezados de la spec 015. Nada se
// sube por `POST files`.

beforeEach(function () {
    Storage::fake(config('filesystems.default'));

    $this->c = ConciliationScenario::make($this);
    $this->conciliation = $this->c->conciliation($this->c->outOfToleranceGroup);
    $this->proposal = ConciliationProposal::factory()->create(['conciliation_id' => $this->conciliation->id]);
    $this->file = StoredFileWriter::store(
        UploadedFile::fake()->create('acta.pdf', 20, 'application/pdf'),
        'CONCILIATION_PROPOSAL',
        $this->proposal->id,
        ConciliationProposal::EVIDENCE_CATEGORY,
        $this->conciliation->tenant_organization_id,
        $this->c->carrierLogistics,
    );
});

test('spec 019 T029 R7: las dos partes y el staff con conciliations.read descargan la evidencia con nosniff y CSP sandbox', function () {
    foreach ([$this->c->carrierLogistics, $this->c->receiverAdmin, $this->c->staff] as $actor) {
        $response = $this->actingAs($actor)->get("/api/admin/files/{$this->file->id}/download")->assertOk();

        expect($response->headers->get('X-Content-Type-Options'))->toBe('nosniff')
            ->and($response->headers->get('Content-Security-Policy'))->toBe('sandbox')
            ->and($response->headers->get('Content-Disposition'))->toContain('attachment')
            ->and($response->headers->get('Content-Disposition'))->toContain('acta.pdf');
    }
});

test('spec 019 T029 R4: la tercera organización recibe el mismo 404 que un archivo inexistente', function () {
    $missingId = File::query()->max('id') + 1000;

    $missing = $this->actingAs($this->c->strangerLogistics)->getJson("/api/admin/files/{$missingId}/download")->assertNotFound();
    $hidden = $this->actingAs($this->c->strangerLogistics)->getJson("/api/admin/files/{$this->file->id}/download")->assertNotFound();

    expect($hidden->json('message'))->toBe(str_replace((string) $missingId, (string) $this->file->id, $missing->json('message')))
        ->and(array_keys($hidden->json()))->toBe(array_keys($missing->json()));

    // Igual con los metadatos (`GET files/{id}`).
    $this->actingAs($this->c->strangerLogistics)->getJson("/api/admin/files/{$this->file->id}")->assertNotFound();
    // Y al intentar borrarla.
    $this->actingAs($this->c->strangerLogistics)->deleteJson("/api/admin/files/{$this->file->id}")->assertNotFound();
});

test('spec 019 T029 R4: una parte sin conciliations.read recibe 403, como en el detalle', function () {
    $this->actingAs($this->c->carrierDriver)->getJson("/api/admin/files/{$this->file->id}/download")->assertForbidden();
});

test('spec 019 T034b H6: quien no es parte recibe el mismo 404 que un archivo inexistente aunque no tenga conciliations.read', function () {
    config(['app.debug' => false]);
    $strangerDriver = actorWithSeededRoles(['CONDUCTOR_AUXILIAR'], $this->c->stranger->id);
    expect($strangerDriver->hasPermission('conciliations.read'))->toBeFalse();

    $missingId = File::query()->max('id') + 1000;

    foreach (['/api/admin/files/%d/download', '/api/admin/files/%d'] as $path) {
        $missing = $this->actingAs($strangerDriver)->getJson(sprintf($path, $missingId))->assertNotFound();
        $hidden = $this->actingAs($strangerDriver)->getJson(sprintf($path, $this->file->id))->assertNotFound();

        // El cuerpo completo es el de un inexistente; solo cambia el id que el propio cliente pidió.
        expect($hidden->json())->toBe(json_decode(str_replace((string) $missingId, (string) $this->file->id, $missing->getContent()), true));
    }

    $this->actingAs($strangerDriver)->deleteJson("/api/admin/files/{$this->file->id}")->assertNotFound();
});

test('spec 019 T029 FR-010: la evidencia no se borra por DELETE files (403)', function () {
    $this->actingAs($this->c->carrierLogistics)->deleteJson("/api/admin/files/{$this->file->id}")->assertForbidden();

    expect($this->file->fresh()->is_active)->toBeTrue();
});

test('spec 019 T029 R7: POST files con entity_type=CONCILIATION_PROPOSAL responde 422', function () {
    $this->actingAs($this->c->carrierLogistics)->post('/api/admin/files', [
        'entity_type' => 'CONCILIATION_PROPOSAL',
        'entity_id' => $this->proposal->id,
        'file_category' => ConciliationProposal::EVIDENCE_CATEGORY,
        'file' => UploadedFile::fake()->create('otra.pdf', 20, 'application/pdf'),
    ], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('file_category');

    expect(File::query()->where('entity_type', 'CONCILIATION_PROPOSAL')->count())->toBe(1);
});

test('spec 019 T029 FR-018: el timeline del detalle de una sola parte es un único SINGLE_PARTY_AGREED', function () {
    $single = $this->c->conciliation($this->c->externalGroup(), agreed: '90.000', singleParty: true);

    $this->actingAs($this->c->carrierLogistics)->getJson("/api/admin/conciliations/{$single->uuid}")->assertOk()
        ->assertJsonCount(1, 'data.timeline')
        ->assertJsonPath('data.timeline.0.type', 'SINGLE_PARTY_AGREED')
        ->assertJsonPath('data.timeline.0.quantity_kg', '90.000');
});
