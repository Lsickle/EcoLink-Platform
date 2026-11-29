<?php

use App\Models\ReceptionGroupHandling;
use App\Services\Certificates\CertificateService;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Support\GroupedLotScenario as G;
use Tests\Support\ManifestLoadScenario;

// Spec 028 (T016; research R6; FR-015; US6; SC-005): el generador y el
// Subgestor ven por residuo recibido, en tratamiento, tratado o certificado;
// en un agrupado, el estado del agrupado (con sus fechas) sin cantidades ni
// datos de otros generadores.

beforeEach(function () {
    Notification::fake();
    Storage::fake('manifests');
    $this->g = G::make($this);
});

function s28Status($test, $actor, string $key): array
{
    $response = $test->actingAs($actor)->getJson("/api/admin/service-requests/{$test->g->requests[$key]->id}")->assertOk();
    $item = collect($response->json('service_request.items'))->firstWhere('id', $test->g->items[$key]->id);

    return [$item, $response->getContent()];
}

test('spec 028 FR-015 US6-1 US6-2 SC-005: en un agrupado, el generador ve el estado del agrupado y luego Certificado, sin datos de otros', function () {
    [$item] = s28Status($this, $this->g->c->generatorAdmin, 'A');
    expect($item['treatment_status'])->toBe('PENDING');

    $this->g->treat('400.000', G::daysAgo(5), G::daysAgo(4));
    $this->g->distribute(['A' => '700.000', 'B' => '300.000', 'C' => '500.000']);
    $drafts = $this->g->drafts();
    CertificateService::issue($drafts['B'], $this->g->c->gestorTechnician, [
        'expected_version' => $drafts['B']->version, 'signature' => ManifestLoadScenario::signaturePng(),
        'signer_name' => 'Laura Técnica', 'signer_document_type' => 'CC', 'signer_document_number' => '1020304050',
    ]);

    [$a, $content] = s28Status($this, $this->g->c->generatorAdmin, 'A');
    [$b] = s28Status($this, $this->g->c->generator2Admin, 'B');

    expect($a)->toMatchArray(['treatment_status' => 'IN_PROGRESS', 'treated_from' => G::daysAgo(5), 'treated_until' => G::daysAgo(4)])
        ->and($b)->toMatchArray(['treatment_status' => 'CERTIFIED', 'treated_from' => G::daysAgo(5), 'treated_until' => G::daysAgo(4)])
        ->and($content)->not->toContain($this->g->c->generator2->legal_name)
        ->and($content)->not->toContain($this->g->generator3->legal_name)
        ->and($content)->not->toContain($this->g->handling->grouped_name)
        ->and($content)->not->toContain('1500.000')
        ->and($content)->not->toContain('400.000');

    // El Subgestor ve el estado de los residuos de su cadena.
    [$fromSubgestor] = s28Status($this, $this->g->c->subgestorAdmin, 'B');
    expect($fromSubgestor['treatment_status'])->toBe('CERTIFIED');
});

test('spec 028 R6: Por residuo, Tratado cuando lo tratado y cerrado alcanza lo distribuido', function () {
    $this->g = G::make($this, mode: ReceptionGroupHandling::MODE_PER_WASTE);
    $lots = $this->g->handling->lots()->orderBy('id')->get()->values();
    $this->g->distribute(['A' => '700.000', 'B' => '300.000', 'C' => '500.000']);
    $this->g->treat('300.000', G::daysAgo(5), G::daysAgo(4), lot: $lots[1]);
    $this->g->treat('100.000', G::daysAgo(5), G::daysAgo(3), lot: $lots[0]);

    [$a] = s28Status($this, $this->g->c->generatorAdmin, 'A');
    [$b] = s28Status($this, $this->g->c->generator2Admin, 'B');
    [$c] = s28Status($this, actorWithSeededRoles(['ADMINISTRADOR'], $this->g->generator3->id), 'C');

    expect($a)->toMatchArray(['treatment_status' => 'IN_PROGRESS', 'treated_from' => G::daysAgo(5), 'treated_until' => G::daysAgo(3)])
        ->and($b)->toMatchArray(['treatment_status' => 'TREATED', 'treated_from' => G::daysAgo(5), 'treated_until' => G::daysAgo(4)])
        ->and($c['treatment_status'])->toBe('PENDING');
});
