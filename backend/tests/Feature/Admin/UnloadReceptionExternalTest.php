<?php

use App\Models\File;
use App\Models\ManifestUnload;
use App\Models\TransportRouteStop;
use App\Models\UnloadReception;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Support\CollectionRouteScenario;
use Tests\Support\UnloadReceptionScenario;

// Spec 015 (US3, T024, FR-006, FR-008, FR-015, research R7, contracts §1
// "external-close" y "Comprobante"): en un gestor de referencia (no opera en
// EcoLink) la tripulación o Logística registra lo recibido según el
// comprobante del gestor, lo sube y cierra. EcoLink no genera MDE.

beforeEach(function () {
    Notification::fake();
    Storage::fake('manifests');
    Storage::fake(config('filesystems.default'));
    $this->r = UnloadReceptionScenario::make($this);
    $this->m = $this->r->m;
    $this->s = $this->m->s;
    $this->r->markAsReference($this->s->gestor, '3.00');
    $this->r->loadOnlyA(200);
});

function urxDeclared($test): UnloadReception
{
    $test->r->declare($test->m->unload)->assertOk();

    return $test->r->receptionFor($test->m->unload);
}

test('US3-1, FR-006: la tripulación registra lo recibido, con comprobante -> CLOSED, parada UNLOADED, sin MDE', function () {
    $reception = urxDeclared($this);
    expect($reception->mode)->toBe(UnloadReception::MODE_EXTERNAL);

    $this->r->uploadReceipt($reception)->assertCreated();
    $this->freezeSecond();
    $group = $reception->groups()->sole();

    $this->r->externalClose($this->m->unload, [$group->id => 204])->assertOk()
        ->assertJsonPath('reception.status', 'CLOSED')
        ->assertJsonPath('reception.groups.0.received_weight_kg', '204.000')
        ->assertJsonPath('reception.groups.0.discrepancy_kg', '4.000')
        ->assertJsonPath('reception.groups.0.discrepancy_percentage', '2.00')
        ->assertJsonPath('reception.groups.0.tolerance_percent', '3.00')
        ->assertJsonPath('reception.groups.0.requires_conciliation', false)
        ->assertJsonPath('reception.requires_conciliation', false)
        ->assertJsonPath('reception.manifest_unload', null)
        ->assertJsonCount(1, 'reception.receipts');

    $reception = $reception->fresh();
    expect($reception->weighed_by)->toBe($this->s->driverUser->id)
        ->and($reception->weighed_at->toJSON())->toBe(now()->toJSON())
        ->and($reception->closed_at)->not->toBeNull()
        ->and($reception->manifest_unload_id)->toBeNull()
        ->and($this->m->unload->fresh()->execution_status)->toBe(TransportRouteStop::STATUS_UNLOADED)
        ->and(ManifestUnload::query()->where('transport_route_stop_id', $this->m->unload->id)->exists())->toBeFalse()
        ->and($reception->groups()->sole()->tolerance_source_organization_id)->toBe($this->s->gestor->id);

    // Con la recepción cerrada sale del punto (último: finaliza).
    $this->m->depart($this->m->unload, null, $this->s->driverUser)->assertOk();
});

test('US3-2: sin comprobante -> 422 RECEIPT_REQUIRED y la recepción sigue DECLARED', function () {
    urxDeclared($this);

    $this->r->externalClose($this->m->unload)->assertUnprocessable()
        ->assertJsonPath('code', 'RECEIPT_REQUIRED');

    expect($this->r->receptionFor($this->m->unload)->status)->toBe(UnloadReception::STATUS_DECLARED)
        ->and($this->m->unload->fresh()->execution_status)->toBe(TransportRouteStop::STATUS_PENDING);
});

test('US3-4: diferencia sobre la tolerancia del gestor de referencia -> pendiente de conciliación', function () {
    $reception = urxDeclared($this);
    $this->r->uploadReceipt($reception)->assertCreated();
    $group = $reception->groups()->sole();

    $this->r->externalClose($this->m->unload, [$group->id => 207])->assertOk()
        ->assertJsonPath('reception.groups.0.discrepancy_percentage', '3.50')
        ->assertJsonPath('reception.groups.0.requires_conciliation', true)
        ->assertJsonPath('reception.requires_conciliation', true);
});

test('contracts §1: external-close exige DECLARED, la versión vigente y todos los grupos', function () {
    $this->r->openReception($this->m->unload)->assertOk();
    $reception = $this->r->receptionFor($this->m->unload);
    $this->r->uploadReceipt($reception)->assertCreated();

    $this->r->externalClose($this->m->unload)->assertUnprocessable()->assertJsonPath('code', 'RECEPTION_NOT_DECLARED');

    $this->r->declare($this->m->unload)->assertOk();
    $this->r->externalClose($this->m->unload, 1.0, null, 1)->assertConflict();

    $route = $this->m->route->fresh();
    $this->actingAs($this->s->driverUser)->postJson("/api/admin/collection-routes/{$route->id}/stops/{$this->m->unload->id}/reception/external-close", [
        'expected_version' => $reception->fresh()->version, 'groups' => [['id' => 999999, 'received_weight_kg' => 1]],
    ])->assertUnprocessable()->assertJsonPath('code', 'GROUP_NOT_IN_RECEPTION');
});

test('FR-005: en una planta que opera en EcoLink, external-close -> 403', function () {
    $this->r->setTolerance($this->s->gestor, null);
    \App\Models\OrganizationBusinessRole::query()->where('organization_id', $this->s->gestor->id)->update(['operates_in_platform' => true]);
    $this->r->declare($this->m->unload)->assertOk();

    $this->r->externalClose($this->m->unload)->assertForbidden();
    expect($this->r->receptionFor($this->m->unload)->status)->toBe(UnloadReception::STATUS_DECLARED);
});

