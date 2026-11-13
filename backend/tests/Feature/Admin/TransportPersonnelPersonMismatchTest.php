<?php

use App\Models\Person;
use App\Policies\CollectionRoutePolicy;
use App\Exceptions\CodedUnprocessable;
use App\Services\ManifestLoadSignatureService;
use App\Services\TransportPersonnelUserLink;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ManifestLoadScenario;

// Spec 014 (US6, revisión de seguridad US6 M1, aclaración 29): una cuenta
// ligada a la ficha de OTRA persona (vínculo heredado de antes de T064,
// forzado aquí en la base) no da alcance por asignación ni firma en sitio.
// La firma, además, rechaza el desajuste con 422 `PERSON_MISMATCH`
// (defensa en profundidad).

beforeEach(function () {
    Notification::fake();
    Storage::fake('manifests');
    $this->m = ManifestLoadScenario::make($this);
    $this->s = $this->m->s;
    $this->manifest = $this->m->collect($this->m->pickupA);

    // Vínculo heredado: la cuenta del conductor queda con otra persona.
    $this->s->driverUser->forceFill(['person_id' => Person::factory()->create()->id])->save();
    $this->mismatched = $this->s->driverUser->fresh();
});

test('M1 (aclaración 29): la ficha de otra persona no da alcance -- assignablePersonnel null, sin ver el recorrido ni la lista', function () {
    expect(CollectionRoutePolicy::assignablePersonnel($this->mismatched))->toBeNull()
        ->and(CollectionRoutePolicy::isAssignedTo($this->mismatched, $this->m->route->fresh()))->toBeFalse();

    $this->actingAs($this->mismatched)->getJson("/api/admin/collection-routes/{$this->m->route->id}")->assertForbidden();
    $this->actingAs($this->mismatched)->getJson('/api/admin/collection-routes')
        ->assertOk()->assertJsonPath('data', [])->assertJsonPath('meta.unlinked', true);
});

test('M1 (aclaración 29): una cuenta sin persona ligada a una ficha tampoco da alcance', function () {
    $this->mismatched->forceFill(['person_id' => null])->save();

    expect(CollectionRoutePolicy::assignablePersonnel($this->mismatched->fresh()))->toBeNull();
    $this->actingAs($this->mismatched->fresh())->getJson("/api/admin/collection-routes/{$this->m->route->id}")->assertForbidden();
});

test('M1 (aclaración 31): la cuenta ligada a la ficha de otra persona no firma en sitio (ni el encargado ni el transportador)', function () {
    $this->m->signAsRepresentative($this->manifest, $this->mismatched)->assertForbidden();

    // El encargado lo captura el auxiliar (cuenta de la misma persona que su ficha).
    $this->m->signAsRepresentative($this->manifest, $this->s->assistantUser)->assertOk();
    $this->m->signAsDriver($this->manifest, $this->mismatched)->assertForbidden();

    expect($this->manifest->fresh()->signatures()->where('signer_role', 'DRIVER')->exists())->toBeFalse()
        ->and(ManifestLoadSignatureService::carrierSignerPreview($this->manifest->fresh(), $this->mismatched))->toBeNull();
});

test('M1 (defensa en profundidad): el firmante en sitio con la ficha de otra persona -> 422 PERSON_MISMATCH', function () {
    $signer = new ReflectionMethod(ManifestLoadSignatureService::class, 'onSiteCarrierSigner');

    try {
        $signer->invoke(null, $this->manifest->fresh(), $this->mismatched);
        $this->fail('Se esperaba PERSON_MISMATCH.');
    } catch (CodedUnprocessable $e) {
        expect($e->apiCode)->toBe(TransportPersonnelUserLink::PERSON_MISMATCH)
            ->and($e->status)->toBe(422);
    }

    // La misma persona sí firma, como CONDUCTOR.
    expect($signer->invoke(null, $this->manifest->fresh(), $this->s->driverUser->forceFill(['person_id' => $this->s->driver->person_id])))
        ->toMatchArray(['person_id' => $this->s->driver->person_id, 'capacity' => 'CONDUCTOR']);
});

test('M1: con la persona corregida la cuenta recupera el alcance', function () {
    $this->mismatched->forceFill(['person_id' => $this->s->driver->person_id])->save();

    expect(CollectionRoutePolicy::assignablePersonnel($this->mismatched->fresh())?->id)->toBe($this->s->driver->id);
    $this->actingAs($this->mismatched->fresh())->getJson("/api/admin/collection-routes/{$this->m->route->id}")->assertOk();
});
