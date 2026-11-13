<?php

use App\Models\Branch;
use App\Models\ManifestLoad;
use App\Models\Organization;
use App\Models\TransportSchedule;
use App\Policies\ManifestLoadPolicy;
use Illuminate\Support\Facades\Notification;
use Tests\Support\CollectionRouteScenario;
use Tests\Support\ManifestLoadScenario;

// Spec 013 (FR-018, FR-019, FR-020, SC-005, research R7.1, P7, P9, T030):
// matriz de acceso al manifiesto y de quién registra cada firma.

beforeEach(function () {
    Notification::fake();
    $this->m = ManifestLoadScenario::make($this);
    $this->s = $this->m->s;
    $this->policy = new ManifestLoadPolicy;
    $this->manifestA = $this->m->collect($this->m->pickupA);
});

function accessUser(string $role, int $organizationId)
{
    return actorWithSeededRoles([$role], $organizationId);
}

test('FR-019: ven el manifiesto el transportador, el Generador dueño, la planta y el personal de EcoLink', function () {
    // La planta de destino es de una tercera organización (para aislar la regla).
    $plantOwner = CollectionRouteScenario::organization('GESTOR');
    $plant = Branch::factory()->create(['organization_id' => $plantOwner->id]);
    TransportSchedule::query()->whereKey($this->manifestA->transport_schedule_id)->update(['destination_branch_id' => $plant->id]);
    $manifest = $this->manifestA->fresh();

    expect($this->policy->view($this->s->gestorUser, $manifest))->toBeTrue()
        ->and($this->policy->view($this->s->generatorAUser, $manifest))->toBeTrue()
        ->and($this->policy->view(accessUser('LOGÍSTICA', $plantOwner->id), $manifest))->toBeTrue()
        ->and($this->policy->view($this->s->staffUser(), $manifest))->toBeTrue();
});

test('SC-005: no lo ven otro Generador del mismo recorrido ni una organización cualquiera', function () {
    $other = Organization::factory()->create();

    expect($this->policy->view($this->s->generatorBUser, $this->manifestA))->toBeFalse()
        ->and($this->policy->view(accessUser('ADMINISTRADOR', $other->id), $this->manifestA))->toBeFalse()
        ->and($this->policy->view($this->s->subgestorUser, $this->manifestA))->toBeFalse();
});

test('FR-019: el Gestor de la cadena lo ve; en la delegada no', function () {
    $this->m->withChainFlow();
    $chain = $this->m->collect($this->m->pickupC);
    // Se aísla la regla de la cadena de la de la planta (P1 es de G).
    TransportSchedule::query()->whereKey($chain->transport_schedule_id)->update(['destination_branch_id' => $this->s->subgestorBase->id]);

    expect($this->policy->view($this->s->gestorUser, $chain->fresh()))->toBeTrue();
});

test('FR-019: en la delegada el Gestor de referencia no lo ve', function () {
    $this->m->withDelegatedFlow();
    $delegatedManifest = $this->m->collect($this->m->pickupC);

    expect($this->policy->view($this->s->gestorUser, $delegatedManifest))->toBeFalse()
        ->and($this->policy->view($this->s->subgestorUser, $delegatedManifest))->toBeTrue()
        ->and($this->policy->view($this->s->generatorCUser, $delegatedManifest))->toBeTrue();
});

test('el scope accessibleBy() coincide con isAccessibleBy()', function () {
    $manifestB = $this->m->collect($this->m->pickupB);

    expect(ManifestLoad::query()->accessibleBy($this->s->generatorAUser)->pluck('id')->all())->toBe([$this->manifestA->id])
        ->and(ManifestLoad::query()->accessibleBy($this->s->generatorBUser)->pluck('id')->all())->toBe([$manifestB->id])
        ->and(ManifestLoad::query()->accessibleBy($this->s->gestorUser)->count())->toBe(2)
        ->and(ManifestLoad::query()->accessibleBy($this->s->staffUser())->count())->toBe(2)
        ->and(ManifestLoad::query()->accessibleBy($this->s->subgestorUser)->count())->toBe(0);
});

