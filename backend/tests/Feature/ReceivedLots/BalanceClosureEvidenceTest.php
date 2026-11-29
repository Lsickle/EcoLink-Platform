<?php

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\GroupedLotScenario as G;

// Spec 028 (Clarification 22, revisión de seguridad): las evidencias de los
// cierres de saldo se consultan. Listado por lote (cada cierre con sus
// evidencias `{uuid, name, size, uploaded_at}`) y descarga con el mismo
// patrón y controles que las evidencias de tratamiento (spec 025): gestor
// dueño y staff; para los demás, el 404 idéntico.

beforeEach(function () {
    Notification::fake();
    Storage::fake('manifests');
    Storage::fake(config('filesystems.default'));
    $this->g = G::make($this);
    $this->g->treat('1400.000', G::daysAgo(3), G::daysAgo(2));
    $this->actingAs($this->g->c->gestorAdmin)->post('/api/admin/treatment-executions/balance-closures', [
        'lot_uuid' => $this->g->lot->uuid, 'quantity_kg' => '100', 'justification' => 'Merma por humedad.',
        'evidences' => [UploadedFile::fake()->create('acta-merma.pdf', 40, 'application/pdf'), UploadedFile::fake()->create('foto.png', 30, 'image/png')],
    ], ['Accept' => 'application/json'])->assertOk();
    $this->listUrl = "/api/admin/treatment-executions/lots/{$this->g->lot->uuid}/balance-closures";
});

test('spec 028 Clarification 22: el gestor lista los cierres del lote con sus evidencias', function () {
    $response = $this->actingAs($this->g->c->gestorOperations)->getJson($this->listUrl)->assertOk();
    $closure = $response->json('data.0');

    expect($response->json('data'))->toHaveCount(1)
        ->and($closure)->toMatchArray(['quantity_kg' => '100.000', 'justification' => 'Merma por humedad.'])
        ->and($closure['uuid'])->toBeString()
        ->and($closure['closed_by'])->toHaveKey('name')
        ->and(collect($closure['evidences'])->pluck('name')->sort()->values()->all())->toBe(['acta-merma.pdf', 'foto.png'])
        ->and(array_keys($closure['evidences'][0]))->toBe(['uuid', 'name', 'size', 'uploaded_at']);
});

test('spec 028 Clarification 22: descarga de una evidencia de cierre con los controles de la spec 025', function () {
    $closure = $this->actingAs($this->g->c->gestorOperations)->getJson($this->listUrl)->json('data.0');
    $url = "/api/admin/treatment-executions/balance-closures/{$closure['uuid']}/evidences/{$closure['evidences'][0]['uuid']}";

    $this->actingAs($this->g->c->gestorTechnician)->get($url)->assertOk()
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Content-Security-Policy', 'sandbox');
    $this->actingAs($this->g->c->staff)->get($url)->assertOk();

    $missing = $this->actingAs($this->g->c->gestorOperations)->getJson("/api/admin/treatment-executions/balance-closures/{$closure['uuid']}/evidences/".Str::uuid())->assertNotFound()->json('message');

    foreach (['gestor2Admin', 'generatorAdmin', 'subgestorAdmin'] as $actor) {
        expect($this->actingAs($this->g->c->{$actor})->getJson($url)->assertNotFound()->json('message'))->toBe($missing);
        $this->actingAs($this->g->c->{$actor})->getJson($this->listUrl)->assertNotFound();
    }

    $this->actingAs($this->g->c->gestorLogistics)->getJson($url)->assertForbidden();
    $this->actingAs($this->g->c->gestorOperations)->getJson('/api/admin/treatment-executions/balance-closures/no-uuid/evidences/'.Str::uuid())->assertNotFound();
    $this->actingAs($this->g->c->gestorOperations)->getJson('/api/admin/treatment-executions/lots/'.Str::uuid().'/balance-closures')->assertNotFound();

    // La descarga genérica de archivos no las sirve.
    $fileId = (int) DB::table('files')->where('uuid', $closure['evidences'][0]['uuid'])->value('id');
    $this->actingAs($this->g->c->gestorOperations)->getJson("/api/admin/files/{$fileId}/download")->assertNotFound();
});