test('R7: Logística del transportador también sube y cierra; otra organización -> 403', function () {
    $reception = urxDeclared($this);
    $outsider = actorWithSeededRoles(['LOGÍSTICA'], CollectionRouteScenario::organization('GESTOR')->id);

    $this->r->uploadReceipt($reception, $outsider)->assertForbidden();
    $this->r->uploadReceipt($reception, $this->s->gestorUser)->assertCreated();
    $this->r->externalClose($this->m->unload, 1.0, $outsider)->assertForbidden();
    $this->r->externalClose($this->m->unload, 1.0, $this->s->gestorUser)->assertOk();
});

test('US3-3, R7: el comprobante se descarga por quien ve la recepción; otra organización -> 403', function () {
    $reception = urxDeclared($this);
    $fileId = $this->r->uploadReceipt($reception)->assertCreated()->json('file.id');
    $this->r->externalClose($this->m->unload)->assertOk();

    $file = File::query()->findOrFail($fileId);
    expect($file->entity_type)->toBe('UNLOAD_RECEPTION')
        ->and($file->file_category)->toBe('UNLOAD_RECEIPT')
        ->and($file->tenant_organization_id)->toBe($this->s->gestor->id);

    $this->actingAs($this->s->driverUser)->get("/api/admin/files/{$fileId}/download")->assertOk();
    $this->actingAs($this->s->gestorUser)->get("/api/admin/files/{$fileId}/download")->assertOk();

    $outsider = actorWithSeededRoles(['LOGÍSTICA'], CollectionRouteScenario::organization('GESTOR')->id);
    $this->actingAs($outsider)->getJson("/api/admin/files/{$fileId}/download")->assertForbidden();
    $this->actingAs($this->s->generatorAUser)->getJson("/api/admin/files/{$fileId}/download")->assertForbidden();
});

test('R7: cerrada la recepción, ya no se suben ni se borran comprobantes', function () {
    $reception = urxDeclared($this);
    $fileId = $this->r->uploadReceipt($reception)->assertCreated()->json('file.id');
    $this->r->externalClose($this->m->unload)->assertOk();

    $this->r->uploadReceipt($reception)->assertForbidden();
    $this->actingAs($this->s->driverUser)->deleteJson("/api/admin/files/{$fileId}")->assertForbidden();
});

test('US3-5: un .exe o más de 10 MB -> 422; más de 5 comprobantes -> 422', function () {
    $reception = urxDeclared($this);

    $this->r->uploadReceipt($reception, null, UploadedFile::fake()->create('virus.exe', 10, 'application/x-msdownload'))
        ->assertUnprocessable()->assertJsonValidationErrors('file');
    $this->r->uploadReceipt($reception, null, UnloadReceptionScenario::receiptPdf('grande.pdf', 10241))
        ->assertUnprocessable()->assertJsonValidationErrors('file');

    $this->r->uploadReceipt($reception, null, UploadedFile::fake()->image('ticket.jpg'))->assertCreated();

    foreach (range(1, 4) as $n) {
        $this->r->uploadReceipt($reception, null, UnloadReceptionScenario::receiptPdf("c{$n}.pdf"))->assertCreated();
    }

    // T028a: mensaje propio de la recepción (antes decía "Este residuo…").
    $message = $this->r->uploadReceipt($reception)->assertUnprocessable()->assertJsonValidationErrors('file')->json('errors.file.0');
    expect($message)->toBe('Este descargue ya tiene el máximo de 5 comprobantes del gestor.');
});

test('R7: en una recepción PLATFORM no se suben comprobantes (403)', function () {
    \App\Models\OrganizationBusinessRole::query()->where('organization_id', $this->s->gestor->id)->update(['operates_in_platform' => true]);
    $this->r->declare($this->m->unload)->assertOk();

    $this->r->uploadReceipt($this->r->receptionFor($this->m->unload))->assertForbidden();
});

test('revisión spec 015 (hallazgo 2): cerrar en externo exige el recorrido En ruta -> 422 ROUTE_NOT_EXECUTING y sigue DECLARED', function () {
    $reception = urxDeclared($this);
    $this->r->uploadReceipt($reception)->assertCreated();
    $this->m->route->forceFill(['transport_status_id' => App\Models\TransportStatus::query()->where('code', 'FIN')->value('id')])->save();

    $this->r->externalClose($this->m->unload, 1.0, $this->s->gestorUser)->assertUnprocessable()
        ->assertJsonPath('code', 'ROUTE_NOT_EXECUTING')
        ->assertJsonValidationErrors('status');

    expect($reception->fresh()->status)->toBe(UnloadReception::STATUS_DECLARED);
});

test('revisión spec 015 (hallazgo 2): cerrar en externo exige la parada pendiente -> 422 STOP_NOT_PENDING', function () {
    $reception = urxDeclared($this);
    $this->r->uploadReceipt($reception)->assertCreated();
    $this->m->unload->forceFill(['execution_status' => TransportRouteStop::STATUS_SKIPPED])->save();

    $this->r->externalClose($this->m->unload)->assertUnprocessable()
        ->assertJsonPath('code', 'STOP_NOT_PENDING')
        ->assertJsonValidationErrors('stop');

    expect($reception->fresh()->status)->toBe(UnloadReception::STATUS_DECLARED);
});
