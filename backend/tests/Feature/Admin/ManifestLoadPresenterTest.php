<?php

use App\Models\Person;
use App\Models\WasteServiceRequest;
use App\Services\ManifestLoadPresenter;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ManifestLoadScenario;

// Spec 013 (research R7.2, D9/D10, P1, P9, P10, hallazgo 1, T032).

beforeEach(function () {
    Notification::fake();
    Storage::fake('manifests');
    $this->m = ManifestLoadScenario::make($this);
});

function presenterJson(array $presented): string
{
    return json_encode($presented, JSON_UNESCAPED_UNICODE);
}

test('D9/D10: el Generador fuera del flujo directo (o sin flow_type: falla cerrado) no ve la planta', function (?string $flow) {
    $this->m->withChainFlow();
    $manifest = $this->m->collect($this->m->pickupC);
    WasteServiceRequest::query()->whereKey($this->m->s->requestC->id)->update(['flow_type' => $flow]);

    $presented = ManifestLoadPresenter::for($manifest->fresh(), $this->m->s->generatorCUser);

    expect($presented['destination_plant'])->toBeNull()
        ->and(presenterJson($presented))->not->toContain('Planta Mosquera')
        ->not->toContain('approved_treatment')
        ->not->toContain('destination_branch_id');
})->with(['CHAIN', 'DELEGATED', null]);

test('D9/D10: en el flujo directo el Generador ve la planta; transportador, planta y personal de EcoLink también', function () {
    $manifest = $this->m->collect($this->m->pickupA);

    expect(ManifestLoadPresenter::for($manifest, $this->m->s->generatorAUser)['destination_plant']['name'])->toBe('Planta Mosquera')
        ->and(ManifestLoadPresenter::for($manifest, $this->m->s->gestorUser)['destination_plant']['name'])->toBe('Planta Mosquera')
        ->and(ManifestLoadPresenter::for($manifest, $this->m->s->staffUser())['destination_plant']['name'])->toBe('Planta Mosquera');

    $this->m->withChainFlow();
    $chain = $this->m->collect($this->m->pickupC);
    expect(ManifestLoadPresenter::for($chain, $this->m->s->subgestorUser)['destination_plant']['name'])->toBe('Planta Mosquera')
        ->and(ManifestLoadPresenter::for($chain, $this->m->s->gestorUser)['destination_plant']['name'])->toBe('Planta Mosquera');
});

test('P10/R7.4: IP y user agent solo para el personal de EcoLink; nunca la imagen de la firma', function () {
    $signed = $this->m->signBoth($this->m->collect($this->m->pickupA));
    $signatureFileIds = $signed->signatures()->pluck('signature_file_id')->all();

    $staff = ManifestLoadPresenter::for($signed, $this->m->s->staffUser());
    $carrier = ManifestLoadPresenter::for($signed, $this->m->s->gestorUser);

    expect($staff['signatures'][0])->toHaveKeys(['ip_address', 'user_agent'])
        ->and($carrier['signatures'][0])->not->toHaveKey('ip_address')
        ->and($carrier['signatures'][0])->not->toHaveKey('user_agent');

    foreach ([$staff, $carrier] as $presented) {
        expect(presenterJson($presented))->not->toContain('signature_file')->not->toContain('firma-')->not->toContain('storage_path');
        foreach ($presented['signatures'] as $signature) {
            expect($signature)->not->toHaveKey('signature_file_id');
        }
    }
    expect($signatureFileIds)->toHaveCount(2);
});

test('contracts: los correos salen enmascarados para el transportador y completos para el Generador y EcoLink', function () {
    $signed = $this->m->signBoth($this->m->collect($this->m->pickupA));

    $carrierEmails = collect(ManifestLoadPresenter::for($signed, $this->m->s->gestorUser)['deliveries'][0]['recipients'])->pluck('email')->filter();
    $generatorEmails = collect(ManifestLoadPresenter::for($signed, $this->m->s->generatorAUser)['deliveries'][0]['recipients'])->pluck('email')->filter();

    expect($carrierEmails)->not->toBeEmpty()
        ->and($carrierEmails->every(fn ($email) => str_contains($email, '***@')))->toBeTrue()
        ->and($generatorEmails)->toContain('ana.ruiz@clinica.test');
});