test('FR-020/P9: recordSignature en sitio y remota', function () {
    $generatorLogistics = accessUser('LOGÍSTICA', $this->s->generatorA->id);
    $generatorWithoutSign = accessUser('OPERACIONES', $this->s->generatorA->id);
    $carrierWithoutSign = accessUser('OPERACIONES', $this->s->gestor->id);

    foreach (['GENERATOR_REPRESENTATIVE', 'DRIVER'] as $role) {
        // Spec 014 (T067, aclaración 31): en sitio firma el conductor o el auxiliar del recorrido, no Logística.
        expect($this->policy->recordSignature($this->s->driverUser, $this->manifestA, $role))->toBeTrue()
            ->and($this->policy->recordSignature($this->s->assistantUser, $this->manifestA, $role))->toBeTrue()
            ->and($this->policy->recordSignature($this->s->gestorUser, $this->manifestA, $role))->toBeFalse()
            // Cuarta ronda (M1): el personal de EcoLink no firma en ningún rol.
            ->and($this->policy->recordSignature($this->s->staffUser(), $this->manifestA, $role))->toBeFalse()
            ->and($this->policy->recordSignature($carrierWithoutSign, $this->manifestA, $role))->toBeFalse()
            ->and($this->policy->recordSignature($this->s->generatorBUser, $this->manifestA, $role))->toBeFalse()
            ->and($this->policy->recordSignature($this->s->subgestorUser, $this->manifestA, $role))->toBeFalse()
            ->and($this->policy->recordSignature($generatorWithoutSign, $this->manifestA, $role))->toBeFalse();
    }

    expect($this->policy->recordSignature($generatorLogistics, $this->manifestA, 'GENERATOR_REPRESENTATIVE'))->toBeTrue()
        ->and($this->policy->recordSignature($this->s->generatorAUser, $this->manifestA, 'GENERATOR_REPRESENTATIVE'))->toBeTrue()
        ->and($this->policy->recordSignature($generatorLogistics, $this->manifestA, 'DRIVER'))->toBeFalse()
        ->and($this->policy->recordSignature($this->s->generatorAUser, $this->manifestA, 'DRIVER'))->toBeFalse();
});

test('FR-020/P9: la planta y el Gestor de la cadena no registran firmas', function () {
    $this->m->withChainFlow();
    $chain = $this->m->collect($this->m->pickupC);

    expect($this->policy->recordSignature($this->s->gestorUser, $chain, 'GENERATOR_REPRESENTATIVE'))->toBeFalse()
        ->and($this->policy->recordSignature($this->s->gestorUser, $chain, 'DRIVER'))->toBeFalse()
        ->and($this->policy->recordSignature($this->s->subgestorDriverUser, $chain, 'DRIVER'))->toBeTrue()
        // Spec 014 (T068): Logística del Subgestor solo firmaría remoto en un reemplazo.
        ->and($this->policy->recordSignature($this->s->subgestorUser, $chain, 'DRIVER'))->toBeFalse();
});

test('P7: reenvían el transportador con manifest_loads.update y el personal de EcoLink; el Generador no', function () {
    expect($this->policy->resend($this->s->gestorUser, $this->manifestA))->toBeTrue()
        ->and($this->policy->resend($this->s->staffUser(), $this->manifestA))->toBeTrue()
        ->and($this->policy->resend($this->s->generatorAUser, $this->manifestA))->toBeFalse()
        ->and($this->policy->resend(accessUser('OPERACIONES', $this->s->gestor->id), $this->manifestA))->toBeFalse();
});

test('FR-022: solo el personal de EcoLink lista los vencidos', function () {
    expect($this->policy->viewRetentionExpired($this->s->staffUser()))->toBeTrue()
        ->and($this->policy->viewRetentionExpired($this->s->gestorUser))->toBeFalse()
        ->and($this->policy->viewRetentionExpired($this->s->generatorAUser))->toBeFalse();
});
