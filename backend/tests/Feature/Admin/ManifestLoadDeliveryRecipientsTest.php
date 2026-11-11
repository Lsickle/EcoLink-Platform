<?php

use App\Models\Person;
use App\Services\ManifestLoadDeliveryService;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ManifestLoadScenario;

// Spec 013 (FR-016, research R5.2, P8, T049): destinatarios del PDF firmado.

beforeEach(function () {
    Notification::fake();
    Storage::fake('manifests');
    $this->m = ManifestLoadScenario::make($this);
    $this->manifest = $this->m->collect($this->m->pickupA);
});

test('FR-016: el encargado registrado con correo, y LOGÍSTICA y ADMINISTRADOR activos del Generador', function () {
    $logistics = actorWithSeededRoles(['LOGÍSTICA'], $this->m->s->generatorA->id);
    $inactive = actorWithSeededRoles(['LOGÍSTICA'], $this->m->s->generatorA->id);
    $inactive->forceFill(['is_active' => false])->save();
    $foreign = actorWithSeededRoles(['LOGÍSTICA'], $this->m->s->generatorB->id);
    $this->m->signAsRepresentative($this->manifest)->assertOk();

    $recipients = collect(ManifestLoadDeliveryService::recipientsFor($this->manifest->fresh()));

    expect($recipients->firstWhere('source', 'SIGNER')['email'])->toBe('ana.ruiz@clinica.test')
        ->and($recipients->where('source', 'GENERATOR_LOGISTICA')->pluck('user_id')->all())->toBe([$logistics->id])
        ->and($recipients->where('source', 'GENERATOR_ADMIN')->pluck('user_id')->all())->toBe([$this->m->s->generatorAUser->id])
        ->and($recipients->pluck('user_id'))->not->toContain($inactive->id)
        ->and($recipients->pluck('user_id'))->not->toContain($foreign->id);
});

test('P8: el encargado no registrado o sin correo -> fila NO_EMAIL con su nombre', function () {
    $this->m->signAsRepresentative($this->manifest, null, ['signer_name' => 'Ana Ruiz', 'signer_document_type' => 'CC', 'signer_document_number' => '52123456'])->assertOk();

    $signer = collect(ManifestLoadDeliveryService::recipientsFor($this->manifest->fresh()))->firstWhere('source', 'SIGNER');
    expect($signer['email'])->toBeNull()
        ->and($signer['display_name'])->toBe('Ana Ruiz (encargado)');

    $other = $this->m->collect($this->m->pickupB);
    $noEmail = $this->m->contactOf($this->m->s->generatorB->id, ['email' => null]);
    $this->m->signAsRepresentative($other, null, ['person_id' => $noEmail->id])->assertOk();

    expect(collect(ManifestLoadDeliveryService::recipientsFor($other->fresh()))->firstWhere('source', 'SIGNER')['email'])->toBeNull();
});

test('R5.2: sin repetidos (en minúsculas) y sin correos de relleno', function () {
    $this->m->s->generatorAUser->forceFill(['email' => 'ANA.RUIZ@clinica.test'])->save();
    $placeholder = actorWithSeededRoles(['LOGÍSTICA'], $this->m->s->generatorA->id);
    $placeholder->forceFill(['email' => 'algo@sin-correo.invalid'])->save();
    $this->m->signAsRepresentative($this->manifest)->assertOk();

    $emails = collect(ManifestLoadDeliveryService::recipientsFor($this->manifest->fresh()))->pluck('email')->filter()->map(fn ($email) => mb_strtolower($email));

    expect($emails->all())->toBe($emails->unique()->values()->all())
        ->and($emails)->not->toContain('algo@sin-correo.invalid')
        ->and(Person::query()->count())->toBeGreaterThan(0);
});