test('P9: permissions, signable_roles y can_sign según la política', function () {
    $manifest = $this->m->collect($this->m->pickupA);

    // Spec 014 (T067): en sitio firma el conductor del recorrido; Logística, nada en un original.
    $carrier = ManifestLoadPresenter::for($manifest, $this->m->s->driverUser)['permissions'];
    $logistics = ManifestLoadPresenter::for($manifest, $this->m->s->gestorUser)['permissions'];
    $generator = ManifestLoadPresenter::for($manifest, $this->m->s->generatorAUser)['permissions'];

    expect($carrier['signable_roles'])->toBe(['GENERATOR_REPRESENTATIVE', 'DRIVER'])
        ->and($carrier['can_sign'])->toBeTrue()
        ->and($logistics['signable_roles'])->toBe([])
        ->and($logistics['can_sign'])->toBeFalse()
        ->and($generator['signable_roles'])->toBe(['GENERATOR_REPRESENTATIVE'])
        ->and($generator['can_sign'])->toBeTrue()
        ->and($generator['can_resend'])->toBeFalse()
        ->and($generator['can_download'])->toBeFalse();

    $this->m->signAsRepresentative($manifest)->assertOk();
    $afterRepresentative = ManifestLoadPresenter::for($manifest->fresh(), $this->m->s->generatorAUser);

    expect($afterRepresentative['next_signer'])->toBe('DRIVER')
        ->and($afterRepresentative['permissions']['can_sign'])->toBeFalse()
        ->and($afterRepresentative['preview'])->toBeNull();

    $this->m->signAsDriver($manifest)->assertOk();
    expect(ManifestLoadPresenter::for($manifest->fresh(), $this->m->s->gestorUser)['permissions'])
        ->toMatchArray(['can_sign' => false, 'can_resend' => true, 'can_download' => true]);
});

test('P9: cada firma trae capture_mode y recorded_by para todos los que ven el manifiesto', function () {
    $signed = $this->m->signBoth($this->m->collect($this->m->pickupA));

    foreach ([$this->m->s->gestorUser, $this->m->s->generatorAUser] as $viewer) {
        $signatures = ManifestLoadPresenter::for($signed, $viewer)['signatures'];
        expect($signatures[0]['capture_mode'])->toBe('ON_SITE')
            ->and($signatures[0]['recorded_by']['id'])->toBe($this->m->s->driverUser->id)
            ->and($signatures[1]['role'])->toBe('DRIVER');
    }
});

test('P9: signer_defaults y preview solo para el usuario del Generador que puede firmar; preview enmascarada fuera del directo', function () {
    $person = Person::factory()->create();
    $this->m->s->generatorCUser->forceFill(['person_id' => $person->id])->save();
    $this->m->withChainFlow();
    $chain = $this->m->collect($this->m->pickupC);

    $generator = ManifestLoadPresenter::for($chain, $this->m->s->generatorCUser);
    $carrier = ManifestLoadPresenter::for($chain, $this->m->s->subgestorUser);

    expect($generator['signer_defaults'])->toMatchArray(['person_id' => $person->id, 'signer_document_number' => $person->document_number])
        ->and($generator['preview']['plant_masked'])->toBeTrue()
        ->and($generator['preview']['destination_plant'])->toBeNull()
        ->and($carrier['signer_defaults'])->toBeNull()
        ->and($carrier['preview'])->not->toBeNull();

    $withoutSign = actorWithSeededRoles(['OPERACIONES'], $this->m->s->generatorC->id);
    expect(ManifestLoadPresenter::for($chain, $withoutSign)['signer_defaults'])->toBeNull()
        ->and(ManifestLoadPresenter::for($chain, $withoutSign)['preview'])->toBeNull();
});

test('quickstart: el detalle muestra la huella de los bytes del PDF (pdf_sha256)', function () {
    $signed = $this->m->signBoth($this->m->collect($this->m->pickupA));

    expect(ManifestLoadPresenter::for($signed, $this->m->s->generatorAUser)['document']['pdf_sha256'])->toBe($signed->pdf_sha256)
        ->and($signed->pdf_sha256)->toHaveLength(64);
});
