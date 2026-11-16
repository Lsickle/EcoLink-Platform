<?php

use App\Models\ManifestLoadSignature;
use App\Models\ManifestUnloadSignature;
use App\Models\TransportRoute;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Support\UnloadReceptionScenario;

// Spec 016 (T020; revisión de seguridad T019, hallazgo B4; decisión 3): la
// firma en sitio vuelve a comprobar, dentro de su transacción y con el
// recorrido bloqueado, que quien firma sea la tripulación vigente. Una
// reasignación que se confirma entre la autorización y la transacción deja
// a quien salió sin poder firmar.

/**
 * Simula la reasignación concurrente: al abrir la transacción de la firma,
 * el conductor del recorrido ya es otro (como si `reassign` se hubiera
 * confirmado justo antes de que la firma tomara el candado).
 */
function sdrReassignOnNextTransaction(TransportRoute $route, int $newDriverId): void
{
    $done = false;

    Event::listen(TransactionBeginning::class, function () use (&$done, $route, $newDriverId) {
        if ($done) {
            return;
        }

        $done = true;
        DB::table('transport_routes')->where('id', $route->id)->update(['transport_personnel_id' => $newDriverId]);
    });
}

beforeEach(function () {
    Notification::fake();
    Storage::fake('manifests');
    Storage::fake(config('filesystems.default'));
    $this->r = UnloadReceptionScenario::make($this);
    $this->m = $this->r->m;
    $this->s = $this->m->s;
    $this->route = $this->m->route;
});

test('B4: el conductor que sale no firma en sitio el manifiesto de cargue como transportador (403)', function () {
    $this->m->arrive($this->m->pickupA, $this->s->driverUser)->assertOk();
    $manifest = $this->m->collect($this->m->pickupA, 1.0, $this->s->driverUser);
    $this->m->signAsRepresentative($manifest, $this->s->driverUser)->assertOk();

    sdrReassignOnNextTransaction($this->route, $this->s->otherDriver->id);

    $this->m->signAsDriver($manifest, $this->s->driverUser)->assertForbidden();
    expect($manifest->signatures()->where('signer_role', ManifestLoadSignature::ROLE_DRIVER)->exists())->toBeFalse();
});

test('B4: ni registra en sitio la firma del encargado del Generador (403)', function () {
    $this->m->arrive($this->m->pickupA, $this->s->driverUser)->assertOk();
    $manifest = $this->m->collect($this->m->pickupA, 1.0, $this->s->driverUser);

    sdrReassignOnNextTransaction($this->route, $this->s->otherDriver->id);

    $this->m->signAsRepresentative($manifest, $this->s->driverUser)->assertForbidden();
    expect($manifest->signatures()->exists())->toBeFalse();
});

test('B4: el conductor que sale no firma el MDE como transportador (403)', function () {
    $this->r->loadAll();
    $this->r->declare($this->m->unload, [], $this->s->driverUser)->assertOk();
    $reception = $this->r->receptionFor($this->m->unload);
    $this->r->weigh($reception)->assertOk();
    $this->r->signAsReceiver($reception)->assertOk();

    sdrReassignOnNextTransaction($this->route, $this->s->otherDriver->id);

    $this->r->signAsCarrier($reception, $this->s->driverUser)->assertForbidden();
    expect(ManifestUnloadSignature::query()->where('manifest_unload_id', $reception->fresh()->manifest_unload_id)->where('signer_role', ManifestUnloadSignature::ROLE_CARRIER)->exists())->toBeFalse();
});

test('B4: sin reasignación, la tripulación vigente firma igual que antes', function () {
    $this->m->arrive($this->m->pickupA, $this->s->driverUser)->assertOk();
    $manifest = $this->m->collect($this->m->pickupA, 1.0, $this->s->driverUser);

    $this->m->signAsRepresentative($manifest, $this->s->driverUser)->assertOk();
    $this->m->signAsDriver($manifest, $this->s->driverUser)->assertOk();
});
