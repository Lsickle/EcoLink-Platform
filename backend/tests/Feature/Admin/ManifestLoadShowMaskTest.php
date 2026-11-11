<?php

use App\Models\ManifestLoadDeliveryRecipient;
use App\Notifications\ManifestLoadSignedNotification;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ManifestLoadScenario;
use Tests\Support\PdfText;

// Spec 013 (US5-1, US5-3, US5-4, D9/D10, P1, hallazgo 1, T061).

beforeEach(function () {
    Notification::fake();
    Storage::fake('manifests');
    $this->m = ManifestLoadScenario::make($this);
});

test('D9/D10: en la cadena y la delegada el Generador no ve la planta ni en la pantalla ni en el PDF ni en el correo', function (string $flow) {
    $flow === 'CHAIN' ? $this->m->withChainFlow() : $this->m->withDelegatedFlow();
    $plantName = $flow === 'CHAIN' ? 'Planta Mosquera' : 'Acopio Subgestor';
    $signed = $this->m->signBoth($this->m->collect($this->m->pickupC));

    $show = $this->actingAs($this->m->s->generatorCUser)->getJson("/api/admin/manifest-loads/{$signed->id}")->assertOk();
    expect($show->json('manifest_load.destination_plant'))->toBeNull()
        ->and($show->json('manifest_load.flow.plant_masked'))->toBeTrue()
        ->and($show->getContent())->not->toContain($plantName)
        ->not->toContain('approved_treatment')
        ->not->toContain('destination_branch_id');

    $pdf = $this->actingAs($this->m->s->generatorCUser)->get("/api/admin/manifest-loads/{$signed->id}/pdf")->assertOk()->getContent();
    $text = PdfText::extract($pdf);
    if ($text !== null) {
        expect($text)->not->toContain($plantName)->toContain('asignada por el transportador');
    }

    $recipient = ManifestLoadDeliveryRecipient::query()->whereNotNull('email')->firstOrFail();
    $html = (string) (new ManifestLoadSignedNotification($recipient))->toMail(new AnonymousNotifiable)->render();
    expect($html)->not->toContain($plantName);
})->with(['CHAIN', 'DELEGATED']);

test('D9/D10: en el flujo directo el Generador sí ve la planta', function () {
    $manifest = $this->m->collect($this->m->pickupA);

    $this->actingAs($this->m->s->generatorAUser)->getJson("/api/admin/manifest-loads/{$manifest->id}")->assertOk()
        ->assertJsonPath('manifest_load.destination_plant.name', 'Planta Mosquera')
        ->assertJsonPath('manifest_load.flow.plant_masked', false);
});

test('US5-4: otro Generador -> 403 en show y en pdf', function () {
    $signed = $this->m->signBoth($this->m->collect($this->m->pickupA));

    $this->actingAs($this->m->s->generatorBUser)->getJson("/api/admin/manifest-loads/{$signed->id}")->assertForbidden();
    $this->actingAs($this->m->s->generatorBUser)->getJson("/api/admin/manifest-loads/{$signed->id}/pdf")->assertForbidden();
});
